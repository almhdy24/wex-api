<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;

/** GET /admin/products/{id} returns everything the admin form needs to edit an existing product. @internal */
final class AdminProductDetailTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    public function testDetailCarriesGalleryAndEditableFields(): void
    {
        $admin = $this->tokenFor($this->makeUser('admin@wextechnology.com', 'admin'));
        $db = \Config\Database::connect();
        $pid = (int) $db->table('products')->orderBy('id')->get()->getRow()->id;
        $db->table('products')->where('id', $pid)->update([
            'condition_grade' => 'A', 'warranty_days' => 90, 'included_items' => json_encode(['شاحن', 'حقيبة'], JSON_UNESCAPED_UNICODE),
            'sku' => 'DETAIL-SKU-1', 'serial_number' => 'SN-123', 'private_notes' => 'ملاحظة داخلية', 'is_draft' => 0, 'is_active' => 1,
        ]);
        $db->table('product_images')->where('product_id', $pid)->delete();
        $db->table('product_images')->insert(['product_id' => $pid, 'path' => 'uploads/products/a.jpg', 'thumb_path' => 'uploads/products/a_t.jpg', 'variants' => json_encode(['480' => 'uploads/products/a_480.webp']), 'focal_x' => 0.25, 'focal_y' => 0.75, 'sort_order' => 2, 'is_primary' => 0, 'created_at' => gmdate('Y-m-d H:i:s')]);
        $db->table('product_images')->insert(['product_id' => $pid, 'path' => 'uploads/products/b.jpg', 'sort_order' => 1, 'is_primary' => 1, 'created_at' => gmdate('Y-m-d H:i:s')]);

        $d = $this->json($this->api('GET', "/api/v1/admin/products/{$pid}", $admin))['data'];

        foreach (['condition_grade' => 'A', 'warranty_days' => 90, 'sku' => 'DETAIL-SKU-1', 'serial_number' => 'SN-123', 'private_notes' => 'ملاحظة داخلية', 'status' => 'published'] as $k => $v) {
            $this->assertSame($v, $d[$k], $k);
        }
        $this->assertSame(['شاحن', 'حقيبة'], $d['included_items']);
        $this->assertArrayHasKey('subcategory', $d);
        $this->assertArrayHasKey('spec_data', $d);
        $this->assertCount(2, $d['images']);
        $this->assertSame('uploads/products/b.jpg', $d['images'][0]['path'], 'primary first');
        $this->assertTrue($d['images'][0]['is_primary']);
        $second = $d['images'][1];
        foreach (['id', 'path', 'variants', 'focal_x', 'focal_y', 'is_primary', 'sort_order'] as $k) {
            $this->assertArrayHasKey($k, $second);
        }
        $this->assertSame(0.25, $second['focal_x']);
        $this->assertSame('uploads/products/a_480.webp', $second['variants']['480']);
    }

    public function testPrivateFieldsAreNotOnThePublicProduct(): void
    {
        $slug = \Config\Database::connect()->table('products')->where('is_active', 1)->get()->getRow()->slug;
        $body = $this->api('GET', "/api/v1/products/{$slug}", null)->getJSON();
        foreach (['private_notes', 'serial_number'] as $k) {
            $this->assertStringNotContainsString($k, $body);
        }
    }
}
