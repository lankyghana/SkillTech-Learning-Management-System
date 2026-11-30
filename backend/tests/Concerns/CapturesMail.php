<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

/** Replaces email delivery with an in-memory transport, so real messages can be inspected. */
trait CapturesMail
{
    /** @var list<string> HTML bodies handed to the transport */
    protected array $mailBodies = [];

    protected function useCapturingTransport(bool $fail = false): void
    {
        config([
            'mail.default' => 'capture',
            'mail.mailers.capture' => ['transport' => 'capture'],
            'mail.from.address' => 'no-reply@example.test',
            'app.frontend_url' => 'https://app.example.test',
        ]);

        Mail::swap(new \Illuminate\Mail\MailManager($this->app));
        $this->app->instance('mail.manager', Mail::getFacadeRoot());
        $this->app->forgetInstance('mailer');

        $capture = function (string $body) use ($fail): void {
            $this->mailBodies[] = $body;

            if ($fail) {
                // A server reply that repeats the message, as a careless one might.
                throw new RuntimeException("550 rejected: {$body}");
            }
        };

        Mail::extend('capture', fn () => new class($capture) extends AbstractTransport
        {
            public function __construct(private \Closure $capture)
            {
                parent::__construct();
            }

            protected function doSend(SentMessage $message): void
            {
                ($this->capture)((string) $message->getOriginalMessage()->getHtmlBody());
            }

            public function __toString(): string
            {
                return 'capture://';
            }
        });
    }

    /** The values after "#" in the link of the last captured message. */
    protected function capturedLinkValues(): array
    {
        $this->assertNotEmpty($this->mailBodies);
        preg_match('~href="(https://app\.example\.test/[^"#]+#[^"]+)"~', end($this->mailBodies), $match);
        $this->assertNotEmpty($match, 'The message holds no link to the frontend.');
        parse_str((string) parse_url(html_entity_decode($match[1]), PHP_URL_FRAGMENT), $values);

        return $values;
    }
}
