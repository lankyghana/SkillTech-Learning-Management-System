<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * MAIL_TIMEOUT bounds how long sending waits on the SMTP server. Mail is sent inside the request
 * (QUEUE_CONNECTION=sync), so a short limit keeps a slow mail server from holding connections.
 */
class MailTimeoutConfigTest extends TestCase
{
    protected function tearDown(): void
    {
        $this->setEnv(null);
        parent::tearDown();
    }

    private function setEnv(?string $value): void
    {
        if ($value === null) {
            putenv('MAIL_TIMEOUT');
            unset($_ENV['MAIL_TIMEOUT'], $_SERVER['MAIL_TIMEOUT']);

            return;
        }

        putenv("MAIL_TIMEOUT={$value}");
        $_ENV['MAIL_TIMEOUT'] = $_SERVER['MAIL_TIMEOUT'] = $value;
    }

    private function configuredTimeout(?string $env): mixed
    {
        $this->setEnv($env);

        return (require config_path('mail.php'))['mailers']['smtp']['timeout'];
    }

    public function test_the_timeout_comes_from_the_environment_only_when_it_is_a_number(): void
    {
        $this->assertNull($this->configuredTimeout(null), 'Unset keeps the socket default.');
        $this->assertSame(10.0, $this->configuredTimeout('10'));
        $this->assertSame(2.5, $this->configuredTimeout('2.5'));
        $this->assertNull($this->configuredTimeout(''), 'Empty must not break sending.');
        $this->assertNull($this->configuredTimeout('ten'), 'Not a number must not break sending.');
    }

    public function test_the_smtp_transport_uses_the_configured_timeout(): void
    {
        config([
            'mail.mailers.smtp.host' => '127.0.0.1',
            'mail.mailers.smtp.port' => 2525,
            'mail.mailers.smtp.timeout' => 7.0,
        ]);

        $stream = Mail::mailer('smtp')->getSymfonyTransport()->getStream();

        $this->assertSame(7.0, $stream->getTimeout());
    }
}
