<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Administration › Settings (part 3a): "Send a test email" to the admin's own address (texts in lang/<locale>/mails.php). */
class MailSettingsTestMail extends Mailable
{
    public function envelope(): Envelope
    {
        return new Envelope(subject: __('mails.test.subject'));
    }

    public function content(): Content
    {
        return new Content(view: 'mail.settings-test', text: 'mail.settings-test-text');
    }
}
