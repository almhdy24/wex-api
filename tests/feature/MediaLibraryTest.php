<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Exceptions\ApiException;
use App\Exceptions\ValidationFailedException;
use App\Models\UserModel;
use App\Services\MediaService;
use App\Services\TokenService;
use CodeIgniter\Events\Events;
use CodeIgniter\HTTP\Files\UploadedFile;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

/** @internal */
final class MediaLibraryTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private string $dir;
    private int $queries = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/wex_media_' . uniqid();
        mkdir($this->dir);
        Events::on('DBQuery', function (): void {
            $this->queries++;
        });
    }

    protected function tearDown(): void
    {
        $db = \Config\Database::connect();
        foreach ($db->table('media_assets')->get()->getResultArray() as $a) {
            MediaService::deleteFiles($a);
        }
        $db->table('media_assets')->emptyTable();
        $db->table('promotions')->where('title', 'media-test')->delete();
        array_map('unlink', glob($this->dir . '/*') ?: []);
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function png(int $seed, int $w = 700, int $h = 500, string $name = 'a.png'): UploadedFile
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, $seed % 255, ($seed * 7) % 255, ($seed * 13) % 255));
        imagefilledrectangle($im, 0, 0, 10 + $seed, 10 + $seed, imagecolorallocate($im, 255, 255, 255));
        $path = $this->dir . '/' . uniqid() . '.png';
        imagepng($im, $path);

        return new UploadedFile($path, $name, 'image/png', (int) filesize($path), UPLOAD_ERR_OK);
    }

    private function svc(): MediaService
    {
        return new MediaService();
    }

    public function testUploadStoresVariantsAndDedupesBySha(): void
    {
        $f = $this->png(1);
        $a = $this->svc()->upload([$f], 1)['items'][0];
        $this->assertFalse($a['duplicate']);
        $this->assertSame(700, $a['width']);
        $this->assertGreaterThan(0, $a['bytes']);
        $this->assertNotEmpty($a['variants']);
        $this->assertFileExists(FCPATH . ltrim((string) parse_url($a['url'], PHP_URL_PATH), '/') ?: '');

        $copy = $this->dir . '/copy.png';
        copy($f->getTempName(), $copy);
        $b = $this->svc()->upload([new UploadedFile($copy, 'again.png', 'image/png', (int) filesize($copy), UPLOAD_ERR_OK)], 1)['items'][0];
        $this->assertTrue($b['duplicate']);
        $this->assertSame($a['id'], $b['id']);
        $this->assertSame(1, \Config\Database::connect()->table('media_assets')->countAllResults());
    }

    public function testUploadSafetyRejectsNonImageAndHugeDimensions(): void
    {
        $txt = $this->dir . '/x.png';
        file_put_contents($txt, '<?php echo 1;');
        try {
            $this->svc()->upload([new UploadedFile($txt, 'x.png', 'image/png', 13, UPLOAD_ERR_OK)], 1);
            $this->fail('expected rejection');
        } catch (ValidationFailedException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
        $this->assertSame(0, \Config\Database::connect()->table('media_assets')->countAllResults());

        $_SERVER['UPLOAD_MAX_PIXELS'] = '100000';
        putenv('UPLOAD_MAX_PIXELS=100000');
        try {
            $this->expectException(ValidationFailedException::class);
            $this->svc()->upload([$this->png(2, 700, 500)], 1);
        } finally {
            putenv('UPLOAD_MAX_PIXELS');
            unset($_SERVER['UPLOAD_MAX_PIXELS']);
        }
    }

    public function testMaxFilesPerUploadFromSettings(): void
    {
        (new \App\Services\SettingService())->set('media_max_upload_files', '2');
        try {
            $this->expectException(ValidationFailedException::class);
            $this->svc()->upload([$this->png(3), $this->png(4), $this->png(5)], 1);
        } finally {
            (new \App\Services\SettingService())->set('media_max_upload_files', '10');
        }
    }

    public function testDeleteBlockedWhenInUseThenAllowedAndRestorable(): void
    {
        $a = $this->svc()->upload([$this->png(6)], 1)['items'][0];
        $db = \Config\Database::connect();
        $db->table('promotions')->insert(['placement' => 'home_hero', 'title' => 'media-test', 'layout' => 'image', 'theme' => 'ink', 'platform' => 'all', 'action_type' => 'none', 'is_active' => 0, 'image_path' => 'uploads/media/' . basename((string) parse_url($a['url'], PHP_URL_PATH)), 'media_id' => $a['id'], 'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s')]);

        $this->assertSame('promotion', $this->svc()->usageOf($a['id'])[0]['type']);
        try {
            $this->svc()->delete($a['id'], 1);
            $this->fail('expected 409');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getStatusCode());
            $this->assertArrayHasKey('usage', $e->getErrors());
        }

        $db->table('promotions')->where('title', 'media-test')->delete();
        $this->svc()->delete($a['id'], 1);
        $this->assertNotNull($db->table('media_assets')->where('id', $a['id'])->get()->getRow()->deleted_at);
        $this->assertCount(0, $this->svc()->list([])['items']);
        $this->assertCount(1, $this->svc()->list(['trash' => '1'])['items']);
        $this->svc()->restore($a['id'], 1);
        $this->assertCount(1, $this->svc()->list([])['items']);
    }

    public function testUsageByLegacyPathCountsAsUsed(): void
    {
        $a = $this->svc()->upload([$this->png(7)], 1)['items'][0];
        $db = \Config\Database::connect();
        $path = ltrim((string) parse_url($a['url'], PHP_URL_PATH), '/');
        $db->table('promotions')->insert(['placement' => 'home_hero', 'title' => 'media-test', 'layout' => 'image', 'theme' => 'ink', 'platform' => 'all', 'action_type' => 'none', 'is_active' => 0, 'image_path' => substr($path, strpos($path, 'uploads/media/')), 'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s')]);
        $this->assertCount(1, $this->svc()->usageOf($a['id']));
        $this->assertCount(0, $this->svc()->list(['usage' => 'unused'])['items']);
        $this->assertCount(1, $this->svc()->list(['usage' => 'used'])['items']);
    }

    public function testPurgeRemovesOnlyOldTrashAndFiles(): void
    {
        $a = $this->svc()->upload([$this->png(8)], 1)['items'][0];
        $b = $this->svc()->upload([$this->png(9)], 1)['items'][0];
        $this->svc()->delete($a['id'], 1);
        $this->svc()->delete($b['id'], 1);
        $db = \Config\Database::connect();
        $db->table('media_assets')->where('id', $a['id'])->update(['deleted_at' => gmdate('Y-m-d H:i:s', time() - 31 * 86400)]);
        $row = $db->table('media_assets')->where('id', $a['id'])->get()->getRowArray();
        $this->assertSame(1, $this->svc()->purgeTrashed());
        $this->assertSame(0, $db->table('media_assets')->where('id', $a['id'])->countAllResults());
        $this->assertFileDoesNotExist(FCPATH . $row['original_path']);
        $this->assertSame(1, $db->table('media_assets')->where('id', $b['id'])->countAllResults());
    }

    public function testSearchTagsAltAndCursor(): void
    {
        $ids = [];
        foreach ([10, 11, 12] as $i) {
            $ids[] = $this->svc()->upload([$this->png($i, 700, 500, "photo$i.png")], 1)['items'][0]['id'];
        }
        $r = $this->svc()->update($ids[0], ['alt_ar' => 'لابتوب أسود', 'tags' => ['Hero', 'laptop']], 1);
        $this->assertSame(['hero', 'laptop'], $r['tags']);
        $this->assertCount(1, $this->svc()->list(['q' => 'أسود'])['items']);
        $this->assertCount(1, $this->svc()->list(['tag' => 'hero'])['items']);
        $this->assertCount(1, $this->svc()->list(['q' => 'photo11'])['items']);

        $p1 = $this->svc()->list(['limit' => 2]);
        $this->assertCount(2, $p1['items']);
        $this->assertTrue($p1['meta']['has_more']);
        $p2 = $this->svc()->list(['limit' => 2, 'cursor' => $p1['meta']['next_cursor']]);
        $this->assertCount(1, $p2['items']);
        $this->assertFalse($p2['meta']['has_more']);

        $this->expectException(ValidationFailedException::class);
        $this->svc()->update($ids[0], ['tags' => ['a,b']], 1);
    }

    public function testListQueryCountIsConstant(): void
    {
        foreach ([20, 21] as $i) {
            $this->svc()->upload([$this->png($i)], 1);
        }
        $this->queries = 0;
        $this->svc()->list([]);
        $small = $this->queries;
        foreach ([22, 23, 24, 25, 26, 27] as $i) {
            $this->svc()->upload([$this->png($i)], 1);
        }
        $this->queries = 0;
        $this->svc()->list([]);
        $this->assertSame($small, $this->queries);
    }

    private function token(string $role): string
    {
        $users = new UserModel();
        $email = "media_$role@example.com";
        $u = $users->where('email', $email)->first();
        if (!$u) {
            $users->insert(new \App\Entities\User(['name' => 'Tester', 'email' => $email, 'role' => $role, 'is_active' => true]));
            $u = $users->where('email', $email)->first();
        }

        return (new TokenService())->generateAccessToken($u)['access_token'];
    }

    public function testAuthzAndDeleteBlockedAsStaff(): void
    {
        $this->get('api/v1/admin/media')->assertStatus(401);
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->token('customer')])->get('api/v1/admin/media')->assertStatus(403);
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->token('staff')])->get('api/v1/admin/media')->assertStatus(200);
        $a = $this->svc()->upload([$this->png(30)], 1)['items'][0];
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->token('staff')])->delete('api/v1/admin/media/' . $a['id'])->assertStatus(403);
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->token('admin')])->delete('api/v1/admin/media/' . $a['id'])->assertStatus(200);
        $r = $this->withHeaders(['Authorization' => 'Bearer ' . $this->token('admin')])->get('api/v1/admin/media/999999/usage');
        $r->assertStatus(404);
    }

    public function testPromotionAcceptsMediaIdAndFillsImage(): void
    {
        $a = $this->svc()->upload([$this->png(31)], 1)['items'][0];
        $promo = (new \App\Services\PromotionService())->create(['title' => 'media-test', 'placement' => 'home_hero', 'layout' => 'image', 'action_type' => 'none', 'is_active' => 0, 'media_id' => $a['id']]);
        $this->assertSame($a['url'], $promo['image_url']);
        $this->assertSame('promotion', $this->svc()->usageOf($a['id'])[0]['type']);
        $this->expectException(ValidationFailedException::class);
        (new \App\Services\PromotionService())->create(['title' => 'media-test', 'placement' => 'home_hero', 'action_type' => 'none', 'media_id' => 999999]);
    }
}
