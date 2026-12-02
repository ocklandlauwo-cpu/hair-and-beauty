<?php

namespace App\Services;

use App\Models\Business;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * A business's logo (Project 4): stored on the public disk under logos/{business_id}-{random}.{ext},
 * its path kept in businesses.settings.logo_path. Replacing or removing it deletes the old file.
 *
 * Raster images larger than MAX_SIDE on either side are scaled down to fit when GD is available
 * (stored as uploaded otherwise). SVGs are parsed and refused when they carry anything that could
 * run script from our origin; the stored file is the re-serialised XML.
 */
class BusinessLogo
{
    public const MAX_SIDE = 512;

    public const MAX_KB = 1024;

    public const MIMES = 'png,jpg,jpeg,webp,svg';

    /** Validation rules for the upload field `logo`. */
    public static function rules(): array
    {
        return ['logo' => ['required', 'file', 'mimes:'.self::MIMES, 'max:'.self::MAX_KB]];
    }

    /**
     * Stores $file as $business's logo and deletes the previous file.
     *
     * @return array{path: string, resized: bool}|null null when the file is not an acceptable image (invalid_logo)
     */
    public function store(Business $business, UploadedFile $file): ?array
    {
        $contents = (string) file_get_contents($file->getRealPath());
        $ext = strtolower((string) $file->guessExtension());
        $resized = false;

        if ($ext === 'svg') {
            $contents = self::sanitiseSvg($contents);
            if ($contents === null) {
                return null;
            }
        } else {
            $info = @getimagesizefromstring($contents);
            $types = ['png' => IMAGETYPE_PNG, 'jpg' => IMAGETYPE_JPEG, 'jpeg' => IMAGETYPE_JPEG, 'webp' => IMAGETYPE_WEBP];
            if ($info === false || ! isset($types[$ext]) || $info[2] !== $types[$ext]) {
                return null;
            }
            $ext = $ext === 'jpeg' ? 'jpg' : $ext;
            [$contents, $resized] = self::fitRaster($contents, $ext, $info[0], $info[1]);
        }

        $path = 'logos/'.$business->id.'-'.Str::random(16).'.'.$ext;
        Storage::disk('public')->put($path, $contents);

        $old = $this->swapPath($business, $path);
        if ($old !== null && $old !== $path && str_starts_with($old, 'logos/')) {
            Storage::disk('public')->delete($old);
        }

        return ['path' => $path, 'resized' => $resized];
    }

    /** Removes $business's logo (file and setting). A business with no logo is a no-op. */
    public function delete(Business $business): void
    {
        $old = $this->swapPath($business, null);
        if ($old !== null && str_starts_with($old, 'logos/')) {
            Storage::disk('public')->delete($old);
        }
    }

    /**
     * The logo as a data URI for dompdf, or null (no logo, file missing, or an SVG: dompdf's SVG
     * support is partial, so PDFs show the name only for SVG logos).
     */
    public static function pdfDataUri(?Business $business): ?string
    {
        $path = $business?->logoPath();
        if ($path === null || str_ends_with(strtolower($path), '.svg')) {
            return null;
        }

        $disk = Storage::disk('public');
        if (! $disk->exists($path)) {
            return null;
        }

        $mime = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };

        return 'data:'.$mime.';base64,'.base64_encode((string) $disk->get($path));
    }

    /** Whether raster resizing is available (GD). */
    public static function canResize(): bool
    {
        return extension_loaded('gd') && function_exists('imagecreatefromstring');
    }

    /**
     * The SVG re-serialised, or null when it is not a plain SVG document or carries script,
     * foreignObject, event handlers, external/javascript links, a DOCTYPE or entities.
     */
    public static function sanitiseSvg(string $svg): ?string
    {
        $lower = strtolower($svg);
        if (str_contains($lower, '<!entity') || str_contains($lower, '<!doctype') || str_contains(self::squash($lower), 'javascript:')) {
            return null;
        }

        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            // No LIBXML_NOENT (entities are not substituted) and no network access.
            $loaded = $dom->loadXML($svg, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $root = $dom->documentElement;
        if (! $loaded || $dom->doctype !== null || ! $root instanceof DOMElement || strtolower($root->localName) !== 'svg') {
            return null;
        }

        $xpath = new DOMXPath($dom);
        // Processing instructions, e.g. an xml-stylesheet one loading an external stylesheet.
        if ($xpath->query('//processing-instruction()')->length > 0) {
            return null;
        }

        foreach ($xpath->query('//*') as $element) {
            /** @var DOMElement $element */
            if (in_array(strtolower($element->localName), ['script', 'foreignobject', 'handler', 'iframe', 'embed', 'object'], true)) {
                return null;
            }

            foreach ($element->attributes as $attribute) {
                $name = strtolower($attribute->localName);
                $value = self::squash(strtolower($attribute->value));

                if (str_starts_with($name, 'on') || str_contains($value, 'javascript:')) {
                    return null;
                }
                // href and xlink:href (localName "href"): same-document fragments and embedded images only.
                if ($name === 'href' && ! str_starts_with($value, '#') && ! str_starts_with($value, 'data:image/')) {
                    return null;
                }
                // <set>/<animate> rewriting a link or an event handler.
                if ($name === 'attributename' && ($value === 'href' || str_ends_with($value, ':href') || str_starts_with($value, 'on'))) {
                    return null;
                }
            }
        }

        $out = $dom->saveXML($root);

        return $out === false ? null : $out;
    }

    /** Lower-cased value without whitespace and control characters (browsers ignore them in URLs). */
    private static function squash(string $value): string
    {
        return (string) preg_replace('/[\x00-\x20]+/', '', $value);
    }

    /**
     * Scales a raster image down to fit MAX_SIDE x MAX_SIDE when GD is available.
     *
     * @return array{0: string, 1: bool} the contents and whether they were resized
     */
    private static function fitRaster(string $contents, string $ext, int $width, int $height): array
    {
        if (($width <= self::MAX_SIDE && $height <= self::MAX_SIDE) || ! self::canResize()) {
            return [$contents, false];
        }
        if ($ext === 'webp' && ! function_exists('imagewebp')) {
            return [$contents, false];
        }

        $source = @imagecreatefromstring($contents);
        if ($source === false) {
            return [$contents, false];
        }

        $scale = min(self::MAX_SIDE / $width, self::MAX_SIDE / $height);
        $w = max(1, (int) round($width * $scale));
        $h = max(1, (int) round($height * $scale));

        $target = imagecreatetruecolor($w, $h);
        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagefill($target, 0, 0, imagecolorallocatealpha($target, 0, 0, 0, 127));
        imagecopyresampled($target, $source, 0, 0, 0, 0, $w, $h, $width, $height);

        ob_start();
        $ok = match ($ext) {
            'png' => imagepng($target),
            'webp' => imagewebp($target, null, 90),
            default => imagejpeg($target, null, 90),
        };
        $out = (string) ob_get_clean();

        return $ok && $out !== '' ? [$out, true] : [$contents, false];
    }

    /** Sets settings.logo_path (null removes it) in one statement; returns the previous path. */
    private function swapPath(Business $business, ?string $path): ?string
    {
        return DB::transaction(function () use ($business, $path) {
            $old = DB::selectOne('SELECT settings->>\'logo_path\' AS path FROM businesses WHERE id = ? FOR UPDATE', [$business->id])?->path;

            if ($path === null) {
                DB::update("UPDATE businesses SET settings = settings - 'logo_path', updated_at = now() WHERE id = ?", [$business->id]);
            } else {
                DB::update(
                    "UPDATE businesses SET settings = settings || jsonb_build_object('logo_path', ?::text), updated_at = now() WHERE id = ?",
                    [$path, $business->id],
                );
            }

            $business->refresh();

            return is_string($old) && $old !== '' ? $old : null;
        });
    }
}
