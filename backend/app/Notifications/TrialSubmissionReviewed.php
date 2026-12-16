<?php

namespace App\Notifications;

use App\Models\VirtualTrialSubmission;
use Illuminate\Notifications\Notification;

/**
 * Bell notification for the player (and their guardians) when the club shortlists or declines their
 * virtual trial. Key notifications.trial_shortlisted / notifications.trial_declined; links to the trial.
 */
class TrialSubmissionReviewed extends Notification
{
    public function __construct(public VirtualTrialSubmission $submission) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function databaseType(object $notifiable): string
    {
        return 'notifications.trial_'.$this->submission->status;
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        $trial = $this->submission->trial;

        return [
            'key' => 'notifications.trial_'.$this->submission->status,
            'params' => ['club' => (string) $trial?->club?->name, 'name' => (string) $this->submission->user?->name],
            'trial_id' => $trial?->id,
            // Lets VirtualTrialSubmission::notifyDecision find the last decision bell (B41).
            'submission_id' => $this->submission->id,
        ];
    }
}
