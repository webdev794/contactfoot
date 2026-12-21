<?php

use App\Models\AuditLog;
use App\Models\FootballMatch;
use App\Models\NewsArticle;
use App\Models\User;
use App\Services\Scores\Scores;
use App\Services\Scores\ScoresProvider;
use Database\Seeders\DemoSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

// Football › News and scores: public, read only. Articles are written by Contactfoot admins only (model methods writing
// audit_log; plain text, http(s) source links, no AI, versions in other site languages written by the team); scores are
// entered by admins until a data provider is plugged in (config/scores.php, App\Services\Scores); demo rows are
// marked as examples.

function nwAdmin(): User
{
    return User::factory()->admin()->create();
}

function nwArticle(array $data = [], bool $publish = true, ?User $admin = null): NewsArticle
{
    return NewsArticle::write($admin ?? nwAdmin(), [
        'category' => 'africa', 'language' => 'en', 'title' => 'Academies placed a record number of players', ...$data,
    ], $publish);
}

function nwMatch(array $data = [], ?User $admin = null): FootballMatch
{
    return FootballMatch::enter($admin ?? nwAdmin(), [
        'home_team' => 'Union Saint-Clair', 'away_team' => 'FC Rivière-Nord', 'status' => 'finished', 'home_score' => 2,
        'away_score' => 1, 'kickoff_at' => now()->subHours(20)->toIso8601String(), ...$data,
    ]);
}

function nwProps($test, ?User $user = null, string $route = 'news', array $params = [], string $component = 'news/index', ?string $locale = null): array
{
    $out = null;
    if ($user === null) {
        Auth::forgetGuards();
    }
    $request = $user ? $test->actingAs($user) : $test;
    if ($locale) {
        $request = $request->withCookie('locale', $locale);
    }
    $request->get(route($route, $params))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out, $component) {
            $p->component($component);
            $out = $p->toArray()['props'];
        });

    return $out;
}

it('is a built public page showing published articles newest first, as plain text', function () {
    $admin = nwAdmin();
    $old = nwArticle(['title' => 'Older'], admin: $admin);
    $old->forceFill(['published_at' => now()->subDay()])->save();
    $new = nwArticle(['title' => '<b>Bold</b> <script>alert(1)</script>', 'summary' => 'Short', 'category' => 'transfers'], admin: $admin);
    nwArticle(['title' => 'Draft'], publish: false, admin: $admin);
    nwArticle(['title' => 'Hidden'], admin: $admin)->hide($admin);
    nwArticle(['title' => 'Later'], admin: $admin)->forceFill(['published_at' => now()->addDay()])->save();

    $props = nwProps($this);

    expect(collect($props['articles'])->pluck('title')->all())->toBe(['<b>Bold</b> <script>alert(1)</script>', 'Older'])
        ->and($props['articles'][0])->toMatchArray([
            'id' => $new->id, 'category' => 'transfers', 'summary' => 'Short', 'example' => false,
        ])
        ->and($props['options']['categories'])->toBe(['africa', 'transfers', 'europe', 'development', 'womens'])
        ->and($props['stats'])->toHaveKeys(['open_offers', 'countries_covered', 'new_today'])
        ->and($props['scores']['provider'])->toBe('database');

    expect(json_decode(file_get_contents(base_path('routes/pages.json')), true))->toContain(['id' => 'news', 'path' => '/news', 'built' => true])
        ->and(Route::has('pages.news'))->toBeFalse();
    // Texts are rendered by React as text (never dangerouslySetInnerHTML).
    foreach (['pages/news/index.tsx', 'pages/news/show.tsx', 'components/news/article-meta.tsx'] as $file) {
        expect(file_get_contents(resource_path('js/'.$file)))->not->toContain('dangerouslySetInnerHTML');
    }
});

it('shows the version in the reader\'s language when the team wrote one, else the original with its language', function () {
    $article = nwArticle([
        'title' => 'Winter window', 'summary' => 'Full-backs top the list.',
        'translations' => ['fr' => ['title' => "Mercato d'hiver", 'summary' => 'Les latéraux en tête.']],
    ]);

    $fr = nwProps($this, locale: 'fr')['articles'][0];
    $de = nwProps($this, locale: 'de')['articles'][0];
    $en = nwProps($this, locale: 'en')['articles'][0];

    expect($fr)->toMatchArray(['title' => "Mercato d'hiver", 'summary' => 'Les latéraux en tête.', 'language' => null])
        ->and($de)->toMatchArray(['title' => 'Winter window', 'language' => 'en'])
        ->and($en)->toMatchArray(['title' => 'Winter window', 'language' => null])
        ->and($article->localized('fr')['body'])->toBeNull();
});

it('opens a published article with its body and source; drafts and hidden ones only for admins', function () {
    $admin = nwAdmin();
    $article = nwArticle(['body' => "Line one\n\nLine two", 'source_name' => 'CAF', 'source_url' => 'https://www.cafonline.com/news'], admin: $admin);
    $other = nwArticle(['title' => 'Another'], admin: $admin);
    $draft = nwArticle(['title' => 'Draft'], publish: false, admin: $admin);

    $props = nwProps($this, null, 'news.show', ['article' => $article->id], 'news/show');
    expect($props['article'])->toMatchArray([
        'id' => $article->id, 'body' => "Line one\n\nLine two", 'source_name' => 'CAF',
        'source_url' => 'https://www.cafonline.com/news', 'published' => true, 'example' => false,
    ])->and(collect($props['more'])->pluck('id')->all())->toBe([$other->id]);

    Auth::forgetGuards();
    $this->get(route('news.show', $draft))->assertNotFound();
    $this->actingAs(User::factory()->create())->get(route('news.show', $draft))->assertNotFound();
    $this->get('/news/abc')->assertNotFound();

    $preview = nwProps($this, $admin, 'news.show', ['article' => $draft->id], 'news/show');
    expect($preview['article']['published'])->toBeFalse();

    $article->hide($admin);
    Auth::forgetGuards();
    $this->get(route('news.show', $article))->assertNotFound();
    $admin->forceFill(['status' => 'suspended'])->save();
    $this->actingAs($admin->fresh())->get(route('news.show', $draft))->assertNotFound();
});

it('lets only active admins write, edit, publish and hide articles, each written to audit_log', function () {
    $admin = nwAdmin();
    expect(fn () => nwArticle(admin: User::factory()->create()))->toThrow(AuthorizationException::class)
        ->and(fn () => nwArticle(admin: User::factory()->admin()->create(['status' => 'suspended'])))->toThrow(AuthorizationException::class);

    $article = nwArticle(['title' => '  Spaces  ', 'summary' => '   '], publish: false, admin: $admin);
    expect($article->status)->toBe('draft')->and($article->published_at)->toBeNull()
        ->and($article->title)->toBe('Spaces')->and($article->summary)->toBeNull()
        ->and($article->created_by)->toBe($admin->id);

    $article->publish($admin);
    $publishedAt = $article->published_at;
    $article->edit($admin, ['category' => 'europe', 'language' => 'en', 'title' => 'New title']);
    $article->hide($admin, 'outdated');
    $article->publish($admin);

    expect($article->fresh())->toMatchArray(['status' => 'published', 'category' => 'europe', 'title' => 'New title'])
        ->and($article->fresh()->published_at->eq($publishedAt))->toBeTrue()
        ->and(AuditLog::where('target_type', $article->getMorphClass())->where('target_id', $article->id)->orderBy('id')->pluck('action')->all())
        ->toBe(['news_article.created', 'news_article.published', 'news_article.edited', 'news_article.hidden', 'news_article.published']);

    expect(fn () => $article->hide(User::factory()->create()))->toThrow(AuthorizationException::class)
        ->and(fn () => $article->edit(User::factory()->create(), ['category' => 'africa', 'language' => 'en', 'title' => 'x']))->toThrow(AuthorizationException::class);
});

it('refuses bad article input: unknown codes, non-http links, wrong translations, too long texts', function (array $data) {
    expect(fn () => nwArticle($data))->toThrow(ValidationException::class);
    expect(NewsArticle::count())->toBe(0);
})->with([
    'category' => [['category' => 'gossip']],
    'language' => [['language' => 'it']],
    'no title' => [['title' => '']],
    'title too long' => [['title' => str_repeat('a', NewsArticle::MAX_TITLE + 1)]],
    'javascript link' => [['source_url' => 'javascript:alert(1)']],
    'data link' => [['source_url' => 'data:text/html,hi']],
    'ftp link' => [['source_url' => 'ftp://example.com/file']],
    'translation in an unknown language' => [['translations' => ['it' => ['title' => 'Ciao']]]],
    'translation in the original language' => [['translations' => ['en' => ['title' => 'Again']]]],
    'translation without title' => [['translations' => ['fr' => ['summary' => 'Sans titre']]]],
]);

it('lets only admins enter, update and remove matches, with consistent scores, each written to audit_log', function () {
    $admin = nwAdmin();
    expect(fn () => nwMatch(admin: User::factory()->create()))->toThrow(AuthorizationException::class);

    $match = nwMatch(['status' => 'live', 'home_score' => 1, 'away_score' => 1, 'minute' => 67, 'kickoff_at' => now()->subMinutes(70)->toIso8601String()], $admin);
    expect($match)->toMatchArray(['status' => 'live', 'minute' => 67, 'source' => 'admin', 'is_example' => false]);

    // Full time: the minute goes, the score stays unless given.
    $match->edit($admin, ['status' => 'finished', 'home_score' => 2]);
    expect($match->fresh())->toMatchArray(['status' => 'finished', 'home_score' => 2, 'away_score' => 1, 'minute' => null]);
    // Postponed: no score.
    $match->edit($admin, ['status' => 'postponed']);
    expect($match->fresh())->toMatchArray(['status' => 'postponed', 'home_score' => null, 'away_score' => null]);

    expect(fn () => $match->edit(User::factory()->create(), ['status' => 'upcoming']))->toThrow(AuthorizationException::class);
    $id = $match->id;
    $match->remove($admin);
    expect(FootballMatch::find($id))->toBeNull()
        ->and(AuditLog::where('target_id', $id)->where('target_type', (new FootballMatch)->getMorphClass())->orderBy('id')->pluck('action')->all())
        ->toBe(['football_match.created', 'football_match.updated', 'football_match.updated', 'football_match.removed']);
});

it('refuses inconsistent match input', function (array $data) {
    expect(fn () => nwMatch($data))->toThrow(ValidationException::class);
    expect(FootballMatch::count())->toBe(0);
})->with([
    'finished without score' => [['home_score' => null]],
    'upcoming with a score' => [['status' => 'upcoming']],
    'minute when not live' => [['minute' => 50]],
    'minute too high' => [['status' => 'live', 'minute' => 200]],
    'negative score' => [['home_score' => -1]],
    'same teams' => [['away_team' => 'Union Saint-Clair']],
    'no kick-off' => [['kickoff_at' => null]],
    'unknown status' => [['status' => 'abandoned']],
]);

it('shows live matches first, then recent results, then upcoming ones, within the configured days', function () {
    $admin = nwAdmin();
    nwMatch(['home_team' => 'Recent', 'kickoff_at' => now()->subHours(3)->toIso8601String()], $admin);
    nwMatch(['home_team' => 'Older', 'kickoff_at' => now()->subDays(3)->toIso8601String()], $admin);
    nwMatch(['home_team' => 'Too old', 'kickoff_at' => now()->subDays(8)->toIso8601String()], $admin);
    $live = nwMatch(['home_team' => 'Live', 'status' => 'live', 'minute' => 12, 'kickoff_at' => now()->subMinutes(15)->toIso8601String()], $admin);
    nwMatch(['home_team' => 'Soon', 'status' => 'upcoming', 'home_score' => null, 'away_score' => null, 'kickoff_at' => now()->addHours(5)->toIso8601String()], $admin);
    nwMatch(['home_team' => 'Late', 'status' => 'upcoming', 'home_score' => null, 'away_score' => null, 'kickoff_at' => now()->subHour()->toIso8601String()], $admin);
    nwMatch(['home_team' => 'Postponed', 'status' => 'postponed', 'home_score' => null, 'away_score' => null, 'kickoff_at' => now()->addDays(2)->toIso8601String()], $admin);
    nwMatch(['home_team' => 'Far', 'status' => 'upcoming', 'home_score' => null, 'away_score' => null, 'kickoff_at' => now()->addDays(20)->toIso8601String()], $admin);
    nwMatch(['home_team' => 'Forgotten', 'status' => 'upcoming', 'home_score' => null, 'away_score' => null, 'kickoff_at' => now()->subHours(5)->toIso8601String()], $admin);

    $matches = nwProps($this)['scores']['matches'];
    expect(collect($matches)->pluck('home')->all())->toBe(['Live', 'Recent', 'Older', 'Late', 'Soon', 'Postponed'])
        ->and($matches[0])->toMatchArray([
            'id' => 'admin:'.$live->id, 'away' => 'FC Rivière-Nord', 'status' => 'live', 'minute' => 12,
            'home_score' => 2, 'away_score' => 1, 'example' => false, 'competition' => null,
        ])
        ->and($matches[4])->toMatchArray(['status' => 'upcoming', 'home_score' => null, 'minute' => null]);

    config(['scores.max' => 2]);
    expect(collect(nwProps($this)['scores']['matches'])->pluck('home')->all())->toBe(['Live', 'Recent']);
});

it('no longer shows a match left "live" 3 hours after kick-off as live: it moves to results as "score to be confirmed" (B113)', function () {
    $admin = nwAdmin();
    nwMatch(['home_team' => 'Now', 'status' => 'live', 'minute' => 80, 'kickoff_at' => now()->subMinutes(170)->toIso8601String()], $admin);
    $stale = nwMatch(['home_team' => 'Forgotten live', 'status' => 'live', 'minute' => 80, 'kickoff_at' => now()->subHours(5)->toIso8601String()], $admin);
    nwMatch(['home_team' => 'Result', 'kickoff_at' => now()->subHours(4)->toIso8601String()], $admin);
    nwMatch(['home_team' => 'Weeks ago', 'status' => 'live', 'minute' => 30, 'kickoff_at' => now()->subDays(20)->toIso8601String()], $admin);

    $matches = collect(nwProps($this)['scores']['matches']);
    expect($matches->pluck('home')->all())->toBe(['Now', 'Result', 'Forgotten live'])
        ->and($matches->pluck('status')->all())->toBe(['live', 'finished', 'unconfirmed'])
        ->and($matches[2])->toMatchArray(['id' => 'admin:'.$stale->id, 'minute' => null, 'home_score' => 2, 'away_score' => 1])
        ->and($stale->fresh()->status)->toBe('live'); // display only: the stored match is unchanged
});

it('uses a configured scores provider when available, cached, and falls back to the admins\' scores otherwise', function () {
    nwMatch(['home_team' => 'From the database']);

    // The "api" provider is not built yet (no account): the panel keeps the admins' scores.
    config(['scores.provider' => 'api']);
    expect(nwProps($this)['scores'])->toMatchArray(['provider' => 'database'])
        ->and(nwProps($this)['scores']['matches'][0]['home'])->toBe('From the database');

    $fake = new class implements ScoresProvider
    {
        public int $calls = 0;

        public function name(): string
        {
            return 'fake';
        }

        public function available(): bool
        {
            return true;
        }

        public function matches(Carbon $from, Carbon $to, int $limit): array
        {
            $this->calls++;

            return [['id' => 'fake:1', 'competition' => 'CAF Champions League', 'home' => 'Feed FC', 'away' => 'Data SC', 'home_score' => 0,
                'away_score' => 0, 'status' => 'live', 'minute' => 5, 'kickoff_at' => now()->toIso8601String(), 'example' => false]];
        }
    };
    app(Scores::class)->extend('fake', $fake);
    config(['scores.provider' => 'fake']);

    $scores = nwProps($this)['scores'];
    nwProps($this);
    expect($scores['provider'])->toBe('fake')
        ->and($scores['matches'][0]['home'])->toBe('Feed FC')
        ->and($fake->calls)->toBe(1); // second page view read the cache
});

it('seeds example news and matches once, marked as examples, and keeps the team\'s changes', function () {
    $this->seed(DemoSeeder::class);

    expect(NewsArticle::where('is_example', true)->published()->count())->toBe(6)
        ->and(NewsArticle::where('is_example', false)->count())->toBe(0)
        ->and(FootballMatch::where('is_example', true)->count())->toBe(4)
        ->and(AuditLog::where('action', DemoSeeder::NEWS_SEEDED_ACTION)->count())->toBe(1);

    $fr = nwProps($this, locale: 'fr');
    expect($fr['articles'])->toHaveCount(6)
        ->and(collect($fr['articles'])->every(fn ($a) => $a['example'] && $a['language'] === null))->toBeTrue()
        ->and($fr['articles'][0]['title'])->toBe('Les académies ouest-africaines ont placé un nombre record de joueurs en Europe cette saison')
        ->and(collect($fr['scores']['matches'])->pluck('status')->all())->toBe(['live', 'finished', 'finished', 'upcoming'])
        ->and(collect($fr['scores']['matches'])->every(fn ($m) => $m['example']))->toBeTrue();
    foreach (['zh', 'ar', 'ru'] as $locale) {
        expect(collect(nwProps($this, locale: $locale)['articles'])->pluck('language')->filter()->all())->toBe([]);
    }

    // An admin hides one example: a later db:seed never brings it back, nor adds any again.
    $admin = User::firstWhere('email', 'admin@example.com');
    NewsArticle::where('is_example', true)->first()->hide($admin);
    $this->seed(DemoSeeder::class);
    expect(NewsArticle::count())->toBe(6)->and(NewsArticle::published()->count())->toBe(5)
        ->and(FootballMatch::count())->toBe(4);
});

it('keeps the example news and matches recent on the test site (demo:refresh-dates), leaving the team\'s changes', function () {
    $this->seed(DemoSeeder::class);
    $admin = User::firstWhere('email', 'admin@example.com');
    $edited = FootballMatch::where('home_team', 'Union Saint-Clair')->sole();
    $edited->edit($admin, ['home_score' => 3]);
    $kickoff = $edited->fresh()->kickoff_at;

    // Right after seeding nothing moves.
    Artisan::call('demo:refresh-dates');
    expect(Artisan::output())->toContain('Example news and scores: 0 articles and 0 matches moved, 1 changed by an admin');

    $this->travel(8)->days();
    expect(nwProps($this)['scores']['matches'])->toHaveCount(0); // a stale "live" match no longer stays for ever (B113)

    Artisan::call('demo:refresh-dates');
    expect(Artisan::output())->toContain('Example news and scores: 6 articles and 3 matches moved, 1 changed by an admin');
    $lead = NewsArticle::published()->orderByDesc('published_at')->first();
    expect($lead->published_at->between(now()->subHours(3), now()->subHour()))->toBeTrue()
        ->and(FootballMatch::where('status', 'live')->sole()->kickoff_at->between(now()->subMinutes(71), now()->subMinutes(69)))->toBeTrue()
        ->and(FootballMatch::where('status', 'upcoming')->sole()->kickoff_at->isFuture())->toBeTrue()
        ->and($edited->fresh()->kickoff_at->eq($kickoff))->toBeTrue();
    expect(collect(nwProps($this)['scores']['matches'])->pluck('home')->all())
        ->toBe(['Atlas Union FC', 'Académie Horizon U19', 'SK Nordvik']);

    Artisan::call('demo:refresh-dates');
    expect(Artisan::output())->toContain('Example news and scores: 0 articles and 0 matches moved');
});

it('keeps what an admin leaves out when editing an article (B111)', function () {
    $admin = nwAdmin();
    $article = nwArticle(['summary' => 'Summary', 'body' => 'Body', 'source_name' => 'CAF', 'source_url' => 'https://www.cafonline.com/',
        'translations' => ['fr' => ['title' => 'Titre', 'summary' => 'Résumé']]], admin: $admin);

    $article->edit($admin, ['title' => 'New title']);
    expect($article->fresh())->toMatchArray(['title' => 'New title', 'summary' => 'Summary', 'body' => 'Body', 'category' => 'africa',
        'source_url' => 'https://www.cafonline.com/', 'translations' => ['fr' => ['title' => 'Titre', 'summary' => 'Résumé', 'body' => null]]])
        ->and(AuditLog::where('action', 'news_article.edited')->sole()->meta)->toBe(['fields' => ['title']]);

    // Given as empty: cleared. Still checked: a bad link or a translation in the new original language is refused.
    $article->edit($admin, ['summary' => '', 'source_url' => null, 'translations' => null]);
    expect($article->fresh())->toMatchArray(['summary' => null, 'source_url' => null, 'translations' => null, 'title' => 'New title']);
    expect(fn () => $article->edit($admin, ['source_url' => 'javascript:alert(1)']))->toThrow(ValidationException::class);
    $article->edit($admin, ['translations' => ['fr' => ['title' => 'Titre']]]);
    expect(fn () => $article->edit($admin, ['language' => 'fr']))->toThrow(ValidationException::class);
});

it('enters a match without a status as upcoming (B112)', function () {
    $match = FootballMatch::enter(nwAdmin(), ['home_team' => 'SK Nordvik', 'away_team' => 'Kristall FK', 'kickoff_at' => now()->addDay()->toIso8601String()]);
    expect($match->fresh())->toMatchArray(['status' => 'upcoming', 'home_score' => null, 'minute' => null]);
    expect(fn () => FootballMatch::enter(nwAdmin(), ['home_team' => 'A', 'away_team' => 'B', 'home_score' => 1, 'away_score' => 0, 'kickoff_at' => now()->toIso8601String()]))
        ->toThrow(ValidationException::class);
});
