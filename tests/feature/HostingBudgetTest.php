<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Exceptions\DiskBudgetExceededException;
use App\Models\UserModel;
use App\Services\CronRunner;
use App\Services\HostingBudgetService;
use App\Services\MediaService;
use App\Services\SettingService;
use App\Services\SetupStatusService;
use App\Services\TokenService;
use CodeIgniter\HTTP\Files\UploadedFile;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

/** @internal */
final class HostingBudgetTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private string $cache;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cache = WRITEPATH . 'cache/hosting_disk.json';
        @unlink($this->cache);
        (new SettingService())->set('disk_budget_mb', '100');
        @unlink(WRITEPATH . 'cron_state.json');
    }

    protected function tearDown(): void
    {
        @unlink($this->cache);
        (new SettingService())->set('disk_budget_mb', '800');
        \Config\Database::connect()->table('settings')->where('key', 'cron_time_budget_seconds')->delete();
        @unlink(WRITEPATH . 'cron_state.json');
        parent::tearDown();
    }

    private function seedCache(float $mb): void
    {
        file_put_contents($this->cache, json_encode(['at' => time(), 'uploads_bytes' => (int) ($mb * 1048576), 'writable_bytes' => 0]));
    }

    public function testStatesAtThresholds(): void
    {
        $svc = new HostingBudgetService();
        $this->seedCache(79.9);
        $this->assertSame('ok', $svc->disk()['state']);
        $this->seedCache(80);
        $this->assertSame('warning', $svc->disk()['state']);
        $this->seedCache(89.9);
        $this->assertSame('warning', $svc->disk()['state']);
        $this->seedCache(90);
        $this->assertSame('blocked', $svc->disk()['state']);
    }

    public function testUploadRefusedAtNinetyPercentWithContractError(): void
    {
        $this->seedCache(91);
        $this->expectException(DiskBudgetExceededException::class);
        try {
            HostingBudgetService::assertCanStore();
        } catch (DiskBudgetExceededException $e) {
            $this->assertSame(422, $e->getStatusCode());
            $this->assertArrayHasKey('storage', $e->getErrors());
            $this->assertStringContainsString('ممتلئة', $e->getMessage());
            throw $e;
        }
    }

    public function testMediaUploadRefusedWhenFullAndAllowedBelow(): void
    {
        $dir = sys_get_temp_dir() . '/wex_hb_' . uniqid();
        mkdir($dir);
        $im = imagecreatetruecolor(640, 480);
        imagefill($im, 0, 0, imagecolorallocate($im, 9, 99, 199));
        imagepng($im, $dir . '/a.png');
        $file = fn () => new UploadedFile($dir . '/a.png', 'a.png', 'image/png', (int) filesize($dir . '/a.png'), UPLOAD_ERR_OK);
        try {
            $this->seedCache(95);
            try {
                (new MediaService())->upload([$file()], 1);
                $this->fail('expected refusal');
            } catch (DiskBudgetExceededException) {
                $this->assertSame(0, \Config\Database::connect()->table('media_assets')->where('original_name', 'a.png')->countAllResults());
            }
            $this->seedCache(10);
            $r = (new MediaService())->upload([$file()], 1);
            $this->assertSame(1, $r['created']);
        } finally {
            foreach (\Config\Database::connect()->table('media_assets')->get()->getResultArray() as $a) {
                MediaService::deleteFiles($a);
            }
            \Config\Database::connect()->table('media_assets')->emptyTable();
            array_map('unlink', glob($dir . '/*'));
            rmdir($dir);
        }
    }

    public function testSetupStatusWarnsAtEightyPercentOnly(): void
    {
        $this->seedCache(50);
        $keys = array_column((new SetupStatusService())->status()['missing'], 'key');
        $this->assertNotContains('disk_warning', $keys);
        $this->seedCache(85);
        $keys = array_column((new SetupStatusService())->status()['missing'], 'key');
        $this->assertContains('disk_warning', $keys);
    }

    public function testCacheWalkIsReusedWithinTheHour(): void
    {
        $now = 1_800_000_000;
        $svc = new HostingBudgetService(null, fn () => $now);
        $first = $svc->disk();
        file_put_contents($this->cache, json_encode(['at' => $now, 'uploads_bytes' => 5 * 1048576, 'writable_bytes' => 0]));
        $this->assertSame(5.0, $svc->disk()['used_mb']);            // cached, no new walk
        $later = new HostingBudgetService(null, fn () => $now + 3601);
        $this->assertNotSame(5.0, $later->disk()['used_mb']);       // stale: walked again
        $this->assertArrayHasKey('used_mb', $first);
    }

    public function testCronStopsAtBudgetAndResumesSkippedTaskFirstNextTick(): void
    {
        $log = [];
        $mk = function (string $n, float $secs) use (&$log) {
            return static function (float $deadline) use ($n, $secs, &$log) {
                $log[] = $n;
                usleep((int) ($secs * 1e6));

                return 1;
            };
        };
        $tasks = ['a' => $mk('a', 0.25), 'b' => $mk('b', 0.0), 'c' => $mk('c', 0.0)];
        $r = (new CronRunner($tasks))->run(0.2);
        $this->assertSame(['a'], $log);              // a used the whole budget
        $this->assertSame(['b', 'c'], $r['skipped']);

        $log = [];
        (new CronRunner($tasks))->run(5.0);
        $this->assertSame(['b', 'c', 'a'], $log);    // skipped tasks go first
    }

    public function testLongTaskReportsMoreAndResumesNextTick(): void
    {
        $left = 3;
        $long = static function (float $deadline) use (&$left) {
            while ($left > 0 && microtime(true) < $deadline) {
                $left--;
                usleep(150000);
            }

            return ['more' => $left > 0];
        };
        $other = static fn () => 1;
        $r = (new CronRunner(['x' => $other, 'long' => $long]))->run(0.2);
        $this->assertSame(['more' => true], $r['ran']['long']);
        $state = json_decode((string) file_get_contents(WRITEPATH . 'cron_state.json'), true);
        $this->assertSame(['long'], $state['resume']);
        $this->assertArrayHasKey('last_duration', $state);

        $order = [];
        $t = static function (string $n) use (&$order) {
            return static function () use ($n, &$order) {
                $order[] = $n;

                return 1;
            };
        };
        (new CronRunner(['x' => $t('x'), 'long' => $t('long')]))->run(5.0);
        $this->assertSame(['long', 'x'], $order);
    }

    public function testCapReachedMarksTaskForResume(): void
    {
        $cap = CronRunner::CAPS['search:reindex'];
        (new CronRunner(['search:reindex' => static fn () => $cap, 'z' => static fn () => 0]))->run(5.0);
        $state = json_decode((string) file_get_contents(WRITEPATH . 'cron_state.json'), true);
        $this->assertSame(['search:reindex'], $state['resume']);
        $this->assertSame(10, CronRunner::CAPS['images:backfill']);
        $this->assertSame(40, CronRunner::CAPS['search:reindex']);
    }

    public function testBudgetSettingAndEndpointAuthz(): void
    {
        $this->assertSame(20.0, HostingBudgetService::cronBudgetSeconds());
        (new SettingService())->set('cron_time_budget_seconds', '7');
        $this->assertSame(7.0, HostingBudgetService::cronBudgetSeconds());

        $users = new UserModel();
        foreach (['customer', 'staff', 'admin'] as $role) {
            $email = "hb_$role@example.com";
            if (!$users->where('email', $email)->first()) {
                $users->insert(new \App\Entities\User(['name' => 'T', 'email' => $email, 'role' => $role, 'is_active' => true]));
            }
            $tok[$role] = (new TokenService())->generateAccessToken($users->where('email', $email)->first())['access_token'];
        }
        $this->get('api/v1/admin/hosting/status')->assertStatus(401);
        $this->withHeaders(['Authorization' => 'Bearer ' . $tok['staff']])->get('api/v1/admin/hosting/status')->assertStatus(403);
        $r = $this->withHeaders(['Authorization' => 'Bearer ' . $tok['admin']])->get('api/v1/admin/hosting/status');
        $r->assertStatus(200);
        $d = json_decode($r->getJSON(), true)['data'];
        foreach (['disk', 'email', 'cron', 'queues', 'media'] as $k) {
            $this->assertArrayHasKey($k, $d);
        }
        $this->assertSame(100, $d['disk']['budget_mb']);
    }
}
