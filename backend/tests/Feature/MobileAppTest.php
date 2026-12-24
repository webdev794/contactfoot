<?php

// Phone app part 1 (mobile/, Expo; decisions.md 2026-12-24): the app reads the website's shared locale files and menu
// (packages/shared), so every text key it uses must exist in the 8 languages, and the API it calls must exist here.

/** Every .ts / .tsx file of the app's own code. */
function mobileSources(): array
{
    $dir = base_path('../mobile/src');
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    $out = [];
    foreach ($files as $file) {
        if (preg_match('/\.tsx?$/', $file->getFilename())) {
            $out[$file->getPathname()] = file_get_contents($file->getPathname());
        }
    }

    return $out;
}

it('has every text the app shows in all 8 languages', function () {
    $source = implode("\n", mobileSources());
    preg_match_all("/\\bt\\('([a-z_]+(?:\\.[a-z_]+)+)'/", $source, $m);
    $keys = $m[1];
    // Keys built from page ids: menu labels, page titles and subtitles, the Home "All services" subtitles.
    $nav = file_get_contents(base_path('../packages/shared/src/nav.ts'));
    preg_match_all("/\\{ id: '([a-z_]+)', path:/", $nav, $pages);
    foreach ($pages[1] as $id) {
        $keys[] = "nav.$id";
        $keys[] = "pages.$id.title";
        $keys[] = "pages.$id.subtitle";
        if ($id !== 'home' && $id !== 'admin' && $id !== 'club_offers') {
            $keys[] = "services.$id";
        }
    }
    $keys = array_values(array_unique($keys));
    expect(count($keys))->toBeGreaterThan(100)
        ->and($keys)->toContain('app.open_website', 'app.not_in_app', 'home.recommended_guest', 'header.language', 'nav.my_space');

    $dir = base_path('../packages/shared/src/i18n/locales');
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $messages = json_decode(file_get_contents("$dir/$lang.json"), true);
        expect(array_values(array_filter($keys, fn ($k) => ($messages[$k] ?? '') === '')))->toBe([], "$lang is missing keys");
    }
});

it('uses the shared code instead of copies, and calls an API route that exists', function () {
    $sources = mobileSources();
    $all = implode("\n", $sources);
    // The menu, the languages and the translations come from packages/shared.
    expect($all)->toContain("from '@shared/nav'")
        ->and($all)->toContain("from '@shared/i18n'")
        ->and(json_decode(file_get_contents(base_path('../mobile/tsconfig.json')), true)['compilerOptions']['paths']['@shared/*'])
        ->toBe(['../packages/shared/src/*']);
    // No copied locale file in the app.
    expect(glob(base_path('../mobile/src/**/*.json')) ?: [])->toBe([]);

    // The API base comes from EXPO_PUBLIC_API_URL, by default the test server in its subfolder; the endpoint exists.
    $config = file_get_contents(base_path('../mobile/src/lib/config.ts'));
    expect($config)->toContain('process.env.EXPO_PUBLIC_API_URL')
        ->and($config)->toContain("'https://testcaresortwork.co.in/ContactFoot'")
        ->and($config)->toContain('/api/v1/');
    expect($all)->toContain("getJson<{ stats?: Partial<HomeStats> }>('home')");
    $this->getJson('/api/v1/home')->assertOk()->assertJsonStructure(['stats' => ['open_offers', 'countries_covered', 'new_today']]);
});

it('keeps the guest menu as the website: no Administration, no My posted offers', function () {
    $pages = file_get_contents(base_path('../mobile/src/lib/pages.ts'));
    expect($pages)->toContain('!page.adminOnly && !page.clubOnly');
    $screen = file_get_contents(base_path('../mobile/src/app/page/[id].tsx'));
    expect($screen)->toContain('!p.adminOnly && !p.clubOnly');
});
