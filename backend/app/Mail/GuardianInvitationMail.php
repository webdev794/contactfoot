<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Guardian link by email (part 3a, Q21, B99): sent to the address a child named as their parent or guardian, with the
 * link that lets the account holding that address answer the request (GuardianInvitation::sendEmail). The child's name
 * only when it passes the contact checker (GuardianInvitation::shownName), never any other data about the child.
 * Texts in lang/<locale>/mails.php (the release ships backend/ only, so not in the shared locale files).
 */
class GuardianInvitationMail extends Mailable
{
    public function __construct(public ?string $childName, public string $link, public string $until) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->childName === null
            ? __('mails.guardian.subject_unnamed')
            : __('mails.guardian.subject', ['name' => $this->childName]));
    }

    public function content(): Content
    {
        return new Content(view: 'mail.guardian-invitation', text: 'mail.guardian-invitation-text');
    }
}
