<?php

namespace App\Http\Controllers;

use App\Models\CareerEntry;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Services\OfferBoard;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Data › "FIFA training rewards" (data_fifatrainingrewards.png; spec: "Solidarity contribution calculator for training
 * clubs"): what the clubs that trained a player are owed from a transfer fee under FIFA's solidarity mechanism (RSTP
 * art. 21 and Annexe 5), simplified by whole years. Public page (guests too).
 *
 * Everything is computed in the browser (packages/shared/src/trainingRewards.ts): nothing typed on the page (fee, clubs,
 * ages) is sent to the server or stored, so there is no other route, no rate limit and nothing to export or erase.
 * The page gets the hero numbers and, for a signed-in player only, their own "My career" club entries turned into ages
 * (the calendar year of each birthday, worked out here so the date of birth is never sent), to fill the training
 * history in with one click; nothing about anyone else.
 */
class TrainingRewardsController extends Controller
{
    /** Ages counted by FIFA's solidarity mechanism (trainingRewards.ts FIRST_AGE / LAST_AGE) and the page's row limit. */
    public const FIRST_AGE = 12;

    public const LAST_AGE = 23;

    public const MAX_ROWS = 12;

    public function __invoke(Request $request): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        $profile = $user?->isPlayer() ? $user->playerProfile : null;

        return Inertia::render('training-rewards/index', [
            'stats' => OfferBoard::heroStats(),
            'viewer' => [
                'signedIn' => $user !== null,
                // Players only: their own club entries as rows ("Fill in from My career"); null for everyone else.
                'career' => $user?->isPlayer() ? self::careerPrefill($profile) : null,
            ],
        ]);
    }

    /**
     * A player's own "My career" club entries (seasons and academy years, not call-ups or awards) as training rows:
     * ['rows' => [['club' => …, 'from' => 12, 'to' => 15], …], 'needsBirthDate' => bool].
     *
     * An entry covers the calendar years from its first year to the year before its last one ("2023/24" = 2023,
     * "2019/2022" = 2019 to 2021; a single year = that year), and a calendar year is the age of the birthday in it
     * (FIFA counts the calendar years of the 12th to 23rd birthdays). Ages outside 12–23 are left out, consecutive rows
     * of the same club joined, at most MAX_ROWS rows. Without a date of birth no row can be made: the page asks for it.
     */
    public static function careerPrefill(?PlayerProfile $profile): array
    {
        $entries = $profile
            ? $profile->careerEntries()->reorder()->whereIn('type', ['season', 'academy'])->orderBy('year')->orderBy('id')->get()
                ->filter(fn (CareerEntry $e) => trim((string) $e->club_name) !== '')
            : collect();
        $birthYear = $profile?->date_of_birth?->year;
        if ($birthYear === null) {
            return ['rows' => [], 'needsBirthDate' => $entries->isNotEmpty()];
        }

        $rows = [];
        foreach ($entries as $entry) {
            $end = CareerController::endYear($entry);
            $lastYear = $end !== null && $end > $entry->year ? $end - 1 : $entry->year;
            $from = max(self::FIRST_AGE, $entry->year - $birthYear);
            $to = min(self::LAST_AGE, $lastYear - $birthYear);
            if ($from > $to) {
                continue;
            }
            $rows[] = ['club' => trim(preg_replace('/\s+/u', ' ', (string) $entry->club_name)), 'from' => $from, 'to' => $to];
        }
        usort($rows, fn (array $a, array $b) => [$a['from'], $a['to']] <=> [$b['from'], $b['to']]);

        // Consecutive rows of the same club ("ASC Bouaké" 19 and 20) become one row (19 to 20).
        $joined = [];
        foreach ($rows as $row) {
            $last = array_key_last($joined);
            if ($last !== null && mb_strtolower($joined[$last]['club']) === mb_strtolower($row['club']) && $row['from'] <= $joined[$last]['to'] + 1) {
                $joined[$last]['to'] = max($joined[$last]['to'], $row['to']);

                continue;
            }
            $joined[] = $row;
        }

        return ['rows' => array_slice($joined, 0, self::MAX_ROWS), 'needsBirthDate' => false];
    }
}
