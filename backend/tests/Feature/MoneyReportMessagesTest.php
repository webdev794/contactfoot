<?php

use App\Models\Application;
use App\Models\Club;
use App\Models\Conversation;
use App\Models\Guardian;
use App\Models\Message;
use App\Models\Offer;
use App\Models\PlayerProfile;
use App\Models\Report;
use App\Models\TrialDay;
use App\Models\TrialDayRegistration;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

// B117 (Claude safety default, 2026-12-21): while a trial day or an offer is hidden (or removed) after an "asks for
// money" report, its club can't start or continue Messages conversations through it (short translated reason
// messages.errors.under_review); registrations and applications stay, the player still writes, other conversations
// of the club are not affected, and an admin putting it back on the board lifts it.

function b117Club(): array
{
    $club = Club::factory()->verified()->create(['country' => 'BE']);
    $staff = User::factory()->club()->create();
    $club->members()->attach($staff->id, ['member_role' => 'owner']);

    return [$club, $staff];
}

function b117Player(int $age = 21): User
{
    return PlayerProfile::factory()->aged($age)->create(['position' => 'striker', 'residence_country' => 'CI'])->user->fresh();
}

function b117Day(Club $club): TrialDay
{
    $day = new TrialDay([
        'club_id' => $club->id, 'title' => 'Pro player trial day', 'city' => 'Abidjan', 'country' => 'CI',
        'event_date' => now()->addDays(10)->toDateString(), 'start_time' => '09:00', 'age_min' => 14, 'age_max' => 30,
        'capacity' => 20, 'description' => 'Two sessions and a match.', 'free_trial_declared' => true,
    ]);
    $day->save();

    return $day;
}

function b117Report(User $reporter, Offer|TrialDay $target, string $type = 'asks_for_money'): void
{
    Report::create(['reporter_id' => $reporter->id, 'type' => $type, 'reportable_type' => $target->getMorphClass(), 'reportable_id' => $target->id]);
}

function b117Page($test, User $user, string $route, array $query = []): array
{
    $out = null;
    $test->actingAs($user)->get(route($route, $query))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $out = $p->toArray()['props'];
        });

    return $out;
}

it('stops the club writing through a trial day hidden for an "asks for money" report, until it is back (B117)', function () {
    [$club, $staff] = b117Club();
    $day = b117Day($club);
    $player = b117Player();
    $registration = TrialDayRegistration::register($player, $day);
    $other = b117Player(22);
    $otherRegistration = TrialDayRegistration::register($other, $day);

    // Before: the club writes.
    $this->actingAs($staff)->post(route('messages.trial_day', $registration), ['body' => 'See you on the day.'])->assertSessionHasNoErrors();
    $conversation = Conversation::sole();

    // Another reason (spam) keeps it published: nothing changes.
    b117Report($other, $day, 'spam');
    expect($day->fresh()->status)->toBe('published')->and($day->fresh()->isHeldForMoneyReport())->toBeFalse();

    // A player reports it for money: hidden, the club can't start or continue through it.
    b117Report($player, $day);
    expect($day->fresh()->status)->toBe('hidden')->and($day->fresh()->isHeldForMoneyReport())->toBeTrue();
    $this->actingAs($staff)->post(route('messages.trial_day', $otherRegistration), ['body' => 'Bring 5 000 F.'])
        ->assertSessionHasErrors(['message' => 'messages.errors.under_review']);
    $this->actingAs($staff)->post(route('messages.trial_day', $registration))->assertSessionHasErrors(['message' => 'messages.errors.under_review']);
    $this->actingAs($staff)->post(route('messages.send', $conversation), ['body' => 'Pay at the gate.'])
        ->assertSessionHasErrors(['message' => 'messages.errors.under_review']);
    expect(Conversation::count())->toBe(1)->and(Message::count())->toBe(1);

    // The club's inbox says why; the old messages stay readable; the player still writes.
    $thread = msgProps($this, $staff, ['c' => $conversation->id])['thread'];
    expect($thread['block'])->toBe('under_review')->and($thread['messages'])->toHaveCount(1);
    expect(msgProps($this, $player, ['c' => $conversation->id])['thread']['block'])->toBeNull();
    $this->actingAs($player)->post(route('messages.send', $conversation), ['body' => 'I reported this.'])->assertSessionHasNoErrors();
    $this->actingAs($player)->post(route('messages.trial_day', $registration))->assertSessionHasNoErrors();

    // Registrations stay; the club page keeps the list without "Message" and says why.
    expect($registration->fresh()->status)->toBe('registered')->and($otherRegistration->fresh()->status)->toBe('registered');
    $event = collect(b117Page($this, $staff, 'trial_days')['clubEvents'])->sole();
    expect($event['messaging_blocked'])->toBeTrue()->and($event['registered'])->toHaveCount(2);

    // An admin puts it back on the list: the club writes again.
    $day->refresh()->forceFill(['status' => 'published'])->save();
    expect(collect(b117Page($this, $staff, 'trial_days')['clubEvents'])->sole()['messaging_blocked'])->toBeFalse();
    $this->actingAs($staff)->post(route('messages.send', $conversation), ['body' => 'Sorry for the confusion.'])->assertSessionHasNoErrors();

    // Removed by an admin after the report: still refused.
    $day->remove(User::factory()->admin()->create(), 'asks_for_money');
    $this->actingAs($staff)->post(route('messages.send', $conversation), ['body' => 'Hello?'])
        ->assertSessionHasErrors(['message' => 'messages.errors.under_review']);
});

it('does not stop the club for a trial day hidden for another reason or cancelled (B117)', function () {
    [$club, $staff] = b117Club();
    $day = b117Day($club);
    $registration = TrialDayRegistration::register(b117Player(), $day);

    $day->hide(User::factory()->admin()->create(), 'checking the venue');
    expect($day->fresh()->isHeldForMoneyReport())->toBeFalse();
    $this->actingAs($staff)->post(route('messages.trial_day', $registration), ['body' => 'Venue confirmed soon.'])->assertSessionHasNoErrors();
});

it('copies the guardian of an under-18 but still refuses the club through a money-hidden trial day (B117)', function () {
    [$club, $staff] = b117Club();
    $day = b117Day($club);
    $minor = PlayerProfile::factory()->minor(16)->create()->user->fresh();
    $guardian = User::factory()->create(['role' => 'player']);
    Guardian::factory()->create(['guardian_user_id' => $guardian->id, 'minor_user_id' => $minor->id]);
    $registration = TrialDayRegistration::register($minor, $day);

    b117Report($guardian, $day);
    $this->actingAs($staff)->post(route('messages.trial_day', $registration), ['body' => 'Hello'])
        ->assertSessionHasErrors(['message' => 'messages.errors.under_review']);
    expect(Conversation::count())->toBe(0);
});

it('stops the club writing through an offer hidden for an "asks for money" report; other conversations go on (B117)', function () {
    [$club, $staff] = b117Club();
    $offer = Offer::factory()->published()->create(['club_id' => $club->id, 'position' => 'striker']);
    $player = b117Player();
    $application = Application::submit($player, $offer);

    $this->actingAs($staff)->post(route('messages.application', $application), ['body' => 'Thanks for applying.'])->assertSessionHasNoErrors();
    $about = Conversation::sole();
    // A direct conversation of the same club with the same player (Contact button): not about the offer.
    $this->actingAs($staff)->post(route('messages.contact', $player), ['body' => 'Hello from the club.'])->assertSessionHasNoErrors();
    $direct = Conversation::whereNull('context_type')->sole();

    b117Report(b117Player(23), $offer);
    expect($offer->fresh()->status)->toBe('hidden');

    $this->actingAs($staff)->post(route('messages.application', $application))->assertSessionHasErrors(['message' => 'messages.errors.under_review']);
    $this->actingAs($staff)->post(route('messages.send', $about), ['body' => 'Send the fee.'])
        ->assertSessionHasErrors(['message' => 'messages.errors.under_review']);
    $this->actingAs($staff)->post(route('messages.send', $direct), ['body' => 'Still there?'])->assertSessionHasNoErrors();

    // The application stays; the player still writes about it.
    expect($application->fresh()->status)->toBe('sent');
    $this->actingAs($player)->post(route('messages.send', $about), ['body' => 'I won\'t pay.'])->assertSessionHasNoErrors();

    // My posted offers: applicants still listed, without "Message", with the reason.
    $applicants = b117Page($this, $staff, 'club_offers', ['offer' => $offer->id])['applicants'];
    expect($applicants['allowed'])->toBeTrue()->and($applicants['rows'])->toHaveCount(1)->and($applicants['messaging_blocked'])->toBeTrue();
});
