<?php

use App\Http\Controllers\CareerController;
use App\Models\CareerEntry;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Services\Codes;
use App\Services\OfferBoard;
use Inertia\Testing\AssertableInertia as Assert;

function crPlayer(int $age = 21): User
{
    return PlayerProfile::factory()->aged($age)->create(['position' => 'striker'])->user->fresh();
}

function crValid(array $over = []): array
{
    return array_merge([
        'year' => 2024,
        'end_year' => 2025,
        'type' => 'season',
        'club_name' => 'ASEC Mimosas',
        'matches' => 18,
        'goals' => 7,
        'assists' => 5,
        'details' => 'Starter as attacking midfielder.',
    ], $over);
}

function crProps($test, ?User $user): array
{
    $out = null;
    ($user ? $test->actingAs($user) : $test)->get(route('career'))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $p->component('career/index');
            $out = $p->toArray()['props'];
        });

    return $out;
}

it('renders My career instead of coming soon, with the player\'s own entries only', function () {
    $user = crPlayer();
    CareerEntry::factory()->create(['player_profile_id' => $user->playerProfile->id, 'year' => 2023, 'season' => '2023/24']);
    CareerEntry::factory()->verified('trial_day')->create(['player_profile_id' => $user->playerProfile->id, 'year' => 2025, 'season' => null]);
    CareerEntry::factory()->create(); // someone else's

    $props = crProps($this, $user);
    expect($props['mode'])->toBe('player')
        ->and($props['entries'])->toHaveCount(2)
        ->and($props['entries'][0]['year'])->toBe(2025)
        ->and($props['entries'][0]['level'])->toBe('trial_day')
        ->and($props['entries'][1]['end_year'])->toBe(2024)
        ->and($props['options']['types'])->toContain('academy')
        ->and($props['options']['maxYear'])->toBe((int) now()->year);
});

it('shows guests and other roles a message, coaches their own coaching career, never players\' entries', function (?string $role, string $mode) {
    $user = null;
    if ($role) {
        $user = User::factory()->create();
        $user->forceFill(['role' => $role])->save();
    }
    $props = crProps($this, $user);
    expect($props['mode'])->toBe($mode)->and($props['entries'])->toBe([]);
})->with([[null, 'guest'], ['coach', 'coach'], ['club', 'club_unverified'], ['admin', 'other'], ['agent', 'other']]);

it('adds a declared entry and the passport career item counts at once', function () {
    $user = crPlayer();
    $before = OfferBoard::completeness($user->playerProfile)['score'];

    $this->actingAs($user)->post(route('career.store'), crValid(['verification_level' => 'club_confirmed', 'player_profile_id' => 999]))
        ->assertSessionHasNoErrors();

    $entry = CareerEntry::sole();
    expect($entry->player_profile_id)->toBe($user->playerProfile->id)
        ->and($entry->fresh()->verification_level)->toBe('declared')
        ->and($entry->season)->toBe('2024/25')
        ->and($entry->title)->toBe('Starter as attacking midfielder.')
        ->and($user->playerProfile->fresh()->completeness)->toBe($before + PlayerProfile::COMPLETENESS_WEIGHTS['career_entry']);

    $items = collect(OfferBoard::completeness($user->playerProfile->fresh())['items'])->keyBy('item');
    expect($items['career_entry']['done'])->toBeTrue();

    // Delete the only entry: the item is missing again.
    $this->actingAs($user)->delete(route('career.destroy', $entry))->assertSessionHasNoErrors();
    expect(CareerEntry::count())->toBe(0)
        ->and($user->playerProfile->fresh()->completeness)->toBe($before);
});

it('creates the passport on a first entry when the player has none yet', function () {
    $user = User::factory()->create(['name' => 'New Player']);
    $user->forceFill(['role' => 'player'])->save();

    $this->actingAs($user)->post(route('career.store'), crValid(['end_year' => null]))->assertSessionHasNoErrors();
    $profile = $user->fresh()->playerProfile;
    expect($profile->name)->toBe('New Player')
        ->and($profile->careerEntries()->sole()->season)->toBeNull()
        ->and($profile->completeness)->toBe(PlayerProfile::COMPLETENESS_WEIGHTS['name'] + PlayerProfile::COMPLETENESS_WEIGHTS['career_entry']);
});

it('validates entries with translatable error keys and sensible years', function (array $bad, string $field, string $key) {
    $user = crPlayer(21);
    $this->actingAs($user)->post(route('career.store'), crValid($bad))->assertSessionHasErrors([$field => $key]);
    expect(CareerEntry::count())->toBe(0);
})->with([
    'future start' => [['year' => (int) date('Y') + 1, 'end_year' => null], 'year', 'career.errors.future_year'],
    'end before start' => [['year' => 2024, 'end_year' => 2023], 'end_year', 'career.errors.end_before_start'],
    'end too far' => [['year' => 2024, 'end_year' => (int) date('Y') + 2], 'end_year', 'career.errors.future_year'],
    'before birth' => [['year' => (int) date('Y') - 25, 'end_year' => null], 'year', 'career.errors.before_birth'],
    'no year' => [['year' => null], 'year', 'career.errors.required'],
    'text year' => [['year' => 'abc'], 'year', 'career.errors.number'],
    'no club' => [['club_name' => ''], 'club_name', 'career.errors.required'],
    'long club' => [['club_name' => str_repeat('a', 121)], 'club_name', 'career.errors.too_long'],
    'bad type' => [['type' => 'transfer'], 'type', 'career.errors.invalid_choice'],
    'negative goals' => [['goals' => -1], 'goals', 'career.errors.number'],
    'huge matches' => [['matches' => 1000], 'matches', 'career.errors.number'],
    'decimal assists' => [['assists' => 1.5], 'assists', 'career.errors.number'],
    'long details' => [['details' => str_repeat('a', 201)], 'details', 'career.errors.too_long'],
]);

it('allows a season that ends next year, and the current year as start', function () {
    $user = crPlayer();
    $year = (int) date('Y');
    $this->actingAs($user)->post(route('career.store'), crValid(['year' => $year, 'end_year' => $year + 1]))->assertSessionHasNoErrors();
    $this->actingAs($user)->post(route('career.store'), crValid(['year' => 2015, 'end_year' => 2019]))->assertSessionHasNoErrors();
    expect(CareerEntry::orderBy('year')->pluck('season')->all())->toBe(['2015/2019', $year.'/'.substr((string) ($year + 1), -2)]);
});

it('edits an entry, and a checked entry becomes declared again when it changes', function () {
    $user = crPlayer();
    $entry = CareerEntry::factory()->verified('club_confirmed')->create(['player_profile_id' => $user->playerProfile->id, 'year' => 2023, 'season' => '2023/24', 'title' => null]);
    $entry->refresh();

    // Saving the same values keeps the level.
    $same = ['year' => 2023, 'end_year' => 2024, 'type' => $entry->type, 'club_name' => $entry->club_name,
        'matches' => $entry->matches, 'goals' => $entry->goals, 'assists' => $entry->assists, 'details' => null];
    $this->actingAs($user)->put(route('career.update', $entry), $same)->assertSessionHasNoErrors();
    expect($entry->fresh()->verification_level)->toBe('club_confirmed');

    $this->actingAs($user)->put(route('career.update', $entry), array_merge($same, ['goals' => 30, 'verification_level' => 'club_confirmed']))
        ->assertSessionHasNoErrors();
    expect($entry->fresh()->goals)->toBe(30)->and($entry->fresh()->verification_level)->toBe('declared');
});

// Part 3c: a team-checked entry can still be sent to the club; a club-confirmed one cannot.
it('records a check request for entries the club has not confirmed', function () {
    $user = crPlayer();
    $entry = CareerEntry::factory()->create(['player_profile_id' => $user->playerProfile->id]);
    $checked = CareerEntry::factory()->verified('club_confirmed')->create(['player_profile_id' => $user->playerProfile->id]);

    $this->actingAs($user)->post(route('career.check', $entry))->assertSessionHasNoErrors();
    $this->actingAs($user)->post(route('career.check', $checked))->assertSessionHasNoErrors();
    expect($entry->fresh()->verification_requested_at)->not->toBeNull()
        ->and($entry->fresh()->verification_level)->toBe('declared')
        ->and($checked->fresh()->verification_requested_at)->toBeNull();

    $props = crProps($this, $user);
    expect(collect($props['entries'])->firstWhere('id', $entry->id)['check_requested'])->toBeTrue();

    // Editing drops the request (what was asked to be checked changed).
    $this->actingAs($user)->put(route('career.update', $entry), crValid())->assertSessionHasNoErrors();
    expect($entry->fresh()->verification_requested_at)->toBeNull();
});

it('never lets anyone change another player\'s entries', function () {
    $owner = crPlayer();
    $entry = CareerEntry::factory()->create(['player_profile_id' => $owner->playerProfile->id]);
    $other = crPlayer();

    $this->actingAs($other)->put(route('career.update', $entry), crValid())->assertForbidden();
    $this->actingAs($other)->delete(route('career.destroy', $entry))->assertForbidden();
    $this->actingAs($other)->post(route('career.check', $entry))->assertForbidden();
    expect($entry->fresh())->not->toBeNull()->and($entry->fresh()->verification_requested_at)->toBeNull();
});

it('lets only players save entries', function (string $role) {
    $user = User::factory()->create();
    $user->forceFill(['role' => $role])->save();
    $this->actingAs($user)->post(route('career.store'), crValid())->assertForbidden();
    expect(CareerEntry::count())->toBe(0);
})->with(['coach', 'club', 'admin', 'agent']);

it('sends guests to sign in and blocks suspended players', function () {
    $this->post(route('career.store'), crValid())->assertRedirect(route('login'));

    $user = crPlayer();
    $user->forceFill(['status' => 'suspended'])->save();
    $this->actingAs($user)->post(route('career.store'), crValid())->assertForbidden();
});

it('caps the number of entries', function () {
    $user = crPlayer();
    CareerEntry::factory()->count(CareerController::MAX_ENTRIES)->create(['player_profile_id' => $user->playerProfile->id]);
    $this->actingAs($user)->post(route('career.store'), crValid())->assertSessionHasErrors(['club_name' => 'career.errors.too_many']);
});

it('has every career text, type and level in all 8 languages', function () {
    $dir = base_path('../packages/shared/src/i18n/locales');
    $spec = json_decode(file_get_contents(base_path('../scripts/i18n/specs/41-career.json')), true);
    $keys = array_values(array_filter(array_keys($spec), fn ($k) => ! str_starts_with($k, '//')));
    foreach (Codes::list('career_entry_types') as $type) {
        $keys[] = "career_types.$type";
    }
    foreach (Codes::list('verification_levels') as $level) {
        $keys[] = "verification_levels.$level";
    }
    $keys = array_merge($keys, ['passport.confirm_minor.title', 'passport.confirm_minor.text_count.other', 'passport.confirm_minor.back', 'passport.confirm_minor.ok']);

    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $messages = json_decode(file_get_contents("$dir/$lang.json"), true);
        $missing = array_values(array_filter(array_unique($keys), fn ($k) => ! isset($messages[$k])));
        expect($missing)->toBe([], "$lang is missing keys");
    }
});
