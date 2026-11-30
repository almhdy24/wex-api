<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\ImageService;
use CodeIgniter\Test\CIUnitTestCase;

/** @internal */
final class ImageVariantsTest extends CIUnitTestCase
{
    public function testWebpWidthsCardAndNoUpscale(): void
    {
        $this->assertTrue(extension_loaded('gd') && function_exists('imagewebp'), 'GD with WebP is required (CI must provide it)');
        $dir = sys_get_temp_dir() . '/wex_var_' . uniqid();
        mkdir($dir);
        $src = $dir . '/src.png';
        $im = imagecreatetruecolor(1000, 600);
        imagefill($im, 0, 0, imagecolorallocate($im, 200, 30, 30));
        imagefilledrectangle($im, 905, 0, 999, 599, imagecolorallocate($im, 0, 0, 255)); // blue on the right
        imagepng($im, $src);

        $svc = new ImageService();
        $v = $svc->makeVariants($src, $dir, 'abc', 1.0, 0.5);
        $this->assertSame(['w480', 'w960', 'card_webp'], array_keys($v), '1600 is skipped: the source is only 1000px wide');
        $this->assertStringNotContainsString('..', implode('', $v));
        $this->assertSame(480, getimagesize($dir . '/abc_480.webp')[0]);
        $this->assertSame(960, getimagesize($dir . '/abc_960.webp')[0]);
        $this->assertFileDoesNotExist($dir . '/abc_1600.webp');
        $this->assertSame([640, 480], array_slice(getimagesize($dir . '/abc_card.webp'), 0, 2));
        $this->assertSame('image/webp', getimagesize($dir . '/abc_card.webp')['mime']);

        // focal point on the right edge keeps the blue strip; centre does not
        $svc->makeVariants($src, $dir, 'ctr', 0.5, 0.5);
        $edge = imagecreatefromwebp($dir . '/abc_card.webp');
        $mid  = imagecreatefromwebp($dir . '/ctr_card.webp');
        $blue = static fn ($i) => (imagecolorat($i, 635, 240) & 0xFF) > 150;
        $this->assertTrue($blue($edge));
        $this->assertFalse($blue($mid));

        $this->assertSame([], $svc->makeVariants($dir . '/missing.png', $dir, 'x'));
        array_map('unlink', glob($dir . '/*'));
        rmdir($dir);
    }

    public function testClamp(): void
    {
        $this->assertSame(0.5, ImageService::clamp01(null));
        $this->assertSame(1.0, ImageService::clamp01(7.0));
        $this->assertSame(0.0, ImageService::clamp01(-1.0));
    }

    private function jpegWithOrientation(int $w, int $h, int $orientation): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 10, 120, 200));
        ob_start();
        imagejpeg($im);
        $jpg = (string) ob_get_clean();
        $tiff = "II*\x00\x08\x00\x00\x00" . pack('v', 1) . pack('vvVv', 0x0112, 3, 1, $orientation) . "\x00\x00" . "\x00\x00\x00\x00";
        $app1 = "Exif\x00\x00" . $tiff;

        return substr($jpg, 0, 2) . "\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1 . substr($jpg, 2);
    }

    public function testExifOrientationIsAppliedBeforeMetadataIsStripped(): void
    {
        $this->assertTrue(function_exists('exif_read_data'), 'exif extension required');
        $dir = sys_get_temp_dir() . '/wex_exif_' . uniqid();
        mkdir($dir);
        file_put_contents($dir . '/p.jpg', $this->jpegWithOrientation(800, 500, 6)); // phone photo: needs a 90 degree turn
        $v = (new ImageService())->makeVariants($dir . '/p.jpg', $dir, 'p');
        $this->assertSame(480, getimagesize($dir . '/p_480.webp')[0]);
        [$w, $h] = getimagesize($dir . '/p_480.webp');
        $this->assertGreaterThan($w, $h, 'portrait after rotation');
        array_map('unlink', glob($dir . '/*'));
        rmdir($dir);
    }

    public function testNarrowSourceIsNamedByItsRealWidthAndGetsNoUpscaledCard(): void
    {
        $dir = sys_get_temp_dir() . '/wex_nar_' . uniqid();
        mkdir($dir);
        $im = imagecreatetruecolor(300, 200);
        imagepng($im, $dir . '/s.png');
        $v = (new ImageService())->makeVariants($dir . '/s.png', $dir, 's');
        $this->assertSame(['w300'], array_keys($v));
        $this->assertSame(300, getimagesize($dir . '/s_300.webp')[0]);
        array_map('unlink', glob($dir . '/*'));
        rmdir($dir);
    }

    public function testOverCapImageIsRejectedBeforeDecoding(): void
    {
        $dir = sys_get_temp_dir() . '/wex_cap_' . uniqid();
        mkdir($dir);
        imagepng(imagecreatetruecolor(100, 100), $dir . '/b.png');
        $_SERVER['UPLOAD_MAX_PIXELS'] = '5000'; // 100x100 = 10000 > cap
        try {
            $this->assertSame([], (new ImageService())->makeVariants($dir . '/b.png', $dir, 'b'));
            $this->assertSame([], glob($dir . '/b_*'), 'nothing written for a rejected image');
        } finally {
            unset($_SERVER['UPLOAD_MAX_PIXELS']);
            array_map('unlink', glob($dir . '/*'));
            rmdir($dir);
        }
    }

    public function testStoreProductImageEndToEndUsesRealMimeAndCleansUp(): void
    {
        $dir = sys_get_temp_dir() . '/wex_up_' . uniqid();
        mkdir($dir);
        imagepng(imagecreatetruecolor(1200, 900), $dir . '/x.png');
        // a PNG uploaded under a .jpg name must still be stored as .png (extension from the real MIME type)
        $file = new \CodeIgniter\HTTP\Files\UploadedFile($dir . '/x.png', 'holiday.jpg', 'image/png', filesize($dir . '/x.png'), UPLOAD_ERR_OK);
        $stored = (new ImageService())->storeProductImage($file);
        $paths = [$stored['path'], $stored['thumb_path'], $stored['card_path']];
        $variants = json_decode((string) $stored['variants'], true);
        try {
            $this->assertStringEndsWith('.png', $stored['path']);
            $this->assertSame(['w480', 'w960', 'card_webp'], array_keys($variants));
            foreach (array_merge($paths, array_values($variants)) as $rel) {
                $this->assertFileExists(FCPATH . $rel);
            }
            $this->assertSame([640, 480], array_slice(getimagesize(FCPATH . $variants['card_webp']), 0, 2));
        } finally {
            foreach (array_merge($paths, array_values($variants ?? [])) as $rel) {
                @unlink(FCPATH . $rel);
            }
            @unlink($dir . '/x.png');
            @rmdir($dir);
        }
    }
}
