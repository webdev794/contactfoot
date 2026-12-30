<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Email check (Q21, App\Models\EmailCheck): the link that confirms an account's new address. Nothing else about the
 * account. Texts in lang/<locale>/mails.php (the release ships backend/ only).
 */
class EmailCheckMail extends Mailable
{
    public function __construct(public string $link, public string $until) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('mails.email_check.subject'));
    }

    public function content(): Content
    {
        return new Content(view: 'mail.email-check', text: 'mail.email-check-text');
    }
}
