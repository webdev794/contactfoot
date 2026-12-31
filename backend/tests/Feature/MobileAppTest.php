<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\CoachProfile;
use App\Models\PlayerProfile;
use App\Models\User;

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
    // Keys chosen by the shared rules (the error texts by cause, part 4: LOAD_PROBLEM_TEXT, SAVED_COPY_TEXT).
    preg_match_all('/"(app\.[a-z_]+)"/', file_get_contents(base_path('../packages/shared/src/appUi.ts')), $shared);
    $keys = array_merge($keys, $shared[1]);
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
        ->and($keys)->toContain('app.next_trial_days', 'app.update_available', 'trial_days.spots_left', 'app.load_error', 'app.unavailable', 'app.unavailable_saved', 'app.offline_saved', 'app.retry', 'app.loading', 'app.signing_out', 'home.recommended_guest', 'header.language', 'nav.my_space', 'account.sign_in_title', 'notifications.title', 'header.sign_out');

    $dir = base_path('../packages/shared/src/i18n/locales');
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $messages = json_decode(file_get_contents("$dir/$lang.json"), true);
        // A plural text (part 6: trial_days.spots_left) is stored as key.one / key.other.
        expect(array_values(array_filter($keys, fn ($k) => ($messages[$k] ?? $messages["$k.other"] ?? '') === '')))->toBe([], "$lang is missing keys");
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
    expect($all)->toContain('getJson<unknown>(`home?lang=${encodeURIComponent(locale)}`)');
    $this->getJson('/api/v1/home?lang=en')->assertOk()->assertJsonStructure(['stats' => ['open_offers', 'countries_covered', 'new_today'], 'offers', 'trial_days', 'app' => ['latest_version', 'download_url']]);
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
        ->and($view)->toContain('t(LOAD_PROBLEM_TEXT[')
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
    expect($extra[1])->toBe(['/login', '/register', '/app/notifications', '/settings/profile', '/settings/profile']);
    $this->get('/login')->assertOk();
    $this->get('/register')->assertOk();
    $this->get('/app/notifications')->assertOk();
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

it('gives the tab labels a full line under their icons (B249)', function () {
    $tabs = file_get_contents(base_path('../mobile/src/app/(tabs)/_layout.tsx'));
    expect($tabs)->toContain("from '@shared/appUi'")
        ->and($tabs)->toContain('height: tabBarHeight(insets.bottom, fontScale)')
        ->and($tabs)->toContain('lineHeight: label.lineHeight')
        ->and($tabs)->toContain('allowFontScaling={false}');
    $ui = file_get_contents(base_path('../packages/shared/src/appUi.ts'));
    preg_match_all('/^  (height|labelLineHeight|iconBox|itemPadding|border): (\d+),$/m', $ui, $m);
    $bar = array_combine($m[1], array_map('intval', $m[2]));
    expect($bar['height'] - $bar['border'] - 2 * $bar['itemPadding'] - $bar['iconBox'])->toBeGreaterThanOrEqual($bar['labelLineHeight']);
});

it('draws the app texts in the website fonts, restarts by itself for a new direction and keeps the Home numbers', function () {
    $deps = json_decode(file_get_contents(base_path('../mobile/package.json')), true)['dependencies'];
    expect($deps)->toHaveKeys(['@expo-google-fonts/barlow', '@expo-google-fonts/barlow-condensed', 'expo-font']);
    $src = mobileSources();
    $byPath = [];
    foreach ($src as $path => $code) {
        $byPath[substr(str_replace('\\', '/', $path), strlen(str_replace('\\', '/', base_path('../mobile/src/'))))] = $code;
    }
    $file = fn (string $path) => $byPath[$path];
    // Every text goes through FontText (no raw react-native Text outside components/ui.tsx).
    foreach ($src as $path => $code) {
        if (! str_ends_with(str_replace('\\', '/', $path), 'components/ui.tsx')) {
            expect($code)->not->toMatch('/<Text[\s>]/');
        }
    }
    expect($file('lib/fonts.tsx'))->toContain('useFonts(')->toContain('appFontStyle(');
    expect($file('app/_layout.tsx'))->toContain('textsReady && fonts.ready');
    expect($file('lib/i18n.tsx'))->toContain('mayRestartForDirection(')->toContain('restartApp().catch(() => setRestartNeeded(true))');
    expect($file('lib/direction.ts'))->toContain('reloadAppAsync(');
    expect($file('app/(tabs)/index.tsx'))->toContain('homeFeedToSave(feed, locale)')->toContain("t('app.saved_numbers'");
});

// Phone app part 3 (decisions.md 2026-12-28): a smaller app, and pages saved for offline reading.
it('builds a smaller Android app: R8, resource shrinking, ARM phones, no unused packages or images', function () {
    $app = json_decode(file_get_contents(base_path('../mobile/app.json')), true)['expo'];
    $props = collect($app['plugins'])->first(fn ($p) => is_array($p) && $p[0] === 'expo-build-properties')[1]['android'] ?? [];
    expect($props['enableMinifyInReleaseBuilds'] ?? false)->toBeTrue()
        ->and($props['enableShrinkResourcesInReleaseBuilds'] ?? false)->toBeTrue()
        ->and($props['buildArchs'] ?? [])->toBe(['armeabi-v7a', 'arm64-v8a'])
        ->and($props['useLegacyPackaging'] ?? false)->toBeTrue()
        // Android 8 (API 26) and older phones: the default minimum (API 24) or anything up to 26.
        ->and($props['minSdkVersion'] ?? 24)->toBeLessThanOrEqual(26)
        ->and($props['extraProguardRules'] ?? '')->toContain('@android.webkit.JavascriptInterface');

    $package = json_decode(file_get_contents(base_path('../mobile/package.json')), true);
    $removed = ['@expo/ui', 'expo-device', 'expo-image', 'expo-symbols', 'react-native-gesture-handler', 'react-native-reanimated', 'react-native-worklets'];
    expect(array_intersect($removed, array_keys($package['dependencies'])))->toBe([])
        ->and($package['dependencies'])->toHaveKey('expo-build-properties')
        ->and($package['scripts'])->not->toHaveKey('reset-project')
        // Installed only as peers of expo-router's drawer: not built into the app.
        ->and($package['expo']['autolinking']['exclude'])->toBe(['react-native-gesture-handler', 'react-native-reanimated', 'react-native-worklets']);
    $all = implode("\n", mobileSources());
    foreach ($removed as $name) {
        expect($all)->not->toContain("'$name'")->not->toContain("'$name/");
    }

    // Every image the app ships is used, and every image it uses exists.
    preg_match_all("/require\\('@\\/assets\\/([^']+)'\\)/", $all, $required);
    $config = file_get_contents(base_path('../mobile/app.json'));
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('../mobile/assets'), FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $rel = str_replace('\\', '/', substr($file->getPathname(), strlen(base_path('../mobile/assets/'))));
        $base = preg_replace('/@[23]x(\.png)$/', '$1', $rel);
        expect(in_array($base, $required[1], true) || str_contains($config, "./assets/$rel"))->toBeTrue("unused: $rel");
    }
    foreach ($required[1] as $rel) {
        expect(file_exists(base_path("../mobile/assets/$rel")))->toBeTrue($rel);
    }
});

it('shows saved copies offline on Android and clears them when the member is no longer signed in', function () {
    $view = file_get_contents(base_path('../mobile/src/components/site-view.tsx'));
    expect($view)->toContain('cacheMode={webCacheMode(view.source)}')
        ->toContain("Platform.OS === 'android'")
        ->toContain('{ props: { cacheEnabled: undefined } }')
        ->toContain("step('load-error', failedUrl)")
        ->toContain('showsSavedCopyBar(view)')
        ->toContain('t(SAVED_COPY_TEXT[problem])')
        ->toContain('key={`${webEpoch}-${mount}`}');
    $shared = file_get_contents(base_path('../packages/shared/src/appWeb.ts'));
    expect($shared)->toContain("return source === 'saved' ? 'LOAD_CACHE_ELSE_NETWORK' : 'LOAD_DEFAULT';");
    $account = file_get_contents(base_path('../mobile/src/lib/account.tsx'));
    expect($account)->toContain('memberDataStep(getSetting(MEMBER_KEY)')->toContain('setWebEpoch(');
    expect(file_get_contents(base_path('../mobile/src/app/_layout.tsx')))->toContain('<WebDataCleaner />');
    $cleaner = file_get_contents(base_path('../mobile/src/components/web-data-cleaner.tsx'));
    expect($cleaner)->toContain("incognito={Platform.OS === 'android'}")->toContain('clearCache?.(true)');
});

// B251: every page the app opens is a web page (HTML) for a signed-in member in app mode, never a JSON feed.
it('opens only HTML pages in the app, never the bell JSON feed (B251)', function () {
    $user = User::factory()->create();
    preg_match_all("/path: '([^']+)'/", file_get_contents(base_path('../mobile/src/lib/pages.ts')), $extra);
    preg_match_all("/\\{ id: '[a-z_]+', path: '([^']+)'/", file_get_contents(base_path('../packages/shared/src/nav.ts')), $nav);
    $paths = array_values(array_unique(array_merge($extra[1], $nav[1])));
    expect($paths)->toContain('/app/notifications')->not->toContain('/notifications');
    foreach ($paths as $path) {
        $response = $this->actingAs($user)->withHeader('User-Agent', 'Mozilla/5.0 ContactfootApp/1')->get($path);
        if ($response->isRedirect()) {
            continue;
        }
        expect($response->status())->toBeIn([200, 403], $path) // 403: an HTML page too (Administration for a player)
            ->and((string) $response->headers->get('Content-Type'))->toContain('text/html');
    }
});

// B252: in the browser version the frame can't report its page, so the page chosen in a tab's list is marked.
it('marks the chosen page of My space and Network in the browser version too (B252)', function () {
    $web = file_get_contents(base_path('../mobile/src/components/site-view.web.tsx'));
    expect($web)->toContain('export function SiteView({ path, nonce = 0, onPathChange, coverText }')
        ->toMatch('/useEffect\(\(\) => \{\s*onPathChange\?\.\(path\);[\s\S]*?\}, \[path, nonce\]\);/');
    $group = file_get_contents(base_path('../mobile/src/components/group-tab.tsx'));
    expect($group)->toContain('onPathChange={setCurrent}')->toContain('aria-selected={on}');
});

// B253: the five tab labels fit a 360 dp phone in the 8 languages (sizes checked in packages/shared appUi.test.ts).
it('fits the five tab labels in their tabs, with shorter app labels and full names for screen readers (B253)', function () {
    $tabs = file_get_contents(base_path('../mobile/src/app/(tabs)/_layout.tsx'));
    expect($tabs)->toContain("opportunities: t('app.tab_opportunities')")
        ->toContain("mySpace: t('app.tab_my_space')")
        ->toContain('const label = tabLabelFont(Object.values(titles), width, fontScale,')
        ->toContain('fontSize: label.fontSize')
        ->toContain("tabBarAccessibilityLabel: t('nav.opportunities')")
        ->toContain("            : t('nav.my_space'),")
        ->toContain('numberOfLines={1}');
    $dir = base_path('../packages/shared/src/i18n/locales');
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $messages = json_decode(file_get_contents("$dir/$lang.json"), true);
        // No app tab label is longer than the longest that fits at 360 dp (12 letters, "Mein Bereich").
        foreach (['app.tab_opportunities', 'app.tab_my_space', 'nav.home', 'nav.network', 'header.menu'] as $key) {
            expect(mb_strlen($messages[$key] ?? ''))->toBeGreaterThan(0)->toBeLessThanOrEqual(12, "$lang $key");
        }
    }
});

// B254: a page chosen in a tab's list is loaded by the WebView itself: a page changed by a script without a tap is
// skipped by Android's back, which then left the tab for Home.
it('opens the pages chosen in a tab with the WebView, so that Android back returns to the page before (B254)', function () {
    $view = file_get_contents(base_path('../mobile/src/components/site-view.tsx'));
    expect($view)->not->toContain('window.location.assign')
        ->toContain('setOpened((n) => n + 1);')
        ->toContain('source={opened ? { uri, headers: { [OPENED_HEADER]: String(opened) } } : { uri }}')
        ->toContain("BackHandler.addEventListener('hardwareBackPress', () => {\n        if (!canGoBack.current || failed) return false;\n        ref.current?.goBack();\n        return true;");
    // The handler is added when the tab is focused, after expo-router's (Android asks the newest first).
    expect($view)->toMatch('/useFocusEffect\(\s*useCallback\(\(\) => \{\s*const sub = BackHandler/');
});

it('draws the titles of the screens above the tabs in the brand font', function () {
    $ui = file_get_contents(base_path('../mobile/src/components/ui.tsx'));
    expect($ui)->toContain('function HeaderTitle({ children, tintColor }')
        ->toContain('<FontText')
        ->toContain('headerTitle: HeaderTitle }');
    $root = file_get_contents(base_path('../mobile/src/app/_layout.tsx'));
    expect($root)->toContain('<Stack screenOptions={header}>');
});

// Phone app part 4 (decisions.md 2026-12-28): "check your connection" only without network; at most two WebViews.
it('says "not available right now" when the phone is online, and keeps at most two WebViews alive', function () {
    $package = json_decode(file_get_contents(base_path('../mobile/package.json')), true);
    expect($package['dependencies'])->toHaveKey('expo-network')
        ->and($package['devDependencies'])->toHaveKey('eslint-config-expo')
        ->and($package['scripts']['lint'])->toBe('expo lint');

    $network = file_get_contents(base_path('../mobile/src/lib/network.ts'));
    expect($network)->toContain("from 'expo-network'")->toContain('loadProblem(false, await phoneNetwork())');
    $api = file_get_contents(base_path('../mobile/src/lib/api.ts'));
    expect($api)->toContain("throw new ApiError('no answer', false)")->toContain('throw new ApiError(`HTTP ${response.status}`, true)');
    $home = file_get_contents(base_path('../mobile/src/app/(tabs)/index.tsx'));
    expect($home)->toContain('t(LOAD_PROBLEM_TEXT[load.problem])')->not->toContain("t('app.load_error')");

    $view = file_get_contents(base_path('../mobile/src/components/site-view.tsx'));
    expect($view)->toContain('const live = useWebViewSlot();')
        ->toContain('{live ? (')
        ->toContain("reopen(withLang(current.current, locale), 'return');")
        ->toContain('if (!isServerError(nativeEvent.statusCode)) return;')
        ->toContain("t(LOAD_PROBLEM_TEXT[failed ? problem : 'unavailable'])")
        ->toContain('if (!nativeEvent.didCrash) releaseHiddenWebViews();')
        ->not->toContain("t('app.load_error')");
    $pool = file_get_contents(base_path('../mobile/src/lib/webview-pool.ts'));
    expect($pool)->toContain("AppState.addEventListener('memoryWarning', releaseHiddenWebViews)")
        ->toContain('update(poolFocus(pool, id))')
        ->toContain('update(poolRemove(pool, id))');
    expect(file_get_contents(base_path('../packages/shared/src/appUi.ts')))->toContain('export const MAX_LIVE_WEBVIEWS = 2;');
});

// Phone app part 5 (decisions.md 2026-12-28): Share, Contactfoot links opened in the app, offline copies of pages
// reached through links. The rules themselves are checked in packages/shared appUi.part5.test.ts.
// B267: translate() picks a plural form (`key.one` / `key.other`) only when count is a number; the app once passed
// number(...) (a formatted string) and Home showed the raw key `trial_days.spots_left`.
it('passes counts to the texts as numbers, so their plural forms are used', function () {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('../mobile/src'), FilesystemIterator::SKIP_DOTS));
    $found = [];
    foreach ($files as $file) {
        if (preg_match('/\.tsx?$/', $file->getFilename()) && preg_match('/count:\s*number\(/', file_get_contents($file->getPathname()))) {
            $found[] = $file->getFilename();
        }
    }
    expect($found)->toBe([]);
});

it('shares only pages a guest can open, opens Contactfoot links in the app and saves pages reached through links', function () {
    // Every page with a Share button opens for a friend without an account (no sign-in page, no 403).
    preg_match('/export const SHARE_PAGE_PATHS: readonly string\[\] = \[([^\]]+)\]/', file_get_contents(base_path('../packages/shared/src/appUi.ts')), $list);
    preg_match_all('/"([^"]+)"/', $list[1] ?? '', $paths);
    expect($paths[1])->toContain('/', '/opportunities', '/trial-days', '/news', '/privacy')
        ->not->toContain('/passport', '/messages', '/settings/profile', '/login');
    // B266: "/card" is only a prefix (the page is /card/{token}): checked with a real card of an adult player.
    $player = PlayerProfile::factory()->aged(24)->create(['name' => 'Yaya Card', 'position' => 'striker', 'origin_country' => 'CI', 'residence_country' => 'SN']);
    $player->shareCard();
    // The Coach CV (/cv/{token}, decisions.md 2026-12-30): a real shared CV of an adult coach.
    $coach = CoachProfile::factory()->create(['name' => 'Coach CV', 'date_of_birth' => now()->subYears(40)->toDateString()]);
    $coach->shareCv();
    $pages = ['/card' => '/card/'.$player->fresh()->card_token, '/cv' => '/cv/'.$coach->fresh()->cv_token];
    expect($paths[1])->toContain('/card', '/cv');
    foreach ($paths[1] as $path) {
        $response = $this->withHeader('User-Agent', 'Mozilla/5.0 ContactfootApp/1')->get($pages[$path] ?? $path);
        expect($response->status())->toBe(200, $path.' '.$response->exception?->getMessage())
            ->and((string) $response->headers->get('Content-Type'))->toContain('text/html');
    }

    $tabs = file_get_contents(base_path('../mobile/src/app/(tabs)/_layout.tsx'));
    expect($tabs)->toContain("<ShareButton />\n      <BellButton />");
    expect(file_get_contents(base_path('../mobile/src/app/page/[id].tsx')))->toContain('headerRight: () => <ShareButton />');
    $share = file_get_contents(base_path('../mobile/src/lib/share.ts'));
    expect($share)->toContain('canSharePath(target.path)')->toContain('publicPageUrl(SITE_URL, relative)');

    // Links: an intent filter for the build's site (autoVerify off), turned into the app's own places.
    $config = file_get_contents(base_path('../mobile/app.config.ts'));
    expect($config)->toContain('process.env.EXPO_PUBLIC_API_URL')
        ->toContain('autoVerify: false')
        ->toContain("category: ['BROWSABLE', 'DEFAULT']");
    expect(json_decode(file_get_contents(base_path('../mobile/app.json')), true)['expo']['android'])->not->toHaveKey('intentFilters');
    expect(file_get_contents(base_path('../mobile/src/app/+native-intent.ts')))->toContain('export function redirectSystemPath(')
        ->toContain('appHrefForSiteUrl(path)');
    expect(file_get_contents(base_path('../mobile/src/app/_layout.tsx')))->toContain("export const unstable_settings = { anchor: '(tabs)' };");
    expect(file_get_contents(base_path('../mobile/src/components/group-tab.tsx')))->toContain('const linked = openParam(open);');

    // Offline copies: once per address, stopped while member data is cleared.
    $view = file_get_contents(base_path('../mobile/src/components/site-view.tsx'));
    expect($view)->toContain('pageToSave(SITE_URL, documentUrl, url, lastLocale.current')
        ->toContain("cache: 'reload'")
        ->toContain('if (clearing) stopSaving();')
        ->toContain('if (!SAVED_COPIES) return;');
});

// Phone app part 6 (decisions.md 2026-12-28): Home's newest offers and next trial days, small phones, new-version notice.
it('shows the newest offers and next trial days on Home, fits a 320 dp header and shows the new-version notice', function () {
    $src = [];
    foreach (mobileSources() as $path => $code) {
        $src[substr(str_replace('\\', '/', $path), strlen(str_replace('\\', '/', base_path('../mobile/src/'))))] = $code;
    }
    // Home: the cards from the API, saved with the numbers; offers open the Opportunities tab, trial days their page.
    expect($src['app/(tabs)/index.tsx'])->toContain('fetchHome(locale)')->toContain('<HomeOffers')->toContain('<HomeTrialDays')->toContain('<UpdateBanner');
    expect($src['components/home-lists.tsx'])->toContain('/opportunities?offer=${o.id}')->toContain('/trial-days?event=${d.id}')
        ->toContain("t('home.latest_empty')")->toContain("t('app.no_trial_days')")->toContain('homeCardLayout(');
    // The header follows the layout rule for small phones.
    expect($src['app/(tabs)/_layout.tsx'])->toContain('headerLayout(width, fontScale)');
    // The notice: the app's own version, the phone's browser, hidden per version.
    expect($src['lib/config.ts'])->toContain('Constants.expoConfig?.version');
    expect($src['components/update-banner.tsx'])->toContain('updateNotice(APP_VERSION, release, dismissed)')->toContain('Linking.openURL(notice.url)')
        ->toContain('setSetting(DISMISSED, notice.version)');
    // The server side is documented.
    expect(file_get_contents(base_path('.env.example')))->toContain('APP_LATEST_VERSION=')->toContain('APP_DOWNLOAD_URL=');
    expect(file_get_contents(base_path('../README.md')))->toContain('APP_LATEST_VERSION')->toContain('APP_DOWNLOAD_URL');
});

// B269: offline, every page opened before reopens its saved copy. The app's bridge adds If-Unmodified-Since (a date far
// in the future) to the website's own requests (X-Inertia), so Chromium's cache is neither read nor replaced by their JSON
// answer; the website must answer those requests as usual (no 412), as a guest and as a member, GET and a form sent.
it('answers the app\'s Inertia requests marked to skip the cache as usual (B269)', function () {
    $view = file_get_contents(base_path('../mobile/src/components/site-view.tsx'));
    $shared = file_get_contents(base_path('../packages/shared/src/appWeb.ts'));
    preg_match("/INERTIA_NO_CACHE_HEADER: readonly \\[string, string\\] = \\['([^']+)', '([^']+)'\\]/", $shared, $h);
    expect($h[1] ?? null)->toBe('If-Unmodified-Since')
        ->and($view)->toContain('INERTIA_NO_CACHE_HEADER[0]')->toContain("String(name).toLowerCase() === 'x-inertia'")
        ->toContain("document.addEventListener('inertia:success'")->toContain('memberReload(')->toContain('choosePage(');

    $version = app(HandleInertiaRequests::class)->version(request());
    $headers = ['User-Agent' => 'Mozilla/5.0 ContactfootApp/1', 'X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version,
        'X-Requested-With' => 'XMLHttpRequest', $h[1] => $h[2]];
    foreach (['/coaches?lang=en', '/agents?lang=en', '/passport?lang=en', '/career?lang=en'] as $path) {
        $this->withHeaders($headers)->get($path)->assertOk()->assertHeader('X-Inertia', 'true');
    }
    $user = User::factory()->create(['password' => bcrypt('secret-pass-1')]);
    $this->withHeaders($headers)->post('/login', ['email' => $user->email, 'password' => 'secret-pass-1'])->assertRedirect();
    $this->assertAuthenticatedAs($user);
    $this->withHeaders($headers)->get('/passport?lang=en')->assertOk()->assertHeader('X-Inertia', 'true');
});

// B269 again (phone check 2026-12-30): offline known (the phone's network, or no answer to the app's last call), a page
// chosen opens straight from its saved copy in the WebView on screen, never first from the network; one more try for a
// new WebView's failed first load from a saved copy; CF-OFFLINE diagnostics without personal data.
it('opens pages from their saved copy at once when the app knows it is offline (B269)', function () {
    $view = file_get_contents(base_path('../mobile/src/components/site-view.tsx'));
    expect($view)->toContain('const choice = choosePage(before, {')
        ->toContain("phoneOffline() ? 'phone' : lastOnline.current === false ? 'site' : null")
        ->toContain('if (retry) retryFromSaved(failedUrl);')
        ->toContain("cache: 'only-if-cached'")
        ->toContain('logAddress(SITE_URL, url)')
        ->toContain('CF-OFFLINE');
    $network = file_get_contents(base_path('../mobile/src/lib/network.ts'));
    expect($network)->toContain('addNetworkStateListener(')->toContain("state?.isConnected === false");
    expect(file_get_contents(base_path('../mobile/src/lib/account.tsx')))->toContain('onPhoneNetworkChange(() => void refresh())');
    $shared = file_get_contents(base_path('../packages/shared/src/appWeb.ts'));
    expect($shared)->toContain('export function choosePage(')->toContain('export function logAddress(');
});
