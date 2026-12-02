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
 * (stored as uploaded otherwise); ones declaring more than MAX_DECODE_SIDE / MAX_DECODE_PIXELS are
 * refused. SVGs must pass an element/attribute allowlist; the stored file is the re-serialised XML.
 */
class BusinessLogo
{
    public const MAX_SIDE = 512;

    public const MAX_KB = 1024;

    public const MIMES = 'png,jpg,jpeg,webp,svg';

    /** Raster uploads declaring more than this are refused before decoding (decompression bombs). */
    public const MAX_DECODE_SIDE = 4096;

    public const MAX_DECODE_PIXELS = 16_000_000;

    /** Every element of an uploaded SVG must be in the SVG namespace. */
    private const SVG_NS = 'http://www.w3.org/2000/svg';

    private const XLINK_NS = 'http://www.w3.org/1999/xlink';

    private const XML_NS = 'http://www.w3.org/XML/1998/namespace';

    private const SVG_ELEMENTS = [
        'svg', 'g', 'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'text', 'tspan',
        'defs', 'linearGradient', 'radialGradient', 'stop', 'clipPath', 'mask', 'title', 'desc', 'use',
        'symbol', 'pattern',
    ];

    /** Presentation and geometry attributes (no namespace); font-* is allowed too. href is checked separately. */
    private const SVG_ATTRIBUTES = [
        'id', 'class', 'd', 'x', 'y', 'width', 'height', 'viewBox', 'fill', 'stroke', 'stroke-width',
        'stroke-linecap', 'stroke-linejoin', 'stroke-miterlimit', 'stroke-dasharray', 'stroke-dashoffset',
        'stroke-opacity', 'transform', 'cx', 'cy', 'r', 'rx', 'ry', 'fx', 'fy', 'points', 'x1', 'y1', 'x2', 'y2',
        'dx', 'dy', 'offset', 'stop-color', 'stop-opacity', 'opacity', 'fill-opacity', 'fill-rule', 'clip-rule',
        'text-anchor', 'dominant-baseline', 'letter-spacing', 'gradientUnits', 'gradientTransform', 'spreadMethod',
        'preserveAspectRatio', 'version', 'clip-path', 'clipPathUnits', 'mask', 'maskUnits', 'maskContentUnits',
        'patternUnits', 'patternContentUnits', 'patternTransform', 'display', 'visibility',
    ];

    /**
     * Test seam: replaces function_exists() for the GD functions this class and dompdf need.
     *
     * @var (\Closure(string): bool)|null
     */
    public static ?\Closure $gdProbe = null;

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
            // Decompression bomb: refuse huge declared dimensions before GD decodes anything.
            if ($info[0] < 1 || $info[1] < 1 || $info[0] > self::MAX_DECODE_SIDE || $info[1] > self::MAX_DECODE_SIDE
                || $info[0] * $info[1] > self::MAX_DECODE_PIXELS) {
                return null;
            }
            $ext = $ext === 'jpeg' ? 'jpg' : $ext;
            [$contents, $resized] = self::fitRaster($contents, $ext, $info[0], $info[1]);
        }

        $disk = Storage::disk('public');
        $path = 'logos/'.$business->id.'-'.Str::random(16).'.'.$ext;
        $disk->put($path, $contents);

        try {
            $old = $this->swapPath($business, $path);
        } catch (\Throwable $e) {
            $disk->delete($path);

            throw $e;
        }

        if ($old !== null && $old !== $path && self::ownedBy($business, $old)) {
            $disk->delete($old);
        }

        return ['path' => $path, 'resized' => $resized];
    }

    /** Removes $business's logo (file and setting). A business with no logo is a no-op. */
    public function delete(Business $business): void
    {
        $old = $this->swapPath($business, null);
        if ($old !== null && self::ownedBy($business, $old)) {
            Storage::disk('public')->delete($old);
        }
    }

    /**
     * The logo as a data URI for dompdf, or null so the PDF shows the name only: no logo, file
     * missing, an SVG (dompdf's SVG support is partial), or a PNG/WebP when the GD functions
     * dompdf needs for it are missing (it would throw). JPEG needs no GD.
     */
    public static function pdfDataUri(?Business $business): ?string
    {
        try {
            $path = $business?->logoPath();
            if ($path === null) {
                return null;
            }

            [$mime, $needs] = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
                'jpg', 'jpeg' => ['image/jpeg', []],
                'png' => ['image/png', ['imagecreatefrompng']],
                'webp' => ['image/webp', ['imagecreatefromwebp', 'imagepng', 'imagecreatefrompng']],
                default => [null, []],
            };
            if ($mime === null) {
                return null;
            }
            foreach ($needs as $function) {
                if (! self::gdHas($function)) {
                    return null;
                }
            }

            $disk = Storage::disk('public');
            if (! $disk->exists($path)) {
                return null;
            }

            return 'data:'.$mime.';base64,'.base64_encode((string) $disk->get($path));
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Whether raster resizing is available (GD). */
    public static function canResize(): bool
    {
        return self::gdHas('imagecreatefromstring') && self::gdHas('imagecreatetruecolor');
    }

    private static function gdHas(string $function): bool
    {
        return self::$gdProbe !== null ? (bool) (self::$gdProbe)($function) : function_exists($function);
    }

    /** Only this business's own files under logos/ are ever deleted. */
    private static function ownedBy(Business $business, string $path): bool
    {
        return str_starts_with($path, 'logos/'.$business->id.'-')
            && ! str_contains($path, '..')
            && ! str_contains($path, '\\');
    }

    /**
     * The SVG re-serialised, or null when it is not a plain SVG document: a DOCTYPE, entities,
     * processing instructions, any element or attribute outside the allowlists (so no style, image,
     * a, script, foreignObject or event handlers), links other than #id, or url() other than url(#id).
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

        // Allowlist: SVG-namespace elements and plain presentation/geometry attributes only.
        foreach ($xpath->query('//*') as $element) {
            /** @var DOMElement $element */
            if ($element->namespaceURI !== self::SVG_NS || ! in_array($element->localName, self::SVG_ELEMENTS, true)) {
                return null;
            }

            foreach ($element->attributes as $attribute) {
                if (! self::allowedAttribute($attribute->namespaceURI, $attribute->localName, $attribute->value)) {
                    return null;
                }
            }
        }

        $out = $dom->saveXML($root);

        return $out === false ? null : $out;
    }

    private static function allowedAttribute(?string $namespace, string $name, string $value): bool
    {
        $squashed = self::squash(strtolower($value));
        if (str_contains($squashed, 'javascript:')) {
            return false;
        }

        if ($namespace === self::XML_NS) {
            return $name === 'space';
        }
        if ($namespace === self::XLINK_NS || ($namespace === null && $name === 'href')) {
            // Same-document references only (no data:, no external URLs).
            return $name === 'href' && preg_match('/^#[A-Za-z_][\w.\-]*$/', trim($value)) === 1;
        }
        if ($namespace !== null) {
            return false;
        }
        if (! in_array($name, self::SVG_ATTRIBUTES, true) && preg_match('/^font-[a-z-]+$/', $name) !== 1) {
            return false;
        }

        // url(...) only as exactly url(#id), e.g. fill="url(#gradient)".
        if (str_contains($squashed, 'url(') && preg_match('/^url\(#[A-Za-z_][\w.\-]*\)$/', trim($value)) !== 1) {
            return false;
        }

        return true;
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
        if ($ext === 'webp' && ! self::gdHas('imagewebp')) {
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
