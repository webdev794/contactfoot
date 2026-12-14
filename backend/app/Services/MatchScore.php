<?php

namespace App\Services;

use App\Models\Offer;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Rule-based match score 0–100. PHP twin of packages/shared/src/matchScore.ts:
 * keep both in step; tests/Unit/MatchScoreTest.php runs the shared fixture file.
 */
class MatchScore
{
    private const LINE_ORDER = ['goal', 'defence', 'midfield', 'attack'];

    /**
     * @param  array{role: string, position: ?string, age: ?int}  $user
     * @param  array{role: string, position: ?string, type: string, age_min: ?int, age_max: ?int}  $offer
     */
    public static function score(array $user, array $offer): int
    {
        if ($user['role'] !== $offer['role']) {
            return 0;
        }
        if (($offer['type'] === 'coaching_job') !== ($user['role'] === 'coach')) {
            return 0;
        }

        $total = self::positionPoints($user['position'], $offer['position'])
            + self::agePoints($user['age'], $offer['age_min'], $offer['age_max'])
            + self::typePoints($offer['type'], $user['age']);

        return max(0, min(100, $total));
    }

    public static function forUserAndOffer(User $user, Offer $offer): int
    {
        return self::score(self::candidate($user), self::offerInput($offer));
    }

    /**
     * Sort offers best match first; each offer gets a `match_score` attribute.
     *
     * @param  Collection<int, Offer>  $offers
     * @return Collection<int, Offer>
     */
    public static function rank(User $user, Collection $offers): Collection
    {
        $candidate = self::candidate($user);

        return $offers
            ->each(fn (Offer $o) => $o->setAttribute('match_score', self::score($candidate, self::offerInput($o))))
            ->sortByDesc('match_score')
            ->values();
    }

    /** @return array{role: string, position: ?string, age: ?int} */
    public static function candidate(User $user): array
    {
        $position = match ($user->role) {
            'player' => $user->playerProfile?->position,
            'coach' => $user->coachProfile?->speciality,
            default => null,
        };

        return ['role' => $user->role, 'position' => $position, 'age' => $user->age()];
    }

    /** @return array{role: string, position: ?string, type: string, age_min: ?int, age_max: ?int} */
    public static function offerInput(Offer $offer): array
    {
        return [
            'role' => $offer->role,
            'position' => $offer->position,
            'type' => $offer->type,
            'age_min' => $offer->age_min,
            'age_max' => $offer->age_max,
        ];
    }

    private static function positionPoints(?string $userPos, ?string $offerPos): int
    {
        if ($offerPos === null) {
            return 40;
        }
        if ($userPos === null) {
            return 20;
        }
        if ($userPos === $offerPos) {
            return 50;
        }
        $a = Codes::position($userPos);
        $b = Codes::position($offerPos);
        if (! $a || ! $b) {
            return 0;
        }
        if (in_array($b['code'], $a['related'], true) || in_array($a['code'], $b['related'], true)) {
            return 35;
        }
        if ($a['line'] === $b['line']) {
            return 30;
        }
        $ia = array_search($a['line'], self::LINE_ORDER, true);
        $ib = array_search($b['line'], self::LINE_ORDER, true);
        if ($ia !== false && $ib !== false && abs($ia - $ib) === 1) {
            return 10;
        }

        return 0;
    }

    private static function agePoints(?int $age, ?int $min, ?int $max): int
    {
        if ($min === null && $max === null) {
            return 35;
        }
        if ($age === null) {
            return 15;
        }
        $lo = $min ?? 0;
        $hi = $max ?? 200;
        $distance = $age < $lo ? $lo - $age : ($age > $hi ? $age - $hi : 0);

        return match ($distance) {
            0 => 35,
            1 => 20,
            2 => 10,
            default => 0,
        };
    }

    private static function typePoints(string $type, ?int $age): int
    {
        if ($type === 'trial' || $type === 'coaching_job') {
            return 15;
        }
        if ($age === null) {
            return 10;
        }

        return match ($type) {
            'pro_contract' => $age >= 18 ? 15 : 5,
            'academy_place' => $age <= 19 ? 15 : 5,
            default => 0,
        };
    }
}
