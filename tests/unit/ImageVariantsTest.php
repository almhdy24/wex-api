<?php

namespace Tests\Unit;

use App\Services\ImageService;
use CodeIgniter\Test\CIUnitTestCase;

/** @internal */
final class ImageVariantsTest extends CIUnitTestCase
{
    public function testWebpWidthsCardAndNoUpscale(): void
    {
        if (!extension_loaded('gd') || !function_exists('imagewebp')) {
            $this->markTestSkipped('GD WebP not available');
        }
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
}
