<?php

declare(strict_types=1);

namespace App\Commands;

use App\Libraries\Mailer;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Sends one test email through App\Libraries\Mailer using the active MAIL_TRANSPORT (resend_api or smtp).
 * Usage: php spark mail:test <recipient-email>
 */
final class MailTest extends BaseCommand
{
    protected $group       = 'Emails';
    protected $name        = 'mail:test';
    protected $description = 'Sends a test email through the active mail transport (MAIL_TRANSPORT).';
    protected $usage       = 'mail:test <recipient-email>';
    protected $arguments   = ['recipient-email' => 'The address that receives the test message.'];

    public function run(array $params)
    {
        $to = trim((string) ($params[0] ?? ''));
        if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            CLI::error('Usage: php spark mail:test <recipient-email>');

            return EXIT_USER_INPUT;
        }

        $transport = Mailer::transport();
        $from      = Mailer::from();
        if ($transport === 'resend_api') {
            CLI::write('Transport: Resend HTTP API (' . Mailer::RESEND_URL . ') | From: ' . ($from ?: '(MAIL_FROM not set)'), 'yellow');
            if (trim((string) env('RESEND_API_KEY', '')) === '' || str_contains((string) env('RESEND_API_KEY', ''), 'RESEND_API_KEY_HERE')) {
                CLI::error('RESEND_API_KEY is empty or still the placeholder. Put the Resend API key in .env.');

                return EXIT_ERROR;
            }
        } else {
            $config = config('Email');
            CLI::write(sprintf('Transport: SMTP %s:%d (%s) | From: %s', $config->SMTPHost, $config->SMTPPort, $config->SMTPCrypto, $from ?: '(MAIL_FROM not set)'), 'yellow');
            if ($config->protocol === 'smtp' && ($config->SMTPPass === '' || str_contains($config->SMTPPass, 'RESEND_API_KEY_HERE'))) {
                CLI::error('email.SMTPPass is empty or still the placeholder.');

                return EXIT_ERROR;
            }
        }

        $html = view('emails/layout', [
            'content' => '<p>This is a test message from the WEX API mail setup.</p>',
        ]);
        $ok = Mailer::send($to, 'WEX mail test', $html, null, 'This is a test message from the WEX API mail setup.');

        if ($ok) {
            CLI::write('Sent. Check the inbox of ' . $to . '.', 'green');

            return EXIT_SUCCESS;
        }

        CLI::error('Send failed: ' . Mailer::lastError());

        return EXIT_ERROR;
    }
}
