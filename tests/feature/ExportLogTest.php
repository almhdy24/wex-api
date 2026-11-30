<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Models\UserModel;
use App\Services\TokenService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Wex;

/** @internal */
final class ExportLogTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    /** @var array<string,string> */
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        $m = new UserModel();
        foreach ([Wex::ROLE_ADMIN => 'exp-admin@wex.sd', Wex::ROLE_STAFF => 'exp-staff@wex.sd', Wex::ROLE_CUSTOMER => 'exp-cust@wex.sd'] as $role => $email) {
            $u = $m->where('email', $email)->first();
            if (!$u) {
                $m->insert(['name' => 'U ' . $role, 'email' => $email, 'role' => $role, 'is_active' => 1]);
                $u = $m->where('email', $email)->first();
            }
            $this->tokens[$role] = (new TokenService())->generateAccessToken($u)['access_token'];
        }
        $this->db->table('audit_logs')->where('id >', 0)->delete();
    }

    private function post_(string $role, array $body)
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->tokens[$role]])->withBody(json_encode($body), 'application/json')->post('/api/v1/admin/exports/log');
    }

    public function testAdminAndStaffRecordOrdersExportWithoutPii(): void
    {
        foreach ([Wex::ROLE_ADMIN, Wex::ROLE_STAFF] as $role) {
            $r = $this->post_($role, ['entity' => 'orders', 'row_count' => 42, 'filters' => ['status' => 'confirmed', 'date_from' => '2026-12-01', 'q' => '+249912345678']]);
            $r->assertStatus(201);
        }
        $rows = $this->db->table('audit_logs')->where('action', 'orders_exported')->get()->getResultArray();
        $this->assertCount(2, $rows);
        $d = json_decode($rows[0]['details'], true);
        $this->assertSame(42, $d['row_count']);
        $this->assertSame(['status' => 'confirmed', 'date_from' => '2026-12-01', 'search' => true], $d['filters']);
        $this->assertStringNotContainsString('249912345678', $rows[0]['details']);
    }

    public function testProductsExportAndValidation(): void
    {
        $this->post_(Wex::ROLE_ADMIN, ['entity' => 'products', 'row_count' => 3])->assertStatus(201);
        $this->assertSame(1, $this->db->table('audit_logs')->where('action', 'products_exported')->countAllResults());

        $bad = $this->post_(Wex::ROLE_ADMIN, ['entity' => 'users', 'row_count' => -1, 'filters' => ['status' => 'has space and بيانات']]);
        $bad->assertStatus(422);
        $e = json_decode($bad->getJSON(), true)['error'];
        $this->assertSame('VALIDATION_FAILED', $e['code']);
        $this->assertArrayHasKey('entity', $e['fields']);
        $this->assertArrayHasKey('row_count', $e['fields']);
        $this->assertArrayHasKey('filters', $e['fields']);
        $this->assertArrayHasKey('request_id', $e);
    }

    public function testCustomerForbiddenAndAnonymousRejected(): void
    {
        $this->withBody('{}', 'application/json')->post('/api/v1/admin/exports/log')->assertStatus(401);
        $this->post_(Wex::ROLE_CUSTOMER, ['entity' => 'orders', 'row_count' => 1])->assertStatus(403);
    }

    public function testRouteIsThrottled(): void
    {
        $routes = file_get_contents(APPPATH . 'Config/Routes.php');
        $this->assertMatchesRegularExpression("/exports\/log'.*throttle:\d+,\d+,export_log/", $routes);
    }
}
