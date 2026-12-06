<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Controllers\Api\V1\VersionController;
use App\Database\Seeds\DatabaseSeeder;
use App\Libraries\SpecEngineSeeding;
use App\Libraries\SpecSchema;
use App\Libraries\SpecSeedData;
use App\Services\SpecSchemaService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * Round C.7: GET /version (capabilities for the admin's mismatch guard), the additive option top-up run by the
 * no-shell upgrade call, and the legacy schema accepting Windows editions and integrated graphics names.
 *
 * @internal
 */
final class VersionAndTopUpTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    public function testVersionIsPublicReadOnlyAndNeverCached(): void
    {
        $r = $this->get('/api/v1/version');
        $r->assertStatus(200);
        $this->assertStringContainsString('no-store', $r->response()->getHeaderLine('Cache-Control'));
        $d = json_decode((string) $r->response()->getBody(), true)['data'];
        $this->assertSame(['commit', 'built_at', 'features', 'spec_engine'], array_keys($d));
        foreach (['spec_admin', 'spec_option_add', 'spec_os_editions', 'version'] as $k) {
            $this->assertContains($k, $d['features']);
        }
        $this->assertSame(VersionController::FEATURES, $d['features']);
        $this->assertIsBool($d['spec_engine']);
        // nothing that looks like a path, host, env or secret
        $this->assertDoesNotMatchRegularExpression('#/|\\\\|env|password|token|secret#i', json_encode([$d['commit'], $d['built_at']]));
    }

    public function testTopUpAddsOnlyMissingOptionsAndIsIdempotent(): void
    {
        $db = \Config\Database::connect();
        $cat = $db->table('categories')->where('slug', 'laptops')->get()->getRowArray();
        if (!$cat) {
            $this->markTestSkipped('no laptops category in the test seed');
        }
        $field = $db->table('spec_fields')->where(['category_id' => $cat['id'], 'key' => 'os'])->get()->getRowArray();
        if (!$field) {
            $this->markTestSkipped('engine not seeded in the test database');
        }
        // the state of an install seeded before round C.7: no editions, one admin-edited label
        $db->table('spec_options')->where('field_id', $field['id'])->whereIn('value', ['win11_home', 'win11_pro', 'win10_home', 'win10_pro'])->delete();
        $db->table('spec_options')->where(['field_id' => $field['id'], 'value' => 'win11'])->update(['label_ar' => 'ويندوز 11']);
        $before = $db->table('spec_options')->where('field_id', $field['id'])->countAllResults();

        $ids = SpecEngineSeeding::topUpOptions($db);
        $this->assertGreaterThanOrEqual(4, count($ids));
        $values = array_column($db->table('spec_options')->where('field_id', $field['id'])->get()->getResultArray(), 'value');
        foreach (['win11_home', 'win11_pro', 'win10_home', 'win10_pro'] as $v) {
            $this->assertContains($v, $values);
        }
        $this->assertSame($before + 4, count($values), 'only the missing options are added');
        $win11 = $db->table('spec_options')->where(['field_id' => $field['id'], 'value' => 'win11'])->get()->getRowArray();
        $this->assertSame('ويندوز 11', $win11['label_ar'], 'an existing row is never modified');

        $this->assertSame([], SpecEngineSeeding::topUpOptions($db), 'a second run inserts nothing');
        $db->table('spec_options')->where(['field_id' => $field['id'], 'value' => 'win11'])->update(['label_ar' => 'Windows 11']);
        SpecSchemaService::flush();
    }

    public function testLegacySchemaAcceptsEditionsAndIntegratedGraphicsName(): void
    {
        $this->assertSame([], SpecSchema::validate('laptop', ['os' => 'win11_pro'], true));
        $this->assertSame([], SpecSchema::validate('laptop', ['gpu_kind' => 'integrated', 'gpu_model' => 'Iris Xe'], true));
        $clean = SpecSchema::clean('laptop', ['gpu_kind' => 'integrated', 'gpu_model' => 'Iris Xe']);
        $this->assertSame('Iris Xe', $clean['gpu_model'] ?? null, 'the integrated graphics name is kept');
        $this->assertArrayHasKey('win10_pro', SpecSeedData::OS_OPTIONS);
        $this->assertArrayHasKey('win11', SpecSeedData::OS_OPTIONS, 'existing values stay valid');
    }
}
