<?php

namespace App\Services;

use App\Models\CareerEntry;
use App\Models\Club;
use App\Models\ContractConfirmation;
use App\Models\PlayerProfile;
use App\Models\ValueSetting;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Normalizer;

/**
 * A player's contract status as other clubs may see it (Data › "Free agents" and "Compare players"; decisions.md
 * 2026-12-22 "Contract status shown to other clubs" and 2026-12-23 "Free agents").
 *
 * - Declared by the player on My estimated value: months left on the contract, 0 = free agent (value_settings
 *   contract_months / contract_set_on), shown only if the player ticked "Show my contract status to verified clubs"
 *   (contract_visible_to_clubs). Never for an under-18 or a player without a date of birth.
 * - Confirmed by the player's **current club**: the verified Contactfoot club named on the player's latest season or
 *   academy year in My career (by year, then the newest entry; call-ups and awards never), the names compared without
 *   case, accents, punctuation or invisible characters (clubKey()). No entry, a club that is not a verified Contactfoot
 *   club, or a name shared by two verified clubs (club_ambiguous): the Contactfoot team confirms or rejects instead
 *   (Administration › Contract status, part 3b, decisions.md 2026-12-24).
 *   The academy list of "For clubs" can't be used: its players are names typed by the club, not accounts.
 * - Out of date, whatever was confirmed: months that have all been counted down (the contract has ended: it may have
 *   been renewed, so never "free agent"), or a free agent status declared more than FREE_AGENT_VALID_MONTHS ago.
 * - "Free agent" only from a 0 the player typed and the club confirmed; months only from a confirmed declaration, counted
 *   from its fixed dates (ContractConfirmation keeps them).
 */
class ContractStatus
{
    /** A free agent status is shown for this many months after the player declared it, then must be declared again. */
    public const FREE_AGENT_VALID_MONTHS = 6;

    /** My career entries that name the player's club (national call-ups and awards don't). */
    public const CLUB_ENTRY_TYPES = ['season', 'academy'];

    /**
     * Full status of each passport (the player's own view and the club confirmation list), keyed by passport id.
     *
     * state: minor (under 18 or no date of birth) | not_shared | not_given | out_of_date | no_club | club_not_found |
     *        club_ambiguous (two verified clubs have that name) | pending | rejected | confirmed
     * free_agent: the declaration is "0 months"; months: months left now (null for a free agent or nothing declared);
     * club / club_id / club_level / club_country: the current Contactfoot club (for club_not_found and club_ambiguous
     * only club, the name typed in My career); declared_on: day of the declaration; decided_on: day of the club's
     * decision on it.
     *
     * @param  Collection<int, PlayerProfile>  $profiles
     * @return array<int, array<string, mixed>>
     */
    public static function forProfiles(Collection $profiles): array
    {
        if ($profiles->isEmpty()) {
            return [];
        }
        $userIds = $profiles->pluck('user_id')->all();
        $settings = ValueSetting::whereIn('user_id', $userIds)->get()->keyBy('user_id');
        $decisions = ContractConfirmation::whereIn('player_user_id', $userIds)->get()->keyBy('player_user_id');
        $current = self::currentClubs($profiles);

        $out = [];
        foreach ($profiles as $p) {
            $out[$p->id] = self::evaluate($p, $settings->get($p->user_id), $decisions->get($p->user_id), $current[$p->id]);
        }

        return $out;
    }

    /** One passport (null: no passport yet). */
    public static function of(?PlayerProfile $profile): array
    {
        return $profile === null ? self::status('minor') : self::forProfiles(collect([$profile]))[$profile->id];
    }

    /**
     * What another club sees (Compare players' contract row, the Free agents cards): minor | not_shared | not_given |
     * out_of_date | unconfirmed (declared, not confirmed by the club for any reason: never says which) | free_agent |
     * months. The club's name and the day it confirmed come only with a confirmed status.
     *
     * @param  array<string, mixed>  $status  from forProfiles()
     *                                        by_team: confirmed by the Contactfoot team (the club is not on Contactfoot; club = the name the player typed).
     * @return array{state: string, months: int|null, club: string|null, confirmed_on: string|null, by_team: bool}
     */
    public static function forClubs(array $status): array
    {
        $state = match ($status['state']) {
            'minor', 'not_shared', 'not_given', 'out_of_date' => $status['state'],
            'confirmed' => $status['free_agent'] ? 'free_agent' : 'months',
            default => 'unconfirmed',
        };
        $confirmed = $status['state'] === 'confirmed';

        return [
            'state' => $state,
            'months' => $state === 'months' ? $status['months'] : null,
            'club' => $confirmed ? $status['club'] : null,
            'confirmed_on' => $confirmed ? $status['decided_on'] : null,
            'by_team' => $confirmed && $status['by_team'],
        ];
    }

    /**
     * Latin letters of African alphabets that have no accent to take off and that portable-ascii (Str::ascii) doesn't
     * know (it would drop them): their usual spelling in plain letters (B141). Lower case: applied after mb_strtolower.
     */
    private const AFRICAN_LETTERS = [
        'ɛ' => 'e', 'ɔ' => 'o', 'ɓ' => 'b', 'ɗ' => 'd', 'ƙ' => 'k', 'ƴ' => 'y', 'ɖ' => 'd', 'ʋ' => 'v', 'ɣ' => 'g',
        'ɲ' => 'n', 'ǝ' => 'e', 'ɩ' => 'i',
    ];

    /**
     * The name as compared with Contactfoot clubs: no case, accents, punctuation, extra spaces or invisible characters.
     * Accents and compatibility forms (full-width letters, ligatures, Arabic hamza and madda…) are taken off by Unicode
     * NFKD: intl's Normalizer, or on hosts without intl Symfony's polyfill of it (symfony/polyfill-intl-normalizer,
     * installed with Laravel through symfony/string), so the key is the same on every host. Latin letters without an
     * accent to take off (ø, ß, æ, œ, ł, đ, ı, þ…, and ɛ, ɔ, ɓ, ɗ… of African alphabets) then get their usual plain
     * spelling, so "Bodo Glimt" names "Bodø/Glimt" (B141); a letter with none stays as typed, never dropped.
     */
    public static function clubKey(?string $name): string
    {
        $text = Normalizer::normalize(TypedText::clean($name), Normalizer::FORM_KD);
        $text = preg_replace('/\p{M}+/u', '', mb_strtolower(is_string($text) ? $text : '', 'UTF-8')) ?? '';
        $text = preg_replace_callback('/(?=\p{Latin})[^\x00-\x7F]/u', function (array $m): string {
            $plain = self::AFRICAN_LETTERS[$m[0]] ?? Str::ascii($m[0]);

            return $plain === '' ? $m[0] : strtolower($plain);
        }, $text) ?? $text;

        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? '');
    }

    /**
     * Verified clubs by name key; a key shared by two verified clubs maps to null (nobody can tell which one).
     *
     * @return array<string, Club|null>
     */
    public static function verifiedClubsByKey(): array
    {
        $map = [];
        foreach (Club::where('verification_status', 'verified')->orderBy('id')->get(['id', 'name', 'country', 'level', 'verification_status']) as $club) {
            $key = self::clubKey($club->name);
            if ($key === '') {
                continue;
            }
            $map[$key] = array_key_exists($key, $map) ? null : $club;
        }

        return $map;
    }

    /**
     * The latest season / academy entry of each passport and the verified club it names (ambiguous: the name of two or
     * more verified clubs, so none of them).
     *
     * @param  Collection<int, PlayerProfile>  $profiles
     * @return array<int, array{entry: CareerEntry|null, club: Club|null, ambiguous: bool}> passport id => current club
     */
    public static function currentClubs(Collection $profiles): array
    {
        $entries = CareerEntry::whereIn('player_profile_id', $profiles->pluck('id')->all())
            ->whereIn('type', self::CLUB_ENTRY_TYPES)
            ->orderByDesc('year')->orderByDesc('id')
            ->get(['id', 'player_profile_id', 'type', 'year', 'club_name'])
            ->unique('player_profile_id')->keyBy('player_profile_id');
        $clubs = $entries->isEmpty() ? [] : self::verifiedClubsByKey();

        $out = [];
        foreach ($profiles as $p) {
            $entry = $entries->get($p->id);
            $key = $entry ? self::clubKey($entry->club_name) : '';
            $out[$p->id] = [
                'entry' => $entry,
                'club' => $key === '' ? null : ($clubs[$key] ?? null),
                'ambiguous' => $key !== '' && array_key_exists($key, $clubs) && $clubs[$key] === null,
            ];
        }

        return $out;
    }

    /**
     * The declaration can no longer be shown: its months have all been counted down (the contract has ended: it may have
     * been renewed), or a free agent status (0) was declared FREE_AGENT_VALID_MONTHS ago or more.
     */
    public static function isOutOfDate(ValueSetting $settings, ?CarbonInterface $today = null): bool
    {
        $today ??= today();
        if ($settings->contract_months === 0) {
            return $settings->contract_set_on === null
                || $settings->contract_set_on->copy()->addMonthsNoOverflow(self::FREE_AGENT_VALID_MONTHS)->lte($today);
        }

        return $settings->contract_months !== null && $settings->monthsLeft($today) === 0;
    }

    /**
     * @param  array{entry: CareerEntry|null, club: Club|null, ambiguous: bool}  $current
     * @return array<string, mixed>
     */
    private static function evaluate(PlayerProfile $p, ?ValueSetting $settings, ?ContractConfirmation $decision, array $current): array
    {
        if ($p->date_of_birth === null || $p->isMinor()) {
            return self::status('minor');
        }
        if (! $settings?->contract_visible_to_clubs) {
            return self::status('not_shared');
        }
        if ($settings->contract_months === null || $settings->contract_set_on === null) {
            return self::status('not_given');
        }
        $free = $settings->contract_months === 0;
        $base = ['free_agent' => $free, 'declared_on' => $settings->contract_set_on->toDateString()];
        if (self::isOutOfDate($settings)) {
            return self::status('out_of_date', $base);
        }
        $base['months'] = $free ? null : $settings->monthsLeft();
        if ($current['entry'] === null) {
            return self::status('no_club', $base);
        }
        $club = $current['club'];
        if ($club === null) {
            $typed = TypedText::clean($current['entry']->club_name);
            // Administration part 3b: the Contactfoot team decides for a club that is not on Contactfoot, on this very
            // declaration and while the latest season still names the club it decided for.
            if ($decision !== null && $decision->by_team && $decision->matches($settings)
                && self::clubKey($decision->club_name) === self::clubKey($current['entry']->club_name)) {
                $base = [...$base, 'club' => $typed, 'by_team' => true, 'decided_on' => $decision->decided_at?->toDateString()];

                return $decision->isConfirmed()
                    ? self::status('confirmed', [...$base, 'months' => $decision->monthsLeft()])
                    : self::status('rejected', $base);
            }

            // Waiting for the Contactfoot team. Told apart for the player only (B142): other clubs see "Not confirmed by
            // the club" either way (forClubs).
            return self::status($current['ambiguous'] ? 'club_ambiguous' : 'club_not_found', [...$base, 'club' => $typed]);
        }
        $base = [...$base, 'club' => TypedText::clean($club->name), 'club_id' => $club->id, 'club_level' => $club->level, 'club_country' => $club->country];
        if ($decision === null || $decision->club_id !== $club->id || ! $decision->matches($settings)) {
            return self::status('pending', $base);
        }
        $base['decided_on'] = $decision->decided_at?->toDateString();
        if (! $decision->isConfirmed()) {
            return self::status('rejected', $base);
        }

        return self::status('confirmed', [...$base, 'months' => $decision->monthsLeft()]);
    }

    /** @return array<string, mixed> */
    private static function status(string $state, array $values = []): array
    {
        return [
            'state' => $state,
            'free_agent' => false,
            'months' => null,
            'club' => null,
            'club_id' => null,
            'club_level' => null,
            'club_country' => null,
            'declared_on' => null,
            'decided_on' => null,
            'by_team' => false,
            ...$values,
        ];
    }
}
