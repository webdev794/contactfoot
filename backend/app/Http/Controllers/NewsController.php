<?php

namespace App\Http\Controllers;

use App\Models\NewsArticle;
use App\Models\User;
use App\Services\Codes;
use App\Services\OfferBoard;
use App\Services\Scores\Scores;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Football › News and scores (football_newsandscores.png): public, read only (Q13: news is open to everyone).
 * Articles are written by Contactfoot admins only (App\Models\NewsArticle: plain text, no images, optional source link,
 * no AI); the Scores panel comes from App\Services\Scores (admins' scores until a data provider is chosen). Nobody but
 * an admin acts here, so there is no form or report button on this page. Paging (decisions.md 2026-12-31 "News and
 * scores: paging past 60 articles"): the 60 newest articles come with the page as before; "Show older articles" loads
 * the next ones (older(): JSON, limiter news-pages), in the chosen section.
 */
class NewsController extends Controller
{
    /** Newest articles sent with the page (category tabs filter in the browser). */
    public const MAX_ARTICLES = 60;

    /** Articles on each "Show older articles" page. */
    public const PAGE = 30;

    public function index(Request $request, Scores $scores): Response
    {
        $locale = app()->getLocale();
        ['articles' => $articles, 'more' => $more] = $this->page(null, null, self::MAX_ARTICLES);

        return Inertia::render('news/index', [
            'stats' => OfferBoard::heroStats(),
            'articles' => array_map(fn (NewsArticle $a) => self::card($a, $locale), $articles),
            // Where "Show older articles" goes on ("<published unix time>.<id>" of the last article sent), null when
            // every published article is on the page.
            'more' => $more,
            'scores' => $scores->board(),
            'options' => ['categories' => Codes::list('news_categories')],
        ]);
    }

    /**
     * "Show older articles" (JSON): the next published articles strictly older than the cursor `before` ("<published
     * unix time>.<id>", as Community's older posts), in one section or all, newest first. A crafted cursor or an unknown
     * section is a 422.
     */
    public function older(Request $request): JsonResponse
    {
        $data = $request->validate([
            'before' => ['required', 'string', 'regex:/^\d{1,11}\.\d{1,18}$/'],
            'category' => ['nullable', 'string', Codes::rule('news_categories')],
        ]);
        [$at, $id] = explode('.', $data['before']);
        $locale = app()->getLocale();
        ['articles' => $articles, 'more' => $more] = $this->page([(int) $at, (int) $id], $data['category'] ?? null, self::PAGE);

        return response()->json(['items' => array_map(fn (NewsArticle $a) => self::card($a, $locale), $articles), 'more' => $more]);
    }

    /** One article. Drafts and hidden articles: 404, except for admins (preview, marked as not published). */
    public function show(Request $request, NewsArticle $article): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        abort_unless($article->isPublished() || ($user?->isAdmin() && ! $user->isSuspended()), 404);

        $locale = app()->getLocale();
        $text = $article->localized($locale);
        $more = NewsArticle::published()->whereKeyNot($article->id)->orderByDesc('published_at')->orderByDesc('id')->limit(5)->get();

        return Inertia::render('news/show', [
            'article' => [
                ...$this->card($article, $locale),
                'body' => $text['body'],
                'source_name' => $article->source_name,
                'source_url' => $article->source_url,
                'published' => $article->isPublished(),
            ],
            'more' => $more->map(fn (NewsArticle $a) => $this->card($a, $locale))->values(),
        ]);
    }

    /**
     * Published articles newest first (publication time, then id), strictly older than $before when given, in one
     * section or all: at most $size, and the cursor of the last one while older ones are left.
     *
     * @param  array{0: int, 1: int}|null  $before
     * @return array{articles: list<NewsArticle>, more: string|null}
     */
    private function page(?array $before, ?string $category, int $size): array
    {
        $rows = NewsArticle::published()
            ->when($category, fn (Builder $q) => $q->where('category', $category))
            ->when($before, fn (Builder $q) => $q->where(function (Builder $w) use ($before) {
                $at = Carbon::createFromTimestamp($before[0], config('app.timezone'));
                $w->where('published_at', '<', $at)->orWhere(fn (Builder $same) => $same->where('published_at', $at)->where('id', '<', $before[1]));
            }))
            ->orderByDesc('published_at')->orderByDesc('id')->limit($size + 1)->get();
        $articles = $rows->take($size)->values()->all();
        $last = $articles === [] ? null : $articles[count($articles) - 1];

        return ['articles' => $articles, 'more' => $rows->count() > $size && $last ? $last->published_at->getTimestamp().'.'.$last->id : null];
    }

    /** @return array<string, mixed> */
    public static function card(NewsArticle $a, string $locale): array
    {
        $text = $a->localized($locale);

        return [
            'id' => $a->id,
            'category' => $a->category,
            'title' => $text['title'],
            'summary' => $text['summary'],
            // Language of the texts when not the reader's (no automatic translation): "In English".
            'language' => $text['language'],
            'published_at' => $a->published_at?->toIso8601String(),
            'example' => $a->is_example,
        ];
    }
}
