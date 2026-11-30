<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Database\Seeds\DatabaseSeeder;
use App\Services\MailService;
use App\Services\RetentionService;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\DatabaseTestTrait;

/** SEC-07 / SEC-08. @internal */
final class RetentionTest extends CIUnitTestCase
{
    use DatabaseTestTrait;

    protected $namespace   = 'App';
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $seed        = DatabaseSeeder::class;

    private function ago(int $days): string
    {
        return gmdate('Y-m-d H:i:s', time() - $days * 86400);
    }

    public function testSweepRemovesOldRowsAndKeepsRecentOnes(): void
    {
        $db = \Config\Database::connect();
        $uid = (int) $db->table('users')->get()->getRow()->id;
        $db->table('otp_codes')->insert(['email' => 'ret_old@x.test', 'code_hash' => 'h', 'expires_at' => $this->ago(5), 'created_at' => $this->ago(5)]);
        $db->table('otp_codes')->insert(['email' => 'ret_new@x.test', 'code_hash' => 'h', 'expires_at' => $this->ago(0), 'created_at' => $this->ago(0)]);
        $db->table('refresh_tokens')->insert(['user_id' => $uid, 'family_id' => 'ret1', 'token_hash' => hash('sha256', 'ret-old'), 'expires_at' => $this->ago(40), 'created_at' => $this->ago(70)]);
        $db->table('refresh_tokens')->insert(['user_id' => $uid, 'family_id' => 'ret2', 'token_hash' => hash('sha256', 'ret-new'), 'expires_at' => $this->ago(-10), 'created_at' => $this->ago(1)]);
        $db->table('email_outbox')->insert(['to_email' => 'ret@x.test', 'subject' => 's', 'template' => 't', 'payload' => '{}', 'status' => 'sent', 'created_at' => $this->ago(40)]);
        $db->table('email_outbox')->insert(['to_email' => 'ret2@x.test', 'subject' => 's', 'template' => 't', 'payload' => '{}', 'status' => 'pending', 'created_at' => $this->ago(40)]);
        $db->table('audit_logs')->insert(['user_id' => null, 'action' => 'ret_probe', 'entity' => 'x', 'entity_id' => 1, 'details' => '{}', 'ip' => '10.1.1.1', 'created_at' => $this->ago(100)]);

        $r = (new RetentionService())->sweep();

        $this->assertGreaterThanOrEqual(1, $r['otp_codes']);
        $this->assertSame(0, $db->table('otp_codes')->where('email', 'ret_old@x.test')->countAllResults());
        $this->assertSame(1, $db->table('otp_codes')->where('email', 'ret_new@x.test')->countAllResults());
        $this->assertSame(0, $db->table('refresh_tokens')->where('family_id', 'ret1')->countAllResults());
        $this->assertSame(1, $db->table('refresh_tokens')->where('family_id', 'ret2')->countAllResults());
        $this->assertSame(0, $db->table('email_outbox')->where('to_email', 'ret@x.test')->countAllResults());
        $this->assertSame(1, $db->table('email_outbox')->where('to_email', 'ret2@x.test')->countAllResults(), 'pending mail is never swept');
        $this->assertNull($db->table('audit_logs')->where('action', 'ret_probe')->get()->getRow()->ip);

        $db->table('otp_codes')->whereIn('email', ['ret_new@x.test'])->delete();
        $db->table('refresh_tokens')->where('family_id', 'ret2')->delete();
        $db->table('email_outbox')->where('to_email', 'ret2@x.test')->delete();
        $db->table('audit_logs')->where('action', 'ret_probe')->delete();
    }

    public function testOldMailLogFilesArePurgedAndNewOnesAre0600(): void
    {
        $dir = WRITEPATH . 'logs/emails';
        @mkdir($dir, 0700, true);
        $old = $dir . '/email_19990101_000000_aaaaaa.log';
        file_put_contents($old, 'x');
        touch($old, time() - 30 * 86400);
        $this->assertGreaterThanOrEqual(1, MailService::purgeLogFiles(7 * 86400));
        $this->assertFileDoesNotExist($old);

        $this->assertTrue((new MailService())->send('mode@x.test', 's', '<p>hi</p>'));
        $files = glob($dir . '/email_*.log') ?: [];
        $newest = end($files);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($newest)), -4));
        @unlink($newest);
    }

    public function testLogDriverIsRefusedInProduction(): void
    {
        putenv('CI_ENVIRONMENT=production');
        try {
            $before = count(glob(WRITEPATH . 'logs/emails/email_*.log') ?: []);
            $this->assertFalse((new MailService())->send('prod@x.test', 's', '<p>hi</p>'));
            $this->assertSame($before, count(glob(WRITEPATH . 'logs/emails/email_*.log') ?: []), 'nothing written to disk');
        } finally {
            putenv('CI_ENVIRONMENT');
        }
    }

    /** HOSTING-LIMITS rule 4: app logs 14 days, cache purge keeps index.html. */
    public function testAppLogsAndCacheAreTrimmed(): void
    {
        $oldLog = WRITEPATH . 'logs/log-1999-01-01.log';
        file_put_contents($oldLog, 'x');
        touch($oldLog, time() - 20 * 86400);
        $newLog = WRITEPATH . 'logs/log-2999-01-01.log';
        file_put_contents($newLog, 'x');
        $cacheOld = WRITEPATH . 'cache/zz_retention_probe';
        file_put_contents($cacheOld, 'x');
        touch($cacheOld, time() - 5 * 3600);
        $svc = new RetentionService();
        $r = $svc->sweep();
        $this->assertGreaterThanOrEqual(1, $r['log_files']);
        $this->assertFileDoesNotExist($oldLog);
        $this->assertFileExists($newLog);
        @unlink($newLog);
        $this->assertGreaterThanOrEqual(1, $svc->purgeCache());
        $this->assertFileDoesNotExist($cacheOld);
        $this->assertFileExists(WRITEPATH . 'cache/index.html');
    }

    public function testSweepIsBoundedPerTick(): void
    {
        $db = \Config\Database::connect();
        for ($i = 0; $i < 7; $i++) {
            $db->table('otp_codes')->insert(['email' => "bound$i@x.test", 'code_hash' => 'h', 'expires_at' => $this->ago(9), 'created_at' => $this->ago(9)]);
        }
        $r = (new RetentionService())->sweep(3);
        $this->assertSame(3, $r['otp_codes'], 'one tick deletes at most the chunk');
        (new RetentionService())->sweep(500);
        $this->assertSame(0, $db->table('otp_codes')->like('email', 'bound', 'after')->countAllResults());
    }
}
