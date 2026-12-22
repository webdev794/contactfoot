<?php

use App\Models\AuditLog;
use App\Models\CareerEntry;
use App\Models\Club;
use App\Models\ClubShortlist;
use App\Models\Guardian;
use App\Models\Media;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Models\ValueSetting;
use Database\Seeders\DemoSeeder;
use Inertia\Testing\AssertableInertia as Assert;

// Data › Compare players: verified clubs compare up to three players of their talent search (same rules as
// Network › For clubs, Q18); players see only their own column; everyone else an explanation. Real data only: no email,
// phone, date of birth, user ids or estimated value; contract months only by the player's choice, never for under-18s;
// no AI ratings (Q15).

function cpProps($test, ?User $user, array $query = []): array
{
    $out = null;
    ($user ? $test->actingAs($user) : $test)->get(route('compare_players', $query))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $p->component('compare-players/index');
            $out = $p->toArray()['props'];
        });

    return $out;
}

/** A member of a club (verified unless said otherwise). */
function cpStaff(bool $verified = true, string $role = 'club'): User
{
    $club = $verified ? Club::factory()->verified()->create() : Club::factory()->create();
    $staff = User::factory()->create(['role' => $role]);
    $club->members()->attach($staff->id, ['member_role' => 'owner']);

    return $staff->fresh();
}

function cpPlayer(string $name, int $age = 22, array $profile = []): PlayerProfile
{
    return PlayerProfile::factory()->aged($age)->create([
        'name' => $name, 'position' => 'striker', 'origin_country' => 'SN', 'residence_country' => 'SN', 'height_cm' => 180,
        'strong_foot' => 'left', 'sex' => 'male', ...$profile,
    ]);
}

/** The "My settings" props of My estimated value. */
function cpValueSettings($test, User $user): ?array
{
    $out = null;
    $test->actingAs($user)->get(route('value'))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $out = $p->toArray()['props']['settings'];
        });

    return $out;
}

function cpNames(array $props, string $list = 'players'): array
{
    return collect($props[$list])->pluck('name')->all();
}

it('is a built page in the Data menu that explains itself and sends no player data to anyone but verified clubs', function () {
    cpPlayer('Awa Diallo');
    $page = collect(json_decode(file_get_contents(base_path('routes/pages.json')), true))->firstWhere('id', 'compare_players');
    expect($page['built'])->toBeTrue();

    $suspended = cpStaff();
    $suspended->forceFill(['status' => 'suspended'])->save();
    $cases = [
        [null, 'guest'],
        [cpStaff(false), 'club_unverified'],
        [User::factory()->create(['role' => 'club']), 'club_unverified'],
        [cpStaff(false, 'academy'), 'club_unverified'],
        [$suspended, 'other'],
    ];
    foreach (['coach', 'agent', 'scout', 'photographer', 'sponsor', 'admin'] as $role) {
        $cases[] = [User::factory()->create(['role' => $role]), 'other'];
    }
    foreach ($cases as [$user, $mode]) {
        $props = cpProps($this, $user);
        expect($props['mode'])->toBe($mode)
            ->and($props)->not->toHaveKeys(['pool'])->not->toHaveKey('players')->not->toHaveKey('me')->not->toHaveKey('selected')
            ->and(json_encode($props))->not->toContain('Awa Diallo');
    }

    expect(cpProps($this, cpStaff())['mode'])->toBe('recruiter')
        ->and(cpProps($this, cpStaff(true, 'academy'))['mode'])->toBe('recruiter');
});

it('offers exactly the players of the talent search, shortlist first, under-18s only with a consented guardian (Q18)', function () {
    $staff = cpStaff();
    $club = Club::recruitingFor($staff);
    $adult = cpPlayer('Adult Player');
    $starred = cpPlayer('Zed Starred');
    cpPlayer('Hidden Player', 22, ['in_talent_search' => false]);
    PlayerProfile::factory()->create(['name' => 'No Birth Date', 'date_of_birth' => null]);
    $suspended = cpPlayer('Suspended Player');
    $suspended->user->forceFill(['status' => 'suspended'])->save();
    cpPlayer('Minor Alone', 16);
    $minor = cpPlayer('Minor Guarded', 16);
    Guardian::create(['guardian_user_id' => User::factory()->create()->id, 'minor_user_id' => $minor->user_id,
        'relationship' => 'parent', 'consent_at' => now()]);
    $pending = cpPlayer('Minor Pending', 16);
    Guardian::create(['guardian_user_id' => User::factory()->create()->id, 'minor_user_id' => $pending->user_id, 'relationship' => 'parent']);
    ClubShortlist::create(['club_id' => $club->id, 'player_user_id' => $starred->user_id, 'added_by' => $staff->id]);

    $props = cpProps($this, $staff);
    $pool = collect($props['pool']);
    expect($pool->pluck('name')->first())->toBe('Zed Starred')
        ->and($pool->first()['shortlisted'])->toBeTrue()
        ->and($pool->pluck('name')->sort()->values()->all())->toBe(['Adult Player', 'Minor Guarded', 'Zed Starred'])
        // Pickers carry the passport id only (never the user id, email or date of birth).
        ->and(array_keys($pool->first()))->toBe(['key', 'name', 'position', 'shortlisted'])
        ->and($pool->firstWhere('name', 'Adult Player')['key'])->toBe($adult->id)
        // Without a choice: the first players of the pool, shortlist first.
        ->and(cpNames($props))->toBe(['Zed Starred', ...array_values(array_diff($pool->pluck('name')->all(), ['Zed Starred']))])
        ->and($props['selected'])->toBe($pool->pluck('key')->all());

    // The minor is marked, and his contract is never shown.
    $minorColumn = collect($props['players'])->firstWhere('name', 'Minor Guarded');
    expect($minorColumn['minor'])->toBeTrue()->and($minorColumn['contract'])->toBe(['state' => 'minor', 'months' => null]);
});

it('keeps only picks from the talent search, in order, without repeats, at most three', function () {
    $staff = cpStaff();
    $a = cpPlayer('Alpha');
    $b = cpPlayer('Bravo');
    $c = cpPlayer('Charlie');
    $d = cpPlayer('Delta');
    $hidden = cpPlayer('Hidden', 22, ['in_talent_search' => false]);
    $minor = cpPlayer('Minor', 16);

    $props = cpProps($this, $staff, ['players' => "{$c->id},{$hidden->id},{$c->id},{$minor->id},x,-3,{$a->id},{$b->id},{$d->id}"]);
    expect(cpNames($props))->toBe(['Charlie', 'Alpha', 'Bravo'])
        ->and($props['selected'])->toBe([$c->id, $a->id, $b->id])
        ->and(json_encode($props))->not->toContain('"Hidden"')->not->toContain('"Minor"');

    // A user id instead of a passport id does not pick that player (ids are passport ids).
    $props = cpProps($this, $staff, ['players' => (string) (PlayerProfile::max('id') + 50)]);
    expect($props['players'])->toBe([])->and($props['selected'])->toBe([]);

    // An array or junk parameter is ignored.
    expect(cpProps($this, $staff, ['players' => ['1', '2']])['players'])->toBe([]);
});

it('shows real data only: no email, phone, date of birth, user ids or estimated value', function () {
    // Make user ids and passport ids differ.
    User::factory()->count(5)->create();
    $staff = cpStaff();
    $p = cpPlayer('Real Data', 23, ['height_cm' => 183, 'sex' => 'female', 'strong_foot' => 'both']);
    $p->user->forceFill(['phone' => '+221770000000'])->save();
    ValueSetting::create(['user_id' => $p->user_id, 'league_level' => 'african_top_flight', 'playing_time_pct' => 80,
        'contract_months' => 10, 'contract_set_on' => today()]);

    $props = cpProps($this, $staff, ['players' => (string) $p->id]);
    $col = $props['players'][0];
    expect(array_keys($col))->toBe(['key', 'name', 'position', 'age', 'minor', 'country', 'height_cm', 'strong_foot', 'sex',
        'contract', 'season', 'completeness', 'reliability', 'has_video'])
        ->and($col)->toMatchArray(['key' => $p->id, 'name' => 'Real Data', 'age' => 23, 'country' => 'SN', 'height_cm' => 183,
            'strong_foot' => 'both', 'sex' => 'female', 'minor' => false, 'has_video' => false, 'reliability' => 'declared', 'season' => null])
        // Value settings are private unless the player chose to show the contract.
        ->and($col['contract'])->toBe(['state' => 'not_shared', 'months' => null]);

    $json = json_encode($props);
    expect($json)->not->toContain($p->user->email)
        ->not->toContain('+221770000000')
        ->not->toContain($p->date_of_birth->toDateString())
        ->not->toContain('african_top_flight')
        ->not->toContain('_eur')
        ->not->toContain('"user_id"')
        ->not->toContain('"estimate"')
        ->and($props)->not->toHaveKey('me');
});

it('shows the latest season, passport completeness, best check level and video', function () {
    $staff = cpStaff();
    $p = cpPlayer('Career Man');
    CareerEntry::factory()->create(['player_profile_id' => $p->id, 'year' => 2023, 'type' => 'season', 'season' => '2023/24', 'club_name' => 'Old FC', 'matches' => 30, 'goals' => 20, 'assists' => 1]);
    $latest = CareerEntry::factory()->create(['player_profile_id' => $p->id, 'year' => 2025, 'type' => 'season', 'season' => '2025/26', 'club_name' => 'New FC', 'matches' => 12, 'goals' => 4, 'assists' => 3]);
    CareerEntry::factory()->create(['player_profile_id' => $p->id, 'year' => 2026, 'type' => 'national_call_up', 'club_name' => 'Senegal U20', 'matches' => 2, 'goals' => 1, 'assists' => 0]);
    $latest->setVerificationLevel('trial_day');
    Media::create(['user_id' => $p->user_id, 'kind' => 'video', 'video_uid' => 'v1', 'title' => 'Clip', 'visibility' => 'verified_clubs']);
    $other = cpPlayer('No Career');

    $props = cpProps($this, $staff, ['players' => "{$p->id},{$other->id}"]);
    [$col, $empty] = $props['players'];
    expect($col['season'])->toMatchArray(['matches' => 12, 'goals' => 4, 'assists' => 3, 'year' => 2025, 'club' => 'New FC'])
        ->and($col['reliability'])->toBe('trial_day')
        ->and($col['has_video'])->toBeTrue()
        ->and($col['completeness'])->toBe($p->fresh()->completeness)
        ->and($empty['season'])->toBeNull()->and($empty['has_video'])->toBeFalse()->and($empty['reliability'])->toBe('declared');
});

it('shows the contract months only when the player chose to, and never for an under-18', function () {
    $staff = cpStaff();
    $shared = cpPlayer('Shared');
    $free = cpPlayer('Free');
    $notGiven = cpPlayer('Not Given');
    ValueSetting::create(['user_id' => $shared->user_id, 'contract_months' => 14, 'contract_set_on' => today()->subMonths(2), 'contract_visible_to_clubs' => true]);
    ValueSetting::create(['user_id' => $free->user_id, 'contract_months' => 0, 'contract_set_on' => today(), 'contract_visible_to_clubs' => true]);
    ValueSetting::create(['user_id' => $notGiven->user_id, 'league_level' => 'local_amateur', 'contract_visible_to_clubs' => true]);

    $cols = collect(cpProps($this, $staff, ['players' => "{$shared->id},{$free->id},{$notGiven->id}"])['players'])->keyBy('name');
    // Counted down from the day it was saved (14 two months ago → 12).
    expect($cols['Shared']['contract'])->toBe(['state' => 'months', 'months' => 12])
        ->and($cols['Free']['contract'])->toBe(['state' => 'months', 'months' => 0])
        ->and($cols['Not Given']['contract'])->toBe(['state' => 'not_given', 'months' => null]);

    // An under-18 (with a consented guardian, so in the search) is never shown, even with the flag set.
    $minor = cpPlayer('Minor', 16);
    Guardian::create(['guardian_user_id' => User::factory()->create()->id, 'minor_user_id' => $minor->user_id, 'relationship' => 'parent', 'consent_at' => now()]);
    ValueSetting::create(['user_id' => $minor->user_id, 'contract_months' => 20, 'contract_set_on' => today(), 'contract_visible_to_clubs' => true]);
    $col = cpProps($this, $staff, ['players' => (string) $minor->id])['players'][0];
    expect($col['contract'])->toBe(['state' => 'minor', 'months' => null]);
});

it('lets adults (not under-18s) choose to show their contract on My estimated value', function () {
    $adult = cpPlayer('Adult')->user;
    $props = cpValueSettings($this, $adult);
    expect($props)->toMatchArray(['contract_visible_to_clubs' => false, 'contract_shareable' => true]);

    $this->actingAs($adult)->put(route('value.settings'), ['contract_visible_to_clubs' => true])->assertSessionHasNoErrors();
    expect($adult->valueSetting()->first()->contract_visible_to_clubs)->toBeTrue();
    $this->actingAs($adult)->put(route('value.settings'), ['contract_visible_to_clubs' => 'maybe'])->assertSessionHasErrors(['contract_visible_to_clubs' => 'value.errors.invalid_choice']);
    $this->actingAs($adult)->put(route('value.settings'), ['contract_visible_to_clubs' => false])->assertSessionHasNoErrors();
    expect($adult->valueSetting()->first()->contract_visible_to_clubs)->toBeFalse();

    foreach ([cpPlayer('Minor', 16)->user, PlayerProfile::factory()->create(['date_of_birth' => null])->user] as $player) {
        expect(cpValueSettings($this, $player)['contract_shareable'])->toBeFalse();
        $this->actingAs($player)->put(route('value.settings'), ['contract_visible_to_clubs' => true])
            ->assertSessionHasErrors(['contract_visible_to_clubs' => 'value.errors.share_minor']);
        expect(ValueSetting::where('user_id', $player->id)->value('contract_visible_to_clubs'))->not->toBeTrue();
    }
});

it('gives a player only their own column, never other players', function () {
    $other = cpPlayer('Someone Else');
    $me = cpPlayer('Me Myself');
    ValueSetting::create(['user_id' => $me->user_id, 'contract_months' => 9, 'contract_set_on' => today(), 'league_level' => 'african_top_flight']);

    $props = cpProps($this, $me->user, ['players' => (string) $other->id]);
    expect($props['mode'])->toBe('self')
        ->and($props)->not->toHaveKey('pool')->not->toHaveKey('players')
        ->and($props['me']['name'])->toBe('Me Myself')
        ->and($props['myStatus'])->toBe(['hasProfile' => true, 'listed' => true, 'contract' => 'not_shared'])
        ->and($props['me']['contract'])->toBe(['state' => 'not_shared', 'months' => null])
        ->and(json_encode($props))->not->toContain('Someone Else')->not->toContain('"estimate"')->not->toContain('african_top_flight');

    // Shared: the column shows what clubs see.
    ValueSetting::where('user_id', $me->user_id)->update(['contract_visible_to_clubs' => true]);
    $props = cpProps($this, $me->user);
    expect($props['myStatus']['contract'])->toBe('months')->and($props['me']['contract'])->toBe(['state' => 'months', 'months' => 9]);

    // Hidden from the search: told so (clubs can't compare them).
    $me->update(['in_talent_search' => false]);
    expect(cpProps($this, $me->user)['myStatus']['listed'])->toBeFalse();

    // A player without a passport, and an under-18 (contract never shown).
    $bare = User::factory()->create(['role' => 'player']);
    expect(cpProps($this, $bare))->toMatchArray(['mode' => 'self', 'me' => null])
        ->and(cpProps($this, $bare)['myStatus'])->toBe(['hasProfile' => false, 'listed' => false, 'contract' => 'minor']);
    $minor = cpPlayer('Young', 16);
    expect(cpProps($this, $minor->user)['myStatus'])->toMatchArray(['listed' => false, 'contract' => 'minor']);

    // A suspended player gets the explanation only.
    $me->user->forceFill(['status' => 'suspended'])->save();
    expect(cpProps($this, $me->user->fresh()))->toMatchArray(['mode' => 'other'])->not->toHaveKey('me');
});

it('stops when the club loses its verification (Q11)', function () {
    $staff = cpStaff();
    cpPlayer('Someone');
    expect(cpProps($this, $staff)['mode'])->toBe('recruiter');
    Club::recruitingFor($staff)->forceFill(['verification_status' => 'pending'])->save();
    $props = cpProps($this, $staff);
    expect($props['mode'])->toBe('club_unverified')->and($props)->not->toHaveKey('players');
});

it('has its own limiter with the translated message', function () {
    $staff = cpStaff();
    for ($i = 0; $i < 60; $i++) {
        $this->actingAs($staff)->get(route('compare_players'))->assertOk();
    }
    $this->actingAs($staff)->get(route('compare_players'), ['X-Inertia' => 'true'])
        ->assertStatus(429)->assertSeeText('errors.too_many_requests', false);
    // Other pages are not affected.
    $this->actingAs($staff)->get(route('clubs'))->assertOk();
});

it('seeds the demo once: contracts shown by choice and seasons for club@\'s comparison', function () {
    $this->seed(DemoSeeder::class);
    $this->seed(DemoSeeder::class);
    expect(AuditLog::where('action', DemoSeeder::COMPARE_SEEDED_ACTION)->count())->toBe(1);

    $club = User::firstWhere('email', 'club@example.com');
    $props = cpProps($this, $club);
    $pool = collect($props['pool']);
    $key = fn (string $name) => $pool->firstWhere('name', $name)['key'];
    // Shortlist (Aïcha Koné, Yaya Kouamé) first, as the default comparison.
    expect($pool->take(2)->pluck('name')->all())->toBe(['Aïcha Koné', 'Yaya Kouamé'])
        ->and($pool->take(2)->pluck('shortlisted')->all())->toBe([true, true]);

    $cols = collect(cpProps($this, $club, ['players' => implode(',', [$key('Yaya Kouamé'), $key('Aïcha Koné'), $key('Youssef El Idrissi')])])['players'])->keyBy('name');
    expect($cols['Yaya Kouamé']['contract'])->toBe(['state' => 'months', 'months' => 12])
        ->and($cols['Yaya Kouamé']['season'])->toMatchArray(['matches' => 14, 'goals' => 5, 'assists' => 4])
        ->and($cols['Yaya Kouamé']['reliability'])->toBe('club_confirmed')
        ->and($cols['Aïcha Koné']['contract'])->toBe(['state' => 'months', 'months' => 18])
        ->and($cols['Aïcha Koné']['season'])->toMatchArray(['matches' => 16, 'goals' => 11, 'assists' => 4])
        ->and($cols['Youssef El Idrissi']['contract'])->toBe(['state' => 'months', 'months' => 0])
        ->and($cols['Youssef El Idrissi']['reliability'])->toBe('trial_day');

    // A player who hides the contract again keeps it hidden after the next seed.
    $yaya = User::firstWhere('email', 'test@example.com');
    $yaya->valueSetting->update(['contract_visible_to_clubs' => false]);
    $entries = CareerEntry::count();
    $this->seed(DemoSeeder::class);
    expect($yaya->valueSetting->fresh()->contract_visible_to_clubs)->toBeFalse()->and(CareerEntry::count())->toBe($entries);
});
