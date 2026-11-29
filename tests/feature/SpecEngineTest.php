<?php

namespace Tests\Feature;

use App\Database\Seeds\AdminSeeder;
use App\Database\Seeds\DatabaseSeeder;
use App\Models\SpecFieldModel;
use App\Models\UserModel;
use App\Services\SpecSchemaService;
use App\Services\TokenService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

/** @internal */
final class SpecEngineTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    protected function setUp(): void
    {
        parent::setUp();
        SpecSchemaService::flush();
    }

    protected function tearDown(): void
    {
        // keep the shared test DB clean for the catalog count assertions of other tests
        $db = \Config\Database::connect();
        $db->table('products')->like('name', 'Spec Phone X')->delete();
        $db->table('spec_options')->where('is_custom', 1)->like('label_ar', 'Opt ', 'after')->delete();
        SpecSchemaService::flush();
        parent::tearDown();
    }

    private function token(): string
    {
        $users = new UserModel();
        $admin = $users->where('email', 'admin@wextechnology.com')->first();
        if (!$admin) {
            (new AdminSeeder())->run();
            $admin = $users->where('email', 'admin@wextechnology.com')->first();
        }
        return (new TokenService())->generateAccessToken($admin)['access_token'];
    }

    private function json($res): array
    {
        return json_decode($res->getJSON(), true);
    }

    private function allKeys(array $schemas): array
    {
        $keys = [];
        foreach ($schemas as $s) {
            foreach ($s['fields'] as $f) {
                $keys[] = $f['key'];
            }
            foreach ($s['types'] ?? [] as $t) {
                foreach ($t['fields'] as $f) {
                    $keys[] = $f['key'];
                }
            }
        }
        return $keys;
    }

    public function testPublicSchemaIsSeededAndHidesPrivateFields(): void
    {
        $res = $this->get('/api/v1/spec-schema');
        $res->assertStatus(200);
        $body = $this->json($res);
        $this->assertSame('db', $body['data'][0]['source']);
        $this->assertContains('storage_type', $this->allKeys($body['data']));
        $this->assertNotContains('imei', $this->allKeys($body['data']));
        $this->assertArrayHasKey('condition_grades', $body['meta']);
        $this->assertCount(4, $body['meta']['condition_grades']);

        $phone = $this->json($this->get('/api/v1/spec-schema?type=phone'));
        $this->assertCount(1, $phone['data']);
        $this->assertNotContains('imei', $this->allKeys($phone['data']));
    }

    public function testTypeFilterReturnsMergedFields(): void
    {
        $body = $this->json($this->get('/api/v1/spec-schema?type=mouse'));
        $keys = $this->allKeys($body['data']);
        $this->assertContains('dpi', $keys);
        $this->assertContains('model', $keys);
        $this->assertNotContains('wattage', $keys);
    }

    public function testAdminSchemaIncludesPrivateAndNeedsAuth(): void
    {
        $this->get('/api/v1/admin/spec-schema')->assertStatus(401);
        $res = $this->withHeaders(['Authorization' => 'Bearer ' . $this->token()])->get('/api/v1/admin/spec-schema?type=phone');
        $res->assertStatus(200);
        $this->assertContains('imei', $this->allKeys($this->json($res)['data']));
    }

    public function testInlineCustomOptionIsIdempotent(): void
    {
        $h = ['Authorization' => 'Bearer ' . $this->token()];
        $field = (new SpecFieldModel())->where('key', 'ram_gb')->first();
        $this->withHeaders($h)->post('/api/v1/admin/spec-fields/' . $field['id'] . '/options', [])->assertStatus(422);

        $label = 'Opt ' . uniqid();
        $r1 = $this->withHeaders($h)->withBodyFormat('json')->post('/api/v1/admin/spec-fields/' . $field['id'] . '/options', ['label_ar' => $label]);
        $r1->assertStatus(201);
        $o = $this->json($r1)['data'];
        $this->assertSame(1, (int) $o['is_custom']);
        $r2 = $this->withHeaders($h)->withBodyFormat('json')->post('/api/v1/admin/spec-fields/' . $field['id'] . '/options', ['label_ar' => $label]);
        $r2->assertStatus(200);
        $this->assertSame($o['id'], $this->json($r2)['data']['id']);

        SpecSchemaService::flush();
        $this->assertContains($o['value'], array_column($this->findField($this->json($this->get('/api/v1/spec-schema?type=laptop')), 'ram_gb')['options'], 'value'));
    }

    private function findField(array $body, string $key): array
    {
        foreach ($body['data'][0]['fields'] as $f) {
            if ($f['key'] === $key) {
                return $f;
            }
        }
        $this->fail("field $key missing");
    }

    public function testOptionOnNonSelectFieldRejected(): void
    {
        $h = ['Authorization' => 'Bearer ' . $this->token()];
        $field = (new SpecFieldModel())->where('key', 'model')->first();
        $this->withHeaders($h)->withBodyFormat('json')->post('/api/v1/admin/spec-fields/' . $field['id'] . '/options', ['label_ar' => 'x'])->assertStatus(422);
    }

    public function testProductSpecsMultiselectOtherAndPrivateNeverPublic(): void
    {
        $h = ['Authorization' => 'Bearer ' . $this->token()];
        $cat = (new \App\Models\CategoryModel())->where('slug', 'phones')->first();
        $sku = 'SKU-' . uniqid();
        $payload = [
            'type' => 'phone', 'category_id' => $cat->id, 'name' => 'Spec Phone X', 'condition' => 'used_imported',
            'price_aed' => 900, 'stock_quantity' => 1, 'condition_grade' => 'A', 'warranty_days' => 30,
            'sku' => $sku, 'serial_number' => 'SN-123', 'private_notes' => 'bought from X',
            'spec_data' => [
                'model' => 'X', 'storage_gb' => '128', 'ram_gb' => 'other', 'ram_gb_other' => '10 GB', 'network' => '5g',
                'imei' => '356938035643809', 'included_items' => ['charger', 'box'],
            ],
        ];
        $res = $this->withHeaders($h)->withBodyFormat('json')->post('/api/v1/admin/products', $payload);
        $res->assertStatus(201);
        $created = $this->json($res)['data'];
        $this->assertSame('356938035643809', (is_array($created['spec_data']) ? $created['spec_data'] : json_decode($created['spec_data'], true))['imei']);

        $dupe = $this->withHeaders($h)->withBodyFormat('json')->post('/api/v1/admin/products', ['name' => 'Dupe SKU'] + $payload);
        $dupe->assertStatus(422);

        $bad = $payload;
        $bad['spec_data']['ram_gb_other'] = '';
        $bad['sku'] = $sku . 'b';
        $this->withHeaders($h)->withBodyFormat('json')->post('/api/v1/admin/products', $bad)->assertStatus(422);

        foreach (['/api/v1/products/' . $created['slug'], '/api/v1/products?per_page=50'] as $url) {
            $raw = $this->get($url)->getJSON();
            $this->assertStringNotContainsString('356938035643809', $raw, $url);
            $this->assertStringNotContainsString('SN-123', $raw, $url);
            $this->assertStringNotContainsString('bought from X', $raw, $url);
            $this->assertStringNotContainsString($sku, $raw, $url);
        }
        $detail = $this->json($this->get('/api/v1/products/' . $created['slug']))['data'];
        $this->assertSame('A', $detail['condition_grade']);
        $this->assertSame(['charger', 'box'], $detail['included_items']);
        $this->assertSame('10 GB', $detail['specs']['الرام']);
    }

    public function testLegacyFallbackWhenTablesAreEmpty(): void
    {
        $db = \Config\Database::connect();
        $backup = $db->table('spec_fields')->get()->getResultArray();
        $db->table('spec_fields')->emptyTable();
        SpecSchemaService::flush();
        try {
            $svc = new SpecSchemaService();
            $this->assertFalse($svc->isActive());
            $body = $this->json($this->get('/api/v1/spec-schema'));
            $this->assertCount(3, $body['data']);
            $this->assertSame([], $svc->validate('laptop', ['model' => 'x', 'cpu_family' => 'i5', 'ram_gb' => '8', 'storage_gb' => '256', 'storage_type' => 'SSD', 'screen_inch' => '14', 'gpu_kind' => 'integrated']));
            $this->assertArrayHasKey('spec_data.connection', $svc->validate('accessory', ['connection' => ['wired', 'bluetooth']]));
        } finally {
            $db->table('spec_fields')->insertBatch($backup);
            SpecSchemaService::flush();
        }
    }
}
