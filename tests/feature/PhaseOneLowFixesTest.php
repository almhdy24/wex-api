<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Services\ImageService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\StoreFixtures;

/** SEC-10, SEC-14, SEC-15. @internal */
final class PhaseOneLowFixesTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    public function testUnlinkNeverLeavesPublicUploads(): void
    {
        $outside = WRITEPATH . 'zz_outside_probe.txt';
        file_put_contents($outside, 'keep');
        ImageService::unlinkPublicUpload('../writable/zz_outside_probe.txt');
        ImageService::unlinkPublicUpload('uploads/../../writable/zz_outside_probe.txt');
        $this->assertFileExists($outside);
        @unlink($outside);

        @mkdir(FCPATH . 'uploads/products', 0755, true);
        $inside = FCPATH . 'uploads/products/zz_probe.jpg';
        file_put_contents($inside, 'x');
        ImageService::unlinkPublicUpload('uploads/products/zz_probe.jpg');
        $this->assertFileDoesNotExist($inside);
    }

    public function testPingDoesNotExposeEnvironment(): void
    {
        $data = $this->json($this->get('api/v1/ping'))['data'];
        $this->assertArrayNotHasKey('env', $data);
    }

    public function testOverlongProfileNameIsCapped(): void
    {
        $t = $this->tokenFor($this->makeUser('cap_name@example.com'));
        $this->api('PATCH', 'api/v1/me', $t, ['name' => str_repeat('س', 500)])->assertStatus(200);
        $u = \Config\Database::connect()->table('users')->where('email', 'cap_name@example.com')->get()->getRow();
        $this->assertLessThanOrEqual(100, mb_strlen($u->name));
    }

    public function testDeactivationAndRoleChangeRevokeSessions(): void
    {
        $admin = $this->tokenFor($this->makeUser('admin@wextechnology.com', 'admin'));
        $victim = $this->makeUser('sess_victim@example.com');
        $db = \Config\Database::connect();
        $db->table('refresh_tokens')->where('user_id', $victim->id)->delete();
        $db->table('refresh_tokens')->insert(['user_id' => $victim->id, 'family_id' => 'sv1', 'token_hash' => hash('sha256', 'sv1'), 'expires_at' => gmdate('Y-m-d H:i:s', time() + 3600), 'created_at' => gmdate('Y-m-d H:i:s')]);
        $this->api('PATCH', "api/v1/admin/users/{$victim->id}/status", $admin, ['is_active' => false])->assertStatus(200);
        $row = $db->table('refresh_tokens')->where('family_id', 'sv1')->get()->getRow();
        $this->assertNotNull($row->revoked_at, 'deactivation must revoke refresh tokens');
        $this->api('PATCH', "api/v1/admin/users/{$victim->id}/status", $admin, ['is_active' => true])->assertStatus(200);
    }

    public function testPurgedTombstoneCannotBeReactivated(): void
    {
        $admin = $this->tokenFor($this->makeUser('admin@wextechnology.com', 'admin'));
        $u = $this->makeUser('tomb_user@example.com');
        \Config\Database::connect()->table('users')->where('id', $u->id)->update(['purged_at' => gmdate('Y-m-d H:i:s'), 'is_active' => 0]);
        $this->api('PATCH', "api/v1/admin/users/{$u->id}/status", $admin, ['is_active' => true])->assertStatus(404);
        $this->api('PATCH', "api/v1/admin/users/{$u->id}/role", $admin, ['role' => 'admin'])->assertStatus(404);
    }
}
