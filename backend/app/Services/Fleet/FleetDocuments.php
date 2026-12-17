<?php

namespace App\Services\Fleet;

use App\Models\Driver;
use App\Models\FleetDocument;
use App\Models\Guarantor;
use App\Models\RentalAgreement;
use App\Models\RentalContract;
use App\Models\Vehicle;
use App\Support\BusinessContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Private fleet documents (Vehicle V1): files on the `fleet_docs` disk under {business_id}/{uuid}.{ext},
 * one fleet_documents row each. Files are removed only after the deleting transaction commits, so a
 * rollback never loses a file (an orphan file after a crash is the accepted trade-off).
 */
class FleetDocuments
{
    public const DISK = 'fleet_docs';

    public const MAX_PER_OWNER = 20;

    public const MAX_KB = 5120;

    /** Detected MIME => stored extension. */
    public const MIMES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
    ];

    private const OWNER_MODELS = [
        'vehicle' => Vehicle::class,
        'driver' => Driver::class,
        'guarantor' => Guarantor::class,
        'agreement' => RentalAgreement::class,
        'contract' => RentalContract::class,
    ];

    /** The permission that writes (uploads, deletes) documents of $ownerType. */
    public static function writePermission(string $ownerType): string
    {
        return match ($ownerType) {
            'vehicle' => 'fleet.manage',
            'agreement', 'contract' => 'rent.manage',
            default => 'drivers.manage',
        };
    }

    /**
     * The permission needed, besides fleet.view (route middleware), to read documents of $ownerType:
     * an agreement's documents (the signed contract) are rent records, so they also need rent.view.
     */
    public static function readPermission(string $ownerType): ?string
    {
        return in_array($ownerType, ['agreement', 'contract'], true) ? 'rent.view' : null;
    }

    /** Whether the owner exists in the current business (scope + RLS). */
    public static function ownerExists(string $ownerType, int $ownerId): bool
    {
        $model = self::OWNER_MODELS[$ownerType] ?? null;

        return $model !== null && $model::whereKey($ownerId)->exists();
    }

    /**
     * Stores $file for the owner. The owner row is locked so two concurrent uploads cannot pass
     * the per-record limit together.
     *
     * @throws ValidationException owner missing (owner_id) or the record is full (file)
     */
    public function store(string $ownerType, int $ownerId, string $kind, UploadedFile $file, ?int $userId): FleetDocument
    {
        $mime = (string) $file->getMimeType();
        $ext = self::MIMES[$mime] ?? null;
        if ($ext === null) {
            throw ValidationException::withMessages(['file' => 'The file must be a JPG, PNG, WebP or PDF.']);
        }

        $disk = Storage::disk(self::DISK);
        $path = BusinessContext::id().'/'.Str::uuid()->toString().'.'.$ext;

        return DB::transaction(function () use ($ownerType, $ownerId, $kind, $file, $userId, $mime, $ext, $disk, $path) {
            /** @var class-string<Model> $model */
            $model = self::OWNER_MODELS[$ownerType];
            $owner = $model::whereKey($ownerId)->lockForUpdate()->first();
            if ($owner === null) {
                throw ValidationException::withMessages(['owner_id' => 'This record does not exist.']);
            }
            self::assertContractOpen($owner);

            $count = FleetDocument::where('owner_type', $ownerType)->where('owner_id', $ownerId)->count();
            if ($count >= self::MAX_PER_OWNER) {
                throw ValidationException::withMessages(['file' => 'A record can have at most 20 documents.']);
            }

            $stream = fopen($file->getRealPath(), 'rb');
            try {
                $disk->writeStream($path, $stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
            // The row may still fail (or the transaction roll back): never leave the new file behind.
            DB::afterRollBack(fn () => $disk->delete($path));

            return FleetDocument::create([
                'owner_type' => $ownerType,
                'owner_id' => $ownerId,
                'kind' => $kind,
                'original_name' => self::cleanName($file->getClientOriginalName(), $ext),
                'mime' => $mime,
                'size_bytes' => (int) $file->getSize(),
                'path' => $path,
                'uploaded_by' => $userId,
            ]);
        });
    }

    /**
     * A contract version's documents change only while it is `issued`: once approved or superseded,
     * its signed copy is part of the record. The caller holds the version's row lock.
     */
    private static function assertContractOpen(?Model $owner): void
    {
        if ($owner instanceof RentalContract && $owner->status !== 'issued') {
            throw ValidationException::withMessages(['file' => $owner->status === 'approved'
                ? 'This contract version is approved: its documents can no longer change.'
                : 'This contract version is superseded: its documents can no longer change.']);
        }
    }

    /** Deletes one document: the row now, the file once the surrounding transaction commits. */
    public function delete(FleetDocument $document): void
    {
        DB::transaction(function () use ($document) {
            if ($document->owner_type === 'contract') {
                // Same lock as approval: a delete and an approval of the version cannot interleave.
                self::assertContractOpen(RentalContract::whereKey($document->owner_id)->lockForUpdate()->first());
            }
            $path = $document->path;
            $document->delete();
            self::deleteFilesAfterCommit([$path]);
        });
    }

    /**
     * Deletes every document of an owner: rows now, files once the surrounding transaction commits.
     * Must run inside the caller's transaction: the owner row is locked first (as store() does), so an
     * upload racing the owner's delete either commits before this reads the rows or waits and then
     * finds no owner; no orphan document is left either way.
     */
    public static function deleteFor(string $ownerType, int $ownerId): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('FleetDocuments::deleteFor() must run inside a transaction.');
        }
        $model = self::OWNER_MODELS[$ownerType] ?? throw new \InvalidArgumentException("Unknown owner type {$ownerType}.");
        $model::whereKey($ownerId)->lockForUpdate()->first();

        $query = FleetDocument::where('owner_type', $ownerType)->where('owner_id', $ownerId);
        $paths = (clone $query)->pluck('path')->all();
        if ($paths === []) {
            return;
        }

        $query->delete();
        self::deleteFilesAfterCommit($paths);
    }

    /** @param list<string> $paths */
    private static function deleteFilesAfterCommit(array $paths): void
    {
        DB::afterCommit(function () use ($paths) {
            try {
                Storage::disk(self::DISK)->delete($paths);
            } catch (\Throwable $e) {
                // The rows are gone; a leftover file is unreachable. Report, never fail the request.
                report($e);
            }
        });
    }

    /**
     * The original name as kept in the row: no path, no control characters, quotes or separators,
     * at most 255 characters, never empty.
     */
    public static function cleanName(string $name, string $ext): string
    {
        $name = (string) preg_replace('/[\x00-\x1F\x7F"\\\\\/]+/u', '', $name);
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if ($name === '' || ! mb_check_encoding($name, 'UTF-8')) {
            $name = 'document.'.$ext;
        }

        return mb_substr($name, 0, 255);
    }
}
