<?php

use App\Models\AuditLog;
use App\Models\CareerEntry;
use App\Models\Club;
use App\Models\ContractConfirmation;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Models\ValueSetting;
use Database\Seeders\DemoSeeder;
use Illuminate\Notifications\DatabaseNotification;

// Free agents follow-ups (decisions.md 2026-12-29): bells for the clubs' own contract-status decisions. The current
// club's staff get one bell per declaration waiting for them (none for a club not on Contactfoot: the team confirms
// those); the player gets one when the club confirms or rejects (no reason: clubs give none), never twice for the same
// decision. Bells naming the player go with the player's account.

/** A verified club with $staff members. @return array{0: Club, 1: list<User>} */
function fabClub(string $name = 'Lakeside FC', int $staff = 2): array
{
    $club = Club::factory()->verified()->create(['name' => $name]);
    $members = [];
    foreach (range(1, $staff) as $i) {
        $members[] = $u = User::factory()->club()->create();
        $club->members()->attach($u->id, ['member_role' => $i === 1 ? 'owner' : 'staff']);
    }

    return [$club, $members];
}

/** An adult player of the talent search with $clubName on their 2026 season (no contract declared yet). */
function fabPlayer(?string $clubName = 'Lakeside FC', array $over = []): PlayerProfile
{
    $p = PlayerProfile::factory()->aged($over['age'] ?? 22)->create(['name' => $over['name'] ?? 'Moussa Sow', 'position' => 'striker']);
    if ($clubName !== null) {
        CareerEntry::factory()->create(['player_profile_id' => $p->id, 'year' => 2026, 'type' => 'season', 'season' => '2026/27',
            'club_name' => $clubName, 'matches' => 10]);
    }

    return $p;
}

/** The player declares on My estimated value (the page's own request). */
function fabDeclare($test, PlayerProfile $p, ?int $months = 12, bool $shown = true)
{
    return $test->actingAs($p->user)->put(route('value.settings'), ['contract_months' => $months, 'contract_visible_to_clubs' => $shown]);
}

/** @return list<array<string, mixed>> the user's bells of that type (newest first) */
function fabBells(User $user, string $type): array
{
    return $user->notifications()->where('type', 'notifications.contract_'.$type)->latest('id')->get()->pluck('data')->all();
}

function fabDecide($test, User $staff, PlayerProfile $p, string $decision = 'confirm')
{
    $s = ValueSetting::where('user_id', $p->user_id)->first();

    return $test->actingAs($staff)->post(route('free_agents.decide', $p->user_id), [
        'decision' => $decision, 'declared_on' => $s->contract_set_on->toDateString(), 'months' => $s->contract_months,
    ]);
}

it('tells every staff member of the current club once per declaration that a contract status waits for them', function () {
    [$club, [$owner, $staff]] = fabClub();
    [, [$otherStaff]] = fabClub('Harbour City FC', 1);
    $p = fabPlayer();
    fabDeclare($this, $p, 12)->assertSessionHasNoErrors();

    foreach ([$owner, $staff] as $member) {
        expect(fabBells($member, 'waiting'))->toHaveCount(1)
            ->and(fabBells($member, 'waiting')[0])->toBe([
                'key' => 'notifications.contract_waiting', 'params' => ['player' => 'Moussa Sow', 'club' => 'Lakeside FC'], 'contract_player_id' => $p->user_id,
            ]);
    }
    expect(fabBells($otherStaff, 'waiting'))->toBe([])->and($p->user->notifications()->count())->toBe(0);
    // The bell opens Contract confirmations on Free agents.
    $this->actingAs($owner)->getJson(route('notifications.index'))->assertJsonPath('items.0.href', route('free_agents').'#contract-confirmations');

    // The same declaration saved again, other settings, the season edited, the passport saved: no second bell.
    $this->actingAs($p->user)->put(route('value.settings'), ['contract_visible_to_clubs' => true, 'playing_time_pct' => 50])->assertSessionHasNoErrors();
    CareerEntry::where('player_profile_id', $p->id)->sole()->update(['matches' => 12]);
    CareerEntry::where('player_profile_id', $p->id)->sole()->forceFill(['goals' => 3])->save();
    $p->fresh()->forceFill(['height_cm' => 180])->save();
    expect(fabBells($owner, 'waiting'))->toHaveCount(1);

    // A new declaration waits again: one more bell.
    $this->travel(1)->days();
    fabDeclare($this, $p, 6)->assertSessionHasNoErrors();
    expect(fabBells($owner, 'waiting'))->toHaveCount(2)->and(fabBells($staff, 'waiting'))->toHaveCount(2);

    // A new latest season with another verified club: that club's staff are told.
    CareerEntry::factory()->create(['player_profile_id' => $p->id, 'year' => 2027, 'type' => 'season', 'season' => '2027/28',
        'club_name' => 'HARBOUR  city FC', 'matches' => 1]);
    expect(fabBells($otherStaff, 'waiting'))->toHaveCount(1)
        ->and(fabBells($otherStaff, 'waiting')[0]['params'])->toBe(['player' => 'Moussa Sow', 'club' => 'Harbour City FC'])
        ->and(fabBells($owner, 'waiting'))->toHaveCount(2);
});

it('sends no waiting bell when no Contactfoot club can confirm or the club could not see the player', function () {
    [$club, [$owner]] = fabClub();
    $admin = User::factory()->admin()->create();

    // Not shown to clubs, or no months: nothing to confirm.
    $hidden = fabPlayer();
    fabDeclare($this, $hidden, 12, false)->assertSessionHasNoErrors();
    // A club that is not on Contactfoot: the Contactfoot team confirms (Administration › Contract status), no bell.
    $elsewhere = fabPlayer('ASC Bouaké', ['name' => 'Yao Koffi']);
    fabDeclare($this, $elsewhere, 0)->assertSessionHasNoErrors();
    // An under-18 (never shown: the box is refused) and a player out of the talent search.
    $minor = fabPlayer(over: ['age' => 16, 'name' => 'Junior Ba']);
    fabDeclare($this, $minor, 12)->assertSessionHasErrors('contract_visible_to_clubs');
    $out = fabPlayer(over: ['name' => 'Ali Out']);
    $out->forceFill(['in_talent_search' => false])->save();
    fabDeclare($this, $out, 12)->assertSessionHasNoErrors();
    // Declared before naming any club: no bell yet.
    $later = fabPlayer(null, ['name' => 'Late Season']);
    fabDeclare($this, $later, 3)->assertSessionHasNoErrors();

    expect(fabBells($owner, 'waiting'))->toBe([])->and($admin->notifications()->count())->toBe(0);

    // Back in the talent search, or the season added later: the club is told then, once each.
    $out->fresh()->forceFill(['in_talent_search' => true])->save();
    CareerEntry::factory()->create(['player_profile_id' => $later->id, 'year' => 2026, 'type' => 'season', 'season' => '2026/27',
        'club_name' => 'Lakeside FC', 'matches' => 4]);
    expect(collect(fabBells($owner, 'waiting'))->pluck('params.player')->sort()->values()->all())->toBe(['Ali Out', 'Late Season']);
});

it('tells the player once when their club confirms or rejects, with neutral words and no reason', function () {
    [$club, [$owner, $staff]] = fabClub();
    $p = fabPlayer();
    fabDeclare($this, $p, 0)->assertSessionHasNoErrors();

    fabDecide($this, $owner, $p, 'confirm')->assertSessionHasNoErrors();
    expect(fabBells($p->user, 'club_confirmed'))->toBe([
        ['key' => 'notifications.contract_club_confirmed', 'params' => ['club' => 'Lakeside FC'], 'contract_club_id' => $club->id],
    ]);
    $this->actingAs($p->user)->getJson(route('notifications.index'))->assertJsonPath('items.0.href', route('free_agents'));
    // The same answer again (another staff member): no second bell.
    fabDecide($this, $staff, $p, 'confirm')->assertSessionHasNoErrors();
    expect(fabBells($p->user, 'club_confirmed'))->toHaveCount(1);

    // The club changes its answer: the player is told; the staff get no bell about their own decision.
    fabDecide($this, $staff, $p, 'reject')->assertSessionHasNoErrors();
    expect(fabBells($p->user, 'club_rejected'))->toBe([
        ['key' => 'notifications.contract_club_rejected', 'params' => ['club' => 'Lakeside FC'], 'contract_club_id' => $club->id],
    ])->and(fabBells($owner, 'club_rejected'))->toBe([])->and(fabBells($owner, 'waiting'))->toHaveCount(1);
    fabDecide($this, $owner, $p, 'reject')->assertSessionHasNoErrors();
    expect(fabBells($p->user, 'club_rejected'))->toHaveCount(1);

    // A refused decision (another declaration than the one shown) sends nothing.
    $this->actingAs($owner)->post(route('free_agents.decide', $p->user_id), ['decision' => 'confirm', 'declared_on' => today()->subDay()->toDateString(), 'months' => 0])
        ->assertSessionHasErrors(['decision' => 'free_agents.errors.changed']);
    expect($p->user->notifications()->count())->toBe(2);
});

it('removes the club staff\'s bells naming the player when the player erases the account', function () {
    [$club, [$owner]] = fabClub();
    $p = fabPlayer();
    $other = fabPlayer(over: ['name' => 'Kept Player']);
    fabDeclare($this, $p, 12);
    fabDeclare($this, $other, 12);
    fabDecide($this, $owner, $p, 'confirm');
    expect(fabBells($owner, 'waiting'))->toHaveCount(2);

    $this->actingAs($p->user)->delete(route('profile.destroy'), ['password' => 'password'])->assertSessionHasNoErrors();
    expect(fabBells($owner->fresh(), 'waiting'))->toHaveCount(1)
        ->and(fabBells($owner->fresh(), 'waiting')[0]['params']['player'])->toBe('Kept Player')
        ->and(DatabaseNotification::where('notifiable_id', $p->user_id)->where('notifiable_type', (new User)->getMorphClass())->count())->toBe(0)
        ->and(ContractConfirmation::count())->toBe(0);
});

it('seeds one demo bell for club@ (Jean Mukendi waiting), none for the statuses the demo clubs confirmed', function () {
    $this->seed(DemoSeeder::class);
    $this->seed(DemoSeeder::class);
    $club = User::firstWhere('email', 'club@example.com');
    expect(fabBells($club, 'waiting'))->toHaveCount(1)
        ->and(fabBells($club, 'waiting')[0]['params'])->toBe(['player' => 'Jean Mukendi', 'club' => 'FC Rivière-Nord'])
        ->and(DatabaseNotification::where('type', 'notifications.contract_waiting')->count())->toBe(Club::firstWhere('name', 'FC Rivière-Nord')->members()->count())
        ->and(DatabaseNotification::whereIn('type', ['notifications.contract_club_confirmed', 'notifications.contract_club_rejected'])->count())->toBe(0)
        ->and(AuditLog::where('action', DemoSeeder::CONTRACT_BELLS_SEEDED_ACTION)->count())->toBe(1);

    // A database seeded before the bells: the block sends Jean's bell once.
    DatabaseNotification::where('type', 'notifications.contract_waiting')->delete();
    ValueSetting::query()->update(['contract_bell_sent_for' => null]);
    AuditLog::where('action', DemoSeeder::CONTRACT_BELLS_SEEDED_ACTION)->delete();
    $this->seed(DemoSeeder::class);
    $this->seed(DemoSeeder::class);
    expect(fabBells($club, 'waiting'))->toHaveCount(1);
});
