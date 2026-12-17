<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Services\PromotionService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;

/** One banner source for app and website: neutral placements, aliases, visibility, version/ETag. @internal */
final class PromotionBannerSourceTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    protected function setUp(): void
    {
        parent::setUp();
        $db = \Config\Database::connect();
        $db->transBegin();
        $db->table('promotions')->emptyTable();
    }

    protected function tearDown(): void
    {
        \Config\Database::connect()->transRollback();
        parent::tearDown();
    }

    private function insert(array $o = []): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $row = $o + [
            'placement' => 'home_hero', 'title' => 'بنر اختبار', 'action_type' => 'none', 'layout' => 'text', 'theme' => 'ink',
            'platform' => 'all', 'priority' => 100, 'is_active' => 1, 'show_countdown' => 0, 'views' => 0, 'clicks' => 0,
            'created_at' => $now, 'updated_at' => $now,
        ];
        \Config\Database::connect()->table('promotions')->insert($row);

        return (int) \Config\Database::connect()->insertID();
    }

    /** @return int[] ids */
    private function ids(string $query): array
    {
        $r = $this->get('/api/v1/promotions' . $query);
        $r->assertStatus(200);

        return array_map(static fn ($i) => $i['id'], json_decode($r->getJSON(), true)['data']);
    }

    public function testPlatformAllShowsIdenticallyOnAppWebAndLegacyAlias(): void
    {
        $id = $this->insert();
        $this->assertSame([$id], $this->ids('?placement=home_hero&platform=app'));
        $this->assertSame([$id], $this->ids('?placement=home_hero&platform=web'));
        $this->assertSame([$id], $this->ids('?placement=web_hero&platform=web'));
        $this->assertSame([$id], $this->ids('?placement=home_hero'));
    }

    public function testLegacyStoredNameStillReachesBothSpellings(): void
    {
        $id = $this->insert(['placement' => 'web_hero', 'platform' => 'web']);
        $this->assertSame([$id], $this->ids('?placement=web_hero&platform=web'));
        $this->assertSame([$id], $this->ids('?placement=home_hero&platform=web'));
        $this->assertSame([], $this->ids('?placement=home_hero&platform=app'));
    }

    public function testPlatformLimitedBannerIsHiddenFromTheOtherClient(): void
    {
        $app = $this->insert(['platform' => 'app', 'title' => 'للتطبيق']);
        $web = $this->insert(['platform' => 'web', 'title' => 'للموقع']);
        $this->assertSame([$app], $this->ids('?placement=home_hero&platform=app'));
        $this->assertSame([$web], $this->ids('?placement=home_hero&platform=web'));
    }

    public function testHiddenReasonsMatchThePublicList(): void
    {
        $now = time();
        $cases = [
            'inactive'    => ['is_active' => 0],
            'not_started' => ['starts_at' => gmdate('Y-m-d H:i:s', $now + 3600)],
            'expired'     => ['ends_at' => gmdate('Y-m-d H:i:s', $now - 3600)],
            'no_image'    => ['layout' => 'image'],
        ];
        $svc = new PromotionService();
        foreach ($cases as $reason => $o) {
            $id = $this->insert($o);
            $this->assertNotContains($id, $this->ids('?placement=home_hero&platform=web'), $reason);
            $v = $svc->get($id)['visibility'];
            $this->assertFalse($v['visible'], $reason);
            $this->assertSame($reason, $v['reason']);
            $this->assertNotEmpty($v['reason_ar']);
        }
        $ok = $this->insert(['layout' => 'split', 'image_path' => 'uploads/promos/x.jpg']);
        $this->assertContains($ok, $this->ids('?placement=home_hero&platform=app'));
        $this->assertTrue($svc->get($ok)['visibility']['visible']);
    }

    public function testCreateAndUpdateWithLegacyPlacementStoreTheNewName(): void
    {
        $svc = new PromotionService();
        $c = $svc->create(['title' => 'قديم', 'placement' => 'web_strip', 'layout' => 'text', 'is_active' => 1]);
        $this->assertSame('home_strip', $c['placement']);
        $u = $svc->update($c['id'], ['placement' => 'web_inline']);
        $this->assertSame('store_inline', $u['placement']);
        $this->assertSame('all', $u['platform']);
        $this->assertSame('يظهر في: التطبيق والموقع', $u['visibility']['label_ar']);
    }

    public function testEtagChangesAfterUpdateAnd304Otherwise(): void
    {
        $svc = new PromotionService();
        $c = $svc->create(['title' => 'نسخة أولى', 'placement' => 'home_hero', 'layout' => 'text', 'is_active' => 1]);
        $r1 = $this->get('/api/v1/promotions?placement=home_hero&platform=web');
        $this->assertSame('public, max-age=0, must-revalidate', $r1->response()->getHeaderLine('Cache-Control'));
        $etag = $r1->response()->getHeaderLine('ETag');
        $this->assertNotSame('', $etag);
        $meta = json_decode($r1->getJSON(), true)['meta'];
        $this->assertSame(PromotionService::version(), $meta['promotions_version']);

        $this->withHeaders(['If-None-Match' => $etag])->get('/api/v1/promotions?placement=home_hero&platform=web')->assertStatus(304);

        $svc->update($c['id'], ['subtitle' => 'تعديل']);
        $r2 = $this->withHeaders(['If-None-Match' => $etag])->get('/api/v1/promotions?placement=home_hero&platform=web');
        $r2->assertStatus(200);
        $this->assertNotSame($etag, $r2->response()->getHeaderLine('ETag'));
    }

    public function testVersionBumpsOnEveryWriteAndAppConfigExposesIt(): void
    {
        $svc = new PromotionService();
        $cfg = fn () => json_decode($this->get('/api/v1/app-config')->getJSON(), true)['data']['promotions_version'];
        $v0 = $cfg();
        $c = $svc->create(['title' => 'عرض', 'placement' => 'home_hero', 'layout' => 'text', 'is_active' => 1]);
        $v1 = PromotionService::version();
        $this->assertGreaterThan($v0, $v1);
        $this->assertSame($v1, $cfg());
        $svc->toggle($c['id']);
        $v2 = PromotionService::version();
        $this->assertGreaterThan($v1, $v2);
        $d = $svc->duplicate($c['id']);
        $v3 = PromotionService::version();
        $this->assertGreaterThan($v2, $v3);
        $svc->delete($d['id']);
        $this->assertGreaterThan($v3, PromotionService::version());
        $this->assertSame(PromotionService::version(), $cfg());
    }
}
