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

// B270: a long text in Russian takes about 35 ms per 10,000 characters on an idle PC, the "pathological" B230 cases no
// more than an ordinary one (the checker is linear), and a parallel suite on a busy PC slowed them to 114-153 ms. So a
// case over the 100 ms limit fails only when it also takes 4 times an ordinary text of the same length timed just then
// (or that text itself takes 500 ms): a busy PC slows both alike, while a real blow-up (B92: 290 ms - 1.8 s for 5,000
// characters) is still caught.
const SCAM_CHECK_ORDINARY_TEXT = 'Le club organise un essai pour les U17 le samedi 14 mars au stade municipal. Our academy trains five days a week. Клуб приглашает молодых игроков на просмотр в субботу. 俱乐部周六举行青训选拔。 يقيم النادي اختبارات للاعبين الشباب يوم السبت. El club busca un mediocentro. ';

function scamCheckTooSlow(float $ms, callable $ordinaryMs): bool
{
    if ($ms < 100) {
        return false;
    }
    $baseline = $ordinaryMs();

    return $ms >= 4 * $baseline || $baseline >= 500;
}

it('B270: a case over 100 ms fails only when an ordinary text is much quicker', function () {
    $never = fn (): float => throw new RuntimeException('not timed under 100 ms');
    expect(scamCheckTooSlow(60, $never))->toBeFalse()
        ->and(scamCheckTooSlow(114.4, fn (): float => 90))->toBeFalse()
        ->and(scamCheckTooSlow(153, fn (): float => 140))->toBeFalse()
        ->and(scamCheckTooSlow(290, fn (): float => 35))->toBeTrue()
        ->and(scamCheckTooSlow(1800, fn (): float => 140))->toBeTrue()
        ->and(scamCheckTooSlow(600, fn (): float => 520))->toBeTrue();
});

// B92: every rule takes linear time. The tester's pathological texts (5,000 characters) take 1-14 ms, with and without
// intl, without a PCRE error. B94: 2 warm-up runs, then the best of 5 runs under 100 ms, so a busy PC does not fail the
// test while a real blow-up (290 ms - 1.8 s, slow on every run) still does. B101: with `php artisan test --parallel`
// (4 processes on 4 cores) the median reached 51-92 ms; the best run is the one least slowed by the other processes
// (idle: 3-11 ms). A longer text is read as its first and last 5,000. B270: see scamCheckTooSlow().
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
        // B230: number words in other alphabets, read as far as MAX_CHECKED; B227: advice, then an amount
        'Russian number words (B230)' => $fill('семь один два три пять шесть ', 10000),
        'Chinese numerals in groups (B230)' => $fill('七七一二三四五六七 ', 10000),
        'Arabic number words (B230)' => $fill('سبعة واحد اثنين ثلاثة خمسة ', 10000),
        'Russian list after a phone word (B230)' => $fill('Номер: 7, 9, 10, 11, 14, 17, ', 10000),
        'Russian amounts in words (B230)' => $fill('пять тысяч рублей сто двести ', 10000),
        'advice then an amount (B227)' => $fill('Never pay late: 25 000 F before Friday. ', 10000),
        'Chinese advice then an amount (B227)' => $fill('不要给任何人转账，交500元 ', 10000),
        'Momo before amounts (B227)' => $fill('Momo me 20k momo-moi 20 000 F ', 10000),
        'Momo me, then number words (B227)' => $fill("momo me a the one two and twenty om me l'om nous ", 10000),
        'words between a guarantee and a contract (B234)' => $fill('guaranteed pro new big contract and visa is not ', 10000),
        'denied guarantees (B234)' => $fill('no pro contract is really not guaranteed, we cannot guarantee you a ', 10000),
        // B235, B236: registration amounts paid by a club, denied or asked for in a condition; phone words and look-alikes
        'registration amounts (B235)' => $fill('the club, which pays the 50 000 f registration fee of 20 000 f is paid by our club, never ask a 50 000 f registration, ', 10000),
        'conditions and denials (B235)' => $fill('if you don\'t pay the 50 000 f registration, si tu ne paies pas les 50 000 f d\'inscription, no 50 000 f registration, ', 10000),
        'phone words and look-alikes (B236)' => $fill('appelle le 77 l23 4s 67 llama: 1a, 2a, 3a y 4a звони 7 7 l 2 3 4 s 6 7 1990s !23 4$ ', 10000),
        // Offer checker follow-ups (2026-12-29): the new rules on long texts
        'visa costs and the club paying (follow-ups)' => $fill('Die Kosten für das Visum werden vom Verein bezahlt, стоимость визы оплачивается клубом, kosten für das ', 10000),
        'Arabic contract guarantees (follow-ups)' => $fill('لا يوجد ضمان عقد بدون ضمان ضمان ', 10000),
        'traditional Chinese (follow-ups)' => $fill('不保證簽約無法保證簽證費用俱樂部承擔', 10000),
        'Russian 100% (follow-ups)' => $fill('контракт будет 100% зарплаты виза у вас 100 % от ', 10000),
    ];
    $best = function (string $text): float {
        ScamSignals::check($text);
        ScamSignals::check($text);
        $times = [];
        for ($i = 0; $i < 5; $i++) {
            $start = hrtime(true);
            ScamSignals::check($text);
            $times[] = (hrtime(true) - $start) / 1e6;
        }

        return min($times);
    };
    $ordinary = $fill(SCAM_CHECK_ORDINARY_TEXT, 10000);
    ScamSignals::$useNfkc = $nfkc;
    try {
        foreach ($cases as $name => $text) {
            $ms = $best($text);
            $baseline = null;
            $tooSlow = scamCheckTooSlow($ms, function () use ($best, $ordinary, &$baseline): float {
                return $baseline = $best($ordinary);
            });
            expect(preg_last_error())->toBe(PREG_NO_ERROR, $name)
                ->and($tooSlow)->toBeFalse(sprintf('%s: best of 5 %.1f ms (ordinary text of 10,000 characters: %s ms)', $name, $ms, $baseline === null ? '-' : sprintf('%.1f', $baseline)));
        }
    } finally {
        ScamSignals::$useNfkc = true;
    }
})->with(['with intl' => true, 'without intl' => false]);

// B227: PCRE refuses a compiled pattern over 64K code units ("regular expression is too large"): preg_replace() then
// returns null, read as an empty text, and every warning sign is lost without an error. The money rule and NOT_SIGNS are
// the largest (PCRE copies a lookahead with a counted repeat once per count). Each pattern must compile, with room for
// 2,000 more characters (a host may run another PCRE version).
it('compiles every pattern within the PCRE size limit', function () {
    // One or more patterns per flag (the money words of 2026-12-29 are a second pattern).
    $patterns = [];
    foreach ((new ReflectionMethod(ScamSignals::class, 'rules'))->invoke(null) as $flag => $list) {
        foreach ($list as $i => $pattern) {
            $patterns["$flag #$i"] = $pattern;
        }
    }
    $patterns['NOT_SIGNS'] = (new ReflectionMethod(ScamSignals::class, 'notSigns'))->invoke(null);
    $patterns['REGISTRATION_NOT_SIGNS'] = (new ReflectionMethod(ScamSignals::class, 'registrationNotSigns'))->invoke(null);
    foreach ($patterns as $name => $pattern) {
        expect($pattern)->toEndWith('~u');
        $wider = substr($pattern, 0, -2).str_repeat('|(?:abcdefghij|klmnopqrst)', 80).'~u';
        expect(@preg_match($pattern, 'x'))->not->toBeFalse("$name does not compile (over the PCRE size limit?)")
            ->and(@preg_match($wider, 'x'))->not->toBeFalse("$name: less than 2,000 characters left under the PCRE size limit");
    }
});

it('reads a text longer than MAX_CHECKED at both ends', function () {
    $filler = str_repeat('Training report. ', 1000);
    expect(ScamSignals::hasOutsideContact('Call +225 07 12 34 56 78. '.$filler))->toBeTrue()
        ->and(ScamSignals::hasOutsideContact($filler.' Call +225 07 12 34 56 78'))->toBeTrue()
        ->and(ScamSignals::hasOutsideContact($filler))->toBeFalse();
});

// Offer checker follow-ups (2026-12-29): the traditional Chinese map is the same in both copies (offerChecker.ts
// TRADITIONAL, SIMPLIFIED), one simplified character for each traditional one.
it('reads traditional Chinese characters with the same map as the shared checker', function () {
    $source = file_get_contents(__DIR__.'/../../../packages/shared/src/offerChecker.ts');
    preg_match('~export const TRADITIONAL =\s*"([^"]+)"~u', $source, $traditional);
    preg_match('~export const SIMPLIFIED =\s*"([^"]+)"~u', $source, $simplified);
    expect($traditional[1] ?? null)->toBe(ScamSignals::TRADITIONAL)
        ->and($simplified[1] ?? null)->toBe(ScamSignals::SIMPLIFIED)
        ->and(mb_strlen(ScamSignals::TRADITIONAL))->toBe(mb_strlen(ScamSignals::SIMPLIFIED))
        ->and(ScamSignals::check('保證簽約，簽證費500元')['flags'])->toBe(ScamSignals::check('保证签约，签证费500元')['flags'])
        ->and(ScamSignals::check('不保證簽約。')['flags'])->toBe([]);
});
