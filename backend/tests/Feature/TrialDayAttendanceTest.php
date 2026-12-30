<?php

use App\Models\AuditLog;
use App\Models\CareerEntry;
use App\Models\Club;
use App\Models\Guardian;
use App\Models\PlayerProfile;
use App\Models\TrialDay;
use App\Models\TrialDayCareerCheck;
use App\Models\TrialDayRegistration;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Notifications\DatabaseNotification;
use Inertia\Testing\AssertableInertia as Assert;

// Trial days: attendance (decisions.md 2026-12-30). After a verified trial day, the organising club marks each registered
// player present or absent (from the day after the event for 14 days), and checks the career entries a player marked
// present asked to be checked: they read "Checked at a trial day" while the check counts. The team undoes a club's check
// on Administration › Career checks.

function taClub(bool $verified = true): array
{
    $club = ($verified ? Club::factory()->verified() : Club::factory())->create(['name' => 'FC Attendance', 'country' => 'BE']);
    $staff = User::factory()->role('club')->create();
    $club->members()->attach($staff->id, ['member_role' => 'owner']);

    return [$club, $staff->fresh()];
}

/** An event in 2 days with an adult player (a requested 2025 season) and a minor with a consented guardian, registered. */
function taEvent(Club $club): array
{
    $day = new TrialDay([
        'club_id' => $club->id, 'title' => 'Pro player trial day', 'city' => 'Abidjan', 'country' => 'CI',
        'event_date' => now()->addDays(2)->toDateString(), 'start_time' => '09:00', 'capacity' => 20, 'free_trial_declared' => true,
    ]);
    $day->save();
    $adult = PlayerProfile::factory()->aged(21)->create(['name' => 'Ama Boateng'])->user->fresh();
    $minor = PlayerProfile::factory()->minor(16)->create(['name' => 'Kofi Junior'])->user->fresh();
    $guardian = User::factory()->create(['role' => 'player']);
    Guardian::factory()->create(['guardian_user_id' => $guardian->id, 'minor_user_id' => $minor->id, 'consent_at' => now()]);
    TrialDayRegistration::register($adult, $day);
    TrialDayRegistration::register($minor, $day);
    $entry = CareerEntry::factory()->create(['player_profile_id' => $adult->playerProfile->id, 'year' => 2025, 'season' => '2025/26',
        'type' => 'season', 'club_name' => 'ASC Bouaké', 'matches' => 20, 'goals' => 5, 'assists' => 3, 'title' => null]);
    $entry->requestVerification();

    return [$day, $adult, $minor, $guardian, $entry->fresh()];
}

function taReg(TrialDay $day, User $player): TrialDayRegistration
{
    return TrialDayRegistration::where('trial_day_id', $day->id)->where('user_id', $player->id)->firstOrFail();
}

function taMark($test, User $as, TrialDayRegistration $r, string $attendance = 'present')
{
    return $test->actingAs($as)->from(route('trial_days'))->patch(route('trial_days.attendance', $r), ['attendance' => $attendance]);
}

function taCheck($test, User $as, TrialDayRegistration $r, CareerEntry $e, bool $check = true, ?string $version = null)
{
    $method = $check ? 'post' : 'delete';

    return $test->actingAs($as)->from(route('trial_days'))
        ->{$method}(route($check ? 'trial_days.entry_check' : 'trial_days.entry_uncheck', [$r, $e->id]), ['version' => $version ?? $e->fresh()->factsVersion()]);
}

function taProps($test, User $user, string $route = 'trial_days', array $query = [], string $component = 'trial-days/index'): array
{
    $out = null;
    $test->actingAs($user)->get(route($route, $query))->assertOk()->assertInertia(function (Assert $p) use (&$out, $component) {
        $p->component($component);
        $out = $p->toArray()['props'];
    });

    return $out;
}

it('lets only the organising club mark attendance, from the day after the event for 14 days, changeable, audited', function () {
    [$club, $staff] = taClub();
    [, $otherStaff] = taClub();
    [$day, $adult, $minor, $guardian] = taEvent($club);
    $reg = taReg($day, $adult);
    $this->patch(route('trial_days.attendance', $reg), ['attendance' => 'present'])->assertRedirect(route('login'));

    // The event day itself and before: not yet.
    $this->travelTo(now()->addDays(2)->setTime(18, 0));
    taMark($this, $staff, $reg)->assertSessionHasErrors(['attendance' => 'trial_days.errors.attendance_not_yet']);
    expect(collect(taProps($this, $staff)['clubEvents'])->first()['attendance_open'])->toBeFalse();

    $this->travelTo(now()->addDay());
    taMark($this, $otherStaff, $reg)->assertForbidden();
    taMark($this, $adult, $reg)->assertForbidden();
    $off = User::factory()->role('club')->create(['status' => 'suspended']);
    $club->members()->attach($off->id, ['member_role' => 'member']);
    taMark($this, $off, $reg)->assertForbidden();
    taMark($this, $staff, $reg, 'maybe')->assertSessionHasErrors(['attendance' => 'trial_days.errors.invalid']);
    expect($reg->fresh()->attendance)->toBeNull();

    taMark($this, $staff, $reg)->assertSessionHasNoErrors();
    taMark($this, $staff, taReg($day, $minor), 'absent')->assertSessionHasNoErrors();
    expect($reg->fresh()->attendance)->toBe('present')
        ->and(AuditLog::where('action', 'trial_day.attendance')->where('actor_id', $staff->id)->count())->toBe(2)
        ->and(DatabaseNotification::where('notifiable_id', $adult->id)->where('type', 'notifications.trial_day_attendance_present')->exists())->toBeTrue()
        ->and(DatabaseNotification::where('notifiable_id', $guardian->id)->where('type', 'notifications.trial_day_attendance_ward_absent')->first()?->data['ward_id'] ?? null)
        ->toBe($minor->id);
    // The same mark again: nothing written.
    taMark($this, $staff, $reg)->assertSessionHasNoErrors();
    expect(AuditLog::where('action', 'trial_day.attendance')->count())->toBe(2);

    // Day 14 after the event: still changeable; day 15: closed.
    $this->travelTo($day->event_date->copy()->addDays(14)->setTime(23, 0));
    taMark($this, $staff, $reg, 'absent')->assertSessionHasNoErrors();
    expect($reg->fresh()->attendance)->toBe('absent');
    $this->travelTo($day->event_date->copy()->addDays(15)->setTime(0, 30));
    taMark($this, $staff, $reg)->assertSessionHasErrors(['attendance' => 'trial_days.errors.attendance_closed']);
    expect($reg->fresh()->attendance)->toBe('absent');
});

it('only marks players registered to the club\'s own published event of a verified club', function () {
    [$club, $staff] = taClub();
    [$day, $adult, $minor] = taEvent($club);
    [$otherClub, $otherStaff] = taClub();
    [$otherDay, $otherAdult] = taEvent($otherClub);

    // The minor withdraws before the event; after the event nobody withdraws any more.
    taReg($day, $minor)->withdraw();
    $this->travelTo(now()->addDays(3));
    $this->actingAs($adult)->delete(route('trial_days.withdraw', $day))->assertSessionHasErrors(['register' => 'trial_days.errors.trial_day_closed']);

    taMark($this, $staff, taReg($day, $minor))->assertSessionHasErrors(['attendance' => 'trial_days.errors.not_registered']);
    taMark($this, $staff, taReg($otherDay, $otherAdult))->assertForbidden();

    $otherDay->forceFill(['status' => 'hidden'])->save();
    taMark($this, $otherStaff, taReg($otherDay, $otherAdult))->assertSessionHasErrors(['attendance' => 'trial_days.errors.edit_review']);
    $otherDay->forceFill(['status' => 'cancelled'])->save();
    taMark($this, $otherStaff, taReg($otherDay, $otherAdult))->assertSessionHasErrors(['attendance' => 'trial_days.errors.attendance_cancelled']);
    $club->forceFill(['verification_status' => 'pending'])->save();
    taMark($this, $staff, taReg($day, $adult))->assertSessionHasErrors(['attendance' => 'trial_days.errors.club_not_verified']);
    expect(TrialDayRegistration::whereNotNull('attendance')->count())->toBe(0);
});

it('lets the club check the requested entries of a player marked present: "Checked at a trial day" shown everywhere', function () {
    [$club, $staff] = taClub();
    [$day, $adult, , , $entry] = taEvent($club);
    $notRequested = CareerEntry::factory()->create(['player_profile_id' => $adult->playerProfile->id, 'year' => 2024, 'type' => 'season', 'club_name' => 'Other FC']);
    $reg = taReg($day, $adult);
    $this->travelTo(now()->addDays(3));

    taCheck($this, $staff, $reg, $entry)->assertSessionHasErrors(['entry_check' => 'trial_days.errors.attendance_not_present']);
    taMark($this, $staff, $reg)->assertSessionHasNoErrors();
    $row = collect(collect(taProps($this, $staff)['clubEvents'])->first()['registered'])->firstWhere('id', $reg->id);
    expect($row['attendance'])->toBe('present')
        ->and(collect($row['entries'])->pluck('id')->all())->toBe([$entry->id])
        ->and($row['entries'][0])->toMatchArray(['state' => 'open', 'club_name' => 'ASC Bouaké', 'level' => 'declared']);

    taCheck($this, $staff, $reg, $entry, true, 'stale')->assertSessionHasErrors(['entry_check' => 'trial_days.errors.check_changed']);
    taCheck($this, $staff, $reg, $notRequested)->assertSessionHasErrors(['entry_check' => 'trial_days.errors.check_changed']);
    taCheck($this, $staff, $reg, $entry)->assertSessionHasNoErrors();
    expect($entry->fresh()->verification_level)->toBe('trial_day')
        ->and($notRequested->fresh()->verification_level)->toBe('declared')
        ->and(AuditLog::where('action', 'trial_day.career_checked')->where('actor_id', $staff->id)->exists())->toBeTrue()
        ->and(DatabaseNotification::where('notifiable_id', $adult->id)->where('type', 'notifications.trial_day_attendance_entry_checked')->exists())->toBeTrue();

    // My career: the level and who checked it (the club, never the staff member).
    $career = collect(taProps($this, $adult, 'career', [], 'career/index')['entries'])->firstWhere('id', $entry->id);
    expect($career['level'])->toBe('trial_day')
        ->and($career['check']['trial_day'])->toBe(['club' => 'FC Attendance', 'date' => $day->event_date->toDateString()]);
    // The player's past trial days: present, marked by the club.
    $past = taProps($this, $adult)['pastRegistrations'];
    expect($past[0])->toMatchArray(['id' => $day->id, 'club' => 'FC Attendance', 'attendance' => 'present']);

    // The club takes it back, checks again; absent drops it.
    taCheck($this, $staff, $reg, $entry, false)->assertSessionHasNoErrors();
    expect($entry->fresh()->verification_level)->toBe('declared');
    taCheck($this, $staff, $reg, $entry)->assertSessionHasNoErrors();
    taMark($this, $staff, $reg, 'absent')->assertSessionHasNoErrors();
    expect($entry->fresh()->verification_level)->toBe('declared')->and(TrialDayCareerCheck::count())->toBe(0);
});

it('stops counting when the entry changes, the club loses its verification or the event is hidden; never after the window', function () {
    [$club, $staff] = taClub();
    [$day, $adult, , , $entry] = taEvent($club);
    $reg = taReg($day, $adult);
    $this->travelTo(now()->addDays(3));
    taMark($this, $staff, $reg);
    taCheck($this, $staff, $reg, $entry)->assertSessionHasNoErrors();

    $club->forceFill(['verification_status' => 'pending'])->save();
    expect($entry->fresh()->verification_level)->toBe('declared');
    $club->forceFill(['verification_status' => 'verified'])->save();
    expect($entry->fresh()->verification_level)->toBe('trial_day');
    $day->hide(User::factory()->admin()->create(), 'asks_for_money');
    expect($entry->fresh()->verification_level)->toBe('declared');
    $day->forceFill(['status' => 'published'])->saveQuietly();
    $entry->fresh()->refreshVerificationLevel();
    expect($entry->fresh()->verification_level)->toBe('trial_day');

    $entry->fresh()->update(['goals' => 9]);
    expect($entry->fresh()->verification_level)->toBe('declared')->and(TrialDayCareerCheck::count())->toBe(0);

    $this->travelTo($day->event_date->copy()->addDays(15));
    $entry->fresh()->requestVerification();
    taCheck($this, $staff, $reg, $entry)->assertSessionHasErrors(['entry_check' => 'trial_days.errors.attendance_closed']);
});

it('shows a minor\'s entries only while the guardian link counts, and tells the guardian', function () {
    [$club, $staff] = taClub();
    [$day, , $minor, $guardian] = taEvent($club);
    $entry = CareerEntry::factory()->create(['player_profile_id' => $minor->playerProfile->id, 'year' => 2025, 'type' => 'academy', 'club_name' => 'Académie X']);
    $entry->requestVerification();
    $reg = taReg($day, $minor);
    $this->travelTo(now()->addDays(3));
    taMark($this, $staff, $reg)->assertSessionHasNoErrors();
    $row = fn () => collect(collect(taProps($this, $staff)['clubEvents'])->first()['registered'])->firstWhere('id', $reg->id);
    expect(collect($row()['entries'])->pluck('id')->all())->toBe([$entry->id]);
    $ward = collect(taProps($this, $guardian)['wardRegistrations'])->first();
    expect($ward['past'][0])->toMatchArray(['id' => $day->id, 'attendance' => 'present', 'club' => 'FC Attendance']);

    Guardian::where('minor_user_id', $minor->id)->update(['consent_at' => null]);
    expect($row()['entries'])->toBe([]);
    taCheck($this, $staff, $reg, $entry)->assertSessionHasErrors(['entry_check' => 'trial_days.errors.check_changed']);
});

it('lets the team undo a club\'s check on Career checks; the club cannot check that version again', function () {
    [$club, $staff] = taClub();
    [$day, $adult, , , $entry] = taEvent($club);
    $reg = taReg($day, $adult);
    $this->travelTo(now()->addDays(3));
    taMark($this, $staff, $reg);
    taCheck($this, $staff, $reg, $entry);
    $admin = User::factory()->admin()->create();

    $props = taProps($this, $admin, 'admin.career_checks', ['q' => 'Ama Boateng'], 'admin/career-checks');
    $row = collect($props['results']['players'])->flatMap(fn ($p) => $p['entries'])->firstWhere('id', $entry->id);
    expect($row['level'])->toBe('trial_day')
        ->and($row['trial_check'])->toMatchArray(['club' => 'FC Attendance', 'by' => $staff->name, 'counts' => true]);

    $this->actingAs($admin)->from(route('admin.career_checks'))->post(route('admin.career_checks.decide', $entry->id),
        ['decision' => 'declared', 'version' => $row['version'], 'reason' => 'Not the right player.'])->assertSessionHasNoErrors();
    expect($entry->fresh()->verification_level)->toBe('declared')
        ->and(TrialDayCareerCheck::first()->undone_by)->toBe($admin->id)
        ->and(AuditLog::where('action', 'career.trial_day_club_check_undone')->exists())->toBeTrue()
        ->and(DatabaseNotification::where('notifiable_id', $adult->id)->where('type', 'notifications.admin_career_declared')->exists())->toBeTrue();

    taCheck($this, $staff, $reg, $entry)->assertSessionHasErrors(['entry_check' => 'trial_days.errors.check_undone']);
    expect($entry->fresh()->verification_level)->toBe('declared');
    $row = collect(collect(taProps($this, $staff)['clubEvents'])->first()['registered'])->firstWhere('id', $reg->id);
    expect($row['entries'][0]['state'])->toBe('undone');
});

it('puts the checks in "copy my data" without who checked, and seeds the demo event once', function () {
    [$club, $staff] = taClub();
    [$day, $adult, , , $entry] = taEvent($club);
    $reg = taReg($day, $adult);
    $this->travelTo(now()->addDays(3));
    taMark($this, $staff, $reg);
    taCheck($this, $staff, $reg, $entry);

    $data = $this->actingAs($adult)->get(route('account.export'))->assertOk()->json();
    expect($data['trial_day_career_checks'][0])->toMatchArray(['career_entry_id' => $entry->id, 'club' => 'FC Attendance', 'undone_at' => null])
        ->and(json_encode($data))->not->toContain('attendance_marked_by')->not->toContain('checked_by');
    $made = $this->actingAs($staff)->get(route('account.export'))->assertOk()->json('trial_day_checks_made');
    expect($made[0])->toMatchArray(['club' => 'FC Attendance']);

    $this->travelBack();
    $this->seed(DemoSeeder::class);
    $this->seed(DemoSeeder::class);
    $demo = TrialDay::where('title', DemoSeeder::ATTENDANCE_TRIAL_DAY)->get();
    expect($demo)->toHaveCount(1)
        ->and($demo[0]->event_date->lt(today()))->toBeTrue()
        ->and($demo[0]->registrations()->where('status', 'registered')->count())->toBe(2)
        ->and(AuditLog::where('action', DemoSeeder::ATTENDANCE_SEEDED_ACTION)->count())->toBe(1);
});
