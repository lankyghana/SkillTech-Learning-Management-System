<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Deliberately not queued: a queued copy would store the verification link in the database. */
class VerifyEmailAddress extends Mailable
{
    public function __construct(
        public string $verificationUrl,
        public string $expiresAt,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Verify your email address');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.verify-email');
    }
}
