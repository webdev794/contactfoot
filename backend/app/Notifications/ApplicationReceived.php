<?php

namespace App\Notifications;

use App\Models\Application;
use Illuminate\Notifications\Notification;

/**
 * Bell notification for the club's members when someone applies to one of its offers (B24).
 * Stored in the database only (no queue, no mail), in the bell's format {"key", "params"}; the bell
 * links it to the offer through `offer_id` (NotificationController builds the base-aware link).
 * No applicant data in it: the club sees applicants on its dashboard.
 */
class ApplicationReceived extends Notification
{
    public function __construct(public Application $application) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function databaseType(object $notifiable): string
    {
        return 'notifications.application_received';
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        $offer = $this->application->offer;

        return [
            'key' => 'notifications.application_received',
            'params' => ['club' => (string) $offer?->club?->name],
            'offer_id' => $offer?->id,
        ];
    }
}
