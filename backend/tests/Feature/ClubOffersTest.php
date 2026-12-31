<?php

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Club;
use App\Models\Guardian;
use App\Models\Offer;
use App\Models\PlayerProfile;
use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;
use Inertia\Testing\AssertableInertia as Assert;

/** A club (verified or pending) with one staff member. */
function coClub(bool $verified = true, array $over = []): array
{
    $club = ($verified ? Club::factory()->verified() : Club::factory())->create(['country' => 'BE', ...$over]);
    $staff = User::factory()->club()->create();
    $club->members()->attach($staff->id, ['member_role' => 'owner']);

    return [$club, $staff];
}

function coData(Club $club, array $over = []): array
{
    return array_merge([
        'club_id' => $club->id, 'role' => 'player', 'type' => 'trial', 'position' => 'striker', 'country' => 'BE',
        'city' => 'Liège', 'level' => 'second_tier', 'league' => 'Challenger Pro League', 'age_min' => 18, 'age_max' => 23,
        'requirement' => null, 'description' => 'Open trial for strikers at our training centre, two days in March.',
        'deadline' => now()->addDays(20)->toDateString(), 'free_trial_declared' => true, 'is_womens' => false, 'publish' => true,
    ], $over);
}

function coOffer(Club $club, string $status = 'published', array $over = []): Offer
{
    $offer = Offer::factory()->create(['club_id' => $club->id, ...$over]);
    if ($status === 'published') {
        $offer->publish();
    } elseif ($status !== 'draft') {
        $offer->forceFill(['status' => $status])->save();
    }

    return $offer->fresh();
}

function coProps($test, ?User $user, array $query = []): array
{
    $out = null;
    ($user ? $test->actingAs($user) : $test)->get(route('club_offers', $query))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $p->component('club-offers/index');
            $out = $p->toArray()['props'];
        });

    return $out;
}

function coPlayer(int $age = 20): User
{
    return PlayerProfile::factory()->aged($age)->create(['position' => 'striker'])->user->fresh();
}

it('renders the page per role', function () {
    [$club, $staff] = coClub();
    $mine = coOffer($club);
    $draft = coOffer($club, 'draft');
    $other = coOffer(coClub()[0]);

    expect(coProps($this, null)['mode'])->toBe('guest')
        ->and(coProps($this, coPlayer())['mode'])->toBe('other');

    $props = coProps($this, $staff);
    expect($props['mode'])->toBe('club')
        ->and(collect($props['offers'])->pluck('id')->sort()->values()->all())->toBe(collect([$mine->id, $draft->id])->sort()->values()->all())
        ->and(collect($props['offers'])->pluck('id'))->not->toContain($other->id)
        ->and(collect($props['offers'])->firstWhere('id', $draft->id)['state'])->toBe('draft')
        ->and(collect($props['offers'])->firstWhere('id', $mine->id)['state'])->toBe('open');
});

it('lets a verified club post an offer that goes on the board', function () {
    [$club, $staff] = coClub();

    $this->actingAs($staff)->post(route('club_offers.store'), coData($club))->assertSessionHasNoErrors()->assertRedirect();

    $offer = Offer::firstWhere('club_id', $club->id);
    expect($offer->status)->toBe('published')
        ->and($offer->created_by)->toBe($staff->id)
        ->and($offer->city)->toBe('Liège')
        ->and(Offer::publiclyVisible()->whereKey($offer->id)->exists())->toBeTrue()
        ->and(AuditLog::where('action', 'offer.published')->where('target_id', $offer->id)->value('actor_id'))->toBe($staff->id);

    // On the Opportunities board, with its description.
    $this->get(route('opportunities'))->assertInertia(fn (Assert $p) => $p
        ->where('offers', fn ($offers) => collect($offers)->contains(fn ($o) => $o['id'] === $offer->id
            && $o['description'] === 'Open trial for strikers at our training centre, two days in March.')));
});

it('saves an incomplete draft but needs the free-trial declaration, a deadline and a description to publish', function () {
    [$club, $staff] = coClub();

    $this->actingAs($staff)->post(route('club_offers.store'), coData($club, ['free_trial_declared' => false, 'deadline' => null, 'description' => '']))
        ->assertSessionHasErrors([
            'free_trial_declared' => 'club_offers.errors.free_trial',
            'deadline' => 'club_offers.errors.deadline_missing',
            'description' => 'club_offers.errors.description_required',
        ]);
    expect(Offer::count())->toBe(0);

    $this->actingAs($staff)->post(route('club_offers.store'), coData($club, ['free_trial_declared' => false, 'deadline' => null, 'description' => '', 'publish' => false]))
        ->assertSessionHasNoErrors();
    expect(Offer::first()->status)->toBe('draft');

    $this->actingAs($staff)->post(route('club_offers.store'), coData($club, ['deadline' => now()->subDay()->toDateString()]))
        ->assertSessionHasErrors(['deadline' => 'club_offers.errors.deadline']);
});

it('does not publish or reopen an offer without a description through the Publish/Reopen action (B56)', function () {
    [$club, $staff] = coClub();
    $this->actingAs($staff)->post(route('club_offers.store'), coData($club, ['description' => '', 'publish' => false]))->assertSessionHasNoErrors();
    $draft = Offer::firstOrFail();
    expect(collect(coProps($this, $staff)['offers'])->firstWhere('id', $draft->id)['publish_block'])->toBe('description_required');

    $this->actingAs($staff)->post(route('club_offers.publish', $draft))->assertSessionHasErrors(['offer' => 'club_offers.errors.description_required']);
    expect($draft->fresh()->status)->toBe('draft');

    // A closed offer edited without a description stays closed.
    $closed = coOffer($club, 'closed');
    $this->actingAs($staff)->put(route('club_offers.update', $closed), coData($club, ['description' => ' ', 'publish' => false]))->assertSessionHasNoErrors();
    $this->actingAs($staff)->post(route('club_offers.publish', $closed))->assertSessionHasErrors(['offer' => 'club_offers.errors.description_required']);
    expect($closed->fresh()->status)->toBe('closed');
});

it('lets an unverified club save drafts but never publish', function () {
    [$club, $staff] = coClub(false);

    $this->actingAs($staff)->post(route('club_offers.store'), coData($club))
        ->assertSessionHasErrors(['offer' => 'club_offers.errors.club_not_verified']);
    expect(Offer::count())->toBe(0); // the refused publish leaves nothing behind

    $this->actingAs($staff)->post(route('club_offers.store'), coData($club, ['publish' => false]))->assertSessionHasNoErrors();
    $offer = Offer::firstWhere('club_id', $club->id);
    expect($offer->status)->toBe('draft');

    $this->actingAs($staff)->post(route('club_offers.publish', $offer))->assertSessionHasErrors(['offer' => 'club_offers.errors.club_not_verified']);
    expect($offer->fresh()->status)->toBe('draft');

    $row = collect(coProps($this, $staff)['offers'])->firstWhere('id', $offer->id);
    expect($row['can_publish'])->toBeTrue()->and($row['publish_block'])->toBe('club_not_verified');
});

it('keeps role, type and position consistent', function () {
    [$club, $staff] = coClub();

    $this->actingAs($staff)->post(route('club_offers.store'), coData($club, ['role' => 'coach', 'type' => 'trial', 'position' => 'assistant_coach']))
        ->assertSessionHasErrors(['type' => 'club_offers.errors.type_role']);
    $this->actingAs($staff)->post(route('club_offers.store'), coData($club, ['role' => 'player', 'type' => 'trial', 'position' => 'assistant_coach']))
        ->assertSessionHasErrors(['position' => 'club_offers.errors.type_role']);
    $this->actingAs($staff)->post(route('club_offers.store'), coData($club, ['role' => 'coach', 'type' => 'coaching_job', 'position' => 'fitness_coach', 'age_min' => null, 'age_max' => null]))
        ->assertSessionHasNoErrors();
    expect(Offer::firstWhere('role', 'coach')->status)->toBe('published');
});

it('closes, reopens, edits and deletes only through the club rules', function () {
    [$club, $staff] = coClub();
    $offer = coOffer($club);

    $this->actingAs($staff)->post(route('club_offers.close', $offer))->assertSessionHasNoErrors();
    expect($offer->fresh()->status)->toBe('closed')
        ->and(Offer::publiclyVisible()->whereKey($offer->id)->exists())->toBeFalse();
    // A closed offer can't be closed again or deleted.
    $this->actingAs($staff)->post(route('club_offers.close', $offer))->assertSessionHasErrors(['offer' => 'club_offers.errors.not_published']);
    $this->actingAs($staff)->delete(route('club_offers.destroy', $offer))->assertSessionHasErrors(['offer' => 'club_offers.errors.not_a_draft']);
    expect(Offer::find($offer->id))->not->toBeNull();

    $this->actingAs($staff)->post(route('club_offers.publish', $offer))->assertSessionHasNoErrors();
    expect($offer->fresh()->status)->toBe('published')
        ->and(AuditLog::where('action', 'offer.reopened')->where('target_id', $offer->id)->exists())->toBeTrue();

    // Editing a published offer keeps it on the board.
    $this->actingAs($staff)->put(route('club_offers.update', $offer), coData($club, ['position' => 'winger', 'publish' => false]))->assertSessionHasNoErrors();
    expect($offer->fresh()->position)->toBe('winger')->and($offer->fresh()->status)->toBe('published');
    // ...and still needs the publishing rules.
    $this->actingAs($staff)->put(route('club_offers.update', $offer), coData($club, ['free_trial_declared' => false]))
        ->assertSessionHasErrors(['free_trial_declared' => 'club_offers.errors.free_trial']);

    $draft = coOffer($club, 'draft');
    $this->actingAs($staff)->delete(route('club_offers.destroy', $draft))->assertSessionHasNoErrors();
    expect(Offer::find($draft->id))->toBeNull();
});

it('reopens a closed offer whose deadline passed only after the date is changed', function () {
    [$club, $staff] = coClub();
    $offer = coOffer($club, 'closed', ['deadline' => now()->addDay()->toDateString()]);
    $this->travel(3)->days();

    $this->actingAs($staff)->post(route('club_offers.publish', $offer))->assertSessionHasErrors(['offer' => 'club_offers.errors.deadline_passed']);
    $this->actingAs($staff)->put(route('club_offers.update', $offer), coData($club, ['deadline' => now()->addDays(10)->toDateString(), 'publish' => true]))
        ->assertSessionHasNoErrors();
    expect($offer->fresh()->status)->toBe('published');
});

it('refuses other clubs, other roles and guests', function () {
    [$club] = coClub();
    $offer = coOffer($club);
    [, $otherStaff] = coClub();

    $this->post(route('club_offers.store'), coData($club))->assertRedirect(); // guest: sign-in
    $this->actingAs($otherStaff)->post(route('club_offers.close', $offer))->assertNotFound();
    $this->actingAs($otherStaff)->put(route('club_offers.update', $offer), coData($club))->assertNotFound();
    $this->actingAs($otherStaff)->delete(route('club_offers.destroy', $offer))->assertNotFound();
    $this->actingAs($otherStaff)->post(route('club_offers.store'), coData($club))->assertSessionHasErrors(['club_id' => 'club_offers.errors.invalid']);
    $this->actingAs(coPlayer())->post(route('club_offers.store'), coData($club))->assertForbidden();
    expect($offer->fresh()->status)->toBe('published')->and(Offer::count())->toBe(1);

    $suspended = User::factory()->club()->suspended()->create();
    $club->members()->attach($suspended->id, ['member_role' => 'staff']);
    $this->actingAs($suspended)->post(route('club_offers.close', $offer))->assertForbidden();
});

it('keeps moderated offers locked, but lets a re-verified club reopen offers hidden by the lost verification (Q11)', function () {
    [$club, $staff] = coClub();
    $admin = User::factory()->admin()->create();
    $moderated = coOffer($club);
    $moderated->hide($admin, 'reported_asks_for_money');

    $this->actingAs($staff)->post(route('club_offers.publish', $moderated))->assertSessionHasErrors(['offer' => 'club_offers.errors.under_review']);
    $this->actingAs($staff)->put(route('club_offers.update', $moderated), coData($club))->assertSessionHasErrors(['offer' => 'club_offers.errors.under_review']);
    expect($moderated->fresh()->status)->toBe('hidden');

    $offer = coOffer($club);
    $club->unverify($admin);
    expect($offer->fresh()->status)->toBe('hidden');
    $states = collect(coProps($this, $staff)['offers'])->pluck('state', 'id');
    expect($states[$offer->id])->toBe('hidden_club')->and($states[$moderated->id])->toBe('under_review');
    $this->actingAs($staff)->post(route('club_offers.publish', $offer))->assertSessionHasErrors(['offer' => 'club_offers.errors.club_not_verified']);

    $club->verify($admin);
    $this->actingAs($staff)->post(route('club_offers.publish', $offer))->assertSessionHasNoErrors();
    expect($offer->fresh()->status)->toBe('published')->and($moderated->fresh()->status)->toBe('hidden');
});

it('shows the applicants of an offer with their match and lets the club decide, with a bell to the player and guardian', function () {
    [$club, $staff] = coClub();
    $offer = coOffer($club, 'published', ['position' => 'striker', 'age_min' => 16, 'age_max' => 23]);
    $minor = coPlayer(16);
    $guardian = User::factory()->create(['role' => 'player']);
    Guardian::factory()->create(['guardian_user_id' => $guardian->id, 'minor_user_id' => $minor->id]);
    $adult = coPlayer(21);
    $a1 = Application::submit($minor, $offer, 'Hello, I would like to come.');
    $a2 = Application::submit($adult, $offer);

    $props = coProps($this, $staff, ['offer' => $offer->id]);
    $rows = collect($props['applicants']['rows']);
    expect($props['applicants']['allowed'])->toBeTrue()
        ->and($rows->pluck('id')->sort()->values()->all())->toBe([$a1->id, $a2->id])
        ->and($rows->firstWhere('id', $a1->id)['applicant']['minor'])->toBeTrue()
        ->and($rows->firstWhere('id', $a1->id)['message'])->toBe('Hello, I would like to come.')
        ->and($rows->firstWhere('id', $a2->id)['match'])->toBeGreaterThan(0)
        ->and(collect($props['offers'])->firstWhere('id', $offer->id)['new_applications'])->toBe(2);

    $this->actingAs($staff)->patch(route('club_offers.decide', $a1), ['status' => 'seen'])->assertSessionHasNoErrors();
    $decisions = ['notifications.application_trial_offered', 'notifications.application_contract', 'notifications.application_declined'];
    expect(DatabaseNotification::whereIn('type', $decisions)->count())->toBe(0);

    $this->actingAs($staff)->patch(route('club_offers.decide', $a1), ['status' => 'trial_offered'])->assertSessionHasNoErrors();
    $this->actingAs($staff)->patch(route('club_offers.decide', $a1), ['status' => 'trial_offered'])->assertSessionHasNoErrors();
    expect($a1->fresh()->status)->toBe('trial_offered')
        ->and($a1->statusHistory()->pluck('to_status')->all())->toBe(['sent', 'seen', 'trial_offered'])
        ->and($minor->notifications()->where('type', 'notifications.application_trial_offered')->count())->toBe(1)
        ->and($guardian->notifications()->where('type', 'notifications.application_trial_offered')->count())->toBe(1)
        ->and($minor->notifications()->first()->data['offer_id'])->toBe($offer->id);

    // A change of mind leaves one unread bell.
    $this->actingAs($staff)->patch(route('club_offers.decide', $a1), ['status' => 'declined'])->assertSessionHasNoErrors();
    expect($minor->notifications()->whereIn('type', $decisions)->pluck('type')->all())->toBe(['notifications.application_declined']);

    // The applicant's tracker follows (My applications).
    $this->actingAs($adult)->get(route('opportunities'))->assertInertia(fn (Assert $p) => $p->where('applications.0.status', 'sent'));

    $this->actingAs($staff)->patch(route('club_offers.decide', $a2), ['status' => 'sent'])->assertSessionHasErrors(['status' => 'club_offers.errors.invalid']);
    [, $otherStaff] = coClub();
    $this->actingAs($otherStaff)->patch(route('club_offers.decide', $a2), ['status' => 'declined'])->assertNotFound();
    $this->actingAs($adult)->patch(route('club_offers.decide', $a2), ['status' => 'declined'])->assertForbidden();
    expect($a2->fresh()->status)->toBe('sent');

    // The club can open a conversation from the application.
    $this->actingAs($staff)->post(route('messages.application', $a2))->assertRedirect();
});

it('hides applicants while the club is not verified', function () {
    [$club, $staff] = coClub();
    $offer = coOffer($club);
    $application = Application::submit(coPlayer(), $offer);
    $club->forceFill(['verification_status' => 'pending'])->save();

    $props = coProps($this, $staff, ['offer' => $offer->id]);
    expect($props['applicants'])->toBe(['allowed' => false, 'rows' => [], 'messaging_blocked' => false]);
    $this->actingAs($staff)->patch(route('club_offers.decide', $application), ['status' => 'declined'])
        ->assertSessionHasErrors(['application' => 'club_offers.errors.club_not_verified']);
});

it('links the club Home to the page and suggests a first offer', function () {
    [$club, $staff] = coClub();

    $this->actingAs($staff)->get('/')->assertInertia(fn (Assert $p) => $p
        ->where('counters.0.page', 'club_offers')
        ->where('clubHasPosted', false)
        ->where('nextSteps', fn ($steps) => collect($steps)->contains(fn ($s) => $s['key'] === 'home.steps.post_offer' && $s['page'] === 'club_offers')));

    // A draft is not a posted offer: still "first".
    coOffer($club, 'draft');
    $this->actingAs($staff)->get('/')->assertInertia(fn (Assert $p) => $p
        ->where('nextSteps', fn ($steps) => collect($steps)->contains('key', 'home.steps.post_offer')));

    $offer = coOffer($club);
    $this->actingAs($staff)->get('/')->assertInertia(fn (Assert $p) => $p
        ->where('nextSteps', fn ($steps) => ! collect($steps)->contains('key', 'home.steps.post_offer')
            && ! collect($steps)->contains('key', 'home.steps.post_another_offer')));

    // Posted before, now closed (or expired): "Post an offer", no longer "first".
    $offer->closeByClub($staff);
    $this->actingAs($staff)->get('/')->assertInertia(fn (Assert $p) => $p
        ->where('clubHasPosted', true)
        ->where('nextSteps', fn ($steps) => ! collect($steps)->contains('key', 'home.steps.post_offer')
            && collect($steps)->contains(fn ($s) => $s['key'] === 'home.steps.post_another_offer' && $s['page'] === 'club_offers' && $s['query'] === ['new' => 1])));
    $offer->publishByClub($staff);
    $offer->forceFill(['deadline' => today()->subDay()])->saveQuietly(); // expired by date, still "published"
    $this->actingAs($staff)->get('/')->assertInertia(fn (Assert $p) => $p
        ->where('nextSteps', fn ($steps) => collect($steps)->contains('key', 'home.steps.post_another_offer')));

    $page = collect(json_decode(file_get_contents(base_path('routes/pages.json')), true))->firstWhere('id', 'club_offers');
    expect($page)->toMatchArray(['path' => '/my-offers', 'built' => true, 'clubOnly' => true]);
});

it('has every My posted offers text in all 8 languages, and the B55 texts no longer say "first"', function () {
    $dir = base_path('../packages/shared/src/i18n/locales');
    $keys = ['nav.club_offers', 'pages.club_offers.title', 'pages.club_offers.subtitle', 'home.steps.post_offer', 'home.steps.post_another_offer', 'home.your_offers_empty_again',
        'notifications.application_trial_offered', 'notifications.application_contract', 'notifications.application_declined'];
    foreach (['draft', 'open', 'expired', 'club_not_verified', 'closed', 'hidden_club', 'under_review', 'removed'] as $s) {
        array_push($keys, "club_offers.state.$s", "club_offers.state_note.$s");
    }
    foreach (['required', 'description_required', 'deadline_missing', 'deadline_passed', 'deadline', 'free_trial', 'free_trial_not_declared', 'type_role',
        'too_long', 'age_range', 'invalid', 'role_locked', 'club_not_verified', 'removed', 'under_review', 'already_published', 'not_published', 'not_a_draft'] as $e) {
        $keys[] = "club_offers.errors.$e";
    }
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $messages = json_decode(file_get_contents("$dir/$lang.json"), true);
        expect(array_values(array_filter($keys, fn ($k) => ! isset($messages[$k]))))->toBe([], "$lang is missing keys");
    }
    $en = json_decode(file_get_contents("$dir/en.json"), true);
    expect($en['messages.note'])->not->toContain('first')
        ->and($en['messages.errors.date_of_birth_required'])->not->toContain('first');
});

it('puts the free-offer declaration\'s error right after its box, so the box is linked to it (B312)', function () {
    $page = file_get_contents(resource_path('js/pages/club-offers/index.tsx'));
    // InputError links the error to the last field before it in the same block: the checkbox, not the buttons.
    expect($page)->toMatch("#onChange=\\{\\(e\\) => form\\.setData\\('free_trial_declared', e\\.target\\.checked\\)\\}[\\s\\S]{0,300}</label>\\s*<FieldError message=\\{errors\\.free_trial_declared\\} />#")
        ->not->toContain('errors.free_trial_declared ?? errors.offer');
});
