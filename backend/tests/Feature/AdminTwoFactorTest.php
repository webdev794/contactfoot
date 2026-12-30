<?php

use App\Models\AdminTwoFactor;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\AdminTwoFactors;
use App\Services\Totp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

// Admin two-factor sign-in (decisions.md 2026-12-30): TOTP (RFC 6238) set up on Administration › Two-factor sign-in, a
// code or a recovery code after the password, each time step used once, wrong codes paused and audited, the site switch
// on Administration › Settings, resets by another admin. Accounts without the admin role are never concerned.

function tfAdmin(string $name = 'Team Admin'): User
{
    return User::factory()->admin()->create(['name' => $name, 'password' => bcrypt('secret-pass')]);
}

/** The code of a key at the current time (or a given step). */
function tfCode(string $secret, ?int $step = null): string
{
    return Totp::codeAt((string) Totp::base32Decode($secret), $step ?? Totp::step());
}

/** Sets up two-factor sign-in for an admin through the page; returns [key, recovery codes]. */
function tfSetUp($test, User $admin): array
{
    $test->actingAs($admin)->post(route('admin.two_factor.start'))->assertRedirect(route('admin.two_factor'));
    $key = null;
    $test->actingAs($admin)->get(route('admin.two_factor'))->assertInertia(function (Assert $page) use (&$key) {
        $page->component('admin/two-factor')->where('own.state', 'setup');
        $key = str_replace(' ', '', $page->toArray()['props']['own']['key']);
    });
    $test->actingAs($admin)->post(route('admin.two_factor.confirm'), ['code' => tfCode($key)])->assertSessionHasNoErrors();
    $codes = null;
    $test->actingAs($admin)->withSession([AdminTwoFactors::SESSION_PASSED => $admin->id])->get(route('admin.two_factor'))
        ->assertInertia(function (Assert $page) use (&$codes) {
            $codes = $page->toArray()['props']['recoveryCodes'];
        });
    test()->travel(31)->seconds(); // the confirming code's step is used: the next sign-in needs the next code

    return [$key, $codes];
}

function tfLogin($test, User $user, string $password = 'secret-pass')
{
    return $test->post(route('login'), ['email' => $user->email, 'password' => $password]);
}

it('computes the RFC 6238 SHA-1 test vectors (6 digits) and the one-step window', function () {
    $secret = Totp::base32Encode('12345678901234567890');
    expect(Totp::base32Decode($secret))->toBe('12345678901234567890');
    foreach ([59 => '287082', 1111111109 => '081804', 1111111111 => '050471', 1234567890 => '005924', 2000000000 => '279037'] as $time => $code) {
        expect(Totp::match($secret, $code, $time))->toBe(intdiv($time, 30));
    }
    // One step either side is accepted, two steps are not; spaces are ignored, other lengths never match.
    expect(Totp::match($secret, '287082', 59 + 30))->toBe(1)
        ->and(Totp::match($secret, '287082', 59 + 60))->toBeNull()
        ->and(Totp::match($secret, '287 082', 59))->toBe(1)
        ->and(Totp::match($secret, '28708', 59))->toBeNull()
        ->and(Totp::match('not base32!', '287082', 59))->toBeNull()
        ->and(Totp::uri('JBSWY3DPEHPK3PXP', 'a@b.c', 'Contactfoot'))
        ->toBe('otpauth://totp/Contactfoot:a%40b.c?secret=JBSWY3DPEHPK3PXP&issuer=Contactfoot&algorithm=SHA1&digits=6&period=30')
        ->and(Totp::grouped('JBSWY3DPEHPK3PXP'))->toBe('JBSW Y3DP EHPK 3PXP');
});

it('sets up two-factor sign-in: key while setting up only, encrypted, 8 hashed recovery codes shown once', function () {
    $admin = tfAdmin();
    $this->actingAs($admin)->get(route('admin.two_factor'))->assertInertia(fn (Assert $page) => $page
        ->component('admin/two-factor')->where('own.state', 'off')->where('own.key', null)->where('twoFactor', ['required' => false, 'missing' => true]));

    $this->actingAs($admin)->post(route('admin.two_factor.start'));
    $row = AdminTwoFactor::where('user_id', $admin->id)->first();
    $key = $row->secret;
    expect(strlen($key))->toBe(32)
        ->and(DB::table('admin_two_factors')->value('secret'))->not->toContain($key);
    $this->actingAs($admin)->get(route('admin.two_factor'))->assertInertia(fn (Assert $page) => $page
        ->where('own.state', 'setup')->where('own.key', Totp::grouped($key))
        ->where('own.uri', fn ($uri) => str_starts_with($uri, 'otpauth://totp/') && str_contains($uri, 'secret='.$key)));

    // A wrong code (or one from two steps away) doesn't finish it.
    $this->actingAs($admin)->post(route('admin.two_factor.confirm'), ['code' => tfCode($key, Totp::step() + 2)])
        ->assertSessionHasErrors(['code' => 'two_factor.errors.code']);
    expect($row->fresh()->confirmed_at)->toBeNull();

    $this->actingAs($admin)->post(route('admin.two_factor.confirm'), ['code' => tfCode($key)])->assertSessionHasNoErrors();
    $row->refresh();
    expect($row->confirmed_at)->not->toBeNull()->and($row->recoveryCodesLeft())->toBe(8)
        ->and(AuditLog::where('action', 'two_factor.enabled')->where('actor_id', $admin->id)->count())->toBe(1);

    $codes = null;
    $this->actingAs($admin)->get(route('admin.two_factor'))->assertInertia(function (Assert $page) use (&$codes) {
        $page->where('own.state', 'on')->where('own.key', null)->where('own.uri', null)->where('own.recoveryLeft', 8);
        $codes = $page->toArray()['props']['recoveryCodes'];
    });
    expect($codes)->toHaveCount(8)->each->toMatch('/^[a-z2-9]{5}-[a-z2-9]{5}$/');
    // Stored as hashes only; never shown again.
    $raw = (string) DB::table('admin_two_factors')->value('recovery_codes');
    foreach ($codes as $code) {
        expect($raw)->not->toContain(str_replace('-', '', $code));
    }
    $this->actingAs($admin)->get(route('admin.two_factor'))->assertInertia(fn (Assert $page) => $page->where('recoveryCodes', null)
        ->where('twoFactor.missing', false));
    // A second set-up can't replace it (a lost phone: another admin resets it).
    $this->actingAs($admin)->post(route('admin.two_factor.start'))->assertSessionHasErrors(['code' => 'admin.two_factor.errors.already_on']);
});

it('asks an admin who set it up for a code after the password, and signs in with it', function () {
    $admin = tfAdmin();
    [$key] = tfSetUp($this, $admin);
    auth()->logout();
    $this->flushSession();

    tfLogin($this, $admin)->assertRedirect(route('two_factor.challenge'));
    $this->assertGuest();
    $this->get(route('two_factor.challenge'))->assertInertia(fn (Assert $page) => $page->component('auth/two-factor-challenge'));
    // A wrong password never reaches the second step.
    $this->flushSession();
    tfLogin($this, $admin, 'wrong')->assertSessionHasErrors('email');
    $this->get(route('two_factor.challenge'))->assertRedirect(route('login'));

    tfLogin($this, $admin);
    $this->post(route('two_factor.challenge.store'), ['code' => tfCode($key)])->assertRedirect(route('home', absolute: false));
    $this->assertAuthenticatedAs($admin);
    $this->get(route('admin'))->assertOk();
    expect(AuditLog::where('action', 'two_factor.passed')->where('actor_id', $admin->id)->latest('id')->first()->meta)->toBe(['method' => 'code']);
});

it('accepts each recovery code once', function () {
    $admin = tfAdmin();
    [, $codes] = tfSetUp($this, $admin);
    auth()->logout();
    $this->flushSession();

    tfLogin($this, $admin);
    $this->post(route('two_factor.challenge.store'), ['code' => strtoupper(str_replace('-', ' ', $codes[2]))])->assertSessionHasNoErrors();
    $this->assertAuthenticatedAs($admin);
    expect(AdminTwoFactor::where('user_id', $admin->id)->first()->recoveryCodesLeft())->toBe(7);

    $this->post(route('logout'));
    tfLogin($this, $admin);
    $this->post(route('two_factor.challenge.store'), ['code' => $codes[2]])->assertSessionHasErrors(['code' => 'two_factor.errors.code']);
    $this->assertGuest();
    $this->post(route('two_factor.challenge.store'), ['code' => $codes[3]])->assertSessionHasNoErrors();
    $this->assertAuthenticatedAs($admin);
});

it('refuses wrong codes and a used time step, audits them and pauses after 5 wrong codes', function () {
    $admin = tfAdmin();
    [$key] = tfSetUp($this, $admin);
    RateLimiter::clear('two-factor-wrong:'.$admin->id);
    auth()->logout();
    $this->flushSession();

    // A code from the app works once: signing in again in the same 30 seconds with the same code is refused.
    $code = tfCode($key);
    tfLogin($this, $admin);
    $this->post(route('two_factor.challenge.store'), ['code' => $code])->assertSessionHasNoErrors();
    $this->post(route('logout'));
    tfLogin($this, $admin);
    $this->post(route('two_factor.challenge.store'), ['code' => $code])->assertSessionHasErrors(['code' => 'two_factor.errors.used']);
    $this->assertGuest();
    expect(AuditLog::where('action', 'two_factor.failed')->where('actor_id', $admin->id)->first()->meta)->toBe(['reason' => 'used']);

    $wrong = tfCode($key, Totp::step() + 5);
    foreach (range(1, 4) as $i) {
        $this->post(route('two_factor.challenge.store'), ['code' => $wrong])->assertSessionHasErrors(['code' => 'two_factor.errors.code']);
    }
    expect(AuditLog::where('action', 'two_factor.failed')->where('actor_id', $admin->id)->count())->toBe(5);
    // Paused: even the right code waits.
    $this->travel(31)->seconds();
    $this->post(route('two_factor.challenge.store'), ['code' => tfCode($key)])->assertSessionHasErrors(['code' => 'two_factor.errors.too_many']);
    $this->assertGuest();
    // The waiting sign-in ends after 10 minutes.
    $this->travel(11)->minutes();
    $this->post(route('two_factor.challenge.store'), ['code' => tfCode($key)])->assertRedirect(route('login'));
});

it('sends a session opened without the code (remember me, older sessions) to the second step', function () {
    $admin = tfAdmin();
    [$key] = tfSetUp($this, $admin);
    $this->flushSession();

    $this->actingAs($admin)->get(route('admin.accounts'))->assertRedirect(route('two_factor.challenge'));
    $this->assertGuest();
    $this->post(route('two_factor.challenge.store'), ['code' => tfCode($key)])->assertRedirect(route('admin.accounts'));
    $this->assertAuthenticatedAs($admin);
    $this->get(route('admin.accounts'))->assertOk();
});

it('lets the site switch require it: off by default with a notice, on only for an admin who uses it', function () {
    $first = tfAdmin('First Admin');
    $other = tfAdmin('Other Admin');
    expect(AdminTwoFactors::required())->toBeFalse();
    $this->actingAs($other)->get(route('admin'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('twoFactor', ['required' => false, 'missing' => true]));
    $this->actingAs($other)->get(route('admin.settings'))->assertInertia(fn (Assert $page) => $page
        ->where('twoFactorSwitch', ['required' => false, 'own' => false]));

    // Turning it on needs one's own set-up first.
    $this->actingAs($first)->post(route('admin.settings.two_factor'), ['required' => true])
        ->assertSessionHasErrors(['required' => 'admin.two_factor.errors.own_first']);
    tfSetUp($this, $first);
    $this->actingAs($first)->withSession([AdminTwoFactors::SESSION_PASSED => $first->id])
        ->post(route('admin.settings.two_factor'), ['required' => true])->assertSessionHasNoErrors();
    expect(AdminTwoFactors::required())->toBeTrue()
        ->and(AuditLog::where('action', 'two_factor.required_on')->where('actor_id', $first->id)->count())->toBe(1);

    // On: an admin without it reaches only the set-up page (and can sign out); other accounts are not concerned.
    foreach (['admin', 'admin.accounts', 'admin.settings', 'home', 'opportunities'] as $name) {
        $this->actingAs($other)->get(route($name))->assertRedirect(route('admin.two_factor'));
    }
    $this->actingAs($other)->post(route('admin.accounts.suspend', ['user' => $first->id]), ['reason' => 'Test'])
        ->assertRedirect(route('admin.two_factor'));
    $this->actingAs($other)->get(route('admin.two_factor'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('twoFactor', ['required' => true, 'missing' => true]));
    $this->actingAs($other)->post(route('admin.two_factor.start'))->assertRedirect(route('admin.two_factor'));
    $player = User::factory()->create(['role' => 'player']);
    $this->actingAs($player)->get(route('home'))->assertOk();
    $this->actingAs($first)->withSession([AdminTwoFactors::SESSION_PASSED => $first->id])->get(route('admin'))->assertOk();

    // Off again: back to the notice.
    $this->actingAs($first)->withSession([AdminTwoFactors::SESSION_PASSED => $first->id])
        ->post(route('admin.settings.two_factor'), ['required' => false])->assertSessionHasNoErrors();
    $this->actingAs($other)->get(route('admin'))->assertOk();
    expect(AuditLog::where('action', 'two_factor.required_off')->count())->toBe(1);
});

it('lets another admin who uses it reset an admin\'s two-factor sign-in, never their own', function () {
    $lost = tfAdmin('Lost Phone');
    $helper = tfAdmin('Helper');
    $plain = tfAdmin('No Two Factor');
    tfSetUp($this, $lost);

    // An admin without it can't reset others; nobody resets their own.
    $this->actingAs($plain)->post(route('admin.two_factor.reset', ['user' => $lost->id]))
        ->assertSessionHasErrors(['reset' => 'admin.two_factor.errors.reset_needs_own']);
    tfSetUp($this, $helper);
    $passed = [AdminTwoFactors::SESSION_PASSED => $helper->id];
    $this->actingAs($helper)->withSession($passed)->post(route('admin.two_factor.reset', ['user' => $helper->id]))
        ->assertSessionHasErrors(['reset' => 'admin.two_factor.errors.own_reset']);
    $this->actingAs($helper)->withSession($passed)->post(route('admin.two_factor.reset', ['user' => $plain->id]))
        ->assertSessionHasErrors(['reset' => 'admin.two_factor.errors.nothing_to_reset']);
    $player = User::factory()->create(['role' => 'player']);
    $this->actingAs($helper)->withSession($passed)->post(route('admin.two_factor.reset', ['user' => $player->id]))
        ->assertSessionHasErrors(['reset' => 'admin.two_factor.errors.nothing_to_reset']);
    $this->actingAs($helper)->withSession($passed)->post(route('admin.two_factor.reset', ['user' => 999999]))->assertNotFound();

    $this->actingAs($helper)->withSession($passed)->get(route('admin.two_factor'))->assertInertia(fn (Assert $page) => $page
        ->where('canReset', true)
        ->where('admins', fn ($admins) => collect($admins)->firstWhere('id', $lost->id)['state'] === 'on'
            && collect($admins)->firstWhere('id', $plain->id)['state'] === 'off'));
    $this->actingAs($helper)->withSession($passed)->post(route('admin.two_factor.reset', ['user' => $lost->id]))->assertSessionHasNoErrors();
    expect(AdminTwoFactor::where('user_id', $lost->id)->exists())->toBeFalse()
        ->and(AuditLog::where('action', 'two_factor.reset')->where('actor_id', $helper->id)->where('target_id', $lost->id)->first()->meta)
        ->toBe(['was' => 'on']);

    // The admin signs in with the password only again.
    auth()->logout();
    $this->flushSession();
    tfLogin($this, $lost)->assertRedirect(route('home', absolute: false));
    $this->assertAuthenticatedAs($lost);
});

it('leaves other accounts unaffected and keeps the page and its actions to admins', function () {
    $player = User::factory()->create(['role' => 'player', 'password' => bcrypt('secret-pass')]);
    tfLogin($this, $player)->assertRedirect(route('home', absolute: false));
    $this->assertAuthenticatedAs($player);
    $this->get(route('admin.two_factor'))->assertForbidden();
    $this->post(route('admin.two_factor.start'))->assertForbidden();
    $this->post(route('admin.settings.two_factor'), ['required' => true])->assertForbidden();
    // A row left on an account that is no longer an admin asks nothing.
    $former = tfAdmin('Former Admin');
    tfSetUp($this, $former);
    $former->forceFill(['role' => 'club'])->save();
    auth()->logout();
    $this->flushSession();
    tfLogin($this, $former)->assertRedirect(route('home', absolute: false));
    $this->assertAuthenticatedAs($former);
    // Guests get no second step without a password first.
    auth()->logout();
    $this->flushSession();
    $this->get(route('two_factor.challenge'))->assertRedirect(route('login'));
    $this->post(route('two_factor.challenge.store'), ['code' => '123456'])->assertRedirect(route('login'));
});

it('renews the recovery codes with a code from the app, keeps the key out of "Copy my data", has its limiters', function () {
    $admin = tfAdmin();
    [$key, $codes] = tfSetUp($this, $admin);
    $passed = [AdminTwoFactors::SESSION_PASSED => $admin->id];
    $this->actingAs($admin)->withSession($passed)->post(route('admin.two_factor.recovery_codes'), ['code' => '000000'])
        ->assertSessionHasErrors(['code' => 'two_factor.errors.code']);
    $this->actingAs($admin)->withSession($passed)->post(route('admin.two_factor.recovery_codes'), ['code' => tfCode($key)])->assertSessionHasNoErrors();
    $new = null;
    $this->actingAs($admin)->withSession($passed)->get(route('admin.two_factor'))->assertInertia(function (Assert $page) use (&$new) {
        $new = $page->toArray()['props']['recoveryCodes'];
    });
    expect($new)->toHaveCount(8)->not->toBe($codes);

    $export = $this->actingAs($admin)->withSession($passed)->get(route('account.export'))->assertOk()->json();
    expect($export['admin_two_factor'])->toMatchArray(['set_up' => true, 'recovery_codes_left' => 8])
        ->and(json_encode($export))->not->toContain($key);

    expect(Route::getRoutes()->getByName('two_factor.challenge.store')->gatherMiddleware())->toContain('throttle:two-factor')
        ->and(Route::getRoutes()->getByName('admin.two_factor.confirm')->gatherMiddleware())->toContain('throttle:admin-two-factor');
});
