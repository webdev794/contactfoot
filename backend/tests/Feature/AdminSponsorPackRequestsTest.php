<?php

use App\Models\AdminDecision;
use App\Models\AuditLog;
use App\Models\SponsorProfile;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Auth;
use Inertia\Testing\AssertableInertia as Assert;

// Administration › Requests: sponsors' pack requests (decisions.md 2026-12-31). A sponsor's pack request (Sponsors, "My
// sponsor profile") is listed with the other requests; the team marks it contacted or closed with a note for the team
// (admin_decisions kind request, audit request.<decision>); the sponsor sees only the status on Sponsors. Another pack, or
// the pack removed and asked again, waits again.

function aspAdmin(): User
{
    return User::factory()->admin()->create(['name' => 'Team Admin']);
}

function aspSponsor(string $pack = 'trial_day', ?CarbonInterface $at = null, string $name = 'Lagune Telecom'): SponsorProfile
{
    $user = User::factory()->create(['role' => 'sponsor', 'name' => 'Awa Koné', 'email' => 'awa.'.str()->random(8).'@example.org']);
    $profile = SponsorProfile::create(['user_id' => $user->id, 'name' => $name, 'kind' => 'mobile_operator', 'country' => 'CI',
        'offer' => 'Free data bundle to upload your videos.', 'listed' => true]);
    $profile->forceFill(['pack' => $pack, 'pack_requested_at' => $at ?? now()])->save();

    return $profile->fresh();
}

function aspProps($test, User $user, array $query = [], string $route = 'admin.requests', string $component = 'admin/requests'): array
{
    $out = null;
    $test->actingAs($user)->get(route($route, $query))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out, $component) {
            $p->component($component);
            $out = $p->toArray()['props'];
        });

    return $out;
}

function aspRow(array $props, int $id): ?array
{
    return collect($props['requests']['rows'])->firstWhere('key', 'sponsor-'.$id);
}

function aspDecide($test, User $admin, int $id, string $decision, string $reason = 'Called the brand, packs open later.', ?string $version = null)
{
    $version ??= aspRow(aspProps($test, $admin, ['status' => 'all']), $id)['version'] ?? 'x';

    return $test->actingAs($admin)->from(route('admin.requests'))
        ->post(route('admin.requests.decide', ['type' => 'sponsor', 'id' => $id]), ['decision' => $decision, 'version' => $version, 'reason' => $reason]);
}

function aspForm(array $over = []): array
{
    return ['name' => 'Lagune Telecom', 'kind' => 'mobile_operator', 'country' => 'CI', 'offer' => 'Free data bundle to upload your videos.',
        'listed' => true, 'pack' => 'trial_day', ...$over];
}

it('lists sponsors\' pack requests with the brand, the pack and the date, under their own type filter', function () {
    $admin = aspAdmin();
    $pack = aspSponsor('gifted_plans', now()->subDay());
    // A profile without a pack, a pack of an account that is no longer a sponsor: not requests.
    $none = aspSponsor('trial_day', name: 'No Pack Brand');
    $none->forceFill(['pack' => null, 'pack_requested_at' => null])->save();
    $gone = aspSponsor('visibility', name: 'Ex Sponsor');
    $gone->user->forceFill(['role' => 'player'])->save();

    $props = aspProps($this, $admin);
    expect($props['requests']['types']['sponsor'])->toBe(1)
        ->and($props['waiting']['requests'])->toBe(1)
        ->and(collect($props['requests']['rows'])->pluck('key')->all())->toBe(['sponsor-'.$pack->id]);
    $row = aspRow($props, $pack->id);
    expect($row)->toMatchArray([
        'type' => 'sponsor',
        'status' => 'waiting',
        'status_at' => null,
        'pack' => 'gifted_plans',
        'requested_at' => $pack->pack_requested_at->toIso8601String(),
        'member' => ['name' => 'Awa Koné', 'role' => 'sponsor', 'suspended' => false],
        'brand' => ['name' => 'Lagune Telecom', 'kind' => 'mobile_operator', 'country' => 'CI', 'listed' => true],
    ])->and(json_encode($row))->not->toContain('@example.org');

    $only = aspProps($this, $admin, ['type' => 'sponsor', 'status' => 'all']);
    expect(collect($only['requests']['rows'])->pluck('type')->unique()->all())->toBe(['sponsor'])
        ->and($only['requests']['total'])->toBe(1);
});

it('lets active admins only mark a pack request contacted then closed, with a note for the team and an audit row', function () {
    $admin = aspAdmin();
    $pack = aspSponsor();

    // Other accounts, the sponsor itself and a suspended admin: 403; guests sign in.
    foreach ([User::factory()->create(['role' => 'club']), $pack->user, User::factory()->admin()->create(['status' => 'suspended'])] as $who) {
        $this->actingAs($who)->get(route('admin.requests'))->assertForbidden();
        $this->actingAs($who)->post(route('admin.requests.decide', ['type' => 'sponsor', 'id' => $pack->id]),
            ['decision' => 'closed', 'version' => 'x', 'reason' => 'Nope nope'])->assertForbidden();
    }
    Auth::forgetGuards();
    $this->post(route('admin.requests.decide', ['type' => 'sponsor', 'id' => $pack->id]), ['decision' => 'closed', 'version' => 'x', 'reason' => 'Nope'])
        ->assertRedirect(route('login'));
    expect($pack->fresh()->pack_review_status)->toBeNull();

    aspDecide($this, $admin, $pack->id, 'contacted', 'Called on 31 Dec, interested in a trial day.')->assertSessionHasNoErrors();
    $fresh = $pack->fresh();
    expect($fresh->pack_review_status)->toBe('contacted')->and($fresh->pack_reviewed_at)->not->toBeNull()
        ->and($fresh->pack)->toBe('trial_day')->and($fresh->pack_requested_at->equalTo($pack->pack_requested_at))->toBeTrue();
    $d = AdminDecision::where('kind', AdminDecision::REQUEST)->sole();
    expect($d->only('decision', 'reason', 'user_id', 'club_id', 'decided_by', 'subject_id'))
        ->toBe(['decision' => 'contacted', 'reason' => 'Called on 31 Dec, interested in a trial day.', 'user_id' => null, 'club_id' => null,
            'decided_by' => $admin->id, 'subject_id' => $pack->id])
        ->and($d->subject_type)->toBe($pack->getMorphClass());
    $log = AuditLog::where('action', 'request.contacted')->sole();
    expect($log->meta)->toBe(['decision_id' => $d->id, 'from' => 'waiting'])->and(json_encode($log->meta))->not->toContain('Called');

    $row = aspRow(aspProps($this, $admin), $pack->id);
    expect($row['status'])->toBe('contacted')->and($row['last']['decision'])->toBe('contacted')
        ->and($row['last']['reason'])->toBe('Called on 31 Dec, interested in a trial day.');

    // The same status again, a stale version (the page before the decision): refused as changed.
    aspDecide($this, $admin, $pack->id, 'contacted')->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    aspDecide($this, $admin, $pack->id, 'closed', version: 'stale')->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    aspDecide($this, $admin, $pack->id, 'closed', ' a ')->assertSessionHasErrors(['reason' => 'admin.errors.reason']);

    aspDecide($this, $admin, $pack->id, 'closed', 'Packs are not open yet.')->assertSessionHasNoErrors();
    expect($pack->fresh()->pack_review_status)->toBe('closed')
        ->and(AuditLog::where('action', 'request.closed')->sole()->meta['from'])->toBe('contacted');
    // Undo brings back "contacted".
    $decided = aspProps($this, $admin)['decided'];
    expect($decided[0])->toMatchArray(['type' => 'sponsor', 'member' => 'Awa Koné', 'decision' => 'closed', 'undo' => true, 'gone' => false]);
    $this->actingAs($admin)->post(route('admin.requests.undo', ['decision' => $decided[0]['id']]))->assertSessionHasNoErrors();
    expect($pack->fresh()->pack_review_status)->toBe('contacted');
});

it('refuses a decision on a page shown before the sponsor changed its pack', function () {
    $admin = aspAdmin();
    $pack = aspSponsor();
    $shown = aspRow(aspProps($this, $admin), $pack->id)['version'];

    // Same second, another pack: the version still changes (the pack is part of it).
    $pack->forceFill(['pack' => 'visibility'])->save();
    aspDecide($this, $admin, $pack->id, 'contacted', version: $shown)->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    expect($pack->fresh()->pack_review_status)->toBeNull();

    // The sponsor removes the pack: no longer a request (404-like "changed").
    $pack->forceFill(['pack' => null, 'pack_requested_at' => null])->save();
    aspDecide($this, $admin, $pack->id, 'contacted', version: 'x')->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
});

it('shows the sponsor the team\'s status on its panel, never the note; another pack waits again', function () {
    $admin = aspAdmin();
    $pack = aspSponsor();
    $sponsor = $pack->user;

    $mine = aspProps($this, $sponsor, [], 'sponsors', 'sponsors/index')['myProfile'];
    expect($mine)->toMatchArray(['pack' => 'trial_day', 'pack_status' => 'waiting', 'pack_status_at' => null]);

    aspDecide($this, $admin, $pack->id, 'contacted', 'Spoke to the marketing lead.')->assertSessionHasNoErrors();
    $mine = aspProps($this, $sponsor, [], 'sponsors', 'sponsors/index')['myProfile'];
    expect($mine['pack_status'])->toBe('contacted')
        ->and($mine['pack_status_at'])->toBe($pack->fresh()->pack_reviewed_at->toIso8601String())
        ->and(json_encode($mine))->not->toContain('marketing lead');

    // Saving the profile with the same pack keeps the request and its status.
    $this->actingAs($sponsor)->put(route('sponsors.profile'), aspForm(['listed' => false]))->assertSessionHasNoErrors();
    expect($pack->fresh()->pack_review_status)->toBe('contacted');

    aspDecide($this, $admin, $pack->id, 'closed')->assertSessionHasNoErrors();
    expect(aspProps($this, $sponsor, [], 'sponsors', 'sponsors/index')['myProfile']['pack_status'])->toBe('closed');

    // Another pack: a new request, waiting; the earlier decisions can no longer be undone.
    $this->travel(1)->minutes();
    $this->actingAs($sponsor)->put(route('sponsors.profile'), aspForm(['pack' => 'visibility']))->assertSessionHasNoErrors();
    expect($pack->fresh()->only('pack', 'pack_review_status', 'pack_reviewed_at'))
        ->toBe(['pack' => 'visibility', 'pack_review_status' => null, 'pack_reviewed_at' => null])
        ->and(aspProps($this, $sponsor, [], 'sponsors', 'sponsors/index')['myProfile']['pack_status'])->toBe('waiting')
        ->and(collect(aspProps($this, $admin)['decided'])->where('undo', true)->count())->toBe(0)
        ->and(collect(aspProps($this, $admin)['decided'])->pluck('gone')->unique()->all())->toBe([true])
        ->and(aspRow(aspProps($this, $admin), $pack->id)['last'])->toBeNull();

    // No pack: no status, the request leaves the tab, the decisions say "cancelled".
    $this->actingAs($sponsor)->put(route('sponsors.profile'), aspForm(['pack' => null]))->assertSessionHasNoErrors();
    expect(aspProps($this, $sponsor, [], 'sponsors', 'sponsors/index')['myProfile']['pack_status'])->toBeNull()
        ->and(aspRow(aspProps($this, $admin, ['status' => 'all']), $pack->id))->toBeNull()
        ->and(collect(aspProps($this, $admin)['decided'])->pluck('gone')->unique()->all())->toBe([true]);
});

it('puts the pack request status in the sponsor\'s copy of its data', function () {
    $admin = aspAdmin();
    $pack = aspSponsor();
    aspDecide($this, $admin, $pack->id, 'closed', 'Not open yet, told by phone.')->assertSessionHasNoErrors();

    $data = $this->actingAs($pack->user)->get(route('account.export'))->assertOk()->json();
    $profile = $data['sponsorProfile'][0] ?? $data['sponsorProfile'];
    expect($profile['pack'])->toBe('trial_day')->and($profile['pack_review_status'])->toBe('closed')
        ->and($profile['pack_reviewed_at'])->not->toBeNull()
        ->and(json_encode($data))->not->toContain('told by phone');
});

it('has the new Requests texts in all 8 languages, and the sponsor\'s status reuses the Plans texts', function () {
    $dir = base_path('../packages/shared/src/i18n/locales');
    $keys = ['admin.requests.type.sponsor', 'admin.requests.pack_line', 'admin.requests.brand', 'admin.requests.not_listed_sponsor',
        'admin.requests.sponsor_contacted_text', 'admin.requests.sponsor_closed_text', 'admin.requests.intro',
        'pricing.review.waiting', 'pricing.review.contacted', 'pricing.review.closed'];
    $en = json_decode(file_get_contents("$dir/en.json"), true);
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $messages = json_decode(file_get_contents("$dir/$lang.json"), true);
        expect(array_values(array_filter($keys, fn ($k) => ($messages[$k] ?? '') === '')))->toBe([], "$lang is missing keys");
        expect($messages['admin.requests.pack_line'])->toContain('{pack}')->toContain('{price}')
            ->and($messages['admin.requests.brand'])->toContain('{name}')->toContain('{kind}')->toContain('{country}')
            ->and($messages['pricing.review.contacted'])->toContain('{date}');
        if ($lang !== 'en') {
            expect($messages['admin.requests.sponsor_closed_text'])->not->toBe($en['admin.requests.sponsor_closed_text']);
        }
    }
    expect($en['admin.requests.intro'])->toContain('sponsor packs');
    $page = file_get_contents(resource_path('js/pages/admin/requests.tsx'));
    expect($page)->toContain("'sponsor'")->toContain('admin.requests.pack_line');
});

it('addresses the reader as "Sie" in every German text of the Plans and Sponsors pages, the shared status lines too', function () {
    $de = json_decode(file_get_contents(base_path('../packages/shared/src/i18n/locales/de.json')), true);
    $texts = array_filter($de, fn ($key) => str_starts_with($key, 'pricing.') || str_starts_with($key, 'sponsors.'), ARRAY_FILTER_USE_KEY);
    expect(count($texts))->toBeGreaterThan(100)
        ->and(array_keys(array_filter($texts, fn ($text) => preg_match('/\b(du|dich|dir|dein\w*)\b/iu', $text))))->toBe([])
        ->and($de['pricing.review.contacted'])->toBe('Contactfoot hat Sie am {date} dazu kontaktiert.');
});
