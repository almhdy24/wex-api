<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\ReviewFixtures;
use Tests\Support\Concerns\StoreFixtures;

/**
 * Round C.2: approving a transfer twice (double tap, two staff, a retry after a timeout) is one approval.
 *
 * @internal
 */
final class PaymentApproveIdempotencyTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;
    use StoreFixtures;
    use ReviewFixtures;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private string $admin = '';
    private int $custId   = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin  = $this->tokenFor($this->staffUser('idem-admin@wex.sd', 'admin', 'مدير الاختبار'));
        $this->custId = (int) $this->makeUser('idem-cust@example.com')->id;
    }

    private function approve(array $o)
    {
        return $this->api('POST', "/api/v1/admin/orders/{$o['no']}/proofs/{$o['proof']}/review", $this->admin, ['action' => 'approve']);
    }

    private function notifications(int $orderId): int
    {
        return \Config\Database::connect()->table('notifications')->where('order_id', $orderId)->where('user_id', $this->custId)->countAllResults();
    }

    public function testSecondApproveReturnsTheCurrentStateWithoutSideEffects(): void
    {
        $o = $this->reviewOrder($this->custId);

        $first = $this->approve($o);
        $first->assertStatus(200);
        $this->assertSame('confirmed', $this->json($first)['data']['status']);
        $events = $this->eventCount($o['id']);
        $approvedEvents = $this->eventCount($o['id'], 'payment_approved');
        $notes = $this->notifications($o['id']);
        $this->assertSame(1, $approvedEvents);
        $this->assertGreaterThanOrEqual(1, $notes);
        $audits = \Config\Database::connect()->table('audit_logs')->where('entity_id', $o['id'])->where('action', 'payment_proof_approved')->countAllResults();

        $second = $this->approve($o);
        $second->assertStatus(200);
        $data = $this->json($second)['data'];
        $this->assertSame('confirmed', $data['status']);
        $this->assertSame($o['no'], $data['order_number']);

        $this->assertSame($events, $this->eventCount($o['id']), 'no second timeline event');
        $this->assertSame(1, $this->eventCount($o['id'], 'payment_approved'));
        $this->assertSame($notes, $this->notifications($o['id']), 'no second notification');
        $this->assertSame($audits, \Config\Database::connect()->table('audit_logs')->where('entity_id', $o['id'])->where('action', 'payment_proof_approved')->countAllResults(), 'no second audit row');
    }

    public function testApproveAfterTheOrderMovedOnStillReturnsTheCurrentState(): void
    {
        $o = $this->reviewOrder($this->custId);
        $this->approve($o)->assertStatus(200);
        $this->api('PATCH', "/api/v1/admin/orders/{$o['no']}/status", $this->admin, ['status' => 'ready_for_pickup'])->assertStatus(200);
        $events = $this->eventCount($o['id']);

        $again = $this->approve($o);
        $again->assertStatus(200);
        $this->assertSame('ready_for_pickup', $this->json($again)['data']['status']);
        $this->assertSame($events, $this->eventCount($o['id']));
    }

    public function testPatchToConfirmedOnAConfirmedOrderIsAlsoANoOp(): void
    {
        $o = $this->reviewOrder($this->custId);
        $this->approve($o)->assertStatus(200);
        $events = $this->eventCount($o['id']);
        $notes  = $this->notifications($o['id']);

        $r = $this->api('PATCH', "/api/v1/admin/orders/{$o['no']}/status", $this->admin, ['status' => 'confirmed']);
        $r->assertStatus(200);
        $this->assertSame('confirmed', $this->json($r)['data']['status']);
        $this->assertSame($events, $this->eventCount($o['id']));
        $this->assertSame($notes, $this->notifications($o['id']));
    }

    public function testApprovingAProofThatWasRejectedIsStillAConflict(): void
    {
        $o = $this->reviewOrder($this->custId, 'pending_payment', 'rejected');
        $this->approve($o)->assertStatus(409);
    }

    public function testFailedTimelineRevertsProofAndOrderApproval(): void
    {
        $o = $this->reviewOrder($this->custId);
        $admin = (int) $this->staffUser('idem-admin@wex.sd', 'admin', 'مدير الاختبار')->id;
        $events = $this->getMockBuilder(\App\Models\OrderEventModel::class)->onlyMethods(['insert'])->getMock();
        $events->method('insert')->willReturn(false);
        $service = new \App\Services\PaymentProofService(orderEvents: $events);
        $before = $this->notifications($o['id']);
        try {
            $service->reviewProof($o['no'], $o['proof'], 'approve', null, $admin);
            $this->fail('A rejected timeline write must abort the transaction');
        } catch (\RuntimeException $e) {
            $this->assertSame('Could not record order event', $e->getMessage());
        }
        $db = \Config\Database::connect();
        $this->assertSame('pending', $db->table('payment_proofs')->where('id', $o['proof'])->get()->getRow()->status);
        $this->assertSame('payment_review', $db->table('orders')->where('id', $o['id'])->get()->getRow()->status);
        $this->assertSame($before, $this->notifications($o['id']));
    }
}
