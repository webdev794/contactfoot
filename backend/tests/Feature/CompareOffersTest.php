<?php

use App\Models\CoachProfile;
use App\Models\Guardian;
use App\Models\Offer;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Services\Codes;
use App\Services\OfferBoard;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

// Data › Compare offers: public, rule-based comparison of up to three offers (not AI). The score, the warnings and the
// strongest offer are computed in the browser only (packages/shared/src/compareOffers.ts, unit tests in
// compareOffers.test.ts): the page gets the hero numbers, the code lists and a few facts about the viewer's own account
// (under 18 by date of birth, no date of birth, parent whose link counts, own country), and nothing typed is ever sent
// or stored.

function compareOffersPageProps($test, ?User $user): array
{
    $out = null;
    ($user ? $test->actingAs($user) : $test)->get(route('compare_offers'))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $p->component('compare-offers/index');
            $out = $p->toArray()['props'];
        });

    return $out;
}

it('is public for guests and every role, with the menu link built', function (?string $role) {
    $user = $role ? User::factory()->role($role)->create() : null;
    $props = compareOffersPageProps($this, $user);

    expect($props['stats'])->toBe(OfferBoard::heroStats())
        ->and($props['viewer'])->toBe([
            'signedIn' => $user !== null,
            'minor' => false,
            // Players and coaches without a passport date of birth are told the box is theirs to tick.
            'noBirthDate' => in_array($role, ['player', 'coach'], true),
            'guardian' => false,
            'homeCountry' => null,
        ])
        ->and($props['options']['levels'])->toBe(Codes::list('value_league_levels'))
        ->and($props['options']['continents'])->toBe(Codes::list('continents'))
        ->and($props['options']['countries'])->toHaveCount(count(Codes::entries('countries')))
        ->and(array_keys($props['options']['countries'][0]))->toBe(['code', 'continent']);
    // Data › Compare offers is no longer a "Coming soon" page.
    expect(Route::has('pages.compare_offers'))->toBeFalse();
})->with([null, 'player', 'coach', 'club', 'academy', 'agent', 'scout', 'photographer', 'sponsor', 'admin']);

it('shows the site-wide hero numbers', function () {
    Offer::factory()->published()->create(['country' => 'NO']);
    $stats = compareOffersPageProps($this, null)['stats'];
    expect($stats)->toBe(OfferBoard::heroStats())->and($stats['open_offers'])->toBe(1)->and($stats['countries_covered'])->toBe(1);
});

it('ticks and locks "I am under 18" for an account under 18 by date of birth', function () {
    $minor = PlayerProfile::factory()->minor(16)->create(['residence_country' => 'SN', 'origin_country' => 'CI'])->user->fresh();
    expect(compareOffersPageProps($this, $minor)['viewer'])->toBe(['signedIn' => true, 'minor' => true, 'noBirthDate' => false, 'guardian' => false, 'homeCountry' => 'SN']);

    // An under-18 coach too (Q17: a coach who gives an under-18 date keeps the minors' protections).
    $coach = CoachProfile::factory()->create(['date_of_birth' => now()->subYears(17)->subDay()->toDateString(), 'origin_country' => 'GH'])->user->fresh();
    expect(compareOffersPageProps($this, $coach)['viewer'])->toMatchArray(['minor' => true, 'noBirthDate' => false, 'homeCountry' => 'GH']);

    // Turning 18 frees the box.
    $adult = PlayerProfile::factory()->aged(18)->create()->user->fresh();
    expect(compareOffersPageProps($this, $adult)['viewer']['minor'])->toBeFalse();
});

it('leaves the box to adults, with their own country from the passport (residence, else origin)', function () {
    $adult = PlayerProfile::factory()->aged(22)->create(['residence_country' => 'FR', 'origin_country' => 'SN'])->user->fresh();
    expect(compareOffersPageProps($this, $adult)['viewer'])->toBe(['signedIn' => true, 'minor' => false, 'noBirthDate' => false, 'guardian' => false, 'homeCountry' => 'FR']);

    $noResidence = PlayerProfile::factory()->aged(25)->create(['residence_country' => null, 'origin_country' => 'ML'])->user->fresh();
    expect(compareOffersPageProps($this, $noResidence)['viewer']['homeCountry'])->toBe('ML');

    $noCountry = PlayerProfile::factory()->aged(25)->create(['residence_country' => null, 'origin_country' => null])->user->fresh();
    expect(compareOffersPageProps($this, $noCountry)['viewer']['homeCountry'])->toBeNull();
});

it('tells a player without a date of birth that the box is theirs to tick', function () {
    $player = PlayerProfile::factory()->create(['date_of_birth' => null, 'residence_country' => 'CM'])->user->fresh();
    expect(compareOffersPageProps($this, $player)['viewer'])->toBe(['signedIn' => true, 'minor' => false, 'noBirthDate' => true, 'guardian' => false, 'homeCountry' => 'CM']);
});

it('tells a parent whose link counts to tick the box for the child, without sending anything about the child (B207)', function () {
    $child = PlayerProfile::factory()->minor(15)->create(['name' => 'Kofi Ward', 'residence_country' => 'GH', 'origin_country' => 'GH'])->user;
    $parent = User::factory()->create(['role' => 'player', 'name' => 'Akosua Parent']);
    $link = Guardian::create(['guardian_user_id' => $parent->id, 'minor_user_id' => $child->id, 'relationship' => 'parent', 'consent_at' => now()]);

    // Q19: a parent whose link counts is an adult without a date of birth: the parent's hint, not "your date of birth".
    $props = compareOffersPageProps($this, $parent->fresh());
    expect($props['viewer'])->toBe(['signedIn' => true, 'minor' => false, 'noBirthDate' => false, 'guardian' => true, 'homeCountry' => null]);
    // The child's country is chosen on the page (B201), never sent: no name, country, date of birth or id of the child.
    $page = json_encode([$props['stats'], $props['viewer'], $props['options']['levels']], JSON_UNESCAPED_UNICODE);
    foreach (['Kofi Ward', $child->email, 'GH', $child->playerProfile->date_of_birth->toDateString(), '"id"'] as $private) {
        expect($page)->not->toContain($private);
    }

    // The link no longer counts (consent withdrawn): a player without a date of birth again.
    $link->update(['consent_at' => null]);
    expect(compareOffersPageProps($this, $parent->fresh())['viewer'])->toMatchArray(['noBirthDate' => true, 'guardian' => false]);
    // The child itself is no parent.
    expect(compareOffersPageProps($this, $child->fresh())['viewer'])->toMatchArray(['minor' => true, 'guardian' => false, 'homeCountry' => 'GH']);
});

it('sends nothing private: no name, email, date of birth or id of anyone', function () {
    $minor = PlayerProfile::factory()->minor(15)->create(['name' => 'Kofi Secret', 'residence_country' => 'GH'])->user;
    $minor->forceFill(['email' => 'kofi.secret@example.com', 'phone' => '+233 55 123 4567'])->save();
    $other = PlayerProfile::factory()->aged(24)->create(['name' => 'Awa Hidden'])->user;
    Offer::factory()->published()->create();

    $props = compareOffersPageProps($this, $minor->fresh());
    $page = json_encode([$props['stats'], $props['viewer'], $props['options']], JSON_UNESCAPED_UNICODE);
    expect(array_keys($props['viewer']))->toBe(['signedIn', 'minor', 'noBirthDate', 'guardian', 'homeCountry'])
        ->and(array_keys($props['stats']))->toBe(['open_offers', 'countries_covered', 'new_today'])
        ->and(array_keys($props['options']))->toBe(['levels', 'countries', 'continents']);
    foreach (['Kofi Secret', 'kofi.secret@example.com', '+233', $minor->playerProfile->date_of_birth->toDateString(), 'Awa Hidden', $other->email, '"id"', 'user_id'] as $private) {
        expect($page)->not->toContain($private);
    }
});

it('has no endpoint: nothing typed on the page can be sent or stored', function () {
    $player = PlayerProfile::factory()->aged(20)->create()->user->fresh();
    // JSON requests (B214): the HTML error page made this test take about 30 s.
    foreach (['postJson', 'putJson', 'patchJson', 'deleteJson'] as $method) {
        $this->actingAs($player)->{$method}('/compare-offers', ['club' => 'SK Nordvik', 'salary' => 1800])->assertStatus(405);
    }
    $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'compare-offers'));
    expect($routes->map(fn ($r) => $r->methods())->values()->all())->toBe([['GET', 'HEAD']])
        ->and($routes->first()->getName())->toBe('compare_offers');
});

it('opens for a suspended account too (read-only tool, nothing to act on)', function () {
    $player = PlayerProfile::factory()->aged(20)->create()->user;
    $player->forceFill(['status' => 'suspended'])->save();
    expect(compareOffersPageProps($this, $player->fresh())['viewer']['signedIn'])->toBeTrue();
});
