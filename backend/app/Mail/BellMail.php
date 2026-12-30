<?php

namespace App\Mail;

use App\Services\BellEmails;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/**
 * A bell sent by email (App\Services\BellEmails, decisions.md 2026-12-30): the bell's text, a link to the page, why the
 * person gets it and a one-click link that stops this kind of email (also as List-Unsubscribe headers, RFC 8058, for the
 * mail apps' own button). Never a message's text. Texts in lang/<locale>/mails.php (bells) and bells.php.
 */
class BellMail extends Mailable
{
    public function __construct(public string $text, public string $link, public string $kind, public string $unsubscribe) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: BellEmails::subject($this->text));
    }

    public function headers(): Headers
    {
        return new Headers(text: [
            'List-Unsubscribe' => '<'.$this->unsubscribe.'>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ]);
    }

    public function content(): Content
    {
        return new Content(view: 'mail.bell', text: 'mail.bell-text', with: ['settings' => route('emails.edit')]);
    }
}
