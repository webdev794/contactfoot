<?php

namespace App\Notifications;

use App\Models\SponsorApplication;
use Illuminate\Notifications\Notification;

/**
 * Bell notification for a sponsor when a player (or a parent, for a child) applies to their programme on Network ›
 * Sponsors. Stored in the database only; the bell links to /sponsors (NotificationController). No applicant data.
 */
class SponsorApplicationReceived extends Notification
{
    public function __construct(public SponsorApplication $application) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function databaseType(object $notifiable): string
    {
        return 'notifications.sponsor_application';
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'key' => 'notifications.sponsor_application',
            'params' => [],
            'sponsor_application_id' => $this->application->id,
        ];
    }
}
