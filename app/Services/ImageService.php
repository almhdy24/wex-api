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

    /**
     * Processes and stores a product image:
     * - Re-encodes with GD to strip EXIF data.
     * - Resizes to max 1600px width/height.
     * - Generates a 400px thumbnail.
     * - Saves into public/uploads/products/.
     *
     * @return array{path: string, thumb_path: string, card_path: string, variants: ?string}
     * @throws ValidationFailedException
     */
    public function storeProductImage(UploadedFile $file): array
    {
        $this->validateFile($file);

        $uploadDir = FCPATH . 'uploads/products';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        $extension = strtolower($file->getExtension());
        if ($extension === 'jpeg') {
            $extension = 'jpg';
        }

        $baseName  = bin2hex(random_bytes(16));
        $mainName  = $baseName . '.' . $extension;
        $thumbName = $baseName . '_thumb.' . $extension;

        $mainPath  = $uploadDir . '/' . $mainName;
        $thumbPath = $uploadDir . '/' . $thumbName;

        // Process with GD: Re-encode, resize main (max 1600px), create thumb (max 400px)
        $this->reencodeAndResize($file->getTempName(), $mainPath, 1600, 1600);
        $this->reencodeAndResize($file->getTempName(), $thumbPath, 400, 400);

        $cardName = $baseName . '_card.jpg';
        $this->makeCard($file->getTempName(), $uploadDir . '/' . $cardName);

        $variants = $this->makeVariants($file->getTempName(), $uploadDir, $baseName);

        return [
            'path'       => 'uploads/products/' . $mainName,
            'thumb_path' => 'uploads/products/' . $thumbName,
            'card_path'  => 'uploads/products/' . $cardName,
            'variants'   => $variants === [] ? null : json_encode($variants),
        ];
    }

    public const VARIANT_WIDTHS = [480, 960, 1600];

    /**
     * WebP width variants (never upscaled: widths above the source are skipped) plus a 640x480 WebP
     * card crop around the focal point. Written next to the original as {base}_{w}.webp / {base}_card.webp.
     * Returns relative paths keyed w480/w960/w1600/card_webp; [] when GD/WebP is unavailable.
     *
     * @return array<string,string>
     */
    public function makeVariants(string $sourcePath, string $dir, string $baseName, ?float $fx = null, ?float $fy = null): array
    {
        if (!extension_loaded('gd') || !function_exists('imagewebp')) {
            return [];
        }
        $info = @getimagesize($sourcePath);
        if (!$info || empty($info[0])) {
            return [];
        }
        $rel = trim(str_replace(rtrim(FCPATH, '/'), '', rtrim($dir, '/')), '/');
        $out = [];
        foreach (self::VARIANT_WIDTHS as $w) {
            if ($w > (int) $info[0] && $w !== self::VARIANT_WIDTHS[0]) {
                continue;
            }
            $name = "{$baseName}_{$w}.webp";
            try {
                $this->reencodeAndResize($sourcePath, $dir . '/' . $name, $w, $w * 4, 'image', true);
                $out['w' . $w] = $rel . '/' . $name;
            } catch (\Throwable) {
                // a failed variant is simply absent; clients fall back to the original
            }
        }
        $card = "{$baseName}_card.webp";
        if ($this->makeCard($sourcePath, $dir . '/' . $card, 640, 480, self::clamp01($fx), self::clamp01($fy))) {
            $out['card_webp'] = $rel . '/' . $card;
        }

        return $out;
    }

    /**
     * Re-crops the 4:3 card (JPEG and WebP) of a stored image around a focal point (0..1) and saves the
     * point. Works from the stored 1600px original, so repeated edits never degrade quality.
     */
    public function applyFocalPoint(object $image, ?float $fx, ?float $fy): bool
    {
        $src = FCPATH . ltrim((string) $image->path, '/');
        $model = new \App\Models\ProductImageModel();
        $upd = ['focal_x' => $fx, 'focal_y' => $fy];
        if (is_file($src)) {
            $base = pathinfo($src, PATHINFO_FILENAME);
            $dir  = dirname($src);
            $x = self::clamp01($fx);
            $y = self::clamp01($fy);
            if ($this->makeCard($src, $dir . '/' . $base . '_card.jpg', 640, 480, $x, $y)) {
                $upd['card_path'] = 'uploads/products/' . $base . '_card.jpg';
            }
            $v = json_decode((string) ($image->variants ?? ''), true);
            $v = is_array($v) ? $v : [];
            if (function_exists('imagewebp') && $this->makeCard($src, $dir . '/' . $base . '_card.webp', 640, 480, $x, $y)) {
                $v['card_webp'] = 'uploads/products/' . $base . '_card.webp';
                $upd['variants'] = json_encode($v);
            }
        }

        return (bool) $model->update((int) $image->id, $upd);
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
     * 4:3 "cover" crop (default 640x480, centered or around a focal point 0..1) saved as JPEG.
     * Product cards show this crop so photos fill the tile instead of floating letterboxed.
     * Returns false (and writes nothing) when GD cannot read the file; callers fall back to the original.
     */
    public function makeCard(string $sourcePath, string $targetPath, int $w = 640, int $h = 480, float $fx = 0.5, float $fy = 0.5): bool
    {
        if (!extension_loaded('gd')) {
            return false;
        }
        $info = @getimagesize($sourcePath);
        if (!$info || empty($info[0]) || empty($info[1])) {
            return false;
        }
        $src = match ($info['mime']) {
            'image/jpeg' => @imagecreatefromjpeg($sourcePath),
            'image/png'  => @imagecreatefrompng($sourcePath),
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($sourcePath) : false,
            default      => false,
        };
        if (!$src) {
            return false;
        }
        [$sw, $sh] = [(int) $info[0], (int) $info[1]];
        $scale = max($w / $sw, $h / $sh);
        $cw = (int) min($sw, round($w / $scale));
        $ch = (int) min($sh, round($h / $scale));
        $cx = (int) max(0, min($sw - $cw, round($fx * $sw - $cw / 2)));
        $cy = (int) max(0, min($sh - $ch, round($fy * $sh - $ch / 2)));
        $dst = imagecreatetruecolor($w, $h);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255)); // flatten transparency on white
        imagecopyresampled($dst, $src, 0, 0, $cx, $cy, $w, $h, $cw, $ch);
        $ok = str_ends_with(strtolower($targetPath), '.webp') && function_exists('imagewebp')
            ? imagewebp($dst, $targetPath, 80)
            : imagejpeg($dst, $targetPath, 82);
        imagedestroy($src);
        imagedestroy($dst);

        return (bool) $ok;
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
     * Reads image dimensions WITHOUT decoding, rejects oversized pixel counts
     * (decompression bombs), then re-encodes with GD (strips EXIF and any payload).
     * There is deliberately no "copy the original" fallback: a file GD cannot decode
     * is rejected, never stored as-is.
     */
    protected function reencodeAndResize(string $sourcePath, string $targetPath, int $maxWidth, int $maxHeight, string $field = 'image', bool $forceWebp = false): void
    {
        $reject = static function (string $msg) use ($field): void {
            throw new ValidationFailedException([$field => $msg], $msg);
        };

        $imageInfo = @getimagesize($sourcePath);
        if (!$imageInfo || empty($imageInfo[0]) || empty($imageInfo[1])) {
            $reject('تعذّرت قراءة الصورة، يرجى رفع صورة بصيغة JPG أو PNG أو WebP.');
        }

        $maxPixels = max(1, (int) env('UPLOAD_MAX_PIXELS', 40_000_000));
        if ((int) $imageInfo[0] * (int) $imageInfo[1] > $maxPixels) {
            $reject('أبعاد الصورة كبيرة جداً، يرجى رفع صورة أصغر.');
        }

        if (!extension_loaded('gd')) {
            log_message('critical', 'GD extension is not loaded; image uploads are rejected.');
            $reject('تعذّرت معالجة الصورة على الخادم حالياً، يرجى المحاولة لاحقاً.');
        }

        $srcWidth  = $imageInfo[0];
        $srcHeight = $imageInfo[1];
        $mime      = $imageInfo['mime'];

        // Create GD resource from source
        $srcImg = match ($mime) {
            'image/jpeg' => function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($sourcePath) : null,
            'image/png'  => function_exists('imagecreatefrompng') ? @imagecreatefrompng($sourcePath) : null,
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($sourcePath) : null,
            default      => null,
        };

        if (!$srcImg) {
            log_message('warning', 'GD could not decode an uploaded {mime} image; rejected.', ['mime' => $mime]);
            $reject('تعذّرت قراءة الصورة، يرجى رفع صورة بصيغة JPG أو PNG أو WebP.');
        }

        // Calculate aspect-ratio preserving dimensions
        $ratio = min($maxWidth / $srcWidth, $maxHeight / $srcHeight, 1.0);
        $dstWidth  = max(1, (int) round($srcWidth * $ratio));
        $dstHeight = max(1, (int) round($srcHeight * $ratio));

        $dstImg = imagecreatetruecolor($dstWidth, $dstHeight);

        // Preserve PNG / WebP transparency
        if ($mime === 'image/png' || $mime === 'image/webp') {
            imagealphablending($dstImg, false);
            imagesavealpha($dstImg, true);
            $transparent = imagecolorallocatealpha($dstImg, 255, 255, 255, 127);
            imagefilledrectangle($dstImg, 0, 0, $dstWidth, $dstHeight, $transparent);
        }

        imagecopyresampled($dstImg, $srcImg, 0, 0, 0, 0, $dstWidth, $dstHeight, $srcWidth, $srcHeight);

        // Save re-encoded target
        $saved = $forceWebp ? (function_exists('imagewebp') ? @imagewebp($dstImg, $targetPath, 80) : false) : match ($mime) {
            'image/jpeg' => function_exists('imagejpeg') ? @imagejpeg($dstImg, $targetPath, 85) : false,
            'image/png'  => function_exists('imagepng') ? @imagepng($dstImg, $targetPath, 8) : false,
            'image/webp' => function_exists('imagewebp') ? @imagewebp($dstImg, $targetPath, 85) : (function_exists('imagejpeg') ? @imagejpeg($dstImg, $targetPath, 85) : false),
            default      => false,
        };

        imagedestroy($srcImg);
        imagedestroy($dstImg);

        if (!$saved) {
            log_message('error', 'GD failed to write re-encoded {mime} image; rejected.', ['mime' => $mime]);
            @unlink($targetPath);
            $reject('تعذّر حفظ الصورة، يرجى المحاولة مرة أخرى.');
        }
    }
}
