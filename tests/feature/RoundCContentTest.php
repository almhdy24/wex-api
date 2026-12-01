<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Services\SettingService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;

/** Round C 5.2 (trust points in /app-config), 5.3 (condition grades and notes), 5.5 (banned phrases on settings/products). @internal */
final class RoundCContentTest extends CIUnitTestCase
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
        $this->admin = $this->tokenFor((new \App\Models\UserModel())->where('role', 'admin')->first());
        \Config\Database::connect()->table('settings')->whereIn('key', ['trust_points'])->delete();
        $s = new SettingService();
        $s->set('lock_hours', '4');
        $s->set('shop_address', '');
    }

    private function cfg(): array
    {
        return $this->json($this->api('GET', '/api/v1/app-config'))['data'];
    }

    public function testDefaultTrustPointsAndExtraKeys(): void
    {
        $d = $this->cfg();
        $this->assertSame(4, $d['price_lock_hours']);
        $this->assertSame('', $d['store_address']);
        $this->assertCount(3, $d['trust_points']);
        $this->assertSame('عاين الجهاز عند الاستلام', $d['trust_points'][0]['title']);
        $this->assertSame('returns', $d['trust_points'][0]['target']);
        $this->assertSame('ادفع بالتحويل البنكي', $d['trust_points'][1]['title']);
        $this->assertSame('يُؤكَّد بعد التحقق من الإشعار', $d['trust_points'][1]['sub']);
        $this->assertSame('terms', $d['trust_points'][1]['target']);
        $this->assertSame('استلام من المحل أو توصيل', $d['trust_points'][2]['title']);
        $this->assertSame('delivery', $d['trust_points'][2]['target']);
        $this->assertArrayNotHasKey('sub', $d['trust_points'][0], 'no sub key when there is nothing to say');
        $this->assertArrayNotHasKey('sub', $d['trust_points'][2], 'the sub key is omitted when the address is empty');
        $this->assertSame(['icon', 'title', 'sub', 'active', 'target'], array_keys($d['trust_points'][1]));
        $this->assertStringNotContainsString('بالجنيه', json_encode($d['trust_points'], JSON_UNESCAPED_UNICODE));
        foreach ($d['trust_points'] as $p) {
            $this->assertTrue($p['active']);
        }
        $this->assertArrayNotHasKey('price_rounding_step', $d);
        $this->assertStringNotContainsString('rounding', json_encode($d));
    }

    public function testAddressAndArabicPluralFollowSettings(): void
    {
        $s = new SettingService();
        $s->set('lock_hours', '2');
        $s->set('shop_address', 'الخرطوم، شارع الستين، بجوار برج الاتصالات الكبير جدا');
        $d = $this->cfg();
        $this->assertSame('الخرطوم، شارع الستين، بجوار برج الاتصالات الكبير جدا', $d['store_address']);
        $this->assertLessThanOrEqual(30, mb_strlen($d['trust_points'][2]['sub']));
        $this->assertNotSame('', $d['trust_points'][2]['sub']);
        // the {duration} token still renders for an admin-written point (Arabic plural)
        $this->api('PATCH', '/api/v1/admin/settings', $this->admin, ['trust_points' => [['icon' => 'clock', 'title' => 'تثبيت السعر', 'sub' => 'يُثبَّت {duration}', 'active' => true]]])->assertStatus(200);
        $this->assertSame('يُثبَّت ساعتين', $this->cfg()['trust_points'][0]['sub']);
        $s->set('lock_hours', '11');
        $this->assertSame('يُثبَّت 11 ساعة', $this->cfg()['trust_points'][0]['sub']);
    }

    public function testAdminEditsTrustPointsAndInactiveOnesAreHidden(): void
    {
        $r = $this->api('PATCH', '/api/v1/admin/settings', $this->admin, ['trust_points' => [
            ['icon' => 'shield', 'title' => 'ضمان على الجهاز', 'sub' => 'ضمان {duration}', 'active' => true],
            ['icon' => 'truck', 'title' => 'توصيل لولايات', 'sub' => '', 'active' => false],
        ]]);
        $r->assertStatus(200);
        $tp = $this->cfg()['trust_points'];
        $this->assertCount(1, $tp);
        $this->assertSame('ضمان 4 ساعات', $tp[0]['sub']);
    }

    public function testTrustPointsValidation(): void
    {
        $mk = static fn (string $t, string $s = '') => ['icon' => 'x', 'title' => $t, 'sub' => $s, 'active' => true];
        $cases = [
            'four points'  => [$mk('أ'), $mk('ب'), $mk('ج'), $mk('د')],
            'long title'   => [$mk('عنوان طويل جدا جدا جدا جدا')],
            'long sub'     => [$mk('عنوان', 'نص فرعي طويل جدا جدا جدا جدا جدا جدا جدا')],
            'banned title' => [$mk('أفضل الأسعار')],
            'banned sub'   => [$mk('ممتاز', 'اكتشف الآن')],
            'dialect'      => [$mk('عايز جهاز')],
        ];
        foreach ($cases as $name => $payload) {
            $r = $this->api('PATCH', '/api/v1/admin/settings', $this->admin, ['trust_points' => $payload]);
            $r->assertStatus(422);
            $this->assertArrayHasKey('trust_points', $this->json($r)['error']['fields'], $name);
        }
        $r = $this->api('PATCH', '/api/v1/admin/settings', $this->admin, ['trust_points' => [$mk('أفضل الأسعار')]]);
        $this->assertSame('هذه العبارة غير مسموحة في النصوص التسويقية: أفضل الأسعار', $this->json($r)['error']['fields']['trust_points'][0]);
        // the default list (owner wording, titles over 18) can be saved back unchanged; any other long title is refused
        $this->api('PATCH', '/api/v1/admin/settings', $this->admin, ['trust_points' => \App\Services\TrustPointsService::DEFAULTS])->assertStatus(200);
    }

    public function testGradeLabelsAndExplainers(): void
    {
        $g = $this->json($this->api('GET', '/api/v1/spec-schema'))['meta']['condition_grades'] ?? null;
        $this->assertNotNull($g);
        $by = array_column($g, null, 'value');
        $this->assertSame('جديد', $by['new']['label']);
        $this->assertSame('حالة ممتازة', $by['A']['label']);
        $this->assertSame('حالة جيدة جدًا', $by['B']['label']);
        $this->assertSame('حالة جيدة', $by['C']['label']);
        $this->assertSame('بدون خدوش ظاهرة.', $by['A']['explain']);
        $this->assertSame('خدوش خفيفة لا تؤثر على الاستخدام.', $by['B']['explain']);
        $this->assertSame('آثار استخدام واضحة، والتفاصيل في ملاحظات الحالة.', $by['C']['explain']);
    }

    public function testConditionNotesPublicAndBannedPhraseRejected(): void
    {
        $db = \Config\Database::connect();
        $row = $db->table('products')->select('id, slug')->where('id', 1)->get()->getRow();
        $bad = $this->api('PATCH', '/api/v1/admin/products/1', $this->admin, ['condition_notes' => 'جودة عالية وشوية خدوش']);
        $bad->assertStatus(422);
        $this->assertStringContainsString('غير مسموحة', $this->json($bad)['error']['fields']['condition_notes'][0]);
        $long = $this->api('PATCH', '/api/v1/admin/products/1', $this->admin, ['condition_notes' => str_repeat('ا', 301)]);
        $long->assertStatus(422);

        $ok = $this->api('PATCH', '/api/v1/admin/products/1', $this->admin, ['condition_grade' => 'C', 'condition_notes' => 'خدش على الغطاء الخلفي وأثر على الزاوية.']);
        $ok->assertStatus(200);
        $d = $this->json($this->api('GET', '/api/v1/products/' . $row->slug))['data'];
        $this->assertSame('خدش على الغطاء الخلفي وأثر على الزاوية.', $d['condition_notes']);
        $this->assertSame('حالة جيدة', $d['condition_grade_label']);
        $this->assertSame('آثار استخدام واضحة، والتفاصيل في ملاحظات الحالة.', $d['condition_grade_explain']);
        $this->assertArrayHasKey('included_items', $d);
    }

    public function testBannedPhrasesAreRejectedOnEveryCustomerFacingAdminField(): void
    {
        $msg = static fn (array $r, string $f): string => (string) ($r['error']['fields'][$f][0] ?? '');
        $p = $this->api('POST', '/api/v1/admin/promotions', $this->admin, ['title' => 'تسوق الآن', 'placement' => 'home_hero', 'action_type' => 'none', 'layout' => 'text']);
        $p->assertStatus(422);
        $this->assertSame('هذه العبارة غير مسموحة في النصوص التسويقية: تسوق الآن', $msg($this->json($p), 'title'));
        $p2 = $this->api('POST', '/api/v1/admin/promotions', $this->admin, ['title' => 'خصم الحواسيب', 'subtitle' => 'عايز جهاز؟', 'placement' => 'home_hero', 'action_type' => 'none', 'layout' => 'text']);
        $p2->assertStatus(422);
        $this->assertStringContainsString('عايز', $msg($this->json($p2), 'subtitle'));

        $a = $this->api('POST', '/api/v1/admin/announcements', $this->admin, ['title' => 'عرض مميز', 'body' => 'نص عادي', 'kind' => 'info']);
        $a->assertStatus(422);
        $this->assertStringContainsString('مميز', $msg($this->json($a), 'title'));

        $b = $this->api('POST', '/api/v1/admin/push/broadcast', $this->admin, ['title' => 'تنبيه', 'body' => 'اكتشف الجديد', 'segment' => 'customers']);
        $b->assertStatus(422);
        $this->assertStringContainsString('اكتشف', $msg($this->json($b), 'body'));
    }
}
