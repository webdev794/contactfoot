<?php

use App\Models\Club;
use App\Models\Conversation;
use App\Models\Guardian;
use App\Models\PlayerProfile;
use App\Models\TrialDay;
use App\Models\TrialDayRegistration;
use App\Models\User;
use App\Models\VirtualTrial;
use App\Models\VirtualTrialSubmission;

/*
 * messages.trial (Virtual trials) and messages.trial_day (Trial days) follow messages.application (decisions.md
 * 2026-12-29, MessagesController::contextBlockReason): the club side needs a verified club, also with an adult; the
 * player side keeps only the Messages rules.
 */

function ctxmClub(): array
{
    $club = Club::factory()->verified()->create(['country' => 'BE']);
    $staff = User::factory()->club()->create();
    $club->members()->attach($staff->id, ['member_role' => 'owner']);

    return [$club, $staff];
}

function ctxmPlayer(int $age = 21): User
{
    return PlayerProfile::factory()->aged($age)->create(['position' => 'striker', 'residence_country' => 'CI'])->user->fresh();
}

function ctxmSubmission(Club $club, User $player): VirtualTrialSubmission
{
    $trial = VirtualTrial::create(['club_id' => $club->id, 'title' => 'Strikers', 'country' => 'BE', 'drills' => ['sprint', 'shots'],
        'deadline' => now()->addDays(10)->toDateString(), 'free_trial_declared' => true]);
    $submission = VirtualTrialSubmission::draftFor($player, $trial);
    $submission->forceFill(['status' => 'sent', 'sent_at' => now()])->saveQuietly();

    return $submission;
}

function ctxmRegistration(Club $club, User $player): TrialDayRegistration
{
    $day = new TrialDay([
        'club_id' => $club->id, 'title' => 'Pro player trial day', 'city' => 'Abidjan', 'country' => 'CI',
        'event_date' => now()->addDays(10)->toDateString(), 'start_time' => '09:00', 'age_min' => 14, 'age_max' => 30,
        'capacity' => 20, 'description' => 'Two sessions and a match.', 'free_trial_declared' => true,
    ]);
    $day->save();

    return TrialDayRegistration::register($player, $day);
}

dataset('contexts', [
    'virtual trial' => ['messages.trial', fn (Club $c, User $p) => ctxmSubmission($c, $p)],
    'trial day' => ['messages.trial_day', fn (Club $c, User $p) => ctxmRegistration($c, $p)],
]);

it('refuses the staff of a club that is no longer verified, also with an adult; the player still writes', function (string $route, Closure $make) {
    [$club, $staff] = ctxmClub();
    $player = ctxmPlayer();
    $context = $make($club, $player);

    $club->forceFill(['verification_status' => 'pending'])->save();
    $this->actingAs($staff)->post(route($route, $context), ['body' => 'Hello'])
        ->assertSessionHasErrors(['message' => 'messages.errors.club_not_verified']);
    expect(Conversation::count())->toBe(0);

    // The player side keeps the Messages rules for adults.
    $this->actingAs($player)->post(route($route, $context), ['body' => 'Hello'])->assertSessionHasNoErrors();
    $conversation = Conversation::sole();
    // The conversation exists now: the club still can't open it through the endpoint while unverified.
    $this->actingAs($staff)->post(route($route, $context))->assertSessionHasErrors(['message' => 'messages.errors.club_not_verified']);

    // Verified again: the staff open the same conversation (one per context).
    $club->forceFill(['verification_status' => 'verified'])->save();
    $this->actingAs($staff)->post(route($route, $context), ['body' => 'Welcome'])->assertSessionHasNoErrors()
        ->assertRedirect(route('messages', ['c' => $conversation->id]));
    expect(Conversation::count())->toBe(1)
        ->and($conversation->messages()->count())->toBe(2);
})->with('contexts');

it('keeps the earlier rules: suspended staff, an under-18 without a counting parent link', function (string $route, Closure $make) {
    [$club, $staff] = ctxmClub();
    $minor = ctxmPlayer(16);
    $parent = User::factory()->create(['role' => 'player']);
    $link = Guardian::create(['guardian_user_id' => $parent->id, 'minor_user_id' => $minor->id, 'relationship' => 'parent', 'consent_at' => now()]);
    $context = $make($club, $minor);
    $link->delete();

    $this->actingAs($staff)->post(route($route, $context))->assertSessionHasErrors(['message' => 'messages.errors.guardian_required']);
    $staff->forceFill(['status' => 'suspended'])->save();
    $this->actingAs($staff)->post(route($route, $context))->assertSessionHasErrors(['message' => 'messages.errors.suspended']);
    expect(Conversation::count())->toBe(0);
})->with('contexts');
