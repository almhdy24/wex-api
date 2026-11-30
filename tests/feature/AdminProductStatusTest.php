<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;

/**
 * Phase 1.11: admin product list filters by status (incl. archived), reports counts per status, and an archived
 * product is restored with PATCH status=published (a soft-deleted one with POST /restore).
 *
 * @internal
 */
final class AdminProductStatusTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private function adminToken(): string
    {
        return $this->tokenFor($this->makeUser('admin@wextechnology.com', 'admin'));
    }

    private function ids(string $qs, string $t): array
    {
        $res = $this->api('GET', '/api/v1/admin/products?per_page=50&' . $qs, $t);
        $res->assertStatus(200);

        return array_column($this->json($res)['data'], 'id');
    }

    public function testArchivedFilterCountsAndRestoreByPatch(): void
    {
        $t  = $this->adminToken();
        $db = \Config\Database::connect();
        $pid = (int) $db->table('products')->where('is_active', 1)->where('is_draft', 0)->where('deleted_at IS NULL')->orderBy('id')->get()->getRow()->id;

        $before = $this->json($this->api('GET', '/api/v1/admin/products?per_page=1', $t))['meta']['status_counts'];
        $this->assertSame(['published', 'draft', 'archived'], array_keys($before));

        $this->api('PATCH', "/api/v1/admin/products/{$pid}", $t, ['status' => 'archived'])->assertStatus(200);
        $this->assertContains($pid, $this->ids('status=archived', $t));
        $this->assertNotContains($pid, $this->ids('status=published', $t));
        $this->assertNotContains($pid, $this->ids('status=draft', $t));
        $row = $this->json($this->api('GET', "/api/v1/admin/products/{$pid}", $t))['data'];
        $this->assertSame('archived', $row['status']);

        $mid = $this->json($this->api('GET', '/api/v1/admin/products?per_page=1&status=archived', $t));
        $this->assertSame($before['published'] - 1, $mid['meta']['status_counts']['published']);
        $this->assertSame($before['archived'] + 1, $mid['meta']['status_counts']['archived']);
        $this->assertSame($mid['meta']['status_counts']['archived'], $mid['meta']['total'], 'meta.total follows the filter');
        $counts = $this->json($this->api('GET', '/api/v1/admin/products/counts', $t))['data'];
        $this->assertSame($mid['meta']['status_counts']['archived'], $counts['archived']);
        $this->assertSame($mid['meta']['status_counts']['published'], $counts['published']);

        // restore: PATCH status=published
        $this->api('PATCH', "/api/v1/admin/products/{$pid}", $t, ['status' => 'published'])->assertStatus(200);
        $this->assertContains($pid, $this->ids('status=published', $t));
        $this->assertNotContains($pid, $this->ids('status=archived', $t));

        $res = $this->api('GET', '/api/v1/admin/products?status=bogus', $t);
        $res->assertStatus(422);
        $this->assertArrayHasKey('status', $this->json($res)['error']['fields']);
    }

    public function testSoftDeletedProductComesBackWithRestoreEndpoint(): void
    {
        $t  = $this->adminToken();
        $db = \Config\Database::connect();
        $pid = (int) $db->table('products')->where('is_active', 1)->where('is_draft', 0)->where('deleted_at IS NULL')->orderBy('id', 'DESC')->get()->getRow()->id;
        $this->api('DELETE', "/api/v1/admin/products/{$pid}", $t)->assertStatus(200);
        $this->assertNotContains($pid, $this->ids('', $t));
        $this->api('POST', "/api/v1/admin/products/{$pid}/restore", $t)->assertStatus(200);
        $this->assertContains($pid, $this->ids('status=published', $t));
    }

    public function testStaffCannotUseProductAdmin(): void
    {
        $this->api('GET', '/api/v1/admin/products', $this->tokenFor($this->makeUser('ps_staff@example.com', 'staff')))->assertStatus(403);
    }
}
