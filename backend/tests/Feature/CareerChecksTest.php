<?php

use App\Models\AdminDecision;
use App\Models\AuditLog;
use App\Models\CareerConfirmation;
use App\Models\CareerEntry;
use App\Models\Club;
use App\Models\Guardian;
use App\Models\PlayerProfile;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Notifications\DatabaseNotification;
use Inertia\Testing\AssertableInertia as Assert;

// Administration part 3c (decisions.md 2026-12-28): career entry checks. Members of a verified club confirm or reject the
// entries players asked to be checked that name their club (Career confirmations on My career); the Contactfoot team
// marks entries "Checked at a trial day" (Administration › Career checks). Any change by the player makes the entry
// "Declared" again; a club that loses its verification stops counting; rejections are seen by the player only.

function kcProps($test, User $user, string $route = 'career', array $query = [], string $component = 'career/index'): array
{
    $out = null;
    $test->actingAs($user)->get(route($route, $query))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out, $component) {
            $p->component($component);
            $out = $p->toArray()['props'];
        });

    return $out;
}

function kcStaff(Club $club): User
{
    $staff = User::factory()->create(['role' => 'club']);
    $club->members()->attach($staff->id, ['member_role' => 'owner']);

    return $staff->fresh();
}

/** A player ($age; null = no date of birth) with a requested 2025 season naming $club (unless $requested is false). */
function kcEntry(string $club, ?int $age = 22, bool $requested = true, string $type = 'season', string $name = 'Ama Boateng'): CareerEntry
{
    $profile = $age === null
        ? PlayerProfile::factory()->create(['name' => $name, 'date_of_birth' => null, 'position' => 'striker'])
        : PlayerProfile::factory()->aged($age)->create(['name' => $name, 'position' => 'striker']);
    $entry = CareerEntry::factory()->create(['player_profile_id' => $profile->id, 'year' => 2025, 'season' => '2025/26',
        'type' => $type, 'club_name' => $club, 'matches' => 20, 'goals' => 5, 'assists' => 3, 'title' => null]);
    if ($requested) {
        $entry->requestVerification();
    }

    return $entry->fresh();
}

function kcRow(array $props, CareerEntry $entry): ?array
{
    return collect($props['club']['rows'] ?? [])->firstWhere('id', $entry->id);
}

function kcDecide($test, User $staff, CareerEntry $entry, string $decision = 'confirm', ?string $version = null)
{
    return $test->actingAs($staff)->from(route('career'))->post(route('career.confirm', $entry->id),
        ['decision' => $decision, 'version' => $version ?? $entry->fresh()->factsVersion()]);
}

function kcAdminDecide($test, User $admin, CareerEntry $entry, string $decision, ?string $reason = 'Seen at the Dakar trial day.', ?string $version = null)
{
    if ($version === null) {
        $props = kcProps($test, $admin, 'admin.career_checks', ['q' => $entry->playerProfile->name], 'admin/career-checks');
        $version = collect($props['results']['players'])->flatMap(fn ($p) => $p['entries'])->firstWhere('id', $entry->id)['version'] ?? 'x';
    }

    return $test->actingAs($admin)->from(route('admin.career_checks'))->post(route('admin.career_checks.decide', $entry->id),
        array_filter(['decision' => $decision, 'version' => $version, 'reason' => $reason], fn ($v) => $v !== null));
}

it('lists, for a verified club, the requested entries naming it (any spelling), waiting first, with what clubs may see', function () {
    $club = Club::factory()->verified()->create(['name' => 'Bodø/Glimt']);
    $staff = kcStaff($club);
    $named = kcEntry('Bodo Glimt');
    $notAsked = kcEntry('Bodø/Glimt', requested: false, name: 'Not Asked');
    $other = kcEntry('Another FC', name: 'Other Club');
    $callUp = kcEntry('Bodø/Glimt', type: 'national_call_up', name: 'Call Up');

    $props = kcProps($this, $staff);
    expect($props['mode'])->toBe('club')
        ->and($props['club']['waiting'])->toBe(1)
        ->and($props['club']['total'])->toBe(1)
        ->and(kcRow($props, $notAsked))->toBeNull()
        ->and(kcRow($props, $other))->toBeNull()
        ->and(kcRow($props, $callUp))->toBeNull();
    $row = kcRow($props, $named);
    expect($row)->toMatchArray(['player' => 'Ama Boateng', 'age' => 22, 'state' => 'waiting', 'club_name' => 'Bodo Glimt', 'matches' => 20])
        ->and($row)->not->toHaveKeys(['email', 'date_of_birth', 'user_id']);
});

it('shows a minor only while their guardian link counts, never a player without a date of birth or suspended', function () {
    $club = Club::factory()->verified()->create(['name' => 'Académie Lumière']);
    $staff = kcStaff($club);
    $minor = kcEntry('Academie Lumiere', age: 15, type: 'academy', name: 'Young One');
    $noBirth = kcEntry('Académie Lumière', age: null, name: 'No Birth');
    $suspended = kcEntry('Académie Lumière', name: 'Suspended One');
    $suspended->playerProfile->user->forceFill(['status' => 'suspended'])->save();

    $props = kcProps($this, $staff);
    expect(kcRow($props, $minor))->toBeNull()->and(kcRow($props, $noBirth))->toBeNull()->and(kcRow($props, $suspended))->toBeNull();
    kcDecide($this, $staff, $minor)->assertSessionHasErrors(['decision' => 'career.errors.check_changed']);

    $parent = User::factory()->create(['role' => 'player']);
    Guardian::create(['guardian_user_id' => $parent->id, 'minor_user_id' => $minor->playerProfile->user_id, 'relationship' => 'parent', 'consent_at' => now()]);
    expect(kcRow(kcProps($this, $staff), $minor))->toMatchArray(['minor' => true, 'age' => 15, 'state' => 'waiting']);

    // The players see why no club answers yet.
    $checks = fn (CareerEntry $e) => collect(kcProps($this, $e->playerProfile->user)['entries'])->firstWhere('id', $e->id)['check'];
    expect($checks($noBirth)['state'])->toBe('no_birth_date')
        ->and($checks($minor)['state'])->toBe('waiting')
        ->and($checks(kcEntry('Académie Lumière', age: 16, name: 'No Link'))['state'])->toBe('minor');
});

it('confirms the version shown, audits it, and makes the level "Confirmed by the club"; a rejection only the player sees', function () {
    $club = Club::factory()->verified()->create(['name' => 'FC Sahel']);
    $staff = kcStaff($club);
    $entry = kcEntry('FC Sahel');

    kcDecide($this, $staff, $entry)->assertSessionHasNoErrors();
    expect($entry->fresh()->verification_level)->toBe('club_confirmed')
        ->and(AuditLog::where('action', 'career.confirmed')->where('actor_id', $staff->id)->exists())->toBeTrue()
        ->and(kcRow(kcProps($this, $staff), $entry))->toMatchArray(['state' => 'confirmed'])
        ->and(collect(kcProps($this, $entry->playerProfile->user)['entries'])->first()['check'])
        ->toMatchArray(['state' => 'club_confirmed', 'club' => 'FC Sahel']);

    // The answer can be changed: a rejection makes the entry "Declared" for everyone; the player sees the club's answer.
    kcDecide($this, $staff, $entry, 'reject')->assertSessionHasNoErrors();
    expect($entry->fresh()->verification_level)->toBe('declared')
        ->and(AuditLog::where('action', 'career.rejected')->exists())->toBeTrue()
        ->and(collect(kcProps($this, $entry->playerProfile->user)['entries'])->first()['check']['state'])->toBe('club_rejected');
});

it('gives the same neutral answer for an old version, another club, an unknown id or a bad decision', function () {
    $club = Club::factory()->verified()->create(['name' => 'FC Sahel']);
    $staff = kcStaff($club);
    $entry = kcEntry('FC Sahel');
    $old = $entry->factsVersion();
    $entry->fill(['goals' => 9])->save();

    kcDecide($this, $staff, $entry, 'confirm', $old)->assertSessionHasErrors(['decision' => 'career.errors.check_changed']);
    $mine = kcEntry('FC Sahel', name: 'Second');
    $theirs = kcEntry('Other Club', name: 'Third');
    Club::factory()->verified()->create(['name' => 'Other Club']);
    kcDecide($this, $staff, $theirs)->assertSessionHasErrors(['decision' => 'career.errors.check_changed']);
    $this->actingAs($staff)->post(route('career.confirm', 999999), ['decision' => 'confirm', 'version' => 'abc'])
        ->assertSessionHasErrors(['decision' => 'career.errors.check_changed']);
    $this->actingAs($staff)->post(route('career.confirm', $mine->id), ['decision' => 'checked', 'version' => $mine->factsVersion()])
        ->assertSessionHasErrors(['decision' => 'career.errors.check_changed']);
    expect(CareerConfirmation::count())->toBe(0);
});

it('refuses members of unverified clubs and other roles, and explains the page to an unverified club', function () {
    $pending = Club::factory()->create(['name' => 'FC Sahel']);
    $staff = kcStaff($pending);
    $entry = kcEntry('FC Sahel');

    expect(kcProps($this, $staff)['mode'])->toBe('club_unverified')->and(kcProps($this, $staff)['club'])->toBeNull();
    kcDecide($this, $staff, $entry)->assertForbidden();
    kcDecide($this, User::factory()->create(['role' => 'agent']), $entry)->assertForbidden();
    kcDecide($this, $entry->playerProfile->user, $entry)->assertForbidden();
    $verified = Club::factory()->verified()->create(['name' => 'Other']);
    $suspended = kcStaff($verified);
    $suspended->forceFill(['status' => 'suspended'])->save();
    kcDecide($this, $suspended, $entry)->assertForbidden();
});

it('makes an entry the player changes "Declared" again: request, team check and club decision go', function () {
    $club = Club::factory()->verified()->create(['name' => 'FC Sahel']);
    $entry = kcEntry('FC Sahel');
    CareerConfirmation::decide($club, $entry, CareerConfirmation::CONFIRMED, kcStaff($club));
    $entry->refresh()->forceFill(['team_checked_at' => now()])->save();
    expect($entry->fresh()->verification_level)->toBe('club_confirmed');

    $this->actingAs($entry->playerProfile->user)->put(route('career.update', $entry), [
        'year' => 2025, 'end_year' => 2026, 'type' => 'season', 'club_name' => 'FC Sahel', 'matches' => 21, 'goals' => 5, 'assists' => 3,
    ])->assertSessionHasNoErrors();

    $entry->refresh();
    expect($entry->verification_level)->toBe('declared')
        ->and($entry->verification_requested_at)->toBeNull()
        ->and($entry->team_checked_at)->toBeNull()
        ->and(CareerConfirmation::count())->toBe(0);

    // Saving the same facts again changes nothing (no reset).
    CareerConfirmation::decide($club, $entry->fresh(), CareerConfirmation::CONFIRMED, null);
    $this->actingAs($entry->playerProfile->user)->put(route('career.update', $entry), [
        'year' => 2025, 'end_year' => 2026, 'type' => 'season', 'club_name' => 'FC Sahel', 'matches' => 21, 'goals' => 5, 'assists' => 3,
    ])->assertSessionHasNoErrors();
    expect($entry->fresh()->verification_level)->toBe('club_confirmed');
});

it('stops counting a confirmation while the club is not verified or shares its name with another verified club', function () {
    $admin = User::factory()->admin()->create();
    $club = Club::factory()->verified()->create(['name' => 'FC Sahel']);
    $entry = kcEntry('FC Sahel');
    CareerConfirmation::decide($club, $entry, CareerConfirmation::CONFIRMED, null);
    expect($entry->fresh()->verification_level)->toBe('club_confirmed');

    $club->unverify($admin);
    expect($entry->fresh()->verification_level)->toBe('declared');
    $club->verify($admin);
    expect($entry->fresh()->verification_level)->toBe('club_confirmed');

    $twin = Club::factory()->verified()->create(['name' => 'FC SAHÉL']);
    expect($entry->fresh()->verification_level)->toBe('declared')
        ->and(collect(kcProps($this, $entry->playerProfile->user)['entries'])->first()['check']['state'])->toBe('ambiguous');
    $twin->delete();
    expect($entry->fresh()->verification_level)->toBe('club_confirmed');

    $entry->forceFill(['team_checked_at' => now()])->save();
    $club->delete();
    expect($entry->fresh()->verification_level)->toBe('trial_day');
});

it('lets an active admin mark an entry checked at a trial day and back, with a reason, a bell and the audit', function () {
    $admin = User::factory()->admin()->create(['name' => 'Team Admin']);
    $entry = kcEntry('ASC Not On Site');
    $player = $entry->playerProfile->user;

    $props = kcProps($this, $admin, 'admin.career_checks', ['q' => 'ama bo'], 'admin/career-checks');
    $card = $props['results']['players'][0];
    expect($card)->toMatchArray(['name' => 'Ama Boateng', 'email' => $player->email])
        ->and($card['entries'][0])->toMatchArray(['level' => 'declared', 'club' => null])
        ->and($card)->not->toHaveKey('date_of_birth');
    expect(collect(kcProps($this, $player)['entries'])->first()['check']['state'])->toBe('no_club');

    kcAdminDecide($this, $admin, $entry, 'trial_day', 'ok')->assertSessionHasErrors(['reason' => 'admin.errors.reason']);
    kcAdminDecide($this, $admin, $entry, 'trial_day')->assertSessionHasNoErrors();
    $entry->refresh();
    expect($entry->verification_level)->toBe('trial_day')->and($entry->team_checked_at)->not->toBeNull()
        ->and(AuditLog::where('action', 'career.trial_day_checked')->where('actor_id', $admin->id)->exists())->toBeTrue()
        ->and(AdminDecision::where('kind', 'career_check')->where('user_id', $player->id)->value('reason'))->toBe('Seen at the Dakar trial day.')
        ->and(DatabaseNotification::where('notifiable_id', $player->id)->where('type', 'notifications.admin_career_checked')->exists())->toBeTrue();

    // A second decision from the same (now old) page: nothing changes.
    kcAdminDecide($this, $admin, $entry, 'trial_day', 'Again', 'stale')->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    kcAdminDecide($this, $admin, $entry, 'declared', 'Wrong player at the trial day.')->assertSessionHasNoErrors();
    expect($entry->fresh()->verification_level)->toBe('declared')
        ->and(AuditLog::where('action', 'career.trial_day_removed')->exists())->toBeTrue();

    // Requested-only list, other roles, suspended admins.
    expect(collect(kcProps($this, $admin, 'admin.career_checks', ['requested' => 1], 'admin/career-checks')['results']['players'])->pluck('name')->all())
        ->toContain('Ama Boateng');
    $this->actingAs(User::factory()->create(['role' => 'club']))->get(route('admin.career_checks'))->assertForbidden();
    $this->actingAs(User::factory()->create(['role' => 'club']))->post(route('admin.career_checks.decide', $entry->id), ['decision' => 'trial_day', 'version' => 'x', 'reason' => 'abc'])->assertForbidden();
    $off = User::factory()->admin()->create(['status' => 'suspended']);
    $this->actingAs($off)->get(route('admin.career_checks'))->assertForbidden();
});

it('keeps "Confirmed by the club" above the team check, and the team check when the club stops counting', function () {
    $admin = User::factory()->admin()->create();
    $club = Club::factory()->verified()->create(['name' => 'FC Sahel']);
    $entry = kcEntry('FC Sahel');
    kcAdminDecide($this, $admin, $entry, 'trial_day')->assertSessionHasNoErrors();
    kcDecide($this, kcStaff($club), $entry)->assertSessionHasNoErrors();
    expect($entry->fresh()->verification_level)->toBe('club_confirmed');
    $club->unverify($admin);
    expect($entry->fresh()->verification_level)->toBe('trial_day');
});

it('puts the decisions in "copy my data" without who decided, and erases them with the player', function () {
    $club = Club::factory()->verified()->create(['name' => 'FC Sahel']);
    $staff = kcStaff($club);
    $entry = kcEntry('FC Sahel');
    kcDecide($this, $staff, $entry)->assertSessionHasNoErrors();
    $player = $entry->playerProfile->user;

    $mine = $this->actingAs($player)->get(route('account.export'))->assertOk()->json();
    expect($mine['career_confirmations'][0])->toMatchArray(['career_entry_id' => $entry->id, 'club' => 'FC Sahel', 'status' => 'confirmed'])
        ->and($mine['career_confirmations'][0])->not->toHaveKey('decided_by');
    $theirs = $this->actingAs($staff)->get(route('account.export'))->assertOk()->json();
    expect($theirs['career_decisions_made'][0])->toMatchArray(['club' => 'FC Sahel', 'status' => 'confirmed'])
        ->and($theirs['career_decisions_made'][0])->not->toHaveKey('career_entry_id');

    $staff->delete();
    expect(CareerConfirmation::first()->decided_by)->toBeNull();
    $player->delete();
    expect(CareerConfirmation::count())->toBe(0);
});

it('lets the player ask for a check on a team-checked entry, never twice or on a club-confirmed one', function () {
    $entry = kcEntry('FC Sahel', requested: false);
    $entry->forceFill(['team_checked_at' => now()])->save();
    $entry->refreshVerificationLevel();
    $this->actingAs($entry->playerProfile->user)->post(route('career.check', $entry))->assertSessionHasNoErrors();
    expect($entry->fresh()->verification_requested_at)->not->toBeNull();

    $confirmed = kcEntry('FC Other', requested: false, name: 'Other');
    $confirmed->setVerificationLevel('club_confirmed');
    $this->actingAs($confirmed->playerProfile->user)->post(route('career.check', $confirmed));
    expect($confirmed->fresh()->verification_requested_at)->toBeNull();
});

it('cleans the club name and details players type (they are shown to clubs and the team)', function () {
    $profile = PlayerProfile::factory()->aged(20)->create();
    $this->actingAs($profile->user)->post(route('career.store'), [
        'year' => 2025, 'type' => 'season', 'club_name' => "FC\u{202E} Sahel\u{200B}", 'details' => "Captain\u{2066}  U19",
    ])->assertSessionHasNoErrors();
    expect(CareerEntry::where('player_profile_id', $profile->id)->first())->toMatchArray(['club_name' => 'FC Sahel', 'title' => 'Captain U19']);
    $this->actingAs($profile->user)->post(route('career.store'), ['year' => 2025, 'type' => 'season', 'club_name' => "\u{200B}\u{202E}"])
        ->assertSessionHasErrors(['club_name' => 'career.errors.required']);
});

it('seeds the demo checks once: confirmed seasons, Jean waiting for club@, Kofi (not Ibrahima) for academy@', function () {
    $this->seed(DemoSeeder::class);
    $this->seed(DemoSeeder::class);
    expect(AuditLog::where('action', DemoSeeder::CAREER_CHECKS_SEEDED_ACTION)->count())->toBe(1)
        ->and(CareerConfirmation::where('status', 'confirmed')->count())->toBe(4)
        ->and(CareerEntry::where('verification_level', 'club_confirmed')->count())->toBe(4);

    $club = kcProps($this, User::where('email', 'club@example.com')->first())['club'];
    expect(collect($club['rows'])->pluck('player')->all())->toContain('Jean Mukendi')->and($club['waiting'])->toBeGreaterThanOrEqual(1);
    $academy = collect(kcProps($this, User::where('email', 'academy@example.com')->first())['club']['rows'])->pluck('player')->all();
    expect($academy)->toContain('Kofi Mensah')->not->toContain('Ibrahima Sow');

    $yaya = collect(kcProps($this, User::where('email', 'test@example.com')->first())['entries']);
    expect($yaya->where('level', 'club_confirmed')->count())->toBe(0)
        ->and($yaya->firstWhere('check.state', 'no_club'))->not->toBeNull();
});
