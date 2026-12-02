<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Models\PageModel;
use App\Services\FaqPageConverter;
use App\Services\LegacyPagesDeactivator;
use App\Services\PolicyPagesSeeder;
use App\Validation\Store\PageRequest;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;

/** One page per slug, the legacy privacy-policy row, and the one-time FAQ move into the faq page. @internal */
final class PagesLegacyAndFaqTest extends CIUnitTestCase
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
        $db->table('page_revisions')->truncate();
        $db->table('pages')->truncate();
        $db->table('faq_items')->truncate();
        $db->table('settings')->whereIn('key', ['policy_values', 'shop_address', 'shop_phone', 'working_hours', 'shop_name'])->delete();
        foreach ([FaqPageConverter::REPORT, LegacyPagesDeactivator::REPORT] as $f) {
            @unlink(WRITEPATH . $f);
        }
    }

    private function row(string $slug): ?array
    {
        return \Config\Database::connect()->table('pages')->where('slug', $slug)->get()->getRowArray();
    }

    private function legacyPrivacy(): void
    {
        $now = gmdate('Y-m-d H:i:s');
        \Config\Database::connect()->table('pages')->insert(['slug' => 'privacy-policy', 'title' => 'سياسة الخصوصية القديمة', 'body' => 'نص قديم لسياسة الخصوصية.', 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now]);
    }

    private function faq(string $q, string $a, int $sort, int $active = 1): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $db  = \Config\Database::connect();
        $db->table('faq_items')->insert(['question' => $q, 'answer' => $a, 'sort_order' => $sort, 'is_active' => $active, 'created_at' => $now, 'updated_at' => $now]);

        return (int) $db->insertID();
    }

    // ---- one page per slug ----

    public function testTwoPagesWithTheSameSlugAreImpossible(): void
    {
        $db  = \Config\Database::connect();
        $now = gmdate('Y-m-d H:i:s');
        $row = ['slug' => 'about', 'title' => 'ت', 'body' => 'نص', 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now];
        $db->table('pages')->insert($row);
        $threw = false;
        try {
            $db->table('pages')->insert($row);
        } catch (\Throwable) {
            $threw = true;
        }
        $this->assertTrue($threw, 'the UNIQUE index on pages.slug refuses a second row');
        $this->assertSame(1, $db->table('pages')->where('slug', 'about')->countAllResults());

        $m = new PageModel();
        $this->assertFalse($m->insert(['slug' => 'about', 'title' => 'ت', 'body' => 'نص', 'is_active' => 1]), 'the model rule refuses it too');
        $this->assertArrayHasKey('slug', $m->errors());
        $id = (int) $this->row('about')['id'];
        $this->assertTrue($m->update($id, ['slug' => 'about', 'is_active' => 0]), 'a page keeps its own slug');
    }

    public function testAdminPathsRefuseADuplicateSlugWithAnArabicMessage(): void
    {
        $admin = $this->tokenFor((new \App\Models\UserModel())->where('role', 'admin')->first());
        $this->api('POST', '/api/v1/admin/pages', $admin, ['slug' => 'about', 'title' => 'ت', 'body' => 'نص'])->assertStatus(201);
        $r = $this->api('POST', '/api/v1/admin/pages', $admin, ['slug' => 'about', 'title' => 'ت', 'body' => 'نص']);
        $r->assertStatus(422);
        $this->assertStringContainsString('مستخدم', $this->json($r)['error']['fields']['slug'][0] ?? '');
        $this->api('POST', '/api/v1/admin/pages', $admin, ['slug' => 'other', 'title' => 'ت', 'body' => 'نص', 'is_active' => 0])->assertStatus(201);
        $other = (int) $this->row('other')['id'];
        $this->api('PATCH', "/api/v1/admin/pages/$other", $admin, ['slug' => 'about'])->assertStatus(422);
        $this->api('PATCH', "/api/v1/admin/pages/$other/toggle", $admin)->assertStatus(200);
        $this->assertSame(1, \Config\Database::connect()->table('pages')->where('slug', 'about')->where('is_active', 1)->countAllResults());
    }

    // ---- legacy privacy-policy ----

    public function testLegacyPrivacyPolicyIsDeactivatedNotDeletedAndNeverServed(): void
    {
        $this->legacyPrivacy();
        $res = (new LegacyPagesDeactivator())->run();
        $this->assertSame([], $res['deactivated'], 'no privacy page yet: nothing duplicates it');
        $this->assertSame(1, (int) $this->row('privacy-policy')['is_active']);

        (new PolicyPagesSeeder())->seed();
        $res = (new LegacyPagesDeactivator())->run();
        $this->assertSame('privacy-policy', $res['deactivated'][0]['slug']);
        $legacy = $this->row('privacy-policy');
        $this->assertNotNull($legacy, 'never deleted');
        $this->assertSame(0, (int) $legacy['is_active']);
        $this->assertFileExists(WRITEPATH . LegacyPagesDeactivator::REPORT);
        $this->assertSame('privacy-policy', json_decode((string) file_get_contents(WRITEPATH . LegacyPagesDeactivator::REPORT), true)['deactivated'][0]['slug']);

        $this->assertSame([], (new LegacyPagesDeactivator())->run()['deactivated'], 'second run: nothing to do');

        $res  = $this->get('/privacy');
        $res->assertStatus(200);
        $html = $res->response()->getBody();
        $this->assertStringNotContainsString('نص قديم لسياسة الخصوصية', $html);
        $this->assertStringNotContainsString('سياسة الخصوصية القديمة', $html);
        $d = $this->json($this->get('/api/v1/pages/privacy'))['data'];
        $this->assertSame('privacy', $d['slug']);
        $this->assertStringNotContainsString('نص قديم', $d['body']);
        $this->get('/api/v1/pages/privacy-policy')->assertStatus(404);
        $slugs = array_column($this->json($this->get('/api/v1/pages/overrides'))['data'] ?? [], 'slug');
        $this->assertNotContains('privacy-policy', $slugs);
        $this->assertContains('privacy', $slugs);
    }

    public function testAnotherCustomPageIsNotTouched(): void
    {
        (new PolicyPagesSeeder())->seed();
        $now = gmdate('Y-m-d H:i:s');
        \Config\Database::connect()->table('pages')->insert(['slug' => 'warranty', 'title' => 'ضمان', 'body' => 'نص', 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $res = (new LegacyPagesDeactivator())->run();
        $this->assertSame([], $res['deactivated']);
        $this->assertSame(['warranty'], $res['custom_kept']);
        $this->assertSame(1, (int) $this->row('warranty')['is_active']);
    }

    // ---- faq ----

    public function testSeededFaqPageGetsTheActiveEntriesInOrderAndBadOnesAreSkipped(): void
    {
        (new PolicyPagesSeeder())->seed();
        $before = $this->row('faq');
        $b = $this->faq('سؤال ثان؟', 'جواب ثان.', 2);
        $a = $this->faq('سؤال أول؟', 'جواب أول.', 1);
        $off = $this->faq('سؤال مخفي؟', 'جواب مخفي.', 3, 0);
        $ban = $this->faq('سؤال ممنوع؟', 'نقدم جودة عالية لكل عميل', 4);
        $ret = $this->faq('هل أرجع الجهاز؟', 'يمكنك إرجاع الجهاز خلال 7 أيام', 5);
        $tok = $this->faq('سؤال برمز؟', 'اتصل على {{shop_phone}} أو {{nope}}', 6);

        $res = (new FaqPageConverter())->run();
        $this->assertSame('converted', $res['status']);
        $this->assertSame([$a, $b], $res['migrated']);
        $this->assertEqualsCanonicalizing([$ban, $ret, $tok], array_column($res['skipped'], 'id'));
        $after = $this->row('faq');
        $this->assertStringStartsWith($before['body'], $after['body'], 'existing text kept');
        $this->assertStringContainsString("\n\n## أسئلة المتجر\n\n### سؤال أول؟\nجواب أول.\n\n### سؤال ثان؟\nجواب ثان.", $after['body']);
        $this->assertStringNotContainsString('مخفي', $after['body']);
        $this->assertStringNotContainsString('جودة عالية', $after['body']);
        $this->assertSame($before['seeded_hash'], $after['seeded_hash']);
        $this->assertNull($after['edited_at']);
        [, $errors] = PageRequest::check(['slug' => 'faq', 'title' => $after['title'], 'body' => $after['body']], null);
        $this->assertSame([], $errors, 'the stored text passes the admin validation');
        $rev = \Config\Database::connect()->table('page_revisions')->where('page_id', $after['id'])->get()->getResultArray();
        $this->assertCount(1, $rev);
        $this->assertSame($before['body'], $rev[0]['body'], 'previous text restorable');
        $this->assertSame(6, \Config\Database::connect()->table('faq_items')->countAllResults(), 'nothing deleted');
        $report = json_decode((string) file_get_contents(WRITEPATH . FaqPageConverter::REPORT), true);
        $this->assertCount(3, $report['skipped']);

        $this->assertSame('already', (new FaqPageConverter())->run()['status'], 'second run is a no-op');
        $this->assertSame($after['body'], $this->row('faq')['body']);
        $this->assertSame([], (new PolicyPagesSeeder())->seed()['replaced']);
        $this->assertSame($after['body'], $this->row('faq')['body'], 'the seeder keeps it');
    }

    public function testAnEditedFaqPageIsLeftAloneAndTheEntriesAreListed(): void
    {
        (new PolicyPagesSeeder())->seed();
        \Config\Database::connect()->table('pages')->where('slug', 'faq')->update(['body' => 'نص عدّله المدير.', 'edited_at' => gmdate('Y-m-d H:i:s')]);
        $id = $this->faq(str_repeat('س', 60), 'جواب.', 1);
        $res = (new FaqPageConverter())->run();
        $this->assertSame('page_edited', $res['status']);
        $this->assertSame('نص عدّله المدير.', $this->row('faq')['body']);
        $this->assertSame([['id' => $id, 'question' => str_repeat('س', 40)]], $res['unmigrated']);
        $report = json_decode((string) file_get_contents(WRITEPATH . FaqPageConverter::REPORT), true);
        $this->assertSame($id, $report['unmigrated'][0]['id']);
        $this->assertSame(1, \Config\Database::connect()->table('faq_items')->countAllResults());
    }

    public function testNoEntriesOrNoPageChangesNothing(): void
    {
        $this->assertSame('no_page', (new FaqPageConverter())->run()['status']);
        $this->faq('س؟', 'ج.', 1);
        $this->assertSame('no_page', (new FaqPageConverter())->run()['status']);
        \Config\Database::connect()->table('faq_items')->truncate();
        (new PolicyPagesSeeder())->seed();
        $this->assertSame('no_entries', (new FaqPageConverter())->run()['status']);
        $this->assertFileDoesNotExist(WRITEPATH . FaqPageConverter::REPORT);
    }
}
