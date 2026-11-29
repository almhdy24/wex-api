<?php

namespace Tests\Unit;

use App\Services\ImageService;
use CodeIgniter\Test\CIUnitTestCase;

/** @internal */
final class ImageCardTest extends CIUnitTestCase
{
    public function testPortraitPhotoBecomesA4x3CoverCard(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('GD not available');
        }
        $src = sys_get_temp_dir() . '/wex_portrait_' . uniqid() . '.png';
        $dst = sys_get_temp_dir() . '/wex_card_' . uniqid() . '.jpg';
        $im = imagecreatetruecolor(300, 900);
        imagefill($im, 0, 0, imagecolorallocate($im, 20, 60, 120));
        imagepng($im, $src);
        $this->assertTrue((new ImageService())->makeCard($src, $dst));
        [$w, $h] = getimagesize($dst);
        $this->assertSame([640, 480], [$w, $h]);
        $this->assertFalse((new ImageService())->makeCard('/nonexistent.png', $dst . 'x'));
        @unlink($src);
        @unlink($dst);
    }
}
