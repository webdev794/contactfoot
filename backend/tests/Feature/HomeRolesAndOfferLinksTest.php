<?php

use App\Models\Application;
use App\Models\Club;
use App\Models\Offer;
use App\Models\PlayerProfile;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

// B24 (bell on application), B25 (recommended skips applied offers), B26 (continent order),
// B27 (?offer= links), B28 (a Home for each kind of account).

function hrPlayer(string $position = 'striker'): User
{
    return PlayerProfile::factory()->state(['position' => $position])->aged(21)->create()->user->fresh();
}

function hrOffer(array $attrs = []): Offer
{
    return Offer::factory()->published()->create($attrs);
}

function hrProps($test, User $user, string $route = 'home', array $query = []): array
{
    $props = null;
    $test->actingAs($user)->get(route($route, $query))->assertOk()
        ->assertInertia(function (Assert $p) use (&$props) {
            $props = $p->toArray()['props'];
        });

    return $props;
}

// ---- B25 -----------------------------------------------------------------

it('does not recommend offers the player already applied to', function () {
    $player = hrPlayer();
    $applied = hrOffer(['position' => 'striker']);
    $other = hrOffer(['position' => 'striker']);
    Application::submit($player, $applied);

    $ids = collect(hrProps($this, $player)['recommended'])->pluck('id')->all();
    expect($ids)->toBe([$other->id]);
});

// ---- B28 -----------------------------------------------------------------

it('gives agents, scouts, photographers and sponsors board numbers and the latest offers, not player counters', function (string $role, string $step) {
    $offer = hrOffer();
    $props = hrProps($this, User::factory()->role($role)->create());

    $keys = collect($props['counters'])->pluck('key')->all();
    expect($props['mode'])->toBe('member')
        ->and($keys)->toBe(['home.counters.open_offers', 'home.counters.new_today', 'home.counters.saved_offers', 'home.counters.unread_messages'])
        ->and($props['recommended'][0])->toMatchArray(['id' => $offer->id, 'match' => null])
        ->and($props['clubOffers'])->toBe([])
        ->and(collect($props['nextSteps'])->pluck('key')->all())->toBe([$step]);
})->with([
    ['agent', 'home.steps.browse_offers'],
    ['scout', 'home.steps.browse_offers'],
    ['photographer', 'home.steps.photographer_page'],
    ['sponsor', 'home.steps.sponsor_page'],
]);

it('gives admins the moderation queue', function () {
    Club::factory()->create(); // pending
    hrOffer();
    $props = hrProps($this, User::factory()->admin()->create());

    $counters = collect($props['counters'])->keyBy('key');
    expect($props['mode'])->toBe('admin')
        ->and($counters['home.counters.clubs_to_verify'])->toMatchArray(['value' => 1, 'page' => 'admin'])
        ->and($counters)->not->toHaveKey('home.counters.passport_complete')
        ->and($props['nextSteps'][0])->toMatchArray(['key' => 'home.steps.verify_clubs', 'params' => ['count' => 1]]);
});

it('shows a club its own open offers with their applications instead of recommendations', function () {
    $clubUser = User::factory()->club()->create();
    $own = hrOffer();
    $own->club->members()->attach($clubUser->id, ['member_role' => 'owner']);
    hrOffer(); // another club's offer
    Application::submit(hrPlayer(), $own);

    $props = hrProps($this, $clubUser);
    expect($props['mode'])->toBe('club')
        ->and($props['recommended'])->toBe([])
        ->and($props['clubOffers'])->toHaveCount(1)
        ->and($props['clubOffers'][0])->toMatchArray(['id' => $own->id, 'applications' => 1]);
});

// ---- B26 -----------------------------------------------------------------

it('lists continents in code-list order, Africa first', function () {
    hrOffer(['country' => 'BE']);
    hrOffer(['country' => 'MA']);
    hrOffer(['country' => 'BR']);

    $this->get(route('opportunities'))->assertInertia(fn (Assert $p) => $p->where('options.continents', ['africa', 'europe', 'south_america']));
});

// ---- B27 -----------------------------------------------------------------

it('opens an offer by ?offer= even when the filters hide it', function () {
    $player = hrPlayer();
    $offer = hrOffer(['country' => 'BE']);
    hrOffer(['country' => 'MA']);

    $props = hrProps($this, $player, 'opportunities', ['country' => 'MA', 'offer' => $offer->id]);
    expect($props['focusId'])->toBe($offer->id)
        ->and($props['focus']['available'])->toBeTrue()
        ->and($props['focus']['offer']['id'])->toBe($offer->id)
        ->and($props['focusMissing'])->toBeFalse();

    // On the list already: only the id, no second card.
    $props = hrProps($this, $player, 'opportunities', ['offer' => $offer->id]);
    expect($props['focusId'])->toBe($offer->id)->and($props['focus'])->toBeNull();
});

it('B268: sends the offer to scroll to for guests and in app mode, and the page scrolls after Inertia moves the window', function () {
    $offer = hrOffer();
    foreach ([[], ['User-Agent' => 'Mozilla/5.0 (Linux; Android 14) ContactfootApp/1']] as $headers) {
        $this->withHeaders($headers)->get(route('opportunities', ['offer' => $offer->id]))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('focusId', $offer->id)->where('focusMissing', false));
    }

    // Client side (checked in a headless browser at 360 px and 1280 px): Inertia restores / resets the window scroll
    // after the page is shown and then fires "navigate", so the card is scrolled to after that event and on the
    // next painted frames, and it is ringed from the id, not only when the card was found on mount.
    $page = file_get_contents(resource_path('js/pages/opportunities/index.tsx'));
    expect($page)->toContain("router.on('navigate'")
        ->toContain('requestAnimationFrame(scroll)')
        ->toContain("scrollIntoView({ block: 'center' })")
        ->toMatch('/if \(!id\) return;\s*setHighlight\(id\);/');
});

it('shows a closed offer read-only to its applicant and nobody else', function () {
    $player = hrPlayer();
    $offer = hrOffer();
    Application::submit($player, $offer);
    $offer->hideBySystem('test');

    $props = hrProps($this, $player, 'opportunities', ['offer' => $offer->id]);
    expect($props['focus']['available'])->toBeFalse()
        ->and($props['focus']['offer']['applied'])->toBeTrue();

    $props = hrProps($this, hrPlayer(), 'opportunities', ['offer' => $offer->id]);
    expect($props['focus'])->toBeNull()->and($props['focusId'])->toBeNull()->and($props['focusMissing'])->toBeTrue();

    $this->get(route('opportunities', ['offer' => 'abc']))->assertOk();
});

// ---- B24 -----------------------------------------------------------------

it('notifies the club staff in the bell when someone applies', function () {
    $clubUser = User::factory()->club()->create();
    $offer = hrOffer();
    $offer->club->members()->attach($clubUser->id, ['member_role' => 'owner']);
    $player = hrPlayer();

    $this->actingAs($player)->post(route('offers.apply', $offer))->assertSessionHasNoErrors();

    expect($clubUser->notifications()->count())->toBe(1)
        ->and($player->notifications()->count())->toBe(0);
    $this->actingAs($clubUser)->getJson(route('notifications.index'))
        ->assertJsonPath('items.0.key', 'notifications.application_received')
        ->assertJsonPath('items.0.params.club', $offer->club->name)
        ->assertJsonPath('items.0.href', route('opportunities', ['offer' => $offer->id]))
        ->assertJsonPath('unread', 1);
    expect($clubUser->notifications()->first()->type)->toBe('notifications.application_received');
});
