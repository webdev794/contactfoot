<?php

use App\Models\AgentProfile;
use App\Models\Application;
use App\Models\Club;
use App\Models\Guardian;
use App\Models\Offer;
use App\Models\PlayerProfile;
use App\Models\Report;
use App\Models\SponsorProfile;
use App\Models\TrialDay;
use App\Models\TrialDayRegistration;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

// Administration part 2b, small items (decisions.md 2026-12-24): report descriptions saved cleaned in one place (the
// Report model); the players who applied to an offer, or registered for a trial day, that the Contactfoot team removed
// get a bell (never the reason), their guardians one naming the child; the admin's Home opens the console tab where the
// work waits.

function aloPlayer(int $age = 21, string $name = 'Ama Player'): User
{
    $user = PlayerProfile::factory()->aged($age)->create(['position' => 'striker', 'name' => $name])->user;
    $user->forceFill(['name' => $name])->save();

    return $user->fresh();
}

/** A child of 15 who may apply (a consented guardian) and that guardian. */
function aloChild(string $name = 'Kofi Mensah'): array
{
    $child = aloPlayer(15, $name);
    $guardian = User::factory()->create(['role' => 'player', 'name' => 'Akosua Mensah']);
    $link = Guardian::factory()->create(['minor_user_id' => $child->id, 'guardian_user_id' => $guardian->id, 'consent_at' => now()->subDays(3)]);

    return [$child, $guardian, $link];
}

function aloClub(): Club
{
    return Club::factory()->verified()->create(['name' => 'SK Testvik', 'country' => 'NO']);
}

/** The bells of one type (notifications.<key>) $user received, oldest first. */
function aloBells(User $user, string $key): array
{
    return $user->notifications()->where('type', 'notifications.'.$key)->reorder('id')->get()->map(fn ($n) => $n->data)->all();
}

it('saves report descriptions cleaned whatever page sends them: no direction or invisible characters, line breaks kept', function () {
    $player = aloPlayer();
    $report = Report::create([
        'reporter_id' => $player->id, 'type' => 'other', 'subject' => 'Agent K.',
        'description' => "  \u{202E}Asks\u{200B} money\u{2066}\nby Wave\u{FEFF}\r\n\tthen\u{00AD} more\u{2069}  ",
    ]);
    expect($report->fresh()->description)->toBe("Asks money\nby Wave\r\n\tthen more")
        ->and(Report::create(['reporter_id' => $player->id, 'type' => 'other', 'subject' => 'Agent L.', 'description' => "\u{200B}\u{202E} \u{2066}\n"])->fresh()->description)->toBeNull()
        ->and(Report::create(['reporter_id' => $player->id, 'type' => 'other', 'subject' => 'Agent M.'])->fresh()->description)->toBeNull()
        ->and(Report::cleanDescription("مرحبا\u{200F} بكم"))->toBe('مرحبا بكم');

    // Contactfoot Protect needs a description: nothing visible left is none.
    $this->actingAs($player)->from(route('protect'))->post(route('protect.report'), [
        'type' => 'other', 'subject' => 'Agent N.', 'description' => "\u{200B}\u{202E}\u{2060}",
    ])->assertSessionHasErrors(['description' => 'protect.errors.description']);
    $this->actingAs($player)->from(route('protect'))->post(route('protect.report'), [
        'type' => 'asks_for_money', 'subject' => 'Agent N.', 'description' => "He asked\u{202E} 300,000 F\nby Wave.",
    ])->assertSessionHasNoErrors();
    expect(Report::where('subject', 'Agent N.')->sole()->description)->toBe("He asked 300,000 F\nby Wave.");
});

it('tells the players who applied, and their guardians, that Contactfoot removed the offer, without the reason', function () {
    $admin = User::factory()->admin()->create();
    $club = aloClub();
    $offer = Offer::factory()->published()->create(['club_id' => $club->id, 'position' => 'striker', 'type' => 'trial', 'age_min' => 15, 'age_max' => 25]);
    $adult = aloPlayer(21);
    [$child, $guardian, $link] = aloChild();
    $other = User::factory()->create(['role' => 'player', 'name' => 'Second Guardian']);
    $otherLink = Guardian::factory()->create(['minor_user_id' => $child->id, 'guardian_user_id' => $other->id, 'consent_at' => now()->subDay()]);
    Application::submit($adult, $offer);
    Application::submit($child, $offer);
    $outsider = aloPlayer(22, 'Did Not Apply');

    $offer->remove($admin, 'asks_for_money');
    expect($offer->fresh()->status)->toBe('removed')
        ->and(aloBells($adult, 'offer_removed'))->toBe([[
            'key' => 'notifications.offer_removed', 'params' => ['what' => 'positions.striker', 'club' => 'SK Testvik'], 'offer_id' => $offer->id,
        ]])
        ->and(aloBells($child, 'offer_removed'))->toHaveCount(1)
        ->and(aloBells($guardian, 'offer_ward_removed'))->toBe([[
            'key' => 'notifications.offer_ward_removed', 'params' => ['what' => 'positions.striker', 'club' => 'SK Testvik', 'name' => 'Kofi Mensah'],
            'offer_id' => $offer->id, 'ward_id' => $child->id,
        ]])
        ->and(aloBells($other, 'offer_ward_removed'))->toHaveCount(1)
        ->and($outsider->notifications()->count())->toBe(0)
        ->and(json_encode($adult->notifications()->sole()->data))->not->toContain('asks_for_money');
    $this->actingAs($adult)->getJson(route('notifications.index'))->assertOk()
        ->assertJsonPath('items.0.key', 'notifications.offer_removed')
        ->assertJsonPath('items.0.href', route('opportunities', ['offer' => $offer->id]));

    // Already removed: no second bell.
    $offer->remove($admin);
    expect(aloBells($adult, 'offer_removed'))->toHaveCount(1)->and(aloBells($guardian, 'offer_ward_removed'))->toHaveCount(1);

    // The bells naming the child go with the guardian link, and with the child's account.
    $otherLink->end($child);
    expect(aloBells($other, 'offer_ward_removed'))->toBe([]);
    $child->delete();
    expect(aloBells($guardian, 'offer_ward_removed'))->toBe([])->and(aloBells($adult, 'offer_removed'))->toHaveCount(1);
    expect($link->fresh())->toBeNull();
});

it('tells the players registered for a trial day, and their guardians, that Contactfoot removed it', function () {
    $admin = User::factory()->admin()->create();
    $day = new TrialDay([
        'club_id' => aloClub()->id, 'title' => 'Open trial day', 'city' => 'Bergen', 'country' => 'NO',
        'event_date' => now()->addDays(10)->toDateString(), 'start_time' => '09:00', 'age_min' => 15, 'age_max' => 24,
        'capacity' => 20, 'description' => 'Two sessions and a match.', 'free_trial_declared' => true,
    ]);
    $day->save();
    $adult = aloPlayer(21);
    [$child, $guardian] = aloChild();
    $withdrawn = aloPlayer(22, 'Changed Mind');
    TrialDayRegistration::register($adult, $day);
    TrialDayRegistration::register($child, $day);
    TrialDayRegistration::register($withdrawn, $day)->withdraw();

    $day->remove($admin, 'asks_for_money');
    $params = ['title' => 'Open trial day', 'club' => 'SK Testvik', 'city' => 'Bergen', 'date' => $day->event_date->toDateString()];
    expect($day->fresh()->status)->toBe('removed')
        ->and(aloBells($adult, 'trial_day_removed'))->toBe([['key' => 'notifications.trial_day_removed', 'params' => $params, 'trial_day_id' => $day->id]])
        ->and(aloBells($child, 'trial_day_removed'))->toHaveCount(1)
        ->and(aloBells($guardian, 'trial_day_ward_removed'))->toBe([[
            'key' => 'notifications.trial_day_ward_removed', 'params' => [...$params, 'name' => 'Kofi Mensah'], 'trial_day_id' => $day->id, 'ward_id' => $child->id,
        ]])
        ->and(aloBells($withdrawn, 'trial_day_removed'))->toBe([]);

    $day->remove($admin);
    expect(aloBells($adult, 'trial_day_removed'))->toHaveCount(1);
    $child->delete();
    expect(aloBells($guardian, 'trial_day_ward_removed'))->toBe([]);
});

it('opens the console tab where the work waits from the admin\'s Home', function () {
    $admin = User::factory()->admin()->create();
    Club::factory()->create(['verification_status' => 'pending']);
    $agent = User::factory()->create(['role' => 'agent', 'name' => 'Karim Benali']);
    AgentProfile::create(['user_id' => $agent->id, 'country' => 'MA', 'work_countries' => ['FR'], 'languages' => ['fr'], 'licence_number' => 'L-1', 'licence_body' => 'FIFA', 'listed' => true]);
    $sponsor = User::factory()->create(['role' => 'sponsor']);
    SponsorProfile::create(['user_id' => $sponsor->id, 'name' => 'Atlas Sportswear', 'kind' => 'kit_supplier', 'country' => 'MA', 'offer' => 'Full kit for 20 players.', 'listed' => true]);
    $player = aloPlayer();
    Report::create(['reporter_id' => $player->id, 'type' => 'fake_club', 'subject' => 'FC Nowhere', 'description' => 'No such club.']);
    [, , $link] = aloChild();
    $link->forceFill(['on_hold_at' => now()])->save();

    $props = null;
    $this->actingAs($admin)->get(route('home'))->assertOk()->assertInertia(function (Assert $p) use (&$props) {
        $p->component('home');
        $props = $p->toArray()['props'];
    });
    expect($props['nextSteps'])->toBe([
        ['key' => 'home.steps.verify_clubs', 'params' => ['count' => 1], 'page' => 'admin', 'route' => 'admin'],
        ['key' => 'home.steps.check_profiles', 'params' => ['count' => 2], 'page' => 'admin', 'route' => 'admin'],
        ['key' => 'home.steps.check_reports', 'params' => ['count' => 1], 'page' => 'admin', 'route' => 'admin.reports'],
        ['key' => 'home.steps.check_guardian_links', 'params' => ['count' => 1], 'page' => 'admin', 'route' => 'admin.guardians'],
        ['key' => 'home.steps.review_sponsor_texts', 'params' => ['count' => 1], 'page' => 'admin', 'route' => 'admin.sponsor_texts'],
    ])
        ->and(collect($props['counters'])->firstWhere('key', 'home.counters.open_reports'))
        ->toBe(['key' => 'home.counters.open_reports', 'value' => 1, 'page' => 'admin', 'route' => 'admin.reports'])
        ->and(collect($props['counters'])->firstWhere('key', 'home.counters.clubs_to_verify'))->not->toHaveKey('route');

    // Nothing waiting: no admin step.
    Club::query()->update(['verification_status' => 'verified']);
    Report::query()->update(['status' => 'resolved']);
    $link->forceFill(['on_hold_at' => null])->save();
    AgentProfile::query()->update(['licence_checked_at' => now()]);
    $sponsor->forceFill(['status' => 'suspended'])->save();
    $this->actingAs($admin)->get(route('home'))->assertOk()->assertInertia(fn (Assert $p) => $p->where('nextSteps', []));
});
