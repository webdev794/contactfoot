<?php

use App\Mail\EmailCheckMail;
use App\Mail\GuardianInvitationMail;
use App\Models\AuditLog;
use App\Models\EmailCheck;
use App\Models\Guardian;
use App\Models\GuardianInvitation;
use App\Models\MailSetting;
use App\Models\PlayerProfile;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

// Email check (Q21, decisions.md 2026-12-30): once email is set up (settings saved on Administration › Settings), a new
// account and a changed address are confirmed with an emailed link before the account can accept a parent or guardian
// request. Without email settings nothing changes. Accounts made before count as confirmed.

function ecMailOn(): void
{
    MailSetting::forceCreate(['host' => 'mail.example.com', 'port' => 587, 'encryption' => 'tls', 'from_address' => 'no-reply@example.com', 'from_name' => 'Contactfoot']);
}

function ecRegister($test, string $email = 'new.parent@example.org', array $extra = [])
{
    return $test->post(route('register'), ['name' => 'New Parent', 'email' => $email, 'password' => 'password-123', 'password_confirmation' => 'password-123', ...$extra]);
}

/** The link of the last EmailCheckMail sent to $email (null when none). */
function ecLink(string $email): ?string
{
    $link = null;
    Mail::assertSent(EmailCheckMail::class, function (EmailCheckMail $m) use ($email, &$link) {
        if ($m->hasTo($email)) {
            $link = $m->link;
        }

        return true;
    });

    return $link;
}

function ecChild(): User
{
    return PlayerProfile::factory()->aged(15)->create(['position' => 'winger'])->user->fresh();
}

function ecPage($test, string $url, ?User $user = null): array
{
    $out = null;
    ($user ? $test->actingAs($user) : $test)->get($url)->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $p->component('auth/verify-email');
            $out = $p->toArray()['props'];
        });

    return $out;
}

it('changes nothing while email is not set up: no email, no check, the new account accepts a guardian request', function () {
    Mail::fake();
    $child = ecChild();
    $this->actingAs($child)->post(route('guardian.invite'), ['email' => 'new.parent@example.org']);
    auth()->logout();

    ecRegister($this)->assertRedirect(route('home'));
    $parent = User::firstWhere('email', 'new.parent@example.org');
    Mail::assertNothingSent();
    expect(EmailCheck::count())->toBe(0)->and(EmailCheck::required($parent))->toBeFalse();
    $this->actingAs($parent)->get(route('verification.notice'))->assertRedirect(route('home'));
    $this->actingAs($parent)->post(route('verification.send'))->assertRedirect(route('home'));
    Mail::assertNothingSent();

    // An email change: nothing either.
    $this->actingAs($parent)->patch(route('profile.update'), ['name' => 'New Parent', 'email' => 'parent2@example.org'])
        ->assertRedirect(route('profile.edit'));
    Mail::assertNothingSent();
    expect(EmailCheck::count())->toBe(0);
});

it('asks a new account to confirm its address once email is set up, and only then lets it accept a guardian request', function () {
    Mail::fake();
    ecMailOn();
    // A request sent before email was set up (no emailed link): the earlier flow, but the new account must confirm first.
    $child = ecChild();
    $invitation = GuardianInvitation::forceCreate(['minor_user_id' => $child->id, 'email' => 'new.parent@example.org']);

    ecRegister($this)->assertRedirect(route('verification.notice'));
    $parent = User::firstWhere('email', 'new.parent@example.org');
    $link = ecLink('new.parent@example.org');
    expect($link)->toStartWith(url('/verify-email/'.$parent->id.'/'.sha1('new.parent@example.org')))
        ->toContain('expires=')->toContain('signature=')
        ->and(EmailCheck::required($parent))->toBeTrue()
        ->and($parent->fresh()->email_verified_at)->toBeNull()
        ->and(AuditLog::where('action', 'email_check.emailed')->sole()->actor_id)->toBe($parent->id);

    $page = ecPage($this, route('verification.notice'), $parent);
    expect($page)->toMatchArray(['state' => 'pending', 'email' => 'new.parent@example.org', 'sent' => true, 'continueUrl' => route('home')]);

    // The guardian panel says why, and accepting is refused.
    $this->actingAs($parent)->get(route('passport'))->assertInertia(fn (Assert $p) => $p->where('guardianPanel.received.0.block', 'email_unconfirmed'));
    $this->actingAs($parent)->post(route('guardian.accept', $invitation), ['confirm' => true])
        ->assertSessionHasErrors(['guardian' => 'guardian.errors.email_unconfirmed']);
    expect(Guardian::count())->toBe(0);

    // The link opened in a mail app, without signing in: confirmed.
    auth()->logout();
    $page = ecPage($this, $link);
    expect($page)->toMatchArray(['state' => 'confirmed', 'canResend' => false, 'continueUrl' => route('login')])
        ->and(EmailCheck::count())->toBe(0)
        ->and($parent->fresh()->email_verified_at)->not->toBeNull()
        ->and(EmailCheck::required($parent->fresh()))->toBeFalse();
    // Opened again: still "confirmed".
    expect(ecPage($this, $link)['state'])->toBe('confirmed');

    $this->actingAs($parent->fresh())->get(route('verification.notice'))->assertRedirect(route('home'));
    $this->actingAs($parent->fresh())->post(route('guardian.accept', $invitation), ['confirm' => true])->assertSessionHasNoErrors();
    expect(Guardian::where('guardian_user_id', $parent->id)->exists())->toBeTrue();
});

it('counts accounts made before email was set up as confirmed, and stops asking while email is turned off', function () {
    Mail::fake();
    $old = User::factory()->unverified()->create();
    ecMailOn();
    expect(EmailCheck::required($old))->toBeFalse();
    $this->actingAs($old)->get(route('verification.notice'))->assertRedirect(route('home'));
    auth()->logout();

    ecRegister($this, 'late@example.org');
    $late = User::firstWhere('email', 'late@example.org');
    expect(EmailCheck::required($late))->toBeTrue();
    MailSetting::query()->delete(); // "Turn email off"
    expect(EmailCheck::required($late))->toBeFalse();
    $this->actingAs($late)->get(route('verification.notice'))->assertRedirect(route('home'));
    ecMailOn();
    expect(EmailCheck::required($late))->toBeTrue();
});

it('refuses expired, altered and other-address links with the same page, and offers a new link to the account', function () {
    Mail::fake();
    ecMailOn();
    ecRegister($this);
    $user = User::firstWhere('email', 'new.parent@example.org');
    $link = ecLink('new.parent@example.org');

    $altered = [
        str_replace('signature=', 'signature=0', $link),
        preg_replace('/[?&]signature=[^&]+/', '', $link),
        str_replace('/'.$user->id.'/', '/'.($user->id + 1).'/', $link),
        str_replace(sha1('new.parent@example.org'), sha1('other@example.org'), $link),
    ];
    foreach ($altered as $url) {
        expect(ecPage($this, $url, $user))->toMatchArray(['state' => 'invalid', 'canResend' => true, 'email' => 'new.parent@example.org']);
    }
    // Expired (7 days).
    $this->travel(EmailCheck::LINK_DAYS)->days();
    $this->travel(1)->minutes();
    expect(ecPage($this, $link, $user)['state'])->toBe('invalid');
    // A guest is asked to sign in, then lands on "Confirm your email address".
    auth()->logout();
    expect(ecPage($this, $link))->toMatchArray(['state' => 'invalid', 'canResend' => false, 'email' => null, 'continueUrl' => route('login')]);
    $this->post(route('login'), ['email' => 'new.parent@example.org', 'password' => 'password-123'])->assertRedirect(route('verification.notice'));
    expect(EmailCheck::required($user))->toBeTrue();

    // "Send a new link": a new email, and the new link works.
    $this->actingAs($user)->post(route('verification.send'))->assertRedirect(route('verification.notice'))->assertSessionHas('status', 'link_sent');
    Mail::assertSent(EmailCheckMail::class, 2);
    expect(ecPage($this, ecLink('new.parent@example.org'), $user)['state'])->toBe('confirmed');
});

it('limits "Send a new link" to 2 a minute', function () {
    Mail::fake();
    ecMailOn();
    ecRegister($this);
    $user = User::firstWhere('email', 'new.parent@example.org');
    $this->actingAs($user)->post(route('verification.send'))->assertRedirect();
    $this->actingAs($user)->post(route('verification.send'))->assertRedirect();
    $this->actingAs($user)->post(route('verification.send'))->assertTooManyRequests();
    Mail::assertSent(EmailCheckMail::class, 3); // the sign-up's email and two new links
});

it('says so when the email could not be sent, and lets the member try again', function () {
    ecMailOn();
    Mail::shouldReceive('to')->andThrow(new RuntimeException('smtp down user@example.org'));
    ecRegister($this)->assertRedirect(route('verification.notice'));
    $user = User::firstWhere('email', 'new.parent@example.org');
    expect(ecPage($this, route('verification.notice'), $user))->toMatchArray(['state' => 'pending', 'sent' => false])
        ->and(AuditLog::where('action', 'email_check.email_failed')->count())->toBe(1);
    $this->actingAs($user)->post(route('verification.send'))->assertSessionHas('status', 'link_failed');
});

it('confirms a changed address with a link sent to the new one; the new address is used at once', function () {
    Mail::fake();
    $member = User::factory()->create(['email' => 'first@example.org', 'name' => 'Ama Owusu']);
    ecMailOn();

    $this->actingAs($member)->from(route('profile.edit'))
        ->patch(route('profile.update'), ['name' => 'Ama Owusu', 'email' => 'second@example.org'])
        ->assertRedirect(route('verification.notice'));
    $member->refresh();
    expect($member->email)->toBe('second@example.org')->and($member->email_verified_at)->toBeNull()
        ->and(EmailCheck::required($member))->toBeTrue();
    $first = ecLink('second@example.org');
    Mail::assertNotSent(EmailCheckMail::class, fn (EmailCheckMail $m) => $m->hasTo('first@example.org'));
    // "Continue" goes back to Settings › Profile.
    expect(ecPage($this, route('verification.notice'), $member))->toMatchArray(['email' => 'second@example.org', 'continueUrl' => route('profile.edit')]);

    // Changed again before confirming: the earlier link no longer works; the newest one does.
    $this->actingAs($member)->patch(route('profile.update'), ['name' => 'Ama Owusu', 'email' => 'third@example.org']);
    $member->refresh();
    expect(ecPage($this, $first, $member)['state'])->toBe('invalid')
        ->and(ecPage($this, ecLink('third@example.org'), $member)['state'])->toBe('confirmed')
        ->and(EmailCheck::required($member->fresh()))->toBeFalse();

    // A name change alone starts nothing.
    $this->actingAs($member->fresh())->patch(route('profile.update'), ['name' => 'Ama O.', 'email' => 'third@example.org'])
        ->assertRedirect(route('profile.edit'));
    expect(EmailCheck::count())->toBe(0);
});

it('counts the guardian request\'s own emailed link as the email check', function () {
    Mail::fake();
    ecMailOn();
    ecRegister($this, 'mum@example.org');
    $mum = User::firstWhere('email', 'mum@example.org');
    auth()->logout();
    $child = ecChild();
    $this->actingAs($child)->post(route('guardian.invite'), ['email' => 'mum@example.org'])->assertSessionHasNoErrors();
    $link = null;
    Mail::assertSent(GuardianInvitationMail::class, function (GuardianInvitationMail $m) use (&$link) {
        $link = $m->link;

        return true;
    });
    expect(EmailCheck::required($mum))->toBeTrue();

    $this->actingAs($mum)->get($link)->assertRedirect(route('passport', ['guardian' => 1]))->assertSessionHasNoErrors();
    expect(EmailCheck::required($mum->fresh()))->toBeFalse();
    $this->actingAs($mum->fresh())->post(route('guardian.accept', GuardianInvitation::sole()), ['confirm' => true])->assertSessionHasNoErrors();
    expect(Guardian::where('guardian_user_id', $mum->id)->exists())->toBeTrue();
});

it('sends the header sign-up dialog\'s "Continue" back to the page it was opened on', function () {
    Mail::fake();
    ecMailOn();
    $this->from(route('opportunities'))->post(route('register'), [
        'name' => 'Stay', 'email' => 'stay@example.org', 'password' => 'password-123', 'password_confirmation' => 'password-123', 'stay' => true,
    ])->assertRedirect(route('verification.notice'));
    $user = User::firstWhere('email', 'stay@example.org');
    expect(ecPage($this, route('verification.notice'), $user)['continueUrl'])->toBe(route('opportunities'));
});

it('sends the email in the account\'s language', function () {
    Mail::fake();
    $member = User::factory()->create(['email' => 'first@example.org', 'language' => 'ar']);
    ecMailOn();
    $this->actingAs($member)->patch(route('profile.update'), ['name' => $member->name, 'email' => 'second@example.org']);
    Mail::assertSent(EmailCheckMail::class, fn (EmailCheckMail $m) => $m->hasTo('second@example.org') && $m->locale === 'ar');
});

it('confirms the address with the link the phone app opens, ?lang= added (B299); other changes still break it', function () {
    Mail::fake();
    ecMailOn();
    ecRegister($this);
    $parent = User::firstWhere('email', 'new.parent@example.org');
    $link = ecLink('new.parent@example.org');
    auth()->logout();
    expect(ecPage($this, $link.'&lang=xx&x=1')['state'])->toBe('invalid'); // another parameter still breaks it
    expect(ecPage($this, $link.'&lang=fr')['state'])->toBe('confirmed')
        ->and(EmailCheck::required($parent->fresh()))->toBeFalse();
});

it('accepts the guardian request\'s emailed link opened in the phone app, ?lang= added (B299)', function () {
    Mail::fake();
    ecMailOn();
    ecRegister($this, 'mum@example.org');
    $mum = User::firstWhere('email', 'mum@example.org');
    auth()->logout();
    $child = ecChild();
    $this->actingAs($child)->post(route('guardian.invite'), ['email' => 'mum@example.org'])->assertSessionHasNoErrors();
    $link = null;
    Mail::assertSent(GuardianInvitationMail::class, function (GuardianInvitationMail $m) use (&$link) {
        $link = $m->link;

        return true;
    });
    $this->actingAs($mum)->get($link.'&lang=fr')->assertRedirect(route('passport', ['guardian' => 1]))->assertSessionHasNoErrors();
    expect(EmailCheck::required($mum->fresh()))->toBeFalse();
});
