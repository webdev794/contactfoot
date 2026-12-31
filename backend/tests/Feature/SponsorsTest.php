<?php

use App\Models\AuditLog;
use App\Models\Conversation;
use App\Models\Guardian;
use App\Models\PlayerProfile;
use App\Models\SponsorApplication;
use App\Models\SponsorProfile;
use App\Models\SponsorText;
use App\Models\User;
use App\Services\ScamSignals;
use Database\Seeders\DemoSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Inertia\Testing\AssertableInertia as Assert;

// Network › Sponsors: listed sponsor programmes (declared, never "verified"), Apply (no message, no money; under-18s only
// through a consented parent, who is the only one the sponsor sees and writes to), sponsors fill in their programme and
// ask for a pack (a request only: no payment system).

function spProps($test, ?User $user, array $query = []): array
{
    $out = null;
    ($user ? $test->actingAs($user) : $test)->get(route('sponsors', $query))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $p->component('sponsors/index');
            $out = $p->toArray()['props'];
        });

    return $out;
}

/** A sponsor account with its programme; its texts approved by the team (part 2b, B84) unless $approved is false. */
function spSponsor(string $brand = 'Atlas Sportswear', array $profile = [], bool $approved = true): User
{
    $user = User::factory()->create(['role' => 'sponsor', 'name' => 'Owner of '.$brand, 'phone' => '+212 6'.random_int(10000000, 99999999)]);
    $saved = SponsorProfile::create([
        'user_id' => $user->id, 'name' => $brand, 'kind' => 'kit_supplier', 'country' => 'MA',
        'offer' => 'Full kit for 20 young players each season.', 'listed' => true, ...$profile,
    ]);
    if ($approved) {
        SponsorText::where('sponsor_profile_id', $saved->id)->update(['status' => SponsorText::APPROVED, 'decided_at' => now()]);
    }

    return $user->fresh();
}

function spPlayer(int $age = 21): User
{
    return PlayerProfile::factory()->aged($age)->create(['position' => 'striker', 'origin_country' => 'CI'])->user->fresh();
}

/** A parent (adult player without a date of birth) linked to a 15-year-old, consent given unless $consent is false. */
function spGuardian(bool $consent = true): array
{
    $guardian = User::factory()->create(['role' => 'player', 'name' => 'Akosua Mensah']);
    $child = PlayerProfile::factory()->aged(15)->create(['name' => 'Kofi Mensah'])->user;
    $child->forceFill(['name' => 'Kofi Mensah'])->save();
    Guardian::create(['guardian_user_id' => $guardian->id, 'minor_user_id' => $child->id, 'relationship' => 'parent', 'consent_at' => $consent ? now() : null]);

    return [$guardian->fresh(), $child->fresh()];
}

function spForm(array $over = []): array
{
    return ['name' => '  Lagune   Telecom ', 'kind' => 'mobile_operator', 'country' => 'CI', 'offer' => " Free data bundle\n to upload your videos. ",
        'listed' => true, 'pack' => null, ...$over];
}

it('shows listed programmes to guests, without private data, never as checked, and is a built page', function () {
    $shown = spSponsor('Atlas Sportswear');
    spSponsor('Hidden Brand', ['listed' => false]);
    spSponsor('Suspended Brand')->forceFill(['status' => 'suspended'])->save();
    spSponsor('Now A Player')->forceFill(['role' => 'player'])->save();
    User::factory()->create(['role' => 'sponsor', 'name' => 'No Profile Yet']);

    $props = spProps($this, null);
    expect(collect($props['sponsors'])->pluck('name')->all())->toBe(['Atlas Sportswear'])
        ->and($props['sponsors'][0])->toBe([
            'id' => $shown->id, 'name' => 'Atlas Sportswear', 'kind' => 'kit_supplier', 'country' => 'MA',
            'offer' => 'Full kit for 20 young players each season.', 'checked' => false, 'not_confirmed' => false,
            // Women's football programme (decisions.md 2026-12-31): not marked unless the sponsor ticks it.
            'womens' => false, 'applications' => [],
        ])
        ->and($props['viewer'])->toBe(['id' => null, 'isSponsor' => false, 'canSelf' => false, 'canChild' => false, 'children' => [], 'applyBlock' => null])
        ->and($props['myProfile'])->toBeNull()
        ->and($props['received'])->toBe([])
        ->and($props['options']['packs'])->toBe(['trial_day', 'gifted_plans', 'visibility']);
    expect(json_encode($props))->not->toContain($shown->email)->not->toContain(substr($shown->phone, 5))->not->toContain('Owner of');

    $pages = json_decode(file_get_contents(base_path('routes/pages.json')), true);
    expect(collect($pages)->firstWhere('id', 'sponsors')['built'])->toBeTrue();
});

it('tells each account whether it can apply for itself or for its child', function () {
    spSponsor();
    $cases = [
        'adult' => [spPlayer(), true, false, null],
        'minor' => [spPlayer(16), false, false, 'minor'],
        'no date of birth' => [User::factory()->create(['role' => 'player']), false, false, 'date_of_birth_required'],
        'coach' => [User::factory()->create(['role' => 'coach']), false, false, 'wrong_role'],
        'club' => [User::factory()->create(['role' => 'club']), false, false, 'wrong_role'],
        'sponsor' => [spSponsor('Other Brand'), false, false, 'wrong_role'],
        'suspended' => [tap(spPlayer(), fn (User $u) => $u->forceFill(['status' => 'suspended'])->save()), false, false, 'suspended'],
        'guardian' => [spGuardian()[0], false, true, null],
        'guardian without consent' => [spGuardian(false)[0], false, false, 'date_of_birth_required'],
    ];
    foreach ($cases as $name => [$user, $self, $child, $block]) {
        expect(spProps($this, $user)['viewer'])->toMatchArray(['canSelf' => $self, 'canChild' => $child, 'applyBlock' => $block], $name);
    }
    // A parent who is also an adult player with a date of birth may choose.
    [$guardian] = spGuardian();
    PlayerProfile::factory()->aged(40)->create(['user_id' => $guardian->id]);
    expect(spProps($this, $guardian->fresh())['viewer'])->toMatchArray(['canSelf' => true, 'canChild' => true, 'applyBlock' => null]);
});

it('lets an adult player apply once, rings the sponsor\'s bell, and withdraw', function () {
    $sponsor = spSponsor();
    $player = spPlayer();

    $this->actingAs($player)->post(route('sponsors.apply', $sponsor), ['message' => 'ignored'])->assertRedirect(route('sponsors'))->assertSessionHasNoErrors();
    $application = SponsorApplication::sole();
    expect($application->user_id)->toBe($player->id)->and($application->for_child)->toBeFalse()
        ->and($sponsor->notifications()->count())->toBe(1)
        ->and($sponsor->notifications()->first()->type)->toBe('notifications.sponsor_application');
    // The bell links to the page.
    $this->actingAs($sponsor)->getJson(route('notifications.index'))->assertOk()
        ->assertJsonPath('items.0.key', 'notifications.sponsor_application')
        ->assertJsonPath('items.0.href', route('sponsors'));
    expect(collect(spProps($this, $player)['sponsors'])->firstWhere('id', $sponsor->id)['applications'])
        ->toBe([['id' => $application->id, 'for_child' => false, 'child_id' => null, 'child_name' => null, 'ended' => false]]);

    $this->actingAs($player)->post(route('sponsors.apply', $sponsor))->assertSessionHasErrors(['apply' => 'sponsors.errors.already_applied']);
    expect(SponsorApplication::count())->toBe(1)->and($sponsor->notifications()->count())->toBe(1);

    $this->actingAs($player)->delete(route('sponsors.withdraw', $sponsor))->assertRedirect(route('sponsors'));
    expect(SponsorApplication::count())->toBe(0);
    // Withdrawing twice is harmless; a non-sponsor id is 404.
    $this->actingAs($player)->delete(route('sponsors.withdraw', $sponsor))->assertRedirect(route('sponsors'));
    $this->actingAs($player)->delete(route('sponsors.withdraw', $player))->assertNotFound();
});

it('refuses applications from minors, players without a date of birth, other roles and suspended accounts', function () {
    $sponsor = spSponsor();
    $this->post(route('sponsors.apply', $sponsor))->assertRedirect(route('login'));
    $refused = [
        'sponsors.errors.minor' => [spPlayer(17), false],
        'sponsors.errors.date_of_birth_required' => [User::factory()->create(['role' => 'player']), false],
        'sponsors.errors.wrong_role' => [User::factory()->create(['role' => 'agent']), false],
        'sponsors.errors.suspended' => [tap(spPlayer(), fn (User $u) => $u->forceFill(['status' => 'suspended'])->save()), false],
        'sponsors.errors.not_guardian' => [spPlayer(), true],
    ];
    foreach ($refused as $error => [$user, $forChild]) {
        $this->actingAs($user)->post(route('sponsors.apply', $sponsor), ['for_child' => $forChild])->assertSessionHasErrors(['apply' => $error]);
    }
    // A sponsor applying to another one (even "for a child").
    $this->actingAs(spSponsor('Other'))->post(route('sponsors.apply', $sponsor), ['for_child' => true])
        ->assertSessionHasErrors(['apply' => 'sponsors.errors.wrong_role']);
    $this->actingAs(spPlayer())->post(route('sponsors.apply', $sponsor), ['for_child' => 'yes'])
        ->assertSessionHasErrors(['for_child' => 'sponsors.errors.invalid']);
    expect(SponsorApplication::count())->toBe(0)->and($sponsor->notifications()->count())->toBe(0);
});

it('only takes applications for programmes shown on the page', function () {
    $player = spPlayer();
    $hidden = spSponsor('Hidden', ['listed' => false]);
    $suspended = tap(spSponsor('Suspended'), fn (User $u) => $u->forceFill(['status' => 'suspended'])->save());
    $noProfile = User::factory()->create(['role' => 'sponsor']);
    foreach ([$hidden, $suspended, $noProfile, spPlayer()] as $target) {
        $this->actingAs($player)->post(route('sponsors.apply', $target))->assertNotFound();
    }
    $this->actingAs($player)->post(route('sponsors.apply', 999999))->assertNotFound();
    expect(SponsorApplication::count())->toBe(0);
});

it('lets a consented parent apply for a child: the sponsor sees and writes to the parent only', function () {
    $sponsor = spSponsor();
    [$guardian, $child] = spGuardian();
    $adult = spPlayer();
    $adult->forceFill(['name' => 'Yaya Kouamé'])->save();

    $this->actingAs($guardian)->post(route('sponsors.apply', $sponsor), ['for_child' => true])->assertSessionHasNoErrors();
    $this->actingAs($adult)->post(route('sponsors.apply', $sponsor))->assertSessionHasNoErrors();
    expect(SponsorApplication::where('user_id', $guardian->id)->sole()->for_child)->toBeTrue();
    // The child never applies, even through the parent's form value.
    $this->actingAs($child)->post(route('sponsors.apply', $sponsor), ['for_child' => true])->assertSessionHasErrors(['apply' => 'sponsors.errors.minor']);

    $props = spProps($this, $sponsor);
    expect($props['received'])->toHaveCount(2)
        ->and($props['received'][0])->toMatchArray(['user_id' => $adult->id, 'name' => 'Yaya Kouamé', 'for_child' => false, 'position' => 'striker', 'country' => 'CI'])
        ->and($props['received'][1])->toMatchArray(['user_id' => $guardian->id, 'name' => 'Akosua Mensah', 'for_child' => true, 'position' => null, 'country' => null]);
    $json = json_encode($props['received']);
    expect($json)->not->toContain('Kofi')->not->toContain($guardian->email)->not->toContain($adult->email)->not->toContain('date_of_birth');

    // "Message": the sponsor can write to the parent and the adult (Messages rules), never to the child.
    $this->actingAs($sponsor)->post(route('messages.contact', $guardian))->assertRedirect();
    $this->actingAs($sponsor)->post(route('messages.contact', $adult))->assertRedirect();
    $this->actingAs($sponsor)->post(route('messages.contact', $child))->assertSessionHasErrors(['message' => 'messages.errors.protected']);
    expect(Conversation::count())->toBe(2);

    // Consent withdrawn: the parent's application is no longer shown to the sponsor.
    Guardian::where('guardian_user_id', $guardian->id)->update(['consent_at' => null]);
    expect(collect(spProps($this, $sponsor)['received'])->pluck('user_id')->all())->toBe([$adult->id]);
});

it('never lets an under-18 "guardian" apply for a child, so the sponsor never sees a minor\'s name (B82)', function () {
    $sponsor = spSponsor();
    $young = spPlayer(16);
    $kid = spPlayer(14);
    Guardian::create(['guardian_user_id' => $young->id, 'minor_user_id' => $kid->id, 'relationship' => 'sibling', 'consent_at' => now()]);

    expect(spProps($this, $young)['viewer'])->toMatchArray(['canSelf' => false, 'canChild' => false, 'applyBlock' => 'minor']);
    $this->actingAs($young)->post(route('sponsors.apply', $sponsor), ['for_child' => true])->assertSessionHasErrors(['apply' => 'sponsors.errors.minor']);
    expect(SponsorApplication::count())->toBe(0);

    // An application stored earlier (e.g. before the date of birth was filled in) is not shown to the sponsor.
    SponsorApplication::create(['sponsor_profile_id' => $sponsor->sponsorProfile->id, 'user_id' => $young->id, 'for_child' => true]);
    expect(spProps($this, $sponsor)['received'])->toBe([]);
});

it('lets a parent who is also an adult player apply for themselves and for each child, once each (B83)', function () {
    $sponsor = spSponsor();
    [$parent, $kofi] = spGuardian();
    PlayerProfile::factory()->aged(40)->create(['user_id' => $parent->id, 'position' => 'goalkeeper', 'origin_country' => 'GH']);
    $ama = PlayerProfile::factory()->aged(12)->create()->user;
    $ama->forceFill(['name' => 'Ama Mensah'])->save();
    Guardian::create(['guardian_user_id' => $parent->id, 'minor_user_id' => $ama->id, 'relationship' => 'parent', 'consent_at' => now()]);
    // Not the parent's children for applying: no consent, turned 18, suspended, or someone else's child.
    $noConsent = spPlayer(10);
    Guardian::create(['guardian_user_id' => $parent->id, 'minor_user_id' => $noConsent->id, 'relationship' => 'parent', 'consent_at' => null]);
    $grownUp = spPlayer(19);
    Guardian::create(['guardian_user_id' => $parent->id, 'minor_user_id' => $grownUp->id, 'relationship' => 'parent', 'consent_at' => now()]);
    [, $otherChild] = spGuardian();
    $parent = $parent->fresh();

    expect(spProps($this, $parent)['viewer'])->toMatchArray([
        'canSelf' => true, 'canChild' => true, 'applyBlock' => null,
        'children' => [['id' => $kofi->id, 'name' => 'Kofi'], ['id' => $ama->id, 'name' => 'Ama']],
    ]);

    // Two children: the parent must say which one.
    $this->actingAs($parent)->post(route('sponsors.apply', $sponsor), ['for_child' => true])->assertSessionHasErrors(['apply' => 'sponsors.errors.choose_child']);
    foreach ([$noConsent, $grownUp, $otherChild] as $notMine) {
        $this->actingAs($parent)->post(route('sponsors.apply', $sponsor), ['for_child' => true, 'child_id' => $notMine->id])
            ->assertSessionHasErrors(['apply' => 'sponsors.errors.not_guardian']);
    }
    $this->actingAs($parent)->post(route('sponsors.apply', $sponsor))->assertSessionHasNoErrors();
    $this->actingAs($parent)->post(route('sponsors.apply', $sponsor), ['for_child' => true, 'child_id' => $kofi->id])->assertSessionHasNoErrors();
    $this->actingAs($parent)->post(route('sponsors.apply', $sponsor), ['for_child' => true, 'child_id' => $ama->id])->assertSessionHasNoErrors();
    // Once per person applied for.
    $this->actingAs($parent)->post(route('sponsors.apply', $sponsor))->assertSessionHasErrors(['apply' => 'sponsors.errors.already_applied']);
    $this->actingAs($parent)->post(route('sponsors.apply', $sponsor), ['for_child' => true, 'child_id' => $kofi->id])
        ->assertSessionHasErrors(['apply' => 'sponsors.errors.already_applied_child']);
    expect(SponsorApplication::count())->toBe(3)->and($sponsor->notifications()->count())->toBe(3);
    // The child's other parent can't apply for the same child a second time either.
    $second = User::factory()->create(['role' => 'player']);
    Guardian::create(['guardian_user_id' => $second->id, 'minor_user_id' => $kofi->id, 'relationship' => 'parent', 'consent_at' => now()]);
    $this->actingAs($second)->post(route('sponsors.apply', $sponsor), ['for_child' => true])
        ->assertSessionHasErrors(['apply' => 'sponsors.errors.already_applied_child']);

    // The parent's own card says for whom each application is (the parent sees their children's first names).
    $mine = collect(spProps($this, $parent)['sponsors'])->firstWhere('id', $sponsor->id)['applications'];
    expect(collect($mine)->map(fn ($a) => [$a['for_child'], $a['child_name']])->all())->toBe([[false, null], [true, 'Kofi'], [true, 'Ama']]);

    // The sponsor sees three applications by the parent, which ones are for a child, never a child's name or id.
    $received = spProps($this, $sponsor)['received'];
    expect(collect($received)->map(fn ($r) => [$r['user_id'], $r['for_child'], $r['position']])->all())
        ->toBe([[$parent->id, true, null], [$parent->id, true, null], [$parent->id, false, 'goalkeeper']]);
    $json = json_encode($received);
    expect($json)->not->toContain('Kofi')->not->toContain('Ama')->not->toContain('"child')->not->toContain('for_user_id');
    $export = $this->actingAs($sponsor)->getJson(route('account.export'))->assertOk()->json('sponsorApplicationsReceived');
    expect(json_encode($export))->not->toContain('for_user_id')->not->toContain('Kofi');

    // Consent withdrawn for one child: only that child's application disappears for the sponsor.
    Guardian::where('guardian_user_id', $parent->id)->where('minor_user_id', $ama->id)->update(['consent_at' => null]);
    expect(spProps($this, $sponsor)['received'])->toHaveCount(2);

    // Withdraw one application: the others stay.
    $kofiApplication = SponsorApplication::where('for_user_id', $kofi->id)->sole();
    $this->actingAs($parent)->delete(route('sponsors.withdraw', ['user' => $sponsor, 'application' => $kofiApplication->id]))->assertRedirect(route('sponsors'));
    expect(SponsorApplication::pluck('for_user_id')->sort()->values()->all())->toBe(collect([$parent->id, $ama->id])->sort()->values()->all());
    // Someone else's application id withdraws nothing.
    $this->actingAs(spPlayer())->delete(route('sponsors.withdraw', ['user' => $sponsor, 'application' => SponsorApplication::first()->id]));
    expect(SponsorApplication::count())->toBe(2);

    // Erasing a child removes the applications made for them.
    $ama->delete();
    expect(SponsorApplication::pluck('for_user_id')->all())->toBe([$parent->id]);
});

it('ends a parent\'s application when the child turns 18, so the now-adult player can apply himself (B86)', function () {
    $sponsor = spSponsor();
    [$parent, $kofi] = spGuardian();
    $this->actingAs($parent)->post(route('sponsors.apply', $sponsor), ['for_child' => true])->assertSessionHasNoErrors();
    $ended = fn () => collect(collect(spProps($this, $parent)['sponsors'])->firstWhere('id', $sponsor->id)['applications'])
        ->map(fn ($a) => [$a['child_name'], $a['ended']])->all();
    expect($ended())->toBe([['Kofi', false]]);

    // Kofi turns 18: computed from the date of birth, nothing is updated.
    $kofi->playerProfile->update(['date_of_birth' => now()->subYears(18)->subDay()->toDateString()]);
    $kofi = $kofi->fresh();
    expect(spProps($this, $sponsor)['received'])->toBe([])
        ->and($ended())->toBe([['Kofi', true]])
        ->and(spProps($this, $kofi)['viewer'])->toMatchArray(['canSelf' => true])
        ->and(collect(spProps($this, $kofi)['sponsors'])->firstWhere('id', $sponsor->id)['applications'])->toBe([]);
    // The parent can't apply for him any more.
    $this->actingAs($parent)->post(route('sponsors.apply', $sponsor), ['for_child' => true, 'child_id' => $kofi->id])
        ->assertSessionHasErrors(['apply' => 'sponsors.errors.not_guardian']);

    // He applies himself: his application replaces the ended one; the sponsor sees him, not the parent.
    $this->actingAs($kofi)->post(route('sponsors.apply', $sponsor))->assertSessionHasNoErrors();
    expect(SponsorApplication::sole()->only(['user_id', 'for_user_id', 'for_child']))->toBe(['user_id' => $kofi->id, 'for_user_id' => $kofi->id, 'for_child' => false])
        ->and(collect(spProps($this, $sponsor)['received'])->map(fn ($r) => [$r['user_id'], $r['for_child']])->all())->toBe([[$kofi->id, false]])
        ->and($ended())->toBe([]);
    $this->actingAs($kofi)->post(route('sponsors.apply', $sponsor))->assertSessionHasErrors(['apply' => 'sponsors.errors.already_applied']);
    expect(SponsorApplication::count())->toBe(1);
});

it('keeps a parent\'s application for a child under 18 blocking a second one', function () {
    $sponsor = spSponsor();
    [$parent, $kofi] = spGuardian();
    $this->actingAs($parent)->post(route('sponsors.apply', $sponsor), ['for_child' => true])->assertSessionHasNoErrors();
    // A day before his 18th birthday the application still runs and is shown to the sponsor.
    $kofi->playerProfile->update(['date_of_birth' => now()->subYears(18)->addDay()->toDateString()]);
    expect(SponsorApplication::sole()->hasEnded())->toBeFalse()
        ->and(spProps($this, $sponsor)['received'])->toHaveCount(1);
    $this->actingAs($kofi->fresh())->post(route('sponsors.apply', $sponsor))->assertSessionHasErrors(['apply' => 'sponsors.errors.minor']);
    expect(SponsorApplication::count())->toBe(1);
});

it('lets a sponsor fill in its programme, hide it and ask for a pack (no payment)', function () {
    $sponsor = User::factory()->create(['role' => 'sponsor']);
    expect(spProps($this, $sponsor, ['edit' => 1]))->toMatchArray(['myProfile' => null, 'openEdit' => true]);

    $this->actingAs($sponsor)->put(route('sponsors.profile'), spForm())->assertRedirect(route('sponsors'))->assertSessionHasNoErrors();
    $profile = SponsorProfile::sole();
    expect($profile)->toMatchArray(['name' => 'Lagune Telecom', 'offer' => 'Free data bundle to upload your videos.', 'listed' => true, 'pack' => null])
        ->and($profile->pack_requested_at)->toBeNull();

    $this->travelTo(now()->subDays(3));
    $this->actingAs($sponsor)->put(route('sponsors.profile'), spForm(['pack' => 'trial_day']))->assertSessionHasNoErrors();
    $this->travelBack();
    $first = $profile->fresh()->pack_requested_at;
    expect($first)->not->toBeNull();
    // Same pack: the first request date is kept; another pack: new date; none: cleared.
    $this->actingAs($sponsor)->put(route('sponsors.profile'), spForm(['pack' => 'trial_day', 'listed' => false]))->assertSessionHasNoErrors();
    expect($profile->fresh()->pack_requested_at->equalTo($first))->toBeTrue()->and($profile->fresh()->listed)->toBeFalse();
    expect(spProps($this, null)['sponsors'])->toBe([]);
    $props = spProps($this, $sponsor);
    expect($props['myProfile'])->toMatchArray(['name' => 'Lagune Telecom', 'listed' => false, 'pack' => 'trial_day']);
    $this->actingAs($sponsor)->put(route('sponsors.profile'), spForm(['pack' => 'visibility']))->assertSessionHasNoErrors();
    expect($profile->fresh()->pack_requested_at->greaterThan($first))->toBeTrue();
    $this->actingAs($sponsor)->put(route('sponsors.profile'), spForm(['pack' => null]))->assertSessionHasNoErrors();
    expect($profile->fresh())->toMatchArray(['pack' => null, 'pack_requested_at' => null]);
    // Extra fields are ignored (no way to mark itself checked).
    $this->actingAs($sponsor)->put(route('sponsors.profile'), spForm(['checked_at' => now(), 'user_id' => 1]))->assertSessionHasNoErrors();
    expect($profile->fresh()->checked_at)->toBeNull()->and($profile->fresh()->user_id)->toBe($sponsor->id);
});

it('validates the sponsor form and refuses money or outside contacts in it', function () {
    $sponsor = User::factory()->create(['role' => 'sponsor']);
    $cases = [
        [['name' => '   '], 'name', 'sponsors.errors.name'],
        [['name' => str_repeat('a', 81)], 'name', 'sponsors.errors.name'],
        [['name' => ['x']], 'name', 'sponsors.errors.name'],
        [['kind' => 'bank'], 'kind', 'sponsors.errors.kind'],
        [['country' => 'XX'], 'country', 'sponsors.errors.country'],
        [['offer' => ''], 'offer', 'sponsors.errors.offer'],
        [['offer' => "  \n "], 'offer', 'sponsors.errors.offer'],
        [['offer' => str_repeat('a', 301)], 'offer', 'sponsors.errors.offer'],
        [['offer' => 'Kit for players. Registration fee 10,000 F CFA by mobile money.'], 'offer', 'sponsors.errors.money'],
        [['offer' => 'Nous offrons 50 000 F à chaque joueur, paiement par Wave.'], 'offer', 'sponsors.errors.money'],
        [['offer' => 'Free kit, write to us on WhatsApp +225 07 12 34 56 78'], 'offer', 'sponsors.errors.contact'],
        [['offer' => 'Free kit, details at www.example.com'], 'offer', 'sponsors.errors.contact'],
        [['name' => 'kit@gmail.com'], 'name', 'sponsors.errors.contact'],
        // B89: evasions the form used to accept (a number split by a word, a dash before a handle, a middle dot, Wave, "20k naira").
        [['offer' => 'Free kit. Mon num c 77 123 puis 45 67'], 'offer', 'sponsors.errors.contact'],
        [['offer' => 'Free kit. IG — sahel_tel'], 'offer', 'sponsors.errors.contact'],
        [['offer' => 'Free kit, details at sahel·com'], 'offer', 'sponsors.errors.contact'],
        [['offer' => 'Free kit for 20 players. Fais-moi un Wave de 10 000 pour la livraison.'], 'offer', 'sponsors.errors.money'],
        [['offer' => 'Data bundle for players: registration is 20k naira.'], 'offer', 'sponsors.errors.money'],
        // B89 (review 2026-12-23): "Cash" before an amount, a French "paie" order after "pour rejoindre le club", a phone
        // number after a year and "Licence".
        [['offer' => 'Free kit. Cash 50 000 F before the trial.'], 'offer', 'sponsors.errors.money'],
        [['offer' => 'Équipement offert. Pour rejoindre le club paie l\'inscription de 25 000 F.'], 'offer', 'sponsors.errors.money'],
        [['offer' => 'Free kit. Licence 2026 77 123 45 67'], 'offer', 'sponsors.errors.contact'],
        [['listed' => 'maybe'], 'listed', 'sponsors.errors.invalid'],
        [['pack' => 'gold'], 'pack', 'sponsors.errors.pack'],
    ];
    foreach ($cases as [$over, $field, $error]) {
        $this->actingAs($sponsor)->put(route('sponsors.profile'), spForm($over))->assertSessionHasErrors([$field => $error]);
    }
    expect(SponsorProfile::count())->toBe(0);
    // Arabic and accented texts are fine.
    $this->actingAs($sponsor)->put(route('sponsors.profile'), spForm(['name' => 'Fondation Étoile — نجمة', 'offer' => 'Équipement complet offert à 20 jeunes talents par saison.']))
        ->assertSessionHasNoErrors();
    // B90: a list of boot sizes and advice not to pay are fine too.
    $this->actingAs($sponsor)->put(route('sponsors.profile'), spForm(['offer' => 'Free boots for 20 players, sizes 40 41 42 43 44 45. Never pay anyone for a trial.']))
        ->assertSessionHasNoErrors();
});

it('refuses the requests the B90 exemptions let through and accepts the texts they were made for (B227–B229)', function () {
    $sponsor = User::factory()->create(['role' => 'sponsor']);
    // B227: "momo" as a verb, an amount right after advice not to pay or a filing deadline; B229: Wari, "en privé".
    $cases = [
        ['Free kit. Momo me 20k before the trial.', 'sponsors.errors.money'],
        // B227 (re-opened): the amount in words; B234: "OM me" / "Wave me".
        ['Free kit. Momo me twenty thousand francs before the trial.', 'sponsors.errors.money'],
        ['Free kit. Wave me 20 000 F to confirm your place.', 'sponsors.errors.money'],
        ['Free kit. Never pay late: 25 000 F before Friday.', 'sponsors.errors.money'],
        ['Équipement offert. Délai de dépôt : 25 000 F avant vendredi.', 'sponsors.errors.money'],
        ['Équipement offert. Paye ton inscription par Wari : 30 000 F', 'sponsors.errors.money'],
        ['Équipement offert. Écris-moi en privé.', 'sponsors.errors.contact'],
    ];
    foreach ($cases as [$offer, $error]) {
        $this->actingAs($sponsor)->put(route('sponsors.profile'), spForm(['offer' => $offer]))->assertSessionHasErrors(['offer' => $error]);
    }
    expect(SponsorProfile::count())->toBe(0);
    // B228: Chinese advice not to pay, a licence number in ten digits, a player called Momo.
    foreach (['Free kit for 20 players. 试训永远免费，不要给任何人转账。', 'Free kit. Licence FFF n° 2512345678', "Boots for the scorers: Momo 23', Sarr 41'."] as $offer) {
        $this->actingAs($sponsor)->put(route('sponsors.profile'), spForm(['offer' => $offer]))->assertRedirect(route('sponsors'))->assertSessionHasNoErrors();
        expect(SponsorProfile::sole()->offer)->toBe($offer);
    }
});

it('lets only active sponsor accounts save a programme', function () {
    $this->put(route('sponsors.profile'), spForm())->assertRedirect(route('login'));
    foreach (['player', 'coach', 'club', 'agent', 'photographer', 'admin'] as $role) {
        $this->actingAs(User::factory()->create(['role' => $role]))->put(route('sponsors.profile'), spForm())->assertForbidden();
    }
    $this->actingAs(User::factory()->create(['role' => 'sponsor', 'status' => 'suspended']))->put(route('sponsors.profile'), spForm())->assertForbidden();
    $this->actingAs(User::factory()->create(['role' => 'sponsor']))->post(route('sponsors.profile'), spForm())->assertStatus(405);
    expect(SponsorProfile::count())->toBe(0)
        // ?edit=1 only opens the form for sponsors.
        ->and(spProps($this, spPlayer(), ['edit' => 1])['openEdit'])->toBeFalse();
});

it('lets only admins mark a programme checked, and a new name, type, country or text clears the check', function () {
    $sponsor = spSponsor();
    $profile = $sponsor->sponsorProfile;
    expect(fn () => $profile->markChecked(spPlayer()))->toThrow(AuthorizationException::class);
    $admin = User::factory()->create(['role' => 'admin']);
    $profile->markChecked($admin);
    expect(spProps($this, null)['sponsors'][0]['checked'])->toBeTrue()
        ->and(AuditLog::where('action', 'sponsor.checked')->count())->toBe(1);
    // Saved again as it is: still checked. What the team checked changes (B149): checked again.
    $same = ['name' => 'Atlas Sportswear', 'kind' => 'kit_supplier', 'country' => 'MA', 'offer' => 'Full kit for 20 young players each season.'];
    $this->actingAs($sponsor)->put(route('sponsors.profile'), spForm($same))->assertSessionHasNoErrors();
    expect($profile->fresh()->checked_at)->not->toBeNull();
    $this->actingAs($sponsor)->put(route('sponsors.profile'), spForm(['name' => 'Atlas Sport 2'] + $same))->assertSessionHasNoErrors();
    expect($profile->fresh()->checked_at)->toBeNull();
    $profile->fresh()->markChecked($admin);
    $this->actingAs($sponsor)->put(route('sponsors.profile'), spForm(['name' => 'Atlas Sport 2', 'offer' => 'Full kit for 30 young players each season.'] + $same))
        ->assertSessionHasNoErrors();
    expect($profile->fresh()->checked_at)->toBeNull();
});

it('limits applications per minute with a named limiter', function () {
    $sponsor = spSponsor();
    $player = spPlayer();
    for ($i = 0; $i < 5; $i++) {
        $this->actingAs($player)->post(route('sponsors.apply', $sponsor))->assertRedirect();
        $this->actingAs($player)->delete(route('sponsors.withdraw', $sponsor))->assertRedirect();
    }
    $this->actingAs($player)->post(route('sponsors.apply', $sponsor))->assertStatus(429);
    // Another feature's limiter is untouched.
    $this->actingAs($player)->get(route('sponsors'))->assertOk();
});

it('opens "Report this profile" from a sponsor card', function () {
    // "Report this profile" (decisions.md 2026-12-31) replaced the card's link to Protect: ProfileReportsTest.
    $page = file_get_contents(resource_path('js/pages/sponsors/index.tsx'));
    expect($page)->toContain("route('profiles.report', { directory: 'sponsor', user: s.id })")->toContain('<ReportProfileButton')
        ->not->toContain('?report=');
});

it('seeds the demo programmes once and keeps the sponsors\' and players\' own changes', function () {
    $this->seed(DemoSeeder::class);
    $main = User::where('email', 'sponsor@example.com')->first();
    expect($main->sponsorProfile->name)->toBe('Sahel Telecom')
        ->and(SponsorProfile::inDirectory()->pluck('name')->sort()->values()->all())->toBe(['Atlas Sportswear', 'Club des 100 Diaspora', 'Sahel Telecom'])
        ->and(SponsorProfile::whereNotNull('checked_at')->count())->toBe(0)
        ->and(AuditLog::where('action', DemoSeeder::SPONSORS_SEEDED_ACTION)->count())->toBe(1);
    $applications = SponsorApplication::with('user')->get();
    expect($applications->map(fn ($a) => [$a->user->email, $a->for_child])->sortBy(0)->values()->all())
        ->toBe([['guardian@example.com', true], ['test@example.com', false]]);
    expect(spProps($this, $main)['received'])->toHaveCount(2);

    $main->sponsorProfile->update(['listed' => false, 'offer' => 'Free data for trials.']);
    SponsorApplication::whereHas('user', fn ($q) => $q->where('email', 'test@example.com'))->delete();
    User::where('email', 'atlas.sportswear@example.com')->first()->delete();
    $this->seed(DemoSeeder::class);
    expect($main->sponsorProfile()->first())->toMatchArray(['listed' => false, 'offer' => 'Free data for trials.'])
        ->and(User::where('email', 'atlas.sportswear@example.com')->exists())->toBeFalse()
        ->and(SponsorProfile::count())->toBe(2)
        ->and(SponsorApplication::count())->toBe(1);
});

it('seeds Sahel Telecom\'s conversation with Yaya once, through the Messages rules, also on older demo databases', function () {
    $this->seed(DemoSeeder::class);
    $sponsor = User::where('email', 'sponsor@example.com')->first();
    $yaya = User::where('email', 'test@example.com')->first();
    $between = fn () => Conversation::whereNull('club_id')
        ->whereHas('participants', fn ($q) => $q->where('user_id', $sponsor->id))
        ->whereHas('participants', fn ($q) => $q->where('user_id', $yaya->id));
    expect($between()->count())->toBe(1)
        ->and(AuditLog::where('action', DemoSeeder::SPONSOR_CONVERSATION_ACTION)->count())->toBe(1);
    $c = $between()->first();
    expect($c->participants()->pluck('user_id')->sort()->values()->all())->toBe(collect([$sponsor->id, $yaya->id])->sort()->values()->all())
        ->and($c->messages()->pluck('user_id')->all())->toBe([$sponsor->id, $yaya->id, $sponsor->id]);
    // No money or contact warning on any demo message.
    foreach ($c->messages as $m) {
        expect(ScamSignals::check($m->body))->toMatchArray(['flags' => [], 'outsideContact' => false]);
    }
    // Both see it in Messages; the sponsor has no conversation with guardian@ or her child.
    expect(collect(msgProps($this, $sponsor)['conversations'])->pluck('id')->all())->toBe([$c->id])
        ->and(collect(msgProps($this, $yaya)['conversations'])->pluck('id'))->toContain($c->id);

    // Seeded again: nothing added.
    $this->seed(DemoSeeder::class);
    expect($between()->count())->toBe(1)->and($c->messages()->count())->toBe(3);

    // A database seeded before this demo conversation (demo.sponsors already there): added once.
    $c->delete();
    AuditLog::where('action', DemoSeeder::SPONSOR_CONVERSATION_ACTION)->delete();
    $this->seed(DemoSeeder::class);
    $this->seed(DemoSeeder::class);
    expect($between()->count())->toBe(1)->and($between()->first()->messages()->count())->toBe(3)
        ->and(AuditLog::where('action', DemoSeeder::SPONSOR_CONVERSATION_ACTION)->count())->toBe(1);

    // Users' own changes are kept: a deleted conversation does not come back.
    $between()->first()->delete();
    $this->seed(DemoSeeder::class);
    expect($between()->count())->toBe(0);

    // Before the marker: a conversation the users started themselves gets no demo messages; a withdrawn
    // application gets no conversation.
    AuditLog::where('action', DemoSeeder::SPONSOR_CONVERSATION_ACTION)->delete();
    $own = Conversation::openDirect($sponsor, $yaya);
    $own->send($sponsor, 'Hello Yaya.');
    $this->seed(DemoSeeder::class);
    expect($between()->count())->toBe(1)->and($own->messages()->count())->toBe(1);
    $own->delete();
    AuditLog::where('action', DemoSeeder::SPONSOR_CONVERSATION_ACTION)->delete();
    SponsorApplication::where('user_id', $yaya->id)->delete();
    $this->seed(DemoSeeder::class);
    expect($between()->count())->toBe(0)
        ->and(AuditLog::where('action', DemoSeeder::SPONSOR_CONVERSATION_ACTION)->count())->toBe(1);
});

it('exports the programme and applications with the account data, and erases them with the account', function () {
    $sponsor = spSponsor();
    $player = spPlayer();
    $this->actingAs($player)->post(route('sponsors.apply', $sponsor))->assertSessionHasNoErrors();
    $this->actingAs($sponsor)->getJson(route('account.export'))->assertOk()
        ->assertJsonPath('sponsorProfile.name', 'Atlas Sportswear')
        ->assertJsonPath('sponsorApplicationsReceived.0.user_id', $player->id);
    $this->actingAs($player)->getJson(route('account.export'))->assertOk()
        ->assertJsonPath('sponsorApplicationsMade.0.for_child', false);

    $player->delete();
    expect(SponsorApplication::count())->toBe(0);
    $this->actingAs(spPlayer())->post(route('sponsors.apply', $sponsor))->assertSessionHasNoErrors();
    $sponsor->delete();
    expect(SponsorProfile::count())->toBe(0)->and(SponsorApplication::count())->toBe(0);
});

it('has every sponsors text in all 8 languages, read from the page', function () {
    $dir = base_path('../packages/shared/src/i18n/locales');
    $source = file_get_contents(resource_path('js/pages/sponsors/index.tsx')).file_get_contents(app_path('Http/Controllers/SponsorsController.php'))
        .file_get_contents(app_path('Models/SponsorApplication.php'));
    preg_match_all("/'((?:sponsors|agents|passport|opportunities|photographers|home|nav)(?:\\.[a-z_]+)+)'/", $source, $m);
    // Route names and the plural key are not texts.
    $texts = array_diff($m[1], ['sponsors.apply', 'sponsors.profile', 'sponsors.withdraw', 'sponsors.received.count']);
    $keys = array_unique([...$texts, 'sponsors.received.count.other', 'notifications.sponsor_application',
        ...array_map(fn ($c) => "sponsor_kinds.$c", ['kit_supplier', 'mobile_operator', 'diaspora_fund', 'brand', 'foundation', 'other']),
        ...array_map(fn ($c) => "sponsor_packs.$c", ['trial_day', 'gifted_plans', 'visibility']),
        ...array_map(fn ($c) => "sponsors.price.$c", ['trial_day', 'gifted_plans', 'visibility']),
        ...array_map(fn ($c) => "sponsors.errors.$c", ['suspended', 'wrong_role', 'minor', 'date_of_birth_required', 'not_guardian', 'already_applied', 'already_applied_child', 'choose_child', 'money', 'contact'])]);
    expect(count($keys))->toBeGreaterThan(50);
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $messages = json_decode(file_get_contents("$dir/$lang.json"), true);
        expect(array_values(array_filter($keys, fn ($k) => ! isset($messages[$k]))))->toBe([], "$lang is missing keys");
        expect($messages['sponsors.mine.pack'])->toContain('{pack}')->toContain('{date}')
            ->and($messages['sponsors.apply.title'])->toContain('{name}');
    }
    // Never "verified"/"checked" sponsors on the page: the prototype's "Every sponsor is checked" note is not used.
    $en = json_decode(file_get_contents("$dir/en.json"), true);
    expect($en['sponsors.note'])->toContain('not checked');
});
