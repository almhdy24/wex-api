<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Services\PolicyPagesSeeder;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

/** Script-free HTML of the 8 store pages for crawlers and Play reviewers. @internal */
final class PageHtmlTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private const SLUGS = ['privacy', 'terms', 'returns', 'delivery', 'contact', 'faq', 'delete-account', 'about'];

    protected function setUp(): void
    {
        parent::setUp();
        $db = \Config\Database::connect();
        $db->table('page_revisions')->truncate();
        $db->table('pages')->truncate();
        $db->table('settings')->whereIn('key', ['policy_values', 'shop_address', 'shop_phone', 'working_hours'])->delete();
        (new PolicyPagesSeeder())->seed();
    }

    private function put(string $slug, string $body, array $more = []): void
    {
        \Config\Database::connect()->table('pages')->where('slug', $slug)->update(['body' => $body, 'updated_at' => gmdate('Y-m-d H:i:s')] + $more);
    }

    public function testEachOfTheEightUrlsIsCompleteStaticHtmlWithThePageText(): void
    {
        foreach (self::SLUGS as $slug) {
            $res = $this->get('/' . $slug);
            $res->assertStatus(200);
            $this->assertStringStartsWith('text/html', $res->response()->getHeaderLine('Content-Type'), $slug);
            $html = $res->response()->getBody();
            $this->assertStringContainsString('<html lang="ar" dir="rtl">', $html, $slug);
            $this->assertStringContainsString('<h1>', $html);
            $this->assertStringContainsString('<link rel="canonical"', $html);
            $this->assertStringContainsString('<meta name="description"', $html);
            $this->assertStringContainsString('href="/"', $html, 'link back to the site');
            $this->assertStringNotContainsString('<script', $html, $slug);
            $this->assertStringNotContainsString('{{', $html, $slug);
            $this->assertSame("default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; base-uri 'none'; form-action 'none'; frame-ancestors 'self'", $res->response()->getHeaderLine('Content-Security-Policy'));
            $d = $this->json($this->get("/api/v1/pages/$slug"))['data'];
            $first = trim(explode("\n", $d['body'])[0]);
            $this->assertStringContainsString(htmlspecialchars($first, ENT_QUOTES, 'UTF-8'), $html, "$slug: page text is in the raw HTML");
            // the API alias serves the same document
            $this->assertSame($html, $this->get("/api/v1/pages/$slug/html")->response()->getBody());
        }
    }

    private function json($res): array
    {
        return json_decode($res->getJSON(), true) ?? [];
    }

    public function testStructureHeadingsListsParagraphsAndTokens(): void
    {
        \Config\Database::connect()->table('settings')->insert(['key' => 'shop_address', 'value' => 'أم درمان', 'updated_at' => gmdate('Y-m-d H:i:s')]);
        $this->put('about', "فقرة أولى\nسطر ثان\n\n## عنوان رئيسي\n\n### عنوان فرعي\n\n- بند أول\n- بند ثان\n\nالعنوان {{shop_address}} والبريد {{contact_email}}");
        $html = $this->get('/about')->response()->getBody();
        $this->assertStringContainsString('<p>فقرة أولى<br>سطر ثان</p>', $html);
        $this->assertMatchesRegularExpression('~<h2 id="s\d+">عنوان رئيسي</h2>~u', $html);
        $this->assertMatchesRegularExpression('~<h3 id="s\d+">عنوان فرعي</h3>~u', $html);
        $this->assertStringContainsString('<ul><li>بند أول</li><li>بند ثان</li></ul>', $html);
        $this->assertStringContainsString('أم درمان', $html);
        $this->assertStringContainsString('<a href="mailto:support@wex-technology.com"', $html);
    }

    public function testEverythingIsEscapedAndOnlySafeLinksAreLinked(): void
    {
        $evil = "<script>alert(1)</script> \"quoted\" <img src=x onerror=alert(1)> https://ok.example/a?b=1&c=2 javascript:alert(1) tel:+249912345678";
        $this->put('about', $evil, ['title' => '<b>"x"</b>']);
        $html = $this->get('/about')->response()->getBody();
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringContainsString('&lt;b&gt;&quot;x&quot;&lt;/b&gt;', $html);
        $this->assertStringContainsString('<a href="https://ok.example/a?b=1&amp;c=2"', $html);
        $this->assertStringContainsString('<a href="tel:+249912345678"', $html);
        $this->assertStringNotContainsString('href="javascript', $html);
    }

    public function testDeleteAccountFormTokenBecomesALinkToTheFormPage(): void
    {
        $html = $this->get('/delete-account')->response()->getBody();
        $this->assertStringContainsString('href="/delete-account/request"', $html);
        $this->assertStringNotContainsString('{{delete_account_form}}', $html);
        $this->assertStringContainsString('href="/delete-account/request"', $this->get('/delete-account?lang=en')->response()->getBody());
    }

    public function testEnglishAndLanguageLinks(): void
    {
        $res = $this->get('/privacy?lang=en');
        $res->assertStatus(200);
        $html = $res->response()->getBody();
        $this->assertStringContainsString('<html lang="en" dir="ltr">', $html);
        $this->assertStringContainsString('Privacy Policy', $html);
        $this->assertStringContainsString('rel="canonical" href="', $html);
        $this->assertStringContainsString('/privacy?lang=en"', $html);
        // a page without English text stays Arabic
        $this->assertStringContainsString('<html lang="ar" dir="rtl">', $this->get('/about?lang=en')->response()->getBody());
    }

    public function testLastUpdatedAndEffectiveDate(): void
    {
        $this->put('terms', 'نص', ['effective_date' => '2026-12-01']);
        $html = $this->get('/terms')->response()->getBody();
        $this->assertStringContainsString('تاريخ السريان: 1 ديسمبر 2026', $html);
        $this->assertMatchesRegularExpression('~آخر تحديث: <time datetime="\d{4}-\d\d-\d\dT[^"]+">\d{4}-\d\d-\d\d</time>~u', $html);
    }

    public function testMissingOrInactivePageIsAGeneric404(): void
    {
        \Config\Database::connect()->table('pages')->where('slug', 'about')->update(['is_active' => 0]);
        \Config\Database::connect()->table('pages')->where('slug', 'faq')->delete();
        foreach (['about', 'faq'] as $slug) {
            $res = $this->get('/' . $slug);
            $res->assertStatus(404);
            $this->assertStringStartsWith('text/html', $res->response()->getHeaderLine('Content-Type'));
            $this->assertStringContainsString('الصفحة غير متاحة حاليًا', $res->response()->getBody());
            $this->assertStringNotContainsString('Exception', $res->response()->getBody());
        }
        $this->get('/api/v1/pages/not-a-page/html')->assertStatus(404);
    }

    public function testEtagAndCaching(): void
    {
        $res = $this->get('/returns');
        $this->assertSame('public, max-age=300, must-revalidate', $res->response()->getHeaderLine('Cache-Control'));
        $etag = $res->response()->getHeaderLine('ETag');
        $this->assertNotSame('', $etag);
        $this->withHeaders(['If-None-Match' => $etag])->get('/returns')->assertStatus(304);
        $this->put('returns', 'نص جديد تماما');
        $this->withHeaders(['If-None-Match' => $etag])->get('/returns')->assertStatus(200);
    }
}
