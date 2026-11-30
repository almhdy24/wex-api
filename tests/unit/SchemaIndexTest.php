<?php

namespace Tests\Unit;

use App\Database\Seeds\DatabaseSeeder;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/**
 * D-7: orders.created_at must be indexed (dashboard/report date scans).
 *
 * @internal
 */
final class SchemaIndexTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    public function testOrdersCreatedAtIsIndexed(): void
    {
        $indexed = array_filter(
            \Config\Database::connect()->getIndexData('orders'),
            static fn ($i) => ($i->fields ?? []) === ['created_at'],
        );
        $this->assertNotEmpty($indexed);
    }

    public function testPurgePathIndexesExist(): void
    {
        $db = \Config\Database::connect();
        foreach (['email_outbox' => 'email_outbox_user_index', 'orders' => 'orders_anonymized_totals_index', 'users' => 'users_purged_at_index', 'coupon_redemptions' => 'coupon_redemptions_user_index'] as $t => $idx) {
            $this->assertArrayHasKey($idx, $db->getIndexData($t), "$t.$idx");
        }
    }
}
