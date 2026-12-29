<?php

/*
 * B259 (career numbers: "1 goals", "1 career entries") and the B74 follow-up (Russian / Arabic counts in one word form
 * outside "For clubs"): the texts are plural keys (<key>.one / .few / .many / .other, spec 69b-plurals.json), used as
 * t('<key>', { count }) by the pages.
 */

const PLURAL_LANGS = ['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'];

/** Plural key => placeholders every form keeps. */
const PLURAL_KEYS = [
    'career.kpi.matches_count' => [],
    'career.kpi.goals_count' => [],
    'career.kpi.assists_count' => [],
    'career.kpi.entries_count' => [],
    'virtual_trials.club.age_count' => ['{count}'],
    'opportunities.count_total' => ['{shown}', '{count}'],
    'home.steps.training_count' => ['{done}', '{count}'],
    'virtual_trials.drills_done_count' => ['{done}', '{count}'],
    'virtual_trials.upload_all_count' => [],
    'passport.confirm_minor.text_count' => ['{count}'],
];

function pluralCatalog(string $lang): array
{
    return json_decode(file_get_contents(base_path("../packages/shared/src/i18n/locales/$lang.json")), true);
}

it('has every plural form each language needs, and no plain key that would win over them (B259, B74)', function () {
    $needs = ['ru' => ['one', 'few', 'many', 'other'], 'ar' => ['zero', 'one', 'two', 'few', 'many', 'other'], 'zh' => ['other']];
    foreach (PLURAL_LANGS as $lang) {
        $messages = pluralCatalog($lang);
        foreach (PLURAL_KEYS as $key => $params) {
            // translate() reads a plain key first: it must not exist, or the forms are never used.
            expect($messages)->not->toHaveKey($key);
            foreach ($needs[$lang] ?? ['one', 'other'] as $form) {
                expect($messages)->toHaveKey("$key.$form");
                foreach ($params as $param) {
                    // The Arabic dual says "two" without the number (decisions.md 2026-12-29 "Plural forms").
                    if ($lang === 'ar' && $form === 'two' && $param === '{count}') {
                        continue;
                    }
                    expect($messages["$key.$form"])->toContain($param);
                }
            }
        }
    }
});

it('reads "1 goal", "1 career entry" and the Russian / Arabic forms (B259)', function () {
    $en = pluralCatalog('en');
    $ru = pluralCatalog('ru');
    $ar = pluralCatalog('ar');
    expect($en['career.kpi.goals_count.one'])->toBe('goal')
        ->and($en['career.kpi.goals_count.other'])->toBe('goals')
        ->and($en['career.kpi.entries_count.one'])->toBe('career entry')
        ->and($en['career.kpi.matches_count.one'])->toBe('match')
        ->and($en['career.kpi.assists_count.one'])->toBe('assist')
        ->and($ru['career.kpi.goals_count.one'])->toBe('гол')
        ->and($ru['career.kpi.goals_count.few'])->toBe('гола')
        ->and($ru['career.kpi.goals_count.many'])->toBe('голов')
        ->and($ar['career.kpi.goals_count.two'])->toBe('أهداف')
        ->and($ar['career.stat.goals_count.two'])->toBe('هدفان')
        ->and($ar['virtual_trials.club.age_count.two'])->toBe('سنتان')
        ->and($ru['virtual_trials.club.age_count.one'])->toBe('{count} год')
        ->and($ru['virtual_trials.club.age_count.many'])->toBe('{count} лет')
        ->and($ru['passport.confirm_minor.text_count.few'])->toContain('вам {count} года,')
        ->and($ar['virtual_trials.club.age_count.few'])->toBe('{count} سنوات');
});

it('uses the plural keys on the pages (My career, Career confirmations, Career checks and the B74 places)', function () {
    $js = base_path('resources/js');
    $uses = [
        'pages/career/index.tsx' => ["'career.kpi.goals_count'", "'career.kpi.entries_count'", '{ count: value }'],
        'components/career/club-confirmations.tsx' => ['career.stat.${k}_count`, { count:'],
        'pages/admin/career-checks.tsx' => ['career.stat.${k}_count`, { count:'],
        'pages/card/show.tsx' => ["'career.stat.goals_count'", "'player_card.career_more', { count: card.career.length }"],
        'pages/opportunities/index.tsx' => ["'opportunities.count_total'"],
        'pages/virtual-trials/index.tsx' => ["'virtual_trials.drills_done_count'", "'virtual_trials.upload_all_count'", "'virtual_trials.club.age_count'"],
        'pages/club-offers/index.tsx' => ["'virtual_trials.club.age_count'"],
        'pages/trial-days/index.tsx' => ["'virtual_trials.club.age_count'"],
        'components/passport/edit-dialog.tsx' => ["'passport.confirm_minor.text_count'"],
    ];
    foreach ($uses as $file => $needles) {
        $code = file_get_contents("$js/$file");
        foreach ($needles as $needle) {
            expect($code)->toContain($needle);
        }
        expect($code)->not->toMatch("/'(career\\.kpi\\.(matches|goals|assists|entries)|opportunities\\.count|virtual_trials\\.(drills_done|upload_all|club\\.age)|passport\\.confirm_minor\\.text)'/");
    }
});
