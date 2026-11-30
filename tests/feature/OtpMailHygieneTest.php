<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Libraries\RuntimeEnv;
use App\Services\MailService;
use CodeIgniter\Test\CIUnitTestCase;

/** DATA-MAP gap 4: OTP codes never in subjects; log mail driver keeps no codes in production. */
final class OtpMailHygieneTest extends CIUnitTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = WRITEPATH . 'logs/emails';
        foreach (glob($this->dir . '/email_*.log') ?: [] as $f) {
            @unlink($f);
        }
    }

    protected function tearDown(): void
    {
        RuntimeEnv::override(null);
        foreach (glob($this->dir . '/email_*.log') ?: [] as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    private function lastLog(): string
    {
        $files = glob($this->dir . '/email_*.log') ?: [];
        $this->assertNotEmpty($files, 'a log mail should exist');

        return (string) file_get_contents(end($files));
    }

    public function testLoginOtpSubjectHasNoCode(): void
    {
        (new MailService())->sendOtp('otp@wex.sd', '482913');
        $log = $this->lastLog();
        preg_match('/^Subject: (.*)$/m', $log, $m);
        $this->assertStringNotContainsString('482913', $m[1] ?? '');
        $this->assertStringContainsString('482913', $log, 'outside production the dev log keeps the code in the body');
    }

    public function testProductionLogDriverNeverWritesCodes(): void
    {
        RuntimeEnv::override('production');
        $svc = new MailService();
        $svc->sendOtp('otp@wex.sd', '482913');
        $svc->sendDeletionOtp('otp@wex.sd', '735194');
        foreach (glob($this->dir . '/email_*.log') ?: [] as $f) {
            $c = (string) file_get_contents($f);
            $this->assertStringNotContainsString('482913', $c);
            $this->assertStringNotContainsString('735194', $c);
        }
    }

    public function testDeletionOtpSubjectHasNoCode(): void
    {
        (new MailService())->sendDeletionOtp('otp@wex.sd', '735194');
        preg_match('/^Subject: (.*)$/m', $this->lastLog(), $m);
        $this->assertStringNotContainsString('735194', $m[1] ?? '');
    }
}
