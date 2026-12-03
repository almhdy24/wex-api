<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/** web_* placements become neutral names + platform=web; idempotent; down() best effort. @internal */
final class PromotionPlacementMigrationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private function row(string $placement, string $platform): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $db  = \Config\Database::connect();
        $db->table('promotions')->insert([
            'placement' => $placement, 'title' => 'م ' . $placement, 'action_type' => 'none', 'layout' => 'text', 'theme' => 'ink',
            'platform' => $platform, 'priority' => 1, 'is_active' => 1, 'show_countdown' => 0, 'views' => 0, 'clicks' => 0,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $db->insertID();
    }

    public function testRenameSetsPlatformWebKeepsAppRowsAndIsIdempotent(): void
    {
        require_once APPPATH . 'Database/Migrations/2026-12-18-000001_RenameWebBannerPlacementsToNeutral.php';
        $db = \Config\Database::connect();
        $m  = new \App\Database\Migrations\RenameWebBannerPlacementsToNeutral(\Config\Database::forge());
        $hero  = $this->row('web_hero', 'all');
        $strip = $this->row('web_strip', 'all');
        $inl   = $this->row('web_inline', 'all');
        $app   = $this->row('home_hero', 'app');
        $v0    = \App\Services\PromotionService::version();

        $m->up();
        $get = static fn (int $id) => $db->table('promotions')->where('id', $id)->get()->getRowArray();
        $this->assertSame(['home_hero', 'web'], [$get($hero)['placement'], $get($hero)['platform']]);
        $this->assertSame(['home_strip', 'web'], [$get($strip)['placement'], $get($strip)['platform']]);
        $this->assertSame(['store_inline', 'web'], [$get($inl)['placement'], $get($inl)['platform']]);
        $this->assertSame(['home_hero', 'app'], [$get($app)['placement'], $get($app)['platform']]);
        $this->assertGreaterThan($v0, \App\Services\PromotionService::version());

        $v1 = \App\Services\PromotionService::version();
        $m->up(); // idempotent: nothing left to rename, no version bump
        $this->assertSame($v1, \App\Services\PromotionService::version());
        $this->assertSame(['home_hero', 'web'], [$get($hero)['placement'], $get($hero)['platform']]);

        $m->down();
        $this->assertSame('web_hero', $get($hero)['placement']);
        $this->assertSame('home_hero', $get($app)['placement']);
    }
}
