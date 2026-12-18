<?php

use App\Services\ScamSignals;

// Same fixture as packages/shared/src/offerChecker.ts (checkMessage) must satisfy: the server copy used to flag
// Network › Community posts for moderators gives the same warning signs as the browser.
dataset('offer checker fixtures', function () {
    $cases = json_decode(file_get_contents(__DIR__.'/../../../packages/shared/src/offerChecker.fixtures.json'), true, flags: JSON_THROW_ON_ERROR);

    return collect($cases)->mapWithKeys(fn ($c) => [mb_substr($c['text'], 0, 60) => [$c['text'], $c]])->all();
});

it('finds the same warning signs as the shared checker', function (string $text, array $expected) {
    expect(ScamSignals::check($text))->toBe([
        'flags' => $expected['flags'],
        'score' => $expected['score'],
        'level' => $expected['level'],
        'outsideContact' => $expected['outsideContact'],
    ]);
})->with('offer checker fixtures');

// Shared hosts may lack the intl extension (no Normalizer): the character map must still read every fixture the same.
it('gives the same results without the intl extension', function (string $text, array $expected) {
    ScamSignals::$useNfkc = false;
    try {
        expect(ScamSignals::check($text))->toBe([
            'flags' => $expected['flags'],
            'score' => $expected['score'],
            'level' => $expected['level'],
            'outsideContact' => $expected['outsideContact'],
        ]);
    } finally {
        ScamSignals::$useNfkc = true;
    }
})->with('offer checker fixtures');
