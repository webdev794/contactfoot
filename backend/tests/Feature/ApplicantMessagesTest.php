<?php

use App\Models\Application;
use App\Models\Club;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Guardian;
use App\Models\Offer;
use App\Models\PlayerProfile;
use App\Models\Report;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * My posted offers › applicants: "Message" per applicant (decisions.md 2026-12-29). The button uses messages.application
 * and the Messages rules (Conversation::clubBlockReason, B50, B117); one conversation per application.
 */

/** A verified club with two staff members and a published offer for ages 14–30. */
function amSetup(): array
{
    $club = Club::factory()->verified()->create(['country' => 'BE']);
    $staff = User::factory()->club()->create();
    $colleague = User::factory()->club()->create();
    $club->members()->attach($staff->id, ['member_role' => 'owner']);
    $club->members()->attach($colleague->id, ['member_role' => 'staff']);
    $offer = Offer::factory()->published()->create(['club_id' => $club->id, 'position' => 'striker', 'age_min' => 14, 'age_max' => 30]);

    return [$club, $staff, $colleague, $offer];
}

function amAdult(): User
{
    return PlayerProfile::factory()->aged(21)->create(['position' => 'striker'])->user->fresh();
}

/** An under-18 player with a parent whose link counts (consent given). */
function amMinor(): array
{
    $minor = PlayerProfile::factory()->minor(16)->create(['position' => 'striker'])->user->fresh();
    $guardian = User::factory()->create(['role' => 'player']);
    $link = Guardian::factory()->create(['guardian_user_id' => $guardian->id, 'minor_user_id' => $minor->id]);

    return [$minor, $guardian, $link];
}

/** The "messaging" data of each applicant row, by application id. */
function amRows($test, User $user, Offer $offer): array
{
    $rows = null;
    $test->actingAs($user)->get(route('club_offers', ['offer' => $offer->id]))->assertOk()
        ->assertInertia(function (Assert $p) use (&$rows) {
            $rows = $p->toArray()['props']['applicants']['rows'];
        });

    return collect($rows)->mapWithKeys(fn ($r) => [$r['id'] => $r['messaging']])->all();
}

it('opens the conversation about an application once: the button then reopens it, for every staff member', function () {
    [, $staff, $colleague, $offer] = amSetup();
    $application = Application::submit(amAdult(), $offer);

    expect(amRows($this, $staff, $offer)[$application->id])->toBe(['conversation' => null, 'block' => null]);

    $this->actingAs($staff)->post(route('messages.application', $application), ['body' => 'Thanks for applying.'])
        ->assertSessionHasNoErrors()->assertRedirect(route('messages', ['c' => Conversation::sole()->id]));
    $conversation = Conversation::sole();
    expect(amRows($this, $staff, $offer)[$application->id])->toBe(['conversation' => $conversation->id, 'block' => null])
        ->and(amRows($this, $colleague, $offer)[$application->id]['conversation'])->toBe($conversation->id);

    // Clicking again (the same staff, a colleague, or the applicant from My applications) never makes a second one.
    $this->actingAs($staff)->post(route('messages.application', $application))->assertRedirect(route('messages', ['c' => $conversation->id]));
    $this->actingAs($colleague)->post(route('messages.application', $application), ['body' => 'Hello again.'])->assertSessionHasNoErrors();
    $this->actingAs($application->user)->post(route('messages.application', $application), ['body' => 'Thank you.'])->assertSessionHasNoErrors();
    expect(Conversation::count())->toBe(1)
        ->and($conversation->messages()->count())->toBe(3);

    // A direct conversation of the club with the same player (Contact) is another conversation, not about the offer.
    $this->actingAs($staff)->post(route('messages.contact', $application->user), ['body' => 'Hello'])->assertSessionHasNoErrors();
    expect(Conversation::count())->toBe(2)
        ->and(amRows($this, $staff, $offer)[$application->id]['conversation'])->toBe($conversation->id);
});

it('gives each application its own conversation (two offers of the same club, one player)', function () {
    [$club, $staff, , $offer] = amSetup();
    $other = Offer::factory()->published()->create(['club_id' => $club->id, 'position' => 'striker', 'age_min' => 14, 'age_max' => 30]);
    $player = amAdult();
    $first = Application::submit($player, $offer);
    $second = Application::submit($player, $other);

    $this->actingAs($staff)->post(route('messages.application', $first))->assertSessionHasNoErrors();
    $this->actingAs($staff)->post(route('messages.application', $second))->assertSessionHasNoErrors();
    expect(Conversation::count())->toBe(2)
        ->and(amRows($this, $staff, $offer)[$first->id]['conversation'])->not->toBe(amRows($this, $staff, $other)[$second->id]['conversation']);
});

it('refuses other clubs, other players and guests, and shows them no applicant', function () {
    [, $staff, , $offer] = amSetup();
    $application = Application::submit(amAdult(), $offer);

    $otherClub = Club::factory()->verified()->create();
    $otherStaff = User::factory()->club()->create();
    $otherClub->members()->attach($otherStaff->id, ['member_role' => 'owner']);
    $this->actingAs($otherStaff)->post(route('messages.application', $application))->assertNotFound();
    $this->actingAs($otherStaff)->get(route('club_offers', ['offer' => $offer->id]))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('applicants', null)->where('selectedId', null));

    $player = amAdult();
    $this->actingAs($player)->post(route('messages.application', $application))->assertNotFound();
    $this->actingAs($player)->get(route('club_offers', ['offer' => $offer->id]))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('mode', 'other')->where('applicants', null));

    auth()->logout();
    $this->post(route('messages.application', $application))->assertRedirect(route('login'));
    $this->get(route('club_offers', ['offer' => $offer->id]))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('mode', 'guest')->where('applicants', null));

    expect(Conversation::count())->toBe(0);
});

it('lets the club write to an under-18 applicant only while a parent link counts; the parent gets a copy and replies (B50)', function () {
    [, $staff, , $offer] = amSetup();
    [$minor, $guardian, $link] = amMinor();
    $application = Application::submit($minor, $offer);

    expect(amRows($this, $staff, $offer)[$application->id])->toBe(['conversation' => null, 'block' => null]);
    $this->actingAs($staff)->post(route('messages.application', $application), ['body' => 'Thanks for applying.'])->assertSessionHasNoErrors();
    $conversation = Conversation::sole();
    expect($conversation->participants()->where('user_id', $guardian->id)->value('role'))->toBe(ConversationParticipant::GUARDIAN);
    // The parent replies as themselves (decisions.md 2026-12-30 "Messages: guardians reply").
    $this->actingAs($guardian)->post(route('messages.send', $conversation), ['body' => 'Hi'])->assertSessionHasNoErrors();
    expect($conversation->messages()->latest('id')->first()->by_guardian)->toBeTrue();

    // The link is put on hold: no more writing, the old messages stay readable from the list.
    $link->forceFill(['on_hold_at' => now()])->save();
    expect(amRows($this, $staff, $offer)[$application->id])->toBe(['conversation' => $conversation->id, 'block' => 'guardian_required']);
    $this->actingAs($staff)->post(route('messages.application', $application), ['body' => 'Still there?'])
        ->assertSessionHasErrors(['message' => 'messages.errors.guardian_required']);
    $this->actingAs($staff)->get(route('messages', ['c' => $conversation->id]))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('thread.id', $conversation->id)->where('thread.block', 'guardian_required'));
    expect($conversation->messages()->count())->toBe(2); // the club's and the parent's
});

it('explains why an under-18 applicant without a counting parent link cannot be messaged, and starts nothing', function () {
    [, $staff, , $offer] = amSetup();
    [$minor, , $link] = amMinor();
    $application = Application::submit($minor, $offer);
    // Consent withdrawn after applying.
    $link->delete();

    expect(amRows($this, $staff, $offer)[$application->id])->toBe(['conversation' => null, 'block' => 'guardian_required']);
    $this->actingAs($staff)->post(route('messages.application', $application), ['body' => 'Hello'])
        ->assertSessionHasErrors(['message' => 'messages.errors.guardian_required']);
    expect(Conversation::count())->toBe(0);
});

it('explains a suspended applicant, a suspended staff member and a money report; an unverified club is refused', function () {
    [$club, $staff, $colleague, $offer] = amSetup();
    $suspendedPlayer = amAdult();
    $suspendedApplication = Application::submit($suspendedPlayer, $offer);
    $application = Application::submit(amAdult(), $offer);
    $suspendedPlayer->forceFill(['status' => 'suspended'])->save();

    $rows = amRows($this, $staff, $offer);
    expect($rows[$suspendedApplication->id]['block'])->toBe('unavailable')
        ->and($rows[$application->id]['block'])->toBeNull();
    $this->actingAs($staff)->post(route('messages.application', $suspendedApplication))
        ->assertSessionHasErrors(['message' => 'messages.errors.unavailable']);

    $colleague->forceFill(['status' => 'suspended'])->save();
    expect(amRows($this, $colleague, $offer)[$application->id]['block'])->toBe('suspended');
    $this->actingAs($colleague)->post(route('messages.application', $application))
        ->assertSessionHasErrors(['message' => 'messages.errors.suspended']);

    // B117: the offer is hidden after an "asks for money" report: "under review" (shown once above the list).
    Report::create(['reporter_id' => amAdult()->id, 'type' => 'asks_for_money', 'reportable_type' => $offer->getMorphClass(), 'reportable_id' => $offer->id]);
    expect($offer->fresh()->status)->toBe('hidden')
        ->and(amRows($this, $staff, $offer)[$application->id])->toBe(['conversation' => null, 'block' => 'under_review']);
    $this->actingAs($staff)->post(route('messages.application', $application))
        ->assertSessionHasErrors(['message' => 'messages.errors.under_review']);

    // The club loses its verification: the list is hidden and the endpoint refuses the club side.
    $club->forceFill(['verification_status' => 'pending'])->save();
    $this->actingAs($staff)->post(route('messages.application', $application))
        ->assertSessionHasErrors(['message' => 'messages.errors.club_not_verified']);
    // The applicant can still write to the club (Messages rules for adults).
    $this->actingAs($application->user)->post(route('messages.application', $application), ['body' => 'Hello'])->assertSessionHasNoErrors();
    expect(Conversation::count())->toBe(1);
});

it('never sends the applicants\' email or phone with the Message data', function () {
    [, $staff, , $offer] = amSetup();
    $player = amAdult();
    $player->forceFill(['phone' => '+221771234567'])->save();
    Application::submit($player, $offer);

    $this->actingAs($staff)->get(route('club_offers', ['offer' => $offer->id]))->assertOk()
        ->assertInertia(function (Assert $p) use ($player) {
            $json = json_encode($p->toArray()['props']['applicants']);
            expect($json)->not->toContain($player->email)->not->toContain('771234567');
        });
});

it('tags an under-18 applicant "Under 18: parent copied" only while the parent link counts (2026-12-29)', function () {
    [, $staff, , $offer] = amSetup();
    [$minor, , $link] = amMinor();
    $application = Application::submit($minor, $offer);
    $adultApplication = Application::submit(amAdult(), $offer);
    $applicants = function () use ($staff, $offer) {
        $rows = null;
        $this->actingAs($staff)->get(route('club_offers', ['offer' => $offer->id]))->assertOk()
            ->assertInertia(function (Assert $p) use (&$rows) {
                $rows = $p->toArray()['props']['applicants']['rows'];
            });

        return collect($rows)->mapWithKeys(fn ($r) => [$r['id'] => [$r['applicant']['minor'], $r['applicant']['guardian_copied'], $r['messaging']['block']]])->all();
    };

    expect($applicants())->toEqual([$application->id => [true, true, null], $adultApplication->id => [false, false, null]]);

    // On hold, then ended: no tag; the row's "No message possible" reason explains it.
    $link->forceFill(['on_hold_at' => now()])->save();
    expect($applicants()[$application->id])->toBe([true, false, 'guardian_required']);
    $link->delete();
    expect($applicants()[$application->id])->toBe([true, false, 'guardian_required']);
});
