<?php

namespace App\Services;

use App\Exceptions\EntityTooLargeException;
use App\Exceptions\ValidationFailedException;
use CodeIgniter\HTTP\Files\UploadedFile;

/**
 * ImageService
 *
 * Handles secure image uploads: MIME & extension validation, GD re-encoding
 * (stripping EXIF metadata and embedded scripts), resizing, and thumbnail generation.
 */
class ImageService
{
    protected array $allowedMimes = [
        'image/jpeg',
        'image/png',
        'image/webp',
    ];

    protected array $allowedExtensions = [
        'jpg',
        'jpeg',
        'png',
        'webp',
    ];

    protected int $maxSizeBytes;

    public function __construct()
    {
        $maxMb = (int) env('UPLOAD_MAX_MB', 5);
        $this->maxSizeBytes = max(1, $maxMb) * 1024 * 1024;
    }

    /** Deletes a stored public upload; only files that resolve inside public/uploads are ever touched (SEC-10). */
    public static function unlinkPublicUpload(?string $relative): void
    {
        if ($relative === null || $relative === '') {
            return;
        }
        $root = realpath(FCPATH . 'uploads');
        $abs  = realpath(FCPATH . ltrim($relative, '/'));
        if ($root !== false && $abs !== false && str_starts_with($abs, $root . DIRECTORY_SEPARATOR) && is_file($abs)) {
            @unlink($abs);
        }
    }

    public const VARIANT_WIDTHS = [480, 960, 1600];
    private const EXT_BY_MIME = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    /**
     * Processes and stores a product image. The upload is decoded ONCE (EXIF orientation applied, then
     * metadata dropped by re-encoding) and every file is derived from that in-memory image:
     * main (max 1600px), 400px thumb, 4:3 JPEG card, WebP width variants and a WebP card.
     * The file extension comes from the real MIME type. If anything fails, files already written are removed.
     *
     * @return array{path: string, thumb_path: string, card_path: string, variants: ?string, width: int, height: int, bytes: int}
     * @throws ValidationFailedException
     */
    public function storeProductImage(UploadedFile $file, string $subdir = 'products'): array
    {
        $this->validateFile($file);
        if (!in_array($subdir, ['products', 'media'], true)) {
            throw new \InvalidArgumentException('unsupported upload folder');
        }

        $uploadDir = FCPATH . 'uploads/' . $subdir;
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        [$img, $mime, $w, $h] = $this->openGd($file->getTempName(), 'image', true);
        $ext      = self::EXT_BY_MIME[$mime] ?? 'jpg';
        $baseName = bin2hex(random_bytes(16));
        $written  = [];
        try {
            $put = function (string $name, \GdImage $gd, string $fmt) use ($uploadDir, $subdir, &$written): string {
                $target = $uploadDir . '/' . $name;
                $written[] = $target;
                if (!$this->encode($gd, $target, $fmt)) {
                    throw new ValidationFailedException(['image' => 'تعذّر حفظ الصورة، يرجى المحاولة مرة أخرى.']);
                }

                return 'uploads/' . $subdir . '/' . $name;
            };
            $fmt = $ext === 'jpg' ? 'jpeg' : $ext;
            $main = $this->scale($img, $w, $h, 1600, 1600, $mime);
            $thumb = $this->scale($img, $w, $h, 400, 400, $mime);
            $result = [
                'path'       => $put("{$baseName}.{$ext}", $main, $fmt),
                'thumb_path' => $put("{$baseName}_thumb.{$ext}", $thumb, $fmt),
            ];
            imagedestroy($main);
            imagedestroy($thumb);
            $card = $this->cropCard($img, $w, $h, 640, 480, 0.5, 0.5);
            $result['card_path'] = $put("{$baseName}_card.jpg", $card, 'jpeg');
            imagedestroy($card);

            $variants = [];
            foreach ($this->variantsFrom($img, $w, $h, $uploadDir, $baseName, null, null, $written) as $k => $name) {
                $variants[$k] = 'uploads/' . $subdir . '/' . $name;
            }
            $result['variants'] = $variants === [] ? null : json_encode($variants);
            $result['width']    = $w;
            $result['height']   = $h;
            $result['bytes']    = (int) array_sum(array_map(static fn (string $f): int => (int) @filesize($f), $written));
        } catch (\Throwable $e) {
            foreach ($written as $f) {
                @unlink($f);
            }
            throw $e;
        } finally {
            imagedestroy($img);
        }

        return $result;
    }

    /**
     * WebP width variants plus a 640x480 WebP card around the focal point, from a file on disk (backfill,
     * focal edits). Decodes once. Returns paths relative to FCPATH, or [] when GD/WebP or the file is unusable.
     *
     * @return array<string,string>
     */
    public function makeVariants(string $sourcePath, string $dir, string $baseName, ?float $fx = null, ?float $fy = null): array
    {
        if (!function_exists('imagewebp')) {
            return [];
        }
        $opened = $this->openGd($sourcePath, 'image', false);
        if ($opened === null) {
            return [];
        }
        [$img, , $w, $h] = $opened;
        $written = [];
        try {
            $rel = trim(str_replace(rtrim(FCPATH, '/'), '', rtrim($dir, '/')), '/');

            return array_map(static fn (string $n) => $rel . '/' . $n, $this->variantsFrom($img, $w, $h, $dir, $baseName, $fx, $fy, $written));
        } finally {
            imagedestroy($img);
        }
    }

    /**
     * Writes the variants of an already decoded image. Widths larger than the source are skipped (never
     * upscaled); a source narrower than the smallest width gets one variant named by its real width.
     * The WebP card is skipped when the source is smaller than the card (it would be an upscale): clients
     * then use card_path. Returns file names (not paths) keyed w{N}/card_webp.
     *
     * @param list<string> $written collects every file written (for cleanup)
     * @return array<string,string>
     */
    private function variantsFrom(\GdImage $img, int $w, int $h, string $dir, string $baseName, ?float $fx, ?float $fy, array &$written): array
    {
        if (!function_exists('imagewebp')) {
            return [];
        }
        $out = [];
        $widths = array_values(array_filter(self::VARIANT_WIDTHS, static fn (int $x) => $x <= $w));
        if ($widths === []) {
            $widths = [$w];
        }
        foreach ($widths as $tw) {
            $name = "{$baseName}_{$tw}.webp";
            $g = $this->scale($img, $w, $h, $tw, $tw * 4, 'image/webp');
            $written[] = $dir . '/' . $name;
            if ($this->encode($g, $dir . '/' . $name, 'webp')) {
                $out['w' . $tw] = $name;
            }
            imagedestroy($g);
        }
        if ($w >= 640 && $h >= 480) {
            $card = $this->cropCard($img, $w, $h, 640, 480, self::clamp01($fx), self::clamp01($fy));
            $name = "{$baseName}_card.webp";
            $written[] = $dir . '/' . $name;
            if ($this->encode($card, $dir . '/' . $name, 'webp')) {
                $out['card_webp'] = $name;
            }
            imagedestroy($card);
        }

        return $out;
    }

    /**
     * Re-crops the 4:3 cards of a stored image around a focal point (0..1, clamped) from the stored
     * original and saves the point. Rebuilds the COMPLETE variant set (so a not-yet-backfilled image is
     * never left with a partial map).
     */
    public function applyFocalPoint(object $image, ?float $fx, ?float $fy): bool
    {
        $fx = $fx === null ? null : self::clamp01($fx);
        $fy = $fy === null ? null : self::clamp01($fy);
        $src = FCPATH . ltrim((string) $image->path, '/');
        $upd = ['focal_x' => $fx, 'focal_y' => $fy];
        // Library-backed images share their files with media_assets: only the focal values are stored.
        if (is_file($src) && empty($image->media_id)) {
            $base = pathinfo($src, PATHINFO_FILENAME);
            $dir  = dirname($src);
            if ($this->makeCard($src, $dir . '/' . $base . '_card.jpg', 640, 480, self::clamp01($fx), self::clamp01($fy))) {
                $upd['card_path'] = 'uploads/products/' . $base . '_card.jpg';
            }
            $v = $this->makeVariants($src, $dir, $base, $fx, $fy);
            if ($v !== []) {
                $upd['variants'] = json_encode($v);
            }
        }

        return (bool) (new \App\Models\ProductImageModel())->update((int) $image->id, $upd);
    }

    public static function clamp01(?float $v): float
    {
        return $v === null ? 0.5 : max(0.0, min(1.0, $v));
    }

    /**
     * Stores a promotion banner (re-encoded with GD, max 1600px wide) in public/uploads/promos/.
     */
    public function storePromoImage(UploadedFile $file): string
    {
        $this->validateFile($file);
        $dir = FCPATH . 'uploads/promos';
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $ext = strtolower($file->getExtension());
        $ext = $ext === 'jpeg' ? 'jpg' : $ext;
        $name = bin2hex(random_bytes(16)) . '.' . $ext;
        $this->reencodeAndResize($file->getTempName(), $dir . '/' . $name, 1600, 1600);

        return 'uploads/promos/' . $name;
    }

    /**
     * 4:3 "cover" crop (default 640x480, centered or around a focal point 0..1) saved as JPEG (or WebP when the
     * target ends in .webp). Product cards show this crop so photos fill the tile instead of floating letterboxed.
     * Returns false (and writes nothing) when GD cannot read the file; callers fall back to the original.
     */
    public function makeCard(string $sourcePath, string $targetPath, int $w = 640, int $h = 480, float $fx = 0.5, float $fy = 0.5): bool
    {
        $opened = $this->openGd($sourcePath, 'image', false);
        if ($opened === null) {
            return false;
        }
        [$src, , $sw, $sh] = $opened;
        $dst = $this->cropCard($src, $sw, $sh, $w, $h, $fx, $fy);
        $ok = $this->encode($dst, $targetPath, str_ends_with(strtolower($targetPath), '.webp') ? 'webp' : 'jpeg');
        imagedestroy($src);
        imagedestroy($dst);

        return $ok;
    }

    protected function cropCard(\GdImage $src, int $sw, int $sh, int $w, int $h, float $fx, float $fy): \GdImage
    {
        $scale = max($w / $sw, $h / $sh);
        $cw = (int) min($sw, round($w / $scale));
        $ch = (int) min($sh, round($h / $scale));
        $cx = (int) max(0, min($sw - $cw, round($fx * $sw - $cw / 2)));
        $cy = (int) max(0, min($sh - $ch, round($fy * $sh - $ch / 2)));
        $dst = imagecreatetruecolor($w, $h);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255)); // flatten transparency on white
        imagecopyresampled($dst, $src, 0, 0, $cx, $cy, $w, $h, $cw, $ch);

        return $dst;
    }

    /**
     * Processes and stores a private payment proof image in writable/uploads/proofs/.
     * Validates by real finfo MIME type, never by client filename/extension.
     *
     * @return string Relative file path
     * @throws ValidationFailedException|EntityTooLargeException
     */
    public function storePaymentProof(UploadedFile $file): string
    {
        $extension = $this->validateProofFile($file);

        $uploadDir = WRITEPATH . 'uploads/proofs';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0700, true);
        }

        $fileName = bin2hex(random_bytes(20)) . '.' . $extension;
        $destPath = $uploadDir . '/' . $fileName;

        // Re-encode with GD to strip EXIF and prevent execution (falls back to direct copy if GD fails)
        $this->reencodeAndResize($file->getTempName(), $destPath, 2000, 2000, 'proof_image');

        return 'uploads/proofs/' . $fileName;
    }

    /**
     * Alias for storePaymentProof
     */
    public function savePaymentProof(UploadedFile $file): string
    {
        return $this->storePaymentProof($file);
    }

    /**
     * Validates payment proof upload size and real finfo MIME type.
     * Accepts files without extensions (e.g. filename "blob" or "receipt").
     *
     * @return string Normalized extension ('jpg', 'png', 'webp') derived from real MIME.
     * @throws ValidationFailedException|EntityTooLargeException
     */
    public function validateProofFile(UploadedFile $file): string
    {
        $isValid = $file->isValid() || (ENVIRONMENT === 'testing' && $file->getError() === UPLOAD_ERR_OK && file_exists($file->getTempName()));
        if (!$isValid) {
            $err = $file->getError();
            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                throw new EntityTooLargeException('حجم الملف أكبر من المسموح، صغّر الصورة وحاول مرة أخرى');
            }
            throw new ValidationFailedException(['proof_image' => 'الملف ليس صورة صالحة. ارفع صورة JPG أو PNG أو WebP.'], 'الملف ليس صورة صالحة. ارفع صورة JPG أو PNG أو WebP.');
        }

        if ($file->getSize() > $this->maxSizeBytes) {
            throw new EntityTooLargeException('حجم الملف أكبر من المسموح، صغّر الصورة وحاول مرة أخرى');
        }

        // Check real MIME type using FileInfo, never relying on client-supplied extension
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $realMime = $finfo->file($file->getTempName());

        if (!in_array($realMime, $this->allowedMimes, true)) {
            throw new ValidationFailedException(['proof_image' => 'الملف ليس صورة صالحة. ارفع صورة JPG أو PNG أو WebP.'], 'الملف ليس صورة صالحة. ارفع صورة JPG أو PNG أو WebP.');
        }

        return match ($realMime) {
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
            default      => 'jpg',
        };
    }

    /**
     * Validates product image upload size, real MIME type via finfo, and extension.
     */
    protected function validateFile(UploadedFile $file): void
    {
        $isValid = $file->isValid() || (ENVIRONMENT === 'testing' && $file->getError() === UPLOAD_ERR_OK && file_exists($file->getTempName()));
        if (!$isValid) {
            $err = $file->getError();
            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                throw new EntityTooLargeException('حجم الملف أكبر من المسموح، صغّر الصورة وحاول مرة أخرى');
            }
            throw new ValidationFailedException(['image' => 'فشل في رفع الملف: ' . $file->getErrorString()]);
        }

        if ($file->getSize() > $this->maxSizeBytes) {
            throw new EntityTooLargeException('حجم الملف أكبر من المسموح، صغّر الصورة وحاول مرة أخرى');
        }

        // Check real MIME type using FileInfo
        $finfo    = new \finfo(FILEINFO_MIME_TYPE);
        $realMime = $finfo->file($file->getTempName());

        if (!in_array($realMime, $this->allowedMimes, true)) {
            throw new ValidationFailedException(['image' => 'نوع الملف غير مدعوم، يرجى رفع صورة بصيغة JPG أو PNG أو WebP']);
        }

        $ext = strtolower($file->getExtension());
        if (!in_array($ext, $this->allowedExtensions, true)) {
            throw new ValidationFailedException(['image' => 'امتداد الملف غير مسموح به']);
        }
    }

    /**
     * Reads image dimensions WITHOUT decoding, rejects oversized pixel counts (decompression bombs) and
     * images that would not fit in the PHP memory limit, then re-encodes with GD (strips EXIF and any payload).
     * There is deliberately no "copy the original" fallback: a file GD cannot decode is rejected, never stored as-is.
     */
    protected function reencodeAndResize(string $sourcePath, string $targetPath, int $maxWidth, int $maxHeight, string $field = 'image', bool $forceWebp = false): void
    {
        [$src, $mime, $w, $h] = $this->openGd($sourcePath, $field, true);
        $dst = $this->scale($src, $w, $h, $maxWidth, $maxHeight, $mime);
        $fmt = $forceWebp ? 'webp' : match ($mime) {
            'image/png'  => 'png',
            'image/webp' => 'webp',
            default      => 'jpeg',
        };
        $saved = $this->encode($dst, $targetPath, $fmt);
        imagedestroy($src);
        imagedestroy($dst);
        if (!$saved) {
            log_message('error', 'GD failed to write re-encoded {mime} image; rejected.', ['mime' => $mime]);
            @unlink($targetPath);
            throw new ValidationFailedException([$field => 'تعذّر حفظ الصورة، يرجى المحاولة مرة أخرى.'], 'تعذّر حفظ الصورة، يرجى المحاولة مرة أخرى.');
        }
    }

    /**
     * Decodes an image once: validates it, applies the EXIF orientation of JPEGs (phone photos) and returns
     * [GdImage, mime, width, height] of the upright image. $strict=true throws 422s with the field name;
     * false returns null instead.
     *
     * @return array{0:\GdImage,1:string,2:int,3:int}|null
     */
    protected function openGd(string $path, string $field, bool $strict): ?array
    {
        $reject = static function (string $msg) use ($field, $strict): ?array {
            if ($strict) {
                throw new ValidationFailedException([$field => $msg], $msg);
            }

            return null;
        };
        $info = @getimagesize($path);
        if (!$info || empty($info[0]) || empty($info[1])) {
            return $reject('تعذّرت قراءة الصورة، يرجى رفع صورة بصيغة JPG أو PNG أو WebP.');
        }
        $w = (int) $info[0];
        $h = (int) $info[1];
        // GD keeps ~4 bytes/pixel plus working copies: refuse what cannot fit before decoding (a fatal OOM is not catchable)
        $maxPixels = max(1, (int) env('UPLOAD_MAX_PIXELS', 24_000_000));
        if ($w * $h > $maxPixels || $w * $h * 5 > self::memoryHeadroom()) {
            return $reject('أبعاد الصورة كبيرة جداً، يرجى رفع صورة أصغر.');
        }
        if (!extension_loaded('gd')) {
            log_message('critical', 'GD extension is not loaded; image uploads are rejected.');
            return $reject('تعذّرت معالجة الصورة على الخادم حالياً، يرجى المحاولة لاحقاً.');
        }
        $mime = (string) $info['mime'];
        $img = match ($mime) {
            'image/jpeg' => function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($path) : null,
            'image/png'  => function_exists('imagecreatefrompng') ? @imagecreatefrompng($path) : null,
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : null,
            default      => null,
        };
        if (!$img) {
            log_message('warning', 'GD could not decode an uploaded {mime} image; rejected.', ['mime' => $mime]);
            return $reject('تعذّرت قراءة الصورة، يرجى رفع صورة بصيغة JPG أو PNG أو WebP.');
        }
        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            $o = (int) (@exif_read_data($path)['Orientation'] ?? 1);
            $angle = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0;
            if ($angle !== 0) {
                $rot = imagerotate($img, $angle, 0);
                if ($rot) {
                    imagedestroy($img);
                    $img = $rot;
                    [$w, $h] = [imagesx($img), imagesy($img)];
                }
            }
        }

        return [$img, $mime, $w, $h];
    }

    /** Bytes still available to this request under memory_limit (PHP_INT_MAX when unlimited). */
    private static function memoryHeadroom(): int
    {
        $raw = trim((string) ini_get('memory_limit'));
        if ($raw === '' || $raw === '-1') {
            return PHP_INT_MAX;
        }
        $n = (int) $raw;
        $n *= match (strtolower(substr($raw, -1))) {
            'g' => 1024 ** 3,
            'm' => 1024 ** 2,
            'k' => 1024,
            default => 1,
        };

        return max(0, $n - memory_get_usage(true));
    }

    /** Aspect-preserving downscale (never upscales). Transparency is kept for PNG/WebP sources. */
    protected function scale(\GdImage $src, int $sw, int $sh, int $maxW, int $maxH, string $mime): \GdImage
    {
        $ratio = min($maxW / $sw, $maxH / $sh, 1.0);
        $dw = max(1, (int) round($sw * $ratio));
        $dh = max(1, (int) round($sh * $ratio));
        $dst = imagecreatetruecolor($dw, $dh);
        if ($mime === 'image/png' || $mime === 'image/webp') {
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            imagefilledrectangle($dst, 0, 0, $dw, $dh, imagecolorallocatealpha($dst, 255, 255, 255, 127));
        }
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $dw, $dh, $sw, $sh);

        return $dst;
    }

    protected function encode(\GdImage $gd, string $target, string $fmt): bool
    {
        return match ($fmt) {
            'png'   => function_exists('imagepng') && @imagepng($gd, $target, 8),
            'webp'  => function_exists('imagewebp') ? @imagewebp($gd, $target, 80) : (function_exists('imagejpeg') && @imagejpeg($gd, $target, 85)),
            default => function_exists('imagejpeg') && @imagejpeg($gd, $target, 85),
        };
    }
}
