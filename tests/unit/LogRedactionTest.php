<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Libraries\RedactingFileHandler;
use CodeIgniter\Test\CIUnitTestCase;

/** @internal */
final class LogRedactionTest extends CIUnitTestCase
{
    public function testSqlBoundValuesAndPiiAreMasked(): void
    {
        $line = "mysqli_sql_exception: Duplicate entry for INSERT INTO users (email, phone) VALUES ('amina@example.com', '0912345678') WHERE x";
        $out = RedactingFileHandler::scrub($line);
        $this->assertStringNotContainsString('amina', $out);
        $this->assertStringNotContainsString('0912345678', $out);
    }

    public function testTokensAreMasked(): void
    {
        $out = RedactingFileHandler::scrub('auth failed Bearer abc.def.ghi and eyJhbGciOi.eyJzdWIi.sig mail bob@x.org tel +249912345678');
        foreach (['abc.def.ghi', 'eyJhbGciOi', 'bob@x.org', '249912345678'] as $secret) {
            $this->assertStringNotContainsString($secret, $out);
        }
    }

    public function testOrdinaryLinesAndRequestIdsSurvive(): void
    {
        $line = '[a3f9c2d41b7e4f60a3f9c2d41b7e4f60] [500] RuntimeException in app/Services/X.php:12';
        $this->assertSame($line, RedactingFileHandler::scrub($line));
    }

    public function testConfiguredLoggerUsesTheRedactingHandler(): void
    {
        $this->assertArrayHasKey(RedactingFileHandler::class, (new \Config\Logger())->handlers);
        log_message('error', 'probe for leak@example.com');
        $file = WRITEPATH . 'logs/log-' . date('Y-m-d') . '.log';
        $this->assertFileExists($file);
        $this->assertStringNotContainsString('leak@example.com', (string) file_get_contents($file));
    }
}
