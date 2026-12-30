<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Sent to an account's OLD address when Settings › Profile changes it (App\Services\OldAddressNotice, decisions.md
 * 2026-12-30): the new address masked (never in full), the day, and what to do if it was not the member (contact the
 * team; a password reset would go to the new address; change the password if still signed in). Texts in lang/<locale>/mails.php (email_changed).
 */
class EmailChangedMail extends Mailable
{
    public function __construct(public string $masked, public string $date, public string $contact, public string $password) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('mails.email_changed.subject'));
    }

    public function content(): Content
    {
        return new Content(view: 'mail.email-changed', text: 'mail.email-changed-text');
    }
}
