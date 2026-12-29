<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

/**
 * Bell panel. Notification `data` is {"key": "notifications.xxx", "params": {...}}; the browser translates it.
 */
class NotificationController extends Controller
{
    /** Latest 10 notifications of the signed-in user. */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $items = $user->notifications()->latest()->limit(10)->get()
            ->map(fn (DatabaseNotification $n) => [
                'id' => $n->id,
                'key' => $n->data['key'] ?? null,
                'params' => (object) ($n->data['params'] ?? []),
                // Links are built here, not stored, so they follow the current (sub)folder install.
                'href' => match (true) {
                    isset($n->data['offer_id']) => route('opportunities', ['offer' => $n->data['offer_id']]),
                    isset($n->data['trial_id']) => route('virtual_trials', ['trial' => $n->data['trial_id']]),
                    isset($n->data['trial_day_id']) => route('trial_days', ['event' => $n->data['trial_day_id']]),
                    isset($n->data['conversation_id']) => route('messages', ['c' => $n->data['conversation_id']]),
                    isset($n->data['community_post_id']) => route('community'),
                    isset($n->data['sponsor_application_id']) => route('sponsors'),
                    isset($n->data['guardian']) => route('passport', ['guardian' => 1]),
                    // Scholarship deadline reminder (scholarships:remind): the member's own "My applications".
                    isset($n->data['tracked_scholarship_id']) => route('scholarships').'#my-applications',
                    // Free agents (ContractStatusNotice): the club's Contract confirmations, or the player's own status.
                    isset($n->data['contract_player_id']) => route('free_agents').'#contract-confirmations',
                    isset($n->data['contract_club_id']) => route('free_agents'),
                    // Administration (AdminDecisionNotice): the page where the member sees the decision.
                    isset($n->data['admin_page']) => match ($n->data['admin_page']) {
                        'club_offers' => route('club_offers'),
                        'agents' => route('agents'),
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
                },
                'read' => $n->read_at !== null,
                'created_at' => $n->created_at?->toIso8601String(),
            ]);

        return response()->json([
            'items' => $items,
            'unread' => $user->unreadNotifications()->count(),
        ]);
    }

    /** Marks all unread notifications as read (called when the panel opens). */
    public function markRead(Request $request): JsonResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return response()->json(['unread' => 0]);
    }
}
