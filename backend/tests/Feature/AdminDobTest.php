<?php

use App\Models\AdminDecision;
use App\Models\AuditLog;
use App\Models\CoachProfile;
use App\Models\Guardian;
use App\Models\GuardianInvitation;
use App\Models\Media;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Models\ValueSetting;
use Illuminate\Auth\Access\AuthorizationException;
use Inertia\Testing\AssertableInertia as Assert;

// B33 follow-up (decisions.md 2026-12-29): Administration › Accounts, the team corrects the date of birth of a player's or
// coach's passport with a reason. Admins only; through User::correctDateOfBirthBy (audit_log without the dates, the dates
// in admin_decisions.details), a bell to the member; the passport's under-18 rules apply both ways.

function dobAdmin(): User
{
    return User::factory()->admin()->create(['name' => 'Team Admin']);
}

function dobPost($test, User $admin, User $member, string $date, ?string $shown = null, string $reason = 'ID card checked')
{
    $shown ??= $member->passportWithDateOfBirth()?->date_of_birth?->toDateString() ?? '2000-01-01';

    return $test->actingAs($admin)->post(route('admin.accounts.dob', $member->id), [
        'shown' => $shown, 'date_of_birth' => $date, 'reason' => $reason,
    ]);
}

function dobYearsAgo(int $years, int $days = 1): string
{
    return today()->subYears($years)->subDays($days)->toDateString();
}

it('lets only active admins correct a date of birth (route and model method)', function () {
    $player = PlayerProfile::factory()->aged(21)->create();
    $member = $player->user;
    $before = $player->date_of_birth->toDateString();

    $this->post(route('admin.accounts.dob', $member->id), ['shown' => $before, 'date_of_birth' => dobYearsAgo(25), 'reason' => 'Checked'])
        ->assertRedirect(route('login'));
    foreach ([User::factory()->create(['role' => 'player']), User::factory()->club()->create(), User::factory()->admin()->suspended()->create()] as $other) {
        dobPost($this, $other, $member, dobYearsAgo(25))->assertForbidden();
    }
    expect($player->fresh()->date_of_birth->toDateString())->toBe($before);

    $decision = AdminDecision::record(dobAdmin(), AdminDecision::DATE_OF_BIRTH, AdminDecision::CORRECTED, null, $member, 'x');
    expect(fn () => $member->correctDateOfBirthBy(User::factory()->create(['role' => 'player']), today()->subYears(25), $decision))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $member->correctDateOfBirthBy(User::factory()->admin()->suspended()->create(), today()->subYears(25), $decision))
        ->toThrow(AuthorizationException::class)
        ->and(AuditLog::where('action', 'user.dob_corrected')->count())->toBe(0);
});

it('makes an adult under 18 with the minor rules, audit, decision and bell', function () {
    $player = PlayerProfile::factory()->aged(21)->create(['in_talent_search' => true]);
    $member = $player->user;
    $from = $player->date_of_birth->toDateString();
    $player->shareCard();
    $public = Media::factory()->create(['user_id' => $member->id, 'kind' => 'video', 'visibility' => 'public']);
    ValueSetting::create(['user_id' => $member->id, 'contract_months' => 12, 'contract_set_on' => today(), 'contract_visible_to_clubs' => true]);
    $parent = User::factory()->create(['role' => 'player']);
    Guardian::create(['guardian_user_id' => $parent->id, 'minor_user_id' => $member->id, 'relationship' => 'parent', 'consent_at' => now()]);
    expect($member->hasLinkedGuardian())->toBeFalse();

    $admin = dobAdmin();
    $new = dobYearsAgo(16);
    dobPost($this, $admin, $member, $new, reason: "Passport shows 16\u{202E}")->assertSessionHasNoErrors()->assertRedirect();

    $player->refresh();
    $member = $member->fresh();
    expect($player->date_of_birth->toDateString())->toBe($new)
        ->and($member->isMinor())->toBeTrue()
        // The passport's own rules for a date saved under 18.
        ->and($player->card_token)->toBeNull()
        ->and($public->fresh()->visibility)->toBe('verified_clubs')
        ->and(ValueSetting::where('user_id', $member->id)->value('contract_visible_to_clubs'))->toBeFalse()
        // Read-time rules: the guardian link counts now; the talent search needs it.
        ->and($member->hasLinkedGuardian())->toBeTrue()
        ->and(PlayerProfile::inTalentSearch()->whereKey($player->id)->exists())->toBeTrue();

    $decision = AdminDecision::where('kind', 'date_of_birth')->sole();
    expect($decision->decision)->toBe('corrected')
        ->and($decision->user_id)->toBe($member->id)
        ->and($decision->decided_by)->toBe($admin->id)
        ->and($decision->reason)->toBe('Passport shows 16')
        ->and($decision->details)->toBe(['from' => $from, 'to' => $new]);
    $audit = AuditLog::where('action', 'user.dob_corrected')->sole();
    expect($audit->actor_id)->toBe($admin->id)
        ->and($audit->target_id)->toBe($member->id)
        ->and($audit->meta)->toBe(['decision' => $decision->id, 'was_minor' => false, 'is_minor' => true])
        ->and(json_encode($audit->meta))->not->toContain($new)->not->toContain($from);

    $bell = $member->notifications()->sole();
    expect($bell->data['key'])->toBe('notifications.admin_dob_corrected_minor')
        ->and($bell->data['params'])->toBe(['date' => $new, 'reason' => 'Passport shows 16'])
        ->and($bell->data['admin_page'])->toBe('passport');
});

it('makes a minor an adult: the minor rules stop as on an 18th birthday, nothing becomes public by itself', function () {
    $player = PlayerProfile::factory()->minor(16)->create();
    $member = $player->user;
    $media = Media::factory()->verifiedClubsOnly()->create(['user_id' => $member->id, 'kind' => 'video']);
    $parent = User::factory()->create(['role' => 'player']);
    $link = Guardian::create(['guardian_user_id' => $parent->id, 'minor_user_id' => $member->id, 'relationship' => 'parent', 'consent_at' => now()]);
    expect($link->counts())->toBeTrue();

    $new = dobYearsAgo(20);
    dobPost($this, dobAdmin(), $member, $new)->assertSessionHasNoErrors();

    $member = $member->fresh();
    expect($member->isMinor())->toBeFalse()
        ->and($link->counts())->toBeFalse()
        ->and($media->fresh()->visibility)->toBe('verified_clubs')
        ->and($player->fresh()->card_token)->toBeNull()
        ->and(AuditLog::where('action', 'user.dob_corrected')->sole()->meta)->toMatchArray(['was_minor' => true, 'is_minor' => false])
        ->and($member->notifications()->sole()->data['key'])->toBe('notifications.admin_dob_corrected');

    // B33: the member can now change it again on My passport (no "minor_locked") and share a card.
    $this->actingAs($member)->put(route('passport.update'), ['name' => $player->name, 'date_of_birth' => dobYearsAgo(22)])
        ->assertSessionHasNoErrors()->assertRedirect();
    expect($player->fresh()->date_of_birth->toDateString())->toBe(dobYearsAgo(22))
        ->and($player->fresh()->canShareCard())->toBeTrue();
});

it('takes an under-18 coach out of Network › Coaches', function () {
    $coach = CoachProfile::factory()->create(['date_of_birth' => dobYearsAgo(30), 'listed' => true]);
    expect(CoachProfile::inDirectory()->whereKey($coach->id)->exists())->toBeTrue();

    dobPost($this, dobAdmin(), $coach->user, dobYearsAgo(17))->assertSessionHasNoErrors();

    expect($coach->fresh()->listed)->toBeFalse()
        ->and($coach->user->fresh()->isMinor())->toBeTrue()
        ->and(CoachProfile::inDirectory()->whereKey($coach->id)->exists())->toBeFalse();
});

it('refuses future dates, dates under the minimum age, the same date, a stale page and a short reason', function () {
    $player = PlayerProfile::factory()->aged(21)->create();
    $member = $player->user;
    $from = $player->date_of_birth->toDateString();
    $admin = dobAdmin();

    $cases = [
        [today()->addDay()->toDateString(), null, 'ID card', ['date_of_birth' => 'admin.errors.dob_future']],
        [today()->toDateString(), null, 'ID card', ['date_of_birth' => 'admin.errors.dob_too_young']],
        [today()->subYears(8)->addDay()->toDateString(), null, 'ID card', ['date_of_birth' => 'admin.errors.dob_too_young']],
        [today()->subYears(80)->toDateString(), null, 'ID card', ['date_of_birth' => 'admin.errors.dob_too_old']],
        [$from, null, 'ID card', ['date_of_birth' => 'admin.errors.dob_same']],
        ['2010-02-30', null, 'ID card', ['date_of_birth' => 'admin.errors.dob_invalid']],
        ['16/03/2008', null, 'ID card', ['date_of_birth' => 'admin.errors.dob_invalid']],
        [dobYearsAgo(25), '1999-01-01', 'ID card', ['date_of_birth' => 'admin.errors.changed']],
        [dobYearsAgo(25), null, ' a ', ['reason' => 'admin.errors.reason']],
        [dobYearsAgo(25), null, str_repeat('x', 301), ['reason' => 'admin.errors.reason']],
    ];
    foreach ($cases as [$date, $shown, $reason, $error]) {
        dobPost($this, $admin, $member, $date, $shown, $reason)->assertSessionHasErrors($error);
    }
    expect($player->fresh()->date_of_birth->toDateString())->toBe($from)
        ->and(AdminDecision::count())->toBe(0)
        ->and(AuditLog::count())->toBe(0)
        ->and($member->notifications()->count())->toBe(0);

    // The youngest age allowed is accepted (exactly 8 today), like My passport.
    // (Another admin: this one used up the admin-dob limiter, 10 a minute.)
    dobPost($this, $admin, $member, dobYearsAgo(25))->assertTooManyRequests();
    dobPost($this, User::factory()->admin()->create(), $member, today()->subYears(8)->toDateString())->assertSessionHasNoErrors()->assertRedirect();
    expect($member->fresh()->age())->toBe(8);
});

it('refuses accounts without a passport date of birth, admin accounts and unknown accounts', function () {
    $admin = dobAdmin();
    $noDate = PlayerProfile::factory()->create(['date_of_birth' => null])->user;
    $club = User::factory()->club()->create();
    $otherAdmin = User::factory()->admin()->create();

    dobPost($this, $admin, $noDate, dobYearsAgo(20), '2000-01-01')->assertSessionHasErrors(['date_of_birth' => 'admin.errors.dob_none']);
    dobPost($this, $admin, $club, dobYearsAgo(20), '2000-01-01')->assertSessionHasErrors(['date_of_birth' => 'admin.errors.dob_none']);
    dobPost($this, $admin, $otherAdmin, dobYearsAgo(20), '2000-01-01')->assertSessionHasErrors(['date_of_birth' => 'admin.errors.admin_account']);
    dobPost($this, $admin, $admin, dobYearsAgo(20), '2000-01-01')->assertSessionHasErrors(['date_of_birth' => 'admin.errors.own_account']);
    $this->actingAs($admin)->post(route('admin.accounts.dob', 999999), ['shown' => '2000-01-01', 'date_of_birth' => dobYearsAgo(20), 'reason' => 'ID card'])
        ->assertNotFound();
    expect(AdminDecision::count())->toBe(0);
});

it('shows the date of birth and the latest correction on the Accounts tab, and in Copy my data', function () {
    $player = PlayerProfile::factory()->aged(21)->create(['name' => 'Kofi Mensah']);
    $player->user->forceFill(['name' => 'Kofi Mensah'])->save();
    User::factory()->club()->create(['name' => 'Kofi Club']);
    $admin = dobAdmin();
    $from = $player->date_of_birth->toDateString();
    $new = dobYearsAgo(19);
    dobPost($this, $admin, $player->user, $new, reason: 'Birth certificate')->assertSessionHasNoErrors();

    $this->actingAs($admin)->get(route('admin.accounts', ['q' => 'Kofi']))->assertOk()
        ->assertInertia(function (Assert $p) use ($from, $new) {
            $p->component('admin/accounts')->where('options.minAge', 8)->where('options.maxAge', 80);
            $accounts = collect($p->toArray()['props']['results']['accounts'])->keyBy('name');
            expect($accounts['Kofi Mensah']['dob'])->toBe(['date' => $new, 'age' => 19, 'minor' => false])
                ->and($accounts['Kofi Mensah']['dob_last'])->toMatchArray(['by' => 'Team Admin', 'reason' => 'Birth certificate', 'from' => $from, 'to' => $new])
                ->and($accounts['Kofi Club']['dob'])->toBeNull()
                ->and($accounts['Kofi Club']['dob_last'])->toBeNull();
        });

    $mine = $this->actingAs($player->user)->getJson(route('account.export'))->assertOk()->json('admin_decisions');
    expect($mine)->toHaveCount(1)
        ->and($mine[0])->toMatchArray(['about' => 'date_of_birth', 'decision' => 'corrected', 'reason' => 'Birth certificate', 'details' => ['from' => $from, 'to' => $new]]);
    $made = $this->actingAs($admin)->getJson(route('account.export'))->json('admin_decisions_made');
    expect($made[0])->toBe(['about' => 'date_of_birth', 'decision' => 'corrected', 'decided_at' => $made[0]['decided_at']]);

    // Erasing the member's account takes the dates with it; the audit row (no dates) stays.
    $player->user->delete();
    expect(AdminDecision::where('kind', 'date_of_birth')->count())->toBe(0)
        ->and(AuditLog::where('action', 'user.dob_corrected')->count())->toBe(1);
});

it('rings a neutral bell to each parent whose link stops counting when a correction makes the child 18 or over (2026-12-29)', function () {
    $player = PlayerProfile::factory()->minor(16)->create(['name' => 'Kofi Mensah']);
    $member = $player->user;
    $member->forceFill(['name' => 'Kofi Mensah'])->save();
    $parent = User::factory()->create(['role' => 'player']);
    $counting = Guardian::create(['guardian_user_id' => $parent->id, 'minor_user_id' => $member->id, 'relationship' => 'parent', 'consent_at' => now()]);
    // A link already on hold did not count: no bell for it.
    $heldParent = User::factory()->create(['role' => 'player']);
    Guardian::create(['guardian_user_id' => $heldParent->id, 'minor_user_id' => $member->id, 'relationship' => 'parent', 'consent_at' => now()])
        ->forceFill(['on_hold_at' => now()])->save();
    expect($counting->counts())->toBeTrue();

    dobPost($this, dobAdmin(), $member, dobYearsAgo(19), reason: 'Birth certificate 2007')->assertSessionHasNoErrors();

    expect($counting->fresh()->counts())->toBeFalse()
        ->and($counting->fresh()->stateReason())->toBe('adult')
        ->and($heldParent->notifications()->count())->toBe(0);
    $bell = $parent->notifications()->sole();
    expect($bell->type)->toBe('notifications.guardian_dob_corrected')
        ->and($bell->data)->toBe([
            'key' => 'notifications.guardian_dob_corrected',
            'params' => ['name' => 'Kofi Mensah'],
            'guardian' => true,
            'guardian_child_id' => $member->id,
            'guardian_user_id' => $parent->id,
        ]);
    // Neither the dates nor the team's reason.
    expect(json_encode($bell->data))->not->toContain('2007')->not->toContain(dobYearsAgo(19))->not->toContain('Birth certificate');

    // The bell opens My passport's parent panel; it goes with the child's account.
    $this->actingAs($parent)->get(route('notifications.index'))->assertOk()
        ->assertJsonPath('items.0.key', 'notifications.guardian_dob_corrected');
    $member->fresh()->delete();
    expect($parent->notifications()->where('type', 'notifications.guardian_dob_corrected')->count())->toBe(0);
});

it('rings no parent when the child stays under 18 or becomes under 18', function () {
    $player = PlayerProfile::factory()->minor(15)->create();
    $member = $player->user;
    $parent = User::factory()->create(['role' => 'player']);
    $link = Guardian::create(['guardian_user_id' => $parent->id, 'minor_user_id' => $member->id, 'relationship' => 'parent', 'consent_at' => now()]);

    dobPost($this, dobAdmin(), $member, dobYearsAgo(16))->assertSessionHasNoErrors();
    expect($link->counts())->toBeTrue()
        ->and($parent->notifications()->count())->toBe(0);
});

it('keeps waiting guardian requests as an 18th birthday does: nobody can accept them, the member can cancel them', function () {
    $player = PlayerProfile::factory()->minor(16)->create();
    $member = $player->user;
    $invitee = User::factory()->create(['role' => 'player', 'email' => 'parent@example.org']);
    $invitation = GuardianInvitation::invite($member, 'parent@example.org');
    expect($invitation->acceptBlockReason($invitee, true))->toBeNull();

    dobPost($this, dobAdmin(), $member, dobYearsAgo(18, 0))->assertSessionHasNoErrors();

    expect($member->fresh()->isMinor())->toBeFalse()
        ->and($invitation->fresh())->not->toBeNull()
        ->and($invitation->fresh()->acceptBlockReason($invitee, true))->toBe('child_unavailable');
    $this->actingAs($invitee)->post(route('guardian.accept', $invitation), ['confirm' => true])
        ->assertSessionHasErrors();
    expect(Guardian::count())->toBe(0);
    $this->actingAs($member->fresh())->delete(route('guardian.cancel', $invitation))->assertSessionHasNoErrors();
    expect(GuardianInvitation::count())->toBe(0);
});
