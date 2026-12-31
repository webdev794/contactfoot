<?php

use App\Models\AdminDecision;
use App\Models\AuditLog;
use App\Models\Guardian;
use App\Models\PhotographerProfile;
use App\Models\PlanGift;
use App\Models\PlanRequest;
use App\Models\PlayerProfile;
use App\Models\User;
use Carbon\CarbonInterface;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Auth;
use Inertia\Testing\AssertableInertia as Assert;

// Administration part 3b › Requests (decisions.md 2026-12-24): plan requests, Player Pro gift requests and Photographer
// Pro requests, newest first, with type and status filters; the team marks one contacted or closed with a note kept for
// the team (no payment, plans never change); the member sees the status on Plans; Undo brings back the status before.

function arqAdmin(string $name = 'Team Admin'): User
{
    return User::factory()->admin()->create(['name' => $name]);
}

function arqProps($test, ?User $user, array $query = [], string $route = 'admin.requests', string $component = 'admin/requests'): array
{
    $out = null;
    if ($user === null) {
        Auth::forgetGuards();
    }
    ($user ? $test->actingAs($user) : $test)->get(route($route, $query))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out, $component) {
            $p->component($component);
            $out = $p->toArray()['props'];
        });

    return $out;
}

function arqPlanRequest(string $role = 'coach', string $plan = 'coach_pro', ?CarbonInterface $at = null, string $name = 'Moussa Traoré'): PlanRequest
{
    $user = User::factory()->create(['role' => $role, 'name' => $name, 'email' => strtolower(str_replace(' ', '.', $name)).'@example.org']);

    return PlanRequest::create(['user_id' => $user->id, 'plan' => $plan, 'period' => 'yearly', 'requested_at' => $at ?? now()]);
}

function arqPhotographer(?CarbonInterface $at = null): PhotographerProfile
{
    $user = User::factory()->create(['role' => 'photographer', 'name' => 'Kwame Asante']);
    $profile = PhotographerProfile::create(['user_id' => $user->id, 'name' => 'Studio Lagune Sport', 'city' => 'Abidjan', 'country' => 'CI',
        'services' => ['full_match'], 'listed' => true]);
    $profile->forceFill(['pro_requested_at' => $at ?? now()])->save();

    return $profile->fresh();
}

function arqRow(array $props, string $key): ?array
{
    return collect($props['requests']['rows'])->firstWhere('key', $key);
}

function arqDecide($test, User $admin, string $type, int $id, string $decision, ?string $reason = 'Called back, waiting for plans to open.', ?string $version = null)
{
    $version ??= arqRow(arqProps($test, $admin, ['status' => 'all']), $type.'-'.$id)['version'] ?? 'x';

    return $test->actingAs($admin)->from(route('admin.requests'))->post(route('admin.requests.decide', ['type' => $type, 'id' => $id]),
        array_filter(['decision' => $decision, 'version' => $version, 'reason' => $reason], fn ($v) => $v !== null));
}

it('is a console tab for active admins only, listing the three kinds of request newest first with filters and counts', function () {
    $admin = arqAdmin();
    $plan = arqPlanRequest(at: now()->subDays(3));
    $photo = arqPhotographer(now()->subDay());
    $giver = User::factory()->create(['role' => 'sponsor', 'name' => 'Club des 100']);
    $gift = PlanGift::create(['user_id' => $giver->id, 'recipient' => ' Tendai   Moyo ', 'months' => 12]);
    PlanRequest::where('id', $plan->id)->update(['review_status' => 'closed', 'reviewed_at' => now()]);

    // Guests sign in; other accounts and a suspended admin get 403.
    Auth::forgetGuards();
    $this->get(route('admin.requests'))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create(['role' => 'club']))->get(route('admin.requests'))->assertForbidden();
    $this->actingAs(User::factory()->admin()->create(['status' => 'suspended']))->get(route('admin.requests'))->assertForbidden();

    $props = arqProps($this, $admin);
    // Open (default) = waiting or contacted: the closed plan request is not there.
    expect(collect($props['requests']['rows'])->pluck('key')->all())->toBe(['gift-'.$gift->id, 'photographer-'.$photo->id])
        ->and($props['requests']['types'])->toBe(['plan' => 0, 'gift' => 1, 'photographer' => 1, 'sponsor' => 0])
        ->and($props['requests']['statuses'])->toBe(['open' => 2, 'waiting' => 2, 'contacted' => 0, 'closed' => 1, 'all' => 3])
        ->and($props['waiting']['requests'])->toBe(2);
    $all = arqProps($this, $admin, ['status' => 'all']);
    expect(collect($all['requests']['rows'])->pluck('key')->all())->toBe(['gift-'.$gift->id, 'photographer-'.$photo->id, 'plan-'.$plan->id])
        ->and(collect(arqProps($this, $admin, ['type' => 'plan', 'status' => 'closed'])['requests']['rows'])->pluck('key')->all())->toBe(['plan-'.$plan->id]);

    $row = arqRow($all, 'plan-'.$plan->id);
    expect($row['member'])->toBe(['name' => 'Moussa Traoré', 'role' => 'coach', 'suspended' => false])
        ->and($row['plan'])->toBe('coach_pro')->and($row['period'])->toBe('yearly')->and($row['status'])->toBe('closed')
        ->and(arqRow($all, 'gift-'.$gift->id)['recipient'])->toBe(['kind' => 'other', 'name' => 'Tendai Moyo', 'link_counts' => true])
        ->and(arqRow($all, 'photographer-'.$photo->id)['studio'])->toBe(['name' => 'Studio Lagune Sport', 'city' => 'Abidjan', 'country' => 'CI', 'listed' => true]);
    // No email, phone or date of birth anywhere in the page.
    expect(json_encode([$all['requests'], $all['decided']]))->not->toContain('@example.org')->not->toContain('date_of_birth')->not->toContain('phone');
});

it('names a gift\'s child by first name only while the giver\'s link counts', function () {
    $admin = arqAdmin();
    $parent = User::factory()->create(['role' => 'player', 'name' => 'Akosua Mensah']);
    $child = PlayerProfile::factory()->aged(15)->create(['name' => 'Kofi Mensah'])->user;
    $child->forceFill(['name' => 'Kofi Mensah'])->save();
    $link = Guardian::create(['guardian_user_id' => $parent->id, 'minor_user_id' => $child->id, 'relationship' => 'parent', 'consent_at' => now()]);
    $gift = PlanGift::create(['user_id' => $parent->id, 'for_user_id' => $child->id, 'months' => 6]);

    expect(arqRow(arqProps($this, $admin), 'gift-'.$gift->id)['recipient'])->toBe(['kind' => 'child', 'name' => 'Kofi', 'link_counts' => true]);
    $link->forceFill(['on_hold_at' => now()])->save();
    $row = arqRow(arqProps($this, $admin), 'gift-'.$gift->id);
    expect($row['recipient'])->toBe(['kind' => 'child', 'name' => null, 'link_counts' => false])
        ->and(json_encode($row))->not->toContain('Kofi');
});

it('marks a request contacted then closed with a note for the team; the member sees only the status on Plans', function () {
    $admin = arqAdmin();
    $plan = arqPlanRequest();
    $other = arqPlanRequest(name: 'Salma Benjelloun');

    arqDecide($this, $admin, 'plan', $plan->id, 'contacted', 'Called on 24 Dec, wants the yearly plan.')->assertSessionHasNoErrors();
    $plan->refresh();
    expect($plan->review_status)->toBe('contacted')->and($plan->reviewed_at)->not->toBeNull()
        ->and($plan->plan)->toBe('coach_pro');
    $d = AdminDecision::where('kind', AdminDecision::REQUEST)->sole();
    expect($d->only('decision', 'reason', 'user_id', 'club_id', 'decided_by'))
        ->toBe(['decision' => 'contacted', 'reason' => 'Called on 24 Dec, wants the yearly plan.', 'user_id' => null, 'club_id' => null, 'decided_by' => $admin->id]);
    $log = AuditLog::where('action', 'request.contacted')->sole();
    expect($log->meta)->toBe(['decision_id' => $d->id, 'from' => 'waiting'])->and(json_encode($log->meta))->not->toContain('Called');

    // The member's own Plans page: the status, never the note; another member sees nothing of it.
    $viewer = arqProps($this, $plan->user, [], 'plans', 'plans/index')['viewer'];
    expect($viewer['request']['status'])->toBe('contacted')->and(json_encode($viewer))->not->toContain('Called on');
    expect(arqProps($this, $other->user, [], 'plans', 'plans/index')['viewer']['request']['status'])->toBe('waiting');

    // The same status again, an old version, a missing or too short note: refused.
    arqDecide($this, $admin, 'plan', $plan->id, 'contacted')->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    arqDecide($this, $admin, 'plan', $plan->id, 'closed', version: 'stale')->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    arqDecide($this, $admin, 'plan', $plan->id, 'closed', ' a ')->assertSessionHasErrors(['reason' => 'admin.errors.reason']);
    arqDecide($this, $admin, 'plan', $plan->id, 'closed', str_repeat('x', 301))->assertSessionHasErrors(['reason' => 'admin.errors.reason']);
    arqDecide($this, $admin, 'plan', 999999, 'closed', version: 'x')->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    $this->actingAs(User::factory()->create(['role' => 'club']))->post(route('admin.requests.decide', ['type' => 'plan', 'id' => $plan->id]),
        ['decision' => 'closed', 'version' => 'x', 'reason' => 'Nope'])->assertForbidden();

    arqDecide($this, $admin, 'plan', $plan->id, 'closed', 'Plans are not open yet.')->assertSessionHasNoErrors();
    expect($plan->fresh()->review_status)->toBe('closed')
        ->and(arqProps($this, $plan->user, [], 'plans', 'plans/index')['viewer']['request']['status'])->toBe('closed');
});

it('undoes a request\'s latest decision back to the status before; a new request waits again and can\'t be undone', function () {
    $admin = arqAdmin();
    $plan = arqPlanRequest(name: 'Awa Diallo');
    arqDecide($this, $admin, 'plan', $plan->id, 'contacted')->assertSessionHasNoErrors();
    arqDecide($this, $admin, 'plan', $plan->id, 'closed')->assertSessionHasNoErrors();

    $decided = arqProps($this, $admin)['decided'];
    expect(collect($decided)->pluck('undo', 'decision')->all())->toBe(['closed' => true, 'contacted' => false]);
    $this->actingAs($admin)->post(route('admin.requests.undo', ['decision' => $decided[0]['id']]))->assertSessionHasNoErrors();
    expect($plan->fresh()->review_status)->toBe('contacted')
        ->and(AuditLog::where('action', 'request.undone')->sole()->meta['to'])->toBe('contacted')
        ->and(arqRow(arqProps($this, $admin), 'plan-'.$plan->id)['last']['decision'])->toBe('undone');
    // Undone once: no second undo of the same decision, nor of the earlier one.
    $this->actingAs($admin)->post(route('admin.requests.undo', ['decision' => $decided[0]['id']]))->assertSessionHasErrors(['decision' => 'admin.errors.changed']);

    // The member cancels and asks again: a new request, waiting, nothing to undo.
    $this->actingAs($plan->user)->delete(route('plans.cancel'));
    $this->actingAs($plan->user)->post(route('plans.request'), ['plan' => 'coach_pro', 'period' => 'monthly'])->assertSessionHasNoErrors();
    expect(PlanRequest::sole()->review_status)->toBeNull()
        ->and(collect(arqProps($this, $admin)['decided'])->where('undo', true)->count())->toBe(0)
        ->and(collect(arqProps($this, $admin)['decided'])->first()['gone'])->toBeTrue();
});

it('starts a plan asked for again or a Photographer Pro request ticked again as waiting', function () {
    $admin = arqAdmin();
    $photo = arqPhotographer();
    arqDecide($this, $admin, 'photographer', $photo->id, 'closed')->assertSessionHasNoErrors();
    expect($photo->fresh()->pro_review_status)->toBe('closed')
        ->and(arqProps($this, $photo->user, [], 'plans', 'plans/index')['viewer']['photographer']['status'])->toBe('closed');

    // Saving the profile again with the box still ticked keeps the request and its status.
    $this->actingAs($photo->user)->put(route('photographers.profile'), ['name' => 'Studio Lagune Sport', 'city' => 'Abidjan', 'country' => 'CI',
        'services' => ['full_match'], 'delivery_hours' => 48, 'listed' => true, 'pro_requested' => true])->assertSessionHasNoErrors();
    expect($photo->fresh()->pro_review_status)->toBe('closed');
    // Unticked then ticked again: a new request, waiting.
    foreach ([false, true] as $pro) {
        $this->actingAs($photo->user)->put(route('photographers.profile'), ['name' => 'Studio Lagune Sport', 'city' => 'Abidjan', 'country' => 'CI',
            'services' => ['full_match'], 'delivery_hours' => 48, 'listed' => true, 'pro_requested' => $pro])->assertSessionHasNoErrors();
    }
    expect($photo->fresh()->pro_review_status)->toBeNull()
        ->and(arqProps($this, $photo->user, [], 'plans', 'plans/index')['viewer']['photographer']['status'])->toBe('waiting');

    // A club asking for Club / Agent, then a player request the same plan again: the date stays, the status too.
    $req = arqPlanRequest(role: 'agent', plan: 'club_agent', name: 'Agent Okoro');
    arqDecide($this, $admin, 'plan', $req->id, 'contacted')->assertSessionHasNoErrors();
    $this->actingAs($req->user)->post(route('plans.request'), ['plan' => 'club_agent', 'period' => 'monthly'])->assertSessionHasNoErrors();
    expect($req->fresh()->review_status)->toBe('contacted');
});

it('seeds the demo requests once, with one already contacted by the team', function () {
    $this->seed(DemoSeeder::class);
    $admin = User::where('email', 'admin@example.com')->first();
    $props = arqProps($this, $admin, ['status' => 'all']);
    expect($props['requests']['types'])->toBe(['plan' => 2, 'gift' => 2, 'photographer' => 1, 'sponsor' => 0])
        ->and($props['requests']['statuses']['contacted'])->toBe(1)
        ->and(AuditLog::where('action', DemoSeeder::ADMIN_REQUESTS_SEEDED_ACTION)->count())->toBe(1);
    $this->seed(DemoSeeder::class);
    expect(PlanRequest::count() + PlanGift::count())->toBe(4)->and(AdminDecision::where('kind', AdminDecision::REQUEST)->count())->toBe(1);
});
