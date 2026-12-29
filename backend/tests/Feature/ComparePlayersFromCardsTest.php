<?php

use App\Http\Controllers\ComparePlayersController;
use App\Models\Club;
use App\Models\ClubShortlist;
use App\Models\Guardian;
use App\Models\PlayerProfile;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

// Compare players follow-up (decisions.md 2026-12-29): the "Compare" button of the For clubs player cards opens Compare
// players with ?player=<passport id>: that player in picker 1, the other pickers as without a link (shortlist first).
// Same access rules as the page (verified club staff, the talent search, Q18 for under-18s); a player the club may not
// compare leaves picker 1 empty with the notice compare.not_comparable, never an error, a reason or the player's data.

function cfcProps($test, ?User $user, array $query = [], string $route = 'compare_players'): array
{
    $out = null;
    ($user ? $test->actingAs($user) : $test)->get(route($route, $query))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $out = $p->toArray()['props'];
        });

    return $out;
}

function cfcStaff(bool $verified = true): User
{
    $club = $verified ? Club::factory()->verified()->create() : Club::factory()->create();
    $staff = User::factory()->create(['role' => 'club']);
    $club->members()->attach($staff->id, ['member_role' => 'owner']);

    return $staff->fresh();
}

function cfcPlayer(string $name, int $age = 22, array $profile = []): PlayerProfile
{
    return PlayerProfile::factory()->aged($age)->create(['name' => $name, 'position' => 'striker', 'origin_country' => 'SN', ...$profile]);
}

function cfcNames(array $props): array
{
    return collect($props['players'])->pluck('name')->all();
}

it('gives each For clubs card the passport id its Compare button opens', function () {
    $staff = cfcStaff();
    $p = cfcPlayer('Card Player');

    $card = collect(cfcProps($this, $staff, [], 'clubs')['search']['players'])->firstWhere('name', 'Card Player');
    expect($card['profile'])->toBe($p->id)->and($card['id'])->toBe($p->user_id);
});

it('opens the comparison with the card\'s player in picker 1 and the shortlist next to them', function () {
    $staff = cfcStaff();
    $club = Club::recruitingFor($staff);
    $a = cfcPlayer('Alpha', 22, ['completeness' => 90]);
    $b = cfcPlayer('Bravo', 22, ['completeness' => 80]);
    $c = cfcPlayer('Charlie', 22, ['completeness' => 70]);
    $low = cfcPlayer('Zulu Low', 22, ['completeness' => 5]);
    ClubShortlist::create(['club_id' => $club->id, 'player_user_id' => $c->user_id, 'added_by' => $staff->id]);

    // Not shortlisted, last by completeness: first column, then the shortlist, then the talent search.
    $props = cfcProps($this, $staff, ['player' => (string) $low->id]);
    expect($props['selected'])->toBe([$low->id, $c->id, $a->id])
        ->and(cfcNames($props))->toBe(['Zulu Low', 'Charlie', 'Alpha'])
        ->and($props['notice'])->toBeNull();

    // Shortlisted: never twice.
    $props = cfcProps($this, $staff, ['player' => (string) $c->id]);
    expect($props['selected'])->toBe([$c->id, $a->id, $b->id])->and($props['notice'])->toBeNull();

    // Without a link, or with an empty one: the page as before, no notice.
    foreach ([[], ['player' => '']] as $query) {
        $props = cfcProps($this, $staff, $query);
        expect($props['selected'])->toBe([$c->id, $a->id, $b->id])->and($props['notice'])->toBeNull();
    }

    // A picker change sends ?players=…, which wins over ?player.
    $props = cfcProps($this, $staff, ['player' => (string) $low->id, 'players' => "{$b->id}"]);
    expect($props['selected'])->toBe([$b->id])->and($props['notice'])->toBeNull();
});

it('keeps a player outside the first 100 of the pickers offered when opened from a card', function () {
    $staff = cfcStaff();
    $far = cfcPlayer('Far Player', 22, ['completeness' => 0]);
    PlayerProfile::factory()->count(ComparePlayersController::POOL_MAX)->aged(22)->create(['completeness' => 99]);

    $props = cfcProps($this, $staff, ['player' => (string) $far->id]);
    expect($props['selected'][0])->toBe($far->id)
        ->and(collect($props['pool'])->pluck('key'))->toContain($far->id);
});

it('lets the club compare an under-18 only while a guardian link counts (Q18)', function () {
    $staff = cfcStaff();
    cfcPlayer('Other One');
    $guarded = cfcPlayer('Minor Guarded', 16);
    Guardian::create(['guardian_user_id' => User::factory()->create()->id, 'minor_user_id' => $guarded->user_id,
        'relationship' => 'parent', 'consent_at' => now()]);
    $alone = cfcPlayer('Minor Alone', 16);
    $pending = cfcPlayer('Minor Pending', 16);
    Guardian::create(['guardian_user_id' => User::factory()->create()->id, 'minor_user_id' => $pending->user_id, 'relationship' => 'parent']);
    $onHold = cfcPlayer('Minor On Hold', 16);
    Guardian::create(['guardian_user_id' => User::factory()->create()->id, 'minor_user_id' => $onHold->user_id,
        'relationship' => 'parent', 'consent_at' => now()])->forceFill(['on_hold_at' => now()])->save();

    $props = cfcProps($this, $staff, ['player' => (string) $guarded->id]);
    expect($props['selected'][0])->toBe($guarded->id)->and($props['notice'])->toBeNull()
        ->and($props['players'][0]['minor'])->toBeTrue();

    foreach ([$alone, $pending, $onHold] as $minor) {
        $props = cfcProps($this, $staff, ['player' => (string) $minor->id]);
        expect($props['selected'][0])->toBeNull()
            ->and($props['notice'])->toBe('compare.not_comparable')
            ->and(json_encode($props))->not->toContain($minor->name);
    }
});

it('gives the empty picker and the notice, never an error or the player\'s data, for anyone the club may not compare', function () {
    $staff = cfcStaff();
    $a = cfcPlayer('Alpha', 22, ['completeness' => 90]);
    $b = cfcPlayer('Bravo', 22, ['completeness' => 80]);
    $hidden = cfcPlayer('Hidden Player', 22, ['in_talent_search' => false]);
    $suspended = cfcPlayer('Suspended Player');
    $suspended->user->forceFill(['status' => 'suspended'])->save();
    $noBirth = PlayerProfile::factory()->create(['name' => 'No Birth Date', 'date_of_birth' => null]);

    $unknown = (string) (PlayerProfile::max('id') + 50);
    foreach ([(string) $hidden->id, (string) $suspended->id, (string) $noBirth->id, $unknown, 'abc', '0', '-2', '1.5', ['1', '2']] as $value) {
        $props = cfcProps($this, $staff, ['player' => $value]);
        expect($props['selected'])->toBe([null, $a->id, $b->id])
            ->and(cfcNames($props))->toBe(['Alpha', 'Bravo'])
            ->and($props['notice'])->toBe('compare.not_comparable');
        $json = json_encode($props);
        foreach (['Hidden Player', 'Suspended Player', 'No Birth Date'] as $name) {
            expect($json)->not->toContain($name);
        }
    }

    // The same notice for a part of ?players= that names nobody comparable; a repeat is only dropped.
    expect(cfcProps($this, $staff, ['players' => "{$a->id},{$hidden->id}"])['notice'])->toBe('compare.not_comparable')
        ->and(cfcProps($this, $staff, ['players' => "x,{$a->id}"])['notice'])->toBe('compare.not_comparable')
        ->and(cfcProps($this, $staff, ['players' => ['1']])['notice'])->toBe('compare.not_comparable')
        ->and(cfcProps($this, $staff, ['players' => "{$a->id},{$a->id},{$b->id}"])['notice'])->toBeNull()
        ->and(cfcProps($this, $staff, ['players' => ",{$b->id},"])['notice'])->toBeNull();
});

it('gives nobody but verified club staff anything from a card link', function () {
    $target = cfcPlayer('Target Player');
    $me = cfcPlayer('Me Myself');
    $coach = User::factory()->create(['role' => 'coach']);
    $suspendedStaff = cfcStaff();
    $suspendedStaff->forceFill(['status' => 'suspended'])->save();

    foreach ([null, cfcStaff(false), $coach, $suspendedStaff, $me->user] as $viewer) {
        $props = cfcProps($this, $viewer, ['player' => (string) $target->id]);
        expect($props)->not->toHaveKeys(['pool', 'selected', 'notice'])
            ->and(json_encode($props))->not->toContain('Target Player');
    }
    // The player sees only their own column.
    expect(cfcProps($this, $me->user, ['player' => (string) $target->id])['me']['name'])->toBe('Me Myself');
});
