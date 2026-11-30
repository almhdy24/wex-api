<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Models\UserModel;
use App\Services\EmailControlService;
use App\Services\MailService;
use App\Services\SettingService;
use App\Services\TokenService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;

/** @internal */
final class EmailControlsTest extends CIUnitTestCase
{
    use DatabaseTestTrait;
    use FeatureTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private const PAYLOAD = ['order_number' => 'WEX-T-1', 'user_name' => 'x', 'total_sdg' => 1000, 'delivery_type' => 'pickup'];

    private int $now;

    protected function setUp(): void
    {
        parent::setUp();
        $db = \Config\Database::connect();
        $db->table('email_outbox')->emptyTable();
        $db->table('email_usage')->emptyTable();
        $db->table('settings')->whereIn('key', ['email_enabled', 'email_templates_enabled', 'email_daily_limit', 'email_hourly_limit'])->delete();
        $this->now = self::ts('2026-11-30 10:00:00');
    }

    private function ctl(): EmailControlService
    {
        return new EmailControlService(null, null, fn (): int => $this->now);
    }

    /** @return object{sends:int} */
    private function mail(): MailService
    {
        return new class (null, $this->ctl()) extends MailService {
            public int $sends = 0;

            public function send(string $to, string $subject, string $htmlBody, ?string $altText = null): bool
            {
                $this->sends++;

                return true;
            }
        };
    }

    private function rowStatus(string $id): string
    {
        return (string) \Config\Database::connect()->table('email_outbox')->where('id', $id)->get()->getRow()->status;
    }

    public function testDefaultsOnlyApprovedRejectedPickupAndDeletionNotices(): void
    {
        $t = $this->ctl()->templates();
        foreach (['payment_approved', 'payment_rejected', 'ready_for_pickup', 'account_deletion_requested', 'account_deletion_cancelled'] as $k) {
            $this->assertTrue($t[$k], $k);
        }
        foreach (['order_created', 'out_for_delivery', 'payment_received', 'order_completed', 'order_expired', 'lock_warning', 'payment_accounts_changed'] as $k) {
            $this->assertFalse($t[$k], $k);
        }
        $this->assertArrayNotHasKey('otp', $t);
    }

    public function testDisabledTemplateIsSkippedAtEnqueueAndNeverSent(): void
    {
        $m  = $this->mail();
        $id = $m->enqueue(null, 'a@example.com', 's', 'order_created', self::PAYLOAD);
        $this->assertSame('skipped_disabled', $this->rowStatus((string) $id));
        $r = $m->processOutbox(10);
        $this->assertSame(0, $m->sends);
        $this->assertSame(0, $r['sent']);
    }

    public function testPerTemplateToggle(): void
    {
        (new SettingService())->set('email_templates_enabled', json_encode(['order_expired' => true, 'payment_approved' => false]));
        $m = $this->mail();
        $a = $m->enqueue(null, 'a@example.com', 's', 'order_expired', self::PAYLOAD);
        $b = $m->enqueue(null, 'a@example.com', 's', 'payment_approved', self::PAYLOAD);
        $this->assertSame('pending', $this->rowStatus((string) $a));
        $this->assertSame('skipped_disabled', $this->rowStatus((string) $b));
        $m->processOutbox(10);
        $this->assertSame(1, $m->sends);
        $this->assertSame('sent', $this->rowStatus((string) $a));
    }

    public function testMasterOffSkipsEverythingButCodeMails(): void
    {
        (new SettingService())->set('email_enabled', '0');
        $m  = $this->mail();
        $id = $m->enqueue(null, 'a@example.com', 's', 'payment_approved', self::PAYLOAD);
        $this->assertSame('skipped_disabled', $this->rowStatus((string) $id));
        $m->sendOtp('a@example.com', '123456');
        $m->sendDeletionOtp('a@example.com', '654321');
        $this->assertSame(2, $m->sends);
    }

    public function testToggleOffAfterEnqueueSkipsAtFlush(): void
    {
        $m  = $this->mail();
        $id = $m->enqueue(null, 'a@example.com', 's', 'payment_approved', self::PAYLOAD);
        (new SettingService())->set('email_enabled', '0');
        $m->processOutbox(10);
        $this->assertSame('skipped_disabled', $this->rowStatus((string) $id));
        $this->assertSame(0, $m->sends);
    }

    public function testQuotaSkipIsFinalAndNotRetried(): void
    {
        $s = new SettingService();
        $s->set('email_daily_limit', '10');
        $s->set('email_hourly_limit', '8');   // other cap per hour = 8 - 4 reserve = 4; per day = 10 - 10 (reserve min(10,20)) = 0
        $m   = $this->mail();
        $id  = $m->enqueue(null, 'a@example.com', 's', 'payment_approved', self::PAYLOAD);
        $m->processOutbox(10);
        $this->assertSame('skipped_quota', $this->rowStatus((string) $id));
        $this->assertSame(0, $m->sends);
        $r = $m->processOutbox(10); // not picked up again
        $this->assertSame(0, $r['skipped']);
    }

    public function testHourlyCapStopsBurstAndLeavesOtpReserve(): void
    {
        // defaults 40/day, 8/hour, reserve 4/hour => 4 non-code mails per hour
        $m   = $this->mail();
        $ids = [];
        for ($i = 0; $i < 6; $i++) {
            $ids[] = $m->enqueue(null, "u$i@example.com", 's', 'payment_approved', self::PAYLOAD);
        }
        $r = $m->processOutbox(20);
        $this->assertSame(4, $r['sent']);
        $this->assertSame(2, $r['skipped']);
        $this->assertSame('skipped_quota', $this->rowStatus((string) $ids[5]));
        $this->assertSame(0, $this->ctl()->remainingNonCode());
    }

    public function testOtpAlwaysPassesWhenQuotaExhausted(): void
    {
        $m = $this->mail();
        for ($i = 0; $i < 6; $i++) {
            $m->enqueue(null, "u$i@example.com", 's', 'payment_approved', self::PAYLOAD);
        }
        $m->processOutbox(20);
        $this->assertFalse($this->ctl()->quotaAllows());
        for ($i = 0; $i < 10; $i++) { // more than the reserve: still sent
            $this->assertTrue($m->sendOtp('o@example.com', '111111'));
        }
        $this->assertSame(4 + 10, $m->sends);
        $this->assertSame(10, $this->ctl()->counts()['hour']['otp']);
    }

    public function testOtpUseAboveReserveShrinksNonCodeRoom(): void
    {
        $m = $this->mail();
        for ($i = 0; $i < 6; $i++) {
            $m->sendOtp('o@example.com', '111111'); // 6 > hourly reserve 4
        }
        $this->assertSame(2, $this->ctl()->remainingNonCode()); // 8 - 6
    }

    public function testRolloverUtcHourAndDay(): void
    {
        $m = $this->mail();
        for ($i = 0; $i < 4; $i++) {
            $m->enqueue(null, "u$i@example.com", 's', 'payment_approved', self::PAYLOAD);
        }
        $m->processOutbox(20);
        $this->assertFalse($this->ctl()->quotaAllows());

        $this->now = self::ts('2026-11-30 10:59:59');
        $this->assertFalse($this->ctl()->quotaAllows());
        $this->now = self::ts('2026-11-30 11:00:00'); // next UTC hour: hourly counter is fresh
        $this->assertTrue($this->ctl()->quotaAllows());
        $this->assertSame(4, $this->ctl()->counts()['day']['other']);

        // day cap: 40 - 20 reserve = 20 non-code per day
        $db = \Config\Database::connect();
        $db->table('email_usage')->where('period_type', 'day')->update(['sent' => 20]);
        $this->assertFalse($this->ctl()->quotaAllows());
        $this->now = self::ts('2026-12-01 00:00:00');
        $this->assertTrue($this->ctl()->quotaAllows());
        $this->assertSame(0, $this->ctl()->counts()['day']['other']);
    }

    public function testFailedSendDoesNotConsumeQuota(): void
    {
        $m = new class (null, $this->ctl()) extends MailService {
            public function send(string $to, string $subject, string $htmlBody, ?string $altText = null): bool
            {
                return false;
            }
        };
        $m->enqueue(null, 'a@example.com', 's', 'payment_approved', self::PAYLOAD);
        $m->processOutbox(10);
        $this->assertSame(0, $this->ctl()->counts()['day']['other']);
    }

    // ---- settings validation, endpoints, authz ----

    private function token(string $role): string
    {
        $users = new UserModel();
        $email = "email_$role@example.com";
        $u = $users->where('email', $email)->first();
        if (!$u) {
            $users->insert(new \App\Entities\User(['name' => 'Tester', 'email' => $email, 'role' => $role, 'is_active' => true]));
            $u = $users->where('email', $email)->first();
        }

        return (new TokenService())->generateAccessToken($u)['access_token'];
    }

    private function asRole(string $role): self
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->token($role)]);
    }

    public function testSettingsValidationAndAudit(): void
    {
        $r = $this->withBody(json_encode(['email_templates_enabled' => ['otp' => false]]))
            ->withHeaders(['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $this->token('admin')])->call('patch', 'api/v1/admin/settings');
        $r->assertStatus(422);
        $this->assertArrayHasKey('email_templates_enabled', json_decode($r->getJSON(), true)['error']['fields']);

        $r = $this->withHeaders(['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $this->token('admin')])
            ->withBody(json_encode(['email_daily_limit' => 5, 'email_hourly_limit' => 9]))->call('patch', 'api/v1/admin/settings');
        $r->assertStatus(422);

        $r = $this->withHeaders(['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $this->token('admin')])
            ->withBody(json_encode(['email_enabled' => true, 'email_daily_limit' => 30, 'email_templates_enabled' => ['order_created' => true]]))
            ->call('patch', 'api/v1/admin/settings');
        $r->assertStatus(200);
        $data = json_decode($r->getJSON(), true)['data'];
        $this->assertTrue($data['email_templates_enabled']['order_created']);
        $this->assertTrue($data['email_templates_enabled']['payment_approved']); // merged, not replaced
        $this->assertSame(30, $data['email_daily_limit']);
        $this->assertGreaterThan(0, \Config\Database::connect()->table('audit_logs')->where('action', 'update_settings')->countAllResults());
    }

    public function testStatusEndpointShapeAndAuthz(): void
    {
        $this->get('api/v1/admin/email/status')->assertStatus(401);
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->token('customer')])->get('api/v1/admin/email/status')->assertStatus(403);

        $m = $this->mail();
        $m->enqueue(null, 'a@example.com', 's', 'order_created', self::PAYLOAD); // skipped_disabled
        $m->enqueue(null, 'a@example.com', 's', 'payment_approved', self::PAYLOAD);
        $m->processOutbox(10);
        $r = $this->withHeaders(['Authorization' => 'Bearer ' . $this->token('admin')])->get('api/v1/admin/email/status');
        $r->assertStatus(200);
        $d = json_decode($r->getJSON(), true)['data'];
        $this->assertSame(40, $d['today']['limit']);
        $this->assertSame(8, $d['hour']['limit']);
        $this->assertSame(1, $d['skipped']['disabled']);
        $this->assertSame(0, $d['queue_depth']);
        $this->assertArrayHasKey('last_error', $d);
    }

    public function testTestMailIsRateLimitedToThreePerHourAndGoesToAdmin(): void
    {
        $svc  = new \App\Services\EmailAdminService($this->ctl(), null, $this->mail());
        $user = (new UserModel())->where('email', 'email_admin@example.com')->first()
            ?? (function () {
                $this->token('admin');

                return (new UserModel())->where('email', 'email_admin@example.com')->first();
            })();
        for ($i = 0; $i < 3; $i++) {
            $this->assertTrue($svc->sendTest($user)['sent']);
        }
        $this->expectException(\App\Exceptions\TooManyRequestsException::class);
        $svc->sendTest($user);
    }

    public function testTestEndpointRequiresAdmin(): void
    {
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->token('staff')])->post('api/v1/admin/email/test')->assertStatus(403);
    }

    public function testRetentionDropsOldSkippedRows(): void
    {
        $db = \Config\Database::connect();
        $old = gmdate('Y-m-d H:i:s', time() - 40 * 86400);
        foreach (['skipped_disabled', 'skipped_quota', 'pending'] as $st) {
            $db->table('email_outbox')->insert(['to_email' => 'x@example.com', 'subject' => 's', 'template' => 'order_created', 'status' => $st, 'created_at' => $old]);
        }
        (new \App\Services\RetentionService())->sweep();
        $this->assertSame(1, $db->table('email_outbox')->countAllResults());
    }

    private static function ts(string $s): int
    {
        return (int) strtotime($s . ' UTC');
    }
}
