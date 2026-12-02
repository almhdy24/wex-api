<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Models\PageRevisionModel;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;

/** Admin-editable store pages: validation, protected pages, revisions, public shapes, caching. @internal */
final class PagesAdminTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private string $admin = '';

    protected function setUp(): void
    {
        parent::setUp();
        $db = \Config\Database::connect();
        $db->table('page_revisions')->truncate();
        $db->table('pages')->truncate();
        $db->table('settings')->whereIn('key', ['policy_values', 'shop_address', 'shop_phone', 'working_hours', 'shop_name'])->delete();
        $this->admin = $this->tokenFor((new \App\Models\UserModel())->where('role', 'admin')->first());
    }

    private function long(string $extra = ''): string
    {
        return str_repeat('هذه فقرة نص عادية عن المتجر وخدماته. ', 12) . $extra;
    }

    private function create(array $o = [])
    {
        return $this->api('POST', '/api/v1/admin/pages', $this->admin, $o + ['slug' => 'about', 'title' => 'عن المتجر', 'body' => 'نص بسيط عن المتجر.']);
    }

    private function id(string $slug): int
    {
        return (int) \Config\Database::connect()->table('pages')->where('slug', $slug)->get()->getRowArray()['id'];
    }

    private function fieldError($res, string $field): string
    {
        $res->assertStatus(422);
        $j = $this->json($res);
        $this->assertNotEmpty($j['error']['request_id']);

        return implode(' ', $j['error']['fields'][$field] ?? ['<none>']);
    }

    // ---- slugs, sizes, screening ----

    public function testTheEightSlugsAreValidAndBadSlugsAreRefused(): void
    {
        foreach (['privacy', 'terms', 'returns', 'delivery', 'contact', 'faq', 'delete-account', 'about'] as $slug) {
            $body = in_array($slug, ['privacy', 'terms', 'delete-account'], true)
                ? $this->long('{{contact_email}} {{delete_account_form}}') : 'نص.';
            $this->create(['slug' => $slug, 'body' => $body])->assertStatus(201);
        }
        foreach (['Bad Slug', 'UPPER', 'a_b', '-x', 'x-', 'overrides', str_repeat('a', 65), ''] as $slug) {
            $this->assertNotSame('<none>', $this->fieldError($this->create(['slug' => $slug]), 'slug'), $slug);
        }
        $this->assertStringContainsString('مستخدم', $this->fieldError($this->create(['slug' => 'about']), 'slug'));
    }

    public function testSizeLimits(): void
    {
        $this->create(['slug' => 'big', 'body' => str_repeat('ا', 60000)])->assertStatus(201);
        $this->assertNotSame('<none>', $this->fieldError($this->create(['slug' => 'big2', 'body' => str_repeat('ا', 60001)]), 'body'));
        $this->create(['slug' => 't1', 'title' => str_repeat('ا', 120)])->assertStatus(201);
        $this->assertNotSame('<none>', $this->fieldError($this->create(['slug' => 't2', 'title' => str_repeat('ا', 121)]), 'title'));
        $this->assertNotSame('<none>', $this->fieldError($this->create(['slug' => 't3', 'body' => '']), 'body'));
    }

    public function testScreeningBannedPhrasesCurrencyTokensAndLinks(): void
    {
        $this->assertNotSame('<none>', $this->fieldError($this->create(['slug' => 's1', 'body' => 'نقدم جودة عالية لكل عميل']), 'body'));
        $this->assertNotSame('<none>', $this->fieldError($this->create(['slug' => 's2', 'title' => 'السعر بالدولار']), 'title'));
        $this->assertNotSame('<none>', $this->fieldError($this->create(['slug' => 's3', 'body' => 'سعر الصرف اليوم']), 'body'));
        $msg = $this->fieldError($this->create(['slug' => 's4', 'body' => 'مرحبا {{foo}} و{{bar}} و{{brand}}']), 'body');
        $this->assertStringContainsString('{{foo}}', $msg);
        $this->assertStringContainsString('{{bar}}', $msg);
        $this->assertStringNotContainsString('{{brand}}', $msg);
        foreach (['javascript:alert(1)', 'http://example.com', 'data:text/html,x', 'ftp://x.y'] as $i => $link) {
            $this->assertNotSame('<none>', $this->fieldError($this->create(['slug' => 'l' . $i, 'body' => 'انظر ' . $link]), 'body'), $link);
        }
        $this->create(['slug' => 'ok1', 'body' => 'https://wex-technology.com mailto:a@b.co tel:+249912345678'])->assertStatus(201);
        $this->assertNotSame('<none>', $this->fieldError($this->create(['slug' => 'r1', 'body' => 'يمكنك إرجاع الجهاز خلال 7 أيام']), 'body'));
        $this->assertNotSame('<none>', $this->fieldError($this->create(['slug' => 'r2', 'body' => "## عنوان\nنص لا بأس به\nويمكنك استبدال الجهاز بعد الاستلام"]), 'body'));
    }

    public function testAllThirteenPolicyTokensAndShopTokensAreAccepted(): void
    {
        $t = implode(' ', array_map(static fn (string $k): string => '{{' . $k . '}}', array_merge(\App\Libraries\PolicyValues::KEYS, ['shop_address', 'shop_phone', 'shop_whatsapp', 'working_hours', 'brand', 'lock_duration', 'lock_hours'])));
        $this->create(['slug' => 'tokens', 'body' => $t])->assertStatus(201);
    }

    public function testTagsAreStripped(): void
    {
        $this->create(['slug' => 'tags', 'body' => 'نص <b>غامق</b> و<script>alert(1)</script>عادي'])->assertStatus(201);
        $body = \Config\Database::connect()->table('pages')->where('slug', 'tags')->get()->getRowArray()['body'];
        $this->assertStringNotContainsString('<', $body);
        $this->assertStringNotContainsString('</script', $body);
    }

    public function testEffectiveDate(): void
    {
        $r = $this->create(['slug' => 'dated', 'effective_date' => '2026-12-01']);
        $r->assertStatus(201);
        $this->assertSame('2026-12-01', $this->json($r)['data']['effective_date']);
        $id = $this->id('dated');
        $this->assertNotSame('<none>', $this->fieldError($this->api('PATCH', "/api/v1/admin/pages/$id", $this->admin, ['effective_date' => '2026-02-30']), 'effective_date'));
        $r = $this->api('PATCH', "/api/v1/admin/pages/$id", $this->admin, ['effective_date' => null]);
        $r->assertStatus(200);
        $this->assertNull($this->json($r)['data']['effective_date']);
    }

    // ---- protected pages ----

    public function testProtectedPagesCannotBeDeletedDeactivatedEmptiedOrShortened(): void
    {
        $ok = [
            'privacy'        => $this->long('{{contact_email}}'),
            'terms'          => $this->long(),
            'delete-account' => $this->long('{{delete_account_form}}'),
        ];
        foreach ($ok as $slug => $body) {
            $this->create(['slug' => $slug, 'body' => $body])->assertStatus(201);
            $id = $this->id($slug);
            $this->api('DELETE', "/api/v1/admin/pages/$id", $this->admin)->assertStatus(422);
            $this->api('PATCH', "/api/v1/admin/pages/$id/toggle", $this->admin)->assertStatus(422);
            $this->assertNotSame('<none>', $this->fieldError($this->api('PATCH', "/api/v1/admin/pages/$id", $this->admin, ['is_active' => false]), 'is_active'));
            $this->assertNotSame('<none>', $this->fieldError($this->api('PATCH', "/api/v1/admin/pages/$id", $this->admin, ['body' => '']), 'body'));
            $this->assertStringContainsString('300', $this->fieldError($this->api('PATCH', "/api/v1/admin/pages/$id", $this->admin, ['body' => 'قصير {{contact_email}} {{delete_account_form}}']), 'body'));
            $this->assertNotSame('<none>', $this->fieldError($this->api('PATCH', "/api/v1/admin/pages/$id", $this->admin, ['slug' => 'renamed']), 'slug'));
            $this->assertSame(1, \Config\Database::connect()->table('pages')->where('slug', $slug)->where('is_active', 1)->countAllResults());
        }
        // creating a protected page too short / inactive is refused as well
        \Config\Database::connect()->table('pages')->truncate();
        $this->assertNotSame('<none>', $this->fieldError($this->create(['slug' => 'terms', 'body' => 'قصير']), 'body'));
        $this->assertNotSame('<none>', $this->fieldError($this->create(['slug' => 'terms', 'body' => $this->long(), 'is_active' => false]), 'is_active'));
    }

    public function testRequiredTokensOnProtectedPages(): void
    {
        $this->create(['slug' => 'delete-account', 'body' => $this->long('{{delete_account_form}}')])->assertStatus(201);
        $this->create(['slug' => 'privacy', 'body' => $this->long('{{contact_email}}')])->assertStatus(201);
        $del = $this->id('delete-account');
        $pri = $this->id('privacy');
        $this->assertStringContainsString('delete_account_form', $this->fieldError($this->api('PATCH', "/api/v1/admin/pages/$del", $this->admin, ['body' => $this->long()]), 'body'));
        $this->assertStringContainsString('contact_email', $this->fieldError($this->api('PATCH', "/api/v1/admin/pages/$pri", $this->admin, ['body' => $this->long()]), 'body'));
        $this->api('PATCH', "/api/v1/admin/pages/$pri", $this->admin, ['body' => $this->long('بريدنا {{contact_email}} شكرا')])->assertStatus(200);
        // an unprotected page may be deleted and deactivated
        $this->create(['slug' => 'about'])->assertStatus(201);
        $a = $this->id('about');
        $this->api('PATCH', "/api/v1/admin/pages/$a/toggle", $this->admin)->assertStatus(200);
        $this->api('DELETE', "/api/v1/admin/pages/$a", $this->admin)->assertStatus(200);
    }

    // ---- access ----

    public function testOnlyAdminEditsAndRestores(): void
    {
        $this->create()->assertStatus(201);
        $id    = $this->id('about');
        $staff = $this->tokenFor($this->makeUser('pages-staff@example.test', 'staff'));
        $cust  = $this->tokenFor($this->makeUser('pages-cust@example.test'));
        $this->api('PATCH', "/api/v1/admin/pages/$id", $staff, ['title' => 'x'])->assertStatus(403);
        $this->api('GET', "/api/v1/admin/pages/$id/revisions", $staff)->assertStatus(403);
        $this->api('POST', "/api/v1/admin/pages/$id/restore/1", $staff)->assertStatus(403);
        $this->api('PATCH', "/api/v1/admin/pages/$id", $cust, ['title' => 'x'])->assertStatus(403);
        $this->api('PATCH', "/api/v1/admin/pages/$id", null, ['title' => 'x'])->assertStatus(401);
    }

    public function testStaffCanOnlyReadPages(): void
    {
        $this->create(['slug' => 'about', 'body' => 'نص بسيط.'])->assertStatus(201);
        $id    = $this->id('about');
        $staff = $this->tokenFor($this->makeUser('pages-staff2@example.test', 'staff'));
        $cust  = $this->tokenFor($this->makeUser('pages-cust2@example.test'));
        foreach ([$staff, $cust] as $tok) {
            $this->api('POST', '/api/v1/admin/pages', $tok, ['slug' => 'x1', 'title' => 'ت', 'body' => 'نص'])->assertStatus(403);
            $this->api('PATCH', "/api/v1/admin/pages/$id", $tok, ['title' => 'x'])->assertStatus(403);
            $this->api('PATCH', "/api/v1/admin/pages/$id/toggle", $tok)->assertStatus(403);
            $this->api('DELETE', "/api/v1/admin/pages/$id", $tok)->assertStatus(403);
            $this->api('POST', "/api/v1/admin/pages/$id/restore/1", $tok)->assertStatus(403);
            $this->api('GET', "/api/v1/admin/pages/$id/revisions", $tok)->assertStatus(403);
        }
        $this->assertSame(0, \Config\Database::connect()->table('pages')->where('slug', 'x1')->countAllResults());
        $this->api('GET', '/api/v1/admin/pages', $staff)->assertStatus(200);
        $this->api('GET', "/api/v1/admin/pages/$id", $staff)->assertStatus(200);
        $this->api('GET', '/api/v1/admin/pages', $cust)->assertStatus(403);
        $this->assertNotNull(\Config\Database::connect()->table('pages')->where('id', $id)->get()->getRowArray(), 'still there after the refused delete');
    }

    // ---- revisions ----

    public function testRevisionsKeepTenAndRestoreWorks(): void
    {
        $this->create(['slug' => 'about', 'body' => 'نسخة صفر'])->assertStatus(201);
        $id = $this->id('about');
        for ($i = 1; $i <= 12; $i++) {
            $this->api('PATCH', "/api/v1/admin/pages/$id", $this->admin, ['body' => "نسخة رقم $i"])->assertStatus(200);
        }
        $list = $this->json($this->api('GET', "/api/v1/admin/pages/$id/revisions", $this->admin))['data']['items'];
        $this->assertCount(PageRevisionModel::KEEP, $list);
        $this->assertSame('نسخة رقم 11', $list[0]['body'], 'newest first: the version a save replaced');
        $this->assertSame('نسخة رقم 2', $list[9]['body']);
        foreach (['id', 'page_id', 'title', 'body', 'effective_date', 'user_id', 'created_at', 'body_length'] as $k) {
            $this->assertArrayHasKey($k, $list[0]);
        }
        $this->assertNotNull($list[0]['user_id']);

        $r = $this->api('POST', "/api/v1/admin/pages/$id/restore/" . $list[3]['id'], $this->admin);
        $r->assertStatus(200);
        $this->assertSame('نسخة رقم 8', $this->json($r)['data']['body']);
        $after = $this->json($this->api('GET', "/api/v1/admin/pages/$id/revisions", $this->admin))['data']['items'];
        $this->assertCount(10, $after);
        $this->assertSame('نسخة رقم 12', $after[0]['body'], 'the replaced version can be restored too');
        // a revision of another page is not restorable
        $this->create(['slug' => 'other'])->assertStatus(201);
        $o = $this->id('other');
        $this->api('POST', "/api/v1/admin/pages/$o/restore/" . $list[3]['id'], $this->admin)->assertStatus(404);
        $this->api('POST', "/api/v1/admin/pages/$id/restore/999999", $this->admin)->assertStatus(404);
    }

    public function testUnchangedSaveAndToggleMakeNoRevision(): void
    {
        $this->create(['slug' => 'about', 'body' => 'ثابت'])->assertStatus(201);
        $id = $this->id('about');
        $this->api('PATCH', "/api/v1/admin/pages/$id", $this->admin, ['body' => 'ثابت'])->assertStatus(200);
        $this->api('PATCH', "/api/v1/admin/pages/$id/toggle", $this->admin)->assertStatus(200);
        $this->assertSame(0, \Config\Database::connect()->table('page_revisions')->countAllResults());
    }

    public function testRestoreRevalidatesAndDeleteRemovesRevisions(): void
    {
        $this->create(['slug' => 'about', 'body' => 'نسخة صفر'])->assertStatus(201);
        $id = $this->id('about');
        $this->api('PATCH', "/api/v1/admin/pages/$id", $this->admin, ['body' => 'نسخة واحد'])->assertStatus(200);
        $rev = (int) \Config\Database::connect()->table('page_revisions')->get()->getRowArray()['id'];
        \Config\Database::connect()->table('page_revisions')->where('id', $rev)->update(['body' => 'نقدم جودة عالية']);
        $this->api('POST', "/api/v1/admin/pages/$id/restore/$rev", $this->admin)->assertStatus(422);
        $this->api('DELETE', "/api/v1/admin/pages/$id", $this->admin)->assertStatus(200);
        $this->assertSame(0, \Config\Database::connect()->table('page_revisions')->countAllResults());
    }

    public function testAuditEntriesCarryNoPageText(): void
    {
        $this->create(['slug' => 'about', 'body' => 'نص سري جدا ' . str_repeat('ب', 500)])->assertStatus(201);
        $id = $this->id('about');
        $this->api('PATCH', "/api/v1/admin/pages/$id", $this->admin, ['body' => 'نص ثان'])->assertStatus(200);
        $rows = \Config\Database::connect()->table('audit_logs')->where('entity', 'page')->get()->getResultArray();
        $actions = array_column($rows, 'action');
        $this->assertContains('page_created', $actions);
        $this->assertContains('page_updated', $actions);
        foreach ($rows as $row) {
            if ($row['action'] === 'page_toggled') {
                continue;
            }
            $this->assertStringNotContainsString('نص سري جدا', (string) $row['details']);
            $this->assertStringContainsString('body_length', (string) $row['details']);
        }
    }

    // ---- public ----

    public function testPublicPageShapeEtagAndLang(): void
    {
        \Config\Database::connect()->table('settings')->insert(['key' => 'shop_address', 'value' => 'أم درمان', 'updated_at' => gmdate('Y-m-d H:i:s')]);
        $this->create(['slug' => 'about', 'title' => 'عن المتجر', 'body' => 'مقرنا {{shop_address}} وكيان {{legal_entity}}', 'title_en' => 'About', 'body_en' => 'Our shop is at {{shop_address}} by {{legal_entity}}', 'effective_date' => '2026-12-01'])->assertStatus(201);

        $res = $this->api('GET', '/api/v1/pages/about');
        $res->assertStatus(200);
        $d = $this->json($res)['data'];
        $this->assertEqualsCanonicalizing(['slug', 'title', 'body', 'effective_date', 'updated_at', 'etag', 'lang'], array_keys($d));
        $this->assertSame('مقرنا أم درمان وكيان ويكس تكنولوجي', $d['body']);
        $this->assertSame('2026-12-01', $d['effective_date']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $d['updated_at']);
        $cc = $res->response()->getHeaderLine('Cache-Control');
        $this->assertSame('public, max-age=300, must-revalidate', $cc);
        $etag = $res->response()->getHeaderLine('ETag');
        $this->assertNotSame('', $etag);
        $this->api('GET', '/api/v1/pages/about', null, null, ['If-None-Match' => $etag])->assertStatus(304);

        $en = $this->json($this->api('GET', '/api/v1/pages/about?lang=en'))['data'];
        $this->assertSame('Our shop is at أم درمان by Wex Technology', $en['body']);
        $this->assertSame('About', $en['title']);
        $this->assertSame('en', $en['lang']);
        $this->assertNotSame($d['etag'], $en['etag']);

        // an edit changes the validator: the old ETag no longer matches
        $id = $this->id('about');
        $this->api('PATCH', "/api/v1/admin/pages/$id", $this->admin, ['body' => 'نص جديد'])->assertStatus(200);
        $this->api('GET', '/api/v1/pages/about', null, null, ['If-None-Match' => $etag])->assertStatus(200);
    }

    public function testEnglishFallsBackToArabicWhenThereIsNoEnglishText(): void
    {
        $this->create(['slug' => 'about', 'body' => 'نص عربي'])->assertStatus(201);
        $d = $this->json($this->api('GET', '/api/v1/pages/about?lang=en'))['data'];
        $this->assertSame('نص عربي', $d['body']);
        $this->assertSame('ar', $d['lang']);
    }

    public function testFormTokenStaysInThePublicBodyAndPolicyValuesFillTheRest(): void
    {
        $this->api('PATCH', '/api/v1/admin/settings', $this->admin, ['policy_values' => ['effective_date' => '2026-11-30', 'hosting_country' => 'ألمانيا.']])->assertStatus(200);
        $this->create(['slug' => 'delete-account', 'body' => $this->long('{{grace_days}} {{retention_days}} {{effective_date}} {{hosting_country}} {{contact_email}} {{brand}} {{delivery_time}}') . "\n\n{{delete_account_form}}"])->assertStatus(201);
        $b = $this->json($this->api('GET', '/api/v1/pages/delete-account'))['data']['body'];
        $this->assertStringContainsString('14 1825 30 نوفمبر 2026 ألمانيا support@wex-technology.com', $b);
        $this->assertStringContainsString('{{delete_account_form}}', $b);
        $this->assertStringContainsString('Wex Technology —', $b, 'an unset value renders as a dash');
        $this->assertDoesNotMatchRegularExpression('/\{\{(?!delete_account_form)/', $b);
    }

    public function testInactiveMissingAndEmptyPagesAre404AndOverridesListsActiveOnly(): void
    {
        $this->create(['slug' => 'about'])->assertStatus(201);
        $this->create(['slug' => 'contact', 'is_active' => false])->assertStatus(201);
        $this->api('GET', '/api/v1/pages/contact')->assertStatus(404);
        $this->api('GET', '/api/v1/pages/nope')->assertStatus(404);
        $this->api('GET', '/api/v1/pages/about')->assertStatus(200);
        \Config\Database::connect()->table('pages')->insert(['slug' => 'empty', 'title' => 'فارغ', 'body' => '', 'is_active' => 1, 'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s')]);
        $this->api('GET', '/api/v1/pages/empty')->assertStatus(404);

        $res = $this->api('GET', '/api/v1/pages/overrides');
        $res->assertStatus(200);
        $items = $this->json($res)['data'];
        $this->assertSame(['about'], array_column($items, 'slug'));
        $this->assertEqualsCanonicalizing(['slug', 'title', 'updated_at'], array_keys($items[0]));
        $this->assertStringContainsString('max-age', $res->response()->getHeaderLine('Cache-Control'));
        $etag = $res->response()->getHeaderLine('ETag');
        $this->api('GET', '/api/v1/pages/overrides', null, null, ['If-None-Match' => $etag])->assertStatus(304);
        $this->api('GET', '/api/v1/content/pages/overrides')->assertStatus(200);
        // the list of active pages is unchanged
        $this->assertContains('about', array_column($this->json($this->api('GET', '/api/v1/pages'))['data'], 'slug'));
    }
}
