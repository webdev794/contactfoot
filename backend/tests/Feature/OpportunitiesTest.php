<?php

use App\Models\Application;
use App\Models\Club;
use App\Models\Guardian;
use App\Models\Media;
use App\Models\Offer;
use App\Models\PlayerProfile;
use App\Models\Report;
use App\Models\User;
use App\Services\Codes;
use Inertia\Testing\AssertableInertia as Assert;

function oppPlayer(int $age = 21, string $position = 'striker'): User
{
    return PlayerProfile::factory()->state(['position' => $position])->aged($age)->create()->user->fresh();
}

function oppOffer(array $attrs = []): Offer
{
    return Offer::factory()->published()->create($attrs);
}

function oppIds(Assert $page): array
{
    return collect($page->toArray()['props']['offers'])->pluck('id')->all();
}

// ---- Board ---------------------------------------------------------------

it('renders the opportunities page instead of coming soon', function () {
    $this->get(route('opportunities'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('opportunities/index')
            ->where('viewer', null)->where('passport', null)->has('applications', 0));
});

it('lists only publicly visible offers', function () {
    $visible = oppOffer();
    $draft = Offer::factory()->create();
    $hidden = oppOffer();
    $hidden->hideBySystem('test');
    $unverifiedClub = Club::factory()->create();
    $lostVerification = oppOffer();
    $lostVerification->club->forceFill(['verification_status' => 'rejected'])->save();

    $this->get(route('opportunities'))->assertInertia(function (Assert $p) use ($visible) {
        expect(oppIds($p))->toBe([$visible->id]);
        $p->where('total', 1)->where('stats.open_offers', 1);
    });
    expect($draft->status)->toBe('draft')->and($unverifiedClub->isVerified())->toBeFalse();
});

it('filters by role, type, country, continent and text', function () {
    $striker = oppOffer(['position' => 'striker', 'type' => 'trial', 'country' => 'BE']);
    $coach = Offer::factory()->forCoaches()->published()->create(['country' => 'MA']);
    $winger = oppOffer(['position' => 'winger', 'type' => 'pro_contract', 'country' => 'BR', 'league' => 'Série C']);

    $ids = fn (array $q) => (function () use ($q) {
        $out = null;
        $this->get(route('opportunities', $q))->assertInertia(function (Assert $p) use (&$out) {
            $out = oppIds($p);
        });
        sort($out);

        return $out;
    })->call($this);

    expect($ids(['role' => 'coach']))->toBe([$coach->id])
        ->and($ids(['type' => 'pro_contract']))->toBe([$winger->id])
        ->and($ids(['country' => 'BE']))->toBe([$striker->id])
        ->and($ids(['continent' => 'africa']))->toBe([$coach->id])
        ->and($ids(['q' => 'série c']))->toBe([$winger->id])
        ->and($ids(['q' => 'Striker']))->toBe([$striker->id])
        ->and($ids(['country' => 'not-a-code']))->toHaveCount(3);
});

it('gives players a match score and ranks by it; other roles get none', function () {
    $player = oppPlayer(21, 'striker');
    $match = oppOffer(['position' => 'striker', 'age_min' => 18, 'age_max' => 25]);
    $other = oppOffer(['position' => 'centre_back', 'age_min' => 30, 'age_max' => 35]);

    $this->actingAs($player)->get(route('opportunities'))->assertInertia(function (Assert $p) use ($match) {
        $offers = $p->toArray()['props']['offers'];
        expect($offers[0]['id'])->toBe($match->id)
            ->and($offers[0]['match'])->toBeGreaterThan($offers[1]['match'])
            ->and($p->toArray()['props']['viewer']['candidate'])->toBeTrue();
    });

    $club = User::factory()->club()->create();
    $this->actingAs($club)->get(route('opportunities'))->assertInertia(function (Assert $p) {
        expect(collect($p->toArray()['props']['offers'])->pluck('match')->filter()->all())->toBe([])
            ->and(collect($p->toArray()['props']['offers'])->pluck('apply_block')->unique()->all())->toBe(['wrong_role']);
    });
    expect($other->exists)->toBeTrue();
});

it('pages the list with "show more"', function () {
    Offer::factory()->published()->count(23)->create();
    $this->get(route('opportunities'))->assertInertia(fn (Assert $p) => $p->has('offers', 20)->where('total', 23));
    $this->get(route('opportunities', ['shown' => 40]))->assertInertia(fn (Assert $p) => $p->has('offers', 23));
});

// ---- Save ----------------------------------------------------------------

it('saves and unsaves a visible offer and filters saved offers', function () {
    $player = oppPlayer();
    $offer = oppOffer();
    oppOffer();

    $this->actingAs($player)->post(route('offers.save', $offer))->assertRedirect();
    $this->actingAs($player)->get(route('opportunities', ['saved' => 1]))->assertInertia(function (Assert $p) use ($offer) {
        expect(oppIds($p))->toBe([$offer->id]);
        $p->where('savedCount', 1)->where('offers.0.saved', true);
    });

    $this->actingAs($player)->delete(route('offers.unsave', $offer))->assertRedirect();
    expect($player->savedOffers()->count())->toBe(0);
});

it('refuses to save hidden offers and asks guests to sign in', function () {
    $player = oppPlayer();
    $draft = Offer::factory()->create();
    $this->actingAs($player)->post(route('offers.save', $draft))->assertNotFound();

    auth()->logout();
    $this->post(route('offers.save', oppOffer()))->assertRedirect(route('login'));
});

// ---- Apply ---------------------------------------------------------------

it('lets an adult player apply with their own video', function () {
    $player = oppPlayer();
    $offer = oppOffer(['position' => 'striker']);
    $video = Media::factory()->create(['user_id' => $player->id]);

    $this->actingAs($player)->post(route('offers.apply', $offer), ['message' => 'Hello', 'media_id' => $video->id])
        ->assertSessionHasNoErrors();

    $app = Application::where('user_id', $player->id)->where('offer_id', $offer->id)->first();
    expect($app)->not->toBeNull()->and($app->media_id)->toBe($video->id);

    $this->actingAs($player)->get(route('opportunities'))
        ->assertInertia(fn (Assert $p) => $p->where('offers.0.applied', true)->has('applications', 1)
            ->where('applications.0.offer_id', $offer->id)->where('applications.0.reached', 0));

    // One application per offer.
    $this->actingAs($player)->post(route('offers.apply', $offer))->assertSessionHasErrors(['apply' => 'already_applied']);
});

it("refuses someone else's video", function () {
    $player = oppPlayer();
    $video = Media::factory()->create();
    $this->actingAs($player)->post(route('offers.apply', oppOffer()), ['media_id' => $video->id])
        ->assertSessionHasErrors(['apply' => 'media_not_owned']);
    expect(Application::count())->toBe(0);
});

it('blocks minors without a guardian and lets them apply once a guardian is linked', function () {
    $minor = oppPlayer(16);
    $offer = oppOffer(['age_min' => 15, 'age_max' => 18]);

    $this->actingAs($minor)->get(route('opportunities'))
        ->assertInertia(fn (Assert $p) => $p->where('offers.0.apply_block', 'guardian_required')->where('viewer.guardian_required', true));
    $this->actingAs($minor)->post(route('offers.apply', $offer))->assertSessionHasErrors(['apply' => 'guardian_required']);
    expect(Application::count())->toBe(0);

    Guardian::factory()->create(['minor_user_id' => $minor->id]);
    $this->actingAs($minor->fresh())->post(route('offers.apply', $offer))->assertSessionHasNoErrors();
    expect(Application::count())->toBe(1);
});

it('refuses applications to offers that are not on the board and from other roles', function () {
    $player = oppPlayer();
    $this->actingAs($player)->post(route('offers.apply', Offer::factory()->create()))->assertSessionHasErrors(['apply' => 'offer_closed']);

    $club = User::factory()->club()->create();
    $this->actingAs($club)->post(route('offers.apply', oppOffer()))->assertSessionHasErrors(['apply' => 'wrong_role']);
    expect(Application::count())->toBe(0);
});

// ---- Report --------------------------------------------------------------

it('reports an offer once per reason', function () {
    $player = oppPlayer();
    $offer = oppOffer();

    $this->actingAs($player)->post(route('offers.report', $offer), ['type' => 'spam', 'anonymous' => true])->assertSessionHasNoErrors();
    $this->actingAs($player)->post(route('offers.report', $offer), ['type' => 'spam'])->assertSessionHasNoErrors();
    expect(Report::count())->toBe(1)->and(Report::first()->is_anonymous)->toBeTrue();

    $this->actingAs($player)->post(route('offers.report', $offer), ['type' => 'nonsense'])->assertSessionHasErrors('type');
    // B105: no reason preselected in the dialog; none sent → translated error, nothing saved.
    $this->actingAs($player)->post(route('offers.report', $offer), ['type' => ''])->assertSessionHasErrors(['type' => 'messages.errors.report_type']);
    expect(Report::count())->toBe(1);
    $this->actingAs($player)->post(route('offers.report', Offer::factory()->create()), ['type' => 'spam'])
        ->assertSessionHasErrors(['report' => 'not_available']);
});

// ---- Side panels ---------------------------------------------------------

it('shows real board activity without the names of clubs whose offers were taken down', function () {
    $live = oppOffer();
    $gone = oppOffer();
    $gone->hideBySystem('reported_asks_for_money');

    $this->get(route('opportunities'))->assertInertia(function (Assert $p) use ($live, $gone) {
        $activity = collect($p->toArray()['props']['activity']);
        expect($activity->where('kind', 'added')->pluck('club')->all())->toContain($live->club->name)
            ->and($activity->where('kind', 'removed')->first())->toMatchArray(['club' => null, 'reason' => 'reported'])
            ->and($activity->pluck('club')->all())->not->toContain($gone->club->name);
    });
});

it('shows the player card with completeness and the next missing item', function () {
    $player = oppPlayer();
    $this->actingAs($player)->get(route('opportunities'))->assertInertia(fn (Assert $p) => $p
        ->where('passport.role', 'player')
        ->where('passport.position', 'striker')
        ->where('passport.completeness', fn ($v) => is_int($v) && $v > 0 && $v <= 100));
});

// ---- Home ----------------------------------------------------------------

it('home shows real numbers and recommended offers for a player', function () {
    $player = oppPlayer(21, 'attacking_midfielder');
    $offer = oppOffer(['position' => 'attacking_midfielder']);
    oppOffer(['position' => 'striker']);
    $player->savedOffers()->attach($offer->id);

    $this->actingAs($player)->get(route('home'))->assertInertia(function (Assert $p) use ($offer) {
        $props = $p->toArray()['props'];
        expect($props['stats']['open_offers'])->toBe(2)
            ->and($props['profile']['position'])->toBe('attacking_midfielder') // a code: the page translates it
            ->and($props['recommended'][0]['id'])->toBe($offer->id)
            ->and(collect($props['counters'])->firstWhere('key', 'home.counters.saved_offers'))
            ->toMatchArray(['value' => 1, 'page' => 'opportunities', 'query' => ['saved' => 1]]);
        foreach ([...$props['counters'], ...$props['nextSteps']] as $link) {
            expect($link)->toHaveKey('page')->not->toHaveKey('href');
        }
    });
});

it('home counts a club\'s offers and new applications', function () {
    $clubUser = User::factory()->club()->create();
    $offer = oppOffer();
    $offer->club->members()->attach($clubUser->id, ['member_role' => 'owner']);
    Application::submit(oppPlayer(), $offer);

    $this->actingAs($clubUser)->get(route('home'))->assertInertia(function (Assert $p) {
        $counters = collect($p->toArray()['props']['counters'])->keyBy('key');
        expect($counters['home.counters.open_offers']['value'])->toBe(1)
            ->and($counters['home.counters.new_applications']['value'])->toBe(1);
    });
});

// ---- Translations --------------------------------------------------------

it('has every code label and page text in all 8 languages', function () {
    $dir = base_path('../packages/shared/src/i18n/locales');
    $keys = [];
    foreach (['positions', 'continents', 'offer_levels', 'offer_types', 'report_types', 'strong_foot', 'plans'] as $list) {
        foreach (Codes::list($list) as $code) {
            $keys[] = "$list.$code";
        }
    }
    foreach (['asks_for_money', 'guaranteed_visa', 'guaranteed_contract', 'private_contact', 'urgency', 'identity_documents'] as $flag) {
        $keys[] = "opportunities.checker.flags.$flag";
    }
    foreach (['suspended', 'wrong_role', 'offer_closed', 'already_applied', 'date_of_birth_required', 'guardian_required', 'media_not_owned', 'invalid_application'] as $reason) {
        $keys[] = "opportunities.block.$reason";
    }
    foreach (array_keys(PlayerProfile::COMPLETENESS_WEIGHTS) as $item) {
        $keys[] = "passport_items.$item";
    }
    foreach (['review_applications', 'club_verification', 'create_passport', 'add_birth_date', 'link_guardian', 'add_video', 'first_application',
        'verify_clubs', 'check_reports', 'browse_offers', 'photographer_page', 'sponsor_page'] as $step) {
        $keys[] = "home.steps.$step";
    }
    foreach (['open_offers', 'applications_received', 'new_applications', 'new_today', 'clubs_to_verify', 'open_reports'] as $counter) {
        $keys[] = "home.counters.$counter";
    }
    array_push($keys, 'home.latest_offers', 'home.latest_empty', 'home.your_offers', 'home.your_offers_empty', 'home.offer_applications',
        'opportunities.apply_dialog.title_for', 'opportunities.focus.opened', 'opportunities.focus.closed', 'opportunities.focus.missing',
        'notifications.application_received');

    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $messages = json_decode(file_get_contents("$dir/$lang.json"), true);
        $missing = array_values(array_filter($keys, fn ($k) => ! isset($messages[$k]) && ! isset($messages["$k.other"])));
        expect($missing)->toBe([], "$lang is missing keys");
    }
});

it('takes an offer off the board when it is reported for asking money', function () {
    $offer = oppOffer();
    $this->actingAs(oppPlayer())->post(route('offers.report', $offer), ['type' => 'asks_for_money'])->assertSessionHasNoErrors();

    $this->get(route('opportunities'))->assertInertia(fn (Assert $p) => $p->has('offers', 0));
});
