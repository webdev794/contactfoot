<?php

use App\Models\AuditLog;
use App\Models\CareerEntry;
use App\Models\Club;
use App\Models\Guardian;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Models\ValueSetting;
use Database\Seeders\DemoSeeder;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

// Data › My estimated value: rule-based estimate (prototype formula, not AI), real data only (neutral factors say so),
// private to the player and a consented guardian of an under-18, no price for under-18s or without a date of birth.

function valueProps($test, ?User $user, array $query = []): array
{
    $out = null;
    ($user ? $test->actingAs($user) : $test)->get(route('value', $query))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $p->component('value/index');
            $out = $p->toArray()['props'];
        });

    return $out;
}

/** An adult striker (21) with one 2025 season (14 matches, 5 goals, 4 assists) at the given check level. */
function valuePlayer(int $age = 21, string $level = 'club_confirmed', array $over = []): User
{
    $profile = PlayerProfile::factory()->aged($age)->create(['position' => 'striker', ...$over]);
    $entry = CareerEntry::factory()->create(['player_profile_id' => $profile->id, 'year' => 2025, 'season' => '2025/26', 'type' => 'season', 'matches' => 14, 'goals' => 5, 'assists' => 4]);
    if ($level !== 'declared') {
        $entry->setVerificationLevel($level);
    }

    return $profile->user->fresh();
}

function valueSettings(User $user, array $values): ValueSetting
{
    return ValueSetting::create(['user_id' => $user->id, 'contract_set_on' => today(), ...$values]);
}

function factorOf(array $estimate, string $key): array
{
    return collect($estimate['factors'])->firstWhere('key', $key);
}

it('asks guests to sign in and shows no estimate', function () {
    $props = valueProps($this, null);
    expect($props['mode'])->toBe('guest')->and($props['estimate'])->toBeNull()->and($props['settings'])->toBeNull()
        ->and($props['stats'])->toHaveKeys(['open_offers', 'countries_covered', 'new_today']);
    $this->put(route('value.settings'), ['league_level' => 'african_top_flight'])->assertRedirect(route('login'));
});

it('is for players only: other roles get an explanation and cannot save', function (string $role) {
    $user = User::factory()->role($role)->create();
    $props = valueProps($this, $user);
    expect($props['mode'])->toBe('other')->and($props['estimate'])->toBeNull()->and($props['children'])->toBe([]);
    $this->actingAs($user)->put(route('value.settings'), ['league_level' => 'african_top_flight'])->assertForbidden();
    expect(ValueSetting::count())->toBe(0);
})->with(['coach', 'club', 'academy', 'agent', 'scout', 'photographer', 'sponsor', 'admin']);

it('computes the prototype formula from real data, line by line', function () {
    $user = valuePlayer();
    valueSettings($user, ['league_level' => 'african_second_tier', 'playing_time_pct' => 75, 'contract_months' => 12]);

    $props = valueProps($this, $user);
    $e = $props['estimate'];
    // 30,000 × 1.25 (age 21) × 1.05 (75 %) × 1.17 (9 / 14 = 0.64 per match) × 0.95 (12 months) × 1.1 (club confirmed) × 1 (no trial score)
    $mid = 30000 * 1.25 * 1.05 * 1.17 * 0.95 * 1.1;
    expect($props['mode'])->toBe('player')
        ->and($e['money'])->toBeTrue()->and($e['money_hidden'])->toBeNull()
        ->and($e['base_eur'])->toBe(30000)
        ->and($e['mid_eur'])->toBe((int) (round($mid / 100) * 100))
        ->and($e['low_eur'])->toBe((int) (round($mid * 0.85 / 100) * 100))
        ->and($e['high_eur'])->toBe((int) (round($mid * 1.15 / 100) * 100))
        ->and($e['mid_xof'])->toBe((int) (round($mid * 655.957 / 1000) * 1000))
        ->and($e['range_pct'])->toBe(15)
        ->and($e['reliability'])->toBe('club_confirmed')
        ->and(collect($e['factors'])->pluck('key')->all())->toBe(['league', 'age', 'playing_time', 'goals_assists', 'contract', 'reliability', 'virtual_trial'])
        ->and(factorOf($e, 'age'))->toMatchArray(['state' => 'data', 'value' => 1.25, 'params' => ['age' => 21]])
        ->and(factorOf($e, 'playing_time'))->toMatchArray(['state' => 'data', 'value' => 1.05])
        ->and(factorOf($e, 'goals_assists'))->toMatchArray(['state' => 'data', 'value' => 1.17])
        ->and(factorOf($e, 'goals_assists')['params'])->toMatchArray(['per_match' => 0.64, 'goals' => 5, 'assists' => 4, 'matches' => 14, 'year' => 2025, 'end_year' => 2026])
        ->and(factorOf($e, 'contract'))->toMatchArray(['state' => 'data', 'value' => 0.95, 'params' => ['months' => 12]])
        ->and(factorOf($e, 'reliability'))->toMatchArray(['value' => 1.1])
        ->and(factorOf($e, 'reliability')['params'])->toMatchArray(['level' => 'club_confirmed', 'checked' => 1, 'entries' => 1])
        // Virtual trials are not scored (Q15): neutral, never a made-up score.
        ->and(factorOf($e, 'virtual_trial'))->toMatchArray(['state' => 'neutral', 'value' => 1])
        ->and($e['tips'])->toBe([])
        ->and($props['settings'])->toBe(['league_level' => 'african_second_tier', 'playing_time_pct' => 75, 'contract_months' => 12,
            'contract_ran_out' => false,
            // Data › Compare players: off by default; an adult with a date of birth may tick it.
            'contract_visible_to_clubs' => false, 'contract_shareable' => true]);

    // Projection at the same level: only the age changes (22 and 23: × 1.0 instead of × 1.25).
    $older = 30000 * 1.0 * 1.05 * 1.17 * 0.95 * 1.1;
    expect($e['projection'])->toBe([
        ['years' => 0, 'eur' => $e['mid_eur']],
        ['years' => 1, 'eur' => (int) (round($older / 100) * 100)],
        ['years' => 2, 'eur' => (int) (round($older / 100) * 100)],
    ]);
});

it('keeps factors without data neutral, says so, and gives tips only from them', function () {
    $user = PlayerProfile::factory()->create(['date_of_birth' => null, 'position' => 'winger', 'height_cm' => null, 'residence_country' => null])->user->fresh();

    $e = valueProps($this, $user)['estimate'];
    expect($e['money'])->toBeFalse()->and($e['money_hidden'])->toBe('no_birth_date')
        ->and($e['mid_eur'])->toBeNull()->and($e['base_eur'])->toBeNull()->and($e['projection'])->toBeNull()
        ->and(factorOf($e, 'league')['state'])->toBe('missing')
        ->and(factorOf($e, 'age'))->toMatchArray(['state' => 'neutral', 'value' => 1])
        ->and(factorOf($e, 'playing_time'))->toMatchArray(['state' => 'neutral', 'value' => 1])
        ->and(factorOf($e, 'goals_assists'))->toMatchArray(['state' => 'neutral', 'value' => 1])
        ->and(factorOf($e, 'contract'))->toMatchArray(['state' => 'neutral', 'value' => 1])
        // Nothing checked is real information (declared), not missing data: else adding a career entry would lower it.
        ->and(factorOf($e, 'reliability'))->toMatchArray(['value' => 0.85])
        ->and($e['reliability'])->toBe('declared')
        // Passport under 50 %: range 35 % + 10 %.
        ->and($e['range_pct'])->toBe(45)
        ->and(collect($e['tips'])->pluck('key')->all())->toBe(['league', 'birth_date', 'settings', 'career_stats', 'check_no_entries', 'passport']);
});

it('works for a player without a passport yet (all neutral, no price)', function () {
    $user = User::factory()->create(['role' => 'player']);
    $e = valueProps($this, $user)['estimate'];
    expect($e['money'])->toBeFalse()->and($e['money_hidden'])->toBe('no_birth_date')->and(factorOf($e, 'reliability')['params']['entries'])->toBe(0);

    $this->actingAs($user)->put(route('value.settings'), ['league_level' => 'local_amateur'])->assertSessionHasNoErrors();
    expect(ValueSetting::firstWhere('user_id', $user->id)->league_level)->toBe('local_amateur');
});

it('shows no price in euros or CFA francs to an under-18', function () {
    $minor = valuePlayer(16);
    valueSettings($minor, ['league_level' => 'europe_top_flight', 'playing_time_pct' => 90, 'contract_months' => 30]);

    $e = valueProps($this, $minor)['estimate'];
    expect($e['money'])->toBeFalse()->and($e['money_hidden'])->toBe('minor')
        ->and($e['base_eur'])->toBeNull()->and($e['mid_eur'])->toBeNull()->and($e['low_eur'])->toBeNull()
        ->and($e['high_eur'])->toBeNull()->and($e['mid_xof'])->toBeNull()->and($e['projection'])->toBeNull()
        // The factors still show, line by line.
        ->and(factorOf($e, 'age'))->toMatchArray(['state' => 'data', 'value' => 1.3])
        ->and($e['level'])->toBe('europe_top_flight');
});

it('shows "Confirmed by the club" only when a club really confirmed a career entry', function (string $level, float $factor, int $range) {
    $user = valuePlayer(24, $level, ['bio' => 'Box-to-box', 'current_club' => 'ASC Bouaké']);
    valueSettings($user, ['league_level' => 'african_top_flight']);
    $e = valueProps($this, $user)['estimate'];
    expect($e['reliability'])->toBe($level)->and(factorOf($e, 'reliability')['value'])->toEqual($factor)->and($e['range_pct'])->toBe($range)
        ->and(collect($e['tips'])->contains('key', 'check'))->toBe($level === 'declared');
})->with([['declared', 0.85, 35], ['trial_day', 1.0, 25], ['club_confirmed', 1.1, 15]]);

it('does not count goals and assists for a goalkeeper', function () {
    $user = valuePlayer(26, 'declared', ['position' => 'goalkeeper']);
    $e = valueProps($this, $user)['estimate'];
    expect(factorOf($e, 'goals_assists'))->toMatchArray(['state' => 'goalkeeper', 'value' => 1])
        ->and(collect($e['tips'])->contains('key', 'career_stats'))->toBeFalse();
});

it('uses the latest season or academy year with matches, never a call-up or award', function () {
    $user = valuePlayer();
    $profile = $user->playerProfile;
    CareerEntry::factory()->create(['player_profile_id' => $profile->id, 'year' => 2026, 'type' => 'national_call_up', 'matches' => 2, 'goals' => 2, 'assists' => 0]);
    CareerEntry::factory()->create(['player_profile_id' => $profile->id, 'year' => 2026, 'type' => 'season', 'matches' => 0, 'goals' => 0, 'assists' => 0]);
    CareerEntry::factory()->create(['player_profile_id' => $profile->id, 'year' => 2026, 'type' => 'academy', 'matches' => 10, 'goals' => null, 'assists' => null]);

    $params = factorOf(valueProps($this, $user)['estimate'], 'goals_assists')['params'];
    expect($params)->toMatchArray(['year' => 2025, 'matches' => 14, 'goals' => 5, 'assists' => 4]);
});

it('gives tips from the weak factors: little playing time, short contract', function () {
    $user = valuePlayer(23, 'trial_day', ['bio' => 'x']);
    valueSettings($user, ['league_level' => 'african_top_flight', 'playing_time_pct' => 40, 'contract_months' => 5]);
    $e = valueProps($this, $user)['estimate'];
    expect(factorOf($e, 'playing_time')['value'])->toBe(0.84)
        ->and(factorOf($e, 'contract')['value'])->toBe(0.65)
        ->and(collect($e['tips'])->pluck('key')->all())->toBe(['playing_time', 'contract']);
});

it('counts the months left on the contract down each month', function () {
    $user = valuePlayer();
    $this->actingAs($user)->put(route('value.settings'), ['contract_months' => 13])->assertSessionHasNoErrors();
    expect(factorOf(valueProps($this, $user)['estimate'], 'contract')['value'])->toBe(0.95);

    $this->travel(2)->months();
    $props = valueProps($this, $user);
    expect($props['settings']['contract_months'])->toBe(11)
        ->and(factorOf($props['estimate'], 'contract'))->toMatchArray(['value' => 0.8, 'params' => ['months' => 11]]);

    // All counted down (B136): the estimate counts 0 months left; My settings asks for the months left now (empty box
    // with a note), so typing 0 (free agent) is a new choice, not the end of the count.
    $this->travel(2)->years();
    $props = valueProps($this, $user);
    expect($props['settings'])->toMatchArray(['contract_months' => null, 'contract_ran_out' => true])
        ->and(factorOf($props['estimate'], 'contract'))->toMatchArray(['value' => 0.65, 'params' => ['months' => 0]]);
    $this->actingAs($user)->put(route('value.settings'), ['contract_months' => 0])->assertSessionHasNoErrors();
    expect(valueProps($this, $user)['settings'])->toMatchArray(['contract_months' => 0, 'contract_ran_out' => false]);
});

it('validates the settings with the code list and limits, and saves only the fields sent', function () {
    $user = valuePlayer();
    $put = fn (array $data) => $this->actingAs($user)->from(route('value'))->put(route('value.settings'), $data);

    $put(['league_level' => 'premier_league'])->assertSessionHasErrors(['league_level' => 'value.errors.invalid_choice']);
    $put(['playing_time_pct' => 73])->assertSessionHasErrors(['playing_time_pct' => 'value.errors.number']);
    $put(['playing_time_pct' => 105])->assertSessionHasErrors(['playing_time_pct' => 'value.errors.number']);
    $put(['playing_time_pct' => 'a lot'])->assertSessionHasErrors(['playing_time_pct' => 'value.errors.number']);
    $put(['contract_months' => 73])->assertSessionHasErrors(['contract_months' => 'value.errors.number']);
    $put(['contract_months' => -1])->assertSessionHasErrors(['contract_months' => 'value.errors.number']);
    expect(ValueSetting::count())->toBe(0);

    $put(['league_level' => 'african_top_flight'])->assertSessionHasNoErrors()->assertRedirect(route('value'));
    $put(['playing_time_pct' => 55])->assertSessionHasNoErrors();
    $put(['contract_months' => 0])->assertSessionHasNoErrors();
    $s = ValueSetting::firstWhere('user_id', $user->id);
    expect($s->only(['league_level', 'playing_time_pct', 'contract_months']))->toBe(['league_level' => 'african_top_flight', 'playing_time_pct' => 55, 'contract_months' => 0])
        ->and($s->contract_set_on->toDateString())->toBe(today()->toDateString());

    // Clearing a field makes its factor neutral again; the others stay.
    $put(['playing_time_pct' => null, 'contract_months' => null])->assertSessionHasNoErrors();
    expect($s->fresh()->only(['league_level', 'playing_time_pct', 'contract_months', 'contract_set_on']))
        ->toBe(['league_level' => 'african_top_flight', 'playing_time_pct' => null, 'contract_months' => null, 'contract_set_on' => null]);

    // The model refuses a code that is not in the list, whoever saves it.
    expect(fn () => valueSettings($user, ['league_level' => 'nope']))->toThrow(ValidationException::class);
});

it('refuses a suspended player\'s settings', function () {
    $user = valuePlayer();
    $user->forceFill(['status' => 'suspended'])->save();
    $this->actingAs($user)->put(route('value.settings'), ['league_level' => 'local_amateur'])->assertForbidden();
});

it('lets a guardian whose link counts see the child\'s estimate, read only and without a price', function () {
    $child = valuePlayer(15, 'declared', ['name' => 'Kofi Mensah']);
    valueSettings($child, ['league_level' => 'local_amateur', 'playing_time_pct' => 90]);
    $parent = User::factory()->create(['role' => 'player']);
    Guardian::factory()->create(['guardian_user_id' => $parent->id, 'minor_user_id' => $child->id]);

    // A player-guardian lands on their own page, with a switch to the child.
    $own = valueProps($this, $parent);
    expect($own['mode'])->toBe('player')->and($own['children'])->toBe([['id' => $child->id, 'name' => 'Kofi Mensah', 'current' => false]]);

    $props = valueProps($this, $parent, ['child' => $child->id]);
    expect($props['mode'])->toBe('guardian')->and($props['name'])->toBe('Kofi Mensah')->and($props['settings'])->toBeNull()
        ->and($props['estimate']['money'])->toBeFalse()->and($props['estimate']['mid_eur'])->toBeNull()
        ->and(factorOf($props['estimate'], 'playing_time')['value'])->toBe(1.14)
        ->and($props['children'][0]['current'])->toBeTrue();

    // A guardian of another role lands on the child's page directly; nobody can change the child's settings from here.
    $coachParent = User::factory()->coach()->create();
    Guardian::factory()->create(['guardian_user_id' => $coachParent->id, 'minor_user_id' => $child->id]);
    expect(valueProps($this, $coachParent))->toMatchArray(['mode' => 'guardian', 'name' => 'Kofi Mensah']);
    $this->actingAs($coachParent)->put(route('value.settings'), ['league_level' => 'europe_top_flight'])->assertForbidden();
    expect($child->valueSetting->fresh()->league_level)->toBe('local_amateur');
});

it('never shows a child\'s estimate to anyone else (404, no hint)', function () {
    $child = valuePlayer(15);
    [$club, $staff] = [Club::factory()->verified()->create(), User::factory()->club()->create()];
    $club->members()->attach($staff->id, ['member_role' => 'owner']);
    $pending = User::factory()->create(['role' => 'player']);
    Guardian::factory()->pending()->create(['guardian_user_id' => $pending->id, 'minor_user_id' => $child->id]);
    $adult = valuePlayer(25);

    foreach ([$staff, $pending, User::factory()->role('agent')->create(), $adult] as $viewer) {
        $this->actingAs($viewer)->get(route('value', ['child' => $child->id]))->assertNotFound();
    }
    $this->get(route('value', ['child' => $child->id]))->assertNotFound();

    // An adult's estimate is never shown to a former guardian either (the link only counts under 18).
    $former = User::factory()->create(['role' => 'player']);
    Guardian::factory()->create(['guardian_user_id' => $former->id, 'minor_user_id' => $adult->id]);
    $this->actingAs($former)->get(route('value', ['child' => $adult->id]))->assertNotFound();
});

it('keeps the settings out of other pages, puts them in "copy my data" and erases them with the account', function () {
    $user = valuePlayer();
    valueSettings($user, ['league_level' => 'african_top_flight', 'playing_time_pct' => 80, 'contract_months' => 7]);

    $club = Club::factory()->verified()->create();
    $staff = User::factory()->club()->create();
    $club->members()->attach($staff->id, ['member_role' => 'owner']);
    $page = $this->actingAs($staff)->get(route('clubs'))->assertOk()->getContent();
    expect($page)->not->toContain('playing_time_pct')->not->toContain('contract_months')->not->toContain('league_level');
    $passport = $this->actingAs($user)->get(route('passport'))->assertOk()->getContent();
    expect($passport)->not->toContain('playing_time_pct')->not->toContain('contract_months');

    $this->actingAs($user)->getJson(route('account.export'))->assertOk()
        ->assertJsonPath('valueSetting.league_level', 'african_top_flight')
        ->assertJsonPath('valueSetting.playing_time_pct', 80)
        ->assertJsonPath('valueSetting.contract_months', 7);

    $this->actingAs($user)->delete(route('profile.destroy'), ['password' => 'password'])->assertSessionHasNoErrors();
    expect(User::find($user->id))->toBeNull()->and(ValueSetting::count())->toBe(0);
});

it('menu page is built (no "Coming soon")', function () {
    $pages = json_decode(file_get_contents(base_path('routes/pages.json')), true);
    expect(collect($pages)->firstWhere('id', 'value')['built'])->toBeTrue();
});

it('adds the demo settings once (Yaya with a full estimate, Kofi for his parent)', function () {
    $this->seed(DemoSeeder::class);
    $this->seed(DemoSeeder::class);

    $yaya = User::firstWhere('email', 'test@example.com');
    // 2 here + 2 from the Compare players demo (Aïcha Koné, Youssef El Idrissi: contract shown to clubs only) + 9 from
    // the Free agents demo (contract status only, confirmed by their clubs but Jean Mukendi's).
    expect(ValueSetting::count())->toBe(13)
        ->and(AuditLog::where('action', DemoSeeder::VALUE_SEEDED_ACTION)->count())->toBe(1)
        ->and($yaya->valueSetting->only(['league_level', 'playing_time_pct', 'contract_months']))
        ->toBe(['league_level' => 'african_second_tier', 'playing_time_pct' => 75, 'contract_months' => 12]);

    $e = valueProps($this, $yaya)['estimate'];
    // Yaya: 21, 2025 season 5 + 4 in 14 (declared); best level: 2023 checked at a trial day (part 3c: ASC Bouaké is not on
    // Contactfoot, so its 2024 season is no longer "Confirmed by the club").
    expect($e['money'])->toBeTrue()->and($e['reliability'])->toBe('trial_day')
        ->and(factorOf($e, 'goals_assists')['params'])->toMatchArray(['year' => 2025, 'goals' => 5, 'assists' => 4, 'matches' => 14]);

    $kofi = valueProps($this, User::firstWhere('email', 'guardian@example.com'), ['child' => User::firstWhere('email', 'ward@example.com')->id]);
    expect($kofi['name'])->toBe('Kofi Mensah')->and($kofi['estimate']['money_hidden'])->toBe('minor');

    // A setting the player clears is not brought back by the next seed.
    $this->actingAs($yaya)->put(route('value.settings'), ['contract_months' => null]);
    $this->seed(DemoSeeder::class);
    expect($yaya->valueSetting->fresh()->contract_months)->toBeNull();
});
