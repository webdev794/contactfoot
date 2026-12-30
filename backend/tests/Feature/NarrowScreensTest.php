<?php

/*
 * Pages on 320–360 px phones (the app's WebView, tester job 11): layout rules checked in the source, as the browser
 * checks are done by the tester. B256 hero titles, B257 the application steps, B258 the Opportunities column.
 */

function jsSource(string $path): string
{
    return file_get_contents(resource_path("js/$path"));
}

it('B256: the green band is one shrinkable column on a phone and its title breaks a long word', function () {
    $hero = jsSource('components/site/site-hero.tsx');
    expect($hero)->toContain('grid max-w-[1320px] grid-cols-[minmax(0,1fr)]')
        ->toContain('md:grid-cols-[minmax(0,1fr)_auto]')
        ->toMatch('/<h1 className="[^"]*\bbreak-words\b[^"]*\bhyphens-auto\b/')
        ->toMatch('/<p className="text-chalk[^"]*\bbreak-words\b/')
        ->toContain('<div className="min-w-0">');
});

it('B257: the steps of "My applications" are two a row below 400 px and never run into each other', function () {
    $panels = jsSource('components/opportunities/side-panels.tsx');
    expect($panels)->toContain('grid grid-cols-2 gap-1.5 text-[12px] min-[400px]:grid-cols-4')
        ->not->toContain('grid grid-cols-4 gap-1.5')
        ->toContain("cn('min-w-0 break-words hyphens-auto', done");
});

it('B258: the Opportunities board is one shrinkable column below 980 px and its filters fit 288 px', function () {
    $page = jsSource('pages/opportunities/index.tsx');
    expect($page)->toContain('grid grid-cols-[minmax(0,1fr)] items-start gap-[22px] min-[980px]:grid-cols-[minmax(0,1.9fr)_minmax(300px,1fr)]');
    // From 640 px the type and continent selects share a row: their minimum widths + the 10 px gap stay within 320 − 2 × 16 px.
    preg_match("/cn\\(control, 'min-w-\\[(\\d+)px\\] flex-1(?: max-sm:basis-full)?'\\)}\\s*>\\s*<option value=\"\">\\{t\\('opportunities.filter.all_types'\\)/", $page, $type);
    preg_match("/cn\\(control, 'min-w-\\[(\\d+)px\\] flex-1(?: max-sm:basis-full)?'\\)}\\s*>\\s*<option value=\"\">\\{t\\('opportunities.filter.all_continents'\\)/", $page, $continent);
    expect($type)->toHaveCount(2)->and($continent)->toHaveCount(2)
        ->and((int) $type[1] + 10 + (int) $continent[1])->toBeLessThanOrEqual(288);
});

it('B290: on a phone the Opportunities search box has its own row and the selects take the full width', function () {
    $page = jsSource('pages/opportunities/index.tsx');
    // Each select is full width below 640 px, so "Todas las posiciones" / "Todas as posições" are never cut.
    foreach (['all_positions', 'all_types', 'all_continents', 'all_countries'] as $key) {
        expect($page)->toMatch("/cn\\(control, '[^']*\\bmax-sm:basis-full\\b[^']*'\\)}\\s*>\\s*<option value=\"\">\\{t\\('opportunities.filter.$key'\\)/");
    }
    // The search box fills its row; Search, Saved and Women's football wrap under it inside the same form.
    expect($page)->toContain('<form onSubmit={submitSearch} role="search" className="flex min-w-[220px] flex-1 flex-wrap gap-2.5">')
        ->toMatch("/placeholder=\\{t\\('opportunities.filter.search'\\)\\}[^>]*className=\\{cn\\(control, 'min-w-\\[180px\\] flex-1 max-sm:basis-full'\\)\\}/s")
        ->toMatch('/role="search"(?:(?!<\\/form>).)*opportunities\\.filter\\.saved(?:(?!<\\/form>).)*opportunities\\.tag\\.womens(?:(?!<\\/form>).)*<\\/form>/s');
});

it('B291: titles in Arabic get a taller line height than the Latin 1.05, so their lines never overlap', function () {
    $css = file_get_contents(resource_path('css/app.css'));
    expect($css)->toMatch('/h3 \\{\\s*font-family: var\\(--font-display\\);\\s*font-weight: 800;\\s*line-height: 1\\.05;/')
        ->toMatch('/:lang\\(ar\\) :is\\(h1, h2, h3\\) \\{\\s*line-height: 1\\.3;/');
});

it('B260: the Light / Dark / System buttons break labels only between words and wrap to a new row', function () {
    $tabs = jsSource('components/appearance-tabs.tsx');
    expect($tabs)->toContain("'inline-flex max-w-full flex-wrap gap-1 rounded-lg bg-neutral-100 p-1 break-words dark:bg-neutral-800'");
    // The Settings card around them breaks anywhere: the buttons' own break-words is what keeps whole words.
    expect(jsSource('layouts/settings/layout.tsx'))->toContain('[overflow-wrap:anywhere]');
});

it('B262: a long club name without spaces wraps in Career confirmations and on Administration › Career checks', function () {
    $club = jsSource('components/career/club-confirmations.tsx');
    expect($club)->toContain('<p className="text-mute mt-1 max-w-[90ch] text-sm [overflow-wrap:anywhere]">{t(\'career.club.intro\'')
        ->toMatch("/text-\\[15px\\] \\[overflow-wrap:anywhere\\]\">\\s*\\{t\\('career\\.club\\.empty'/")
        ->toMatch('/<span dir="auto" className="min-w-0 \[overflow-wrap:anywhere\]">\s*\{row\.club_name\}/');
    $admin = jsSource('pages/admin/career-checks.tsx');
    expect($admin)->toMatch('/<span dir="auto" className="min-w-0 font-semibold \[overflow-wrap:anywhere\]">\s*\{e\.club_name\}/')
        ->toMatch("/cn\\(\\s*'text-sm \\[overflow-wrap:anywhere\\]',\\s*e\\.club\\.status === 'rejected'/");
});
