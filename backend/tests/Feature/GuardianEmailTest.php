<?php

use App\Mail\GuardianInvitationMail;
use App\Models\AuditLog;
use App\Models\Guardian;
use App\Models\GuardianInvitation;
use App\Models\MailSetting;
use App\Models\PlayerProfile;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

// Guardian requests by email (part 3a, Q21, B99): once an admin saved the email settings, a child's request is emailed to
// the invited address with a signed link, and only the account that opened that link while holding the address can
// accept it. Without email settings the earlier flow stays.

function geChild(string $name = 'Kofi Mensah'): User
{
    $user = PlayerProfile::factory()->aged(15)->create(['position' => 'winger'])->user;
    $user->forceFill(['name' => $name, 'language' => 'fr'])->save();

    return $user->fresh();
}

function geParent(string $email = 'akosua@example.org', string $language = 'en'): User
{
    return User::factory()->create(['role' => 'player', 'email' => $email, 'name' => 'Akosua Mensah', 'language' => $language]);
}

function geMailOn(): void
{
    MailSetting::forceCreate(['host' => 'mail.example.com', 'port' => 587, 'encryption' => 'tls', 'from_address' => 'no-reply@example.com', 'from_name' => 'Contactfoot']);
}

/** The child asks $email; returns the emailed link (null when no email was sent). */
function geInvite($test, User $child, string $email): ?string
{
    $test->actingAs($child)->post(route('guardian.invite'), ['email' => $email])->assertSessionHasNoErrors();
    $link = null;
    Mail::assertSent(GuardianInvitationMail::class, function (GuardianInvitationMail $m) use ($email, &$link) {
        if ($m->hasTo(strtolower($email))) {
            $link = $m->link;
        }

        return true;
    });

    return $link;
}

function geReceived($test, User $user): array
{
    $out = null;
    $test->actingAs($user)->get(route('passport'))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $out = $p->toArray()['props']['guardianPanel']['received'] ?? [];
        });

    return $out;
}

it('keeps the earlier flow without email settings: nothing is emailed and the account with the address accepts', function () {
    Mail::fake();
    $child = geChild();
    $parent = geParent();
    $this->actingAs($child)->post(route('guardian.invite'), ['email' => $parent->email])->assertSessionHasNoErrors();
    Mail::assertNothingSent();
    $invitation = GuardianInvitation::sole();
    expect($invitation->needsEmailLink())->toBeFalse()->and(geReceived($this, $parent)[0]['block'])->toBeNull();
    $this->actingAs($parent)->post(route('guardian.accept', $invitation), ['confirm' => true])->assertSessionHasNoErrors();
    expect(Guardian::count())->toBe(1);
});

it('emails the request with a link once email is set up; only the account holding the address accepts after opening it (B99)', function () {
    Mail::fake();
    geMailOn();
    $child = geChild();
    $link = geInvite($this, $child, 'Akosua@Example.org');
    $invitation = GuardianInvitation::sole();
    expect($link)->toStartWith(url('/guardian/invitations/'.$invitation->id.'/email/'))->toContain('signature=')->toContain('expires=')
        ->and($invitation->needsEmailLink())->toBeTrue()->and($invitation->email_sent_at)->not->toBeNull()
        ->and($invitation->email_link_token)->toHaveLength(64)->and($link)->not->toContain($invitation->email_link_token)
        ->and(AuditLog::where('action', 'guardian.invitation_emailed')->sole()->actor_id)->toBe($child->id);

    // The account that takes the address (a 2nd account of the child, or anyone): the request shows, but accepting
    // needs the link.
    $taker = geParent('akosua@example.org');
    expect(geReceived($this, $taker)[0]['block'])->toBe('email_link_required');
    $this->actingAs($taker)->post(route('guardian.accept', $invitation), ['confirm' => true])
        ->assertSessionHasErrors(['guardian' => 'guardian.errors.email_link_required']);

    // The link opened by another account (the child's own, or someone signed in elsewhere): refused, nothing saved.
    $other = geParent('someone@example.org');
    foreach ([$child, $other] as $user) {
        $this->actingAs($user)->get($link)->assertRedirect(route('passport', ['guardian' => 1]))
            ->assertSessionHasErrors(['guardian' => 'guardian.errors.email_link_invalid']);
    }
    // Altered: another token, or the signature removed.
    $this->actingAs($taker)->get(route('guardian.email', ['invitation' => $invitation->id, 'token' => str_repeat('a', 48)]))
        ->assertSessionHasErrors(['guardian' => 'guardian.errors.email_link_invalid']);
    $this->actingAs($taker)->get(preg_replace('/[?&]signature=[^&]+/', '', $link))
        ->assertSessionHasErrors(['guardian' => 'guardian.errors.email_link_invalid']);
    expect($invitation->fresh()->email_confirmed_by)->toBeNull();

    // A guest is sent to sign in first.
    auth()->logout();
    $this->get($link)->assertRedirect(route('login'));

    // The account holding the address opens it: it can accept now.
    $this->actingAs($taker)->get($link)->assertRedirect(route('passport', ['guardian' => 1]))->assertSessionHasNoErrors();
    expect($invitation->fresh()->email_confirmed_by)->toBe($taker->id)
        ->and(geReceived($this, $taker)[0]['block'])->toBeNull();
    $this->actingAs($taker)->post(route('guardian.accept', $invitation), ['confirm' => true])->assertSessionHasNoErrors();
    expect(Guardian::where('minor_user_id', $child->id)->where('guardian_user_id', $taker->id)->exists())->toBeTrue();
});

it('stops an opened link from counting once the account changes its email, and expires links after 30 days', function () {
    Mail::fake();
    geMailOn();
    $child = geChild();
    $parent = geParent();
    $link = geInvite($this, $child, $parent->email);
    $invitation = GuardianInvitation::sole();

    $this->travel(GuardianInvitation::EMAIL_LINK_DAYS + 1)->days();
    $this->actingAs($parent)->get($link)->assertSessionHasErrors(['guardian' => 'guardian.errors.email_link_invalid']);
    $this->travelBack();

    $this->actingAs($parent)->get($link)->assertSessionHasNoErrors();
    // Another account now holds the address: the confirmation was the first account's, not the address's.
    $parent->forceFill(['email' => 'moved@example.org'])->save();
    $second = geParent('akosua@example.org');
    $this->actingAs($second)->post(route('guardian.accept', $invitation), ['confirm' => true])
        ->assertSessionHasErrors(['guardian' => 'guardian.errors.email_link_required']);
    expect(Guardian::count())->toBe(0);
});

it('sends a new link when the child asks again after a decline: the old one stops working', function () {
    Mail::fake();
    geMailOn();
    $child = geChild();
    $parent = geParent();
    $old = geInvite($this, $child, $parent->email);
    $invitation = GuardianInvitation::sole();
    $this->actingAs($parent)->get($old)->assertSessionHasNoErrors();
    $this->actingAs($parent)->post(route('guardian.decline', $invitation))->assertSessionHasNoErrors();

    Mail::fake();
    $new = geInvite($this, $child, $parent->email);
    expect($new)->not->toBe($old)->and($invitation->fresh()->email_confirmed_by)->toBeNull();
    $this->actingAs($parent)->get($old)->assertSessionHasErrors(['guardian' => 'guardian.errors.email_link_invalid']);
    $this->actingAs($parent)->get($new)->assertSessionHasNoErrors();
    $this->actingAs($parent)->post(route('guardian.accept', $invitation), ['confirm' => true])->assertSessionHasNoErrors();
    expect(Guardian::count())->toBe(1);
});

it('writes the email in the invitee\'s language, else the child\'s, and leaves out a child name with contact details', function () {
    Mail::fake();
    geMailOn();
    geParent('akosua@example.org', 'ar');
    $this->actingAs(geChild())->post(route('guardian.invite'), ['email' => 'akosua@example.org'])->assertSessionHasNoErrors();
    $this->actingAs(geChild('Coach Ali WhatsApp 77 123 45 67'))->post(route('guardian.invite'), ['email' => 'nobody@example.org'])->assertSessionHasNoErrors();

    Mail::assertSent(GuardianInvitationMail::class, function (GuardianInvitationMail $m) {
        if (! $m->hasTo('akosua@example.org')) {
            return false;
        }
        $html = $m->locale('ar')->render();
        expect($m->locale)->toBe('ar')->and($m->childName)->toBe("\u{2068}Kofi Mensah\u{2069}")
            ->and($html)->toContain('dir="rtl"')->toContain('Kofi Mensah')->toContain(e($m->link));

        return true;
    });
    Mail::assertSent(GuardianInvitationMail::class, function (GuardianInvitationMail $m) {
        if (! $m->hasTo('nobody@example.org')) {
            return false;
        }
        $html = $m->render();
        expect($m->locale)->toBe('fr')->and($m->childName)->toBeNull()->and($html)->not->toContain('WhatsApp')
            ->and($html)->toContain('Un joueur de moins de 18 ans');

        return true;
    });
});

it('keeps the request when the email can not be sent, and still asks for the link', function () {
    geMailOn();
    MailSetting::query()->update(['host' => '127.0.0.1', 'port' => 1, 'encryption' => 'none']);
    $child = geChild();
    $this->actingAs($child)->post(route('guardian.invite'), ['email' => 'akosua@example.org'])->assertSessionHasNoErrors();
    expect(GuardianInvitation::sole()->needsEmailLink())->toBeTrue()
        ->and(AuditLog::where('action', 'guardian.invitation_email_failed')->count())->toBe(1);
});
