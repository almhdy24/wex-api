<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\SeedsAccountFootprint;
use Tests\Support\Concerns\StoreFixtures;

/** GET /account/export: own data only, no secrets. @internal */
final class AccountExportTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;
    use SeedsAccountFootprint;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    public function testExportContainsOnlyOwnDataAndNoSecrets(): void
    {
        foreach (['xa', 'xb'] as $tag) {
            $this->wipeFootprint("exp_{$tag}@example.com", $tag);
        }
        $a = $this->makeUser('exp_xa@example.com');
        $b = $this->makeUser('exp_xb@example.com');
        $fa = $this->seedFootprint($a, 'xa');
        $fb = $this->seedFootprint($b, 'xb');

        $res = $this->api('GET', 'api/v1/account/export', $this->tokenFor($a));
        $res->assertStatus(200);
        $raw  = $res->getJSON();
        $data = $this->json($res)['data'];

        $this->assertSame('exp_xa@example.com', $data['profile']['email']);
        $this->assertSame(['WX-XA'], array_column($data['orders'], 'order_number'));
        $this->assertSame(296000, $data['orders'][0]['total_sdg']);
        $this->assertCount(1, $data['addresses']);
        $this->assertStringContainsString('xa', $data['addresses'][0]['address']);
        $this->assertCount(1, $data['wishlist']);
        $this->assertCount(1, $data['alerts']);
        $this->assertArrayHasKey('notification_preferences', $data);

        foreach (['exp_xb@example.com', 'WX-XB', 'xb', 'token_hash', 'code_hash', 'keys_json', 'google_id', 'endpoint', 'REFxa', 'file_path'] as $needle) {
            $this->assertStringNotContainsString($needle, $raw, "export must not contain {$needle}");
        }
        $this->assertStringContainsString('no-store', $res->response()->getHeaderLine('Cache-Control'));
        @unlink($fa['proof_file']);
        @unlink($fb['proof_file']);
    }
}
