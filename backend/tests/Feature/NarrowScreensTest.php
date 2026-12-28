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
