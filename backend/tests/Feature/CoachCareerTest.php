<?php

use App\Http\Controllers\CareerController;
use App\Http\Controllers\CoachesController;
use App\Models\AuditLog;
use App\Models\CareerEntry;
use App\Models\CoachCareerEntry;
use App\Models\CoachProfile;
use App\Models\Guardian;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Services\Codes;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

// My space › My career for coach accounts (decisions.md 2026-12-24): coaching career entries (club or team, role, team,
// country, level, years or "still held", achievements), declared by the coach, shown on Network › Coaches cards of
// listed adult coaches only, with "declared" wording only.

function ccCoach(array $profile = [], string $name = 'Moussa Traoré'): User
{
    return CoachProfile::factory()->create([
        'name' => $name, 'speciality' => 'assistant_coach', 'residence_country' => 'ML', 'listed' => true,
        'date_of_birth' => now()->subYears(38)->toDateString(), ...$profile,
    ])->user->fresh();
}

function ccForm(array $over = []): array
{
    return array_merge([
        'start_year' => 2019, 'end_year' => 2022, 'is_current' => false, 'club_name' => 'Académie Sahel Espoir',
        'role' => 'head_coach', 'team_category' => 'youth', 'age_group' => 'U17', 'country' => 'ML', 'level' => 'academy',
        'achievements' => 'Regional U17 cup winners.',
    ], $over);
}

function ccEntry(User $coach, array $over = []): CoachCareerEntry
{
    return $coach->coachProfile()->first()->careerEntries()->create(ccForm($over));
}

function ccProps($test, ?User $user): array
{
    $out = null;
    ($user ? $test->actingAs($user) : $test)->get(route('career'))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $p->component('career/index');
            $out = $p->toArray()['props'];
        });

    return $out;
}

/** The cards of Network › Coaches, by name. */
function ccCards($test, ?User $viewer = null): array
{
    $out = null;
    ($viewer ? $test->actingAs($viewer) : $test)->get(route('coaches'))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $out = $p->toArray()['props']['coaches'];
        });

    return collect($out)->keyBy('name')->all();
}

it('gives coaches their own My career: their entries, roles still held first, and the form options', function () {
    $coach = ccCoach();
    ccEntry($coach, ['start_year' => 2015, 'end_year' => 2018, 'club_name' => 'AS Bamako Centre', 'role' => 'fitness_coach', 'team_category' => 'men']);
    ccEntry($coach, ['start_year' => 2023, 'end_year' => null, 'is_current' => true, 'club_name' => 'Stade Malien', 'role' => 'assistant_coach', 'age_group' => 'U19']);
    ccEntry($coach);
    ccEntry(ccCoach([], 'Other Coach'), ['club_name' => 'Somebody Else FC']);

    $props = ccProps($this, $coach);
    $page = $props['coach'];
    expect($props['mode'])->toBe('coach')
        ->and($props['entries'])->toBe([]) // never players' entries
        ->and(array_column($page['entries'], 'club_name'))->toBe(['Stade Malien', 'Académie Sahel Espoir', 'AS Bamako Centre'])
        ->and($page['entries'][0])->toMatchArray(['is_current' => true, 'end_year' => null, 'verification' => 'declared', 'age_group' => 'U19'])
        ->and($page['entries'][2]['age_group'])->toBeNull()
        ->and($page['entries'][0])->toHaveKey('id')
        ->and($page['hasProfile'])->toBeTrue()
        ->and($page['inDirectory'])->toBeTrue()
        ->and($page['minor'])->toBeFalse()
        ->and($page['speciality'])->toBe('assistant_coach')
        ->and($page['country'])->toBe('ML')
        ->and($page['options']['roles'])->toBe(Codes::positionsFor('coach'))
        ->and($page['options']['teamCategories'])->toBe(['men', 'women', 'youth'])
        ->and($page['options']['ageGroups'])->toBe(Codes::list('youth_age_groups'))
        ->and($page['options']['levels'])->toBe(Codes::list('offer_levels'))
        ->and($page['options']['minYear'])->toBe((int) now()->subYears(38)->year)
        ->and($page['options']['maxYear'])->toBe((int) now()->year)
        ->and($page['options']['maxEntries'])->toBe(CareerController::MAX_ENTRIES);
});

it('gives players, guests and other roles no coach career', function (?string $role) {
    $user = null;
    if ($role === 'player') {
        $user = PlayerProfile::factory()->aged(21)->create()->user->fresh();
    } elseif ($role !== null) {
        $user = User::factory()->create();
        $user->forceFill(['role' => $role])->save();
    }
    expect(ccProps($this, $user)['coach'])->toBeNull();
})->with([null, 'player', 'club', 'agent', 'admin']);

it('adds a declared entry, the first one creating an unlisted coach passport', function () {
    $coach = User::factory()->create(['name' => "Awa\u{200B} Ndiaye"]);
    $coach->forceFill(['role' => 'coach'])->save();
    $other = ccCoach([], 'Other Coach');

    $this->actingAs($coach)->post(route('career.coach.store'), ccForm([
        'verification_level' => 'club_confirmed', 'coach_profile_id' => $other->coachProfile->id,
    ]))->assertRedirect()->assertSessionHasNoErrors();

    $profile = $coach->coachProfile()->first();
    $entry = CoachCareerEntry::sole();
    expect($profile)->not->toBeNull()
        ->and($profile->name)->toBe('Awa Ndiaye')
        ->and($profile->listed)->toBeFalse()
        ->and($entry->coach_profile_id)->toBe($profile->id)
        ->and($entry->verification_level)->toBe('declared')
        ->and($entry->only(['start_year', 'end_year', 'is_current', 'club_name', 'role', 'team_category', 'age_group', 'country', 'level']))
        ->toBe([
            'start_year' => 2019, 'end_year' => 2022, 'is_current' => false, 'club_name' => 'Académie Sahel Espoir',
            'role' => 'head_coach', 'team_category' => 'youth', 'age_group' => 'U17', 'country' => 'ML', 'level' => 'academy',
        ])
        // Not shown anywhere: the new passport is not listed on Network › Coaches.
        ->and(ccProps($this, $coach)['coach']['inDirectory'])->toBeFalse()
        ->and(ccCards($this))->not->toHaveKey('Awa Ndiaye');
});

it('saves a role still held without an end year, and a role of one year as a single year', function () {
    $coach = ccCoach();
    $this->actingAs($coach)->post(route('career.coach.store'), ccForm([
        'start_year' => now()->year, 'is_current' => true, 'end_year' => now()->year + 3,
    ]))->assertSessionHasNoErrors();
    $this->actingAs($coach)->post(route('career.coach.store'), ccForm(['start_year' => 2020, 'end_year' => 2020]))->assertSessionHasNoErrors();
    $this->actingAs($coach)->post(route('career.coach.store'), ccForm(['start_year' => 2010, 'end_year' => null, 'level' => null, 'achievements' => null]))
        ->assertSessionHasNoErrors();

    $entries = CoachCareerEntry::orderBy('id')->get();
    expect($entries[0]->only(['is_current', 'end_year']))->toBe(['is_current' => true, 'end_year' => null])
        ->and($entries[1]->only(['is_current', 'start_year', 'end_year']))->toBe(['is_current' => false, 'start_year' => 2020, 'end_year' => null])
        ->and($entries[2]->only(['end_year', 'level', 'achievements']))->toBe(['end_year' => null, 'level' => null, 'achievements' => null]);
});

it('refuses wrong values with a message under the field', function (array $over, string $field, string $key) {
    $coach = ccCoach();
    $this->actingAs($coach)->post(route('career.coach.store'), ccForm($over))->assertSessionHasErrors([$field => $key]);
    expect(CoachCareerEntry::count())->toBe(0);
})->with([
    'start in the future' => [fn () => ['start_year' => now()->year + 1, 'end_year' => null], 'start_year', 'career.errors.future_year'],
    'start not a year' => [['start_year' => 'last year'], 'start_year', 'coach_career.errors.year'],
    'start missing' => [['start_year' => null], 'start_year', 'career.errors.required'],
    'start before birth' => [['start_year' => 1980, 'end_year' => 1985], 'start_year', 'career.errors.before_birth'],
    'end before start' => [['end_year' => 2018], 'end_year', 'career.errors.end_before_start'],
    'end in the future' => [fn () => ['end_year' => now()->year + 1], 'end_year', 'coach_career.errors.end_future'],
    'end not a year' => [['end_year' => 'soon'], 'end_year', 'coach_career.errors.year'],
    'still held not yes or no' => [['is_current' => 'maybe'], 'is_current', 'career.errors.invalid'],
    'a player position' => [['role' => 'striker'], 'role', 'career.errors.invalid_choice'],
    'unknown role' => [['role' => 'president'], 'role', 'career.errors.invalid_choice'],
    'role missing' => [['role' => null], 'role', 'career.errors.required'],
    'unknown team' => [['team_category' => 'mixed'], 'team_category', 'career.errors.invalid_choice'],
    'team missing' => [['team_category' => null], 'team_category', 'career.errors.required'],
    'youth without age group' => [['age_group' => null], 'age_group', 'coach_career.errors.age_group'],
    'unknown age group' => [['age_group' => 'U99'], 'age_group', 'career.errors.invalid_choice'],
    'unknown country' => [['country' => 'XX'], 'country', 'career.errors.invalid_choice'],
    'country missing' => [['country' => null], 'country', 'career.errors.required'],
    'unknown level' => [['level' => 'galactic'], 'level', 'career.errors.invalid_choice'],
    'club missing' => [['club_name' => null], 'club_name', 'career.errors.required'],
    'club of invisible characters only' => [['club_name' => "\u{200B}\u{200E}\u{2066} \u{00A0}"], 'club_name', 'career.errors.required'],
    'club too long' => [['club_name' => str_repeat('a', CoachCareerEntry::MAX_CLUB + 1)], 'club_name', 'career.errors.too_long'],
    'achievements too long' => [['achievements' => str_repeat('a', CoachCareerEntry::MAX_ACHIEVEMENTS + 1)], 'achievements', 'career.errors.too_long'],
    'club as an array' => [['club_name' => ['x']], 'club_name', 'career.errors.invalid'],
]);

it('accepts the edge values: this year, the birth year, the longest texts', function () {
    $coach = ccCoach(['date_of_birth' => '1990-06-01']);
    $this->actingAs($coach)->post(route('career.coach.store'), ccForm([
        'start_year' => 1990, 'end_year' => now()->year,
        'club_name' => str_repeat('a', CoachCareerEntry::MAX_CLUB), 'achievements' => str_repeat('b', CoachCareerEntry::MAX_ACHIEVEMENTS),
    ]))->assertSessionHasNoErrors();
    $this->actingAs($coach)->post(route('career.coach.store'), ccForm(['start_year' => 1989, 'end_year' => 1995]))
        ->assertSessionHasErrors(['start_year' => 'career.errors.before_birth']);

    // No date of birth: from 1950.
    $noDob = ccCoach(['date_of_birth' => null], 'No Birth Date');
    $this->actingAs($noDob)->post(route('career.coach.store'), ccForm(['start_year' => 1949, 'end_year' => 1955]))
        ->assertSessionHasErrors(['start_year' => 'career.errors.year_range']);
    $this->actingAs($noDob)->post(route('career.coach.store'), ccForm(['start_year' => 1950, 'end_year' => 1955]))->assertSessionHasNoErrors();
    expect(CoachCareerEntry::count())->toBe(2);
});

it('keeps an age group only for a youth team', function () {
    $coach = ccCoach();
    $this->actingAs($coach)->post(route('career.coach.store'), ccForm(['team_category' => 'women', 'age_group' => 'U17']))->assertSessionHasNoErrors();
    $this->actingAs($coach)->post(route('career.coach.store'), ccForm(['team_category' => 'men', 'age_group' => 'nonsense']))->assertSessionHasNoErrors();
    expect(CoachCareerEntry::pluck('age_group')->all())->toBe([null, null]);
});

it('cleans the typed texts as they will be shown, and keeps "0" as an achievement', function () {
    $coach = ccCoach();
    $this->actingAs($coach)->post(route('career.coach.store'), ccForm([
        'club_name' => "  Stade\u{202E}  Malien\u{200B} ", 'achievements' => "Regional\ncup\u{2067} winners ",
    ]))->assertSessionHasNoErrors();
    $this->actingAs($coach)->post(route('career.coach.store'), ccForm(['achievements' => '0']))->assertSessionHasNoErrors();
    $this->actingAs($coach)->post(route('career.coach.store'), ccForm(['achievements' => " \u{200B} "]))->assertSessionHasNoErrors();

    $entries = CoachCareerEntry::orderBy('id')->get();
    expect($entries[0]->club_name)->toBe('Stade Malien')
        ->and($entries[0]->achievements)->toBe('Regional cup winners')
        ->and($entries[1]->achievements)->toBe('0')
        ->and($entries[2]->achievements)->toBeNull();
});

it('refuses money, "guaranteed" promises and outside contacts in the club and the achievements', function (string $field, string $text, string $key) {
    $coach = ccCoach();
    $this->actingAs($coach)->post(route('career.coach.store'), ccForm([$field => $text]))->assertSessionHasErrors([$field => $key]);
    expect(CoachCareerEntry::count())->toBe(0);
})->with([
    ['achievements', 'Frais de détection : 20 000 FCFA par joueur', 'coach_career.errors.asks_for_money'],
    ['achievements', 'Send the registration fee before the trial', 'coach_career.errors.asks_for_money'],
    ['achievements', 'Contrat garanti en Europe pour mes joueurs', 'coach_career.errors.guarantee'],
    ['achievements', 'Guaranteed visa for every player I coach', 'coach_career.errors.guarantee'],
    ['achievements', 'Call me on +221 77 123 45 67', 'coach_career.errors.outside_contact'],
    ['achievements', 'Write to coach.moussa@gmail.com', 'coach_career.errors.outside_contact'],
    ['achievements', 'WhatsApp me for my sessions', 'coach_career.errors.outside_contact'],
    ['club_name', 'www.coach-moussa.com', 'coach_career.errors.outside_contact'],
    ['club_name', 'Académie Contrat Garanti', 'coach_career.errors.guarantee'],
]);

it('shows the checker\'s messages together with the other fields\' messages', function () {
    $coach = ccCoach();
    $this->actingAs($coach)->post(route('career.coach.store'), ccForm([
        'team_category' => null, 'club_name' => 'www.coach-moussa.com', 'achievements' => 'WhatsApp me for my sessions',
    ]))->assertSessionHasErrors([
        'team_category' => 'career.errors.required',
        'club_name' => 'coach_career.errors.outside_contact',
        'achievements' => 'coach_career.errors.outside_contact',
    ]);
    // A text the rules already refuse gets one message, not the checker's too.
    $this->actingAs($coach)->post(route('career.coach.store'), ccForm(['achievements' => str_repeat('WhatsApp ', 30)]))
        ->assertSessionHasErrors(['achievements' => 'career.errors.too_long']);
    expect(session('errors')->get('achievements'))->toBe(['career.errors.too_long'])
        ->and(CoachCareerEntry::count())->toBe(0);
});

it('lets ordinary football words through the checker', function (string $achievements) {
    $coach = ccCoach();
    $this->actingAs($coach)->post(route('career.coach.store'), ccForm(['achievements' => $achievements]))->assertSessionHasNoErrors();
    expect(CoachCareerEntry::sole()->achievements)->toBe($achievements);
})->with([
    'Regional U17 cup winners.',
    'Six U19 players moved up to the first team.',
    'Promotion to the first division in 2021.',
    'Champion régional U19, 2 joueurs en sélection nationale.',
    // B245: past records the checker warns on elsewhere are not requests in an achievement.
    'Club record transfer: 2 million euros to FC Metz.',
    'Won the cash prize at the 2019 U17 tournament.',
    'Cup winners 2021, prize money 10 million F for the club.',
    'Orange Money Cup winners 2018.',
    'Fees paid by the federation for the CAF C licence course.',
    "Ran the club's WhatsApp group for parents.",
    "Managed the team's Facebook page and website.",
    'Vainqueur de la Coupe Orange Money 2018, page Facebook du club.',
    'Frais de formation payés par la fédération.',
    // B247: the same in the other site languages, apps written in their own script, "WhatsApp-Gruppe", "微信群".
    'إدارة مجموعة واتساب لأولياء الأمور.',
    'إدارة صفحة فيسبوك للنادي.',
    'Вёл группу в WhatsApp для родителей.',
    'Вёл группу в ватсапе для родителей.',
    '管理家长微信群。',
    'Gestión del grupo de WhatsApp de los padres.',
    'Gestão do grupo do WhatsApp dos pais.',
    'Betreuung der WhatsApp-Gruppe der Eltern.',
    'Gagné le prix en espèces du tournoi U17.',
    'Ganó el premio en efectivo del torneo U17.',
]);

it('still refuses a request or a contact written next to a record phrase in the achievements (B245)', function (string $text, string $key) {
    $coach = ccCoach();
    $this->actingAs($coach)->post(route('career.coach.store'), ccForm(['achievements' => $text]))->assertSessionHasErrors(['achievements' => $key]);
    expect(CoachCareerEntry::count())->toBe(0)
        ->and(fn () => ccEntry($coach, ['achievements' => $text]))->toThrow(ValidationException::class);
})->with([
    ['Orange Money Cup: Momo me 20k', 'coach_career.errors.asks_for_money'],
    ['Prize money: send 20 000 F before the trial', 'coach_career.errors.asks_for_money'],
    ['Transfer fee 50 000 F to pay before the trial', 'coach_career.errors.asks_for_money'],
    ['Fees paid by the player: 20 000 F', 'coach_career.errors.asks_for_money'],
    ['WhatsApp group: +225 07 12 34 56 78', 'coach_career.errors.outside_contact'],
    ['Facebook page @coachmoussa', 'coach_career.errors.outside_contact'],
    ['Join my WhatsApp group', 'coach_career.errors.outside_contact'],
    // B247: the new forms keep a real contact or request next to them refused.
    ['مجموعة واتساب: 77 123 45 67', 'coach_career.errors.outside_contact'],
    ['WhatsApp-Gruppe: +225 07 12 34 56 78', 'coach_career.errors.outside_contact'],
    ['Prix en espèces : envoie 20 000 F avant l\'essai', 'coach_career.errors.asks_for_money'],
    ['Вступай в группу в WhatsApp', 'coach_career.errors.outside_contact'],
]);

it('keeps the full checker on the club name (B245 is for the achievements only)', function () {
    $coach = ccCoach();
    $this->actingAs($coach)->post(route('career.coach.store'), ccForm(['club_name' => 'Orange Money Cup FC']))
        ->assertSessionHasErrors(['club_name' => 'coach_career.errors.asks_for_money']);
});

it('checks the texts on every save, whatever the path', function () {
    $coach = ccCoach();
    expect(fn () => ccEntry($coach, ['achievements' => 'Contact: +225 07 12 34 56 78']))->toThrow(ValidationException::class)
        ->and(fn () => ccEntry($coach, ['role' => 'striker']))->toThrow(ValidationException::class)
        ->and(fn () => ccEntry($coach, ['age_group' => null]))->toThrow(ValidationException::class)
        ->and(fn () => ccEntry($coach, ['start_year' => 2020, 'end_year' => 2019]))->toThrow(ValidationException::class)
        ->and(fn () => ccEntry($coach, ['team_category' => 'mixed']))->toThrow(ValidationException::class)
        ->and(CoachCareerEntry::count())->toBe(0);

    $entry = ccEntry($coach, ['is_current' => true, 'end_year' => 2030, 'team_category' => 'women', 'age_group' => 'U17']);
    expect($entry->fresh()->only(['end_year', 'age_group', 'verification_level']))->toBe(['end_year' => null, 'age_group' => null, 'verification_level' => 'declared']);
});

it('edits an entry, and a change makes a checked entry "declared" again', function () {
    $coach = ccCoach();
    $entry = ccEntry($coach);
    DB::table('coach_career_entries')->where('id', $entry->id)->update(['verification_level' => 'club_confirmed']);

    // Saving the same values keeps the level.
    $this->actingAs($coach)->put(route('career.coach.update', $entry), ccForm())->assertSessionHasNoErrors();
    expect($entry->fresh()->verification_level)->toBe('club_confirmed');

    $this->actingAs($coach)->put(route('career.coach.update', $entry), ccForm([
        'is_current' => true, 'end_year' => null, 'achievements' => 'Regional U17 cup winners twice.', 'verification_level' => 'club_confirmed',
    ]))->assertSessionHasNoErrors();
    expect($entry->fresh()->only(['is_current', 'end_year', 'achievements', 'verification_level']))
        ->toBe(['is_current' => true, 'end_year' => null, 'achievements' => 'Regional U17 cup winners twice.', 'verification_level' => 'declared']);

    // The same rules as when adding.
    $this->actingAs($coach)->put(route('career.coach.update', $entry), ccForm(['achievements' => 'Paiement de 10 000 FCFA']))
        ->assertSessionHasErrors(['achievements' => 'coach_career.errors.asks_for_money']);
    expect($entry->fresh()->achievements)->toBe('Regional U17 cup winners twice.');
});

it('deletes an entry', function () {
    $coach = ccCoach();
    $entry = ccEntry($coach);
    $this->actingAs($coach)->delete(route('career.coach.destroy', $entry))->assertRedirect();
    expect(CoachCareerEntry::count())->toBe(0);
});

it('lets only the coach whose entry it is change or delete it', function () {
    $owner = ccCoach();
    $entry = ccEntry($owner);
    $other = ccCoach([], 'Other Coach');

    $this->actingAs($other)->put(route('career.coach.update', $entry), ccForm(['club_name' => 'Hijacked FC']))->assertForbidden();
    $this->actingAs($other)->delete(route('career.coach.destroy', $entry))->assertForbidden();
    expect($entry->fresh()->club_name)->toBe('Académie Sahel Espoir');
    $this->actingAs($owner)->put(route('career.coach.update', 999999), ccForm())->assertNotFound();
});

it('keeps the coach routes for coaches: other roles are refused, guests sign in, suspended coaches are refused', function () {
    $this->post(route('career.coach.store'), ccForm())->assertRedirect(route('login'));
    foreach (['player', 'club', 'agent', 'admin', 'photographer'] as $role) {
        $user = User::factory()->create();
        $user->forceFill(['role' => $role])->save();
        $this->actingAs($user)->post(route('career.coach.store'), ccForm())->assertForbidden();
    }

    $coach = ccCoach();
    $entry = ccEntry($coach);
    $coach->forceFill(['status' => 'suspended'])->save();
    $this->actingAs($coach)->post(route('career.coach.store'), ccForm())->assertForbidden();
    $this->actingAs($coach)->put(route('career.coach.update', $entry), ccForm(['club_name' => 'New FC']))->assertForbidden();
    $this->actingAs($coach)->delete(route('career.coach.destroy', $entry))->assertForbidden();
    expect(CoachCareerEntry::count())->toBe(1);

    // Players' entries stay players': a coach can't add one there.
    $this->actingAs(ccCoach([], 'Second Coach'))->post(route('career.store'), ['year' => 2024, 'type' => 'season', 'club_name' => 'X'])->assertForbidden();
    expect(CareerEntry::count())->toBe(0);
});

it('caps the number of entries', function () {
    $coach = ccCoach();
    $profile = $coach->coachProfile;
    for ($i = 0; $i < CareerController::MAX_ENTRIES; $i++) {
        $profile->careerEntries()->create(ccForm(['start_year' => 2000 + ($i % 20), 'end_year' => null]));
    }
    $this->actingAs($coach)->post(route('career.coach.store'), ccForm())->assertSessionHasErrors(['club_name' => 'career.errors.too_many']);
    expect(CoachCareerEntry::count())->toBe(CareerController::MAX_ENTRIES);
});

it('shows on Network › Coaches the role still held, the number of entries and the latest ones, declared only', function () {
    $coach = ccCoach();
    for ($year = 2000; $year < 2011; $year++) {
        ccEntry($coach, ['start_year' => $year, 'end_year' => null, 'club_name' => "Club $year"]);
    }
    ccEntry($coach, ['start_year' => 2023, 'end_year' => null, 'is_current' => true, 'club_name' => 'Stade Malien', 'role' => 'assistant_coach', 'age_group' => 'U19']);
    ccCoach([], 'No Career Coach');

    foreach ([null, ccCoach([], 'Viewer Coach'), PlayerProfile::factory()->aged(21)->create()->user->fresh()] as $viewer) {
        $cards = ccCards($this, $viewer);
        $card = $cards['Moussa Traoré'];
        expect($card['current_role'])->toBe(['role' => 'assistant_coach', 'club' => 'Stade Malien'])
            ->and($card['career_count'])->toBe(12)
            ->and($card['career'])->toHaveCount(CoachesController::MAX_CAREER_SHOWN)
            ->and($card['career'][0]['club_name'])->toBe('Stade Malien')
            ->and($card['career'][1]['club_name'])->toBe('Club 2010')
            ->and(array_keys($card['career'][0]))->toBe(['start_year', 'end_year', 'is_current', 'club_name', 'role', 'team_category', 'age_group', 'country', 'level', 'achievements'])
            ->and($cards['No Career Coach'])->toMatchArray(['current_role' => null, 'career_count' => 0, 'career' => []]);
    }
});

it('never shows the career of a hidden, under-18 or suspended coach on Network › Coaches', function () {
    $hidden = ccCoach(['listed' => false], 'Hidden Coach');
    ccEntry($hidden, ['club_name' => 'Hidden Club']);
    $minor = ccCoach(['date_of_birth' => now()->subYears(17)->toDateString()], 'Young Coach');
    DB::table('coach_profiles')->where('user_id', $minor->id)->update(['listed' => true]);
    ccEntry($minor, ['club_name' => 'Minor Club', 'start_year' => now()->year, 'end_year' => null]);
    $suspended = ccCoach([], 'Suspended Coach');
    ccEntry($suspended, ['club_name' => 'Suspended Club']);
    $suspended->forceFill(['status' => 'suspended'])->save();

    $response = $this->get(route('coaches'))->assertOk();
    expect(ccCards($this))->toBe([])
        ->and($response->getContent())->not->toContain('Hidden Club')->not->toContain('Minor Club')->not->toContain('Suspended Club');
});

it('keeps an under-18 coach\'s career private, with the guardian notice of My space', function () {
    $minor = ccCoach(['date_of_birth' => now()->subYears(16)->toDateString()], 'Young Coach');
    // Same rules as the rest of My space: an under-18 fills in their career; it is never public.
    $this->actingAs($minor)->post(route('career.coach.store'), ccForm(['start_year' => now()->year, 'end_year' => null, 'is_current' => true]))
        ->assertSessionHasNoErrors();

    $page = ccProps($this, $minor)['coach'];
    expect($page['minor'])->toBeTrue()->and($page['hasGuardian'])->toBeFalse()->and($page['inDirectory'])->toBeFalse()
        ->and($page['entries'])->toHaveCount(1)
        ->and(ccCards($this))->toBe([]);

    Guardian::factory()->create(['minor_user_id' => $minor->id]);
    expect(ccProps($this, $minor)['coach']['hasGuardian'])->toBeTrue();
});

it('exports the coaching career with the coach passport, and erases it with the account', function () {
    $coach = ccCoach();
    ccEntry($coach, ['club_name' => 'Stade Malien']);
    $other = ccCoach([], 'Other Coach');
    ccEntry($other, ['club_name' => 'Other Club']);

    $export = $this->actingAs($coach)->getJson(route('account.export'))->assertOk();
    expect($export->json('coachProfile.career_entries'))->toHaveCount(1)
        ->and($export->json('coachProfile.career_entries.0.club_name'))->toBe('Stade Malien')
        ->and($export->getContent())->not->toContain('Other Club');

    $this->actingAs($coach)->delete('/settings/profile', ['password' => 'password'])->assertRedirect('/');
    expect(CoachProfile::where('user_id', $coach->id)->exists())->toBeFalse()
        ->and(CoachCareerEntry::pluck('club_name')->all())->toBe(['Other Club']);
});

it('seeds the demo coaches\' careers once, and never brings back what a coach changed', function () {
    $this->seed(DemoSeeder::class);
    $marker = fn () => AuditLog::where('action', DemoSeeder::COACH_CAREERS_SEEDED_ACTION)->count();
    $moussa = User::where('email', 'coach@example.com')->sole()->coachProfile;
    $salma = User::where('email', 'salma.benjelloun@example.com')->sole()->coachProfile;
    expect($moussa->careerEntries)->toHaveCount(3)
        ->and($salma->careerEntries)->toHaveCount(2)
        ->and($moussa->careerEntries->first()->only(['club_name', 'is_current', 'role']))->toBe(['club_name' => 'Stade Malien', 'is_current' => true, 'role' => 'assistant_coach'])
        ->and($salma->careerEntries->first()->only(['club_name', 'is_current', 'team_category', 'age_group']))
        ->toBe(['club_name' => 'Académie Atlas Féminine', 'is_current' => true, 'team_category' => 'youth', 'age_group' => 'U19'])
        ->and(CoachCareerEntry::where('verification_level', '!=', 'declared')->pluck('club_name')->all())->toBe(['Académie Sahel Espoir']) // checked by the team (demo.coach_cv, 2026-12-30)
        ->and($marker())->toBe(1);

    // Both are listed adults: their careers are on Network › Coaches.
    $cards = ccCards($this);
    expect($cards['Moussa Traoré']['career_count'])->toBe(3)
        ->and($cards['Moussa Traoré']['current_role'])->toBe(['role' => 'assistant_coach', 'club' => 'Stade Malien'])
        ->and($cards['Salma Benjelloun']['career_count'])->toBe(2);

    // The coach deletes one entry and edits another: seeding again changes nothing.
    $moussa->careerEntries->last()->delete();
    $moussa->careerEntries->first()->update(['achievements' => 'My own words.']);
    $this->seed(DemoSeeder::class);
    expect($moussa->careerEntries()->count())->toBe(2)
        ->and($moussa->careerEntries()->first()->achievements)->toBe('My own words.')
        ->and($marker())->toBe(1);

    // A database seeded before My career for coaches (no marker): the careers come once, never over a coach's own.
    AuditLog::where('action', DemoSeeder::COACH_CAREERS_SEEDED_ACTION)->delete();
    CoachCareerEntry::where('coach_profile_id', $salma->id)->delete();
    $this->seed(DemoSeeder::class);
    $this->seed(DemoSeeder::class);
    expect($moussa->careerEntries()->count())->toBe(2)
        ->and($salma->careerEntries()->count())->toBe(2)
        ->and($marker())->toBe(1);
});

it('keeps the new code lists and their TypeScript types in step', function () {
    $ts = file_get_contents(base_path('../packages/shared/src/index.ts'));
    foreach (['CoachTeamCategory' => 'coach_team_categories', 'YouthAgeGroup' => 'youth_age_groups'] as $type => $list) {
        expect(preg_match('/export type '.$type.' =([^;]+);/', $ts, $m))->toBe(1, "type $type not found");
        preg_match_all("/'([A-Za-z0-9_]+)'/", $m[1], $values);
        expect($values[1])->toBe(Codes::list($list));
    }
    expect(Codes::list('coach_team_categories'))->toBe(['men', 'women', 'youth'])
        ->and(Codes::list('youth_age_groups'))->toBe(['U9', 'U11', 'U13', 'U15', 'U17', 'U19', 'U21', 'U23'])
        ->and(Codes::positionsFor('coach'))->toContain('head_coach', 'assistant_coach', 'youth_coach', 'goalkeeping_coach', 'fitness_coach');
});

it('throttles the coach career routes with the career limiter', function () {
    foreach (['career.coach.store', 'career.coach.update', 'career.coach.destroy'] as $name) {
        expect(Route::getRoutes()->getByName($name)->gatherMiddleware())->toContain('auth', 'throttle:career');
    }
});

it('has every coach career text in all 8 languages, read from the components', function () {
    $dir = base_path('../packages/shared/src/i18n/locales');
    $source = file_get_contents(resource_path('js/components/career/coach-career.tsx'))
        .file_get_contents(resource_path('js/components/career/coach-entry.tsx'));
    preg_match_all("/t\\('([a-z_]+(?:\\.[a-z_]+)+)'/", $source, $m);
    $spec = json_decode(file_get_contents(base_path('../scripts/i18n/specs/73-coach-career.json')), true);
    $plural = 'coaches.career.entries';
    $keys = array_merge(
        array_diff($m[1], [$plural]),
        array_filter(array_keys($spec), fn ($k) => ! str_starts_with($k, '//') && $k !== $plural),
        ["$plural.other", 'career.other_role', 'coaches.card.current_role'],
        array_map(fn ($c) => "coach_team_categories.$c", Codes::list('coach_team_categories')),
        array_map(fn ($r) => "positions.$r", Codes::positionsFor('coach')),
        array_map(fn ($l) => "offer_levels.$l", Codes::list('offer_levels')),
    );
    expect(count(array_unique($keys)))->toBeGreaterThan(50);
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $messages = json_decode(file_get_contents("$dir/$lang.json"), true);
        expect(array_values(array_filter(array_unique($keys), fn ($k) => ! isset($messages[$k]) && ! isset($messages["$k.other"]))))->toBe([], "$lang is missing keys"); // plural keys (B248) have .one/.other forms
        expect($messages['coach_career.since'])->toContain('{year}')
            ->and($messages['coach_career.youth_team'])->toContain('{age}')
            ->and($messages["$plural.other"])->toContain('{count}')
            // The old "coaches: use My passport" message is gone.
            ->and($messages)->not->toHaveKey('career.coach');
    }
    // Plural forms each language needs (CLDR): Russian one/few/many, Arabic zero to many.
    $ru = json_decode(file_get_contents("$dir/ru.json"), true);
    $ar = json_decode(file_get_contents("$dir/ar.json"), true);
    foreach (['one', 'few', 'many'] as $form) {
        expect($ru)->toHaveKey("$plural.$form");
    }
    foreach (['zero', 'one', 'two', 'few', 'many'] as $form) {
        expect($ar)->toHaveKey("$plural.$form");
    }
});

it('gives the coach counters of My career plural labels in the 8 languages (B248)', function () {
    $dir = base_path('../packages/shared/src/i18n/locales');
    $read = fn (string $lang) => json_decode(file_get_contents("$dir/$lang.json"), true);
    $en = $read('en');
    $ru = $read('ru');
    $ar = $read('ar');
    // "1 country", "3 countries"; Russian 1 страна / 3 страны / 5 стран; Arabic 1 دولة / 2 and 3 دول (a label under the
    // number: no dual next to "2", decisions.md 2026-12-29 "Plural forms").
    expect($en['coach_career.kpi.countries_count.one'])->toBe('country')
        ->and($en['coach_career.kpi.countries_count.other'])->toBe('countries')
        ->and($en['coach_career.kpi.entries_count.one'])->toBe('career entry')
        ->and($en['coach_career.kpi.clubs_count.one'])->toBe('club or team')
        ->and($ru['coach_career.kpi.countries_count.one'])->toBe('страна')
        ->and($ru['coach_career.kpi.countries_count.few'])->toBe('страны')
        ->and($ru['coach_career.kpi.countries_count.many'])->toBe('стран')
        ->and($ru['coach_career.kpi.entries_count.few'])->toBe('этапа карьеры')
        ->and($ru['coach_career.kpi.clubs_count.few'])->toBe('клуба и команды')
        ->and($ar['coach_career.kpi.countries_count.one'])->toBe('دولة')
        ->and($ar['coach_career.kpi.countries_count.two'])->toBe('دول')
        ->and($ar['coach_career.kpi.countries_count.few'])->toBe('دول');
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $messages = $read($lang);
        foreach (['entries_count', 'clubs_count', 'countries_count'] as $key) {
            expect($messages["coach_career.kpi.$key.other"] ?? '')->not->toBe('', "$lang $key")
                ->and($messages)->not->toHaveKey("coach_career.kpi.$key");
        }
        // The old one-form labels are gone.
        expect($messages)->not->toHaveKey('coach_career.kpi.countries')->and($messages)->not->toHaveKey('coach_career.kpi.clubs');
    }
    // The page passes the number, so the label follows it.
    $page = file_get_contents(resource_path('js/components/career/coach-career.tsx'));
    expect($page)->toContain("t('coach_career.kpi.countries_count', { count: countries })")
        ->and($page)->toContain("t('coach_career.kpi.clubs_count', { count: clubs })")
        ->and($page)->toContain("t('coach_career.kpi.entries_count', { count: entries.length })");
});
