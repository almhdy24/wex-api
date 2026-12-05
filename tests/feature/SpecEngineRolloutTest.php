<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Commands\SpecsSeed;
use App\Database\Seeds\DatabaseSeeder;
use App\Database\Seeds\SpecEngineSeeder;
use App\Libraries\SpecEngineAudit;
use App\Libraries\SpecEngineSeeding;
use App\Libraries\SpecSeedData;
use App\Services\SpecSchemaService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * Operator tooling for the spec engine: audit (read-only), additive idempotent transactional seed with a dry run,
 * manifest rollback, and the admin/storefront services in legacy versus engine shape.
 *
 * @internal
 */
final class SpecEngineRolloutTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    /** @var list<int> product ids created by a test */
    private array $products = [];

    /** @var array<string,list<array<string,mixed>>> engine rows saved before a test empties them (ids are restored exactly) */
    private array $backup = [];

    private function db(): \CodeIgniter\Database\BaseConnection
    {
        return \Config\Database::connect();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->emptyEngine(); // the production state: tables exist, nothing in them
    }

    protected function tearDown(): void
    {
        foreach ($this->products as $id) {
            $this->db()->table('products')->where('id', $id)->delete();
        }
        $this->restoreEngine(); // the shared test DB goes back to exactly what it was, ids included (other tests rely on them)
        SpecSchemaService::flush();
        parent::tearDown();
    }

    private function emptyEngine(): void
    {
        $db = $this->db();
        foreach (['product_types', 'spec_fields', 'spec_options'] as $t) {
            $this->backup[$t] = $db->table($t)->get()->getResultArray();
        }
        $db->table('spec_options')->emptyTable();
        $db->table('spec_fields')->emptyTable();
        $db->table('product_types')->emptyTable();
        SpecSchemaService::flush();
    }

    private function restoreEngine(): void
    {
        $db = $this->db();
        $db->table('spec_options')->emptyTable();
        $db->table('spec_fields')->emptyTable();
        $db->table('product_types')->emptyTable();
        foreach (['product_types', 'spec_fields', 'spec_options'] as $t) {
            foreach (array_chunk($this->backup[$t] ?? [], 50) as $chunk) {
                $db->table($t)->insertBatch($chunk);
            }
        }
        $this->backup = [];
    }

    /** @return array<string,int> */
    private function engineCounts(): array
    {
        $db = $this->db();
        return ['types' => $db->table('product_types')->countAllResults(), 'fields' => $db->table('spec_fields')->countAllResults(), 'options' => $db->table('spec_options')->countAllResults()];
    }

    private function fingerprint(array $tables): string
    {
        $db = $this->db();
        $h = '';
        foreach ($tables as $t) {
            $h .= md5(json_encode($db->table($t)->orderBy('id')->get()->getResultArray()));
        }
        return md5($h);
    }

    private function product(string $type, int $category, array $spec, string $slug): int
    {
        $db = $this->db();
        $db->table('products')->insert([
            'type' => $type, 'category_id' => $category, 'name' => "Rollout {$slug}", 'slug' => "rollout-{$slug}-" . bin2hex(random_bytes(3)),
            'condition' => 'used_imported', 'price_aed' => 500, 'spec_data' => json_encode($spec), 'is_active' => 1,
        ]);
        return $this->products[] = (int) $db->insertID();
    }

    private function categoryId(string $slug): int
    {
        return (int) $this->db()->table('categories')->where('slug', $slug)->get()->getRow()->id;
    }

    // ------------------------------------------------------------------ option values

    public function testNoDefinitionUsesListStyleOptionsAndListsNeverStoreIndexValues(): void
    {
        foreach (SpecSeedData::all() as $slug => $c) {
            $fields = $c['fields'];
            foreach ($c['types'] as $t) {
                $fields = array_merge($fields, $t['fields']);
            }
            foreach ($fields as $f) {
                if (isset($f['o'])) {
                    $this->assertFalse(array_is_list($f['o']), "{$slug}.{$f['key']} uses a list of options");
                }
            }
        }
        $rows = SpecEngineSeeding::optionRows(['charger', 'bag']);
        $this->assertSame(['charger', 'bag'], array_column($rows, 'value'), 'a list must keep its text as value, never 0,1');
        $this->assertSame(['16', '32'], array_column(SpecEngineSeeding::optionRows([16 => '16 GB', 32 => '32 GB']), 'value'));
        $this->assertCount(1, SpecEngineSeeding::optionRows(['a', 'a']), 'duplicate values are dropped');
    }

    // ------------------------------------------------------------------ dry run, idempotency, additive, atomic

    public function testPlanAndDryRunWriteNothingAndListWhatWouldBeInserted(): void
    {
        $before = $this->engineCounts();
        $plan = SpecEngineSeeding::plan($this->db());
        $this->assertSame($before, $this->engineCounts());
        $this->assertTrue($plan['tables_ok']);
        $this->assertSame(['types' => 16, 'fields' => 97, 'options' => 259], $plan['totals']);
        $text = implode("\n", SpecsSeed::describe($plan));
        $this->assertStringContainsString('+ field cpu_family [select] options=13', $text);
        $this->assertStringContainsString('+ type  mouse', $text);
        $this->assertStringContainsString('TOTAL to insert: 16 types, 97 fields, 259 options', $text);
    }

    public function testApplyIsIdempotentAndASecondRunIsANoOp(): void
    {
        $db = $this->db();
        $first = SpecEngineSeeding::apply($db, SpecEngineSeeding::plan($db));
        $this->assertCount(97, $first['fields']);
        $this->assertSame(['types' => 16, 'fields' => 97, 'options' => 259], $this->engineCounts());
        $print = $this->fingerprint(['product_types', 'spec_fields', 'spec_options']);

        $plan2 = SpecEngineSeeding::plan($db);
        $this->assertSame(['types' => 0, 'fields' => 0, 'options' => 0], $plan2['totals']);
        $second = SpecEngineSeeding::apply($db, $plan2);
        $this->assertSame(['types' => [], 'fields' => [], 'options' => []], $second);
        $this->assertSame($print, $this->fingerprint(['product_types', 'spec_fields', 'spec_options']), 'second run changed rows');
    }

    public function testSeedIsAdditiveOnlyAdminEditsAndProductsSurvive(): void
    {
        $db = $this->db();
        SpecEngineSeeding::apply($db, SpecEngineSeeding::plan($db));
        $lap = $this->categoryId('laptops');
        $field = $db->table('spec_fields')->where(['category_id' => $lap, 'key' => 'cpu_family'])->get()->getRowArray();
        $db->table('spec_fields')->where('id', $field['id'])->update(['label_ar' => 'المعالج (معدّل)']);
        $db->table('spec_options')->insert(['field_id' => $field['id'], 'value' => 'xeon', 'label_ar' => 'Xeon', 'sort' => 999, 'is_active' => 1, 'is_custom' => 1]);
        $db->table('spec_options')->where(['field_id' => $field['id'], 'value' => 'i3'])->delete(); // admin removed an option
        $pid = $this->product('laptop', $lap, ['model' => 'X', 'cpu_family' => 'xeon', 'ram_gb' => '24'], 'additive');
        $before = $this->fingerprint(['products']);

        $plan = SpecEngineSeeding::plan($db);
        $this->assertSame(0, $plan['totals']['fields']);
        SpecEngineSeeding::apply($db, $plan);

        $this->assertSame('المعالج (معدّل)', $db->table('spec_fields')->where('id', $field['id'])->get()->getRow()->label_ar);
        $values = array_column($db->table('spec_options')->where('field_id', $field['id'])->get()->getResultArray(), 'value');
        $this->assertContains('xeon', $values);
        $this->assertNotContains('i3', $values, 'a removed option must not come back');
        $this->assertSame($before, $this->fingerprint(['products']));
        $this->assertSame('{"model":"X","cpu_family":"xeon","ram_gb":"24"}', $db->table('products')->where('id', $pid)->get()->getRow()->spec_data);
    }

    public function testFailureRollsBackEverything(): void
    {
        $db = $this->db();
        $plan = SpecEngineSeeding::plan($db);
        $last = array_key_last($plan['categories']);
        $n = array_key_last($plan['categories'][$last]['fields']);
        $plan['categories'][$last]['fields'][$n]['def']['label'] = null; // NOT NULL column: the last insert fails
        try {
            SpecEngineSeeding::apply($db, $plan);
            $this->fail('expected the insert to fail');
        } catch (\Throwable) {
            // expected
        }
        $this->assertSame(['types' => 0, 'fields' => 0, 'options' => 0], $this->engineCounts(), 'a failed seed left rows behind');
    }

    public function testMissingCategoryIsSkippedAndReportedAndMapRenames(): void
    {
        $db = $this->db();
        $plan = SpecEngineSeeding::plan($db, ['laptops' => 'no-such-slug']);
        $this->assertSame(['no-such-slug'], $plan['skipped']);
        $this->assertArrayNotHasKey('laptops', $plan['categories']);
        $this->assertArrayHasKey('phones', $plan['categories']);
        $mapped = SpecEngineSeeding::plan($db, ['laptops' => 'laptops']);
        $this->assertSame([], $mapped['skipped']);
    }

    // ------------------------------------------------------------------ audit

    public function testAuditEmptyVersusSeeded(): void
    {
        $lap = $this->categoryId('laptops');
        $this->product('laptop', $lap, ['model' => 'A', 'ram_gb' => '24', 'cpu_family' => 'i5'], 'audit');
        $this->db()->table('products')->insert(['type' => 'laptop', 'category_id' => $lap, 'name' => 'Rollout text', 'slug' => 'rollout-text-' . bin2hex(random_bytes(3)), 'condition' => 'used_imported', 'price_aed' => 1, 'specs' => 'i5 8GB', 'is_active' => 1]);
        $this->products[] = (int) $this->db()->insertID();

        $fp = $this->fingerprint(['products', 'product_types', 'spec_fields', 'spec_options']);
        $empty = SpecEngineAudit::report($this->db());
        $this->assertSame($fp, $this->fingerprint(['products', 'product_types', 'spec_fields', 'spec_options']), 'the audit wrote');
        $this->assertSame('legacy', $empty['shape']['laptop']['shape']);
        $this->assertSame('legacy', $empty['shape']['accessory']['shape']);
        $this->assertSame(97, $empty['seed']['would_add']['fields']);
        $linesEmpty = implode("\n", SpecEngineAudit::lines($empty));
        $this->assertStringContainsString('LEGACY', $linesEmpty);
        $this->assertStringContainsString('seed needed', $linesEmpty);

        SpecEngineSeeding::apply($this->db(), SpecEngineSeeding::plan($this->db()));
        $seeded = SpecEngineAudit::report($this->db());
        $this->assertSame('engine', $seeded['shape']['laptop']['shape']);
        $this->assertSame('engine', $seeded['shape']['accessory']['shape']);
        $this->assertSame(['types' => 0, 'fields' => 0, 'options' => 0], $seeded['seed']['would_add']);
        $this->assertSame(25, $seeded['categories']['laptops']['fields']);
        $this->assertSame([], $seeded['categories']['accessories']['choice_without_options']);
        $this->assertGreaterThanOrEqual(1, $seeded['products']['free_text_only']);
        $this->assertGreaterThanOrEqual(1, $seeded['products']['off_list_values']['ram_gb'] ?? 0, 'ram 24 is not in the list and must be counted, not changed');
        $this->assertStringContainsString('engine shape for every type', implode("\n", SpecEngineAudit::lines($seeded)));
    }

    // ------------------------------------------------------------------ legacy vs engine rendering

    public function testAdminSchemaChangesFromLegacyToEngineShapeAndAccessoriesWork(): void
    {
        $svc = new SpecSchemaService();
        $legacy = array_column($svc->publicSchemas(null, null, true), null, 'type');
        $this->assertSame('legacy', $legacy['laptop']['source']);
        $this->assertArrayNotHasKey('type', $legacy['laptop']['fields'][1], 'legacy fields carry input, not type');
        $this->assertArrayNotHasKey('types', $legacy['accessory'] ?? [], 'legacy accessory has no per-type field lists');

        SpecEngineSeeding::apply($this->db(), SpecEngineSeeding::plan($this->db()));
        SpecSchemaService::flush();
        $engine = array_column((new SpecSchemaService())->publicSchemas(null, null, true), null, 'type');
        $this->assertSame('db', $engine['laptop']['source']);
        $ram = array_values(array_filter($engine['laptop']['fields'], static fn ($f) => $f['key'] === 'ram_gb'))[0];
        $this->assertSame('select', $ram['type']);
        $this->assertSame(['4', '8', '16', '32', '64'], array_column($ram['options'], 'value'));
        $this->assertNotEmpty($engine['accessory']['types'], 'accessories get their types after seeding');
        $mouse = array_values(array_filter($engine['accessory']['types'], static fn ($t) => $t['key'] === 'mouse'))[0];
        $conn = array_values(array_filter($mouse['fields'], static fn ($f) => $f['key'] === 'connection'))[0];
        $this->assertSame('multiselect', $conn['type']);
        $this->assertNotEmpty($conn['options']);
    }

    public function testSavedProductsKeepRenderingAndEditingAfterSeeding(): void
    {
        $data = ['model' => '440 G7', 'cpu_family' => 'i5', 'cpu_gen' => '8', 'ram_gb' => '24', 'storage_gb' => '256', 'storage_type' => ['SSD'], 'screen_inch' => '15.6', 'gpu_kind' => 'integrated', 'os' => 'Windows 11 Pro'];
        $legacySvc = new SpecSchemaService();
        $legacyLabels = $legacySvc->labelMap('laptop', $data);
        $legacyCompare = $legacySvc->comparable('laptop', $data);
        $this->assertNotEmpty($legacyLabels);
        $this->assertNotEmpty($legacyCompare);
        $this->assertSame([], $legacySvc->filterableFields('laptops'), 'legacy mode has no spec filters');

        SpecEngineSeeding::apply($this->db(), SpecEngineSeeding::plan($this->db()));
        SpecSchemaService::flush();
        $svc = new SpecSchemaService();
        $labels = $svc->labelMap('laptop', $data);
        $this->assertNotEmpty($labels);
        $flat = implode('|', $labels);
        foreach (['24', 'Windows 11 Pro', '440 G7'] as $kept) {
            $this->assertStringContainsString($kept, $flat, "saved value {$kept} must still be shown");
        }
        $this->assertNotEmpty($svc->comparable('laptop', $data), 'compare screen rows');
        $this->assertNotEmpty($svc->filterableFields('laptops'), 'storefront spec filters exist in engine mode');
        // an unchanged saved value that is not in a list stays valid when the product is edited and saved again
        $this->assertArrayNotHasKey('spec_data.ram_gb', $svc->validate('laptop', $data, false, 'used_imported', null, $data));
        $this->assertArrayNotHasKey('ram_gb', $svc->validate('laptop', $data, false, 'used_imported', null, $data));
    }

    // ------------------------------------------------------------------ rollback

    public function testRollbackRemovesExactlyTheSeededRowsAndKeepsAdminAdditions(): void
    {
        $db = $this->db();
        $lap = $this->categoryId('laptops');
        $pid = $this->product('laptop', $lap, ['model' => 'R', 'ram_gb' => '8'], 'rollback');
        $manifest = SpecEngineSeeding::apply($db, SpecEngineSeeding::plan($db));
        $productsBefore = $this->fingerprint(['products']);
        $field = $db->table('spec_fields')->where(['category_id' => $lap, 'key' => 'color'])->get()->getRowArray();
        $db->table('spec_options')->insert(['field_id' => $field['id'], 'value' => 'teal', 'label_ar' => 'تركواز', 'sort' => 999, 'is_active' => 1, 'is_custom' => 1]);
        $adminField = ['category_id' => $lap, 'product_type_id' => null, 'type_scope' => 0, 'key' => 'admin_made', 'label_ar' => 'أضافه المدير', 'type' => 'text', 'group_key' => 'extra', 'sort' => 1];
        $db->table('spec_fields')->insert($adminField);

        $dry = SpecEngineSeeding::rollback($db, $manifest, false);
        $this->assertSame(97 - 1, $dry['fields']);
        $this->assertSame(98, $this->engineCounts()['fields'], 'dry run removed rows');

        $res = SpecEngineSeeding::rollback($db, $manifest, true);
        $this->assertSame(96, $res['fields']);
        $this->assertNotEmpty(array_filter($res['kept'], static fn ($k) => str_contains($k, "field #{$field['id']}")), 'the field with an admin option is kept and reported');
        $left = $db->table('spec_fields')->select('key')->get()->getResultArray();
        $this->assertEqualsCanonicalizing(['color', 'admin_made'], array_column($left, 'key'));
        $this->assertSame($productsBefore, $this->fingerprint(['products']), 'rollback touched products');
        $this->assertNotNull($db->table('products')->where('id', $pid)->get()->getRow());
        SpecSchemaService::flush();
        $this->assertSame('db', (new SpecSchemaService())->publicSchemas('laptops', null, true)[0]['source'], 'laptops still has the admin-made field, so it stays engine-shaped');
    }

    public function testFullRollbackReturnsToTheLegacyShape(): void
    {
        $db = $this->db();
        $manifest = SpecEngineSeeding::apply($db, SpecEngineSeeding::plan($db));
        SpecSchemaService::flush();
        $this->assertSame('db', (new SpecSchemaService())->publicSchemas('laptops', null, true)[0]['source']);
        $res = SpecEngineSeeding::rollback($db, $manifest, true);
        $this->assertSame([], $res['kept']);
        $this->assertSame(['types' => 0, 'fields' => 0, 'options' => 0], $this->engineCounts());
        SpecSchemaService::flush();
        $this->assertSame('legacy', (new SpecSchemaService())->publicSchemas('laptops', null, true)[0]['source']);
    }
}
