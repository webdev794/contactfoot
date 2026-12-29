<?php

use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\URL;

// The prototype's tab icon on every page (decisions.md 2026-12-29): favicon.ico and apple-touch-icon.png in public/,
// linked with asset() so the /ContactFoot subfolder is kept.

afterEach(function () {
    URL::forceRootUrl(null);
    URL::forceScheme(null);
});

it('ships a real icon file and a home screen icon', function () {
    $ico = file_get_contents(public_path('favicon.ico'));
    $touch = file_get_contents(public_path('apple-touch-icon.png'));

    // ICO header: reserved 0, type 1 (icon), 4 images (16, 32, 48, 64 px).
    expect(unpack('vreserved/vtype/vcount', substr($ico, 0, 6)))->toBe(['reserved' => 0, 'type' => 1, 'count' => 4])
        ->and(substr($touch, 0, 8))->toBe("\x89PNG\r\n\x1a\n")
        ->and(getimagesizefromstring($touch)[0])->toBe(180)
        ->and(getimagesizefromstring($touch)[1])->toBe(180);
});

it('links the icons on the site pages, the 429 and error pages and the deploy page', function () {
    $links = '<link rel="icon" href="'.asset('favicon.ico').'" sizes="any">';
    $touch = '<link rel="apple-touch-icon" href="'.asset('apple-touch-icon.png').'">';

    $this->withoutVite()->get('/')->assertOk()->assertSee($links, false)->assertSee($touch, false);
    $this->get('/no-such-page-here')->assertNotFound()->assertSee($links, false);
    expect(view('errors.429')->render())->toContain($links)
        ->and(view('deploy.form', ['ok' => null, 'steps' => null, 'action' => '/_deploy/run', 'canSeed' => false])->render())->toContain($links);
});

it('keeps the subfolder in the icon addresses', function () {
    AppServiceProvider::useAppUrlAsRoot('https://example.test/ContactFoot');

    expect(view('partials.favicon')->render())
        ->toContain('<link rel="icon" href="https://example.test/ContactFoot/favicon.ico" sizes="any">')
        ->toContain('<link rel="apple-touch-icon" href="https://example.test/ContactFoot/apple-touch-icon.png">');
});
