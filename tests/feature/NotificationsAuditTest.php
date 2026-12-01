<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Entities\User;
use App\Models\PushSubscriptionModel;
use App\Models\UserModel;
use App\Services\NotificationAuditService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\StreamFilterTrait;
use Config\Wex;

/**
 * Round C.1 A1: `php spark notifications:audit` is read-only and lists admin-only notifications/devices owned by
 * non-staff users (ids and counts only).
 *
 * @internal
 */
final class NotificationsAuditTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use StreamFilterTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private int $adminId;
    private int $custId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->table('push_outbox')->where('id >', 0)->delete();
        $this->db->table('push_subscriptions')->where('id >', 0)->delete();
        $this->db->table('notifications')->where('id >', 0)->delete();
        $this->adminId = $this->user('audit-admin@wex.sd', Wex::ROLE_ADMIN);
        $this->custId  = $this->user('audit-cust@wex.sd', Wex::ROLE_CUSTOMER);
    }

    private function user(string $email, string $role): int
    {
        $m = new UserModel();
        $u = $m->where('email', $email)->first();

        return $u ? (int) $u->id : (int) $m->insert(new User(['name' => 'audit ' . $role, 'email' => $email, 'role' => $role, 'is_active' => 1]));
    }

    private function notification(int $userId, string $type): int
    {
        $this->db->table('notifications')->insert([
            'user_id' => $userId, 'type' => $type, 'title' => 'SECRET-TITLE', 'body' => 'SECRET-BODY',
            'channel_flags' => 'in_app,push', 'created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    private function device(?int $userId, string $token): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $this->db->table('push_subscriptions')->insert([
            'user_id' => $userId, 'platform' => 'android', 'provider' => 'fcm', 'endpoint_or_token' => $token,
            'endpoint_hash' => PushSubscriptionModel::hashEndpoint($token), 'is_active' => 1, 'failure_count' => 0,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return (int) $this->db->insertID();
    }

    private function outbox(int $notificationId, int $subscriptionId): int
    {
        $this->db->table('push_outbox')->insert([
            'notification_id' => $notificationId, 'subscription_id' => $subscriptionId, 'status' => 'sent',
            'attempts' => 1, 'payload_json' => '{}', 'created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        return (int) $this->db->insertID();
    }

    public function testCleanDataReportsNoLeaks(): void
    {
        $n = $this->notification($this->adminId, 'admin_new_order');
        $this->outbox($n, $this->device($this->adminId, 'audit-tok-admin-0001'));
        $this->notification($this->custId, 'order_confirmed');

        $r = (new NotificationAuditService())->run();
        $this->assertSame(0, $r['leaks']);
        $this->assertSame([], $r['notifications']['ids']);
        $this->assertSame([], $r['deliveries']['outbox_ids']);
    }

    public function testSeededLeakIsListedByIdAndNothingIsWritten(): void
    {
        $leakNotif = $this->notification($this->custId, 'admin_new_order');
        $okNotif   = $this->notification($this->adminId, 'admin_new_order');
        $custDev   = $this->device($this->custId, 'audit-tok-cust-0002');
        $guestDev  = $this->device(null, 'audit-tok-guest-0003');
        $leakOut1  = $this->outbox($leakNotif, $custDev);
        $leakOut2  = $this->outbox($okNotif, $guestDev);
        $this->outbox($okNotif, $this->device($this->adminId, 'audit-tok-admin-0004'));

        $counts = fn (): array => [
            $this->db->table('notifications')->countAllResults(),
            $this->db->table('push_outbox')->countAllResults(),
            $this->db->table('push_subscriptions')->countAllResults(),
        ];
        $before = $counts();

        $r = (new NotificationAuditService())->run();

        $this->assertSame([$leakNotif], $r['notifications']['ids']);
        $this->assertSame([$leakOut1, $leakOut2], $r['deliveries']['outbox_ids']);
        $this->assertEqualsCanonicalizing([$custDev, $guestDev], $r['deliveries']['subscription_ids']);
        $this->assertSame([$this->custId], $r['deliveries']['user_ids']);
        $this->assertSame(3, $r['leaks']);
        $this->assertSame($before, $counts(), 'read-only: no row added or removed');
    }

    public function testSparkCommandPrintsIdsOnlyAndFailsWhenLeaking(): void
    {
        $leak = $this->notification($this->custId, 'admin_receipt_uploaded');
        $dev  = $this->device($this->custId, 'audit-tok-cust-0005');
        $out  = $this->outbox($leak, $dev);

        command('notifications:audit');
        $text = $this->getStreamFilterBuffer();

        $this->assertStringContainsString("notification ids: {$leak}", $text);
        $this->assertStringContainsString("outbox ids: {$out}", $text);
        $this->assertStringContainsString("subscription (device) ids: {$dev}", $text);
        $this->assertStringContainsString('LEAKS FOUND', $text);
        $this->assertStringNotContainsString('SECRET', $text, 'no titles or bodies');
        $this->assertStringNotContainsString('audit-tok', $text, 'no device tokens');
        $this->assertStringNotContainsString('audit-cust@wex.sd', $text, 'no emails');
    }
}
