<?php

namespace App\Notifications;

use App\Models\Application;
use Illuminate\Notifications\Notification;

/**
 * Bell notification for the applicant (and their consented guardians) when the club offers a trial, a
 * contract or declines (Application::decideByClub). Key notifications.application_<status>; links to the
 * offer (opportunities?offer=), where "My applications" shows the tracker. "Seen" sends nothing.
 */
class ApplicationStatusChanged extends Notification
{
    public function __construct(public Application $application) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function databaseType(object $notifiable): string
    {
        return 'notifications.application_'.$this->application->status;
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        $offer = $this->application->offer;

        return [
            'key' => 'notifications.application_'.$this->application->status,
            'params' => ['club' => (string) $offer?->club?->name, 'name' => (string) $this->application->user?->name],
            'offer_id' => $offer?->id,
            // Lets Application::notifyDecision find the last decision bell (one per decision, like B41).
            'application_id' => $this->application->id,
        ];
    }
}
