<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/** The 2026-12-07 migration is reversible and re-runnable, and backfills name_search. @internal */
final class UserNameSearchMigrationTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    public function testDownThenUpRestoresAndBackfills(): void
    {
        require_once APPPATH . 'Database/Migrations/2026-12-07-000001_AddUserNameSearchAndProofIndex.php';
        $db = \Config\Database::connect();
        $m  = new \App\Database\Migrations\AddUserNameSearchAndProofIndex(\Config\Database::forge());
        $db->table('users')->insert(['name' => 'أُسامة', 'email' => 'mig_t@example.com', 'role' => 'customer', 'created_at' => gmdate('Y-m-d H:i:s')]);

        $m->down();
        $db->resetDataCache();
        $this->assertFalse($db->fieldExists('name_search', 'users'));
        $this->assertArrayNotHasKey('payment_proofs_order_created_index', $db->getIndexData('payment_proofs'));
        $m->down(); // idempotent

        $m->up();
        $m->up(); // idempotent
        $db->resetDataCache();
        $this->assertTrue($db->fieldExists('name_search', 'users'));
        $this->assertArrayHasKey('payment_proofs_order_created_index', $db->getIndexData('payment_proofs'));
        $this->assertSame('اسامه', $db->table('users')->where('email', 'mig_t@example.com')->get()->getRow()->name_search);
        $db->table('users')->where('email', 'mig_t@example.com')->delete();
    }
}
