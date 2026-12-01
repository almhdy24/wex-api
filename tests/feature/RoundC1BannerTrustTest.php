<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Libraries\PromotionRules;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;

/** Round C.1 D1/D2: banner text migration, banned slogans, banner limits, trust defaults migration. @internal */
final class RoundC1BannerTrustTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private const PHRASES = ['أجهزة مستوردة بأسعار واضحة', 'نثبّت لك السعر', 'السعر بالجنيه'];

    private string $admin = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->tokenFor((new \App\Models\UserModel())->where('role', 'admin')->first());
    }

    public function testEachRetiredSloganIsRejectedOnPromotionsHeroSlidesAndTrustPoints(): void
    {
        foreach (self::PHRASES as $phrase) {
            $msg = 'هذه العبارة غير مسموحة في النصوص التسويقية: ' . $phrase;

            $e = PromotionRules::validate(['placement' => 'home_hero', 'title' => 'عنوان', 'subtitle' => $phrase . ' اليوم', 'layout' => 'text', 'action_type' => 'none']);
            $this->assertSame($msg, $e['subtitle'] ?? null, "promotion rules: {$phrase}");

            $r = $this->api('POST', '/api/v1/admin/hero-slides', $this->admin, ['title' => 'عنوان', 'subtitle' => $phrase]);
            $r->assertStatus(422);
            $this->assertSame($msg, $this->json($r)['error']['fields']['subtitle'][0] ?? null, "hero slide: {$phrase}");

            $r = $this->api('PATCH', '/api/v1/admin/settings', $this->admin, ['trust_points' => [['icon' => 'x', 'title' => $phrase, 'sub' => '', 'active' => true]]]);
            $r->assertStatus(422);
            $this->assertSame($msg, $this->json($r)['error']['fields']['trust_points'][0] ?? null, "trust point: {$phrase}");
        }
    }

    public function testBannerLimitsAreFortyAndNinetyCharacters(): void
    {
        $this->assertSame([], array_intersect_key(PromotionRules::validate($this->promo(str_repeat('ا', 40), str_repeat('ب', 90))), ['title' => 1, 'subtitle' => 1]));
        $e = PromotionRules::validate($this->promo(str_repeat('ا', 41), str_repeat('ب', 91)));
        $this->assertArrayHasKey('title', $e);
        $this->assertArrayHasKey('subtitle', $e);

        $this->api('POST', '/api/v1/admin/hero-slides', $this->admin, ['title' => str_repeat('ا', 41)])->assertStatus(422);
        $r = $this->api('POST', '/api/v1/admin/hero-slides', $this->admin, ['title' => 'لابتوب يناسب شغلك', 'subtitle' => str_repeat('ب', 91)]);
        $r->assertStatus(422);
        $this->assertArrayHasKey('subtitle', $this->json($r)['error']['fields']);
        $ok = $this->api('POST', '/api/v1/admin/hero-slides', $this->admin, ['title' => str_repeat('ا', 40), 'subtitle' => str_repeat('ب', 90)]);
        $ok->assertStatus(201);
    }

    public function testACopyTitleCannotGoLive(): void
    {
        $e = PromotionRules::validate($this->promo('نسخة: لابتوب يناسب شغلك') + ['is_active' => 1]);
        $this->assertArrayHasKey('title', $e);
        $this->assertArrayNotHasKey('title', PromotionRules::validate($this->promo('نسخة: لابتوب يناسب شغلك') + ['is_active' => 0]));
    }

    public function testBannerMigrationUpdatesOnlyRowsStillHoldingTheOldTexts(): void
    {
        require_once APPPATH . 'Database/Migrations/2026-12-12-000002_UpdateHeroBannerTexts.php';
        $db  = \Config\Database::connect();
        $now = gmdate('Y-m-d H:i:s');
        $old = 'أجهزة مستوردة بأسعار واضحة، ونثبّت لك السعر بعد الطلب';
        $base = ['placement' => 'home_hero', 'layout' => 'text', 'theme' => 'ink', 'platform' => 'all', 'is_active' => 0, 'created_at' => $now, 'updated_at' => $now, 'action_type' => 'none'];
        $db->table('promotions')->insert($base + ['title' => 'لابتوب يناسب شغلك ودراستك', 'subtitle' => $old, 'cta_label' => 'تصفّح الحواسيب']);
        $oldId = (int) $db->insertID();
        $db->table('promotions')->insert($base + ['title' => 'نسخة: لابتوب يناسب شغلك ودراستك', 'subtitle' => $old, 'cta_label' => 'تصفّح الحواسيب']);
        $copyId = (int) $db->insertID();
        $db->table('promotions')->insert($base + ['title' => 'عرض العيد', 'subtitle' => 'نص كتبه المالك', 'cta_label' => 'اشترِ']);
        $editedId = (int) $db->insertID();
        $db->table('hero_slides')->insert(['title' => 'أجهزة لابتوب لأعمالك ودراستك', 'subtitle' => 'أجهزة مستوردة بأسعار واضحة وتثبيت للسعر بعد الطلب', 'button_label' => 'تصفّح الأجهزة', 'sort_order' => 99, 'is_active' => 0, 'created_at' => $now, 'updated_at' => $now]);
        $slideId = (int) $db->insertID();

        $m = new \App\Database\Migrations\UpdateHeroBannerTexts(\Config\Database::forge());
        $m->up();
        $m->up(); // idempotent

        $new = 'اختر من أجهزة HP وDell وLenovo بمواصفات مكتوبة بوضوح، وعاين جهازك عند الاستلام.';
        foreach ([$oldId, $copyId] as $id) {
            $r = $db->table('promotions')->where('id', $id)->get()->getRowArray();
            $this->assertSame('لابتوب يناسب شغلك ودراستك', $r['title']);
            $this->assertSame($new, $r['subtitle']);
            $this->assertSame('تصفّح اللابتوبات', $r['cta_label']);
        }
        $edited = $db->table('promotions')->where('id', $editedId)->get()->getRowArray();
        $this->assertSame(['عرض العيد', 'نص كتبه المالك', 'اشترِ'], [$edited['title'], $edited['subtitle'], $edited['cta_label']], 'an owner edit is never overwritten');
        $slide = $db->table('hero_slides')->where('id', $slideId)->get()->getRowArray();
        $this->assertSame(['لابتوب يناسب شغلك ودراستك', $new, 'تصفّح اللابتوبات'], [$slide['title'], $slide['subtitle'], $slide['button_label']]);

        $m->down();
        $this->assertSame($old, $db->table('promotions')->where('id', $oldId)->get()->getRowArray()['subtitle']);
        $this->assertSame('عرض العيد', $db->table('promotions')->where('id', $editedId)->get()->getRowArray()['title']);

        $db->table('promotions')->whereIn('id', [$oldId, $copyId, $editedId])->delete();
        $db->table('hero_slides')->where('id', $slideId)->delete();
    }

    public function testTrustPointsMigrationReplacesOnlyTheOldDefaultList(): void
    {
        require_once APPPATH . 'Database/Migrations/2026-12-12-000003_UpdateTrustPointsDefaults.php';
        $db  = \Config\Database::connect();
        $m   = new \App\Database\Migrations\UpdateTrustPointsDefaults(\Config\Database::forge());
        $old = [
            ['icon' => 'banknote', 'title' => 'السعر بالجنيه', 'sub' => 'يُثبَّت {duration} بعد الطلب', 'active' => true],
            ['icon' => 'landmark', 'title' => 'الدفع بالتحويل', 'sub' => 'يُؤكَّد بعد التحقق من الإشعار', 'active' => true],
            ['icon' => 'map-pin', 'title' => 'الاستلام والتوصيل', 'sub' => '{address}', 'active' => true],
        ];
        $save = static function (array $v) use ($db): void {
            $db->table('settings')->where('key', 'trust_points')->delete();
            $db->table('settings')->insert(['key' => 'trust_points', 'value' => json_encode($v, JSON_UNESCAPED_UNICODE), 'updated_at' => gmdate('Y-m-d H:i:s')]);
        };
        $read = static fn (): array => json_decode((string) $db->table('settings')->where('key', 'trust_points')->get()->getRow()->value, true);

        $save($old);
        $m->up();
        $titles = array_column($read(), 'title');
        $this->assertSame(['عاين الجهاز عند الاستلام', 'ادفع بالتحويل البنكي', 'استلام من المحل أو توصيل'], $titles);
        $this->assertSame(['returns', 'terms', 'delivery'], array_column($read(), 'target'));
        $m->up(); // idempotent: the new list is not the old list

        $edited = $old;
        $edited[1]['title'] = 'دفع بنكك';
        $save($edited);
        $m->up();
        $this->assertSame($edited, $read(), 'an owner-edited list is left alone');

        $save($old);
        $m->up();
        $m->down();
        $this->assertSame($old, $read());
        $db->table('settings')->where('key', 'trust_points')->delete();
    }

    private function promo(string $title, string $subtitle = ''): array
    {
        return ['placement' => 'home_hero', 'title' => $title, 'subtitle' => $subtitle, 'layout' => 'text', 'action_type' => 'none'];
    }
}
