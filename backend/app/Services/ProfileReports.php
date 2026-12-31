<?php

namespace App\Services;

use App\Models\AgentProfile;
use App\Models\CoachProfile;
use App\Models\PhotographerProfile;
use App\Models\PlayerProfile;
use App\Models\SponsorProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * "Report this profile" (decisions.md 2026-12-31; the spec's launch gate: "Report button on any offer/profile (2 taps,
 * anonymous option, rate-limited)"): a member reports a card of Network › Coaches, Licensed agents, Photographers or
 * Sponsors, or a public player card (/card/{token}). The report is about the profile row (never the account: an account
 * report would hold the member's guardian links, Report::booted). One report never hides a profile (a rival could misuse
 * it): the team decides on Administration › Reports (AdminReports, filter "Profiles"), where "asks for money" and "a
 * minor at risk" come first; it may hide the profile from the directories with a reason the member reads (HiddenByTeam),
 * show it again, or close the reports. The member never learns who reported.
 */
final class ProfileReports
{
    /** The reasons offered, in the dialog's order (codes/report_types.json). */
    public const TYPES = ['fake_profile', 'asks_for_money', 'inappropriate_content', 'minor_safety', 'other'];

    /** Reasons that put a profile's case at the top of the team's queue. */
    public const URGENT_TYPES = ['asks_for_money', 'minor_safety'];

    /** Reports one account sends in an hour (all profiles together), as for trial days and virtual trials. */
    public const PER_HOUR = 10;

    /** Case kinds of Administration › Reports => profile models. */
    public const KINDS = [
        'coach_profile' => CoachProfile::class,
        'agent_profile' => AgentProfile::class,
        'photographer_profile' => PhotographerProfile::class,
        'sponsor_profile' => SponsorProfile::class,
        'player_profile' => PlayerProfile::class,
    ];

    /** The directories' cards (route segment) => profile models; players are reported from their public card. */
    public const DIRECTORIES = [
        'coach' => CoachProfile::class,
        'agent' => AgentProfile::class,
        'photographer' => PhotographerProfile::class,
        'sponsor' => SponsorProfile::class,
    ];

    public static function isProfile(?Model $model): bool
    {
        return $model !== null && in_array($model::class, self::KINDS, true);
    }

    /** The profile on the directory's card of $account (the card's id), or null when the directory does not show it now. */
    public static function onDirectory(string $directory, User $account): ?Model
    {
        $class = self::DIRECTORIES[$directory];

        return $class::inDirectory()->where('user_id', $account->id)->first();
    }

    /** Shown now where members find it: its directory (players: the clubs' talent search or a public card link). */
    public static function isShown(Model $profile): bool
    {
        return match (true) {
            $profile instanceof PlayerProfile => PlayerProfile::inTalentSearch()->whereKey($profile->id)->exists()
                || ($profile->card_token !== null && PlayerProfile::findCard($profile->card_token) !== null),
            default => $profile::inDirectory()->whereKey($profile->getKey())->exists(),
        };
    }

    /** The name the profile's card shows (cleaned, one line), or null. */
    public static function publicName(Model $profile): ?string
    {
        $name = match (true) {
            $profile instanceof CoachProfile, $profile instanceof PlayerProfile => $profile->displayName(),
            $profile instanceof AgentProfile => TypedText::clean($profile->user?->name),
            $profile instanceof SponsorProfile => TypedText::clean($profile->approvedText?->name ?? $profile->name),
            default => TypedText::clean($profile->getAttribute('name')),
        };

        return $name !== '' ? $name : null;
    }

    /**
     * What Administration › Reports shows about a reported profile: as little as the decision needs (what its card shows,
     * the account's name, type and status; never an email, a phone or a date of birth), whether members see it now, the
     * team's hide (reason, since), the page where it is shown and the account on Administration › Accounts (suspending
     * stays there).
     *
     * @return array<string, mixed>
     */
    public static function about(Model $profile): array
    {
        /** @var User|null $account */
        $account = $profile->user;
        $accountName = TypedText::clean($account?->name);
        $shown = self::isShown($profile);

        return [
            'name' => self::publicName($profile),
            'account' => $accountName !== '' ? $accountName : null,
            'role' => $account?->role,
            'account_status' => $account?->status,
            'country' => match (true) {
                $profile instanceof CoachProfile => $profile->residence_country ?? $profile->origin_country,
                $profile instanceof PlayerProfile => $profile->residence_country ?? $profile->origin_country,
                default => $profile->getAttribute('country'),
            },
            'city' => $profile instanceof PhotographerProfile ? (TypedText::clean($profile->city) ?: null) : null,
            'licence' => match (true) {
                $profile instanceof CoachProfile => TypedText::clean($profile->declared_licence) ?: null,
                $profile instanceof AgentProfile => TypedText::clean(trim($profile->licence_body.' '.$profile->licence_number)) ?: null,
                default => null,
            },
            // The programme's text players read (the version the team approved).
            'text' => $profile instanceof SponsorProfile ? TypedText::clean($profile->approvedText?->offer) ?: null : null,
            'shown' => $shown,
            'hidden' => $profile->teamHidden(),
            'link' => $shown ? self::link($profile) : null,
            'accounts' => $accountName !== '' ? route('admin.accounts', ['q' => $accountName]) : null,
        ];
    }

    /** The page where members find the profile now. */
    private static function link(Model $profile): ?string
    {
        return match (true) {
            $profile instanceof CoachProfile => route('coaches'),
            $profile instanceof AgentProfile => route('agents'),
            $profile instanceof PhotographerProfile => route('photographers'),
            $profile instanceof SponsorProfile => route('sponsors'),
            $profile instanceof PlayerProfile => $profile->card_token !== null && PlayerProfile::findCard($profile->card_token) !== null
                ? route('card.show', ['token' => $profile->card_token]) : null,
            default => null,
        };
    }

    /** Where the member's bell leads (AdminDecisionNotice admin_page): their own panel on the directory, a player's passport. */
    public static function bellPage(Model $profile): string
    {
        return match (true) {
            $profile instanceof CoachProfile => 'coaches',
            $profile instanceof AgentProfile => 'agents',
            $profile instanceof PhotographerProfile => 'photographers',
            $profile instanceof SponsorProfile => 'sponsors',
            default => 'passport',
        };
    }
}
