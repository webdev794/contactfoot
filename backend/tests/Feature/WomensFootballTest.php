<?php

use App\Models\Club;
use App\Models\CoachProfile;
use App\Models\Guardian;
use App\Models\NewsArticle;
use App\Models\Offer;
use App\Models\PlayerProfile;
use App\Models\TrialDay;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Inertia\Testing\AssertableInertia as Assert;

// Football › Women's football: public, read only, real data only (offers marked women's, women's football passports in
// the talent search, coaches in women's football, women's trial days, the team's women's news). Players' names only for
// verified clubs (Q18 rules, no email / phone / date of birth).

function wfProps($test, ?User $user): array
{
    $out = null;
    ($user ? $test->actingAs($user) : $test)->get(route('womens_football'))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $p->component('womens-football/index');
            $out = $p->toArray()['props'];
        });

    return $out;
}

function wfClub(bool $verified = true): array
{
    $club = ($verified ? Club::factory()->verified() : Club::factory())->create(['name' => 'FC Lysa Féminines', 'country' => 'FR']);
    $staff = User::factory()->club()->create();
    $club->members()->attach($staff->id, ['member_role' => 'owner']);

    return [$club, $staff];
}

function wfPlayer(string $sex, int $age = 21, array $over = []): User
{
    return PlayerProfile::factory()->aged($age)->create(['position' => 'striker', 'origin_country' => 'CI', 'sex' => $sex, ...$over])->user->fresh();
}

it('is public for guests and every role, with the menu link built', function (?string $role) {
    $user = $role ? User::factory()->role($role)->create() : null;
    $props = wfProps($this, $user);
    expect($props['counts'])->toBe(['offers' => 0, 'players' => 0, 'coaches' => 0])
        ->and($props['stats'])->toHaveKeys(['open_offers', 'countries_covered', 'new_today']);
})->with([null, 'player', 'coach', 'club', 'academy', 'agent', 'scout', 'photographer', 'sponsor', 'admin']);

it('lists only open offers marked women\'s football (publicly visible), soonest deadline first', function () {
    [$club] = wfClub();
    $late = Offer::factory()->published()->create(['club_id' => $club->id, 'is_womens' => true, 'position' => 'striker', 'deadline' => now()->addDays(40)->toDateString()]);
    $soon = Offer::factory()->published()->create(['club_id' => $club->id, 'is_womens' => true, 'position' => 'midfielder', 'deadline' => now()->addDays(10)->toDateString()]);
    Offer::factory()->published()->create(['club_id' => $club->id, 'is_womens' => false]); // men's
    Offer::factory()->create(['club_id' => $club->id, 'is_womens' => true]); // draft
    $hidden = Offer::factory()->published()->create(['club_id' => $club->id, 'is_womens' => true]);
    $hidden->hideBySystem('reported_asks_for_money');
    [$lost] = wfClub();
    Offer::factory()->published()->create(['club_id' => $lost->id, 'is_womens' => true]);
    $lost->forceFill(['verification_status' => 'pending'])->save();

    $props = wfProps($this, null);
    expect($props['counts']['offers'])->toBe(2)
        ->and(collect($props['offers'])->pluck('id')->all())->toBe([$soon->id, $late->id])
        ->and($props['offers'][0])->toMatchArray(['club' => 'FC Lysa Féminines', 'position' => 'midfielder', 'country' => 'BE', 'deadline' => $soon->deadline->toDateString()]);
});

it('counts women\'s football players in the talent search for everyone, names only for verified clubs', function () {
    $aicha = wfPlayer('female', 21, ['name' => 'Aïcha Koné']);
    wfPlayer('male');
    wfPlayer('female', 22, ['in_talent_search' => false]); // hidden by her own choice
    PlayerProfile::factory()->create(['sex' => 'female', 'date_of_birth' => null]); // no date of birth: never
    $minor = PlayerProfile::factory()->minor(16)->create(['sex' => 'female'])->user->fresh(); // no guardian yet
    $suspended = wfPlayer('female');
    $suspended->forceFill(['status' => 'suspended'])->save();

    // Guests, players, unverified clubs, agents: the number, no names.
    [, $unverifiedStaff] = wfClub(false);
    foreach ([null, wfPlayer('male'), $unverifiedStaff, User::factory()->role('agent')->create()] as $viewer) {
        $props = wfProps($this, $viewer);
        expect($props['counts']['players'])->toBe(1)->and($props['players'])->toBeNull()
            ->and(json_encode($props))->not->toContain('Aïcha');
    }

    // A verified club sees who (name, position, age, country: never email, phone or date of birth).
    [, $staff] = wfClub();
    $props = wfProps($this, $staff);
    expect($props['viewer'])->toBe(['mode' => 'recruiter'])
        ->and($props['players'])->toBe([['name' => 'Aïcha Koné', 'position' => 'striker', 'age' => 21, 'minor' => false, 'country' => 'CI']])
        ->and(json_encode($props))->not->toContain($aicha->email)
        ->and(json_encode($props))->not->toContain($aicha->playerProfile->date_of_birth->toDateString());

    // Q18: the under-18 appears once a guardian has given consent.
    $guardian = User::factory()->create(['role' => 'player']);
    Guardian::factory()->create(['guardian_user_id' => $guardian->id, 'minor_user_id' => $minor->id]);
    $props = wfProps($this, $staff);
    expect($props['counts']['players'])->toBe(2)
        ->and(collect($props['players'])->firstWhere('name', $minor->playerProfile->name))->toMatchArray(['minor' => true, 'age' => 16])
        // B118: no user ids in the page data.
        ->and(collect($props['players'])->every(fn ($p) => ! array_key_exists('id', $p)))->toBeTrue();
});

it('tells a player whether their own passport is counted here', function () {
    $counted = wfPlayer('female');
    expect(wfProps($this, $counted)['viewer'])->toBe(['mode' => 'player', 'womens' => true, 'counted' => true]);

    $hidden = wfPlayer('female', 21, ['in_talent_search' => false]);
    expect(wfProps($this, $hidden)['viewer'])->toBe(['mode' => 'player', 'womens' => true, 'counted' => false]);

    $men = wfPlayer('male');
    expect(wfProps($this, $men)['viewer'])->toBe(['mode' => 'player', 'womens' => false, 'counted' => false]);

    $noProfile = User::factory()->role('player')->create();
    expect(wfProps($this, $noProfile)['viewer'])->toBe(['mode' => 'player', 'womens' => false, 'counted' => false]);
    auth()->logout();
    expect(wfProps($this, null)['viewer'])->toBe(['mode' => 'guest']);
});

it('lists coaches who coach in women\'s football from the coaches directory only', function () {
    $salma = CoachProfile::factory()->create(['name' => 'Salma Benjelloun', 'listed' => true, 'womens_football' => true, 'declared_licence' => 'CAF B', 'residence_country' => 'MA']);
    CoachProfile::factory()->create(['listed' => false, 'womens_football' => true]); // not in the directory
    CoachProfile::factory()->create(['listed' => true, 'womens_football' => false]);
    $suspended = CoachProfile::factory()->create(['listed' => true, 'womens_football' => true]);
    $suspended->user->forceFill(['status' => 'suspended'])->save();

    $props = wfProps($this, null);
    expect($props['counts']['coaches'])->toBe(1)
        ->and($props['coaches'])->toHaveCount(1)
        ->and($props['coaches'][0])->toMatchArray(['name' => 'Salma Benjelloun', 'country' => 'MA', 'licence' => 'CAF B', 'licence_checked' => false])
        ->and($props['coaches'][0])->not->toHaveKey('id'); // B118

    // The coach says so in My passport; Network › Coaches shows it on the card.
    $coach = CoachProfile::factory()->create(['listed' => true])->user;
    $dob = $coach->coachProfile->date_of_birth->toDateString();
    $this->actingAs($coach)->put(route('passport.update'), ['name' => 'Fatou Ndiaye', 'date_of_birth' => $dob, 'womens_football' => true])->assertSessionHasNoErrors();
    expect($coach->coachProfile->fresh()->womens_football)->toBeTrue()
        ->and(wfProps($this, null)['counts']['coaches'])->toBe(2);
    $this->get(route('coaches'))->assertInertia(fn (Assert $p) => $p->where('coaches', fn ($cards) => collect($cards)->firstWhere('id', $coach->id)['womens_football'] === true));
    $this->actingAs($coach)->put(route('passport.update'), ['name' => 'Fatou Ndiaye', 'date_of_birth' => $dob, 'womens_football' => 'maybe'])
        ->assertSessionHasErrors(['womens_football' => 'passport.errors.invalid']);
});

it('lists open women\'s football trial days and lets clubs mark one when posting', function () {
    [$club, $staff] = wfClub();
    $this->actingAs($staff)->post(route('trial_days.store'), [
        'club_id' => $club->id, 'title' => 'Women\'s trial day', 'city' => 'Accra', 'country' => 'GH',
        'event_date' => now()->addDays(12)->toDateString(), 'capacity' => 30, 'is_womens' => true, 'free_trial_declared' => true,
    ])->assertSessionHasNoErrors();
    $this->actingAs($staff)->post(route('trial_days.store'), [
        'club_id' => $club->id, 'title' => 'Open trial day', 'city' => 'Lagos', 'country' => 'NG',
        'event_date' => now()->addDays(14)->toDateString(), 'capacity' => 30, 'free_trial_declared' => true,
    ])->assertSessionHasNoErrors();
    $womens = TrialDay::firstWhere('title', 'Women\'s trial day');
    expect($womens->is_womens)->toBeTrue()->and(TrialDay::firstWhere('title', 'Open trial day')->is_womens)->toBeFalse();

    $props = wfProps($this, null);
    expect($props['trialDays'])->toHaveCount(1)
        ->and($props['trialDays'][0])->toMatchArray(['id' => $womens->id, 'city' => 'Accra', 'club' => 'FC Lysa Féminines', 'example' => false]);
    // Trial days page: the tag data.
    $this->get(route('trial_days'))->assertInertia(fn (Assert $p) => $p->where('events.0.womens', true)->where('events.1.womens', false));

    // Cancelled: off the page.
    $womens->cancelByClub($staff);
    expect(wfProps($this, null)['trialDays'])->toBe([]);
});

it('shows only published women\'s football news written by the team', function () {
    $admin = User::factory()->admin()->create();
    $article = NewsArticle::write($admin, ['category' => 'womens', 'language' => 'en', 'title' => 'CAF Women\'s Champions League draw'], publish: true);
    NewsArticle::write($admin, ['category' => 'womens', 'language' => 'en', 'title' => 'Draft women\'s article']);
    NewsArticle::write($admin, ['category' => 'africa', 'language' => 'en', 'title' => 'Other news'], publish: true);

    $news = wfProps($this, null)['news'];
    expect($news)->toHaveCount(1)->and($news[0])->toMatchArray(['id' => $article->id, 'category' => 'womens', 'title' => 'CAF Women\'s Champions League draw']);
    // /news has the new section tab.
    $this->get(route('news'))->assertInertia(fn (Assert $p) => $p->where('options.categories', ['africa', 'transfers', 'europe', 'development', 'womens']));
});

it('seeds the women\'s football demo once: coach, example trial day, existing offers and players', function () {
    $this->seed(DemoSeeder::class);
    $this->seed(DemoSeeder::class);

    $salma = User::firstWhere('email', 'salma.benjelloun@example.com');
    expect($salma->role)->toBe('coach')->and($salma->coachProfile->womens_football)->toBeTrue()
        ->and(CoachProfile::where('womens_football', true)->count())->toBe(1)
        ->and(TrialDay::where('is_womens', true)->where('is_example', true)->count())->toBe(1);

    $props = wfProps($this, User::firstWhere('email', 'club@example.com'));
    expect($props['counts'])->toBe(['offers' => 2, 'players' => 3, 'coaches' => 1])
        ->and(collect($props['offers'])->pluck('club')->all())->toBe(['FC Lysa Féminines', 'Académie Horizon Féminine'])
        ->and(collect($props['players'])->pluck('name')->all())->toEqualCanonicalizing(['Aïcha Koné', 'Awa Diallo', 'Grace Wanjiru'])
        ->and($props['trialDays'][0])->toMatchArray(['city' => 'Accra', 'club' => 'FC Lysa Féminines', 'example' => true]);

    // The coach's later change is kept by another db:seed.
    $salma->coachProfile->forceFill(['womens_football' => false])->save();
    $this->seed(DemoSeeder::class);
    expect($salma->coachProfile->fresh()->womens_football)->toBeFalse();
});
