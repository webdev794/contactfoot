<?php

namespace App\Notifications;

use App\Models\VirtualTrialSubmission;
use Illuminate\Notifications\Notification;

/**
 * Bell notification for the club's members when a player sends a virtual trial. Database only, in the
 * bell's format {"key", "params"}; the bell links it to the trial through `trial_id`. No player data in it.
 */
class TrialSubmissionReceived extends Notification
{
    public function __construct(public VirtualTrialSubmission $submission) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function databaseType(object $notifiable): string
    {
        return 'notifications.trial_received';
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        $trial = $this->submission->trial;

        return [
            'key' => 'notifications.trial_received',
            'params' => ['trial' => (string) $trial?->title],
            'trial_id' => $trial?->id,
        ];
    }
}
