<?php

namespace App\Services;

/**
 * Where a bell leads (the bell panel, NotificationController, and the bell emails, BellEmails). Links are built when
 * asked, not stored, so they follow the current (sub)folder install.
 */
final class BellLinks
{
    /** @param  array<string, mixed>  $data  the notification's data */
    public static function href(array $data): ?string
    {
        return match (true) {
            isset($data['offer_id']) => route('opportunities', ['offer' => $data['offer_id']]),
            isset($data['trial_id']) => route('virtual_trials', ['trial' => $data['trial_id']]),
            isset($data['trial_day_id']) => route('trial_days', ['event' => $data['trial_day_id']]),
            isset($data['conversation_id']) => route('messages', ['c' => $data['conversation_id']]),
            isset($data['community_post_id']) => route('community'),
            isset($data['sponsor_application_id']) => route('sponsors'),
            isset($data['guardian']) => route('passport', ['guardian' => 1]),
            // Scholarship deadline reminder (scholarships:remind): the member's own "My applications".
            isset($data['tracked_scholarship_id']) => route('scholarships').'#my-applications',
            // Free agents (ContractStatusNotice): the club's Contract confirmations, or the player's own status.
            isset($data['contract_player_id']) => route('free_agents').'#contract-confirmations',
            isset($data['contract_club_id']) => route('free_agents'),
            // Administration (AdminDecisionNotice): the page where the member sees the decision.
            isset($data['admin_page']) => match ($data['admin_page']) {
                'club_offers' => route('club_offers'),
                'agents' => route('agents'),
                'coaches' => route('coaches'),
                'passport' => route('passport'),
                'photographers' => route('photographers'),
                'sponsors' => route('sponsors'),
                'community' => route('community'),
                'free_agents' => route('free_agents'),
                'career' => route('career'),
                'scholarships' => route('scholarships'),
                default => null,
            },
            default => null,
        };
    }
}
