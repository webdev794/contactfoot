<?php

namespace App\Notifications;

use App\Models\Scholarship;
use Illuminate\Notifications\Notification;

/**
 * Bell reminder of My space › Scholarships (decisions.md 2026-12-29): a listed scholarship the member tracks, still "To
 * prepare" in My applications, closes within Scholarship::BELL_DAYS days (scholarships:remind). Database only, in the bell's
 * format {"key", "params"}; the bell links it to My applications through `tracked_scholarship_id` (NotificationController).
 */
class ScholarshipDeadlineNotice extends Notification
{
    public const TYPE = 'notifications.scholarship_deadline';

    public function __construct(public Scholarship $scholarship) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function databaseType(object $notifiable): string
    {
        return self::TYPE;
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return [
            'key' => self::TYPE,
            'params' => [
                'institution' => $this->scholarship->institution,
                'date' => $this->scholarship->deadline?->toDateString(),
            ],
            'tracked_scholarship_id' => $this->scholarship->id,
        ];
    }
}
