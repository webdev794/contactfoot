<?php

use App\Exceptions\OfferNotPublishable;
use App\Exceptions\TrialDayRefused;
use App\Models\Application;
use App\Models\AuditLog;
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
use Illuminate\Auth\Access\AuthorizationException;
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
    $admin = User::factory()->admin()->create();
    $day->refresh()->putBack($admin);
    expect($day->fresh()->status)->toBe('published');
    expect(collect(b117Page($this, $staff, 'trial_days')['clubEvents'])->sole()['messaging_blocked'])->toBeFalse();
    $this->actingAs($staff)->post(route('messages.send', $conversation), ['body' => 'Sorry for the confusion.'])->assertSessionHasNoErrors();

    // Removed by an admin for asking money: refused again (B119: the admin's reason holds it, the old report no longer does).
    $day->refresh()->remove($admin, 'asks_for_money');
    $this->actingAs($staff)->post(route('messages.send', $conversation), ['body' => 'Hello?'])
        ->assertSessionHasErrors(['message' => 'messages.errors.under_review']);
});

it('counts an old money report while no admin put the trial day back with putBack(), until an admin dismisses it (B119)', function () {
    [$club, $staff] = b117Club();
    $day = b117Day($club);
    $registration = TrialDayRegistration::register(b117Player(), $day);
    $admin = User::factory()->admin()->create();
    b117Report(b117Player(23), $day);

    // Put back outside putBack() (no audit row): the old report still counts for a later hide (the safe side).
    $day->refresh()->forceFill(['status' => 'published'])->save();
    $this->travel(5)->minutes();
    $day->refresh()->hide($admin, 'checking the venue');
    expect($day->fresh()->isHeldForMoneyReport())->toBeTrue();

    // An admin dismissing the report lifts it; only an admin puts the trial day back, and only a hidden or removed one.
    Report::sole()->resolve($admin, 'dismissed');
    expect($day->fresh()->isHeldForMoneyReport())->toBeFalse();
    $this->actingAs($staff)->post(route('messages.trial_day', $registration), ['body' => 'Venue confirmed soon.'])->assertSessionHasNoErrors();
    expect(fn () => $day->fresh()->putBack($staff))->toThrow(AuthorizationException::class);
    $day->refresh()->putBack($admin);
    expect(fn () => $day->fresh()->putBack($admin))->toThrow(TrialDayRefused::class, 'not_hidden');
    expect(AuditLog::where('action', 'trial_day.put_back')->sole()->meta)->toBe(['from' => 'hidden']);
});

// B119 (Claude's default, 2026-12-23): only an "asks for money" report made since an admin last put the item back, and not
// dismissed, holds the club's messages. Hidden later for another reason, the club writes and sees no "asks for money"
// reason; a new money report holds it again. The player's side and the guardian's read-only copy never change.
it('lets the club write through a trial day put back and hidden later for another reason, until a new money report (B119)', function () {
    [$club, $staff] = b117Club();
    $day = b117Day($club);
    $admin = User::factory()->admin()->create();
    $minor = PlayerProfile::factory()->minor(16)->create()->user->fresh();
    $guardian = User::factory()->create(['role' => 'player']);
    Guardian::factory()->create(['guardian_user_id' => $guardian->id, 'minor_user_id' => $minor->id]);
    $registration = TrialDayRegistration::register($minor, $day);
    $this->actingAs($staff)->post(route('messages.trial_day', $registration), ['body' => 'See you on the day.'])->assertSessionHasNoErrors();
    $conversation = Conversation::sole();

    // What each side sees and may do: the club is refused only while held; the player always writes; the parent or
    // guardian replies on the child's side (decisions.md 2026-12-30).
    $check = function (bool $held, string $step) use ($staff, $minor, $guardian, $conversation, $registration) {
        expect(Conversation::contextHeldForMoney($registration->fresh()))->toBe($held, $step);
        expect(msgProps($this, $staff, ['c' => $conversation->id])['thread']['block'])->toBe($held ? 'under_review' : null, $step)
            ->and(collect(b117Page($this, $staff, 'trial_days')['clubEvents'])->sole()['messaging_blocked'])->toBe($held, $step);
        $club = $this->actingAs($staff)->post(route('messages.send', $conversation), ['body' => "Club, $step"]);
        $held ? $club->assertSessionHasErrors(['message' => 'messages.errors.under_review']) : $club->assertSessionHasNoErrors();
        expect(msgProps($this, $minor, ['c' => $conversation->id])['thread']['block'])->toBeNull($step)
            ->and(msgProps($this, $guardian, ['c' => $conversation->id])['thread']['block'])->toBeNull($step);
        $this->actingAs($minor)->post(route('messages.send', $conversation), ['body' => "Player, $step"])->assertSessionHasNoErrors();
        // The parent or guardian is on the child's side (decisions.md 2026-12-30): B117 does not stop them.
        $this->actingAs($guardian)->post(route('messages.send', $conversation), ['body' => "Guardian, $step"])->assertSessionHasNoErrors();
    };

    // 1. A player reports it for money: hidden, the club is refused.
    b117Report(b117Player(), $day);
    expect($day->fresh()->status)->toBe('hidden');
    $check(true, 'reported');

    // 2. An admin checks it and puts it back: the club writes again.
    $this->travel(10)->minutes();
    $day->refresh()->putBack($admin);
    $check(false, 'put back');

    // 3. Hidden later for another reason: still no hold, no "asks for money" reason.
    $this->travel(10)->minutes();
    $day->refresh()->hide($admin, 'checking the venue');
    $check(false, 'hidden for another reason');

    // 4. A new money report after that: held again (also while already hidden).
    $this->travel(10)->minutes();
    b117Report(b117Player(24), $day);
    expect($day->fresh()->status)->toBe('hidden');
    $check(true, 'new money report');

    // 5. An admin dismisses it (keeping the event hidden): no hold.
    $this->travel(10)->minutes();
    Report::where('type', 'asks_for_money')->latest('id')->first()->resolve($admin, 'dismissed');
    $check(false, 'report dismissed');
    expect(Message::where('conversation_id', $conversation->id)->count())->toBe(14); // + the guardian's 5
});

it('lets the club write through an offer put back and hidden later when the club loses its verification, until a new money report (B119)', function () {
    [$club, $staff] = b117Club();
    $offer = Offer::factory()->published()->create(['club_id' => $club->id, 'position' => 'striker']);
    $player = b117Player();
    $application = Application::submit($player, $offer);
    $admin = User::factory()->admin()->create();
    $this->actingAs($staff)->post(route('messages.application', $application), ['body' => 'Thanks for applying.'])->assertSessionHasNoErrors();
    $conversation = Conversation::sole();

    $check = function (bool $held, string $step) use ($staff, $player, $conversation, $application) {
        expect(Conversation::contextHeldForMoney($application->fresh()))->toBe($held, $step)
            ->and(msgProps($this, $staff, ['c' => $conversation->id])['thread']['block'])->toBe($held ? 'under_review' : null, $step);
        $club = $this->actingAs($staff)->post(route('messages.send', $conversation), ['body' => "Club, $step"]);
        $held ? $club->assertSessionHasErrors(['message' => 'messages.errors.under_review']) : $club->assertSessionHasNoErrors();
        expect(msgProps($this, $player, ['c' => $conversation->id])['thread']['block'])->toBeNull($step);
        $this->actingAs($player)->post(route('messages.send', $conversation), ['body' => "Player, $step"])->assertSessionHasNoErrors();
    };

    // 1. Reported for money: hidden, the club is refused, "My posted offers" says why.
    b117Report(b117Player(23), $offer);
    $check(true, 'reported');
    expect(b117Page($this, $staff, 'club_offers', ['offer' => $offer->id])['applicants']['messaging_blocked'])->toBeTrue();

    // 2. An admin puts it back: the club writes again.
    $this->travel(10)->minutes();
    $offer->refresh()->putBack($admin);
    expect($offer->fresh()->status)->toBe('published');
    $check(false, 'put back');
    expect(b117Page($this, $staff, 'club_offers', ['offer' => $offer->id])['applicants']['messaging_blocked'])->toBeFalse();

    // 3. The club loses its verification (Q11): the offer is hidden for that reason, no hold and no money reason.
    $this->travel(10)->minutes();
    $club->unverify($admin);
    expect($offer->fresh()->status)->toBe('hidden')->and($offer->fresh()->isHiddenForClubVerification())->toBeTrue();
    $check(false, 'club not verified');

    // 4. A new money report after that: held again.
    $this->travel(10)->minutes();
    b117Report(b117Player(24), $offer);
    $check(true, 'new money report');

    // Only an admin puts an offer back, and only a hidden or removed one.
    expect(fn () => $offer->fresh()->putBack($staff))->toThrow(AuthorizationException::class);
    $club->verify($admin);
    $offer->refresh()->putBack($admin);
    expect(fn () => $offer->fresh()->putBack($admin))->toThrow(OfferNotPublishable::class, 'not_hidden');
    expect(AuditLog::where('action', 'offer.put_back')->pluck('meta')->all())->toBe([['from' => 'hidden'], ['from' => 'hidden']]);
});

it('lets the club write to an under-18 applicant through an offer put back and hidden later by an admin, until a new money report; the guardian still replies (B119)', function () {
    [$club, $staff] = b117Club();
    $offer = Offer::factory()->published()->create(['club_id' => $club->id, 'position' => 'striker', 'age_min' => 16, 'age_max' => 23]);
    $admin = User::factory()->admin()->create();
    $minor = PlayerProfile::factory()->minor(16)->create(['position' => 'striker'])->user->fresh();
    $guardian = User::factory()->create(['role' => 'player']);
    Guardian::factory()->create(['guardian_user_id' => $guardian->id, 'minor_user_id' => $minor->id]);
    $application = Application::submit($minor, $offer);
    $this->actingAs($staff)->post(route('messages.application', $application), ['body' => 'Thanks for applying.'])->assertSessionHasNoErrors();
    $conversation = Conversation::sole();

    $check = function (bool $held, string $step) use ($staff, $minor, $guardian, $conversation, $application, $offer) {
        expect(Conversation::contextHeldForMoney($application->fresh()))->toBe($held, $step)
            ->and(msgProps($this, $staff, ['c' => $conversation->id])['thread']['block'])->toBe($held ? 'under_review' : null, $step)
            ->and(b117Page($this, $staff, 'club_offers', ['offer' => $offer->id])['applicants']['messaging_blocked'])->toBe($held, $step);
        $club = $this->actingAs($staff)->post(route('messages.send', $conversation), ['body' => "Club, $step"]);
        $held ? $club->assertSessionHasErrors(['message' => 'messages.errors.under_review']) : $club->assertSessionHasNoErrors();
        expect(msgProps($this, $minor, ['c' => $conversation->id])['thread']['block'])->toBeNull($step)
            ->and(msgProps($this, $guardian, ['c' => $conversation->id])['thread']['block'])->toBeNull($step);
        $this->actingAs($minor)->post(route('messages.send', $conversation), ['body' => "Player, $step"])->assertSessionHasNoErrors();
        // The parent or guardian is on the child's side (decisions.md 2026-12-30): B117 does not stop them.
        $this->actingAs($guardian)->post(route('messages.send', $conversation), ['body' => "Guardian, $step"])->assertSessionHasNoErrors();
    };

    // 1. The guardian reports it for money: hidden, the club is refused.
    b117Report($guardian, $offer);
    expect($offer->fresh()->status)->toBe('hidden');
    $check(true, 'reported');

    // 2. An admin puts it back: the club writes again.
    $this->travel(10)->minutes();
    $offer->refresh()->putBack($admin);
    $check(false, 'put back');

    // 3. An admin hides it later for another reason: no hold, no "asks for money" reason.
    $this->travel(10)->minutes();
    $offer->refresh()->hide($admin, 'checking the club documents');
    $check(false, 'hidden for another reason');

    // 4. A new money report after that: held again.
    $this->travel(10)->minutes();
    b117Report(b117Player(23), $offer);
    $check(true, 'new money report');
    expect(Message::where('conversation_id', $conversation->id)->count())->toBe(11); // + the guardian's 4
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
