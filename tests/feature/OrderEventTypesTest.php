<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Libraries\OrderEventTypes;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Wex;
use Tests\Support\Concerns\ReviewFixtures;
use Tests\Support\Concerns\StoreFixtures;

/**
 * Round C.2: one canonical list of order timeline event types, and the admin timeline shape.
 *
 * @internal
 */
final class OrderEventTypesTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;
    use ReviewFixtures;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private const CANONICAL_NAMES = [
        'order_created', 'price_locked', 'transfer_uploaded', 'transfer_approved', 'transfer_rejected', 'preparing',
        'ready_for_pickup', 'out_for_delivery', 'delivered', 'cancelled', 'expired', 'note_added',
    ];

    public function testTheRequestedCanonicalNamesAreInTheList(): void
    {
        foreach (self::CANONICAL_NAMES as $name) {
            $this->assertContains($name, OrderEventTypes::CANONICAL, $name);
        }
    }

    /** Every stored event_type constant a service can write maps to a canonical type. */
    public function testEveryStoredEventTypeConstantHasACanonicalType(): void
    {
        $ref = new \ReflectionClass(OrderEventTypes::class);
        $stored = [];
        foreach ($ref->getConstants() as $name => $value) {
            if (str_starts_with($name, 'STORED_')) {
                $stored[] = $value;
            }
        }
        $this->assertNotSame([], $stored);
        foreach ($stored as $value) {
            $this->assertArrayHasKey($value, OrderEventTypes::LEGACY, "stored event type '$value' has no canonical mapping");
        }
        foreach (OrderEventTypes::LEGACY as $legacy => $canonical) {
            $this->assertContains($canonical, OrderEventTypes::CANONICAL, "'$legacy' maps to unknown '$canonical'");
            $this->assertContains($legacy, $stored, "mapping for '$legacy' has no STORED_ constant");
        }
    }

    /** No service may write an event_type literal that bypasses the OrderEventTypes::STORED_* constants. */
    public function testServicesWriteNoEventTypeLiterals(): void
    {
        $files = array_merge(glob(APPPATH . 'Services/*.php') ?: [], glob(APPPATH . 'Services/*/*.php') ?: []);
        $literals = [];
        foreach ($files as $file) {
            $src = (string) file_get_contents($file);
            if (preg_match_all("/'event_type'\\s*=>[^\\n]*'([a-z_]+)'|\\\$eventType\\s*=\\s*'([a-z_]+)'/", $src, $m)) {
                foreach (array_merge($m[1], $m[2]) as $literal) {
                    if ($literal !== '') {
                        $literals[] = basename($file) . ": '$literal'";
                    }
                }
            }
        }
        $this->assertSame([], $literals, 'services must use OrderEventTypes::STORED_* constants, not literals');
    }

    /** Every order status the API can emit has a canonical event type (status_changed events derive it from to_status). */
    public function testEveryOrderStatusConstantHasACanonicalType(): void
    {
        $ref = new \ReflectionClass(Wex::class);
        $statuses = [];
        foreach ($ref->getConstants() as $name => $value) {
            if (str_starts_with($name, 'ORDER_STATUS_') && is_string($value)) {
                $statuses[] = $value;
            }
        }
        $this->assertGreaterThanOrEqual(8, count($statuses));
        foreach ($statuses as $s) {
            $this->assertArrayHasKey($s, OrderEventTypes::STATUS_TYPE, "order status '$s' has no canonical event type");
            $this->assertContains(OrderEventTypes::STATUS_TYPE[$s], OrderEventTypes::CANONICAL);
        }
        $this->assertSame([], array_values(array_diff(Wex::ORDER_STATUSES, array_keys(OrderEventTypes::STATUS_TYPE))));
    }

    public function testCanonicalMapping(): void
    {
        $this->assertSame('transfer_uploaded', OrderEventTypes::canonical('payment_proof_uploaded', 'payment_review'));
        $this->assertSame('transfer_uploaded', OrderEventTypes::canonical('payment_proof_replaced', 'payment_review'));
        $this->assertSame('transfer_approved', OrderEventTypes::canonical('payment_approved', 'confirmed'));
        $this->assertSame('transfer_rejected', OrderEventTypes::canonical('payment_rejected', 'pending_payment'));
        $this->assertSame('note_added', OrderEventTypes::canonical('internal_note', 'payment_review'));
        $this->assertSame('preparing', OrderEventTypes::canonical('status_changed', 'confirmed'));
        $this->assertSame('ready_for_pickup', OrderEventTypes::canonical('status_changed', 'ready_for_pickup'));
        $this->assertSame('out_for_delivery', OrderEventTypes::canonical('status_changed', 'out_for_delivery'));
        $this->assertSame('delivered', OrderEventTypes::canonical('status_changed', 'completed'));
        $this->assertSame('cancelled', OrderEventTypes::canonical('status_changed', 'cancelled'));
        $this->assertSame('expired', OrderEventTypes::canonical('order_expired', 'expired'));
        $this->assertSame('expired', OrderEventTypes::canonical('orphan_order_expired', 'expired'));
        $this->assertSame('status_changed', OrderEventTypes::canonical(null, 'pending_payment'));
    }

    public function testAdminTimelineCarriesTypeActorAndLegacyField(): void
    {
        $admin   = $this->staffUser('evt-admin@wex.sd', 'admin', 'سلمى المدير');
        $staff   = $this->staffUser('evt-staff@wex.sd', 'staff', 'عمر الموظف');
        $cust    = $this->makeUser('evt-cust@example.com');
        $o       = $this->reviewOrder((int) $cust->id);
        $tok     = $this->tokenFor($admin);
        $db      = \Config\Database::connect();
        $db->table('order_events')->insert([
            'order_id' => $o['id'], 'from_status' => 'payment_review', 'to_status' => 'payment_review', 'actor_user_id' => (int) $staff->id,
            'event_type' => 'internal_note', 'note' => 'تأكدت من الحساب', 'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $db->table('order_events')->insert([
            'order_id' => $o['id'], 'from_status' => 'pending_payment', 'to_status' => 'expired', 'actor_user_id' => null,
            'event_type' => 'order_expired', 'note' => 'انتهت المهلة', 'created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        $r = $this->api('GET', "/api/v1/admin/orders/{$o['no']}", $tok);
        $r->assertStatus(200);
        $tl = $this->json($r)['data']['timeline'];
        $by = [];
        foreach ($tl as $e) {
            $by[$e['event_type']] = $e;
            foreach (['id', 'type', 'event_type', 'actor_type', 'actor_name', 'created_at', 'note', 'to_status', 'from_status', 'meta'] as $k) {
                $this->assertArrayHasKey($k, $e, "timeline event lacks $k");
            }
            $this->assertContains($e['type'], OrderEventTypes::CANONICAL);
            $this->assertContains($e['actor_type'], ['customer', 'system', 'staff']);
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) $e['created_at']);
        }
        $this->assertSame('order_created', $by['order_created']['type']);
        $this->assertSame('customer', $by['order_created']['actor_type']);
        $this->assertNull($by['order_created']['actor_name']);
        $this->assertSame('transfer_uploaded', $by['payment_proof_uploaded']['type']);
        $this->assertSame('note_added', $by['internal_note']['type']);
        $this->assertSame('staff', $by['internal_note']['actor_type']);
        $this->assertSame('عمر الموظف', $by['internal_note']['actor_name']);
        $this->assertSame('expired', $by['order_expired']['type']);
        $this->assertSame('system', $by['order_expired']['actor_type']);
        $this->assertNull($by['order_expired']['actor_name']);
    }

    public function testCustomerTimelineKeepsTheStoredTypeAndNoStaffNames(): void
    {
        $staff = $this->staffUser('evt-staff@wex.sd', 'staff', 'عمر الموظف');
        $cust  = $this->makeUser('evt-cust@example.com');
        $o     = $this->reviewOrder((int) $cust->id);
        \Config\Database::connect()->table('order_events')->insert([
            'order_id' => $o['id'], 'from_status' => 'payment_review', 'to_status' => 'payment_review', 'actor_user_id' => (int) $staff->id,
            'event_type' => 'internal_note', 'note' => 'سري', 'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $r = $this->api('GET', "/api/v1/orders/{$o['no']}", $this->tokenFor($cust));
        $r->assertStatus(200);
        $raw = (string) $r->getJSON();
        $this->assertStringNotContainsString('عمر الموظف', $raw);
        $this->assertStringNotContainsString('سري', $raw);
        $types = array_column($this->json($r)['data']['timeline'], 'type');
        $this->assertContains('payment_proof_uploaded', $types, 'customer clients keep the legacy type');
    }
}
