<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Deliberately not queued: a queued copy would store the activation link in the database. */
class AdminActivation extends Mailable
{
    public function __construct(
        public string $activationUrl,
        public string $expiresAt,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Activate your administrator account');
    }

    public function content(): Content
    {
        return new Content(view: 'emails.admin-activation');
    }
}
