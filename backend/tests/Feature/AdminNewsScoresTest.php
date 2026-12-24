<?php

use App\Models\AuditLog;
use App\Models\FootballMatch;
use App\Models\NewsArticle;
use App\Models\PlayerProfile;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

// Administration part 2b (decisions.md 2026-12-24): the News and Scores tabs, the editors of Football › News and scores.
// Articles are written, edited, published and hidden only through NewsArticle::write / edit / publish / hide, matches
// entered, edited and removed only through FootballMatch::enter / edit / remove (audit_log). Typed texts are cleaned with
// TypedText. Each change sends the version the page showed (admin.errors.changed when it changed meanwhile).

function ansAdmin(string $name = 'Team Admin'): User
{
    return User::factory()->admin()->create(['name' => $name]);
}

/** Props of an admin tab (or another page) as $user sees it. */
function ansProps($test, ?User $user, string $route, array $query = [], ?string $component = null): array
{
    $out = null;
    if ($user === null) {
        Auth::forgetGuards();
    }
    ($user ? $test->actingAs($user) : $test)->get(route($route, $query))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out, $component, $route) {
            $p->component($component ?? str_replace('.', '/', $route));
            $out = $p->toArray()['props'];
        });

    return $out;
}

/** The form's fields as the News tab sends them. */
function ansArticleForm(array $over = []): array
{
    return [
        'category' => 'africa', 'language' => 'en', 'title' => 'Academies placed a record number of players', 'summary' => 'A record season.',
        'body' => "First paragraph.\n\nSecond paragraph.", 'source_name' => 'CAF', 'source_url' => 'https://www.cafonline.com/', 'translations' => [],
        ...$over,
    ];
}

/** The form's fields as the Scores tab sends them (the kick-off as an ISO time with its offset). */
function ansMatchForm(array $over = []): array
{
    return [
        'competition' => 'Ligue 1', 'home_team' => 'Union Saint-Clair', 'away_team' => 'FC Rivière-Nord', 'status' => 'finished',
        'minute' => null, 'home_score' => 2, 'away_score' => 1, 'kickoff_at' => now()->subHours(20)->toIso8601String(), ...$over,
    ];
}

/** The version of an article or match as the tab shows it. */
function ansVersion($test, User $admin, string $tab, int $id): string
{
    $list = $tab === 'news' ? 'articles' : 'matches';

    return collect(ansProps($test, $admin, 'admin.'.$tab)[$list])->firstWhere('id', $id)['version'];
}

it('opens the News and Scores tabs to active admins only, and their actions have their own limiters', function () {
    $article = NewsArticle::write(ansAdmin(), ansArticleForm());
    $match = FootballMatch::enter(ansAdmin(), ansMatchForm());
    foreach (['admin.news', 'admin.scores'] as $route) {
        $this->get(route($route))->assertRedirect(route('login'));
    }
    $player = PlayerProfile::factory()->aged(21)->create()->user;

    foreach ([$player, User::factory()->club()->create(), User::factory()->admin()->suspended()->create()] as $user) {
        $this->actingAs($user)->get(route('admin.news'))->assertForbidden();
        $this->actingAs($user)->get(route('admin.news.article', $article))->assertForbidden();
        $this->actingAs($user)->get(route('admin.scores'))->assertForbidden();
        $this->actingAs($user)->post(route('admin.news.store'), ansArticleForm(['title' => 'Not by an admin']))->assertForbidden();
        $this->actingAs($user)->post(route('admin.news.update', $article), ansArticleForm(['title' => 'Changed', 'version' => 'x']))->assertForbidden();
        $this->actingAs($user)->post(route('admin.news.hide', $article), ['version' => 'x'])->assertForbidden();
        $this->actingAs($user)->post(route('admin.news.publish', $article), ['version' => 'x'])->assertForbidden();
        $this->actingAs($user)->post(route('admin.scores.store'), ansMatchForm())->assertForbidden();
        $this->actingAs($user)->post(route('admin.scores.update', $match), ansMatchForm(['home_score' => 5, 'version' => 'x']))->assertForbidden();
        $this->actingAs($user)->post(route('admin.scores.remove', $match), ['version' => 'x'])->assertForbidden();
    }
    expect(NewsArticle::count())->toBe(1)->and($article->fresh()->title)->toBe('Academies placed a record number of players')
        ->and(FootballMatch::count())->toBe(1)->and($match->fresh()->home_score)->toBe(2);

    foreach (['admin.news.store', 'admin.news.update', 'admin.news.publish', 'admin.news.hide'] as $name) {
        expect(Route::getRoutes()->getByName($name)->gatherMiddleware())->toContain('throttle:admin-news');
    }
    foreach (['admin.scores.store', 'admin.scores.update', 'admin.scores.remove'] as $name) {
        expect(Route::getRoutes()->getByName($name)->gatherMiddleware())->toContain('throttle:admin-scores');
    }
});

it('writes an article as a draft or published at once, cleaned, and previews drafts for admins only', function () {
    $admin = ansAdmin();
    $this->actingAs($admin)->from(route('admin.news'))->post(route('admin.news.store'), ansArticleForm([
        'title' => "  Academies\u{202E} placed\u{200B}   a record ",
        'summary' => "Line one\nline two",
        'body' => "First paragraph\u{2067}.\n\nSecond\u{200D} paragraph.",
        'source_name' => " CAF\u{FEFF} ",
        'translations' => ['fr' => ['title' => " Un record\u{202B} ", 'summary' => '', 'body' => "Ligne 1\nLigne 2\u{200F}"], 'de' => ['title' => '', 'summary' => ' ', 'body' => '']],
    ]))->assertRedirect(route('admin.news'))->assertSessionHasNoErrors();

    $draft = NewsArticle::sole();
    expect($draft->only(['status', 'title', 'summary', 'body', 'source_name', 'translations', 'created_by']))->toBe([
        'status' => 'draft', 'title' => 'Academies placed a record', 'summary' => 'Line one line two',
        'body' => "First paragraph.\n\nSecond\u{200D} paragraph.", 'source_name' => 'CAF',
        'translations' => ['fr' => ['title' => 'Un record', 'summary' => null, 'body' => "Ligne 1\nLigne 2"]], 'created_by' => $admin->id,
    ])
        ->and($draft->published_at)->toBeNull()
        ->and(AuditLog::where('action', 'news_article.created')->sole()->meta)->toBe(['status' => 'draft']);

    // A draft: not on /news; its preview opens for active admins only.
    expect(ansProps($this, null, 'news', component: 'news/index')['articles'])->toBe([]);
    $this->actingAs($admin)->get(route('news.show', $draft))->assertOk();
    Auth::forgetGuards();
    $this->get(route('news.show', $draft))->assertNotFound();
    $this->actingAs(PlayerProfile::factory()->aged(21)->create()->user)->get(route('news.show', $draft))->assertNotFound();
    $this->actingAs(User::factory()->admin()->suspended()->create())->get(route('news.show', $draft))->assertNotFound();

    // Published at once.
    $this->actingAs($admin)->post(route('admin.news.store'), ansArticleForm(['title' => 'Trials in Dakar', 'publish' => true]))->assertSessionHasNoErrors();
    $published = NewsArticle::latest('id')->first();
    expect($published->status)->toBe('published')->and($published->published_at)->not->toBeNull()
        ->and(collect(ansProps($this, null, 'news', component: 'news/index')['articles'])->pluck('title')->all())->toBe(['Trials in Dakar']);

    // The list: newest first, with the status, versions written and author.
    $props = ansProps($this, $admin, 'admin.news');
    expect(collect($props['articles'])->pluck('id')->all())->toBe([$published->id, $draft->id])
        ->and($props['articles'][1])->toMatchArray(['status' => 'draft', 'title' => 'Academies placed a record', 'translations' => ['fr'],
            'source_name' => 'CAF', 'is_example' => false, 'published_at' => null, 'author' => 'Team Admin'])
        ->and($props['total'])->toBe(2)
        ->and($props['options'])->toMatchArray(['languages' => ['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'], 'maxTitle' => 200, 'maxList' => 100]);
});

it('refuses an article with what the form shows next to each field', function () {
    $admin = ansAdmin();
    $send = fn (array $over) => $this->actingAs($admin)->from(route('admin.news'))->post(route('admin.news.store'), ansArticleForm($over));

    $send(['category' => 'gossip'])->assertSessionHasErrors(['category' => 'admin.news.errors.category']);
    $send(['language' => 'it'])->assertSessionHasErrors(['language' => 'admin.news.errors.language']);
    $send(['title' => "\u{200B}\u{202E} "])->assertSessionHasErrors(['title' => 'admin.news.errors.title']);
    $send(['title' => str_repeat('a', 201)])->assertSessionHasErrors(['title' => 'admin.news.errors.title']);
    $send(['summary' => str_repeat('a', 401)])->assertSessionHasErrors(['summary' => 'admin.news.errors.summary']);
    $send(['body' => str_repeat('a', 10001)])->assertSessionHasErrors(['body' => 'admin.news.errors.body']);
    $send(['source_name' => str_repeat('a', 121)])->assertSessionHasErrors(['source_name' => 'admin.news.errors.source_name']);
    $send(['source_url' => 'javascript:alert(1)'])->assertSessionHasErrors(['source_url' => 'admin.news.errors.source_url']);
    $send(['source_url' => 'www.cafonline.com'])->assertSessionHasErrors(['source_url' => 'admin.news.errors.source_url']);
    $send(['translations' => ['fr' => ['title' => '', 'summary' => 'Résumé sans titre']]])
        ->assertSessionHasErrors(['translations.fr.title' => 'admin.news.errors.title']);
    $send(['translations' => ['en' => ['title' => 'Same language']]])->assertSessionHasErrors(['translations' => 'admin.news.errors.translations']);
    $send(['translations' => ['it' => ['title' => 'Lingua']]])->assertSessionHasErrors(['translations' => 'admin.news.errors.translations']);
    $send(['title' => ['an', 'array']])->assertSessionHasErrors(['title' => 'admin.news.errors.title']);

    expect(NewsArticle::count())->toBe(0)->and(AuditLog::where('action', 'like', 'news_article.%')->count())->toBe(0);
    // Exactly at the limits: saved.
    $send(['title' => str_repeat('a', 200), 'summary' => str_repeat('b', 400), 'body' => str_repeat('c', 10000), 'source_name' => str_repeat('d', 120), 'source_url' => 'http://example.org/'.str_repeat('e', 481)])
        ->assertSessionHasNoErrors();
    expect(NewsArticle::count())->toBe(1);
});

it('edits, publishes and hides an article only as the tab showed it, keeping its first publication date', function () {
    $admin = ansAdmin();
    $other = ansAdmin('Other Admin');
    $article = NewsArticle::write($admin, ansArticleForm(['translations' => ['fr' => ['title' => 'Titre', 'summary' => 'Résumé']]]));

    // The form loads everything it edits.
    $full = $this->actingAs($admin)->getJson(route('admin.news.article', $article))->assertOk()->json();
    expect($full)->toMatchArray(['id' => $article->id, 'status' => 'draft', 'title' => 'Academies placed a record number of players',
        'body' => "First paragraph.\n\nSecond paragraph.", 'translations' => ['fr' => ['title' => 'Titre', 'summary' => 'Résumé', 'body' => '']]])
        ->and($full['version'])->toBe(ansVersion($this, $admin, 'news', $article->id));

    // Another admin saved meanwhile: the first one's change is refused.
    $shown = $full['version'];
    $this->actingAs($other)->post(route('admin.news.update', $article), ansArticleForm(['title' => 'Edited by the other admin', 'version' => $shown]))
        ->assertSessionHasNoErrors();
    $this->actingAs($admin)->from(route('admin.news'))->post(route('admin.news.update', $article), ansArticleForm(['title' => 'Mine', 'version' => $shown]))
        ->assertSessionHasErrors(['article' => 'admin.errors.changed']);
    expect($article->fresh()->title)->toBe('Edited by the other admin')
        ->and($article->fresh()->translations)->toBeNull() // the form sent no versions: none kept
        ->and(AuditLog::where('action', 'news_article.edited')->sole()->meta['fields'])->toContain('title', 'translations');

    // Publish (a published article can't be published again), hide (a hidden one can't be hidden again), publish again.
    $this->actingAs($admin)->post(route('admin.news.hide', $article), ['version' => ansVersion($this, $admin, 'news', $article->id)])
        ->assertSessionHasErrors(['article' => 'admin.errors.changed']);
    $this->actingAs($admin)->post(route('admin.news.publish', $article), ['version' => ansVersion($this, $admin, 'news', $article->id)])->assertSessionHasNoErrors();
    $first = $article->fresh()->published_at;
    expect($article->fresh()->status)->toBe('published')->and($first)->not->toBeNull();
    $this->actingAs($admin)->post(route('admin.news.publish', $article), ['version' => ansVersion($this, $admin, 'news', $article->id)])
        ->assertSessionHasErrors(['article' => 'admin.errors.changed']);

    $this->travel(2)->days();
    $this->actingAs($admin)->post(route('admin.news.hide', $article), ['version' => ansVersion($this, $admin, 'news', $article->id)])->assertSessionHasNoErrors();
    expect($article->fresh()->status)->toBe('hidden');
    $this->actingAs($admin)->post(route('admin.news.publish', $article), ['version' => ansVersion($this, $admin, 'news', $article->id)])->assertSessionHasNoErrors();
    expect($article->fresh()->status)->toBe('published')->and($article->fresh()->published_at->eq($first))->toBeTrue()
        ->and(AuditLog::where('action', 'news_article.published')->count())->toBe(2)
        ->and(AuditLog::where('action', 'news_article.hidden')->sole()->meta)->toBeNull();

    // Filters: section and status (unknown values are ignored).
    NewsArticle::write($admin, ansArticleForm(['category' => 'europe', 'title' => 'European draft']));
    $props = ansProps($this, $admin, 'admin.news', ['category' => 'europe', 'status' => 'draft']);
    expect(collect($props['articles'])->pluck('title')->all())->toBe(['European draft'])
        ->and($props['filters'])->toBe(['category' => 'europe', 'status' => 'draft'])->and($props['total'])->toBe(1);
    $props = ansProps($this, $admin, 'admin.news', ['category' => 'gossip', 'status' => 'deleted']);
    expect($props['filters'])->toBe(['category' => null, 'status' => null])->and($props['total'])->toBe(2);
});

it('enters, edits and removes matches with the checks of the Scores tab', function () {
    $admin = ansAdmin();
    $send = fn (array $over) => $this->actingAs($admin)->from(route('admin.scores'))->post(route('admin.scores.store'), ansMatchForm($over));

    $send(['home_team' => "  Union\u{202E}  Saint-Clair ", 'away_team' => " FC Rivière-Nord\u{200B}", 'competition' => " Ligue\u{2066} 1 "])
        ->assertRedirect(route('admin.scores'))->assertSessionHasNoErrors();
    $match = FootballMatch::sole();
    expect($match->only(['competition', 'home_team', 'away_team', 'status', 'home_score', 'away_score', 'minute', 'source', 'created_by']))->toBe([
        'competition' => 'Ligue 1', 'home_team' => 'Union Saint-Clair', 'away_team' => 'FC Rivière-Nord', 'status' => 'finished',
        'home_score' => 2, 'away_score' => 1, 'minute' => null, 'source' => 'admin', 'created_by' => $admin->id,
    ])->and(AuditLog::where('action', 'football_match.created')->sole()->meta)->toBe(['status' => 'finished']);

    // Teams: two different ones (whatever the case or invisible characters), 120 characters each at most.
    $send(['away_team' => "union SAINT-clair\u{200B}"])->assertSessionHasErrors(['away_team' => 'admin.scores.errors.teams']);
    $send(['home_team' => ''])->assertSessionHasErrors(['home_team' => 'admin.scores.errors.teams']);
    $send(['home_team' => str_repeat('a', 121)])->assertSessionHasErrors(['home_team' => 'admin.scores.errors.teams']);
    $send(['competition' => str_repeat('a', 121)])->assertSessionHasErrors(['competition' => 'admin.scores.errors.competition']);
    $send(['status' => 'half_time'])->assertSessionHasErrors(['status' => 'admin.scores.errors.status']);
    // Scores: both, 0 to 99, for a live or finished match only.
    $send(['home_score' => 100])->assertSessionHasErrors(['home_score' => 'admin.scores.errors.score']);
    $send(['away_score' => -1])->assertSessionHasErrors(['away_score' => 'admin.scores.errors.score']);
    $send(['away_score' => null])->assertSessionHasErrors(['away_score' => 'admin.scores.errors.score']);
    $send(['status' => 'upcoming', 'kickoff_at' => now()->addDay()->toIso8601String()])->assertSessionHasErrors(['home_score' => 'admin.scores.errors.score']);
    // The minute: 0 to 130, only while live.
    $send(['status' => 'live', 'minute' => 131, 'kickoff_at' => now()->subHour()->toIso8601String()])->assertSessionHasErrors(['minute' => 'admin.scores.errors.minute']);
    $send(['status' => 'live', 'minute' => -1, 'kickoff_at' => now()->subHour()->toIso8601String()])->assertSessionHasErrors(['minute' => 'admin.scores.errors.minute']);
    $send(['minute' => 90])->assertSessionHasErrors(['minute' => 'admin.scores.errors.minute']);
    // The kick-off: a date and time within a year of today.
    $send(['kickoff_at' => null])->assertSessionHasErrors(['kickoff_at' => 'admin.scores.errors.kickoff']);
    $send(['kickoff_at' => 'not a date'])->assertSessionHasErrors(['kickoff_at' => 'admin.scores.errors.kickoff']);
    $send(['kickoff_at' => now()->subDays(367)->toIso8601String()])->assertSessionHasErrors(['kickoff_at' => 'admin.scores.errors.kickoff']);
    $send(['status' => 'upcoming', 'home_score' => null, 'away_score' => null, 'kickoff_at' => now()->addDays(367)->toIso8601String()])
        ->assertSessionHasErrors(['kickoff_at' => 'admin.scores.errors.kickoff']);
    expect(FootballMatch::count())->toBe(1);

    // The edge values pass: minute 0 and 130, scores 0 and 99, a kick-off 365 days ahead.
    $send(['status' => 'live', 'minute' => 0, 'home_score' => 0, 'away_score' => 0, 'kickoff_at' => now()->toIso8601String()])->assertSessionHasNoErrors();
    $send(['status' => 'live', 'minute' => 130, 'home_score' => 99, 'away_score' => 99, 'kickoff_at' => now()->subHours(2)->toIso8601String()])->assertSessionHasNoErrors();
    $send(['status' => 'upcoming', 'home_score' => null, 'away_score' => null, 'kickoff_at' => now()->addDays(365)->toIso8601String()])->assertSessionHasNoErrors();
    $send(['status' => 'postponed', 'home_score' => null, 'away_score' => null, 'competition' => null])->assertSessionHasNoErrors();
    expect(FootballMatch::count())->toBe(5)->and(FootballMatch::where('minute', 0)->sole()->status)->toBe('live');

    // Edit: the score of an old match can change without its kick-off being checked again.
    $match->forceFill(['kickoff_at' => now()->subDays(400)])->save();
    $this->actingAs($admin)->post(route('admin.scores.update', $match), ansMatchForm([
        'home_score' => 3, 'kickoff_at' => $match->fresh()->kickoff_at->toIso8601String(), 'version' => ansVersion($this, $admin, 'scores', $match->id),
    ]))->assertSessionHasNoErrors();
    expect($match->fresh()->home_score)->toBe(3)
        ->and(AuditLog::where('action', 'football_match.updated')->sole()->meta)->toMatchArray(['fields' => ['home_score'], 'score' => [3, 1]]);
    $stale = ansVersion($this, $admin, 'scores', $match->id);
    $this->actingAs($admin)->post(route('admin.scores.update', $match), ansMatchForm(['home_score' => 4, 'kickoff_at' => now()->subDays(399)->toIso8601String(), 'version' => $stale]))
        ->assertSessionHasErrors(['kickoff_at' => 'admin.scores.errors.kickoff']);
    expect($match->fresh()->home_score)->toBe(3);
    $this->actingAs($admin)->post(route('admin.scores.update', $match), ansMatchForm(['home_score' => 4, 'version' => 'x']))
        ->assertSessionHasErrors(['match' => 'admin.errors.changed']);

    // The list: latest kick-off first, filter by status.
    $props = ansProps($this, $admin, 'admin.scores');
    expect($props['total'])->toBe(5)->and($props['matches'][0]['status'])->toBe('upcoming')
        ->and(end($props['matches'])['id'])->toBe($match->id)
        ->and($props['options'])->toMatchArray(['maxMinute' => 130, 'rangeDays' => 366]);
    expect(collect(ansProps($this, $admin, 'admin.scores', ['status' => 'live'])['matches'])->pluck('status')->unique()->all())->toBe(['live']);

    // Remove: only as shown; the audit row keeps the teams and the date.
    $this->actingAs($admin)->post(route('admin.scores.remove', $match), ['version' => 'x'])->assertSessionHasErrors(['match' => 'admin.errors.changed']);
    $this->actingAs($admin)->post(route('admin.scores.remove', $match), ['version' => ansVersion($this, $admin, 'scores', $match->id)])->assertSessionHasNoErrors();
    expect(FootballMatch::find($match->id))->toBeNull()
        ->and(AuditLog::where('action', 'football_match.removed')->sole()->meta)->toMatchArray(['home_team' => 'Union Saint-Clair', 'away_team' => 'FC Rivière-Nord']);
});

it('keeps the example news and matches an admin changed on the tabs when the demo dates are refreshed', function () {
    $this->seed(DemoSeeder::class);
    $admin = User::firstWhere('email', 'admin@example.com');
    $article = NewsArticle::where('is_example', true)->orderBy('id')->first();
    $match = FootballMatch::where('home_team', 'Union Saint-Clair')->sole();
    $published = $article->published_at;
    $kickoff = $match->kickoff_at;

    $full = $this->actingAs($admin)->getJson(route('admin.news.article', $article))->json();
    $this->actingAs($admin)->post(route('admin.news.update', $article), [
        ...collect($full)->only(['category', 'language', 'title', 'summary', 'body', 'source_name', 'source_url', 'translations'])->all(),
        'summary' => 'Edited by the team.', 'version' => $full['version'],
    ])->assertSessionHasNoErrors();
    $item = collect(ansProps($this, $admin, 'admin.scores')['matches'])->firstWhere('id', $match->id);
    $this->actingAs($admin)->post(route('admin.scores.update', $match), [
        ...collect($item)->only(['competition', 'home_team', 'away_team', 'status', 'minute', 'home_score', 'away_score', 'kickoff_at'])->all(),
        'away_score' => 2, 'version' => $item['version'],
    ])->assertSessionHasNoErrors();
    expect($article->fresh()->is_example)->toBeTrue()->and($article->fresh()->summary)->toBe('Edited by the team.')
        ->and($match->fresh()->away_score)->toBe(2);

    $this->travel(8)->days();
    Artisan::call('demo:refresh-dates');
    expect(Artisan::output())->toContain('2 changed by an admin')
        ->and($article->fresh()->published_at->eq($published))->toBeTrue()
        ->and($match->fresh()->kickoff_at->eq($kickoff))->toBeTrue()
        ->and(NewsArticle::where('is_example', true)->whereKeyNot($article->id)->get()->every(fn ($a) => $a->published_at->gt(now()->subDays(8))))->toBeTrue();
});
