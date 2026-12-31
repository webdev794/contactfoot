<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * Bell notifications of the Administration page (part 1, decisions.md 2026-12-23), database only, in the bell's format
 * {"key", "params"}: the member or the club's staff learn the Contactfoot team's decision about them, with the reason the
 * team typed for a refusal, a licence or profile not confirmed, a suspension or a reactivation (the admin form says it is
 * shown to them).
 * Never who decided. `admin_page` tells the bell where to link (NotificationController builds the base-aware link):
 * club_offers (the club's staff: My posted offers), agents / photographers / sponsors (the member's own profile there),
 * passport (a coach's licence), community (a Community post), none for an account. Kinds:
 * - club_verified, club_refused (reason), club_pending (a refusal undone: waiting again), club_unverified (a verification
 *   undone: waiting again, its published offers hidden, Q11) — params club, reason;
 * - licence_checked, licence_not_confirmed, licence_reset (undone) — agents and coaches;
 * - profile_checked, profile_not_confirmed, profile_reset (undone) — photographers and sponsors;
 * - account_suspended, account_reactivated — param reason.
 * Part 2a (Reports tab, decisions.md 2026-12-24), with the reason the team typed (the popup says who reads it):
 * - offer_put_back, offer_removed, offer_hidden_again (an undo: under review again) — to the club's staff, params club and
 *   what (the offer's position or type as a translation key the bell translates), link My posted offers;
 * - trial_day_put_back, trial_day_removed, trial_day_hidden_again — to the club's staff, param title, `trial_day_id` (the
 *   bell links the event);
 * - post_restored (a hidden post shown again), post_removed (removed for good, "keep hidden") — to the author, link Community;
 * - account_warned — to the member a conversation report was about, `conversation_id` (the bell opens it in Messages).
 * B240 (an Undo brings the item back as it was before the decision): offer_undone, trial_day_undone (to the club's staff,
 * params as above: closed, cancelled, removed again or back on the board) and post_undone (a removed post shown again).
 * Part 2b (Sponsor texts tab, B84): sponsor_text_approved (players now see the new texts), sponsor_text_refused (param
 * reason; players keep the previous texts), sponsor_text_reset (a decision undone: waiting for review again) — to the
 * sponsor, link Network › Sponsors.
 * Part 3b (Contract status tab): contract_confirmed, contract_rejected (param reason), contract_reset (a decision undone:
 * waiting for the team again) — to the player, param club (the name typed on the latest season), link Data › Free agents.
 * Part 3c (Career checks tab): career_checked (an entry checked at a trial day), career_declared (back to "Declared") —
 * to the player, params club (the club typed on the entry), year and reason, link My career.
 * B33 follow-up (Accounts tab): dob_corrected, dob_corrected_minor (the new date makes the member under 18: the bell says
 * the under-18 rules apply) — to the member, params date (the new date of birth) and reason, link My passport.
 * Scholarship reports (decisions.md 2026-12-29): scholarship_put_back, scholarship_removed (param reason),
 * scholarship_put_back_closed (B274: put back but closed by the club, so not listed), scholarship_hidden_again,
 * scholarship_undone (an Undo) — to the posting club's staff, params institution and club, link
 * My space › Scholarships ('Our scholarships').
 * Coaches (decisions.md 2026-12-30, Career checks tab, coaches' section): coach_career_checked (an entry checked by the
 * team), coach_career_declared (back to "Declared", or a request answered "not checked") — params club, year and reason;
 * diploma_verified (param title), diploma_refused (params title and reason) — to the coach, link My career.
 * Virtual trials reports (decisions.md 2026-12-31): virtual_trial_put_back, virtual_trial_removed (param reason),
 * virtual_trial_hidden_again, virtual_trial_undone (an Undo) — to the club's staff, param title, `trial_id` (the bell opens
 * the trial on Virtual trials).
 * "Report this profile" (decisions.md 2026-12-31): profile_hidden (param reason: hidden from the directories),
 * profile_shown (param reason: shown again), profile_hidden_again (an Undo of "Show again", param reason: the earlier one),
 * profile_hide_undone (an Undo of the hide: shown again) — to the member, link their own panel (coaches, agents,
 * photographers, sponsors; a player's passport). Never who reported, never who decided.
 * `extra` holds the ids the bell links with (and nothing about other people).
 */
class AdminDecisionNotice extends Notification
{
    public const KINDS = [
        'club_verified', 'club_refused', 'club_pending', 'club_unverified',
        'licence_checked', 'licence_not_confirmed', 'licence_reset',
        'profile_checked', 'profile_not_confirmed', 'profile_reset',
        'account_suspended', 'account_reactivated',
        'offer_put_back', 'offer_removed', 'offer_hidden_again',
        'trial_day_put_back', 'trial_day_removed', 'trial_day_hidden_again',
        'post_restored', 'post_removed',
        'account_warned',
        'offer_undone', 'trial_day_undone', 'post_undone',
        'sponsor_text_approved', 'sponsor_text_refused', 'sponsor_text_reset',
        'contract_confirmed', 'contract_rejected', 'contract_reset',
        'career_checked', 'career_declared',
        'dob_corrected', 'dob_corrected_minor',
        'scholarship_put_back', 'scholarship_removed', 'scholarship_hidden_again', 'scholarship_undone',
        'scholarship_put_back_closed',
        'coach_career_checked', 'coach_career_declared', 'diploma_verified', 'diploma_refused',
        'virtual_trial_put_back', 'virtual_trial_removed', 'virtual_trial_hidden_again', 'virtual_trial_undone',
        'profile_hidden', 'profile_shown', 'profile_hidden_again', 'profile_hide_undone',
    ];

    /**
     * @param  array<string, string>  $params
     * @param  array<string, int>  $extra  ids the bell links with: trial_day_id, trial_id, conversation_id
     */
    public function __construct(public string $kind, public array $params = [], public ?string $page = null, public array $extra = []) {}

    public static function typeFor(string $kind): string
    {
        return 'notifications.admin_'.$kind;
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function databaseType(object $notifiable): string
    {
        return self::typeFor($this->kind);
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return array_filter([
            'key' => self::typeFor($this->kind),
            'params' => $this->params,
            'admin_page' => $this->page,
            ...$this->extra,
        ], fn ($v) => $v !== null);
    }
}
