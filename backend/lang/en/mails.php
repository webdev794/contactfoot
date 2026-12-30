<?php

// Emails sent by the site (part 3a, Q21): the release ships backend/ only, so these texts live here, not in the shared
// locale files. Written by hand (not checked by native speakers yet).
return [
    'footer' => 'You receive this email from Contactfoot, the football marketplace with verified clubs. Contactfoot never asks for money to join a club or a trial.',
    'test' => [
        'subject' => 'Contactfoot test email',
        'body' => 'This is a test email sent from the Administration page: Contactfoot can send emails with these settings.',
    ],
    'guardian' => [
        'subject' => ':name asks you to be their parent or guardian on Contactfoot',
        'subject_unnamed' => 'A young player asks you to be their parent or guardian on Contactfoot',
        'intro' => ':name, a player under 18, named this email address as their parent or legal guardian on Contactfoot.',
        'intro_unnamed' => 'A player under 18 named this email address as their parent or legal guardian on Contactfoot.',
        'how' => 'If you are their parent or legal guardian and 18 or over, open the link below and sign in, or create a free account, with this email address. Then accept or decline the request on My passport.',
        'button' => 'Answer the request',
        'expires' => 'The link works until :date.',
        'not_you' => 'If you are not this player\'s parent or guardian, ignore this email: nothing happens without you.',
    ],
    // Email check (Q21, decisions.md 2026-12-30): the link that confirms a new account's or a changed address.
    'email_check' => [
        'subject' => 'Confirm your email address on Contactfoot',
        'intro' => 'Open the link below to confirm that this email address belongs to your Contactfoot account.',
        'button' => 'Confirm my email address',
        'expires' => 'The link works until :date.',
        'not_you' => 'If you did not create a Contactfoot account or change your email address, ignore this email: nothing happens without you.',
    ],
    // Bell emails (decisions.md 2026-12-30): the important bells also sent by email (App\Services\BellEmails, BellMail).
    'bells' => [
        'generic_update' => 'You have a new notification on Contactfoot.',
        'generic_message' => 'You have a new message on Contactfoot.',
        'open' => 'Open on Contactfoot',
        'open_message' => 'Read and answer on Contactfoot',
        'message_safety' => 'For your safety, the message itself is not in this email: read it on Contactfoot.',
        'why_updates' => 'You get this email because "Important updates" is on in Settings › Emails.',
        'why_messages' => 'You get this email because "New messages" is on in Settings › Emails (at most one email per conversation every :hours hours).',
        'stop_updates' => 'Stop emails about important updates',
        'stop_messages' => 'Stop emails about new messages',
        'settings' => 'Change my email choices',
    ],
    // Email change (decisions.md 2026-12-30): told to the OLD address (App\Services\OldAddressNotice, EmailChangedMail).
    'email_changed' => [
        'subject' => 'Your Contactfoot email address was changed',
        'intro' => 'The email address of your Contactfoot account was changed to :address on :date.',
        'if_you' => 'If you made this change, you have nothing to do: Contactfoot now writes to the new address only.',
        'not_you' => 'If this was not you, someone else may be using your account. Contact the Contactfoot team at once: a password reset would now go to the new address.',
        'contact' => 'Contact the Contactfoot team',
        'still_in' => 'If you can still sign in: change your password and put your address back in Settings.',
        'password' => 'Change my password',
    ],
];
