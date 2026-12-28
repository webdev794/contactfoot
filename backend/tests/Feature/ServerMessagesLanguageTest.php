<?php

use App\Http\Middleware\SetLocale;
use App\Models\User;
use App\Services\AuthMessages;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Laravel's own server messages in the 8 languages (decisions.md 2026-12-28): lang/{l}/validation.php, auth.php,
 * passwords.php, pagination.php and lang/{l}.json, in the request's language (picker cookie, ?lang in the app, the
 * member's saved language, the browser), for form (Inertia) and JSON answers, emails sent from a request and error pages.
 */

const SERVER_LANGS = ['en', 'fr', 'es', 'pt', 'de', 'ru', 'zh', 'ar'];
const SERVER_APP_UA = 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36 ContactfootApp/1';

/** The site's own catalog (packages/shared), as the page translates the sign-in keys. */
function siteCatalog(string $lang): array
{
    return json_decode(file_get_contents(base_path("../packages/shared/src/i18n/locales/$lang.json")), true);
}

/** ":attribute", ":max"… of a message, case aside (German writes ":Attribute" to start a sentence). */
function placeholders(string $text): array
{
    preg_match_all('/:([a-z_]+)/i', $text, $m);
    $names = array_unique(array_map('strtolower', $m[1]));
    sort($names);

    return $names;
}

it('has every Laravel message in the 8 languages, with the same placeholders as English', function () {
    $flatten = function (array $a, string $prefix = '') use (&$flatten): array {
        $out = [];
        foreach ($a as $k => $v) {
            is_array($v) ? $out += $flatten($v, "$prefix$k.") : $out["$prefix$k"] = $v;
        }

        return $out;
    };
    foreach (['validation', 'auth', 'passwords', 'pagination'] as $file) {
        $en = $flatten(require lang_path("en/$file.php"));
        expect($en)->not->toBeEmpty();
        foreach (SERVER_LANGS as $lang) {
            $texts = $flatten(require lang_path("$lang/$file.php"));
            expect(array_keys($texts))->toEqual(array_keys($en), "$lang/$file");
            foreach ($en as $key => $english) {
                expect($texts[$key])->toBeString()->not->toBe('', "$lang/$file $key");
                if (! str_starts_with($key, 'attributes.')) {
                    expect(placeholders($texts[$key]))->toEqual(placeholders($english), "$lang/$file $key");
                }
                if ($lang !== 'en' && in_array($lang, ['ru', 'zh', 'ar'], true) && $english !== '' && ! str_starts_with($key, 'attributes.')) {
                    // A non-Latin language never keeps an English sentence.
                    expect($texts[$key])->not->toBe($english, "$lang/$file $key");
                }
            }
        }
    }
    foreach (array_diff(SERVER_LANGS, ['en']) as $lang) {
        $json = json_decode(file_get_contents(lang_path("$lang.json")), true, flags: JSON_THROW_ON_ERROR);
        foreach (['Reset Password Notification', 'Reset Password', 'Hello!', 'Regards,', 'Not Found', 'Page Expired', 'Too Many Requests', 'Server Error'] as $key) {
            expect($json[$key] ?? '')->not->toBe('', "$lang.json $key")->not->toBe($key, "$lang.json $key");
        }
    }
});

it('answers a failed sign-in in the visitor\'s language (fr, ar, zh)', function (string $lang) {
    $user = User::factory()->create();

    $this->withCookie(SetLocale::COOKIE, $lang)->from('/login')
        ->post('/login', ['email' => $user->email, 'password' => 'wrong-password'])
        ->assertRedirect('/login')
        ->assertSessionHasErrors(['email' => AuthMessages::FAILED]);
    $this->assertGuest();

    // The page shows the key in the request's language (InputError), and the server's own text says the same.
    $this->withCookie(SetLocale::COOKIE, $lang)->get('/login')
        ->assertInertia(fn (Assert $page) => $page->component('auth/login')->where('locale', $lang)
            ->where('errors.email', AuthMessages::FAILED));
    $shown = siteCatalog($lang)[AuthMessages::FAILED];
    expect($shown)->not->toBe(siteCatalog('en')[AuthMessages::FAILED])
        ->and(__('auth.failed', [], $lang))->toBe($shown);
})->with(['fr', 'ar', 'zh']);

it('answers Laravel\'s validation messages in the visitor\'s language, as a form and as JSON (fr, ar, zh)', function (string $lang, string $expected) {
    // POST /locale uses Laravel's own "in" message (no custom text): the field name is translated too.
    $this->withCookie(SetLocale::COOKIE, $lang)->from('/')
        ->post('/locale', ['locale' => 'xx'])
        ->assertSessionHasErrors(['locale' => $expected]);

    // withCredentials: the browser sends its cookies with a same-site fetch (the test client does not by default).
    $this->withCredentials()->withCookie(SetLocale::COOKIE, $lang)
        ->postJson('/locale', ['locale' => 'xx'])
        ->assertStatus(422)
        ->assertJsonPath('errors.locale.0', $expected)
        ->assertJsonPath('message', $expected);
})->with([
    'fr' => ['fr', 'Le champ langue est invalide.'],
    'ar' => ['ar', 'قيمة حقل اللغة غير موجودة في قائمة القيم المسموح بها.'],
    'zh' => ['zh', '语言 的值无效。'],
]);

it('does not carry a language over to the next request', function () {
    $this->withCredentials();
    $invalid = fn () => $this->postJson('/locale', ['locale' => 'xx'])->assertStatus(422)->json('errors.locale.0');

    expect($this->withCookie(SetLocale::COOKIE, 'ar')->withHeader('Accept-Language', 'de')->postJson('/locale', ['locale' => 'xx'])->json('errors.locale.0'))
        ->toBe('قيمة حقل اللغة غير موجودة في قائمة القيم المسموح بها.');

    // Same test client, the cookie gone: the browser's language, then the site's default (French).
    $this->defaultCookies = [];
    $this->withHeader('Accept-Language', 'en-GB,en;q=0.9');
    expect($invalid())->toBe('The selected language is invalid.');
    $this->withHeader('Accept-Language', 'de-DE');
    expect($invalid())->toBe('Der gewählte Wert für Sprache ist ungültig.');
    $this->withHeader('Accept-Language', '');
    expect($invalid())->toBe('Le champ langue est invalide.');

    // A member's saved language, when this browser chose none.
    $member = User::factory()->create(['language' => 'zh']);
    expect($this->actingAs($member)->postJson('/locale', ['locale' => 'xx'])->json('errors.locale.0'))->toBe('语言 的值无效。');
});

it('follows ?lang of the phone app for the next messages of a signed-in member', function () {
    $member = User::factory()->create(['language' => 'fr']);

    $this->actingAs($member)->withHeader('User-Agent', SERVER_APP_UA)->get('/?lang=ru')->assertOk();
    expect($member->fresh()->language)->toBe('ru');

    // The next request of the app (no cookie kept by this test client) answers in Russian from the account.
    $this->defaultCookies = [];
    expect($this->actingAs($member->fresh())->postJson('/locale', ['locale' => 'xx'])->json('errors.locale.0'))
        ->toBe(__('validation.in', ['attribute' => 'язык'], 'ru'))
        ->toContain('язык');
});

it('sends the password reset email in the language of the request', function (string $lang) {
    $user = User::factory()->create(['language' => 'en']);
    $subjects = [];
    Event::listen(MessageSent::class, function (MessageSent $e) use (&$subjects) {
        $subjects[] = $e->message->getSubject();
    });

    $this->withCookie(SetLocale::COOKIE, $lang)->from('/forgot-password')
        ->post('/forgot-password', ['email' => $user->email])
        ->assertSessionHas('status', AuthMessages::STATUS_RESET_LINK);

    expect($subjects)->toBe([__('Reset Password Notification', [], $lang)])
        ->and($subjects[0])->not->toBe('Reset Password Notification');
})->with(['fr', 'ar', 'zh', 'de']);

it('shows Laravel\'s error pages in the visitor\'s language, also for an unknown address', function () {
    // No route matched: SetLocale never ran, the cookie is still encrypted.
    $this->withHeader('Accept-Language', 'de-DE')->get('/no-such-page-here')
        ->assertNotFound()->assertSee(__('Not Found', [], 'de'));
    $this->withCookie(SetLocale::COOKIE, 'ar')->get('/no-such-page-here')
        ->assertNotFound()->assertSee(__('Not Found', [], 'ar'));
    $this->defaultCookies = [];
    $this->withUnencryptedCookie(SetLocale::COOKIE, 'not-a-language')->withHeader('Accept-Language', '')->get('/no-such-page-here')
        ->assertNotFound()->assertSee(__('Not Found', [], 'fr'));
});

it('answers a JSON 419 (expired session, no XSRF token) in the visitor\'s language, not "CSRF token mismatch."', function () {
    // Tests skip the CSRF check, so a route throws what the check throws.
    Route::middleware('web')->post('/__test-419', fn () => throw new TokenMismatchException('CSRF token mismatch.'));

    foreach (['fr', 'ar', 'zh'] as $lang) {
        $this->withHeader('Accept-Language', $lang)->postJson('/__test-419')
            ->assertStatus(419)->assertExactJson(['message' => __('Page Expired', [], $lang)]);
    }
    expect(__('Page Expired', [], 'fr'))->not->toBe('Page Expired');
    // The browser's form answer keeps the 419 page.
    $this->withHeader('Accept-Language', 'fr')->post('/__test-419')->assertStatus(419)->assertSee(__('Page Expired', [], 'fr'));
});
