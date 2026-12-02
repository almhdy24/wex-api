<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;

/**
 * Round C.5: hero slides are gone. Routes, snapshot key and code are removed; the migration converts each slide
 * that has no equivalent banner into a home_hero promotion, skips banned wording, and down() restores the table.
 *
 * @internal
 */
final class HeroSlidesRemovalTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private const BANNED = 'تثبيت السعر والدفع عبر بنكك';

    public function testPublicAndAdminRoutesAreGone(): void
    {
        $admin = $this->tokenFor((new \App\Models\UserModel())->where('role', 'admin')->first());
        $this->api('GET', '/api/v1/hero-slides')->assertStatus(404);
        $this->api('GET', '/api/v1/content/hero-slides')->assertStatus(404);
        $this->api('GET', '/api/v1/admin/hero-slides', $admin)->assertStatus(404);
        $this->api('POST', '/api/v1/admin/hero-slides', $admin, ['title' => 'x'])->assertStatus(404);
        $this->api('POST', '/api/v1/admin/hero-slides/reorder', $admin, ['ids' => [1]])->assertStatus(404);
    }

    public function testHomeSnapshotKeepsPromotionsButNoSlides(): void
    {
        $env = (new \ReflectionMethod(\App\Services\SnapshotService::class, 'payload'));
        $env->setAccessible(true);
        $home = $env->invoke(new \App\Services\SnapshotService(), 'home');
        $this->assertArrayNotHasKey('hero_slides', $home);
        $this->assertArrayHasKey('promotions', $home);
    }

    public function testNoHeroSlideCodeRemainsOutsideMigrations(): void
    {
        $hits = [];
        $it   = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(APPPATH, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $p = $f->getPathname();
            if (!str_ends_with($p, '.php') || str_contains($p, '/Migrations/') || str_contains($p, '/Views/welcome_message')) {
                continue;
            }
            if (preg_match('/hero_slide|HeroSlide|hero-slide|publicHeroSlides/i', (string) file_get_contents($p))) {
                $hits[] = substr($p, strlen(APPPATH));
            }
        }
        $this->assertSame([], $hits, 'hero slide code must be gone from app/');
    }

    public function testMigrationConvertsSkipsMatchesAndRestoresOnDown(): void
    {
        require_once APPPATH . 'Database/Migrations/2026-12-16-000001_DropHeroSlidesConvertToBanners.php';
        $db  = \Config\Database::connect();
        $now = gmdate('Y-m-d H:i:s');
        $m   = new \App\Database\Migrations\DropHeroSlidesConvertToBanners(\Config\Database::forge());

        // Start from the pre-migration shape: the table back, no leftovers.
        $m->down();
        $this->assertTrue($db->tableExists('hero_slides'));
        $db->table('hero_slides')->truncate();

        $db->table('promotions')->insert(['placement' => 'home_hero', 'title' => 'عرض قائم', 'cta_label' => 'اشترِ', 'action_type' => 'none', 'layout' => 'text', 'theme' => 'ink', 'platform' => 'all', 'priority' => 5, 'is_active' => 1, 'views' => 77, 'clicks' => 9, 'created_at' => $now, 'updated_at' => $now]);
        $existingId = (int) $db->insertID();
        $beforePromos = $db->table('promotions')->countAllResults();

        $base = ['created_at' => $now, 'updated_at' => $now];
        $db->table('hero_slides')->insertBatch([
            $base + ['title' => 'شريحة جديدة أولى', 'subtitle' => 'وصف أول', 'image' => '/assets/hero/hero-9.webp', 'button_label' => 'تفاصيل', 'link' => 'https://example.com/a', 'sort_order' => 1, 'is_active' => 1],
            $base + ['title' => self::BANNED, 'subtitle' => 'x', 'image' => null, 'button_label' => 'كيفية الطلب', 'link' => '/#how', 'sort_order' => 2, 'is_active' => 1],
            $base + ['title' => 'عرض قائم', 'subtitle' => 'نفس العرض', 'image' => null, 'button_label' => 'اشترِ', 'link' => null, 'sort_order' => 3, 'is_active' => 1],
            $base + ['title' => 'شريحة متوقفة', 'subtitle' => null, 'image' => '/uploads/media/zz.webp', 'button_label' => null, 'link' => null, 'sort_order' => 4, 'is_active' => 0],
        ]);

        $m->up();
        $m->up(); // idempotent: the table is gone, nothing is converted twice
        $this->assertFalse($db->tableExists('hero_slides'));

        $promos = $db->table('promotions')->where('placement', 'home_hero')->get()->getResultArray();
        $titles = array_column($promos, 'title');
        $this->assertContains('شريحة جديدة أولى', $titles, 'unmatched slide becomes a banner');
        $this->assertContains('شريحة متوقفة', $titles);
        $this->assertNotContains(self::BANNED, $titles, 'banned wording is never converted');
        $this->assertSame(1, count(array_keys($titles, 'عرض قائم', true)), 'no duplicate when a banner already matches');
        $this->assertSame($beforePromos + 2, $db->table('promotions')->countAllResults());

        $a = $db->table('promotions')->where('title', 'شريحة جديدة أولى')->get()->getRowArray();
        $this->assertSame(['وصف أول', 'تفاصيل', 'url', 'https://example.com/a', 1], [$a['subtitle'], $a['cta_label'], $a['action_type'], $a['action_value'], (int) $a['is_active']]);
        $this->assertSame(['text', null], [$a['layout'], $a['image_path']], 'a web-store asset path is not copied: it would be a broken image');
        $off = $db->table('promotions')->where('title', 'شريحة متوقفة')->get()->getRowArray();
        $this->assertSame(['image', 'uploads/media/zz.webp'], [$off['layout'], $off['image_path']], 'an API-hosted upload is kept');
        $this->assertSame(0, (int) $off['is_active']);
        $this->assertGreaterThan((int) $off['priority'], (int) $a['priority'], 'slide order is kept (higher priority first)');
        $kept = $db->table('promotions')->where('id', $existingId)->get()->getRowArray();
        $this->assertSame([77, 9], [(int) $kept['views'], (int) $kept['clicks']], 'banner stats untouched');

        $m->down();
        $this->assertTrue($db->tableExists('hero_slides'));
        $this->assertSame(4, $db->table('hero_slides')->countAllResults(), 'down() restores every slide, converted or not');
        $this->assertSame($beforePromos, $db->table('promotions')->countAllResults(), 'down() removes only the banners it inserted');
        $this->assertSame(77, (int) $db->table('promotions')->where('id', $existingId)->get()->getRowArray()['views']);
        foreach (['id', 'title', 'subtitle', 'image', 'media_id', 'button_label', 'link', 'sort_order', 'is_active', 'created_at', 'updated_at'] as $col) {
            $this->assertTrue($db->fieldExists($col, 'hero_slides'), $col);
        }

        // Leave the database in the migrated state for the other tests.
        $m->up();
        $this->assertFalse($db->tableExists('hero_slides'));
        $db->table('hero_slide_conversions')->truncate();
        $db->table('promotions')->where('id', $existingId)->delete();
        $db->table('promotions')->whereIn('title', ['شريحة جديدة أولى', 'شريحة متوقفة'])->delete();
    }
}
