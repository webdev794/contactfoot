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

// B92: every rule takes linear time. The tester's pathological texts (5,000 characters) take 1-14 ms, with and without
// intl, without a PCRE error. B94: 2 warm-up runs, then the best of 5 runs under 100 ms, so a busy PC does not fail the
// test while a real blow-up (290 ms - 1.8 s, slow on every run) still does. B101: with `php artisan test --parallel`
// (4 processes on 4 cores) the median reached 51-92 ms; the best run is the one least slowed by the other processes
// (idle: 3-11 ms). A longer text is read as its first and last 5,000.
it('checks long pathological texts quickly', function (bool $nfkc) {
    $fill = fn (string $unit, int $n = 5000) => mb_substr(str_repeat($unit, (int) ceil($n / mb_strlen($unit))), 0, $n);
    $zh = '我是一名来自塞内加尔的中场球员今年十九岁速度快传球准确曾在达喀尔青年队效力两个赛季希望获得试训机会';
    $cases = [
        'digits' => $fill('7'), 'spaced digits' => $fill('7 '), 'separators' => $fill('7.-/_, '), 'dashes' => $fill('7–'),
        'letters' => $fill('a'), 'spaced letters' => $fill('a '), 'dotted letters' => $fill('a.'), 'a@a.' => $fill('a@a.'),
        'handles' => $fill('@ab_'), 'amounts' => $fill('1 000 '), 'Chinese numerals' => $fill('七一二'),
        'Chinese numerals with commas' => $fill('七、'), 'Chinese without punctuation' => $fill($zh),
        'Arabic number words' => $fill('واحد '), 'Arabic digits' => $fill('٧'), 'Russian look-alikes' => $fill('мне '),
        'emoji between digits' => $fill('7⚽'), 'arobase' => $fill('a arobase a point '),
        'spaces' => 'a'.str_repeat(' ', 4998).'b', '20,000 characters' => $fill('Normal football text about training. ', 20000),
        '10,000 digits' => $fill('7', 10000),
        'club pays fees (B93)' => $fill('the club pays the fees 20 000 F '), 'handles after line (B93)' => $fill('by line: a1 '),
        'lists after a phone word (B93)' => $fill('call 07.12, 23.04 '),
    ];
    ScamSignals::$useNfkc = $nfkc;
    try {
        foreach ($cases as $name => $text) {
            ScamSignals::check($text);
            ScamSignals::check($text);
            $times = [];
            for ($i = 0; $i < 5; $i++) {
                $start = hrtime(true);
                ScamSignals::check($text);
                $times[] = (hrtime(true) - $start) / 1e6;
            }
            sort($times);
            expect(preg_last_error())->toBe(PREG_NO_ERROR, $name)
                ->and($times[0])->toBeLessThan(100, sprintf('%s: best of 5 %.1f ms', $name, $times[0]));
        }
    } finally {
        ScamSignals::$useNfkc = true;
    }
})->with(['with intl' => true, 'without intl' => false]);

it('reads a text longer than MAX_CHECKED at both ends', function () {
    $filler = str_repeat('Training report. ', 1000);
    expect(ScamSignals::hasOutsideContact('Call +225 07 12 34 56 78. '.$filler))->toBeTrue()
        ->and(ScamSignals::hasOutsideContact($filler.' Call +225 07 12 34 56 78'))->toBeTrue()
        ->and(ScamSignals::hasOutsideContact($filler))->toBeFalse();
});
