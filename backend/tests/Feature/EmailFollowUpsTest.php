<?php

use App\Mail\BellMail;
use App\Mail\EmailChangedMail;
use App\Mail\GuardianInvitationMail;
use App\Models\AuditLog;
use App\Models\Club;
use App\Models\EmailCheck;
use App\Models\Guardian;
use App\Models\GuardianInvitation;
use App\Models\MailSetting;
use App\Models\PlayerProfile;
use App\Models\TrialDay;
use App\Models\TrialDayRegistration;
use App\Models\User;
use App\Notifications\TrialDayAttendanceNotice;
use App\Services\BellEmails;
use App\Services\OldAddressNotice;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

// Email follow-ups (decisions.md 2026-12-30): the trial day attendance bells that are emailed, the email to the OLD
// address when Settings › Profile changes it, and "Send the email now" for guardian requests made before email was set up.

function efMailOn(): void
{
    MailSetting::forceCreate(['host' => 'mail.example.com', 'port' => 587, 'encryption' => 'tls', 'from_address' => 'no-reply@example.com', 'from_name' => 'Contactfoot']);
}

function efPlayer(string $name, int $age = 22, string $language = 'en'): User
{
    $profile = PlayerProfile::factory()->aged($age)->create(['name' => $name, 'position' => 'striker']);
    $profile->user->forceFill(['name' => $name, 'language' => $language])->save();

    return $profile->user->fresh();
}

function efDay(): TrialDay
{
    $club = Club::factory()->verified()->create(['name' => 'FC Attendance']);
    $day = new TrialDay([
        'club_id' => $club->id, 'title' => 'Open trial', 'city' => 'Abidjan', 'country' => 'CI',
        'event_date' => now()->addDay()->toDateString(), 'start_time' => '09:00', 'capacity' => 20, 'free_trial_declared' => true,
    ]);
    $day->save();

    return $day;
}

/** @return list<BellMail> */
function efBells(string $email): array
{
    return Mail::sent(BellMail::class, fn (BellMail $m) => $m->hasTo($email))->values()->all();
}

function efSent($test, User $child): array
{
    $out = null;
    $test->actingAs($child->fresh())->get(route('passport'))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $out = $p->toArray()['props']['guardianPanel']['sent'] ?? [];
        });

    return $out;
}

// ---- Trial day attendance bells by email ----------------------------------------------------------------------------

it('emails the trial day attendance bells: present, absent and checked entries to an adult, the child\'s mark to the parent, never to an under-18', function () {
    Mail::fake();
    efMailOn();
    $day = efDay();
    $adult = efPlayer('Ama Boateng');
    $minor = efPlayer('Kofi Junior', 16);
    $parent = User::factory()->create(['role' => 'player', 'name' => 'Akosua Mensah', 'language' => 'fr']);
    Guardian::create(['guardian_user_id' => $parent->id, 'minor_user_id' => $minor->id, 'relationship' => 'parent', 'consent_at' => now()]);

    foreach (TrialDayAttendanceNotice::KINDS as $kind) {
        expect(BellEmails::kindOf(TrialDayAttendanceNotice::typeFor($kind)))->toBe('updates', $kind)
            ->and(BellEmails::forMinors(TrialDayAttendanceNotice::typeFor($kind)))->toBeFalse();
    }

    $adult->notify(new TrialDayAttendanceNotice('absent', $day));
    $minor->notify(new TrialDayAttendanceNotice('present', $day));
    $parent->notify(new TrialDayAttendanceNotice('ward_present', $day, $minor));
    app(BellEmails::class)->flush();

    $sent = efBells($adult->email);
    expect($sent)->toHaveCount(1)
        ->and($sent[0]->text)->toContain('FC Attendance')->toContain('absent')->toContain('Messages')
        ->and($sent[0]->link)->toBe(route('trial_days', ['event' => $day->id]));
    // The child keeps the bell, never the email; the parent gets it in their language, the child named.
    expect(efBells($minor->email))->toBe([])->and($minor->notifications()->count())->toBe(1);
    $toParent = efBells($parent->email);
    expect($toParent)->toHaveCount(1)->and($toParent[0]->locale)->toBe('fr')->and($toParent[0]->text)->toContain('Kofi Junior');
});

it('emails the mark when the club saves it on the page, after the response', function () {
    Mail::fake();
    efMailOn();
    $day = efDay();
    $staff = User::factory()->role('club')->create();
    $day->club->members()->attach($staff->id, ['member_role' => 'owner']);
    $player = efPlayer('Ama Boateng');
    $registration = TrialDayRegistration::forceCreate(['trial_day_id' => $day->id, 'user_id' => $player->id, 'status' => 'registered']);
    $this->travel(2)->days(); // attendance opens the day after the event

    $this->actingAs($staff)->from(route('trial_days'))->patch(route('trial_days.attendance', $registration), ['attendance' => 'present'])
        ->assertSessionHasNoErrors();
    $sent = efBells($player->email);
    expect($sent)->toHaveCount(1)->and($sent[0]->text)->toContain('present');
});

// ---- The old address is told ------------------------------------------------------------------------------------------

it('tells the old address when the email address changes: masked new address, date, in the account\'s language, after the response', function () {
    Mail::fake();
    efMailOn();
    $user = User::factory()->create(['role' => 'player', 'name' => 'Awa Diallo', 'email' => 'awa.old@example.org', 'language' => 'fr']);

    $this->actingAs($user)->patch(route('profile.update'), ['name' => 'Awa Diallo', 'email' => 'jean.dupont@gmail.com'])
        ->assertSessionHasNoErrors();

    Mail::assertSent(EmailChangedMail::class, 1);
    $mail = Mail::sent(EmailChangedMail::class)->first();
    expect($mail->hasTo('awa.old@example.org'))->toBeTrue()->and($mail->hasTo('jean.dupont@gmail.com'))->toBeFalse()
        ->and($mail->locale)->toBe('fr')
        ->and($mail->masked)->toBe('j***@g***.com')
        ->and($mail->date)->toBe(now()->locale('fr')->isoFormat('LL'))
        ->and($mail->contact)->toBe(route('protect'))
        ->and($mail->password)->toBe(route('password.edit'));
    $html = $mail->render();
    expect($html)->toContain('j***@g***.com')->not->toContain('jean.dupont')->not->toContain('gmail.com')
        ->and($mail->envelope()->subject)->toBe(__('mails.email_changed.subject', [], 'fr'));
    $log = AuditLog::where('action', 'email_change.notice_sent')->sole();
    expect(json_encode($log->toArray()))->not->toContain('jean.dupont')->not->toContain('awa.old');
    // The new address gets its own email check link (Q21), as before.
    expect(EmailCheck::pendingFor($user->fresh()))->not->toBeNull();
});

it('masks every kind of address without showing it', function () {
    expect(OldAddressNotice::mask('a@b.co'))->toBe('a***@b***.co')
        ->and(OldAddressNotice::mask('marie.curie@mail.example.co.uk'))->toBe('m***@m***.uk')
        ->and(OldAddressNotice::mask('ölçü@örnek.tr'))->toBe('ö***@ö***.tr')
        ->and(OldAddressNotice::mask('no-at-sign'))->toBe('***');
});

it('tells nobody while email is not set up, on a name change only, or when the old address was still to confirm', function () {
    Mail::fake();
    $user = User::factory()->create(['role' => 'player', 'name' => 'Awa Diallo', 'email' => 'awa.old@example.org']);
    $this->actingAs($user)->patch(route('profile.update'), ['name' => 'Awa Diallo', 'email' => 'awa.new@example.org'])->assertSessionHasNoErrors();
    Mail::assertNotSent(EmailChangedMail::class);

    efMailOn();
    $this->actingAs($user->fresh())->patch(route('profile.update'), ['name' => 'Awa D.', 'email' => 'awa.new@example.org'])->assertSessionHasNoErrors();
    Mail::assertNotSent(EmailChangedMail::class);

    // A new account's address still to confirm may be someone else's: no email to it.
    $new = User::factory()->create(['role' => 'player', 'email' => 'typo@example.org']);
    EmailCheck::forceCreate(['user_id' => $new->id, 'email' => 'typo@example.org']);
    $this->actingAs($new)->patch(route('profile.update'), ['name' => 'Typo Fixed', 'email' => 'right@example.org'])->assertSessionHasNoErrors();
    Mail::assertNotSent(EmailChangedMail::class);
});

it('logs a failed old-address email without any address, and the change is saved', function () {
    efMailOn();
    MailSetting::query()->update(['host' => '127.0.0.1', 'port' => 1, 'encryption' => 'none']);
    $user = User::factory()->create(['role' => 'player', 'name' => 'Awa Diallo', 'email' => 'awa.old@example.org']);
    $this->actingAs($user)->patch(route('profile.update'), ['name' => 'Awa Diallo', 'email' => 'awa.new@example.org'])
        ->assertSessionHasNoErrors();
    expect($user->fresh()->email)->toBe('awa.new@example.org');
    $log = AuditLog::where('action', 'email_change.notice_failed')->sole();
    expect($log->meta['error'] ?? null)->toBe('transport')
        ->and(json_encode($log->toArray()))->not->toContain('awa.old')->not->toContain('awa.new');
});

// ---- Guardian requests made before email was set up ------------------------------------------------------------------

it('lets the child send the email of a request made before email was set up, once, then shows the day it was sent', function () {
    Mail::fake();
    $child = efPlayer('Kofi Mensah', 15, 'fr');
    $this->actingAs($child)->post(route('guardian.invite'), ['email' => 'akosua@example.org'])->assertSessionHasNoErrors();
    $invitation = GuardianInvitation::sole();
    Mail::assertNotSent(GuardianInvitationMail::class);

    // Email not set up: no button, and the server refuses.
    expect(efSent($this, $child)[0])->toMatchArray(['emailed_at' => null, 'email_failed' => false, 'can_email' => false]);
    $this->actingAs($child)->post(route('guardian.send_email', $invitation))->assertSessionHasErrors(['guardian' => 'guardian.errors.email_off']);

    efMailOn();
    expect(efSent($this, $child)[0])->toMatchArray(['emailed_at' => null, 'can_email' => true]);
    // Only the child who asked.
    $other = efPlayer('Other Child', 15);
    $this->actingAs($other)->post(route('guardian.send_email', $invitation))->assertNotFound();
    $this->actingAs(User::factory()->create(['role' => 'player', 'email' => 'akosua@example.org']))
        ->post(route('guardian.send_email', $invitation))->assertNotFound();

    $this->actingAs($child)->post(route('guardian.send_email', $invitation))->assertSessionHasNoErrors();
    Mail::assertSent(GuardianInvitationMail::class, fn (GuardianInvitationMail $m) => $m->hasTo('akosua@example.org'));
    expect($invitation->fresh()->needsEmailLink())->toBeTrue() // now an emailed request: only the link's account accepts
        ->and(efSent($this, $child)[0])->toMatchArray(['emailed_at' => today()->toDateString(), 'email_failed' => false, 'can_email' => false])
        ->and(AuditLog::where('action', 'guardian.invitation_emailed')->count())->toBe(1);

    // Once sent: not again (a new email would only replace the link).
    $this->actingAs($child)->post(route('guardian.send_email', $invitation))->assertSessionHasErrors(['guardian' => 'guardian.errors.already_emailed']);
    Mail::assertSent(GuardianInvitationMail::class, 1);
});

it('offers "Send the email now" again when the email failed, and never for a declined request or a child now 18', function () {
    efMailOn();
    MailSetting::query()->update(['host' => '127.0.0.1', 'port' => 1, 'encryption' => 'none']);
    $child = efPlayer('Kofi Mensah', 15);
    $this->actingAs($child)->post(route('guardian.invite'), ['email' => 'akosua@example.org'])->assertSessionHasNoErrors();
    $invitation = GuardianInvitation::sole();
    expect(efSent($this, $child)[0])->toMatchArray(['emailed_at' => null, 'email_failed' => true, 'can_email' => true]);
    $this->actingAs($child)->post(route('guardian.send_email', $invitation))->assertSessionHasErrors(['guardian' => 'guardian.errors.email_failed']);

    $invitation->forceFill(['declined_at' => now()])->save();
    expect(efSent($this, $child)[0]['can_email'])->toBeFalse();
    $this->actingAs($child)->post(route('guardian.send_email', $invitation))->assertSessionHasErrors(['guardian' => 'guardian.errors.declined']);

    $invitation->forceFill(['declined_at' => null])->save();
    $child->playerProfile->forceFill(['date_of_birth' => now()->subYears(18)->subDay()->toDateString()])->saveQuietly();
    expect($invitation->fresh()->emailNowBlockReason($child->fresh()))->toBe('adult');
});

it('B304: "Send the email now", a failed email and the opened link keep the day the request was sent', function () {
    $child = efPlayer('Kofi Mensah', 15);
    $this->travelTo(now()->subDays(13));
    $this->actingAs($child)->post(route('guardian.invite'), ['email' => 'akosua@example.org'])->assertSessionHasNoErrors();
    $this->travelBack();
    $asked = today()->subDays(13)->toDateString();
    $invitation = GuardianInvitation::sole();

    // A failed email (no mail server answers): the day stays.
    efMailOn();
    MailSetting::query()->update(['host' => '127.0.0.1', 'port' => 1, 'encryption' => 'none']);
    $this->actingAs($child)->post(route('guardian.send_email', $invitation))->assertSessionHasErrors(['guardian' => 'guardian.errors.email_failed']);
    expect($invitation->fresh()->updated_at->toDateString())->toBe($asked);

    Mail::fake();
    $this->actingAs($child)->post(route('guardian.send_email', $invitation))->assertSessionHasNoErrors();
    expect(efSent($this, $child)[0])->toMatchArray(['sent_at' => $asked, 'emailed_at' => today()->toDateString()])
        ->and($invitation->fresh()->updated_at->toDateString())->toBe($asked);

    // The invited account opens the emailed link: still the day it was asked.
    $parent = User::factory()->create(['role' => 'player', 'email' => 'akosua@example.org']);
    $link = Mail::sent(GuardianInvitationMail::class)->sole()->link;
    $this->actingAs($parent)->get($link);
    expect($invitation->fresh()->email_confirmed_by)->toBe($parent->id)
        ->and($invitation->fresh()->updated_at->toDateString())->toBe($asked);
});

it('limits "Send the email now" to 3 a minute per account', function () {
    $child = efPlayer('Kofi Mensah', 15);
    $this->actingAs($child)->post(route('guardian.invite'), ['email' => 'akosua@example.org']);
    $invitation = GuardianInvitation::sole();
    foreach (range(1, 3) as $i) {
        $this->actingAs($child)->post(route('guardian.send_email', $invitation))->assertSessionHasErrors(['guardian' => 'guardian.errors.email_off']);
    }
    $this->actingAs($child)->post(route('guardian.send_email', $invitation))->assertTooManyRequests();
});
