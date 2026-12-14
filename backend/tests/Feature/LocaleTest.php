<?php

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('french is the default language', function () {
    // (the test client sends Accept-Language: en-us by default)
    $this->withHeader('Accept-Language', '')->get('/')
        ->assertSee('<html lang="fr" dir="ltr">', false)
        ->assertInertia(fn (Assert $page) => $page->where('locale', 'fr')->where('dir', 'ltr')->has('locales', 8));
});

test('the browser language is used when nothing is saved', function () {
    $this->withHeader('Accept-Language', 'de-DE,de;q=0.9,en;q=0.8')->get('/')
        ->assertInertia(fn (Assert $page) => $page->where('locale', 'de'));

    $this->withHeader('Accept-Language', 'ja-JP,ja;q=0.9')->get('/')
        ->assertInertia(fn (Assert $page) => $page->where('locale', 'fr'));
});

test('a guest switching language gets a cookie and arabic renders right to left', function () {
    $response = $this->post('/locale', ['locale' => 'ar']);
    $response->assertRedirect()->assertCookie('locale', 'ar');

    $this->withCookie('locale', 'ar')->get('/')
        ->assertSee('<html lang="ar" dir="rtl">', false)
        ->assertInertia(fn (Assert $page) => $page->where('locale', 'ar')->where('dir', 'rtl'));
});

test('the cookie wins over the browser language', function () {
    $this->withCookie('locale', 'es')->withHeader('Accept-Language', 'de')->get('/')
        ->assertInertia(fn (Assert $page) => $page->where('locale', 'es'));
});

test('a signed-in user switching language saves it on their account', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->postJson('/locale', ['locale' => 'pt'])
        ->assertNoContent()
        ->assertCookie('locale', 'pt');

    expect($user->fresh()->language)->toBe('pt');

    // In a browser with no language chosen yet, the account language wins over the browser's.
    $this->actingAs($user->fresh())->withHeader('Accept-Language', 'de')->get('/')
        ->assertInertia(fn (Assert $page) => $page->where('locale', 'pt'));
});

test('a language chosen in this browser wins over the account language (B14)', function () {
    $user = User::factory()->create();
    $user->forceFill(['language' => 'fr'])->save();

    $this->actingAs($user)->withCookie('locale', 'en')->get('/')
        ->assertInertia(fn (Assert $page) => $page->where('locale', 'en'));
});

test('signing in keeps the language being browsed and saves it on the account (B14)', function () {
    $user = User::factory()->create();
    $user->forceFill(['language' => 'fr'])->save();

    $this->withCookie('locale', 'en')->from('/news')
        ->post('/login', ['email' => $user->email, 'password' => 'password', 'stay' => true])
        ->assertRedirect('/news');

    expect($user->fresh()->language)->toBe('en');
    $this->withCookie('locale', 'en')->get('/news')
        ->assertSee('<html lang="en" dir="ltr">', false);
});

test('signing in without a chosen language uses the account language (B14)', function () {
    $user = User::factory()->create();
    $user->forceFill(['language' => 'ar'])->save();

    $this->withHeader('Accept-Language', 'de')
        ->post('/login', ['email' => $user->email, 'password' => 'password']);

    expect($user->fresh()->language)->toBe('ar');
    $this->withHeader('Accept-Language', 'de')->get('/')
        ->assertSee('<html lang="ar" dir="rtl">', false);
});

test('signing up keeps the language being browsed (B14)', function () {
    $this->withCookie('locale', 'zh')->post('/register', [
        'name' => 'Li Wei',
        'email' => 'li@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    expect(User::where('email', 'li@example.com')->value('language'))->toBe('zh');
});

test('unknown languages are refused', function () {
    $this->postJson('/locale', ['locale' => 'xx'])->assertUnprocessable();
});
