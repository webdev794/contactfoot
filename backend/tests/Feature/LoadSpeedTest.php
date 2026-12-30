<?php

// Offers board under 3 s on 3G (decisions.md 2026-12-30): the page preloads only its own language's translation chunk,
// fonts come from our own host (no blocking stylesheet from another site), hashed build files are cached for a year, and
// "Copy my data" includes the account's email check (stream B's left-over item on this task).

use App\Models\EmailCheck;
use App\Models\User;
use App\Services\LocaleCatalog;
use Illuminate\Support\Facades\File;

const LOCALE_CHUNKS = ['fr' => 'fr-AAAAaaaa', 'en' => 'en-BBBBbbbb', 'es' => 'es-CCCCcccc', 'pt' => 'pt-DDDDdddd',
    'de' => 'de-EEEEeeee', 'ru' => 'ru-FFFFffff', 'zh' => 'zh-GGGGgggg', 'ar' => 'ar-HHHHhhhh'];

/** A public folder of its own with a Vite manifest like the real build's (keys as Vite writes them). */
function fakeBuild(bool $withLocales = true): string
{
    $public = storage_path('framework/testing/load-speed-'.uniqid());
    $GLOBALS['loadSpeedDirs'][] = $public;
    File::ensureDirectoryExists($public.'/build');
    $manifest = [
        'resources/js/app.tsx' => ['file' => 'assets/app-Zz123456.js', 'src' => 'resources/js/app.tsx', 'isEntry' => true],
        'resources/js/pages/opportunities/index.tsx' => ['file' => 'assets/index-Yy123456.js', 'src' => 'resources/js/pages/opportunities/index.tsx', 'isEntry' => true],
        'resources/js/pages/home.tsx' => ['file' => 'assets/home-Xx123456.js', 'src' => 'resources/js/pages/home.tsx', 'isEntry' => true],
    ];
    if ($withLocales) {
        foreach (LOCALE_CHUNKS as $locale => $file) {
            $manifest["../packages/shared/src/i18n/locales/{$locale}.json"] = ['file' => "assets/{$file}.js", 'name' => $locale, 'src' => "../packages/shared/src/i18n/locales/{$locale}.json", 'isDynamicEntry' => true];
        }
    }
    File::put($public.'/build/manifest.json', json_encode($manifest));
    app()->usePublicPath($public);

    return $public;
}

afterEach(function () {
    foreach ($GLOBALS['loadSpeedDirs'] ?? [] as $dir) {
        File::deleteDirectory($dir);
    }
    $GLOBALS['loadSpeedDirs'] = [];
});

test('each page preloads its own language chunk only, never the other seven', function (string $locale) {
    fakeBuild();

    $html = $this->withCookie('locale', $locale)->get('/opportunities')->assertOk()->getContent();

    expect($html)->toContain('<html lang="'.$locale.'"')
        ->toContain('<link rel="modulepreload" href="'.url('build/assets/'.LOCALE_CHUNKS[$locale].'.js').'">');
    foreach (LOCALE_CHUNKS as $other => $file) {
        if ($other !== $locale) {
            expect($html)->not->toContain($file);
        }
    }
})->with(['fr', 'en', 'ar', 'zh', 'ru']);

test('no font stylesheet from Google blocks the first paint, in any language', function (string $locale) {
    fakeBuild();

    $this->withCookie('locale', $locale)->get('/')->assertOk()
        ->assertDontSee('fonts.googleapis.com', false)
        ->assertDontSee('fonts.gstatic.com', false);
})->with(['fr', 'zh', 'ar']);

test('a build without the language chunk, an unknown language or the dev server: no preload, the page still works', function () {
    fakeBuild(withLocales: false);
    $this->get('/opportunities')->assertOk()->assertDontSee('modulepreload" href="'.url('build/assets/fr-'), false);
    expect(LocaleCatalog::url('fr'))->toBeNull();

    $public = fakeBuild();
    expect(LocaleCatalog::url('fr'))->toBe(url('build/assets/fr-AAAAaaaa.js'))
        ->and(LocaleCatalog::url('xx'))->toBeNull()
        ->and(LocaleCatalog::url('../en'))->toBeNull();

    File::put($public.'/hot', 'http://127.0.0.1:5173');
    expect(LocaleCatalog::url('fr'))->toBeNull();
});

test('fonts are self-hosted with font-display swap, and Chinese loads its Google font only on Chinese pages', function () {
    $css = File::get(resource_path('css/fonts.css'));
    preg_match_all('/@font-face \{(.*?)\}/s', $css, $faces);

    expect($faces[1])->not->toBeEmpty();
    foreach ($faces[1] as $face) {
        expect($face)->toContain('font-display: swap;')->toContain('unicode-range:');
        preg_match("/url\\('\\.\\.\\/fonts\\/([^']+)'\\)/", $face, $m);
        expect(File::exists(resource_path('fonts/'.$m[1])))->toBeTrue($m[1]);
    }
    expect(File::get(resource_path('css/app.css')))->toContain("@import './fonts.css';")
        ->and(File::exists(resource_path('fonts/OFL.txt')))->toBeTrue()
        ->and(File::get(resource_path('js/lib/i18n.ts')))->toContain("locale !== 'zh'");
});

test('.htaccess caches only the hashed build files for a year', function () {
    $htaccess = File::get(public_path('.htaccess'));
    expect(preg_match('/<IfModule mod_headers\.c>\s*<FilesMatch "([^"]+)">\s*Header set Cache-Control "public, max-age=31536000, immutable"\s*<\/FilesMatch>\s*<\/IfModule>/', $htaccess, $m))->toBe(1);
    $pattern = '/'.str_replace('/', '\/', $m[1]).'/';

    // Built names (Vite: <name>-<8-character hash>.<ext>), also those of today's build when there is one.
    $built = ['app-OopH5PPO.js', 'app-yf80s9P2.css', 'index-B37mpTSv.js', 'barlow-latin-400-qiz4-Cze.woff2', 'offerChecker-Bv350o_1.js', 'app--abcdefg.js'];
    foreach (glob(public_path('build/assets/*.{js,css,woff2}'), GLOB_BRACE) ?: [] as $file) {
        $built[] = basename($file);
    }
    foreach ($built as $name) {
        expect(preg_match($pattern, $name))->toBe(1, $name);
    }

    // Every other file the site serves keeps the host's normal rules (FilesMatch reads only the name).
    $others = ['manifest.json', 'index.php', 'favicon.ico', 'robots.txt', 'data-saver.css', 'app.js', 'contactfoot-logo.webp', 'photo-abcdefgh.jpg'];
    foreach (File::allFiles(public_path()) as $file) {
        if (! str_starts_with(str_replace('\\', '/', $file->getRelativePathname()), 'build/') && ! str_starts_with(str_replace('\\', '/', $file->getRelativePathname()), 'storage/')) {
            $others[] = $file->getFilename();
        }
    }
    foreach ($others as $name) {
        expect(preg_match($pattern, $name))->toBe(0, $name);
    }
});

test('Copy my data includes the address waiting for its email check and when the link was sent', function () {
    $user = User::factory()->create(['email' => 'yaya@example.com']);

    $this->actingAs($user)->getJson('/account/export')->assertOk()->assertJsonPath('email_check', null);

    EmailCheck::create(['user_id' => $user->id, 'email' => 'yaya@example.com', 'sent_at' => '2026-12-30 09:15:00']);
    $other = User::factory()->create(['email' => 'other@example.com']);
    EmailCheck::create(['user_id' => $other->id, 'email' => 'other@example.com', 'sent_at' => now()]);

    $response = $this->actingAs($user)->getJson('/account/export')->assertOk()
        ->assertJsonPath('email_check.email', 'yaya@example.com')
        ->assertJsonPath('email_check.link_sent_at', '2026-12-30T09:15:00+00:00');
    expect($response->json('email_check.started_at'))->not->toBeNull()
        ->and($response->getContent())->not->toContain('other@example.com');
});
