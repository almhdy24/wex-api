<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Models\UserModel;
use App\Services\CatalogIndexService;
use App\Services\SpecSchemaService;
use App\Services\TokenService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * P13-01 / P13-08: the search + filter indexes must follow admin changes, and facets must not truncate.
 * Every test runs inside a transaction that is rolled back (the testing sqlite file is shared).
 *
 * @internal
 */
final class CatalogFreshnessTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private array $auth;
    private int $pid;

    protected function setUp(): void
    {
        parent::setUp();
        $db = \Config\Database::connect();
        $db->transBegin();
        SpecSchemaService::flush();
        $admin = (new UserModel())->where('email', 'admin@wextechnology.com')->first();
        $this->auth = ['Authorization' => 'Bearer ' . (new TokenService())->generateAccessToken($admin)['access_token'], 'Content-Type' => 'application/json'];
        $this->pid = (int) $db->table('products')->select('id')->where('type', 'laptop')->where('is_active', 1)->orderBy('id')->get(1)->getRow()->id;
        $db->table('products')->where('id', $this->pid)->update(['spec_data' => json_encode(['model' => 'ZXQ-9000', 'ram_gb' => '16'])]);
        (new CatalogIndexService())->rebuildAll(100);
    }

    protected function tearDown(): void
    {
        \Config\Database::connect()->transRollback();
        SpecSchemaService::flush();
        parent::tearDown();
    }

    private function names(string $q): array
    {
        $r = $this->get('/api/v1/products?per_page=50&q=' . rawurlencode($q));
        return array_column(json_decode($r->getJSON(), true)['data'] ?? [], 'id');
    }

    private function adminPatch(string $url, array $body)
    {
        return $this->withHeaders($this->auth)->withBody(json_encode($body))->patch($url);
    }

    public function testMakingAFieldPrivateStopsSearchAndFilterImmediately(): void
    {
        $db = \Config\Database::connect();
        $this->assertSame([$this->pid], $this->names('ZXQ-9000'));
        $fid = (int) $db->table('spec_fields')->select('id')->where('key', 'model')->where('category_id', 1)->get()->getRow()->id;
        $this->adminPatch("/api/v1/admin/spec-fields/{$fid}", ['is_private' => 1])->assertStatus(200);
        $this->assertSame([], $this->names('ZXQ-9000'), 'private value must not be searchable after the toggle');

        $ram = (int) $db->table('spec_fields')->select('id')->where('key', 'ram_gb')->where('category_id', 1)->get()->getRow()->id;
        $this->adminPatch("/api/v1/admin/spec-fields/{$ram}", ['is_private' => 1])->assertStatus(200);
        $this->assertSame(0, $db->table('spec_index')->where('field_key', 'ram_gb')->where('product_id', $this->pid)->countAllResults(), 'private values leave the filter index');
        $this->get('/api/v1/products?category=laptops&spec[ram_gb]=16')->assertStatus(422);
    }

    public function testMakingAFieldNonFilterableOrNonSearchableTakesEffect(): void
    {
        $db = \Config\Database::connect();
        $ram = (int) $db->table('spec_fields')->select('id')->where('key', 'ram_gb')->where('category_id', 1)->get()->getRow()->id;
        $this->adminPatch("/api/v1/admin/spec-fields/{$ram}", ['filterable' => 0])->assertStatus(200);
        $this->get('/api/v1/products?category=laptops&spec[ram_gb]=16')->assertStatus(422);
        $this->assertSame(0, $db->table('spec_index')->where('field_key', 'ram_gb')->where('product_id', $this->pid)->countAllResults());
    }

    public function testBrandAndCategoryRenamesReachSearch(): void
    {
        $db = \Config\Database::connect();
        $p = $db->table('products')->where('id', $this->pid)->get()->getRow();
        $this->assertSame([], $this->names('Zorblax'));
        $this->adminPatch("/api/v1/admin/brands/{$p->brand_id}", ['name' => 'Zorblax'])->assertStatus(200);
        $this->assertContains($this->pid, $this->names('Zorblax'));
        $this->adminPatch("/api/v1/admin/categories/{$p->category_id}", ['name_en' => 'Quuxbooks'])->assertStatus(200);
        $this->assertContains($this->pid, $this->names('Quuxbooks'));
    }

    public function testOptionLabelRenameReachesSearch(): void
    {
        $db = \Config\Database::connect();
        $fid = (int) $db->table('spec_fields')->select('id')->where('key', 'ram_gb')->where('category_id', 1)->get()->getRow()->id;
        $opt = $db->table('spec_options')->where('field_id', $fid)->where('value', '16')->get()->getRow();
        $db->table('spec_fields')->where('id', $fid)->update(['searchable' => 1]);
        SpecSchemaService::flush();
        $this->adminPatch("/api/v1/admin/spec-options/{$opt->id}", ['label_ar' => 'ستة عشر جيجا'])->assertStatus(200);
        $this->assertContains($this->pid, $this->names('ستة عشر'));
    }

    public function testNumberFacetIsNotTruncatedAtTwoThousandValues(): void
    {
        $db = \Config\Database::connect();
        $acc = $db->table('products')->select('id')->where('type', 'accessory')->where('is_active', 1)->orderBy('id')->get(2)->getResultArray();
        $key = (string) $db->table('product_types')->select('key')->where('id', 5)->get()->getRow()->key;
        $ids = array_column($acc, 'id');
        $db->table('products')->whereIn('id', $ids)->update(['subcategory' => $key, 'spec_data' => json_encode(['wattage' => 1])]);
        (new CatalogIndexService())->rebuildAll(100);
        $rows = [];
        for ($i = 2; $i <= 4000; $i++) {
            $rows[] = ['product_id' => $ids[$i % 2], 'field_key' => 'wattage', 'value' => (string) $i, 'num' => (float) $i];
        }
        foreach (array_chunk($rows, 300) as $c) {
            $db->table('spec_index')->insertBatch($c);
        }
        $r = json_decode($this->get('/api/v1/products/facets?type=' . $key)->getJSON(), true);
        $f = array_values(array_filter($r['data']['facets'], static fn ($x) => $x['key'] === 'wattage'))[0];
        $this->assertSame(1, $f['range']['min']);
        $this->assertSame(4000, $f['range']['max'], 'max must come from SQL MIN/MAX, not a truncated row set');
        $this->assertLessThanOrEqual(5, count($f['range']['buckets']));
        $this->assertGreaterThanOrEqual(2, array_sum(array_column($f['range']['buckets'], 'count')));
    }

    public function testIndexFailureDoesNotTurnASuccessfulSaveInto500(): void
    {
        $db = \Config\Database::connect();
        $svc = new class () extends \App\Services\ProductService {
            protected function indexer(): \App\Services\CatalogIndexService
            {
                throw new \RuntimeException('index table unavailable');
            }
        };
        $svc->updateProduct($this->pid, ['short_description' => 'تحديث بسيط']);
        $row = $db->table('products')->select('short_description, search_text')->where('id', $this->pid)->get()->getRow();
        $this->assertSame('تحديث بسيط', $row->short_description, 'the save itself succeeded');
        $this->assertNull($row->search_text, 'row stays marked for the cron repair');
    }

    public function testFocalEditOnAnUnbackfilledImageBuildsTheFullVariantSetAndClamps(): void
    {
        $db = \Config\Database::connect();
        $dir = FCPATH . 'uploads/products';
        @mkdir($dir, 0755, true);
        $base = 'zz_focal_' . bin2hex(random_bytes(4));
        imagepng(imagecreatetruecolor(1000, 700), "{$dir}/{$base}.png");
        $db->table('product_images')->insert(['product_id' => $this->pid, 'path' => "uploads/products/{$base}.png", 'thumb_path' => null, 'is_primary' => 0, 'sort_order' => 99, 'created_at' => gmdate('Y-m-d H:i:s')]);
        $id = (int) $db->insertID();
        try {
            $img = $db->table('product_images')->where('id', $id)->get()->getRow();
            (new \App\Services\ImageService())->applyFocalPoint($img, 3.0, -2.0);
            $row = $db->table('product_images')->where('id', $id)->get()->getRow();
            $this->assertSame(1.0, (float) $row->focal_x);
            $this->assertSame(0.0, (float) $row->focal_y);
            $this->assertSame(['w480', 'w960', 'card_webp'], array_keys(json_decode($row->variants, true)), 'complete set, not a partial map');
        } finally {
            foreach (glob("{$dir}/{$base}*") as $f) {
                @unlink($f);
            }
        }
    }
}
