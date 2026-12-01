<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Entities\User;
use App\Models\NotificationModel;
use App\Models\PushSubscriptionModel;
use App\Models\UserModel;
use App\Services\Push\FakeProvider;
use App\Services\PushService;
use App\Services\SettingService;
use App\Services\TokenService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Config\Wex;

/**
 * Round C.1 A1: a notification belongs to one user and a device token belongs to one user.
 * A customer device must never receive an admin event or open an admin route.
 *
 * @internal
 */
final class NotificationOwnershipTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private User $admin;
    private User $staff;
    private User $customer;
    private User $customer2;
    private FakeProvider $fake;
    private PushService $push;
    private TokenService $tokens;

    protected function setUp(): void
    {
        parent::setUp();
        \Tests\Support\Concerns\OpenOrders::close();

        $this->tokens    = new TokenService();
        $this->admin     = $this->user('own-admin@wex.sd', Wex::ROLE_ADMIN);
        $this->staff     = $this->user('own-staff@wex.sd', Wex::ROLE_STAFF);
        $this->customer  = $this->user('own-cust1@wex.sd', Wex::ROLE_CUSTOMER);
        $this->customer2 = $this->user('own-cust2@wex.sd', Wex::ROLE_CUSTOMER);

        (new SettingService())->set('push_enabled', '1');
        $this->db->table('push_outbox')->where('id >', 0)->delete();
        $this->db->table('push_subscriptions')->where('id >', 0)->delete();
        $this->db->table('notification_preferences')->where('id >', 0)->delete();

        $this->fake = new FakeProvider('');
        $this->push = new PushService(overrideProvider: $this->fake);
    }

    private function user(string $email, string $role): User
    {
        $m = new UserModel();
        $u = $m->where('email', $email)->first();
        if ($u) {
            return $u;
        }
        $id = $m->insert(new User(['name' => 'own ' . $role, 'email' => $email, 'role' => $role, 'is_active' => 1]));

        return $m->find($id);
    }

    private function device(?int $userId, string $token, ?string $family = null): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $row = [
            'user_id' => $userId, 'platform' => 'android', 'provider' => 'fcm',
            'endpoint_or_token' => $token, 'endpoint_hash' => PushSubscriptionModel::hashEndpoint($token),
            'is_active' => 1, 'failure_count' => 0, 'created_at' => $now, 'updated_at' => $now,
        ];
        if ($family !== null) {
            $row['session_family'] = $family;
        }
        $this->db->table('push_subscriptions')->insert($row);
    }

    /** @return list<string> tokens the fake provider was asked to deliver to */
    private function deliveredTo(): array
    {
        return array_values(array_map(static fn (array $r): string => $r['endpoint'], $this->fake->sent));
    }

    private function bearer(User $u, ?string $family = null): array
    {
        return ['Authorization' => 'Bearer ' . $this->tokens->generateAccessToken($u, $family)['access_token']];
    }

    private function subscribe(User $u, string $token, ?string $family = null)
    {
        return $this->withHeaders($this->bearer($u, $family))->withBodyFormat('json')->post('/api/v1/push/subscriptions', [
            'platform' => 'android', 'provider' => 'fcm', 'token' => $token,
        ]);
    }

    // ---- recipient selection --------------------------------------------------------------

    public function testCustomerEventReachesOnlyThatCustomersDevices(): void
    {
        $this->device((int) $this->admin->id, 'tok-admin-aaaaaaaa');
        $this->device((int) $this->customer->id, 'tok-cust1-aaaaaaaa');
        $this->device((int) $this->customer2->id, 'tok-cust2-aaaaaaaa');
        $this->device(null, 'tok-guest-aaaaaaaa');

        $this->push->sendToUser((int) $this->customer->id, ['type' => 'order_confirmed', 'title' => 't', 'body' => 'b', 'order_number' => 'WEX-1']);

        $this->assertSame(['tok-cust1-aaaaaaaa'], $this->deliveredTo());
    }

    public function testAdminEventReachesOnlyAdminAndStaffDevices(): void
    {
        $this->device((int) $this->admin->id, 'tok-admin-bbbbbbbb');
        $this->device((int) $this->staff->id, 'tok-staff-bbbbbbbb');
        $this->device((int) $this->customer->id, 'tok-cust1-bbbbbbbb');
        $this->device(null, 'tok-guest-bbbbbbbb');

        $this->push->sendToRole([Wex::ROLE_ADMIN, Wex::ROLE_STAFF], ['type' => 'admin_new_order', 'title' => 't', 'body' => 'b', 'order_number' => 'WEX-2']);

        $got = $this->deliveredTo();
        sort($got);
        $this->assertSame(['tok-admin-bbbbbbbb', 'tok-staff-bbbbbbbb'], $got);
    }

    public function testAdminOnlyTypeIsNeverDeliveredToNonAdminUserEvenWhenTargetedDirectly(): void
    {
        $this->device((int) $this->customer->id, 'tok-cust1-cccccccc');
        $before = (new NotificationModel())->where('user_id', $this->customer->id)->countAllResults();

        $r = $this->push->sendToUser((int) $this->customer->id, ['type' => 'admin_new_order', 'title' => 'طلب جديد', 'body' => 'b', 'order_number' => 'WEX-3']);

        $this->assertNull($r);
        $this->assertSame([], $this->deliveredTo());
        $this->assertSame($before, (new NotificationModel())->where('user_id', $this->customer->id)->countAllResults(), 'no in-app row either');
    }

    public function testGuestDeviceGetsNothingFromOrderOrAdminEvents(): void
    {
        $this->device(null, 'tok-guest-dddddddd');

        $this->push->sendToUser((int) $this->customer->id, ['type' => 'order_created', 'title' => 't', 'body' => 'b', 'order_number' => 'WEX-4']);
        $this->push->sendToRole([Wex::ROLE_ADMIN, Wex::ROLE_STAFF], ['type' => 'admin_receipt_uploaded', 'title' => 't', 'body' => 'b', 'order_number' => 'WEX-4']);

        $this->assertSame([], $this->deliveredTo());
    }

    public function testSwitchedAccountDeviceFollowsTheNewOwner(): void
    {
        $token = 'tok-shared-device-eeeeeeee';
        $this->subscribe($this->admin, $token)->assertStatus(201);
        $this->subscribe($this->customer, $token)->assertStatus(201);

        $rows = $this->db->table('push_subscriptions')->where('endpoint_hash', PushSubscriptionModel::hashEndpoint($token))->get()->getResultArray();
        $this->assertCount(1, $rows, 'one token, one row');
        $this->assertSame((int) $this->customer->id, (int) $rows[0]['user_id']);

        $this->push->sendToRole([Wex::ROLE_ADMIN, Wex::ROLE_STAFF], ['type' => 'admin_new_order', 'title' => 't', 'body' => 'b', 'order_number' => 'WEX-5']);
        $this->assertSame([], $this->deliveredTo(), 'the device is now the customer\'s: no admin event');

        $this->push->sendToUser((int) $this->customer->id, ['type' => 'order_confirmed', 'title' => 't', 'body' => 'b', 'order_number' => 'WEX-5']);
        $this->assertSame([$token], $this->deliveredTo());
    }

    public function testRegisteringATokenRemovesEveryOtherRowHoldingTheSameToken(): void
    {
        $token = 'tok-dup-device-ffffffff';
        // A legacy duplicate that escaped the unique hash (different hash, same token string).
        $now = gmdate('Y-m-d H:i:s');
        $this->db->table('push_subscriptions')->insert([
            'user_id' => (int) $this->admin->id, 'platform' => 'android', 'provider' => 'fcm',
            'endpoint_or_token' => $token, 'endpoint_hash' => hash('sha256', 'legacy-' . $token),
            'is_active' => 1, 'failure_count' => 0, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $this->subscribe($this->customer, $token)->assertStatus(201);

        $rows = $this->db->table('push_subscriptions')->where('endpoint_or_token', $token)->get()->getResultArray();
        $this->assertCount(1, $rows);
        $this->assertSame((int) $this->customer->id, (int) $rows[0]['user_id']);
    }

    // ---- logout / unbind ------------------------------------------------------------------

    public function testLogoutRemovesTheDeviceBoundToThatSession(): void
    {
        $family  = bin2hex(random_bytes(16));
        $refresh = $this->tokens->generateRefreshToken((int) $this->admin->id, $family);
        $this->subscribe($this->admin, 'tok-admin-gggggggg', $family)->assertStatus(201);
        $this->device((int) $this->admin->id, 'tok-admin-other-device-gggg', bin2hex(random_bytes(16)));

        $this->withBodyFormat('json')->post('/api/v1/auth/logout', ['refresh_token' => $refresh])->assertStatus(200);

        $left = array_column($this->db->table('push_subscriptions')->get()->getResultArray(), 'endpoint_or_token');
        $this->assertNotContains('tok-admin-gggggggg', $left);
        $this->assertContains('tok-admin-other-device-gggg', $left, 'another session of the same user keeps its device');

        $this->push->sendToRole([Wex::ROLE_ADMIN], ['type' => 'admin_new_order', 'title' => 't', 'body' => 'b', 'order_number' => 'WEX-6']);
        $this->assertNotContains('tok-admin-gggggggg', $this->deliveredTo());
    }

    public function testLogoutWithPushTokenInBodyRemovesThatTokenOfThatUser(): void
    {
        $refresh = $this->tokens->generateRefreshToken((int) $this->admin->id);
        $this->device((int) $this->admin->id, 'tok-admin-hhhhhhhh');
        $this->device((int) $this->customer->id, 'tok-cust1-hhhhhhhh');

        $this->withBodyFormat('json')->post('/api/v1/auth/logout', [
            'refresh_token' => $refresh,
            'push_token'    => 'tok-cust1-hhhhhhhh', // not the caller's: must survive
        ])->assertStatus(200);
        $this->assertSame(1, $this->db->table('push_subscriptions')->where('endpoint_or_token', 'tok-cust1-hhhhhhhh')->countAllResults());

        $refresh2 = $this->tokens->generateRefreshToken((int) $this->admin->id);
        $this->withBodyFormat('json')->post('/api/v1/auth/logout', ['refresh_token' => $refresh2, 'push_token' => 'tok-admin-hhhhhhhh'])->assertStatus(200);
        $this->assertSame(0, $this->db->table('push_subscriptions')->where('endpoint_or_token', 'tok-admin-hhhhhhhh')->countAllResults());
    }

    public function testLogoutAllRemovesEveryDeviceOfTheUser(): void
    {
        $this->device((int) $this->admin->id, 'tok-admin-iiiiiiii');
        $this->device((int) $this->admin->id, 'tok-admin-iiiiiiii-2');
        $this->device((int) $this->customer->id, 'tok-cust1-iiiiiiii');

        $this->withHeaders($this->bearer($this->admin))->post('/api/v1/auth/logout-all')->assertStatus(200);

        $left = array_column($this->db->table('push_subscriptions')->get()->getResultArray(), 'endpoint_or_token');
        $this->assertSame(['tok-cust1-iiiiiiii'], $left);
    }

    public function testDeviceOfARevokedSessionIsNotDeliveredEvenIfLogoutNeverArrived(): void
    {
        $family  = bin2hex(random_bytes(16));
        $refresh = $this->tokens->generateRefreshToken((int) $this->admin->id, $family);
        $this->device((int) $this->admin->id, 'tok-admin-jjjjjjjj', $family);

        $this->tokens->revokeRefreshToken($refresh); // session ended server-side (expiry, reuse detection, other-device logout)

        $this->push->sendToRole([Wex::ROLE_ADMIN], ['type' => 'admin_new_order', 'title' => 't', 'body' => 'b', 'order_number' => 'WEX-7']);
        $this->assertSame([], $this->deliveredTo());
    }

    // ---- payload ----------------------------------------------------------------------------

    public function testPushPayloadCarriesOnlyTypeOrderNumberAndNotificationId(): void
    {
        $this->device((int) $this->admin->id, 'tok-admin-kkkkkkkk');

        $this->push->sendToRole([Wex::ROLE_ADMIN], [
            'type' => 'admin_new_order', 'title' => 'طلب جديد', 'body' => 'b',
            'order_number' => 'WEX-261201-ABCDE',
            'url' => '/admin/orders/WEX-261201-ABCDE', 'tag' => 'x',
        ]);

        $this->assertCount(1, $this->fake->sent);
        $payload = $this->fake->sent[0]['payload'];
        $data    = $payload['data'];
        $keys    = array_keys($data);
        sort($keys);
        $this->assertSame(['notification_id', 'order_number', 'type'], $keys);
        $this->assertSame('admin_new_order', $data['type']);
        $this->assertSame('WEX-261201-ABCDE', $data['order_number']);
        $this->assertIsInt($data['notification_id']);

        $json = (string) json_encode($payload, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('/admin', $json, 'no route anywhere in the push');
        $this->assertStringNotContainsString('"url"', $json);
        $this->assertStringNotContainsString('"route"', $json);
    }

    // ---- read side -------------------------------------------------------------------------

    public function testNotificationListReturnsOnlyTheCallersRows(): void
    {
        $mine  = $this->push->sendToUser((int) $this->customer->id, ['type' => 'order_confirmed', 'title' => 'mine', 'body' => 'b', 'order_number' => 'WEX-8']);
        $other = $this->push->sendToUser((int) $this->customer2->id, ['type' => 'order_confirmed', 'title' => 'theirs', 'body' => 'b', 'order_number' => 'WEX-9']);
        $adm   = $this->push->sendToUser((int) $this->admin->id, ['type' => 'admin_new_order', 'title' => 'admin', 'body' => 'b', 'order_number' => 'WEX-10']);

        $res = $this->withHeaders($this->bearer($this->customer))->get('/api/v1/notifications?per_page=50');
        $res->assertStatus(200);
        $ids = array_column(json_decode($res->getJSON(), true)['data'], 'id');
        $this->assertContains($mine, $ids);
        $this->assertNotContains($other, $ids);
        $this->assertNotContains($adm, $ids);

        $this->withHeaders($this->bearer($this->customer))->patch('/api/v1/notifications/' . $adm . '/read')->assertStatus(404);
    }

    public function testAnotherCustomersOrderIs404OnEveryCustomerEndpoint(): void
    {
        $create = $this->withHeaders($this->bearer($this->customer) + ['Content-Type' => 'application/json'])
            ->withBody(json_encode(['order_type' => 'pickup', 'contact_phone' => '0912345678', 'items' => [['product_id' => 1, 'quantity' => 1]]]))
            ->post('/api/v1/orders');
        $create->assertStatus(201);
        $no = json_decode($create->getJSON(), true)['data']['order_number'];

        $h = $this->bearer($this->customer2);
        $this->withHeaders($h)->get("/api/v1/orders/{$no}")->assertStatus(404);
        $this->withHeaders($h)->post("/api/v1/orders/{$no}/cancel")->assertStatus(404);
        $this->withHeaders($h)->post("/api/v1/orders/{$no}/reorder")->assertStatus(404);
        $this->withHeaders($h)->post("/api/v1/orders/{$no}/payment-proof")->assertStatus(404);
        $this->withHeaders($h)->get("/api/v1/orders/{$no}/payment-proof/1/image")->assertStatus(404);

        $missing = $this->withHeaders($h)->get('/api/v1/orders/WEX-000000-NOPE0');
        $missing->assertStatus(404);
        $this->assertSame(
            json_decode($missing->getJSON(), true)['message'],
            json_decode($this->withHeaders($h)->get("/api/v1/orders/{$no}")->getJSON(), true)['message'],
            'an order that is not yours looks exactly like one that does not exist'
        );

        $this->withHeaders($this->bearer($this->customer))->get("/api/v1/orders/{$no}")->assertStatus(200);
    }
}
