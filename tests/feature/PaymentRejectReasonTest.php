<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Services\SettingService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Concerns\ReviewFixtures;
use Tests\Support\Concerns\StoreFixtures;

/**
 * Round C.2: rejecting a transfer needs a reason; the customer is told that reason in plain Arabic.
 *
 * @internal
 */
final class PaymentRejectReasonTest extends CIUnitTestCase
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
        $this->admin  = $this->tokenFor($this->staffUser('rej-admin@wex.sd', 'admin', 'مدير الرفض'));
        $this->custId = (int) $this->makeUser('rej-cust@example.com')->id;
        (new SettingService())->set('push_enabled', '1');
    }

    private function reject(array $o, array $body)
    {
        return $this->api('POST', "/api/v1/admin/orders/{$o['no']}/proofs/{$o['proof']}/review", $this->admin, ['action' => 'reject'] + $body);
    }

    /** @return list<array<string,mixed>> */
    private function customerNotifications(int $orderId): array
    {
        return \Config\Database::connect()->table('notifications')->where('order_id', $orderId)->where('user_id', $this->custId)->orderBy('id', 'ASC')->get()->getResultArray();
    }

    private function assertUntouched(array $o): void
    {
        $db = \Config\Database::connect();
        $this->assertSame('payment_review', $db->table('orders')->where('id', $o['id'])->get()->getRow()->status);
        $this->assertSame('pending', $db->table('payment_proofs')->where('id', $o['proof'])->get()->getRow()->status);
        $this->assertSame(0, $this->eventCount($o['id'], 'payment_rejected'));
        $this->assertSame([], $this->customerNotifications($o['id']));
    }

    /** @param array<string,mixed> $body */
    private function assertContract422($res, string $field): void
    {
        $res->assertStatus(422);
        $j = $this->json($res);
        $this->assertSame('VALIDATION_FAILED', $j['error']['code']);
        $this->assertNotSame('', (string) $j['error']['message']);
        $this->assertArrayHasKey($field, $j['error']['fields']);
        $this->assertArrayHasKey('request_id', $j['error']);
    }

    public function testRejectWithoutAReasonIs422(): void
    {
        $o = $this->reviewOrder($this->custId);
        $this->assertContract422($this->reject($o, []), 'reason_code');
        $this->assertUntouched($o);
    }

    public function testUnknownReasonCodeIs422(): void
    {
        $o = $this->reviewOrder($this->custId);
        $this->assertContract422($this->reject($o, ['reason_code' => 'because']), 'reason_code');
        $this->assertContract422($this->reject($o, ['reason_code' => ['amount_mismatch']]), 'reason_code');
        $this->assertUntouched($o);
    }

    public function testOtherNeedsText(): void
    {
        $o = $this->reviewOrder($this->custId);
        $this->assertContract422($this->reject($o, ['reason_code' => 'other']), 'reason_text');
        $this->assertContract422($this->reject($o, ['reason_code' => 'other', 'reason_text' => "  \n "]), 'reason_text');
        $this->assertUntouched($o);
    }

    public function testTextOver300CharsIs422(): void
    {
        $o = $this->reviewOrder($this->custId);
        $this->assertContract422($this->reject($o, ['reason_code' => 'other', 'reason_text' => str_repeat('ا', 301)]), 'reason_text');
        $this->assertContract422($this->reject($o, ['reason_code' => 'unclear_receipt', 'reason_text' => str_repeat('ا', 301)]), 'reason_text');
        $this->assertUntouched($o);
    }

    public function testApproveStillNeedsNoReason(): void
    {
        $o = $this->reviewOrder($this->custId);
        $this->api('POST', "/api/v1/admin/orders/{$o['no']}/proofs/{$o['proof']}/review", $this->admin, ['action' => 'approve'])->assertStatus(200);
    }

    public function testRejectStoresTheReasonNotifiesTheCustomerAndSendsAnIdentifiersOnlyPush(): void
    {
        $db = \Config\Database::connect();
        $now = gmdate('Y-m-d H:i:s');
        $db->table('push_subscriptions')->insert([
            'user_id' => $this->custId, 'platform' => 'android', 'provider' => 'fcm', 'endpoint_or_token' => 'rej-dev-' . bin2hex(random_bytes(4)),
            'endpoint_hash' => hash('sha256', 'rej-dev-' . random_int(1, PHP_INT_MAX)), 'is_active' => 1, 'failure_count' => 0, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $o = $this->reviewOrder($this->custId);

        $res = $this->reject($o, ['reason_code' => 'amount_mismatch']);
        $res->assertStatus(200);
        $d = $this->json($res)['data'];
        $this->assertSame('pending_payment', $d['status'], 'lock still valid: back to awaiting transfer');

        $this->assertSame('rejected', $db->table('payment_proofs')->where('id', $o['proof'])->get()->getRow()->status);
        $sentence = lang('Notify.rejectReason.amount_mismatch');
        $this->assertNotSame('Notify.rejectReason.amount_mismatch', $sentence, 'sentence exists in app/Language/ar/Notify.php');

        $ev = array_values(array_filter($d['timeline'], static fn (array $e) => $e['event_type'] === 'payment_rejected'));
        $this->assertCount(1, $ev);
        $this->assertSame('transfer_rejected', $ev[0]['type']);
        $this->assertSame('staff', $ev[0]['actor_type']);
        $this->assertSame('مدير الرفض', $ev[0]['actor_name']);
        $this->assertSame('amount_mismatch', $ev[0]['meta']['reason_code']);
        $this->assertStringContainsString($sentence, $ev[0]['note']);

        $rows = $this->customerNotifications($o['id']);
        $this->assertCount(1, $rows);
        $this->assertSame('payment_rejected', $rows[0]['type']);
        $this->assertStringContainsString($sentence, $rows[0]['body']);
        $this->assertStringContainsString($o['no'], $rows[0]['body']);
        $this->assertDoesNotMatchRegularExpression('/amount_mismatch|[a-z]+_[a-z]+/', $rows[0]['title'] . $rows[0]['body'], 'no raw codes in customer text');

        $out = $db->table('push_outbox')->where('notification_id', (int) $rows[0]['id'])->get()->getResultArray();
        $this->assertNotSame([], $out, 'push was queued for the customer device');
        $payload = json_decode((string) $out[0]['payload_json'], true);
        $keys = array_keys($payload['data']);
        sort($keys);
        $this->assertSame(['notification_id', 'order_number', 'type'], $keys);
        $this->assertSame('payment_rejected', $payload['data']['type']);
        $this->assertSame($o['no'], $payload['data']['order_number']);
        $this->assertSame((int) $rows[0]['id'], $payload['data']['notification_id']);
        $this->assertStringContainsString($sentence, $payload['body']);
    }

    public function testOtherUsesTheStaffText(): void
    {
        $o = $this->reviewOrder($this->custId);
        $this->reject($o, ['reason_code' => 'other', 'reason_text' => "  اسم المحوِّل لا يطابق\n اسم صاحب الطلب  "])->assertStatus(200);
        $rows = $this->customerNotifications($o['id']);
        $this->assertCount(1, $rows);
        $this->assertStringContainsString('اسم المحوِّل لا يطابق اسم صاحب الطلب', $rows[0]['body']);
        $review = \Config\Database::connect()->table('payment_proofs')->where('id', $o['proof'])->get()->getRow();
        $this->assertStringContainsString('اسم المحوِّل لا يطابق', (string) $review->review_note);
    }

    public function testEveryReasonCodeHasAnArabicSentence(): void
    {
        foreach (['unclear_receipt', 'amount_mismatch', 'wrong_account', 'duplicate_receipt'] as $code) {
            $s = lang("Notify.rejectReason.$code");
            $this->assertNotSame("Notify.rejectReason.$code", $s, $code);
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $s);
            $this->assertDoesNotMatchRegularExpression('/[a-z]/i', $s, "$code sentence has Latin text");
        }
    }

    public function testRejectOnAnExpiredLockExpiresTheOrderAndStillNotifies(): void
    {
        $o = $this->reviewOrder($this->custId, 'payment_review', 'pending', -3600);
        $res = $this->reject($o, ['reason_code' => 'wrong_account']);
        $res->assertStatus(200);
        $this->assertSame('expired', $this->json($res)['data']['status']);
        $rows = $this->customerNotifications($o['id']);
        $this->assertCount(1, $rows);
        $this->assertStringContainsString(lang('Notify.rejectReason.wrong_account'), $rows[0]['body']);
    }

    public function testRepeatRejectIsIdempotent(): void
    {
        $o = $this->reviewOrder($this->custId);
        $this->reject($o, ['reason_code' => 'unclear_receipt'])->assertStatus(200);
        $events = $this->eventCount($o['id']);
        $notes  = count($this->customerNotifications($o['id']));
        $this->assertSame(1, $notes);

        $again = $this->reject($o, ['reason_code' => 'unclear_receipt']);
        $again->assertStatus(200);
        $this->assertSame('pending_payment', $this->json($again)['data']['status']);
        $other = $this->reject($o, ['reason_code' => 'wrong_account']);
        $other->assertStatus(200);

        $this->assertSame($events, $this->eventCount($o['id']), 'no second timeline event');
        $this->assertSame($notes, count($this->customerNotifications($o['id'])), 'no second notification');
    }

    public function testRejectingAnApprovedProofIsAConflict(): void
    {
        $o = $this->reviewOrder($this->custId, 'confirmed', 'approved');
        $this->assertSame(409, $this->reject($o, ['reason_code' => 'unclear_receipt'])->response()->getStatusCode());
    }
}
