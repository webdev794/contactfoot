<?php

use App\Http\Controllers\LegalController;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

// Privacy policy and account deletion pages, and links inside the phone app (decisions.md 2026-12-24, 2026-12-28).

const LEGAL_APP_UA = 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36 ContactfootApp/1';

/** @return array<string, string> the locale file of a language */
function legalLocale(string $lang): array
{
    return json_decode(file_get_contents(base_path("../packages/shared/src/i18n/locales/{$lang}.json")), true, flags: JSON_THROW_ON_ERROR);
}

/** @return list<string> the keys of the pages' i18n spec */
function legalSpecKeys(): array
{
    $spec = json_decode(file_get_contents(base_path('../scripts/i18n/specs/69-privacy.json')), true, flags: JSON_THROW_ON_ERROR);

    return array_values(array_filter(array_keys($spec), fn ($k) => ! str_starts_with($k, '//')));
}

it('shows both pages to guests, with the date of the texts and the real session length', function () {
    $this->get('/privacy')->assertOk()->assertInertia(fn (Assert $p) => $p->component('legal/privacy')
        ->where('updated', LegalController::UPDATED)
        ->where('sessionMinutes', (int) config('session.lifetime')));
    $this->get('/account-deletion')->assertOk()->assertInertia(fn (Assert $p) => $p->component('legal/account-deletion')
        ->where('updated', LegalController::UPDATED));
    expect(route('privacy', [], false))->toBe('/privacy')
        ->and(route('account_deletion', [], false))->toBe('/account-deletion');
});

it('shows them to signed-in and suspended members too (Google Play opens them signed out or in)', function () {
    $member = User::factory()->create();
    $this->actingAs($member)->get('/privacy')->assertOk();
    // The page knows the member is signed in (its button to Settings), and nothing more than the site-wide auth.user.
    $this->actingAs($member)->get('/account-deletion')->assertOk()->assertInertia(fn (Assert $p) => $p
        ->component('legal/account-deletion')->where('auth.user.id', $member->id)->missing('user'));
    $suspended = User::factory()->create(['status' => 'suspended']);
    $this->actingAs($suspended)->get('/account-deletion')->assertOk()->assertInertia(fn (Assert $p) => $p->component('legal/account-deletion'));
    // The Settings section the button opens is the member's own delete form.
    $this->actingAs($member)->get(route('profile.edit'))->assertOk();
});

it('opens inside the phone app (app mode, no website header or footer)', function () {
    foreach (['/privacy', '/account-deletion'] as $url) {
        $this->withHeader('User-Agent', LEGAL_APP_UA)->get($url)->assertOk()->assertInertia(fn (Assert $p) => $p->where('appMode', true));
    }
    $this->flushSession();
    $this->withHeader('User-Agent', 'Mozilla/5.0 Chrome/131.0')->get('/privacy')->assertInertia(fn (Assert $p) => $p->where('appMode', false));
});

it('is served in each of the 8 languages, right to left in Arabic', function () {
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $this->get("/privacy?lang={$lang}")->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('locale', $lang)->where('dir', $lang === 'ar' ? 'rtl' : 'ltr'));
    }
});

it('has every text of both pages in the 8 languages, with the same {placeholders} as English', function () {
    $keys = legalSpecKeys();
    expect($keys)->toContain('privacy.title', 'privacy.keep.session', 'deletion.how.app', 'deletion.email.text', 'legal.draft');
    $en = legalLocale('en');
    $placeholders = function (string $text): array {
        preg_match_all('/\{(\w+)\}/', $text, $m);
        $names = array_unique($m[1]);
        sort($names);

        return $names;
    };
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $locale = legalLocale($lang);
        foreach ($keys as $key) {
            expect($locale[$key] ?? '')->not->toBe('', "{$lang}: {$key}");
            expect($placeholders($locale[$key]))->toBe($placeholders($en[$key]), "{$lang}: {$key}");
        }
    }
    // The names the pages pass in exist in every language (the menu and button labels).
    foreach (['nav.passport', 'nav.career', 'nav.community', 'nav.value', 'nav.trial_days', 'nav.scholarships', 'header.account',
        'header.settings', 'account.copy_data', 'account.erase_data', 'account.confirm_erase', 'account.remember',
        'messages.deleted_user', 'settings.nav.profile', 'settings.delete.heading', 'protect.help.demo_contact', 'compare_offers.new_tab'] as $key) {
        foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
            expect(legalLocale($lang)[$key] ?? '')->not->toBe('', "{$lang}: {$key}");
        }
    }
});

it('marks both pages as drafts for the lawyer in every language', function () {
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        expect(legalLocale($lang)['legal.draft'])->not->toBe(legalLocale($lang === 'en' ? 'fr' : 'en')['legal.draft']);
    }
    $page = file_get_contents(resource_path('js/components/legal/legal-page.tsx'));
    expect($page)->toContain("t('legal.draft')")->toContain("t('legal.updated'")
        // B255: a full date with the year (longDate), never the day-month card date (shortDate).
        ->toContain('longDate(updated, intl)')->not->toContain('shortDate(');
});

it('links the pages from the footer, the sign-up forms, the app account bar and Settings', function () {
    $layout = file_get_contents(resource_path('js/layouts/site-layout.tsx'));
    // Footer (website) and the account bar (app): each page linked twice.
    expect(substr_count($layout, "route('privacy')"))->toBe(2)
        ->and(substr_count($layout, "route('account_deletion')"))->toBe(2);
    expect(file_get_contents(resource_path('js/components/site/account-menu.tsx')))->toContain("route('privacy')");
    expect(file_get_contents(resource_path('js/pages/auth/register.tsx')))->toContain("route('privacy')");
    expect(file_get_contents(resource_path('js/components/delete-user.tsx')))->toContain("route('account_deletion')")
        ->toContain('id="delete-account"');
    // Signed-in members: a button to the delete section of their Settings (shown only with auth.user).
    expect(file_get_contents(resource_path('js/pages/legal/account-deletion.tsx')))->toContain("route('profile.edit')}#delete-account");
    expect(file_get_contents(resource_path('js/pages/legal/privacy.tsx')))->toContain("route('account_deletion')");
    expect(file_get_contents(resource_path('js/pages/legal/account-deletion.tsx')))->toContain("route('privacy')");
});

it('never opens a same-site link in a new tab with a bare target="_blank" (in the app it must stay in the same view)', function () {
    // Same-site links that open a new tab on the website go through NewTabLink, which drops the new tab in app mode
    // (packages/shared/src/links.ts). A plain <a target="_blank"> is only for links to other sites.
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('js')));
    $offenders = [];
    foreach ($files as $file) {
        if (! preg_match('/\.tsx$/', $file->getFilename())) {
            continue;
        }
        $code = file_get_contents($file->getPathname());
        preg_match_all('/<a\b[^>]*?target=["{]\'?_blank[^>]*>/s', $code, $tags);
        foreach ($tags[0] as $tag) {
            if (preg_match('/href=\{\s*(pagePath|route|appUrl)\(|href="\//', $tag)) {
                $offenders[] = $file->getFilename().': '.preg_replace('/\s+/', ' ', $tag);
            }
        }
    }
    expect($offenders)->toBe([]);
    // The links that did (Compare offers, FIFA training rewards, the admin news preview, a player's video, a news source).
    foreach (['pages/compare-offers/index.tsx', 'pages/training-rewards/index.tsx', 'pages/admin/news.tsx', 'pages/passport/index.tsx', 'pages/news/show.tsx'] as $page) {
        expect(file_get_contents(resource_path("js/{$page}")))->toContain('<NewTabLink');
    }
});
