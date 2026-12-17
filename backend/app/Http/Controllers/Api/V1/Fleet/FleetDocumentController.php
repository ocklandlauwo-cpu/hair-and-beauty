<?php

namespace App\Http\Controllers\Api\V1\Fleet;

use App\Http\Controllers\Controller;
use App\Models\FleetDocument;
use App\Services\Fleet\FleetDocuments;
use App\Support\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Private fleet documents. Reads need fleet.view (route middleware); writes need the owner type's
 * permission (fleet.manage for vehicles, drivers.manage for drivers and guarantors), checked here.
 * Documents of another business are invisible (scope + RLS) and answer 404.
 */
class FleetDocumentController extends Controller
{
    public function __construct(private readonly FleetDocuments $documents) {}

    public static function present(FleetDocument $d): array
    {
        return [
            'id' => $d->id,
            'kind' => $d->kind,
            'original_name' => $d->original_name,
            'mime' => $d->mime,
            'size_bytes' => $d->size_bytes,
            'created_at' => $d->created_at?->toIso8601String(),
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'owner_type' => ['required', 'string', Rule::in(FleetDocument::OWNER_TYPES)],
            'owner_id' => ['required', 'integer', 'min:1'],
        ]);
        if ($denied = self::deniedRead($request, $data['owner_type'])) {
            return $denied;
        }
        $this->assertOwner($data['owner_type'], (int) $data['owner_id']);

        $docs = FleetDocument::where('owner_type', $data['owner_type'])->where('owner_id', $data['owner_id'])
            ->orderBy('id')->get();

        return response()->json(['data' => $docs->map(fn ($d) => self::present($d))->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $type = $request->validate([
            'owner_type' => ['required', 'string', Rule::in(FleetDocument::OWNER_TYPES)],
        ])['owner_type'];

        $permission = FleetDocuments::writePermission($type);
        if (! Permissions::has($request->user(), $permission)) {
            return Permissions::deniedResponse($permission);
        }

        $data = $request->validate([
            'owner_id' => ['required', 'integer', 'min:1'],
            'kind' => ['required', 'string', Rule::in(FleetDocument::KINDS_FOR[$type])],
            // mimes/mimetypes are checked against the detected content type, not the client's claim.
            'file' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'mimetypes:'.implode(',', array_keys(FleetDocuments::MIMES)), 'max:'.FleetDocuments::MAX_KB],
        ], [
            'kind.in' => 'This kind of document is not allowed here.',
            'file.mimes' => 'The file must be a JPG, PNG, WebP or PDF.',
            'file.mimetypes' => 'The file must be a JPG, PNG, WebP or PDF.',
            'file.max' => 'The file must not be larger than 5 MB.',
        ]);
        $this->assertOwner($type, (int) $data['owner_id']);

        $doc = $this->documents->store($type, (int) $data['owner_id'], $data['kind'], $request->file('file'), $request->user()?->id);

        return response()->json(['data' => self::present($doc)], 201);
    }

    public function file(Request $request, int $id): Response
    {
        $doc = FleetDocument::findOrFail($id);
        if ($denied = self::deniedRead($request, $doc->owner_type)) {
            return $denied;
        }
        $disk = Storage::disk(FleetDocuments::DISK);
        if (! $disk->exists($doc->path)) {
            abort(404);
        }

        $response = new StreamedResponse(function () use ($disk, $doc) {
            $stream = $disk->readStream($doc->path);
            fpassthru($stream);
            if (is_resource($stream)) {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $doc->mime,
            'Content-Disposition' => self::disposition($doc->original_name),
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Content-Length', (string) $disk->size($doc->path));

        return $response;
    }

    public function destroy(Request $request, int $id): Response
    {
        $doc = FleetDocument::findOrFail($id);

        $permission = FleetDocuments::writePermission($doc->owner_type);
        if (! Permissions::has($request->user(), $permission)) {
            return Permissions::deniedResponse($permission);
        }

        $this->documents->delete($doc);

        return response()->noContent();
    }

    /** 422 on owner_id unless the owner exists in this business. */
    /** A 403 when the owner type needs a read permission (besides fleet.view) the user lacks. */
    private static function deniedRead(Request $request, string $ownerType): ?JsonResponse
    {
        $permission = FleetDocuments::readPermission($ownerType);

        return $permission !== null && ! Permissions::has($request->user(), $permission)
            ? Permissions::deniedResponse($permission)
            : null;
    }

    private function assertOwner(string $type, int $id): void
    {
        if (! FleetDocuments::ownerExists($type, $id)) {
            throw ValidationException::withMessages(['owner_id' => 'This record does not exist.']);
        }
    }

    /** `inline` with the original name; CR/LF, quotes and separators removed, plus an ASCII fallback. */
    public static function disposition(string $name): string
    {
        $clean = trim((string) preg_replace('/[\x00-\x1F\x7F"\\\\\/%]+/', '', $name));
        if ($clean === '' || ! mb_check_encoding($clean, 'UTF-8')) {
            $clean = 'document';
        }
        $fallback = trim((string) preg_replace('/[^\x20-\x7E]+/', '_', Str::ascii($clean)));
        $fallback = str_replace(['"', '\\', '/', '%'], '', $fallback);
        if ($fallback === '') {
            $fallback = 'document';
        }

        return HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_INLINE, $clean, $fallback);
    }
}
