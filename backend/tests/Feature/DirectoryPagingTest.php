<?php

use App\Http\Controllers\NewsController;
use App\Models\CoachProfile;
use App\Models\PortfolioItem;
use App\Models\User;
use App\Services\DirectoryPages;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

// Directories: paging past 300 profiles (decisions.md 2026-12-31): the first page as before, "Show more" pages of 100 from
// GET <directory>/more (JSON; the cursor is the position of the last profile sent), the page's filters done on the server,
// the same visibility rules on every page. News and scores: paging past 60 articles, older pages from GET news/older.

function dpProps($test, string $route, ?User $user = null): array
{
    $out = null;
    ($user ? $test->actingAs($user) : $test)->get(route($route))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $out = $p->toArray()['props'];
        });

    return $out;
}

/** Every "Show more" page after $more for these filters, the first page's cards first. */
function dpAll($test, string $route, array $cards, ?string $more, array $query = []): array
{
    for ($pages = 0; $more !== null; $pages++) {
        expect($pages)->toBeLessThan(20);
        $page = $test->getJson(route($route, ['after' => $more, ...$query]))->assertOk()->json();
        expect(count($page['items']))->toBeLessThanOrEqual(DirectoryPages::PAGE);
        $cards = [...$cards, ...$page['items']];
        $more = $page['more'];
    }

    return $cards;
}

/** The positions are in the directory's order (plain string order), each profile once. */
function dpInOrder(array $cards): void
{
    $positions = array_column($cards, 'pos');
    $sorted = $positions;
    usort($sorted, 'strcmp');
    expect($positions)->toBe($sorted)
        ->and(count(array_unique(array_column($cards, 'id'))))->toBe(count($cards));
}

/**
 * $n listed adult coaches "<prefix> 0001"… (accounts by the factory, the profiles in one insert each 200).
 *
 * @return list<int> their account ids
 */
function dpCoaches(int $n, array $profile = [], string $prefix = 'Coach'): array
{
    $users = User::factory()->count($n)->create(['role' => 'coach'])->values();
    $rows = [];
    foreach ($users as $i => $user) {
        $rows[] = [
            'user_id' => $user->id, 'name' => sprintf('%s %04d', $prefix, $i + 1), 'listed' => true, 'languages' => json_encode(['fr']),
            'residence_country' => 'SN', 'speciality' => 'head_coach', 'declared_licence' => 'CAF A', 'availability_status' => 'employed',
            'date_of_birth' => '1980-01-01', 'plan' => 'free', 'created_at' => now(), 'updated_at' => now(), ...$profile,
        ];
    }
    foreach (array_chunk($rows, 200) as $chunk) {
        DB::table('coach_profiles')->insert($chunk);
    }

    return $users->pluck('id')->all();
}

function dpCoach(string $name, array $profile = []): CoachProfile
{
    $id = dpCoaches(1, $profile)[0];
    DB::table('coach_profiles')->where('user_id', $id)->update(['name' => $name]);

    return CoachProfile::where('user_id', $id)->firstOrFail();
}

it('keeps the first 300 coaches on the page in the directory order, then pages through the rest after a cursor', function () {
    dpCoaches(430);
    dpCoach('coach 0002b');
    dpCoach('Zed Checked', ['licence_checked_at' => now()]);
    dpCoach('Anna Available', ['availability_status' => 'available']);
    dpCoach('Aaron Not Confirmed', ['licence_not_confirmed_at' => now()]);

    $props = dpProps($this, 'coaches');
    expect($props['coaches'])->toHaveCount(DirectoryPages::FIRST_PAGE)
        ->and($props['more'])->toBe($props['coaches'][299]['pos'])
        // Licences checked first, then available coaches, then the name (case aside), not confirmed last: as before paging.
        ->and(array_column(array_slice($props['coaches'], 0, 5), 'name'))->toBe(['Zed Checked', 'Anna Available', 'Coach 0001', 'Coach 0002', 'coach 0002b'])
        ->and($props['coaches'][0])->toHaveKeys(['id', 'name', 'licence', 'career', 'career_count', 'photo', 'pos']);

    // A coach added meanwhile before the cursor never shifts a page: it shows after a reload, nothing is repeated or skipped.
    dpCoach('Coach 0000a');
    $all = dpAll($this, 'coaches.more', $props['coaches'], $props['more']);
    dpInOrder($all);
    expect($all)->toHaveCount(434)
        ->and(end($all)['name'])->toBe('Aaron Not Confirmed')
        ->and(array_column($all, 'name'))->not->toContain('Coach 0000a')
        ->and(array_column(dpProps($this, 'coaches')['coaches'], 'name'))->toContain('Coach 0000a');

    // The cards of a "Show more" page are the first page's cards (same fields), and the page says when nothing is left.
    $page = $this->getJson(route('coaches.more', ['after' => $props['more']]))->assertOk()->json();
    expect(array_keys($page['items'][0]))->toBe(array_keys($props['coaches'][0]))
        ->and($page['items'])->toHaveCount(DirectoryPages::PAGE)
        ->and($page['more'])->toBe($page['items'][99]['pos']);
    $last = $this->getJson(route('coaches.more', ['after' => $page['more']]))->assertOk()->json();
    expect($last['more'])->toBeNull()->and(end($last['items'])['name'])->toBe('Aaron Not Confirmed');
});

it('sends every coach on the first page and no cursor when the directory is small, with the counts of the filters', function () {
    dpCoach('Ousmane Fall', ['residence_country' => 'SN', 'languages' => json_encode(['fr', 'en']), 'declared_licence' => 'caf  b']);
    dpCoach('Grace Mensah', ['residence_country' => null, 'origin_country' => 'GH', 'languages' => json_encode(['en']), 'declared_licence' => 'CAF B', 'availability_status' => 'available']);

    $props = dpProps($this, 'coaches');
    expect($props['coaches'])->toHaveCount(2)
        ->and($props['more'])->toBeNull()
        ->and(collect($props['facets']['countries'])->sort()->values()->all())->toBe([['GH', 1], ['SN', 1]])
        ->and($props['facets']['licences'])->toBe([['CAF B', 2]])
        ->and(collect($props['facets']['languages'])->sort()->values()->all())->toBe([['en', 2], ['fr', 1]])
        ->and(collect($props['facets']['availability'])->sort()->values()->all())->toBe([['available', 1], ['employed', 1]])
        ->and($props['facets']['specialities'])->toBe([['head_coach', 2]]);
});

it('does the page\'s filters and search words on the server for the pages after the first', function () {
    // The first page: 300 available coaches. After it in the directory's order: "Zz Available", then the others.
    dpCoaches(300, ['availability_status' => 'available']);
    dpCoach('Zz Kenya', ['residence_country' => 'KE', 'speciality' => 'goalkeeping_coach', 'declared_licence' => "caf \u{00A0} b", 'languages' => json_encode(['pt'])]);
    $career = dpCoach('Zz Career', ['current_club' => 'ASC Jaraaf']);
    $career->careerEntries()->create(['start_year' => 2019, 'end_year' => 2021, 'club_name' => 'Étoile du Sahel', 'role' => 'head_coach', 'team_category' => 'men', 'country' => 'TN']);
    dpCoach('Zz Available', ['availability_status' => 'available']);
    dpCoach('Zz Other');

    $props = dpProps($this, 'coaches');
    $after = $props['more'];
    expect($after)->not->toBeNull()
        // The filters' counts cover the whole directory, not only the first page.
        ->and($props['facets']['countries'])->toContain(['KE', 1])
        ->and($props['facets']['licences'])->toContain(['CAF B', 1]);
    $names = fn (array $query) => array_column($this->getJson(route('coaches.more', ['after' => $after, ...$query]))->assertOk()->json('items'), 'name');

    expect($names([]))->toBe(['Zz Available', 'Zz Career', 'Zz Kenya', 'Zz Other'])
        ->and($names(['country' => 'KE']))->toBe(['Zz Kenya'])
        ->and($names(['speciality' => 'goalkeeping_coach']))->toBe(['Zz Kenya'])
        ->and($names(['licence' => 'CAF B']))->toBe(['Zz Kenya'])
        ->and($names(['availability' => 'available']))->toBe(['Zz Available'])
        ->and($names(['language' => 'pt']))->toBe(['Zz Kenya'])
        ->and($names(['country' => 'KE', 'language' => 'fr']))->toBe([])
        // Words: the coach's own texts (name, licence, current club, the clubs of the career on the card), accents aside…
        ->and($names(['words' => [['w' => 'etoile']]]))->toBe(['Zz Career'])
        ->and($names(['words' => [['w' => 'jaraaf']]]))->toBe(['Zz Career'])
        ->and($names(['words' => [['w' => 'zz'], ['w' => 'career']]]))->toBe(['Zz Career'])
        // …or a country, speciality or language whose name in the reader's language has the word (sent by the browser).
        ->and($names(['words' => [['w' => 'kenia', 'countries' => 'KE,KM']]]))->toBe(['Zz Kenya'])
        ->and($names(['words' => [['w' => 'portug', 'languages' => 'pt']]]))->toBe(['Zz Kenya'])
        ->and($names(['words' => [['w' => 'goal', 'positions' => 'goalkeeping_coach']]]))->toBe(['Zz Kenya'])
        ->and($names(['words' => [['w' => 'kenia', 'countries' => 'TZ']]]))->toBe([]);
});

it('never pages in a coach the first page would not show: hidden, suspended, under 18, no longer a coach', function () {
    dpCoaches(300);
    dpCoach('Zz Hidden', ['listed' => false]);
    dpCoach('Zz Suspended')->user->forceFill(['status' => 'suspended'])->save();
    dpCoach('Zz Young', ['date_of_birth' => now()->subYears(17)->toDateString()]);
    dpCoach('Zz Now A Player')->user->forceFill(['role' => 'player'])->save();
    dpCoach('Zz No Birth Date', ['date_of_birth' => null]);

    $props = dpProps($this, 'coaches');
    $all = dpAll($this, 'coaches.more', $props['coaches'], $props['more']);
    expect(array_values(array_filter(array_column($all, 'name'), fn ($n) => str_starts_with($n, 'Zz'))))->toBe(['Zz No Birth Date'])
        ->and(collect($props['facets']['countries'])->firstWhere(0, 'SN')[1])->toBe(301);
});

it('refuses a crafted cursor or filter with a 422, and counts the pages with their own limiter', function () {
    dpCoaches(2);
    $ok = dpProps($this, 'coaches')['coaches'][0]['pos'];
    $this->getJson(route('coaches.more', ['after' => $ok]))->assertOk();

    foreach ([
        [], ['after' => ''], ['after' => 'abc'], ['after' => '1.ZZ.0000000001'], ['after' => '10.6162.12'], ['after' => '1.6162.0000000001'],
        ['after' => '10.6.0000000001'], ['after' => $ok, 'country' => 'XX'], ['after' => $ok, 'speciality' => 'striker'],
        ['after' => $ok, 'availability' => 'soon'], ['after' => $ok, 'language' => 'sw'],
        ['after' => $ok, 'words' => 'kenya'], ['after' => $ok, 'words' => [['countries' => 'KE']]], ['after' => $ok, 'words' => [['w' => 'a b']]],
        ['after' => $ok, 'words' => [['w' => 'ke', 'countries' => 'KE,XX']]], ['after' => $ok, 'words' => [['w' => 'ke', 'cities' => 'x']]],
        ['after' => $ok, 'words' => array_fill(0, 7, ['w' => 'a'])], ['after' => $ok, 'words' => [['w' => str_repeat('a', 101)]]],
        ['after' => $ok, 'words' => [['w' => 'a', 'countries' => implode(',', array_fill(0, 61, 'KE'))]]],
    ] as $query) {
        $this->getJson(route('coaches.more', $query))->assertStatus(422);
    }

    expect(collect(Route::getRoutes()->getByName('coaches.more')->gatherMiddleware()))->toContain('throttle:coaches-pages');
    for ($i = 0; $i < 30; $i++) {
        $this->getJson(route('coaches.more', ['after' => $ok]));
    }
    $this->getJson(route('coaches.more', ['after' => $ok]))->assertStatus(429);
});

/**
 * $n listed agents "<prefix> 0001"… based in Senegal (accounts by the factory, the profiles in one insert each 200).
 *
 * @return list<int> their account ids
 */
function dpAgents(int $n, array $profile = [], string $prefix = 'Agent'): array
{
    $users = User::factory()->count($n)->sequence(fn ($s) => ['name' => sprintf('%s %04d', $prefix, $s->index + 1)])->create(['role' => 'agent'])->values();
    $rows = [];
    foreach ($users as $user) {
        $rows[] = [
            'user_id' => $user->id, 'country' => 'SN', 'work_countries' => null, 'languages' => json_encode(['fr']), 'other_languages' => null,
            'licence_number' => 'L-'.$user->id, 'licence_body' => 'FIFA', 'specialities' => null, 'represents_minors' => false, 'listed' => true,
            'created_at' => now(), 'updated_at' => now(), ...$profile,
        ];
    }
    foreach (array_chunk($rows, 200) as $chunk) {
        DB::table('agent_profiles')->insert($chunk);
    }

    return $users->pluck('id')->all();
}

function dpAgent(string $name, array $profile = []): User
{
    $user = User::findOrFail(dpAgents(1)[0]);
    $user->forceFill(['name' => $name])->save();
    // After the rename: a new name clears a licence check (User::booted).
    if ($profile !== []) {
        DB::table('agent_profiles')->where('user_id', $user->id)->update($profile);
    }

    return $user;
}

it('pages the licensed agents the same way: the first 300 as before, then the rest after a cursor', function () {
    dpAgents(330);
    dpAgent('agent 0002b');
    dpAgent('Zed Checked', ['licence_checked_at' => now()]);
    dpAgent('Aaron Not Confirmed', ['licence_not_confirmed_at' => now()]);

    $props = dpProps($this, 'agents');
    expect($props['agents'])->toHaveCount(DirectoryPages::FIRST_PAGE)
        ->and($props['more'])->toBe($props['agents'][299]['pos'])
        // Licences checked first, then the name (case aside), not confirmed last: as before paging.
        ->and(array_column(array_slice($props['agents'], 0, 4), 'name'))->toBe(['Zed Checked', 'Agent 0001', 'Agent 0002', 'agent 0002b']);

    $all = dpAll($this, 'agents.more', $props['agents'], $props['more']);
    dpInOrder($all);
    expect($all)->toHaveCount(333)
        ->and(end($all)['name'])->toBe('Aaron Not Confirmed')
        ->and(array_keys($all[300]))->toBe(array_keys($props['agents'][0]))
        ->and($all[300])->toMatchArray(['country' => 'SN', 'languages' => ['fr'], 'licence_body' => 'FIFA', 'licence_checked' => false]);
});

it('does the agents page\'s filters and search words on the server, with counts over the whole directory', function () {
    dpAgents(300);
    dpAgent('Zz Morocco', [
        'country' => 'MA', 'work_countries' => json_encode(['ES']), 'languages' => json_encode(['ar']), 'other_languages' => 'Tamazight',
        'specialities' => 'LaLiga and Gulf clubs', 'represents_minors' => true,
    ]);
    dpAgent('Zz Body', ['licence_body' => 'Fédération Royale']);
    dpAgent('Zz Other');

    $props = dpProps($this, 'agents');
    expect($props['facets']['countries'])->toContain(['MA', 1])->toContain(['ES', 1])->toContain(['SN', 302])
        ->and($props['facets']['languages'])->toContain(['ar', 1])->toContain(['fr', 302])
        ->and($props['facets']['minors'])->toBe(1);
    $names = fn (array $query) => array_column($this->getJson(route('agents.more', ['after' => $props['more'], ...$query]))->assertOk()->json('items'), 'name');

    expect($names([]))->toBe(['Zz Body', 'Zz Morocco', 'Zz Other'])
        ->and($names(['country' => 'MA']))->toBe(['Zz Morocco'])
        // The country filter also reads the countries the agent places players in.
        ->and($names(['country' => 'ES']))->toBe(['Zz Morocco'])
        ->and($names(['language' => 'ar']))->toBe(['Zz Morocco'])
        ->and($names(['minors' => '1']))->toBe(['Zz Morocco'])
        ->and($names(['words' => [['w' => 'tamazight']]]))->toBe(['Zz Morocco'])
        ->and($names(['words' => [['w' => 'laliga'], ['w' => 'gulf']]]))->toBe(['Zz Morocco'])
        ->and($names(['words' => [['w' => 'federation']]]))->toBe(['Zz Body'])
        ->and($names(['words' => [['w' => 'espagne', 'countries' => 'ES']]]))->toBe(['Zz Morocco'])
        ->and($names(['words' => [['w' => 'arabe', 'languages' => 'ar']]]))->toBe(['Zz Morocco'])
        ->and($names(['words' => [['w' => 'zz'], ['w' => 'other']]]))->toBe(['Zz Other']);
});

it('never pages in an agent the first page would not show, and refuses a crafted cursor or filter', function () {
    dpAgents(300);
    dpAgent('Zz Hidden', ['listed' => false]);
    dpAgent('Zz Suspended')->forceFill(['status' => 'suspended'])->save();
    dpAgent('Zz Now A Player')->forceFill(['role' => 'player'])->save();
    dpAgent('Zz Shown');

    $props = dpProps($this, 'agents');
    $all = dpAll($this, 'agents.more', $props['agents'], $props['more']);
    expect(array_values(array_filter(array_column($all, 'name'), fn ($n) => str_starts_with($n, 'Zz'))))->toBe(['Zz Shown']);

    $ok = $props['more'];
    foreach ([
        [], ['after' => '00.6162.0000000001'], ['after' => $ok, 'country' => 'XX'], ['after' => $ok, 'language' => 'xx'],
        ['after' => $ok, 'minors' => 'yes'], ['after' => $ok, 'words' => [['w' => 'a', 'positions' => 'striker']]],
    ] as $query) {
        $this->getJson(route('agents.more', $query))->assertStatus(422);
    }
    expect(collect(Route::getRoutes()->getByName('agents.more')->gatherMiddleware()))->toContain('throttle:agents-pages');
});

it('keeps a cursor short when the last name on a page is very long', function () {
    dpAgents(299);
    dpAgent('Zz '.str_repeat('ж', 150));
    dpAgent('Zzz After');

    $props = dpProps($this, 'agents');
    expect($props['more'])->toBe($props['agents'][299]['pos'])
        ->and(strlen($props['more']))->toBe(1 + 1 + 2 * DirectoryPages::NAME_BYTES + 1 + 10)
        ->and(array_column($this->getJson(route('agents.more', ['after' => $props['more']]))->assertOk()->json('items'), 'name'))->toBe(['Zzz After']);
});

/**
 * $n listed photographers "<prefix> 0001"… in Abidjan (accounts by the factory, the profiles in one insert each 200).
 *
 * @return list<int> their account ids
 */
function dpPhotographers(int $n, array $profile = [], string $prefix = 'Studio'): array
{
    $users = User::factory()->count($n)->create(['role' => 'photographer'])->values();
    $rows = [];
    foreach ($users as $i => $user) {
        $rows[] = [
            'user_id' => $user->id, 'name' => sprintf('%s %04d', $prefix, $i + 1), 'city' => 'Abidjan', 'country' => 'CI',
            'services' => json_encode(['full_match']), 'listed' => true, 'created_at' => now(), 'updated_at' => now(), ...$profile,
        ];
    }
    foreach (array_chunk($rows, 200) as $chunk) {
        DB::table('photographer_profiles')->insert($chunk);
    }

    return $users->pluck('id')->all();
}

function dpPhotographer(string $name, array $profile = []): User
{
    $id = dpPhotographers(1, $profile)[0];
    DB::table('photographer_profiles')->where('user_id', $id)->update(['name' => $name]);

    return User::findOrFail($id);
}

/** A portfolio photo row (cards only list them: no file needed). */
function dpPortfolioItem(User $user, array $over = []): PortfolioItem
{
    $item = new PortfolioItem(['caption' => null]);
    $item->user_id = $user->id;
    $item->file_path = PortfolioItem::FOLDER.'/'.$user->id.'/'.Str::random(20).'.jpg';
    $item->no_minors_confirmed_at = now();
    foreach ($over as $k => $v) {
        $item->{$k} = $v;
    }
    $item->save();

    return $item;
}

it('pages the photographers the same way, with the country and service on the server and the counts of the whole directory', function () {
    dpPhotographers(300);
    dpPhotographer('Aa Checked', ['checked_at' => now()]);
    dpPhotographer('Zz Dakar', ['country' => 'SN', 'services' => json_encode(['drone', 'full_match'])]);
    dpPhotographer('Zz Drone', ['services' => json_encode(['drone'])]);
    dpPhotographer('Aa Not Confirmed', ['not_confirmed_at' => now()]);
    dpPhotographer('Zz Hidden', ['listed' => false]);
    dpPhotographer('Zz Suspended')->forceFill(['status' => 'suspended'])->save();

    $props = dpProps($this, 'photographers');
    expect($props['photographers'])->toHaveCount(DirectoryPages::FIRST_PAGE)
        // Profiles checked first, then the name, not confirmed last: as before paging.
        ->and($props['photographers'][0]['name'])->toBe('Aa Checked')
        ->and($props['more'])->toBe($props['photographers'][299]['pos'])
        ->and($props['photographers'][0])->toHaveKeys(['id', 'name', 'city', 'country', 'services', 'portfolio', 'pos'])
        // The count line and the filters' counts cover the whole directory.
        ->and($props['facets']['total'])->toBe(304)
        ->and(collect($props['facets']['countries'])->sort()->values()->all())->toBe([['CI', 303], ['SN', 1]])
        ->and(collect($props['facets']['services'])->sort()->values()->all())->toBe([['drone', 2], ['full_match', 303]])
        ->and($props['facets']['pairs'])->toContain(['CI full_match', 302])->toContain(['CI drone', 1])->toContain(['SN drone', 1])->toContain(['SN full_match', 1]);

    $all = dpAll($this, 'photographers.more', $props['photographers'], $props['more']);
    dpInOrder($all);
    expect(array_column(array_slice($all, 300), 'name'))->toBe(['Studio 0300', 'Zz Dakar', 'Zz Drone', 'Aa Not Confirmed'])
        ->and(array_keys($all[300]))->toBe(array_keys($props['photographers'][0]));

    $names = fn (array $query) => array_column($this->getJson(route('photographers.more', ['after' => $props['more'], ...$query]))->assertOk()->json('items'), 'name');
    expect($names(['country' => 'SN']))->toBe(['Zz Dakar'])
        ->and($names(['service' => 'drone']))->toBe(['Zz Dakar', 'Zz Drone'])
        ->and($names(['country' => 'CI', 'service' => 'drone']))->toBe(['Zz Drone'])
        ->and($names(['country' => 'GH']))->toBe([]);

    foreach ([
        [], ['after' => '00.61.0000000001'], ['after' => $props['more'], 'country' => 'XX'], ['after' => $props['more'], 'service' => 'wedding'],
    ] as $query) {
        $this->getJson(route('photographers.more', $query))->assertStatus(422);
    }
    expect(collect(Route::getRoutes()->getByName('photographers.more')->gatherMiddleware()))->toContain('throttle:photographers-pages');
});

it('shows the portfolio on the cards of a "Show more" page as on the first page: hidden photos only for the team', function () {
    dpPhotographers(300);
    $late = dpPhotographer('Zz Portfolio');
    $public = dpPortfolioItem($late);
    $hidden = dpPortfolioItem($late, ['hidden_at' => now(), 'hidden_reason' => 'Not football']);

    $after = dpProps($this, 'photographers')['more'];
    $guest = $this->getJson(route('photographers.more', ['after' => $after]))->assertOk()->json('items.0');
    expect($guest['name'])->toBe('Zz Portfolio')
        ->and(array_column($guest['portfolio'], 'id'))->toBe([$public->id]);

    $team = $this->actingAs(User::factory()->admin()->create())->getJson(route('photographers.more', ['after' => $after]))->assertOk()->json('items.0');
    expect(array_column($team['portfolio'], 'id'))->toBe([$hidden->id, $public->id])
        ->and($team['portfolio'][0])->toMatchArray(['hidden' => true, 'hidden_reason' => 'Not football']);
});

/** $n published articles "<prefix> 001"… $step minutes apart, the newest first (one insert each 200). */
function dpArticles(int $n, string $category, Carbon $newest, string $prefix = 'Article', int $step = 1): void
{
    $rows = [];
    for ($i = 0; $i < $n; $i++) {
        $rows[] = [
            'category' => $category, 'language' => 'en', 'title' => sprintf('%s %03d', $prefix, $i + 1), 'status' => 'published',
            'published_at' => $newest->copy()->subMinutes($i * $step), 'created_at' => now(), 'updated_at' => now(),
        ];
    }
    foreach (array_chunk($rows, 200) as $chunk) {
        DB::table('news_articles')->insert($chunk);
    }
}

/** An article card's place: "<published unix time>.<id>", newest first. */
function dpNewsPos(array $card): string
{
    return Carbon::parse($card['published_at'])->getTimestamp().'.'.$card['id'];
}

it('keeps the 60 newest articles on the page, then loads older ones after a cursor, in one section or all', function () {
    $newest = now()->subHour()->startOfSecond();
    dpArticles(100, 'africa', $newest);
    // Two articles of the same second, older than the others: the later written (higher id) first.
    dpArticles(2, 'transfers', $newest->copy()->subMinutes(200), 'Same', 0);
    $row = ['category' => 'africa', 'language' => 'en', 'created_at' => now(), 'updated_at' => now()];
    DB::table('news_articles')->insert([
        [...$row, 'title' => 'Zz Draft', 'status' => 'draft', 'published_at' => null],
        [...$row, 'title' => 'Zz Hidden', 'status' => 'hidden', 'published_at' => $newest->copy()->subMinutes(150)],
        [...$row, 'title' => 'Zz Later', 'status' => 'published', 'published_at' => now()->addDay()],
    ]);

    $props = dpProps($this, 'news');
    expect($props['articles'])->toHaveCount(NewsController::MAX_ARTICLES)
        ->and($props['articles'][0]['title'])->toBe('Article 001')
        ->and($props['more'])->toBe(dpNewsPos($props['articles'][59]));

    // An article published meanwhile never shifts a page.
    DB::table('news_articles')->insert([...$row, 'title' => 'Zz Breaking', 'status' => 'published', 'published_at' => now()->subSecond()]);
    $all = $props['articles'];
    for ($more = $props['more'], $pages = 0; $more !== null; $pages++) {
        expect($pages)->toBeLessThan(10);
        $page = $this->getJson(route('news.older', ['before' => $more]))->assertOk()->json();
        expect(count($page['items']))->toBeLessThanOrEqual(NewsController::PAGE)
            ->and(array_keys($page['items'][0]))->toBe(array_keys($props['articles'][0]));
        $all = [...$all, ...$page['items']];
        $more = $page['more'];
    }
    $titles = array_column($all, 'title');
    expect($all)->toHaveCount(102)
        ->and(count(array_unique(array_column($all, 'id'))))->toBe(102)
        ->and(array_slice($titles, -3))->toBe(['Article 100', 'Same 002', 'Same 001'])
        ->and($titles)->not->toContain('Zz Draft')->not->toContain('Zz Hidden')->not->toContain('Zz Later')->not->toContain('Zz Breaking');
    for ($i = 1; $i < count($all); $i++) {
        [$t1, $id1] = array_map('intval', explode('.', dpNewsPos($all[$i - 1])));
        [$t2, $id2] = array_map('intval', explode('.', dpNewsPos($all[$i])));
        expect($t1 > $t2 || ($t1 === $t2 && $id1 > $id2))->toBeTrue();
    }

    // Under a section, the older pages hold that section only.
    $transfers = $this->getJson(route('news.older', ['before' => $props['more'], 'category' => 'transfers']))->assertOk()->json();
    expect(array_column($transfers['items'], 'title'))->toBe(['Same 002', 'Same 001'])->and($transfers['more'])->toBeNull();
});

it('sends no news cursor when every article is on the page, and refuses a crafted cursor or section', function () {
    dpArticles(3, 'africa', now()->subHour()->startOfSecond());
    $props = dpProps($this, 'news');
    expect($props['articles'])->toHaveCount(3)->and($props['more'])->toBeNull();

    $ok = dpNewsPos($props['articles'][0]);
    $this->getJson(route('news.older', ['before' => $ok]))->assertOk()->assertJsonCount(2, 'items')->assertJsonPath('more', null);
    foreach ([
        [], ['before' => ''], ['before' => 'abc'], ['before' => '12'], ['before' => '1.2.3'], ['before' => '-1.2'], ['before' => '1.x'],
        ['before' => str_repeat('1', 12).'.1'], ['before' => $ok, 'category' => 'sports'],
    ] as $query) {
        $this->getJson(route('news.older', $query))->assertStatus(422);
    }
    expect(collect(Route::getRoutes()->getByName('news.older')->gatherMiddleware()))->toContain('throttle:news-pages');
});
