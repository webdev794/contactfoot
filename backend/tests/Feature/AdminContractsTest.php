<?php

use App\Models\AdminDecision;
use App\Models\AuditLog;
use App\Models\CareerEntry;
use App\Models\Club;
use App\Models\ContractConfirmation;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Models\ValueSetting;
use Illuminate\Notifications\DatabaseNotification;
use Inertia\Testing\AssertableInertia as Assert;

// Administration part 3b › Contract status (decisions.md 2026-12-24): when the club on a player's latest season is not a
// verified Contactfoot club (or two verified clubs share its name), the Contactfoot team confirms or rejects the
// contract status the player declared, so Data › Free agents can list them; bells, audit_log, Undo.

function acAdmin(): User
{
    return User::factory()->admin()->create(['name' => 'Team Admin']);
}

function acProps($test, User $user, string $route = 'admin.contracts', string $component = 'admin/contracts'): array
{
    $out = null;
    $test->actingAs($user)->get(route($route))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out, $component) {
            $p->component($component);
            $out = $p->toArray()['props'];
        });

    return $out;
}

/** An adult player of the talent search who shows $months declared today, with $club on the 2026 season. */
function acPlayer(string $name, string $club, ?int $months = 12, int $age = 22): PlayerProfile
{
    $p = PlayerProfile::factory()->aged($age)->create(['name' => $name, 'position' => 'striker', 'origin_country' => 'SN']);
    ValueSetting::create(['user_id' => $p->user_id, 'contract_months' => $months, 'contract_set_on' => today(), 'contract_visible_to_clubs' => true]);
    CareerEntry::factory()->create(['player_profile_id' => $p->id, 'year' => 2026, 'type' => 'season', 'season' => '2026/27',
        'club_name' => $club, 'matches' => 10]);

    return $p;
}

function acRow(array $props, PlayerProfile $p): ?array
{
    return collect($props['contracts']['rows'])->firstWhere('id', $p->user_id);
}

function acDecide($test, User $admin, PlayerProfile $p, string $decision, ?string $reason = null, ?string $version = null)
{
    $version ??= acRow(acProps($test, $admin), $p)['version'] ?? 'x';

    return $test->actingAs($admin)->from(route('admin.contracts'))->post(route('admin.contracts.decide', ['player' => $p->user_id]),
        array_filter(['decision' => $decision, 'version' => $version, 'reason' => $reason], fn ($v) => $v !== null));
}

function acClubStaff(Club $club): User
{
    $staff = User::factory()->create(['role' => 'club']);
    $club->members()->attach($staff->id, ['member_role' => 'owner']);

    return $staff->fresh();
}

it('lists the statuses no club on Contactfoot can confirm, waiting first, for active admins only', function () {
    $admin = acAdmin();
    $verified = Club::factory()->verified()->create(['name' => 'FC Rivière-Nord']);
    Club::factory()->verified()->create(['name' => 'Etoile FC']);
    Club::factory()->verified()->create(['name' => 'ÉTOILE FC']);
    $notFound = acPlayer('Aïcha Koné', 'AS Lagune Féminines', 18);
    $ambiguous = acPlayer('Youssef El Idrissi', 'Étoile FC', 0);
    $ofClub = acPlayer('Jean Mukendi', 'FC Rivière-Nord');
    $minor = acPlayer('Ibrahima Sow', 'AS Lagune Féminines', 12, 16);

    $this->actingAs(User::factory()->create(['role' => 'club']))->get(route('admin.contracts'))->assertForbidden();
    $props = acProps($this, $admin);
    expect(collect($props['contracts']['rows'])->pluck('name')->sort()->values()->all())->toBe(['Aïcha Koné', 'Youssef El Idrissi'])
        ->and($props['contracts']['waiting'])->toBe(2)->and($props['waiting']['contracts'])->toBe(2);
    $row = acRow($props, $notFound);
    expect($row)->toMatchArray(['club' => 'AS Lagune Féminines', 'why' => 'not_found', 'state' => 'waiting', 'free_agent' => false,
        'declared_months' => 18, 'declared_on' => today()->toDateString(), 'country' => 'SN', 'age' => 22])
        ->and(acRow($props, $ambiguous)['why'])->toBe('ambiguous')
        ->and(json_encode($props['contracts']))->not->toContain('date_of_birth')->not->toContain('@');
    expect(acRow($props, $ofClub))->toBeNull()->and(acRow($props, $minor))->toBeNull();
});

it('confirms a status for a club not on Contactfoot: listed on Free agents as confirmed by the team, bell, audit', function () {
    $admin = acAdmin();
    $p = acPlayer('Aïcha Koné', 'AS Lagune Féminines', 18);
    $viewer = acClubStaff(Club::factory()->verified()->create());

    acDecide($this, $admin, $p, 'confirm')->assertSessionHasNoErrors();
    $c = ContractConfirmation::sole();
    expect($c->only('club_id', 'by_team', 'club_name', 'status', 'contract_months', 'decided_by'))
        ->toBe(['club_id' => null, 'by_team' => true, 'club_name' => 'AS Lagune Féminines', 'status' => 'confirmed', 'contract_months' => 18, 'decided_by' => $admin->id]);
    $d = AdminDecision::where('kind', AdminDecision::CONTRACT)->sole();
    expect($d->only('decision', 'user_id', 'reason'))->toBe(['decision' => 'confirmed', 'user_id' => $p->user_id, 'reason' => null])
        ->and($c->team_decision_id)->toBe($d->id)
        ->and(AuditLog::where('action', 'contract.confirmed')->sole()->meta)->toBe(['by_team' => true, 'decision_id' => $d->id]);
    $bell = DatabaseNotification::where('notifiable_id', $p->user_id)->sole();
    expect($bell->data)->toBe(['key' => 'notifications.admin_contract_confirmed', 'params' => ['club' => 'AS Lagune Féminines'], 'admin_page' => 'free_agents']);

    // Other clubs see the card, confirmed by the team; the player sees their own state.
    $card = collect(acProps($this, $viewer, 'free_agents', 'free-agents/index')['players'])->firstWhere('id', $p->user_id);
    expect($card['contract'])->toBe(['state' => 'months', 'months' => 18, 'club' => 'AS Lagune Féminines', 'confirmed_on' => today()->toDateString(), 'by_team' => true])
        ->and($card['club_level'])->toBeNull();
    $me = acProps($this, $p->user, 'free_agents', 'free-agents/index');
    expect($me['me']['state'])->toBe('team_confirmed')->and($me['card'])->not->toBeNull();
    // The row stays on the tab as decided; the team can change its answer.
    expect(acRow(acProps($this, $admin), $p)['state'])->toBe('confirmed');
});

it('rejects with a reason the player reads; other clubs never see it; a new declaration or club waits again', function () {
    $admin = acAdmin();
    $p = acPlayer('Youssef El Idrissi', 'Atlas Espoirs FC', 0);
    $viewer = acClubStaff(Club::factory()->verified()->create());

    acDecide($this, $admin, $p, 'reject')->assertSessionHasErrors(['reason' => 'admin.errors.reason']);
    acDecide($this, $admin, $p, 'reject', 'ab')->assertSessionHasErrors(['reason' => 'admin.errors.reason']);
    acDecide($this, $admin, $p, 'confirm', version: 'stale')->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    $this->actingAs($admin)->post(route('admin.contracts.decide', ['player' => 999999]), ['decision' => 'confirm', 'version' => 'x'])
        ->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    $this->actingAs($viewer)->post(route('admin.contracts.decide', ['player' => $p->user_id]), ['decision' => 'confirm', 'version' => 'x'])->assertForbidden();

    acDecide($this, $admin, $p, 'reject', 'The club says your contract runs to 2028.')->assertSessionHasNoErrors();
    expect(DatabaseNotification::where('notifiable_id', $p->user_id)->sole()->data['params'])
        ->toBe(['club' => 'Atlas Espoirs FC', 'reason' => 'The club says your contract runs to 2028.']);
    $me = acProps($this, $p->user, 'free_agents', 'free-agents/index')['me'];
    expect($me['state'])->toBe('team_rejected')->and($me['team_reason'])->toBe('The club says your contract runs to 2028.');
    expect(collect(acProps($this, $viewer, 'free_agents', 'free-agents/index')['players'])->firstWhere('id', $p->user_id))->toBeNull();

    // A new club name on the latest season: waiting for the team again.
    CareerEntry::where('player_profile_id', $p->id)->update(['club_name' => 'Atlas Espoirs Academy']);
    expect(acRow(acProps($this, $admin), $p)['state'])->toBe('waiting');
    CareerEntry::where('player_profile_id', $p->id)->update(['club_name' => 'ATLAS  ESPOIRS FC']);
    expect(acRow(acProps($this, $admin), $p)['state'])->toBe('rejected');
    // A new declaration: the decision goes (ValueSetting hook), waiting again.
    ValueSetting::where('user_id', $p->user_id)->first()->update(['contract_months' => 6]);
    expect(ContractConfirmation::count())->toBe(0)->and(acRow(acProps($this, $admin), $p)['state'])->toBe('waiting');
    // The club joins Contactfoot and is verified: that club confirms now, the row leaves the tab.
    Club::factory()->verified()->create(['name' => 'Atlas Espoirs FC']);
    expect(acRow(acProps($this, $admin), $p))->toBeNull()
        ->and(acProps($this, $p->user, 'free_agents', 'free-agents/index')['me']['state'])->toBe('pending');
});

it('undoes a player\'s latest decision: waiting again with a bell; not after a new declaration', function () {
    $admin = acAdmin();
    $p = acPlayer('Aïcha Koné', 'AS Lagune Féminines', 18);
    acDecide($this, $admin, $p, 'confirm')->assertSessionHasNoErrors();
    acDecide($this, $admin, $p, 'reject', 'Not confirmed after all.')->assertSessionHasNoErrors();

    $decided = acProps($this, $admin)['decided'];
    expect(collect($decided)->pluck('undo', 'decision')->all())->toBe(['rejected' => true, 'confirmed' => false])
        ->and($decided[0]['player'])->toBe('Aïcha Koné');
    $this->actingAs($admin)->post(route('admin.contracts.undo', ['decision' => $decided[0]['id']]))->assertSessionHasNoErrors();
    expect(ContractConfirmation::count())->toBe(0)
        ->and(acRow(acProps($this, $admin), $p)['state'])->toBe('waiting')
        ->and(DatabaseNotification::where('notifiable_id', $p->user_id)->get()->pluck('data.key')->all())->toContain('notifications.admin_contract_reset')
        ->and(AuditLog::where('action', 'contract.team_undone')->count())->toBe(1);
    $this->actingAs($admin)->post(route('admin.contracts.undo', ['decision' => $decided[0]['id']]))->assertSessionHasErrors(['decision' => 'admin.errors.changed']);

    acDecide($this, $admin, $p, 'confirm')->assertSessionHasNoErrors();
    ValueSetting::where('user_id', $p->user_id)->first()->update(['contract_months' => 10]);
    expect(collect(acProps($this, $admin)['decided'])->where('undo', true)->count())->toBe(0);
});
