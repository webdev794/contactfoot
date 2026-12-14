<?php

use App\Services\MatchScore;

uses(Tests\TestCase::class);

// Same fixture as packages/shared/src/matchScore.ts must satisfy: input -> expected score.
dataset('match score fixtures', function () {
    $cases = json_decode(file_get_contents(__DIR__.'/../../../packages/shared/src/matchScore.fixtures.json'), true, flags: JSON_THROW_ON_ERROR);

    return collect($cases)->mapWithKeys(fn ($c) => [$c['name'] => [$c['user'], $c['offer'], $c['expected']]])->all();
});

it('scores like the shared fixture', function (array $user, array $offer, int $expected) {
    expect(MatchScore::score($user, $offer))->toBe($expected);
})->with('match score fixtures');

it('always returns 0 to 100', function () {
    foreach (['player', 'coach'] as $role) {
        foreach (['trial', 'pro_contract', 'academy_place', 'coaching_job'] as $type) {
            foreach ([null, 10, 17, 25, 60] as $age) {
                $score = MatchScore::score(
                    ['role' => $role, 'position' => null, 'age' => $age],
                    ['role' => $role, 'position' => 'striker', 'type' => $type, 'age_min' => 18, 'age_max' => 23],
                );
                expect($score)->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual(100);
            }
        }
    }
});
