<?php

use App\Models\User;
use Illuminate\Support\Str;

test('the sign-up dialog registers with a role and phone and stays on the page', function () {
    $response = $this->from('/news')->post('/register', [
        'name' => 'Awa Diallo',
        'email' => 'awa@example.com',
        'phone' => '+221 77 000 00 00',
        'role' => 'coach',
        'password' => 'password',
        'password_confirmation' => 'password',
        'stay' => true,
    ]);

    $response->assertRedirect('/news');
    $this->assertAuthenticated();
    $user = User::where('email', 'awa@example.com')->firstOrFail();
    expect($user->role)->toBe('coach')
        ->and($user->phone)->toBe('+221 77 000 00 00');
});

test('the sign-up dialog keeps the language being browsed', function () {
    $this->withCookie('locale', 'ru')->post('/register', [
        'name' => 'Ivan',
        'email' => 'ivan@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    expect(User::where('email', 'ivan@example.com')->value('language'))->toBe('ru');
});

test('nobody can sign up as admin', function () {
    $this->post('/register', [
        'name' => 'Mallory',
        'email' => 'mallory@example.com',
        'role' => 'admin',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertSessionHasErrors('role');

    $this->assertGuest();
});

test('the register page still works without a role (player by default)', function () {
    $this->post('/register', [
        'name' => 'Test',
        'email' => 'test-default@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertRedirect('/');

    expect(User::where('email', 'test-default@example.com')->value('role'))->toBe('player');
});

test('the sign-in dialog stays on the current page', function () {
    $user = User::factory()->create();

    $this->from('/plans')->post('/login', ['email' => $user->email, 'password' => 'password', 'stay' => true])
        ->assertRedirect('/plans');
    $this->assertAuthenticatedAs($user);
});

test('data export returns only the signed-in user data', function () {
    $user = User::factory()->create(['name' => 'Yaya Kouamé', 'email' => 'yaya@example.com']);
    $other = User::factory()->create(['name' => 'Other Person', 'email' => 'other@example.com']);
    $user->notifications()->create(['id' => (string) Str::uuid(), 'type' => 'test', 'data' => ['key' => 'notifications.video_viewed', 'params' => ['club' => 'SK Nordvik']]]);
    $other->notifications()->create(['id' => (string) Str::uuid(), 'type' => 'test', 'data' => ['key' => 'notifications.message_reply', 'params' => ['name' => 'Secret']]]);

    $response = $this->actingAs($user)->getJson('/account/export')->assertOk();

    $response->assertJsonPath('user.email', 'yaya@example.com')
        ->assertJsonCount(1, 'notifications')
        ->assertJsonMissingPath('user.password')
        ->assertJsonMissingPath('user.remember_token');
    expect($response->getContent())->not->toContain('other@example.com')->not->toContain('Secret');
});

test('guests cannot export data', function () {
    $this->getJson('/account/export')->assertUnauthorized();
});

test('erasing my data needs the password and deletes the account', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->delete('/settings/profile', ['password' => 'wrong'])->assertSessionHasErrors('password');
    expect($user->fresh())->not->toBeNull();

    $this->actingAs($user)->delete('/settings/profile', ['password' => 'password'])->assertRedirect('/');
    $this->assertGuest();
    expect(User::find($user->id))->toBeNull();
});

test('every self-service account type can sign up, in the demo order', function () {
    expect(\App\Http\Controllers\Auth\RegisteredUserController::SELF_SERVICE_ROLES)
        ->toBe(['player', 'coach', 'club', 'academy', 'agent', 'scout', 'photographer', 'sponsor']);

    foreach (\App\Http\Controllers\Auth\RegisteredUserController::SELF_SERVICE_ROLES as $role) {
        $this->post('/register', [
            'name' => "New $role",
            'email' => "$role@signup.test",
            'role' => $role,
            'password' => 'password',
            'password_confirmation' => 'password',
            'stay' => true,
        ])->assertSessionHasNoErrors();
        $this->assertAuthenticated();

        expect(User::where('email', "$role@signup.test")->value('role'))->toBe($role);
        auth()->logout();
    }
});

test('the self-service roles are the shared role codes minus admin', function () {
    $codes = json_decode(file_get_contents(base_path('../packages/shared/src/codes/roles.json')), true);

    expect(\App\Http\Controllers\Auth\RegisteredUserController::SELF_SERVICE_ROLES)
        ->toBe(array_values(array_diff($codes, ['admin'])));
});