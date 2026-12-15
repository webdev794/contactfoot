<?php

use App\Http\Controllers\PassportController;
use App\Models\CoachProfile;
use App\Models\Guardian;
use App\Models\Media;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Services\OfferBoard;
use Inertia\Testing\AssertableInertia as Assert;

function ppPlayer(int $age = 21): User
{
    return PlayerProfile::factory()->aged($age)->create(['position' => 'striker'])->user->fresh();
}

function ppValid(array $over = []): array
{
    return array_merge([
        'name' => 'Yaya Kouamé',
        'position' => 'attacking_midfielder',
        'strong_foot' => 'left',
        'date_of_birth' => now()->subYears(21)->subDay()->toDateString(),
        'height_cm' => 176,
        'residence_country' => 'CI',
        'current_club' => 'ASEC Mimosas',
        'bio' => 'Left-footed playmaker.',
        'video_url' => 'https://www.youtube.com/watch?v=abc',
    ], $over);
}

function ppProps($test, ?User $user, array $query = []): array
{
    $out = null;
    ($user ? $test->actingAs($user) : $test)->get(route('passport', $query))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $p->component('passport/index');
            $out = $p->toArray()['props'];
        });

    return $out;
}

// ---- Page ----------------------------------------------------------------

it('renders the passport page instead of coming soon, with the same completeness as the side card', function () {
    $user = ppPlayer();
    $props = ppProps($this, $user);

    $card = OfferBoard::passportCard($user);
    expect($props['mode'])->toBe('player')
        ->and($props['profile']['position'])->toBe('striker')
        ->and($props['profile']['age'])->toBe(21)
        ->and($props['profile'])->not->toHaveKey('plan')
        ->and($props['completeness']['score'])->toBe($card['completeness'])
        ->and($props['completeness']['next_missing'])->toBe($card['next_missing'])
        ->and(collect($props['completeness']['items'])->sum('weight'))->toBe(100)
        ->and($props['openEdit'])->toBeFalse();

    expect(ppProps($this, $user, ['edit' => 1])['openEdit'])->toBeTrue();
});

it('shows guests and other roles a message, not a form', function (?string $role) {
    $user = $role ? User::factory()->create(['role' => $role]) : null;
    if ($user) {
        $user->forceFill(['role' => $role])->save();
    }
    $props = ppProps($this, $user);

    expect($props['mode'])->toBe($role ? 'other' : 'guest')
        ->and($props['profile'])->toBeNull()
        ->and($props['completeness'])->toBeNull()
        ->and($props['media'])->toBe([]);
})->with([null, 'club', 'admin', 'agent', 'scout', 'photographer', 'sponsor', 'academy']);

it('lets only players and coaches save, and never other roles or guests', function (string $role) {
    $user = User::factory()->create();
    $user->forceFill(['role' => $role])->save();

    $this->actingAs($user)->put(route('passport.update'), ppValid())->assertForbidden();
    $this->actingAs($user)->patch(route('passport.countries'), ['origin_country' => 'CI'])->assertForbidden();
    expect(PlayerProfile::count() + CoachProfile::count())->toBe(0);
})->with(['club', 'admin', 'agent', 'scout', 'photographer', 'sponsor', 'academy']);

it('sends guests to sign in when they try to save', function () {
    $this->put(route('passport.update'), ppValid())->assertRedirect(route('login'));
});

// ---- Player --------------------------------------------------------------

it('creates a new player passport on first save and updates completeness everywhere', function () {
    $user = User::factory()->create(); // sign-up: player without a passport
    expect(OfferBoard::passportCard($user))->toBeNull();

    $this->actingAs($user)->put(route('passport.update'), ppValid())->assertRedirect()->assertSessionHasNoErrors();
    $this->actingAs($user)->patch(route('passport.countries'), ['origin_country' => 'CI', 'second_nationality' => 'FR'])->assertRedirect()->assertSessionHasNoErrors();

    $p = $user->fresh()->playerProfile;
    expect($p->name)->toBe('Yaya Kouamé')
        ->and($p->age)->toBe(21)
        ->and($p->second_nationality)->toBe('FR')
        ->and($p->video_url)->toBe('https://www.youtube.com/watch?v=abc')
        // name 5 + position 10 + foot 5 + dob 10 + height 5 + origin 5 + residence 5 + club 5 + bio 10
        ->and($p->completeness)->toBe(60);

    $card = OfferBoard::passportCard($user->fresh());
    expect($card['completeness'])->toBe(60)->and($card['next_missing'])->toBe('video')->and($card['next_in_form'])->toBeFalse();

    $this->actingAs($user = $user->fresh())->get(route('home'))->assertInertia(fn (Assert $page) => $page
        ->where('counters', fn ($c) => collect($c)->firstWhere('key', 'home.counters.passport_complete')['value'] === 60));
    $this->actingAs($user)->get(route('opportunities'))->assertInertia(fn (Assert $page) => $page->where('passport.completeness', 60));
});

it('links the next missing passport field to the Edit popup', function () {
    $user = PlayerProfile::factory()->aged(21)->create(['height_cm' => null, 'bio' => null])->user->fresh();
    $card = OfferBoard::passportCard($user);
    expect($card['next_missing'])->toBe('video')->and($card['next_in_form'])->toBeFalse();

    Media::factory()->create(['user_id' => $user->id, 'kind' => 'video']);
    Media::factory()->create(['user_id' => $user->id, 'kind' => 'photo']);
    $card = OfferBoard::passportCard($user->fresh());
    expect($card['next_missing'])->toBe('bio')->and($card['next_in_form'])->toBeTrue();

    $steps = collect(ppHomeSteps($this, $user->fresh()));
    expect($steps->firstWhere('key', 'home.steps.complete_passport')['query'] ?? null)->toBe(['edit' => 1]);
});

function ppHomeSteps($test, User $user): array
{
    $out = null;
    $test->actingAs($user)->get(route('home'))->assertInertia(function (Assert $p) use (&$out) {
        $out = $p->toArray()['props']['nextSteps'];
    });

    return $out;
}

it('validates the player form with translatable error keys', function (array $bad, string $field, string $key) {
    $user = ppPlayer();
    $this->actingAs($user)->put(route('passport.update'), ppValid($bad))->assertSessionHasErrors([$field => $key]);
})->with([
    [['name' => ''], 'name', 'passport.errors.required'],
    [['name' => str_repeat('a', 101)], 'name', 'passport.errors.too_long'],
    [['position' => 'head_coach'], 'position', 'passport.errors.invalid_choice'],
    [['strong_foot' => 'hand'], 'strong_foot', 'passport.errors.invalid_choice'],
    [['height_cm' => 90], 'height_cm', 'passport.errors.height_range'],
    [['height_cm' => 'tall'], 'height_cm', 'passport.errors.height_range'],
    [['residence_country' => 'XX'], 'residence_country', 'passport.errors.invalid_choice'],
    [['bio' => str_repeat('a', 601)], 'bio', 'passport.errors.too_long'],
    [['video_url' => 'javascript:alert(1)'], 'video_url', 'passport.errors.invalid_url'],
    [['video_url' => 'ftp://example.com/v.mp4'], 'video_url', 'passport.errors.invalid_url'],
    [['date_of_birth' => '15/03/2004'], 'date_of_birth', 'passport.errors.invalid_date'],
    [['date_of_birth' => now()->addDay()->toDateString()], 'date_of_birth', 'passport.errors.too_young'],
    [['date_of_birth' => '1900-01-01'], 'date_of_birth', 'passport.errors.too_old'],
    [['date_of_birth' => ''], 'date_of_birth', 'passport.errors.dob_keep'],
]);

it('refuses the same country twice on the player card', function () {
    $this->actingAs(ppPlayer())->patch(route('passport.countries'), ['origin_country' => 'CI', 'second_nationality' => 'CI'])
        ->assertSessionHasErrors(['second_nationality' => 'passport.errors.same_country']);

    // Only one list sent: compared with the stored value (B31).
    $user = ppPlayer();
    $this->actingAs($user)->patch(route('passport.countries'), ['origin_country' => 'SN', 'second_nationality' => null])
        ->assertSessionHasNoErrors();
    $this->actingAs($user)->patch(route('passport.countries'), ['second_nationality' => 'SN'])
        ->assertSessionHasErrors(['second_nationality' => 'passport.errors.same_country']);
    $this->actingAs($user)->patch(route('passport.countries'), ['second_nationality' => 'FR'])
        ->assertSessionHasNoErrors();
    $this->actingAs($user)->patch(route('passport.countries'), ['origin_country' => 'FR'])
        ->assertSessionHasErrors(['second_nationality' => 'passport.errors.same_country']);
    expect($user->playerProfile->fresh()->origin_country)->toBe('SN');
});

it('never takes protected fields from the request', function () {
    $user = ppPlayer();
    $other = ppPlayer();
    $this->actingAs($user)->put(route('passport.update'), ppValid([
        'user_id' => $other->id, 'plan' => 'pro', 'completeness' => 100, 'role' => 'admin', 'age' => 30,
    ]))->assertSessionHasNoErrors();

    $user->refresh();
    expect($user->role)->toBe('player')
        ->and($user->playerProfile->plan)->toBe('free')
        ->and($user->playerProfile->completeness)->toBeLessThan(100)
        ->and($user->playerProfile->age)->toBe(21)
        ->and($other->playerProfile->fresh()->name)->not->toBe('Yaya Kouamé');
});

// ---- Under-18 rules ------------------------------------------------------

it('keeps a minor a minor: no date of birth that makes them an adult, and media stays private', function () {
    $minor = ppPlayer(16);
    $media = Media::factory()->create(['user_id' => $minor->id, 'kind' => 'video', 'visibility' => 'verified_clubs']);

    $this->actingAs($minor)->put(route('passport.update'), ppValid())
        ->assertSessionHasErrors(['date_of_birth' => 'passport.errors.minor_locked']);
    expect($minor->fresh()->isMinor())->toBeTrue();

    // Other changes keep working for minors.
    $this->actingAs($minor)->put(route('passport.update'), ppValid(['date_of_birth' => $minor->playerProfile->date_of_birth->toDateString()]))
        ->assertSessionHasNoErrors();
    expect($minor->fresh()->playerProfile->name)->toBe('Yaya Kouamé');

    $props = ppProps($this, $minor->fresh());
    expect($props['guardian'])->toBe(['minor' => true, 'linked' => false])
        ->and($props['media'][0]['visibility'])->toBe('verified_clubs');
    expect(Media::publiclyVisible()->whereKey($media->id)->exists())->toBeFalse();
});

it('locks an adult\'s public media when the new date of birth makes them a minor', function () {
    $user = ppPlayer(20);
    $media = Media::factory()->create(['user_id' => $user->id, 'kind' => 'video', 'visibility' => 'public']);
    expect($media->fresh()->visibility)->toBe('public');

    $this->actingAs($user)->put(route('passport.update'), ppValid(['date_of_birth' => now()->subYears(15)->toDateString()]))
        ->assertSessionHasNoErrors();
    expect($media->fresh()->visibility)->toBe('verified_clubs');
});

it('shows a guardian their wards\' names only when consent is given', function () {
    $guardian = User::factory()->create();
    $ward = ppPlayer(15);
    $link = Guardian::create(['guardian_user_id' => $guardian->id, 'minor_user_id' => $ward->id]);
    expect(ppProps($this, $guardian)['wards'])->toBe([]);

    $link->forceFill(['consent_at' => now()])->save();
    expect(ppProps($this, $guardian)['wards'])->toBe([$ward->name]);
    expect(ppProps($this, $ward)['guardian'])->toBe(['minor' => true, 'linked' => true]);
});

// ---- Coach ---------------------------------------------------------------

it('saves a coach passport, and the coach can never mark the licence as checked', function () {
    $coach = User::factory()->create();
    $coach->forceFill(['role' => 'coach'])->save();

    $this->actingAs($coach)->put(route('passport.update'), [
        'name' => 'Awa Diallo', 'speciality' => 'head_coach', 'declared_licence' => 'CAF B', 'languages' => ['fr', 'en'],
        'availability' => 'From January 2027', 'date_of_birth' => '1985-04-02', 'origin_country' => 'SN',
        'residence_country' => 'SN', 'bio' => 'Possession football.',
        'licence_checked' => true, 'licence_checked_at' => now()->toDateTimeString(), 'licence_checked_by' => $coach->id,
    ])->assertSessionHasNoErrors();

    $c = $coach->fresh()->coachProfile;
    expect($c->languages)->toBe(['fr', 'en'])
        ->and($c->licence_checked)->toBeFalse()
        ->and($c->licence_checked_by)->toBeNull();

    $props = ppProps($this, $coach->fresh());
    expect($props['mode'])->toBe('coach')
        ->and($props['profile']['licence_checked'])->toBeFalse()
        ->and($props['completeness']['score'])->toBe($c->calculateCompleteness())
        ->and($props['options']['positions'])->toContain('head_coach')->not->toContain('striker');

    // Home now shows the coach's completeness too.
    $this->actingAs($coach->fresh())->get(route('home'))->assertInertia(fn (Assert $page) => $page
        ->where('counters', fn ($counters) => collect($counters)->firstWhere('key', 'home.counters.passport_complete')['value'] === $c->calculateCompleteness()));
});

it('asks for a new admin check when a coach changes a checked licence', function () {
    $c = CoachProfile::factory()->create(['declared_licence' => 'CAF B']);
    $c->markLicenceChecked(User::factory()->admin()->create());
    expect($c->fresh()->licence_checked)->toBeTrue();

    $data = ['name' => $c->name, 'declared_licence' => 'CAF B', 'date_of_birth' => $c->date_of_birth->toDateString(), 'bio' => 'Updated'];
    $this->actingAs($c->user)->put(route('passport.update'), $data)->assertSessionHasNoErrors();
    expect($c->fresh()->licence_checked)->toBeTrue();

    $this->actingAs($c->user)->put(route('passport.update'), [...$data, 'declared_licence' => 'UEFA Pro'])->assertSessionHasNoErrors();
    expect($c->fresh()->licence_checked)->toBeFalse();
});

it('validates coach fields', function () {
    $c = CoachProfile::factory()->create();
    $this->actingAs($c->user)->put(route('passport.update'), [
        'name' => $c->name, 'speciality' => 'striker', 'languages' => ['fr', 'xx'], 'date_of_birth' => $c->date_of_birth->toDateString(),
    ])->assertSessionHasErrors(['speciality' => 'passport.errors.invalid_choice', 'languages.1' => 'passport.errors.invalid_choice']);
});

it('has every passport text in all 8 languages', function () {
    $dir = base_path('../packages/shared/src/i18n/locales');
    $spec = json_decode(file_get_contents(base_path('../scripts/i18n/specs/40-passport.json')), true);
    $keys = array_values(array_filter(array_keys($spec), fn ($k) => ! str_starts_with($k, '//')));
    foreach (array_keys(CoachProfile::COMPLETENESS_WEIGHTS) as $item) {
        $keys[] = "passport_items.$item";
    }
    foreach (PassportController::FORM_ITEMS as $item) {
        $keys[] = "passport_items.$item";
    }

    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $messages = json_decode(file_get_contents("$dir/$lang.json"), true);
        $missing = array_values(array_filter(array_unique($keys), fn ($k) => ! isset($messages[$k])));
        expect($missing)->toBe([], "$lang is missing keys");
    }
});
