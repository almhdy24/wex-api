<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Migrations\SeedPolicyRetentionSettings;
use App\Database\Seeds\DatabaseSeeder;
use App\Services\AccountDeletionService;
use App\Services\AccountPurgeService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;

/**
 * The policy pages (wex-web src/content/policies/values.json) say 14 days of grace and 1825 days of retention.
 * The code defaults and the seeded settings must say the same, and an owner edit must never be overwritten.
 *
 * @internal
 */
final class PolicyValuesTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    public function testCodeDefaultsEqualThePolicyValues(): void
    {
        $this->assertSame(14, AccountDeletionService::DEFAULT_GRACE_DAYS);
        $this->assertSame(1825, AccountPurgeService::DEFAULT_RETENTION_DAYS);
    }

    public function testMigrationSeedsMissingKeysAndNeverOverwritesAnOwnerValue(): void
    {
        $db = Database::connect();
        $t  = $db->table('settings');
        $t->whereIn('key', ['account_deletion_grace_days', 'order_retention_days'])->delete();
        $t->insert(['key' => 'order_retention_days', 'value' => '2000', 'updated_at' => gmdate('Y-m-d H:i:s')]);

        (new SeedPolicyRetentionSettings(Database::forge()))->up();
        (new SeedPolicyRetentionSettings(Database::forge()))->up(); // idempotent

        $grace = $db->table('settings')->where('key', 'account_deletion_grace_days')->get()->getRowArray();
        $ret   = $db->table('settings')->where('key', 'order_retention_days')->get()->getRowArray();
        $this->assertSame('14', (string) $grace['value']);
        $this->assertSame('2000', (string) $ret['value'], 'an owner value is never overwritten');
        $this->assertSame(1, $db->table('settings')->where('key', 'account_deletion_grace_days')->countAllResults());

        $db->table('settings')->where('key', 'order_retention_days')->delete();
        (new SeedPolicyRetentionSettings(Database::forge()))->up();
        $this->assertSame('1825', (string) $db->table('settings')->where('key', 'order_retention_days')->get()->getRowArray()['value']);
    }
}
