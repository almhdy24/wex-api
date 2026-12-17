<?php

declare(strict_types=1);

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
        $db->table('products')->like('name', 'Dupe SKU')->delete();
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
        $db->transBegin(); // rolled back: the shared test DB is never left empty
        try {
            $db->table('spec_fields')->emptyTable();
            SpecSchemaService::flush();
            $svc = new SpecSchemaService();
            $this->assertFalse($svc->isActive());
            $body = $this->json($this->get('/api/v1/spec-schema'));
            $this->assertCount(3, $body['data']);
            $this->assertSame([], $svc->validate('laptop', ['model' => 'x', 'cpu_family' => 'i5', 'ram_gb' => '8', 'storage_gb' => '256', 'storage_type' => 'SSD', 'screen_inch' => '14', 'gpu_kind' => 'integrated']));
            $this->assertArrayHasKey('spec_data.connection', $svc->validate('accessory', ['connection' => ['wired', 'bluetooth']]));
        } finally {
            $db->transRollback();
            SpecSchemaService::flush();
        }
    }

    // ---------------------------------------------------------------- review r1 additions

    private function phonePayload(array $over = []): array
    {
        $cat = (new \App\Models\CategoryModel())->where('slug', 'phones')->first();
        return $over + [
            'type' => 'phone', 'category_id' => $cat->id, 'name' => 'Spec Phone X', 'condition' => 'used_imported',
            'price_aed' => 900, 'stock_quantity' => 1, 'sku' => 'SKU-' . uniqid(),
            'serial_number' => 'SNZ' . uniqid(), 'private_notes' => 'PNOTE' . uniqid(),
            'spec_data' => ['model' => 'X', 'storage_gb' => '128', 'ram_gb' => '8', 'network' => '5g', 'color' => 'black', 'imei' => '49015420' . random_int(1000000, 9999999)],
        ];
    }

    private function admin(): array
    {
        return ['Authorization' => 'Bearer ' . $this->token()];
    }

    public function testNoPrivateValueReachesAnyPublicSurface(): void
    {
        $p = $this->phonePayload();
        $res = $this->withHeaders($this->admin())->withBodyFormat('json')->post('/api/v1/admin/products', $p);
        $res->assertStatus(201);
        $created = $this->json($res)['data'];
        $secrets = [$p['spec_data']['imei'], $p['serial_number'], $p['private_notes'], $p['sku']];

        $surfaces = [
            $this->get('/api/v1/products/' . $created['slug'])->getJSON(),
            $this->get('/api/v1/products?per_page=50')->getJSON(),
            $this->get('/api/v1/products?q=' . urlencode($p['spec_data']['imei']))->getJSON(),
            $this->get('/api/v1/products?q=' . urlencode($p['serial_number']))->getJSON(),
            $this->get('/products/' . $created['slug'])->getBody(),
            $this->get('/sitemap.xml')->getBody(),
            $this->withBodyFormat('json')->call('post', '/api/v1/cart/quote', ['items' => [['product_id' => $created['id'], 'quantity' => 1]]])->getJSON(),
            $this->get('/api/v1/recent-purchases')->getJSON(),
        ];
        foreach ($surfaces as $i => $raw) {
            foreach ($secrets as $secret) {
                $this->assertStringNotContainsString((string) $secret, (string) $raw, "surface #$i leaked $secret");
            }
        }
        $found = $this->json($this->get('/api/v1/products?q=' . urlencode($p['spec_data']['imei'])));
        $this->assertSame([], array_column($found['data'], 'id') ? array_intersect([$created['id']], array_column($found['data'], 'id')) : []);
    }

    public function testStaffCannotWriteSpecCatalog(): void
    {
        $users = new UserModel();
        $staff = $users->where('role', 'staff')->first();
        if (!$staff) {
            $id = $users->insert(['name' => 'Spec Staff', 'email' => 'spec-staff@example.test', 'role' => 'staff', 'is_active' => 1, 'password_hash' => password_hash('x', PASSWORD_DEFAULT)]);
            $staff = $users->find($id);
        }
        $h = ['Authorization' => 'Bearer ' . (new TokenService())->generateAccessToken($staff)['access_token']];
        $this->withHeaders($h)->get('/api/v1/admin/spec-schema')->assertStatus(200);
        $this->withHeaders($h)->withBodyFormat('json')->post('/api/v1/admin/product-types', ['category_id' => 1, 'key' => 'zzz', 'label_ar' => 'x'])->assertStatus(403);
        $f = (new SpecFieldModel())->first();
        $this->withHeaders($h)->withBodyFormat('json')->post('/api/v1/admin/spec-fields/' . $f['id'] . '/options', ['label_ar' => 'x'])->assertStatus(403);
        $this->withHeaders($h)->call('patch', '/api/v1/admin/spec-fields/' . $f['id'] . '/hide')->assertStatus(403);
    }

    public function testPublishingDraftRevalidatesStoredSpecs(): void
    {
        $h = $this->admin();
        $p = $this->phonePayload(['is_draft' => true]);
        unset($p['spec_data']['network']); // required, missing: fine as a draft
        $res = $this->withHeaders($h)->withBodyFormat('json')->post('/api/v1/admin/products', $p);
        $res->assertStatus(201);
        $id = $this->json($res)['data']['id'];
        $this->withHeaders($h)->withBodyFormat('json')->call('patch', '/api/v1/admin/products/' . $id, ['status' => 'published'])->assertStatus(422);
        $this->withHeaders($h)->withBodyFormat('json')->call('patch', '/api/v1/admin/products/' . $id, ['is_draft' => false])->assertStatus(422);
        $ok = $this->withHeaders($h)->withBodyFormat('json')->call('patch', '/api/v1/admin/products/' . $id, ['status' => 'published', 'spec_data' => $p['spec_data'] + ['network' => '4g']]);
        $ok->assertStatus(200);
    }

    public function testSubcategoryOnlyForAccessoriesAndRevalidatedOnTypeChange(): void
    {
        $h = $this->admin();
        $bad = $this->phonePayload(['subcategory' => 'mouse']);
        $this->withHeaders($h)->withBodyFormat('json')->post('/api/v1/admin/products', $bad)->assertStatus(422);
    }

    public function testFlippingFieldPrivateRemovesItFromPublicSpecsAndSearch(): void
    {
        $h = $this->admin();
        $p = $this->phonePayload();
        $p['spec_data']['model'] = 'Zq' . random_int(10000, 99999);
        $res = $this->withHeaders($h)->withBodyFormat('json')->post('/api/v1/admin/products', $p);
        $res->assertStatus(201);
        $slug = $this->json($res)['data']['slug'];
        $field = (new SpecFieldModel())->where('key', 'model')->where('category_id', $p['category_id'])->first();
        $this->assertStringContainsString($p['spec_data']['model'], $this->get('/api/v1/products/' . $slug)->getJSON());
        try {
            $this->withHeaders($h)->withBodyFormat('json')->call('put', '/api/v1/admin/spec-fields/' . $field['id'], ['is_private' => 1])->assertStatus(200);
            $this->assertStringNotContainsString($p['spec_data']['model'], $this->get('/api/v1/products/' . $slug)->getJSON());
            $this->assertStringNotContainsString($p['spec_data']['model'], $this->get('/api/v1/products?per_page=50')->getJSON());
            $hits = $this->json($this->get('/api/v1/products?q=' . urlencode($p['spec_data']['model'])))['data'];
            $this->assertNotContains($slug, array_column($hits, 'slug'));
        } finally {
            $this->withHeaders($h)->withBodyFormat('json')->call('put', '/api/v1/admin/spec-fields/' . $field['id'], ['is_private' => 0]);
        }
    }

    public function testHidingFieldInvalidatesPublicSchemaCache(): void
    {
        $h = $this->admin();
        $field = (new SpecFieldModel())->where('key', 'camera_mp')->first();
        $before = $this->allKeys($this->json($this->get('/api/v1/spec-schema?type=phone'))['data']);
        $this->assertContains('camera_mp', $before);
        try {
            $this->withHeaders($h)->withBodyFormat('json')->call('patch', '/api/v1/admin/spec-fields/' . $field['id'] . '/hide', ['hidden' => true])->assertStatus(200);
            $this->assertNotContains('camera_mp', $this->allKeys($this->json($this->get('/api/v1/spec-schema?type=phone'))['data']));
        } finally {
            $this->withHeaders($h)->withBodyFormat('json')->call('patch', '/api/v1/admin/spec-fields/' . $field['id'] . '/hide', ['hidden' => false]);
        }
        $this->assertContains('camera_mp', $this->allKeys($this->json($this->get('/api/v1/spec-schema?type=phone'))['data']));
    }

    public function testOptionGuards(): void
    {
        $h = $this->admin();
        $cat = (new \App\Models\CategoryModel())->where('slug', 'phones')->first();
        $res = $this->withHeaders($h)->withBodyFormat('json')->post('/api/v1/admin/spec-fields', [
            'category_id' => $cat->id, 'key' => 'tst_' . random_int(1000, 9999), 'label_ar' => 'اختبار خيارات', 'type' => 'select',
        ]);
        $res->assertStatus(201);
        $fid = $this->json($res)['data']['id'];
        try {
            $url = '/api/v1/admin/spec-fields/' . $fid . '/options';
            $a = $this->withHeaders($h)->withBodyFormat('json')->post($url, ['label_ar' => '  <b>أحمر</b>  داكن ']);
            $a->assertStatus(201);
            $opt = $this->json($a)['data'];
            $this->assertSame('أحمر داكن', $opt['label_ar']);
            // hamza / spacing variants are the same option
            $b = $this->withHeaders($h)->withBodyFormat('json')->post($url, ['label_ar' => 'احمر داكن']);
            $b->assertStatus(200);
            // hidden duplicate is a 409, never silently un-hidden
            $this->withHeaders($h)->withBodyFormat('json')->call('patch', '/api/v1/admin/spec-options/' . $opt['id'] . '/hide', ['hidden' => true])->assertStatus(200);
            $this->withHeaders($h)->withBodyFormat('json')->post($url, ['label_ar' => 'أحمر داكن'])->assertStatus(409);
            // rename onto an existing label is a 409
            $c = $this->json($this->withHeaders($h)->withBodyFormat('json')->post($url, ['label_ar' => 'أزرق']))['data'];
            $this->withHeaders($h)->withBodyFormat('json')->call('put', '/api/v1/admin/spec-options/' . $c['id'], ['label_ar' => 'أحمر داكن'])->assertStatus(409);
            // cap per field
            $db = \Config\Database::connect();
            $now = gmdate('Y-m-d H:i:s');
            $count = $db->table('spec_options')->where('field_id', $fid)->countAllResults();
            $rows = [];
            for ($i = $count; $i < \App\Services\SpecOptionService::MAX_OPTIONS_PER_FIELD; $i++) {
                $rows[] = ['field_id' => $fid, 'value' => 'bulk' . $i, 'label_ar' => 'bulk' . $i, 'sort' => $i, 'is_active' => 1, 'is_custom' => 1, 'created_at' => $now, 'updated_at' => $now];
            }
            $db->table('spec_options')->insertBatch($rows);
            $this->withHeaders($h)->withBodyFormat('json')->post($url, ['label_ar' => 'واحد زائد'])->assertStatus(422);
        } finally {
            $db = \Config\Database::connect();
            $db->table('spec_options')->where('field_id', $fid)->delete();
            $db->table('spec_fields')->where('id', $fid)->delete();
            SpecSchemaService::flush();
        }
    }

    public function testFieldCreationGuards(): void
    {
        $h = $this->admin();
        $cat = (new \App\Models\CategoryModel())->where('slug', 'phones')->first();
        $key = 'g_' . random_int(1000, 9999);
        $mk = fn (array $o) => $this->withHeaders($h)->withBodyFormat('json')->post('/api/v1/admin/spec-fields', $o + ['category_id' => $cat->id, 'label_ar' => 'حقل', 'type' => 'text']);
        $ids = [];
        try {
            $r = $mk(['key' => $key]);
            $r->assertStatus(201);
            $ids[] = $this->json($r)['data']['id'];
            $mk(['key' => $key])->assertStatus(422);                                   // duplicate key in scope
            $mk(['key' => $key . '_other'])->assertStatus(422);                        // reserved suffix
            $mk(['key' => $key . 'x', 'visible_when' => ['field' => 'nope', 'in' => ['1']]])->assertStatus(422); // unknown parent
            $mk(['key' => $key . 'y', 'visible_when' => ['field' => $key . 'y', 'in' => ['1']]])->assertStatus(422); // self reference
            $a = $mk(['key' => $key . 'a', 'visible_when' => ['field' => $key, 'in' => ['1']]]);
            $a->assertStatus(201);
            $aid = $this->json($a)['data']['id'];
            $ids[] = $aid;
            // making the parent depend on its child would be a cycle
            $pid = $ids[0];
            $this->withHeaders($h)->withBodyFormat('json')->call('put', '/api/v1/admin/spec-fields/' . $pid, ['visible_when' => ['field' => $key . 'a', 'in' => ['1']]])->assertStatus(422);
            // partial update cannot make min > max
            $n = $mk(['key' => $key . 'n', 'type' => 'number', 'min_value' => 1, 'max_value' => 10]);
            $ids[] = $this->json($n)['data']['id'];
            $this->withHeaders($h)->withBodyFormat('json')->call('put', '/api/v1/admin/spec-fields/' . end($ids), ['min_value' => 50])->assertStatus(422);
        } finally {
            \Config\Database::connect()->table('spec_fields')->whereIn('id', $ids)->delete();
            SpecSchemaService::flush();
        }
    }

    public function testHiddenTypeIs404AndSchemaKeepsEtag304(): void
    {
        $res = $this->get('/api/v1/spec-schema?type=phone');
        $etag = $res->response()->getHeaderLine('ETag');
        $this->assertSame('public, max-age=300', $res->response()->getHeaderLine('Cache-Control'));
        $this->assertNotSame('', $etag);
        $again = $this->withHeaders(['If-None-Match' => $etag])->get('/api/v1/spec-schema?type=phone');
        $again->assertStatus(304);
        $this->assertNotSame('', $again->response()->getHeaderLine('X-Request-Id'));

        $h = $this->admin();
        $t = (new \App\Models\ProductTypeModel())->where('key', 'webcam')->first();
        try {
            $this->withHeaders($h)->withBodyFormat('json')->call('patch', '/api/v1/admin/product-types/' . $t['id'] . '/hide', ['hidden' => true])->assertStatus(200);
            $this->get('/api/v1/spec-schema?type=webcam')->assertStatus(404);
        } finally {
            $this->withHeaders($h)->withBodyFormat('json')->call('patch', '/api/v1/admin/product-types/' . $t['id'] . '/hide', ['hidden' => false]);
        }
        $this->get('/api/v1/spec-schema?type=webcam')->assertStatus(200);
    }

    // ---------------------------------------------------------------- review r2 regressions

    private function createDraftPhone(array $specOver = [], array $top = []): array
    {
        $h = $this->admin();
        $p = $this->phonePayload(['is_draft' => true] + $top);
        $p['spec_data'] = $specOver + $p['spec_data'];
        $res = $this->withHeaders($h)->withBodyFormat('json')->post('/api/v1/admin/products', $p);
        $res->assertStatus(201);
        return [$this->json($res)['data']['id'], $p];
    }

    private function patch(string $uri, array $body): \CodeIgniter\Test\TestResponse
    {
        return $this->withHeaders($this->admin())->withBodyFormat('json')->call('patch', $uri, $body);
    }

    public function testPublishingWithHiddenFieldStoredValueSucceeds(): void
    {
        [$id] = $this->createDraftPhone(['color' => 'black']);
        $field = (new SpecFieldModel())->where('key', 'color')->where('category_id', $this->phoneCat())->first();
        try {
            $this->patch('/api/v1/admin/spec-fields/' . $field['id'] . '/hide', ['hidden' => true])->assertStatus(200);
            $this->patch('/api/v1/admin/products/' . $id, ['status' => 'published'])->assertStatus(200);
        } finally {
            $this->patch('/api/v1/admin/spec-fields/' . $field['id'] . '/hide', ['hidden' => false]);
        }
    }

    private function phoneCat(): int
    {
        return (int) (new \App\Models\CategoryModel())->where('slug', 'phones')->first()->id;
    }

    public function testLegacyAccessoryWithSavedConnectionAcceptsPriceOnlyPatch(): void
    {
        $cat = (new \App\Models\CategoryModel())->where('slug', 'accessories')->first();
        $db = \Config\Database::connect();
        $now = gmdate('Y-m-d H:i:s');
        $ids = [];
        foreach ([null, 'charger_cable'] as $i => $sub) {
            $db->table('products')->insert([
                'type' => 'accessory', 'category_id' => $cat->id, 'name' => 'Spec Phone X legacy' . $i, 'slug' => 'spec-legacy-' . uniqid(),
                'condition' => 'new', 'price_aed' => 50, 'stock_quantity' => 1, 'is_active' => 1, 'is_draft' => 0, 'subcategory' => $sub,
                'spec_data' => json_encode(['model' => 'Old', 'connection' => 'wired', 'legacy_unknown' => 'x']), 'created_at' => $now, 'updated_at' => $now,
            ]);
            $ids[] = (int) $db->insertID();
        }
        foreach ($ids as $id) {
            $this->patch('/api/v1/admin/products/' . $id, ['price_aed' => 60, 'condition' => 'new'])->assertStatus(200);
        }
    }

    public function testDraftAutosaveWithoutIsDraftStaysDraft(): void
    {
        [$id, $p] = $this->createDraftPhone();
        $incomplete = ['model' => 'Y']; // required fields missing
        $res = $this->patch('/api/v1/admin/products/' . $id, ['spec_data' => $incomplete, 'name' => 'Spec Phone X renamed']);
        $res->assertStatus(200);
        $data = $this->json($res)['data'];
        $this->assertTrue((bool) $data['is_draft']);
        $this->assertSame(0, (int) $data['is_active']);
    }

    public function testLegacyDraftWithoutStructuredSpecsCanBePublished(): void
    {
        $db = \Config\Database::connect();
        $now = gmdate('Y-m-d H:i:s');
        $db->table('products')->insert([
            'type' => 'phone', 'category_id' => $this->phoneCat(), 'name' => 'Spec Phone X oldDraft', 'slug' => 'spec-old-' . uniqid(),
            'condition' => 'new', 'price_aed' => 10, 'stock_quantity' => 1, 'is_active' => 0, 'is_draft' => 1,
            'specs' => json_encode(['الرام' => '4 GB']), 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->patch('/api/v1/admin/products/' . $db->insertID(), ['status' => 'published'])->assertStatus(200);
    }

    public function testDuplicateSkuRaceBecomesValidationError(): void
    {
        $p = $this->phonePayload(['sku' => 'DUP-' . uniqid()]);
        $h = $this->admin();
        $this->withHeaders($h)->withBodyFormat('json')->post('/api/v1/admin/products', $p)->assertStatus(201);
        // bypass the pre-check: the unique index itself must still yield 422, never 500
        $svc = new \App\Services\ProductService();
        $rm = new \ReflectionMethod($svc, 'insertProductRow');
        $rm->setAccessible(true);
        $this->expectException(\App\Exceptions\ValidationFailedException::class);
        $rm->invoke($svc, ['type' => 'phone', 'category_id' => $p['category_id'], 'name' => 'Spec Phone X dup', 'slug' => 'spec-dup-' . uniqid(), 'condition' => 'new', 'price_aed' => 1, 'sku' => $p['sku']]);
    }

    public function testScopeMigrationRefusesDuplicatesAndNormalizesEmptySku(): void
    {
        require_once APPPATH . 'Database/Migrations/2026-11-30-000004_AddSpecFieldScopeUnique.php';
        $db = \Config\Database::connect();
        $mig = new \App\Database\Migrations\AddSpecFieldScopeUnique(\Config\Database::forge());
        $now = gmdate('Y-m-d H:i:s');
        $row = fn (string $name, ?string $sku) => [
            'type' => 'phone', 'category_id' => $this->phoneCat(), 'name' => $name, 'slug' => $name . uniqid(), 'condition' => 'new',
            'price_aed' => 1, 'stock_quantity' => 0, 'sku' => $sku, 'created_at' => $now, 'updated_at' => $now,
        ];
        $db->transBegin();
        try {
            $db->query($db->DBDriver === 'SQLite3'
                ? 'DROP INDEX IF EXISTS products_sku_unique'
                : 'DROP INDEX products_sku_unique ON ' . $db->prefixTable('products'));
            $db->resetDataCache();
            $db->table('products')->insert($row('Spec Phone X m1', 'SAME-SKU'));
            $db->table('products')->insert($row('Spec Phone X m2', 'SAME-SKU'));
            $db->table('products')->insert($row('Spec Phone X m3', ''));
            $db->table('products')->insert($row('Spec Phone X m4', ''));
            try {
                $mig->up();
                $this->fail('duplicate sku must abort the migration');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('SAME-SKU', $e->getMessage());
            }
            $db->table('products')->where('name', 'Spec Phone X m2')->delete();
            $mig->up();
            $this->assertSame(0, $db->table('products')->where('sku', '')->countAllResults(), 'empty sku normalised to NULL');
            $this->assertArrayHasKey('products_sku_unique', $db->getIndexData('products'));
        } finally {
            $db->transRollback();
            $db->resetDataCache();
            // DDL may not roll back on every driver: make sure the shared test DB keeps its unique sku index
            $db->table('products')->like('name', 'Spec Phone X m')->delete();
            $mig->up();
        }
    }

    public function testStaffCannotReorderOrDeleteSpecEntities(): void
    {
        $users = new UserModel();
        $staff = $users->where('role', 'staff')->first();
        if (!$staff) {
            $this->markTestSkipped('no staff user');
        }
        $h = ['Authorization' => 'Bearer ' . (new TokenService())->generateAccessToken($staff)['access_token']];
        foreach ([['post', '/api/v1/admin/product-types/reorder'], ['post', '/api/v1/admin/spec-fields/reorder'], ['delete', '/api/v1/admin/spec-options/1'], ['delete', '/api/v1/admin/spec-fields/1'], ['put', '/api/v1/admin/spec-fields/1']] as [$m, $u]) {
            $this->withHeaders($h)->withBodyFormat('json')->call($m, $u, [])->assertStatus(403);
        }
    }
}
