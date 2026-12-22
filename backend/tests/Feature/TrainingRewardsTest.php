<?php

use App\Models\CareerEntry;
use App\Models\Guardian;
use App\Models\Offer;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Services\OfferBoard;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

// Data › FIFA training rewards: public calculator of the solidarity contribution owed to training clubs (FIFA RSTP
// Annexe 5, simplified by whole years). The calculation runs in the browser only (packages/shared/src/trainingRewards.ts,
// unit tests in trainingRewards.test.ts): the page gets the hero numbers and, for a signed-in player, their own
// "My career" club entries as ages to fill the history in; nothing typed is ever sent or stored.

function trainingRewardsProps($test, ?User $user): array
{
    $out = null;
    ($user ? $test->actingAs($user) : $test)->get(route('training_rewards'))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $p->component('training-rewards/index');
            $out = $p->toArray()['props'];
        });

    return $out;
}

/** A player born on 1 March of $birthYear (so the calendar year of each birthday is easy to read). */
function trainingRewardsPlayer(int $birthYear, array $attributes = []): PlayerProfile
{
    return PlayerProfile::factory()->create(array_merge(['date_of_birth' => $birthYear.'-03-01'], $attributes));
}

function trainingRewardsEntry(PlayerProfile $profile, int $year, ?string $season, string $club, string $type = 'season'): CareerEntry
{
    return CareerEntry::factory()->create([
        'player_profile_id' => $profile->id, 'year' => $year, 'season' => $season, 'club_name' => $club, 'type' => $type,
    ]);
}

it('is public for guests and every role, with the menu link built', function (?string $role) {
    $user = $role ? User::factory()->role($role)->create() : null;
    $props = trainingRewardsProps($this, $user);

    expect($props['stats'])->toBe(OfferBoard::heroStats())
        ->and($props['viewer'])->toBe([
            'signedIn' => $user !== null,
            // Only players can fill the history in from My career (a new player has no entries yet).
            'career' => $role === 'player' ? ['rows' => [], 'needsBirthDate' => false] : null,
        ]);
    // Data › FIFA training rewards is no longer a "Coming soon" page.
    expect(Route::has('pages.training_rewards'))->toBeFalse();
})->with([null, 'player', 'coach', 'club', 'academy', 'agent', 'scout', 'photographer', 'sponsor', 'admin']);

it('shows the site-wide hero numbers', function () {
    Offer::factory()->published()->create(['country' => 'GH']);
    $stats = trainingRewardsProps($this, null)['stats'];
    expect($stats)->toBe(OfferBoard::heroStats())->and($stats['open_offers'])->toBe(1)->and($stats['countries_covered'])->toBe(1);
});

it("turns a player's own club entries into ages by the calendar year of each birthday", function () {
    $profile = trainingRewardsPlayer(2004);
    // 2016: 12th birthday. "2016/2020" = 2016 to 2019 (ages 12 to 15); "2020/21" = 2020 (16); a single year = that year.
    trainingRewardsEntry($profile, 2016, '2016/2020', 'Académie Étoile');
    trainingRewardsEntry($profile, 2020, '2020/21', 'AS Lagune');
    trainingRewardsEntry($profile, 2021, '2021/22', 'AS Lagune'); // joined with the row before
    trainingRewardsEntry($profile, 2022, null, 'FC Rivière-Nord');
    // Not training clubs: call-ups and awards.
    trainingRewardsEntry($profile, 2021, null, 'Ghana U17', 'national_call_up');
    trainingRewardsEntry($profile, 2022, null, 'Best young player', 'award');

    $career = trainingRewardsProps($this, $profile->user->fresh())['viewer']['career'];
    expect($career)->toBe([
        'rows' => [
            ['club' => 'Académie Étoile', 'from' => 12, 'to' => 15],
            ['club' => 'AS Lagune', 'from' => 16, 'to' => 17],
            ['club' => 'FC Rivière-Nord', 'from' => 18, 'to' => 18],
        ],
        'needsBirthDate' => false,
    ]);
});

it('leaves out the ages before 12 and after 23, and entries entirely outside them', function () {
    $profile = trainingRewardsPlayer(2000);
    trainingRewardsEntry($profile, 2008, '2008/2013', 'Kids FC');      // ages 8 to 12 → 12
    trainingRewardsEntry($profile, 2009, '2009/10', 'Too young FC');   // age 9 → left out
    trainingRewardsEntry($profile, 2021, '2021/2026', 'Senior FC');    // ages 21 to 25 → 21 to 23
    trainingRewardsEntry($profile, 2024, null, 'Too old FC');          // age 24 → left out
    trainingRewardsEntry($profile, 2015, '2015/16', '   ', 'academy');  // no club name → left out

    $rows = trainingRewardsProps($this, $profile->user->fresh())['viewer']['career']['rows'];
    expect($rows)->toBe([
        ['club' => 'Kids FC', 'from' => 12, 'to' => 12],
        ['club' => 'Senior FC', 'from' => 21, 'to' => 23],
    ]);
});

it('keeps academy years, joins consecutive rows of one club and stops at twelve rows', function () {
    $profile = trainingRewardsPlayer(2001);
    trainingRewardsEntry($profile, 2013, null, 'Académie Sol', 'academy');
    trainingRewardsEntry($profile, 2014, null, 'académie  SOL', 'academy');
    trainingRewardsEntry($profile, 2016, null, 'Académie Sol', 'academy'); // not consecutive: a new row
    $rows = trainingRewardsProps($this, $profile->user->fresh())['viewer']['career']['rows'];
    expect($rows)->toBe([
        ['club' => 'Académie Sol', 'from' => 12, 'to' => 13],
        ['club' => 'Académie Sol', 'from' => 15, 'to' => 15],
    ]);

    // Mid-year moves: two clubs a year for every age gives more rows than ages; the page takes twelve.
    $busy = trainingRewardsPlayer(2002);
    foreach (range(2014, 2025) as $i => $year) {
        trainingRewardsEntry($busy, $year, null, 'Club A'.$i);
        trainingRewardsEntry($busy, $year, null, 'Club B'.$i);
    }
    $rows = trainingRewardsProps($this, $busy->user->fresh())['viewer']['career']['rows'];
    expect($rows)->toHaveCount(12)->and($rows[0]['from'])->toBe(12);
});

it('asks a player with club entries but no date of birth to add it', function () {
    $profile = PlayerProfile::factory()->create(['date_of_birth' => null]);
    expect(trainingRewardsProps($this, $profile->user->fresh())['viewer']['career'])->toBe(['rows' => [], 'needsBirthDate' => false]);

    trainingRewardsEntry($profile, 2020, '2020/21', 'AS Lagune');
    expect(trainingRewardsProps($this, $profile->user->fresh())['viewer']['career'])->toBe(['rows' => [], 'needsBirthDate' => true]);
});

it('gives an under-18 player their own rows (never the date of birth) and a parent nothing about the child', function () {
    $child = PlayerProfile::factory()->minor(16)->create(['name' => 'Kofi Ward']);
    $birthYear = $child->date_of_birth->year;
    trainingRewardsEntry($child, $birthYear + 12, null, 'Right to Dream');
    $parent = User::factory()->create(['role' => 'player', 'name' => 'Akosua Parent']);
    Guardian::create(['guardian_user_id' => $parent->id, 'minor_user_id' => $child->user_id, 'relationship' => 'parent', 'consent_at' => now()]);

    // The page's own props (the site-wide auth.user, shared on every page, is the viewer's own account).
    $props = trainingRewardsProps($this, $child->user->fresh());
    expect($props['viewer']['career'])->toBe(['rows' => [['club' => 'Right to Dream', 'from' => 12, 'to' => 12]], 'needsBirthDate' => false]);
    $page = json_encode([$props['stats'], $props['viewer']], JSON_UNESCAPED_UNICODE);
    foreach ([$child->date_of_birth->toDateString(), (string) $birthYear, 'Kofi Ward', $child->user->email, '"id"', 'user_id'] as $private) {
        expect($page)->not->toContain($private);
    }

    // The parent (an account without a passport here) gets no row of the child's career.
    $parentProps = trainingRewardsProps($this, $parent->fresh());
    expect($parentProps['viewer']['career'])->toBe(['rows' => [], 'needsBirthDate' => false])
        ->and(json_encode([$parentProps['stats'], $parentProps['viewer']], JSON_UNESCAPED_UNICODE))->not->toContain('Right to Dream')->not->toContain('Kofi Ward');
});

it("sends nothing private: no email, phone, date of birth, id or anyone else's career", function () {
    $me = trainingRewardsPlayer(2003, ['name' => 'Yaya Secret']);
    $me->user->forceFill(['email' => 'yaya.secret@example.com', 'phone' => '+225 07 12 34 56'])->save();
    trainingRewardsEntry($me, 2016, '2016/17', 'Académie Sol Béni');
    $other = trainingRewardsPlayer(2003, ['name' => 'Awa Hidden']);
    trainingRewardsEntry($other, 2016, '2016/17', 'Hidden Academy');

    $props = trainingRewardsProps($this, $me->user->fresh());
    $page = json_encode([$props['stats'], $props['viewer']], JSON_UNESCAPED_UNICODE);
    expect(array_keys($props['viewer']))->toBe(['signedIn', 'career'])
        ->and(array_keys($props['viewer']['career']))->toBe(['rows', 'needsBirthDate'])
        ->and(array_keys($props['viewer']['career']['rows'][0]))->toBe(['club', 'from', 'to'])
        ->and(array_keys($props['stats']))->toBe(['open_offers', 'countries_covered', 'new_today']);
    expect($page)->toContain('Académie Sol Béni');
    foreach (['Yaya Secret', 'yaya.secret@example.com', '+225', '2003-03-01', 'Awa Hidden', 'Hidden Academy', $other->user->email, '"id"', 'user_id', 'player_profile_id'] as $private) {
        expect($page)->not->toContain($private);
    }
});

it('has no endpoint: nothing typed on the page can be sent or stored', function () {
    $player = trainingRewardsPlayer(2003)->user->fresh();
    foreach (['postJson', 'putJson', 'patchJson', 'deleteJson'] as $method) {
        $this->actingAs($player)->{$method}('/training-rewards', ['fee' => 500000, 'rows' => [['club' => 'AS Lagune', 'from' => 16, 'to' => 18]]])->assertStatus(405);
    }
    $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'training-rewards'));
    expect($routes->map(fn ($r) => $r->methods())->values()->all())->toBe([['GET', 'HEAD']])
        ->and($routes->first()->getName())->toBe('training_rewards');
});

it('opens for a suspended account too (read-only tool, nothing to act on)', function () {
    $profile = trainingRewardsPlayer(2004);
    trainingRewardsEntry($profile, 2016, null, 'AS Lagune');
    $profile->user->forceFill(['status' => 'suspended'])->save();
    $props = trainingRewardsProps($this, $profile->user->fresh());
    expect($props['viewer']['signedIn'])->toBeTrue()
        ->and($props['viewer']['career']['rows'])->toBe([['club' => 'AS Lagune', 'from' => 12, 'to' => 12]]);
});

it('says who pays and that players and families never pay, in all 8 languages (B216, B218)', function () {
    $dir = base_path('../packages/shared/src/i18n/locales');
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $t = json_decode(file_get_contents("$dir/$lang.json"), true);
        foreach (['training_rewards.never_pay', 'training_rewards.report', 'nav.protect'] as $key) {
            expect($t[$key] ?? '')->not->toBe('', "$lang: $key");
        }
    }
    $en = json_decode(file_get_contents("$dir/en.json"), true);
    expect($en['training_rewards.cards.rule.text'])->toContain('the new club deducts 5% of the transfer fee and pays it')
        ->and($en['training_rewards.cards.compensation.text'])->toContain('paid by the club that registers the player')
        ->and($en['training_rewards.never_pay'])->toContain('never pay');
    // The menu label must not say FIFA pays (as the French hero title, decisions.md 2026-12-22): the new club pays.
    $ru = json_decode(file_get_contents("$dir/ru.json"), true);
    $ar = json_decode(file_get_contents("$dir/ar.json"), true);
    expect($ru['nav.training_rewards'])->not->toContain('Выплаты ФИФА')
        ->and($ar['nav.training_rewards'])->not->toContain('من الفيفا');
});
