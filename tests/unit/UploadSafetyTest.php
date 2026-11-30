<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Exceptions\EntityTooLargeException;
use App\Exceptions\ValidationFailedException;
use App\Services\ImageService;
use CodeIgniter\HTTP\Files\UploadedFile;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Phase 1.6: product images AND payment proofs. Real MIME sniffing (never the name), size cap,
 * and EXIF/GPS metadata gone from what is stored.
 *
 * @requires extension gd
 * @internal
 */
final class UploadSafetyTest extends CIUnitTestCase
{
    private const MARKER = 'GPSLatitude-SECRET-MARKER';
    private string $dir;
    /** @var list<string> */
    private array $cleanup = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/wex_up_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    private function file(string $bytes, string $name): UploadedFile
    {
        $path = $this->dir . '/' . bin2hex(random_bytes(3));
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, 'image/jpeg', strlen($bytes), UPLOAD_ERR_OK);
    }

    /** A real JPEG carrying an APP1 "Exif" segment that contains GPS-looking data. */
    private function jpegWithExif(): string
    {
        $im = imagecreatetruecolor(64, 48);
        ob_start();
        imagejpeg($im);
        $jpg = (string) ob_get_clean();
        $payload = "Exif\0\0" . self::MARKER . str_repeat("\0", 8);
        $app1    = "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload;

        return substr($jpg, 0, 2) . $app1 . substr($jpg, 2);
    }

    public function testFixtureReallyCarriesTheMarker(): void
    {
        $this->assertStringContainsString(self::MARKER, $this->jpegWithExif());
    }

    public function testPaymentProofStoredWithoutExifOrGps(): void
    {
        $rel = (new ImageService())->storePaymentProof($this->file($this->jpegWithExif(), 'receipt.jpg'));
        $abs = WRITEPATH . $rel;
        $this->cleanup[] = $abs;
        $bytes = (string) file_get_contents($abs);
        $this->assertStringNotContainsString(self::MARKER, $bytes);
        $this->assertStringNotContainsString("Exif\0\0", $bytes);
        $this->assertNotFalse(@getimagesize($abs), 'still a valid image');
    }

    public function testProductImageStoredWithoutExifOrGps(): void
    {
        $r = (new ImageService())->storeProductImage($this->file($this->jpegWithExif(), 'photo.jpg'));
        foreach (['path', 'thumb_path', 'card_path'] as $k) {
            $abs = FCPATH . $r[$k];
            $this->cleanup[] = $abs;
            $bytes = (string) file_get_contents($abs);
            $this->assertStringNotContainsString(self::MARKER, $bytes, $k);
            $this->assertStringNotContainsString("Exif\0\0", $bytes, $k);
        }
        foreach ((array) json_decode((string) $r['variants'], true) as $v) {
            $this->cleanup[] = FCPATH . $v;
        }
    }

    public function testScriptRenamedToJpgIsRejectedForBoth(): void
    {
        $php = $this->file("<?php system(\$_GET['c']); ?>", 'shell.jpg');
        foreach (['storePaymentProof', 'storeProductImage'] as $m) {
            try {
                (new ImageService())->$m($php);
                $this->fail("$m accepted a PHP file named .jpg");
            } catch (ValidationFailedException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testOversizeFileIsRejectedByEnvLimit(): void
    {
        putenv('UPLOAD_MAX_MB=1');
        $_ENV['UPLOAD_MAX_MB'] = $_SERVER['UPLOAD_MAX_MB'] = '1';
        try {
            $big = $this->file($this->jpegWithExif() . str_repeat('A', 1_100_000), 'big.jpg');
            $this->expectException(EntityTooLargeException::class);
            (new ImageService())->storePaymentProof($big);
        } finally {
            putenv('UPLOAD_MAX_MB');
            unset($_ENV['UPLOAD_MAX_MB'], $_SERVER['UPLOAD_MAX_MB']);
        }
    }
}
