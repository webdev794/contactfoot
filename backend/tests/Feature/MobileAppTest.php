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
    // Title keys of the pages opened above the tabs (sign-in, the bell, the account).
    preg_match_all("/title: '([a-z_]+(?:\\.[a-z_]+)+)'/", $source, $titles);
    $keys = array_merge($keys, $titles[1]);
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
        ->and($keys)->toContain('app.load_error', 'app.retry', 'app.loading', 'app.signing_out', 'home.recommended_guest', 'header.language', 'nav.my_space', 'account.sign_in_title', 'notifications.title', 'header.sign_out');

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

it('shows the menu as the website: Administration for admins, My posted offers for clubs and academies', function () {
    $pages = file_get_contents(base_path('../mobile/src/lib/pages.ts'));
    expect($pages)->toContain("if (page.adminOnly) return role === 'admin';")
        ->and($pages)->toContain('if (page.clubOnly) return role !== null && CLUB_ROLES.includes(role);')
        ->and($pages)->toContain("const CLUB_ROLES = ['club', 'academy'];");
    // Every menu tab and the Menu use these rules with the role from /app/badge (none known: the guest's menu).
    $group = file_get_contents(base_path('../mobile/src/components/group-tab.tsx'));
    expect($group)->toContain('groupPages(group, role)');
    $menu = file_get_contents(base_path('../mobile/src/app/(tabs)/menu.tsx'));
    expect($menu)->toContain("groupPages('football', role)")->and($menu)->toContain("groupPages('data', role)");
});

// Phone app part 2 (decisions.md 2026-12-24): every page but Home is the website's page in a WebView.
it('opens the website pages in the app with the website contract', function () {
    $view = file_get_contents(base_path('../mobile/src/components/site-view.tsx'));
    $shared = file_get_contents(base_path('../packages/shared/src/appWeb.ts'));
    // APP MODE marker, language, cookies kept, Android back, error panel, other sites outside, file inputs, downloads.
    expect($shared)->toContain("APP_USER_AGENT_MARKER = 'ContactfootApp/1'")
        ->and($view)->toContain('applicationNameForUserAgent={APP_USER_AGENT_MARKER}')
        ->and($view)->toContain('sharedCookiesEnabled')
        ->and($view)->toContain("BackHandler.addEventListener('hardwareBackPress'")
        ->and($view)->toContain("t('app.load_error')")
        ->and($view)->toContain("t('app.retry')")
        ->and($view)->toContain('linkAction(SITE_URL, req.url)')
        ->and($view)->toContain('allowFileAccess={false}')
        ->and($view)->toContain('Share.share(');
    expect(file_get_contents(base_path('../mobile/src/lib/config.ts')))->toContain('sitePageUrl(SITE_URL, path, locale)');
    // The browser version is a frame.
    expect(file_get_contents(base_path('../mobile/src/components/site-view.web.tsx')))->toContain("createElement('iframe'");
    // Badge: the website's /app/badge with the session cookie.
    $account = file_get_contents(base_path('../mobile/src/lib/account.tsx'));
    expect($account)->toContain("siteUrl('/app/badge')")->and($account)->toContain("credentials: 'include'");
    // No more "Open on the website" placeholder screens.
    expect(file_exists(base_path('../mobile/src/components/page-placeholder.tsx')))->toBeFalse();

    // The pages the app opens exist on the website: every menu page, sign-in, sign-up, the bell, the account, sign-out.
    preg_match_all("/path: '([^']+)'/", file_get_contents(base_path('../mobile/src/lib/pages.ts')), $extra);
    expect($extra[1])->toBe(['/login', '/register', '/notifications', '/settings/profile', '/settings/profile']);
    $this->get('/login')->assertOk();
    $this->get('/register')->assertOk();
    $this->get('/notifications')->assertRedirect(route('login'));
    $this->get('/settings/profile')->assertRedirect(route('login'));
    expect(route('logout', absolute: false))->toBe('/logout');
    preg_match_all("/\\{ id: '[a-z_]+', path: '([^']+)'/", file_get_contents(base_path('../packages/shared/src/nav.ts')), $paths);
    expect(count($paths[1]))->toBeGreaterThan(20);
    foreach ($paths[1] as $path) {
        expect($this->get($path)->status())->toBeIn([200, 302], $path);
    }
});

it('has the Android build setup: identity, permissions, icons and an APK profile', function () {
    $app = json_decode(file_get_contents(base_path('../mobile/app.json')), true)['expo'];
    expect($app['name'])->toBe('Contactfoot')
        ->and($app['version'])->toBe('1.0.0')
        ->and($app['android']['package'])->toBe('com.contactfoot.app')
        ->and($app['android']['versionCode'])->toBe(1)
        ->and($app['android']['permissions'])->toContain('android.permission.CAMERA');
    foreach (['icon.png', 'android-icon-foreground.png'] as $icon) {
        [$w, $h] = getimagesize(base_path("../mobile/assets/images/$icon"));
        expect([$w, $h])->toBe([1024, 1024]);
    }
    expect(file_exists(base_path('../mobile/assets/images/splash-icon.png')))->toBeTrue();
    $eas = json_decode(file_get_contents(base_path('../mobile/eas.json')), true);
    expect($eas['build']['preview']['android']['buildType'])->toBe('apk')
        ->and($eas['build']['preview']['env']['EXPO_PUBLIC_API_URL'])->toBe('https://testcaresortwork.co.in/ContactFoot');
    $deps = json_decode(file_get_contents(base_path('../mobile/package.json')), true)['dependencies'];
    expect($deps)->toHaveKey('react-native-webview');
});
