<?php

use App\Models\AuditLog;
use App\Models\SponsorProfile;
use App\Models\SponsorText;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Inertia\Testing\AssertableInertia as Assert;

// Women's football: sponsors mark their programme (decisions.md 2026-12-31). The sponsor ticks "Women's football
// programme" in My sponsor profile. The mark is a choice, not a typed text: it is shown as saved (no review by the team,
// "Profile checked by Contactfoot" stays), tags the card on Network › Sponsors and lists the programme in the "Sponsors
// and scholarships" panel of Football › Women's football: only programmes the Sponsors page shows (listed, texts approved
// by the team, account not suspended), with the texts players see there.

function wsPage($test, string $route, ?User $user): array
{
    $out = null;
    ($user ? $test->actingAs($user) : $test)->get(route($route))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $out = $p->toArray()['props'];
        });

    return $out;
}

/** A sponsor account with its programme, texts approved by the team unless $approved is false. */
function wsSponsor(string $brand, array $profile = [], bool $approved = true): User
{
    $user = User::factory()->create(['role' => 'sponsor', 'name' => 'Owner of '.$brand, 'email' => str($brand)->slug().'@example.org']);
    $saved = SponsorProfile::create([
        'user_id' => $user->id, 'name' => $brand, 'kind' => 'kit_supplier', 'country' => 'MA',
        'offer' => 'Full kit for 20 young players each season.', 'listed' => true, ...$profile,
    ]);
    if ($approved) {
        SponsorText::where('sponsor_profile_id', $saved->id)->update(['status' => SponsorText::APPROVED, 'decided_at' => now()]);
    }

    return $user->fresh();
}

/** The sponsor's form as the page sends it (My sponsor profile). */
function wsForm(SponsorProfile $p, array $over = []): array
{
    return ['name' => $p->name, 'kind' => $p->kind, 'country' => $p->country, 'offer' => $p->offer, 'listed' => $p->listed, 'pack' => $p->pack, ...$over];
}

it('lets a sponsor mark the programme women\'s football: shown as saved, no review, the check stays', function () {
    $sponsor = wsSponsor('Atlas Sportswear');
    $profile = $sponsor->sponsorProfile;
    $profile->markChecked(User::factory()->create(['role' => 'admin']));
    $versions = SponsorText::count();
    $player = User::factory()->create(['role' => 'player']);

    // Not marked by default (also the programmes saved before the mark existed).
    expect($profile->fresh()->is_womens)->toBeFalse()
        ->and(wsPage($this, 'sponsors', $player)['sponsors'][0]['womens'])->toBeFalse();

    $this->actingAs($sponsor)->put(route('sponsors.profile'), wsForm($profile, ['is_womens' => true]))
        ->assertSessionHasNoErrors()->assertRedirect(route('sponsors'));
    $profile->refresh();
    expect($profile->is_womens)->toBeTrue()
        ->and(SponsorText::count())->toBe($versions)              // nothing waits for the team
        ->and($profile->checkState())->toBe('checked')             // "Profile checked by Contactfoot" stays
        ->and(wsPage($this, 'sponsors', $player)['sponsors'][0])->toMatchArray(['name' => 'Atlas Sportswear', 'womens' => true, 'checked' => true])
        ->and(wsPage($this, 'sponsors', $sponsor)['myProfile']['womens'])->toBeTrue();

    // A form opened before the box existed (no field) keeps the mark; unticking removes it.
    $this->actingAs($sponsor)->put(route('sponsors.profile'), wsForm($profile))->assertSessionHasNoErrors();
    expect($profile->fresh()->is_womens)->toBeTrue();
    $this->actingAs($sponsor)->put(route('sponsors.profile'), wsForm($profile, ['is_womens' => false]))->assertSessionHasNoErrors();
    expect($profile->fresh()->is_womens)->toBeFalse();

    // Anything else than yes / no is refused with the form's message.
    $this->actingAs($sponsor)->put(route('sponsors.profile'), wsForm($profile, ['is_womens' => 'women only']))
        ->assertSessionHasErrors(['is_womens' => 'sponsors.errors.invalid']);
    expect($profile->fresh()->is_womens)->toBeFalse();
});

it('lets a new programme be marked on its first save; it waits for the team like any new programme', function () {
    $sponsor = User::factory()->create(['role' => 'sponsor']);
    $this->actingAs($sponsor)->put(route('sponsors.profile'), [
        'name' => 'Lagune Telecom', 'kind' => 'mobile_operator', 'country' => 'CI', 'offer' => 'Free data bundle to upload your videos.',
        'listed' => true, 'pack' => null, 'is_womens' => true,
    ])->assertSessionHasNoErrors();

    $profile = $sponsor->sponsorProfile()->first();
    expect($profile->is_womens)->toBeTrue()
        ->and($profile->textReview()['state'])->toBe(SponsorText::PENDING)
        // Never approved: not on the Women's football page either.
        ->and(wsPage($this, 'womens_football', null)['sponsors'])->toBe([]);
});

it('lists the marked programmes on the Women\'s football page, as players see them on Sponsors', function () {
    $atlas = wsSponsor('Atlas Sportswear', ['is_womens' => true]);
    $club100 = wsSponsor('Club des 100 Diaspora', ['is_womens' => true, 'kind' => 'diaspora_fund', 'country' => 'FR', 'offer' => 'Free Player Pro plans for selected players.']);
    $club100->sponsorProfile->markChecked(User::factory()->create(['role' => 'admin']));
    wsSponsor('Sahel Telecom', ['kind' => 'mobile_operator', 'country' => 'SN']);                 // not marked
    wsSponsor('Hidden Kit', ['is_womens' => true, 'listed' => false]);                             // hidden by the sponsor
    wsSponsor('Waiting Brand', ['is_womens' => true], approved: false);                            // never approved
    $suspended = wsSponsor('Suspended Brand', ['is_womens' => true]);
    $suspended->forceFill(['status' => 'suspended'])->save();
    // A new text waits for the team: the page keeps the approved one.
    $atlas->sponsorProfile->update(['name' => 'Atlas Women Kit', 'offer' => 'Something new the team has not read.']);

    $props = wsPage($this, 'womens_football', null);
    // Checked profiles first, then by name (as on Sponsors); only what the Sponsors page shows of a programme.
    expect($props['sponsors'])->toBe([
        ['name' => 'Club des 100 Diaspora', 'kind' => 'diaspora_fund', 'country' => 'FR', 'offer' => 'Free Player Pro plans for selected players.', 'checked' => true, 'not_confirmed' => false],
        ['name' => 'Atlas Sportswear', 'kind' => 'kit_supplier', 'country' => 'MA', 'offer' => 'Full kit for 20 young players each season.', 'checked' => false, 'not_confirmed' => false],
    ]);
    // The same for every viewer, the sponsor itself included (its own typed texts are only on the Sponsors page).
    expect(wsPage($this, 'womens_football', $atlas)['sponsors'])->toBe($props['sponsors'])
        ->and(wsPage($this, 'womens_football', User::factory()->create(['role' => 'player']))['sponsors'])->toBe($props['sponsors']);
});

it('exports the mark with the account data', function () {
    $sponsor = wsSponsor('Atlas Sportswear', ['is_womens' => true]);
    $this->actingAs($sponsor)->getJson(route('account.export'))->assertOk()
        ->assertJsonPath('sponsorProfile.name', 'Atlas Sportswear')
        ->assertJsonPath('sponsorProfile.is_womens', true);
});

it('seeds the women\'s football sponsor demo once and keeps the sponsor\'s own change', function () {
    $this->seed(DemoSeeder::class);
    $this->seed(DemoSeeder::class);

    $atlas = User::firstWhere('email', 'atlas.sportswear@example.com')->sponsorProfile;
    expect($atlas->is_womens)->toBeTrue()
        ->and(SponsorProfile::where('is_womens', true)->count())->toBe(1)
        ->and(AuditLog::where('action', DemoSeeder::WOMENS_SPONSOR_SEEDED_ACTION)->count())->toBe(1)
        ->and(collect(wsPage($this, 'womens_football', null)['sponsors'])->pluck('name')->all())->toBe(['Atlas Sportswear']);

    // The sponsor took the mark off: another db:seed leaves it off.
    $atlas->forceFill(['is_womens' => false])->save();
    $this->seed(DemoSeeder::class);
    expect($atlas->fresh()->is_womens)->toBeFalse();
});

it('has the new texts in all 8 languages', function () {
    $dir = base_path('../packages/shared/src/i18n/locales');
    $keys = ['sponsors.edit.womens', 'sponsors.edit.womens_note', 'womens.more.sponsors_empty', 'womens.more.sponsors_all', 'opportunities.tag.womens'];
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $messages = json_decode(file_get_contents("$dir/$lang.json"), true);
        expect(array_values(array_filter($keys, fn ($k) => ! isset($messages[$k]))))->toBe([], "$lang is missing keys");
    }
    // The page no longer says sponsor programmes can't be marked.
    expect(file_get_contents(resource_path('js/pages/womens-football/index.tsx')))->not->toContain('womens.more.sponsors\'');
});

it('sorts programmes by name as a reader expects it, without case or accents, on both pages (B321)', function () {
    foreach (['Sahel Telecom', 'Étoile Sport', 'atlas Sportswear', 'Zebra Kits', 'Club des 100 Diaspora'] as $brand) {
        wsSponsor($brand, ['is_womens' => true]);
    }
    $expected = ['atlas Sportswear', 'Club des 100 Diaspora', 'Étoile Sport', 'Sahel Telecom', 'Zebra Kits'];
    $player = User::factory()->create(['role' => 'player']);

    expect(collect(wsPage($this, 'womens_football', null)['sponsors'])->pluck('name')->all())->toBe($expected)
        ->and(collect(wsPage($this, 'sponsors', $player)['sponsors'])->pluck('name')->all())->toBe($expected);
});
