<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Libraries\PageText;
use App\Services\PolicyPagesSeeder;
use App\Validation\Store\PageRequest;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;

/** The 8 store pages are seeded active from the current wording, idempotently, never over an admin edit. @internal */
final class PolicyPagesSeederTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private const SLUGS = ['privacy', 'terms', 'returns', 'delivery', 'contact', 'faq', 'delete-account', 'about'];
    private const CRON  = 'cron-token-0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        $db = \Config\Database::connect();
        $db->table('page_revisions')->truncate();
        $db->table('pages')->truncate();
    }

    private function rows(): array
    {
        $out = [];
        foreach (\Config\Database::connect()->table('pages')->orderBy('slug')->get()->getResultArray() as $r) {
            $out[$r['slug']] = $r;
        }

        return $out;
    }

    public function testSeedsTheEightPagesActiveAndTheyPassTheSameValidationAsAdminSaves(): void
    {
        $res = (new PolicyPagesSeeder())->seed();
        $this->assertEqualsCanonicalizing(self::SLUGS, $res['inserted']);
        $rows = $this->rows();
        $this->assertEqualsCanonicalizing(self::SLUGS, array_keys($rows));
        foreach ($rows as $slug => $r) {
            $this->assertSame(1, (int) $r['is_active'], $slug);
            $this->assertNotSame('', trim($r['body']), $slug);
            [$clean, $errors] = PageRequest::check(['slug' => $slug, 'title' => $r['title'], 'body' => $r['body'], 'title_en' => $r['title_en'], 'body_en' => $r['body_en']], null);
            $this->assertSame([], $errors, "$slug seeded text must pass the admin validation");
            $this->assertSame([], PageText::unknownTokens($r['body'] . ' ' . $r['body_en']), $slug);
            $this->assertNotEmpty($r['seeded_hash']);
        }
        foreach (['privacy', 'terms', 'delete-account'] as $slug) {
            $this->assertGreaterThanOrEqual(300, mb_strlen($rows[$slug]['body']), $slug);
        }
        $this->assertStringContainsString('{{delete_account_form}}', $rows['delete-account']['body']);
        $this->assertStringContainsString('{{delete_account_form}}', $rows['delete-account']['body_en']);
        $this->assertStringContainsString('{{contact_email}}', $rows['privacy']['body']);
        $this->assertStringContainsString('{{return_window}}', $rows['returns']['body']);
        $this->assertStringContainsString('{{retention_days}}', $rows['privacy']['body']);
        $this->assertStringContainsString("\n## ", $rows['privacy']['body']);
        $this->assertStringContainsString("\n- ", $rows['privacy']['body']);
        $this->assertStringContainsString("\n### ", $rows['faq']['body']);
        $this->assertNotNull($rows['returns']['body_en']);
        $this->assertNull($rows['about']['body_en'], 'English only where it exists');
        $this->assertStringNotContainsString('في التطبيق: افتح حسابي', $rows['delete-account']['body'], 'appDeletion stays out');
    }

    public function testSecondRunChangesNothing(): void
    {
        (new PolicyPagesSeeder())->seed();
        $before = $this->rows();
        $res    = (new PolicyPagesSeeder())->seed();
        $this->assertSame([], $res['inserted']);
        $this->assertSame([], $res['replaced']);
        $this->assertEqualsCanonicalizing(self::SLUGS, $res['kept']);
        $this->assertSame($before, $this->rows());
    }

    public function testAnEditedPageIsNeverTouched(): void
    {
        (new PolicyPagesSeeder())->seed();
        $admin = $this->tokenFor((new \App\Models\UserModel())->where('role', 'admin')->first());
        $id    = (int) $this->rows()['about']['id'];
        $this->api('PATCH', "/api/v1/admin/pages/$id", $admin, ['body' => 'نص المالك المعدل'])->assertStatus(200);
        // a deleted page is simply created again, an edited one stays
        \Config\Database::connect()->table('pages')->where('slug', 'contact')->delete();
        $res = (new PolicyPagesSeeder())->seed();
        $this->assertSame(['contact'], $res['inserted']);
        $this->assertSame('نص المالك المعدل', $this->rows()['about']['body']);
    }

    public function testLegacyDefaultsAreReplacedOnceButAnEditedLegacyRowIsKept(): void
    {
        $db  = \Config\Database::connect();
        $t   = '2026-11-20 10:00:00';
        $db->table('pages')->insert(['slug' => 'terms', 'title' => 'شروط الاستخدام', 'body' => 'نص قديم', 'is_active' => 1, 'created_at' => $t, 'updated_at' => $t]);
        $db->table('pages')->insert(['slug' => 'about', 'title' => 'عن', 'body' => 'نص المالك قبل الترقية', 'is_active' => 1, 'created_at' => $t, 'updated_at' => '2026-11-25 10:00:00']);
        $res = (new PolicyPagesSeeder())->seed();
        $this->assertContains('terms', $res['replaced']);
        $this->assertContains('about', $res['kept']);
        $rows = $this->rows();
        $this->assertStringContainsString('## ', $rows['terms']['body']);
        $this->assertSame('نص المالك قبل الترقية', $rows['about']['body']);
    }

    public function testLegacyDefaultRewrittenBySystemMigrationsIsStillReplaced(): void
    {
        $db = \Config\Database::connect();
        $db->table('pages')->insert(['slug' => 'returns', 'title' => 'سياسة الاستلام والتسليم', 'body' => "نحرص على الشفافية:\n1. الأجهزة المعروضة مستوردة.\n2. يتأكد المشتري من مطابقة الجهاز.", 'is_active' => 1, 'created_at' => '2026-11-20 10:00:00', 'updated_at' => '2026-11-30 10:00:00']);
        $db->table('pages')->insert(['slug' => 'about', 'title' => 'عن', 'body' => 'ويكس تكنولوجي - متجر لأجهزة اللابتوب ومستلزمات الحواسيب. مع نظام تثبيت السعر.', 'is_active' => 1, 'created_at' => '2026-11-20 10:00:00', 'updated_at' => '2026-11-30 10:00:00']);
        $res = (new PolicyPagesSeeder())->seed();
        $this->assertContains('returns', $res['replaced']);
        $this->assertContains('about', $res['replaced']);
        $this->assertStringNotContainsString('الأجهزة المعروضة مستوردة', $this->rows()['returns']['body']);
        $this->assertStringContainsString('{{return_window}}', $this->rows()['returns']['body']);
    }

    public function testSpecialSeederClassAndUpgradeEndpointSeedToo(): void
    {
        \Config\Database::seeder()->setSilent(true)->call(\App\Database\Seeds\PolicyPagesSeeder::class);
        $this->assertCount(8, $this->rows());

        $db = \Config\Database::connect();
        $db->table('pages')->where('slug', 'faq')->delete();
        putenv('CRON_TOKEN=' . self::CRON);
        $_ENV['CRON_TOKEN'] = $_SERVER['CRON_TOKEN'] = self::CRON;
        $res = $this->withHeaders(['X-Cron-Token' => self::CRON])->post('api/v1/internal/upgrade');
        $res->assertStatus(200);
        $this->assertSame(['faq'], $this->json($res)['data']['pages']['inserted']);
        $this->assertCount(8, $this->rows());
        putenv('CRON_TOKEN');
        unset($_ENV['CRON_TOKEN'], $_SERVER['CRON_TOKEN']);
    }

    public function testServedSeededPagesResolveEveryTokenExceptTheFormBlock(): void
    {
        (new PolicyPagesSeeder())->seed();
        foreach (self::SLUGS as $slug) {
            foreach (['ar', 'en'] as $lang) {
                $d = $this->json($this->api('GET', "/api/v1/pages/$slug?lang=$lang"))['data'];
                $this->assertDoesNotMatchRegularExpression('/\{\{(?!delete_account_form\}\})/', $d['body'] . $d['title'], "$slug $lang");
            }
        }
    }
}
