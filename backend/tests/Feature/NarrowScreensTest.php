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
    // The type and continent selects share a row: their minimum widths + the 10 px gap stay within 320 − 2 × 16 px.
    preg_match("/cn\\(control, 'min-w-\\[(\\d+)px\\] flex-1'\\)}\\s*>\\s*<option value=\"\">\\{t\\('opportunities.filter.all_types'\\)/", $page, $type);
    preg_match("/cn\\(control, 'min-w-\\[(\\d+)px\\] flex-1'\\)}\\s*>\\s*<option value=\"\">\\{t\\('opportunities.filter.all_continents'\\)/", $page, $continent);
    expect($type)->toHaveCount(2)->and($continent)->toHaveCount(2)
        ->and((int) $type[1] + 10 + (int) $continent[1])->toBeLessThanOrEqual(288);
});
