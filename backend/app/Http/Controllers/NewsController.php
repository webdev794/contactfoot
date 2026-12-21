<?php

namespace App\Http\Controllers;

use App\Models\NewsArticle;
use App\Models\User;
use App\Services\Codes;
use App\Services\OfferBoard;
use App\Services\Scores\Scores;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Football › News and scores (football_newsandscores.png): public, read only (Q13: news is open to everyone).
 * Articles are written by Contactfoot admins only (App\Models\NewsArticle: plain text, no images, optional source link,
 * no AI); the Scores panel comes from App\Services\Scores (admins' scores until a data provider is chosen). Nobody but
 * an admin acts here, so there is no form, report button or rate limit on this page.
 */
class NewsController extends Controller
{
    /** Newest articles sent to the page (category tabs filter in the browser). */
    public const MAX_ARTICLES = 60;

    public function index(Request $request, Scores $scores): Response
    {
        $locale = app()->getLocale();
        $articles = NewsArticle::published()->orderByDesc('published_at')->orderByDesc('id')->limit(self::MAX_ARTICLES)->get();

        return Inertia::render('news/index', [
            'stats' => OfferBoard::heroStats(),
            'articles' => $articles->map(fn (NewsArticle $a) => $this->card($a, $locale))->values(),
            'scores' => $scores->board(),
            'options' => ['categories' => Codes::list('news_categories')],
        ]);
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
