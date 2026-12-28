<?php

use App\Models\Conversation;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Services\AppMode;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

// Website app mode (decisions.md 2026-12-24): the website's pages inside the phone app's WebView.

const APP_UA = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36 ContactfootApp/1';

function appNotify(User $user, bool $read = false): void
{
    $user->notifications()->create([
        'id' => (string) Str::uuid(),
        'type' => 'test',
        'data' => ['key' => 'notifications.message_reply', 'params' => ['name' => 'Awa Diallo']],
        'read_at' => $read ? now() : null,
    ]);
}

it('reads the app marker in the User-Agent only', function () {
    expect(AppMode::fromUserAgent(APP_UA))->toBeTrue()
        ->and(AppMode::fromUserAgent('ContactfootApp/2'))->toBeTrue()
        ->and(AppMode::fromUserAgent('Mozilla/5.0 Chrome/131.0'))->toBeFalse()
        ->and(AppMode::fromUserAgent('ContactfootApp'))->toBeFalse()
        ->and(AppMode::fromUserAgent('MyContactfootApp/1'))->toBeFalse()
        ->and(AppMode::fromUserAgent(null))->toBeFalse();
});

it('is off for a normal browser and on for the app, the layout flag shared with every page', function () {
    $this->get('/')->assertOk()->assertInertia(fn (Assert $p) => $p->where('appMode', false));
    $this->withHeader('User-Agent', APP_UA)->get('/')->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('home')->where('appMode', true));
    // Every kind of page gets it: a menu page, the sign-in page, a Settings page.
    $this->withHeader('User-Agent', APP_UA)->get(route('protect'))->assertInertia(fn (Assert $p) => $p->where('appMode', true));
    $this->withHeader('User-Agent', APP_UA)->get(route('login'))->assertInertia(fn (Assert $p) => $p->component('auth/login')->where('appMode', true));
    $this->actingAs(User::factory()->create())->withHeader('User-Agent', APP_UA)->get('/settings/profile')
        ->assertInertia(fn (Assert $p) => $p->where('appMode', true));
});

it('remembers app mode for the session, so a request without the marker keeps it until sign out', function () {
    $this->withHeader('User-Agent', APP_UA)->get('/')->assertSessionHas(AppMode::SESSION_KEY, true);
    $this->withHeader('User-Agent', 'Mozilla/5.0 Chrome/131.0')->get(route('protect'))
        ->assertInertia(fn (Assert $p) => $p->where('appMode', true));

    // A new session (another browser) is not in app mode.
    $this->flushSession();
    $this->withHeader('User-Agent', 'Mozilla/5.0 Chrome/131.0')->get('/')->assertInertia(fn (Assert $p) => $p->where('appMode', false));
});

it('ends with the session at sign out unless the app marker is still sent', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->withHeader('User-Agent', APP_UA)->get('/')->assertSessionHas(AppMode::SESSION_KEY, true);
    $this->withHeader('User-Agent', 'Mozilla/5.0 Chrome/131.0')->post('/logout')->assertRedirect();
    $this->withHeader('User-Agent', 'Mozilla/5.0 Chrome/131.0')->get('/')->assertInertia(fn (Assert $p) => $p->where('appMode', false));
});

it('switches the language with ?lang, for the next pages too', function () {
    $this->withHeader('Accept-Language', 'fr')->get('/?lang=ar')
        ->assertCookie('locale', 'ar')
        ->assertSee('<html lang="ar" dir="rtl">', false)
        ->assertInertia(fn (Assert $p) => $p->where('locale', 'ar')->where('dir', 'rtl'));
    // The next page without ?lang keeps it (the cookie, as the picker).
    $this->withCookie('locale', 'ar')->get(route('protect'))->assertInertia(fn (Assert $p) => $p->where('locale', 'ar'));

    // It wins over a language chosen before in this browser.
    $this->withCookie('locale', 'de')->get('/opportunities?lang=zh')->assertCookie('locale', 'zh')
        ->assertInertia(fn (Assert $p) => $p->where('locale', 'zh'));
});

it('ignores an unknown or malformed ?lang and leaves the language as it was', function () {
    foreach (['xx', 'EN', 'en-US', '', 'arabic', 'ar-x'] as $bad) {
        $this->withCookie('locale', 'es')->get('/?lang='.$bad)->assertCookieMissing('locale')
            ->assertInertia(fn (Assert $p) => $p->where('locale', 'es'));
    }
    $this->withCookie('locale', 'es')->get('/?lang[]=ar')->assertOk()->assertInertia(fn (Assert $p) => $p->where('locale', 'es'));
    // The same language as the cookie: nothing to change.
    $this->withCookie('locale', 'es')->get('/?lang=es')->assertCookieMissing('locale');
});

it('saves the ?lang language on the account in the app only (the app\'s picker is the member\'s picker)', function () {
    $user = User::factory()->create();
    $user->forceFill(['language' => 'fr'])->save();

    // A link with ?lang in a normal browser changes this browser's language only.
    $this->actingAs($user)->get('/?lang=ru')->assertInertia(fn (Assert $p) => $p->where('locale', 'ru'));
    expect($user->fresh()->language)->toBe('fr');

    $this->actingAs($user->fresh())->withHeader('User-Agent', APP_UA)->get('/?lang=pt')
        ->assertInertia(fn (Assert $p) => $p->where('locale', 'pt'));
    expect($user->fresh()->language)->toBe('pt');
});

it('reads ?lang on page loads only, never on a form sent', function () {
    $user = User::factory()->create();
    $user->forceFill(['language' => 'fr'])->save();
    $this->actingAs($user)->withHeader('User-Agent', APP_UA)->post('/notifications/read?lang=de')->assertCookieMissing('locale');
    expect($user->fresh()->language)->toBe('fr');
});

it('gives a guest the badge with nothing in it', function () {
    $this->getJson(route('app.badge'))->assertOk()
        ->assertExactJson(['signed_in' => false, 'bells' => 0, 'messages' => 0, 'role' => null])
        ->assertHeader('Cache-Control', 'no-store, private');
    expect(route('app.badge', absolute: false))->toBe('/app/badge');
});

it('gives a member the website\'s unread counts and nothing else', function () {
    $player = PlayerProfile::factory()->aged(21)->create(['position' => 'striker'])->user->fresh();
    $agent = User::factory()->role('agent')->create(['name' => 'Awa Agent']);
    appNotify($player);
    appNotify($player, read: true);
    appNotify($agent);

    $this->actingAs($player)->getJson(route('app.badge'))->assertOk()
        ->assertExactJson(['signed_in' => true, 'bells' => 1, 'messages' => 0, 'role' => 'player']);

    // A message from the agent: one unread conversation, and its bell.
    $this->actingAs($agent)->post(route('messages.contact', $player), ['body' => 'Hello, could you send your stats?']);
    expect(Conversation::unreadCountFor($player))->toBe(1);
    $badge = $this->actingAs($player)->getJson(route('app.badge'))->assertOk()
        ->assertExactJson(['signed_in' => true, 'bells' => 2, 'messages' => 1, 'role' => 'player'])->json();
    // The same numbers as the website's header (shared props) and its poll.
    $this->actingAs($player)->getJson(route('messages.unread'))->assertJson(['messages' => $badge['messages'], 'notifications' => $badge['bells']]);
    $this->actingAs($player)->get('/')->assertInertia(fn (Assert $p) => $p
        ->where('notifications.unread', $badge['bells'])->where('notifications.messages', $badge['messages']));

    // Read: back to zero.
    $this->actingAs($player)->postJson('/notifications/read');
    $this->actingAs($player)->getJson(route('app.badge'))->assertExactJson(['signed_in' => true, 'bells' => 0, 'messages' => 1, 'role' => 'player']);
});

it('sends the member\'s own account type, so the app shows the website\'s menu (null for a suspended admin)', function () {
    foreach (['club', 'academy', 'admin', 'coach', 'agent', 'scout', 'photographer', 'sponsor'] as $role) {
        $user = User::factory()->role($role)->create();
        $this->actingAs($user)->getJson(route('app.badge'))->assertOk()
            ->assertExactJson(['signed_in' => true, 'bells' => 0, 'messages' => 0, 'role' => $role]);
    }
    // A suspended admin: no Administration in the app, as on the website (the console refuses them).
    $admin = User::factory()->role('admin')->create(['status' => 'suspended']);
    $this->actingAs($admin)->getJson(route('app.badge'))->assertJson(['signed_in' => true, 'role' => null]);
    // A suspended club member keeps its type (the website keeps My posted offers in its menu and explains there).
    $club = User::factory()->role('club')->create(['status' => 'suspended']);
    $this->actingAs($club)->getJson(route('app.badge'))->assertJson(['role' => 'club']);
});

it('keeps the badge private: no cache, no CORS, nothing for another origin', function () {
    $user = User::factory()->role('admin')->create();
    $this->actingAs($user)->withHeader('Origin', 'https://evil.example')->getJson(route('app.badge'))->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeaderMissing('Access-Control-Allow-Origin')
        ->assertHeaderMissing('Access-Control-Allow-Credentials');
    $this->withHeader('Origin', 'https://evil.example')->withHeader('Access-Control-Request-Method', 'GET')
        ->options('/app/badge')->assertHeaderMissing('Access-Control-Allow-Origin');
});

it('has its own limiter on the badge', function () {
    $user = User::factory()->create();
    RateLimiter::clear('app-badge');
    for ($i = 0; $i < 60; $i++) {
        $this->actingAs($user)->getJson(route('app.badge'))->assertOk();
    }
    $this->actingAs($user)->getJson(route('app.badge'))->assertStatus(429);
    // Another limiter's counter is not used up by it.
    $this->actingAs($user)->getJson(route('messages.unread'))->assertOk();
});

it('shows the bell\'s list as a page for the app', function () {
    $this->withHeader('User-Agent', APP_UA)->get(route('app.notifications'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('app/notifications')->where('appMode', true)->where('auth.user', null));
    // Also outside the app (a normal browser, another session).
    $this->flushSession();
    $user = User::factory()->create();
    $this->actingAs($user)->withHeader('User-Agent', 'Mozilla/5.0 Chrome/131.0')->get(route('app.notifications'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('app/notifications')->where('appMode', false));
});

it('keeps a member who signs up in the app signed in (remember me), and not on the website', function () {
    $this->withHeader('User-Agent', APP_UA)->post('/register', [
        'name' => 'App Player', 'email' => 'app.player@example.com', 'password' => 'password', 'password_confirmation' => 'password',
    ])->assertRedirect();
    $this->assertAuthenticated();
    expect(User::where('email', 'app.player@example.com')->value('remember_token'))->not->toBeNull();

    auth()->logout();
    $this->flushSession();
    $this->withHeader('User-Agent', 'Mozilla/5.0 Chrome/131.0')->post('/register', [
        'name' => 'Web Player', 'email' => 'web.player@example.com', 'password' => 'password', 'password_confirmation' => 'password',
    ])->assertRedirect();
    expect(User::where('email', 'web.player@example.com')->value('remember_token'))->toBeNull();
});

it('lets a member copy their data as a file download with a file name', function () {
    $user = User::factory()->create();
    $this->actingAs($user)->withHeader('User-Agent', APP_UA)->get(route('account.export'))->assertOk()
        ->assertHeader('Content-Disposition', 'attachment; filename="contactfoot-my-data.json"')
        ->assertJsonPath('user.id', $user->id);
});
