<?php

/*
 * Accessibility pass part 1 (launch gate, notes/accessibility.md, decisions.md 2026-12-30). The browser checks are made
 * by scripts/a11y/audit.mjs and the tester; these tests keep the server-side parts and the shared rules in place.
 */

use App\Models\User;

function a11ySource(string $path): string
{
    return file_get_contents(resource_path($path));
}

it('gives every page the visitor\'s language and direction on <html>, in all 8 languages', function (string $locale, string $dir) {
    foreach (['/', '/opportunities', '/login', '/privacy'] as $path) {
        $this->withCookie('locale', $locale)->get($path)
            ->assertOk()
            ->assertSee("<html lang=\"$locale\" dir=\"$dir\">", false);
    }

    $user = User::factory()->create(['language' => $locale]);
    $this->actingAs($user)->withCookie('locale', $locale)->get('/settings/profile')
        ->assertOk()
        ->assertSee("<html lang=\"$locale\" dir=\"$dir\">", false);
})->with([
    ['fr', 'ltr'], ['en', 'ltr'], ['es', 'ltr'], ['pt', 'ltr'], ['de', 'ltr'], ['ru', 'ltr'], ['zh', 'ltr'], ['ar', 'rtl'],
]);

it('gives error pages (403, 404) the page\'s language and direction on <html>', function (string $locale, string $dir) {
    // B307: the error layout (errors/minimal.blade.php) said lang="en" with no dir in every language.
    $this->withCookie('locale', $locale)->get('/no-such-page-b307')
        ->assertNotFound()
        ->assertSee("<html lang=\"$locale\" dir=\"$dir\">", false);

    $user = User::factory()->create(['language' => $locale]);
    $this->actingAs($user)->withCookie('locale', $locale)->get('/admin')
        ->assertForbidden()
        ->assertSee("<html lang=\"$locale\" dir=\"$dir\">", false);
})->with([['ar', 'rtl'], ['fr', 'ltr'], ['zh', 'ltr']]);

it('reloads with the chosen language when the address has ?lang= (language picker)', function () {
    // B308: a plain reload of /opportunities?lang=en set the cookie back to en.
    expect(a11ySource('js/components/site/language-picker.tsx'))->toContain("url.searchParams.set('lang', value);")
        ->toContain('window.location.replace(url.toString());');
    // The server applies ?lang= on a GET, so the new value wins.
    $this->get('/opportunities?lang=ar')->assertOk()->assertSee('<html lang="ar" dir="rtl">', false);
});

it('keeps "Skip to content" first and the page title band inside <main>', function () {
    $layout = a11ySource('js/layouts/site-layout.tsx');
    expect($layout)->toContain('href="#main"')
        ->toMatch('/<main id="main" tabIndex=\{-1\}[^>]*>\s*\{hero\}/');
    expect(a11ySource('js/layouts/app-layout.tsx'))->toMatch('/<main id="main" tabIndex=\{-1\}[^>]*>\s*\{hero\}/');
    // After an Inertia page change the focus goes to the new page's <main>.
    expect(a11ySource('js/app.tsx'))->toContain('watchPageFocus();');
});

it('gives buttons, summaries and checkbox labels a 44 px tap area on phones and 24 px elsewhere', function () {
    $css = a11ySource('css/app.css');
    expect($css)->toContain('--cf-hit: 24px;')
        ->toContain('--cf-hit: 44px;')
        ->toContain('@media (max-width: 767.98px), (pointer: coarse)')
        ->toContain('width: max(100%, var(--cf-hit));')
        ->toContain('height: max(100%, var(--cf-hit));')
        ->toContain('@media (prefers-reduced-motion: reduce)');
    expect(a11ySource('js/components/ui/button.tsx'))->toContain("sm: 'min-h-11 px-3 py-1.5 md:min-h-9'");
    expect(a11ySource('js/components/ui/dialog.tsx'))->toContain('absolute end-2 top-2 grid size-11');
});

it('has a focus ring that shows on light and dark backgrounds and field borders at 3:1', function () {
    $css = a11ySource('css/app.css');
    expect($css)->toContain('outline: 3px solid var(--color-sun);')
        ->toContain('box-shadow: 0 0 0 2px #10201a;')
        ->toContain('--cf-field: #788a80;')
        ->toContain('--cf-field: #62806f;')
        ->toContain('--input: var(--cf-field);');
});

it('draws the focus ring inside the buttons of a clipped (overflow-hidden) button group', function () {
    // B306: the ring outside the button is cut off by the group's overflow-hidden.
    expect(a11ySource('css/app.css'))->toContain(".focus-inset :focus-visible {\n        outline-offset: -3px;\n        box-shadow: inset 0 0 0 5px #10201a;");
    foreach (['js/pages/opportunities/index.tsx', 'js/pages/clubs/index.tsx', 'js/pages/free-agents/index.tsx', 'js/components/admin/admin-shell.tsx'] as $file) {
        foreach (explode("\n", a11ySource($file)) as $line) {
            if (str_contains($line, 'overflow-hidden rounded-[10px] border')) {
                expect($line)->toContain('focus-inset');
            }
        }
    }
    // B313: every segmented button group of the site (rounded 10 or 12 px, overflow-hidden, border), e.g. Plans'
    // Monthly / Yearly, News and Community categories, not only the four pages above.
    $groups = 0;
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('js')));
    foreach ($files as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'tsx') {
            continue;
        }
        foreach (explode("\n", file_get_contents($file->getPathname())) as $n => $line) {
            if (preg_match('/overflow-hidden rounded-\[1[02]px\] border(\s|"|$)/', $line)) {
                $groups++;
                expect(str_contains($line, 'focus-inset'))->toBeTrue($file->getFilename().':'.($n + 1));
            }
        }
    }
    expect($groups)->toBeGreaterThanOrEqual(8);
});

it('links each field error to its field and never uses a positive tabindex', function () {
    $error = a11ySource('js/components/input-error.tsx');
    expect($error)->toContain("setAttribute('aria-invalid', 'true')")
        ->toContain("setAttribute('aria-describedby'");
    // B305: FieldError (offer form, passport, admin…) is drawn by InputError, so it links its field the same way.
    expect(a11ySource('js/components/passport/fields.tsx'))->toContain('return <InputError message={message} role="alert" className="font-normal" />;');

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('js'), FilesystemIterator::SKIP_DOTS));
    $positive = [];
    foreach ($files as $file) {
        if (! preg_match('/\.tsx?$/', $file->getFilename())) {
            continue;
        }
        if (preg_match('/tabIndex=\{?["\']?[1-9]/', file_get_contents($file->getPathname()))) {
            $positive[] = $file->getFilename();
        }
    }
    expect($positive)->toBe([]);
});
