<?php

namespace App\Services;

use App\Models\Club;
use App\Models\ContractConfirmation;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Models\ValueSetting;
use App\Notifications\ContractStatusNotice;

/**
 * Data › "Free agents" follow-ups (decisions.md 2026-12-29): the bells of the clubs' own contract-status decisions.
 *
 * - waitingFor(): when a player's status starts waiting for their current Contactfoot club (a new declaration, the box
 *   "Show my contract status" ticked, a latest season naming the club, back in the talent search…), every staff member
 *   of that club gets one bell, once per declaration (months + day) and club: value_settings.contract_bell_sent_for
 *   remembers it. Only players the club's "Contract confirmations" list shows (adults of the talent search: state
 *   pending), so the bell never names someone the club can't see there. None for a club that is not on Contactfoot (the
 *   Contactfoot team confirms those, Administration part 3b). Called after the player's settings, career entries or
 *   passport are saved (model events), so every page and the app's API follow it.
 * - decided(): the player's bell when their club confirms or rejects (ContractConfirmation::decide), not when the club
 *   gives the same answer again on the same declaration.
 */
class ContractBells
{
    public static function waitingFor(int $playerUserId): void
    {
        $settings = ValueSetting::where('user_id', $playerUserId)->first();
        if ($settings === null || ! $settings->contract_visible_to_clubs || $settings->contract_months === null || $settings->contract_set_on === null) {
            return; // nothing a club could confirm (the cheap check: most saves stop here)
        }
        $profile = PlayerProfile::inTalentSearch()->where('user_id', $playerUserId)->first();
        if ($profile === null) {
            return;
        }
        $status = ContractStatus::of($profile);
        if ($status['state'] !== 'pending' || $status['club_id'] === null) {
            return;
        }
        $key = $status['club_id'].'|'.$settings->contract_months.'|'.$settings->contract_set_on->toDateString();
        if ($settings->contract_bell_sent_for === $key) {
            return;
        }
        // Query update: no model events (this runs from ValueSetting's own saved event).
        ValueSetting::whereKey($settings->id)->update(['contract_bell_sent_for' => $key]);
        $club = Club::find($status['club_id']);
        $params = ['player' => $profile->displayName(), 'club' => TypedText::clean($club?->name)];
        $club?->members()->get()->each->notify(new ContractStatusNotice('waiting', $params, ['contract_player_id' => $playerUserId]));
    }

    /** The player learns their club's decision ($before: the club's earlier decision on this player, if any). */
    public static function decided(ContractConfirmation $row, ?ContractConfirmation $before, Club $club): void
    {
        $same = $before !== null && ! $before->by_team && $before->club_id === $row->club_id && $before->status === $row->status
            && $before->contract_months === $row->contract_months && $before->declared_on?->isSameDay($row->declared_on);
        if ($same) {
            return;
        }
        User::find($row->player_user_id)?->notify(new ContractStatusNotice(
            $row->isConfirmed() ? 'club_confirmed' : 'club_rejected',
            ['club' => TypedText::clean($club->name)],
            ['contract_club_id' => $club->id],
        ));
    }
}
