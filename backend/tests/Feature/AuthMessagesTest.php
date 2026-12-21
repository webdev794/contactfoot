<?php

use App\Models\User;
use App\Services\AuthMessages;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;

/*
 * B103: the Settings pages, the sign-in pages and the header's sign-in / sign-up dialog show the server's validation
 * messages in the visitor's language: the server answers with translation keys (AuthMessages), never Laravel's
 * English texts, and every key exists in the 8 languages.
 */

/** Messages of a locale file (packages/shared). */
function amLocale(string $locale): array
{
    return json_decode(file_get_contents(base_path("../packages/shared/src/i18n/locales/$locale.json")), true);
}

/** The session's validation errors after the last request, as field => first message. */
function amErrors(): array
{
    return collect(session('errors')?->getBag('default')->messages() ?? [])->map(fn ($m) => $m[0])->all();
}

it('answers Settings › Profile with translation keys: lowercase, invalid, taken, empty name (B103)', function () {
    $user = User::factory()->create(['email' => 'me@example.org']);
    User::factory()->create(['email' => 'taken@example.org']);

    $cases = [
        [['name' => 'Me', 'email' => 'Me@Example.org'], 'email', 'auth_pages.errors.email_lowercase'],
        [['name' => 'Me', 'email' => 'not-an-email'], 'email', 'auth_pages.errors.email'],
        [['name' => 'Me', 'email' => ''], 'email', 'auth_pages.errors.email'],
        [['name' => 'Me', 'email' => 'taken@example.org'], 'email', 'account.errors.email_unavailable'],
        [['name' => '', 'email' => 'me@example.org'], 'name', 'auth_pages.errors.name'],
        [['name' => str_repeat('a', 256), 'email' => 'me@example.org'], 'name', 'auth_pages.errors.name'],
    ];
    foreach ($cases as [$data, $field, $key]) {
        $this->actingAs($user)->from(route('profile.edit'))->patch(route('profile.update'), $data)->assertSessionHasErrors([$field => $key]);
    }
    expect($user->fresh()->email)->toBe('me@example.org');
});

it('answers Settings › Password and delete account with translation keys (B103)', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->put(route('password.update'), ['current_password' => 'wrong', 'password' => 'new-password', 'password_confirmation' => 'new-password'])
        ->assertSessionHasErrors(['current_password' => AuthMessages::PASSWORD_INCORRECT]);
    $this->actingAs($user)->put(route('password.update'), ['current_password' => '', 'password' => 'new-password', 'password_confirmation' => 'new-password'])
        ->assertSessionHasErrors(['current_password' => AuthMessages::PASSWORD_REQUIRED]);
    $this->actingAs($user)->put(route('password.update'), ['current_password' => 'password', 'password' => 'short', 'password_confirmation' => 'short'])
        ->assertSessionHasErrors(['password' => 'auth_pages.errors.password_rules']);
    $this->actingAs($user)->put(route('password.update'), ['current_password' => 'password', 'password' => 'new-password', 'password_confirmation' => 'other-password'])
        ->assertSessionHasErrors(['password' => 'auth_pages.errors.password_confirmed']);
    $this->actingAs($user)->put(route('password.update'), ['current_password' => 'password', 'password' => '', 'password_confirmation' => ''])
        ->assertSessionHasErrors(['password' => AuthMessages::PASSWORD_REQUIRED]);

    $this->actingAs($user)->delete(route('profile.destroy'), ['password' => 'wrong'])->assertSessionHasErrors(['password' => AuthMessages::PASSWORD_INCORRECT]);
    $this->actingAs($user)->delete(route('profile.destroy'), ['password' => ''])->assertSessionHasErrors(['password' => AuthMessages::PASSWORD_REQUIRED]);
    expect($user->fresh())->not->toBeNull();
});

it('answers sign-up (page and header dialog) with translation keys (B103)', function () {
    User::factory()->create(['email' => 'taken@example.org', 'phone' => '+221 77 000 00 00']);
    $ok = ['name' => 'Awa', 'email' => 'awa@example.org', 'password' => 'password', 'password_confirmation' => 'password'];

    $cases = [
        [['email' => 'taken@example.org'], 'email', 'account.errors.email_unavailable'],
        [['email' => 'Awa@Example.org'], 'email', 'auth_pages.errors.email_lowercase'],
        [['email' => 'awa'], 'email', 'auth_pages.errors.email'],
        [['name' => ''], 'name', 'auth_pages.errors.name'],
        [['password' => 'short', 'password_confirmation' => 'short'], 'password', 'auth_pages.errors.password_rules'],
        [['password_confirmation' => 'different'], 'password', 'auth_pages.errors.password_confirmed'],
        [['phone' => 'call me'], 'phone', 'auth_pages.errors.phone'],
        [['phone' => '+221 77 000 00 00'], 'phone', 'auth_pages.errors.phone_unavailable'],
        [['role' => 'admin'], 'role', 'auth_pages.errors.role'],
    ];
    foreach ($cases as [$change, $field, $key]) {
        $this->post(route('register'), [...$ok, ...$change])->assertSessionHasErrors([$field => $key]);
        $this->assertGuest();
    }
});

it('answers sign-in, password reset and password confirmation with translation keys (B103)', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'me@example.org']);

    $this->post(route('login'), ['email' => 'me@example.org', 'password' => 'wrong'])->assertSessionHasErrors(['email' => AuthMessages::FAILED]);
    $this->post(route('login'), ['email' => 'nope', 'password' => ''])
        ->assertSessionHasErrors(['email' => 'auth_pages.errors.email', 'password' => AuthMessages::PASSWORD_REQUIRED]);
    foreach (range(1, 5) as $i) {
        $this->post(route('login'), ['email' => 'me@example.org', 'password' => 'wrong']);
    }
    $this->post(route('login'), ['email' => 'me@example.org', 'password' => 'password'])->assertSessionHasErrors(['email' => AuthMessages::THROTTLE]);
    $this->assertGuest();

    // Forgot password: the same answer whether or not an account has the address.
    $this->post(route('password.email'), ['email' => 'me@example.org'])->assertSessionHas('status', AuthMessages::STATUS_RESET_LINK);
    $this->post(route('password.email'), ['email' => 'nobody@example.org'])->assertSessionHas('status', AuthMessages::STATUS_RESET_LINK);
    $this->post(route('password.email'), ['email' => 'bad'])->assertSessionHasErrors(['email' => 'auth_pages.errors.email']);

    $token = null;
    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $n) use (&$token) {
        $token = $n->token;

        return true;
    });
    $this->post(route('password.store'), ['token' => 'wrong', 'email' => 'me@example.org', 'password' => 'new-password', 'password_confirmation' => 'new-password'])
        ->assertSessionHasErrors(['email' => AuthMessages::RESET_LINK]);
    $this->post(route('password.store'), ['token' => $token, 'email' => 'nobody@example.org', 'password' => 'new-password', 'password_confirmation' => 'new-password'])
        ->assertSessionHasErrors(['email' => AuthMessages::RESET_LINK]);
    $this->post(route('password.store'), ['token' => $token, 'email' => 'me@example.org', 'password' => 'short', 'password_confirmation' => 'short'])
        ->assertSessionHasErrors(['password' => 'auth_pages.errors.password_rules']);
    $this->post(route('password.store'), ['token' => $token, 'email' => 'me@example.org', 'password' => 'new-password', 'password_confirmation' => 'new-password'])
        ->assertRedirect(route('login'))->assertSessionHas('status', AuthMessages::STATUS_PASSWORD_RESET);

    $this->actingAs($user->fresh())->post(route('password.confirm'), ['password' => 'wrong'])->assertSessionHasErrors(['password' => AuthMessages::PASSWORD_INCORRECT]);
});

it('has every Settings / sign-in key in the 8 languages, with Arabic texts (B103, B105)', function () {
    $en = amLocale('en');
    $keys = collect(array_keys($en))->filter(fn ($k) => str_starts_with($k, 'auth_pages.') || str_starts_with($k, 'settings.') || $k === 'reports.choose_reason')->values();
    expect($keys->count())->toBeGreaterThan(50);
    // Keys the server sends must exist.
    $sent = [AuthMessages::FAILED, AuthMessages::THROTTLE, AuthMessages::PASSWORD_INCORRECT, AuthMessages::PASSWORD_REQUIRED, AuthMessages::RESET_LINK,
        AuthMessages::STATUS_RESET_LINK, AuthMessages::STATUS_PASSWORD_RESET, ...array_values(AuthMessages::email()), ...array_values(AuthMessages::name()),
        ...array_values(AuthMessages::newPassword()), 'auth_pages.errors.role', 'auth_pages.errors.phone', 'auth_pages.errors.phone_unavailable'];
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $locale) {
        $messages = amLocale($locale);
        foreach ([...$keys, ...$sent] as $key) {
            expect($messages[$key] ?? '')->not->toBe('', "$key missing in $locale");
        }
    }
    expect(amLocale('ar')['auth_pages.errors.failed'])->toMatch('/\p{Arabic}/u')
        ->and(amLocale('fr')['settings.delete.heading'])->not->toBe($en['settings.delete.heading']);
});
