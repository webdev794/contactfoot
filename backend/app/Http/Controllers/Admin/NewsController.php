<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Middleware\SetLocale;
use App\Models\NewsArticle;
use App\Services\AdminConsole;
use App\Services\Codes;
use App\Services\TypedText;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Administration › News (/admin/news; admin accounts only: routes/web.php): the editor of Football › News and scores
 * (part 2b, decisions.md 2026-12-24). The articles, newest first, filtered by section and status (draft, published,
 * hidden); write (saved as a draft or published at once), edit, publish and hide, only through NewsArticle::write / edit /
 * publish / hide (audit_log; typed texts cleaned there with TypedText). The fields are the ones /news shows: section, the
 * article's language, title, summary, plain-text body, an optional source (name and http(s) link) and versions in the
 * other site languages. A draft is previewed on /news/{id} (admins only). Each change sends the version of the article
 * the page showed: a change made meanwhile by another admin is never overwritten (admin.errors.changed). Errors are
 * translation keys (admin.news.errors.*).
 */
class NewsController extends Controller
{
    /** Articles listed at most (newest first; the page says when there are more). */
    public const MAX_LIST = 100;

    /** Longest source name and link (NewsArticle::validated). */
    public const MAX_SOURCE_NAME = 120;

    public const MAX_SOURCE_URL = 500;

    public function show(Request $request): Response
    {
        $category = self::code($request->query('category'), 'news_categories');
        $status = self::code($request->query('status'), 'news_article_statuses');
        $query = NewsArticle::query()
            ->when($category, fn ($q) => $q->where('category', $category))
            ->when($status, fn ($q) => $q->where('status', $status));

        return Inertia::render('admin/news', [
            ...AdminConsole::frame(),
            'articles' => (clone $query)->with('author:id,name')->orderByDesc('id')->limit(self::MAX_LIST)->get()
                ->map(fn (NewsArticle $a) => self::item($a))->values()->all(),
            'total' => $query->count(),
            'filters' => ['category' => $category, 'status' => $status],
            'options' => [
                'categories' => Codes::list('news_categories'),
                'statuses' => Codes::list('news_article_statuses'),
                'languages' => array_keys(SetLocale::LOCALES),
                'maxTitle' => NewsArticle::MAX_TITLE,
                'maxSummary' => NewsArticle::MAX_SUMMARY,
                'maxBody' => NewsArticle::MAX_BODY,
                'maxSourceName' => self::MAX_SOURCE_NAME,
                'maxSourceUrl' => self::MAX_SOURCE_URL,
                'maxList' => self::MAX_LIST,
            ],
        ]);
    }

    /** The article opened in the form, with all its texts (the list sends only what it shows). */
    public function article(NewsArticle $article): JsonResponse
    {
        return response()->json(self::full($article));
    }

    /** Writes an article: a draft, or published at once (publish = true). */
    public function store(Request $request): RedirectResponse
    {
        $data = $this->input($request);
        self::mapErrors(fn () => NewsArticle::write($request->user(), $data, $request->boolean('publish')));

        return back();
    }

    /** Saves the texts, section or source of the article the form showed (status and dates stay). */
    public function update(Request $request, NewsArticle $article): RedirectResponse
    {
        $data = $this->input($request);
        DB::transaction(function () use ($request, $article, $data) {
            $current = self::current($article, (string) $request->input('version'));
            self::mapErrors(fn () => $current->edit($request->user(), $data));
        });

        return back();
    }

    /** Publishes a draft or a hidden article (the first publication date stays). */
    public function publish(Request $request, NewsArticle $article): RedirectResponse
    {
        DB::transaction(function () use ($request, $article) {
            $current = self::current($article, (string) $request->input('version'));
            if ($current->status === 'published') {
                throw ValidationException::withMessages(['article' => 'admin.errors.changed']);
            }
            $current->publish($request->user());
        });

        return back();
    }

    /** Takes a published article off the site (kept, with its audit rows; it can be published again). */
    public function hide(Request $request, NewsArticle $article): RedirectResponse
    {
        DB::transaction(function () use ($request, $article) {
            $current = self::current($article, (string) $request->input('version'));
            if ($current->status !== 'published') {
                throw ValidationException::withMessages(['article' => 'admin.errors.changed']);
            }
            $current->hide($request->user());
        });

        return back();
    }

    /** The article read again, locked, if the page showed it as it is now (else admin.errors.changed). */
    private static function current(NewsArticle $article, string $shownVersion): NewsArticle
    {
        $current = NewsArticle::lockForUpdate()->find($article->id);
        if ($current === null || self::version($current) !== $shownVersion) {
            throw ValidationException::withMessages(['article' => 'admin.errors.changed']);
        }

        return $current;
    }

    /** Short hash of the article as the page shows it (texts, section, source, status, publication date). */
    private static function version(NewsArticle $a): string
    {
        return substr(sha1((string) json_encode([
            $a->only(['category', 'language', 'title', 'summary', 'body', 'translations', 'source_name', 'source_url', 'status']),
            $a->published_at?->getTimestamp(),
        ])), 0, 16);
    }

    /** The form's fields, as texts (the model cleans and checks them). @return array<string, mixed> */
    private function input(Request $request): array
    {
        $text = ['nullable', 'string', 'max:20000'];
        $data = $request->validate([
            'category' => $text,
            'language' => $text,
            'title' => $text,
            'summary' => $text,
            'body' => $text,
            'source_name' => $text,
            'source_url' => $text,
            'translations' => ['nullable', 'array'],
            'translations.*' => ['array'],
            'translations.*.title' => $text,
            'translations.*.summary' => $text,
            'translations.*.body' => $text,
            'publish' => ['sometimes', 'boolean'],
        ], [
            'category.*' => 'admin.news.errors.category',
            'language.*' => 'admin.news.errors.language',
            'title.*' => 'admin.news.errors.title',
            'summary.*' => 'admin.news.errors.summary',
            'body.*' => 'admin.news.errors.body',
            'source_name.*' => 'admin.news.errors.source_name',
            'source_url.*' => 'admin.news.errors.source_url',
            'translations.*' => 'admin.news.errors.translations',
            'translations.*.*' => 'admin.news.errors.translations',
            'publish.*' => 'admin.errors.invalid',
        ]);
        unset($data['publish']);

        return [
            ...array_fill_keys(['category', 'language', 'title', 'summary', 'body', 'source_name', 'source_url'], null),
            ...$data,
            'translations' => $data['translations'] ?? null,
        ];
    }

    /** Runs a model action; its validation errors become the form's translation keys, field by field. */
    private static function mapErrors(callable $action): void
    {
        try {
            $action();
        } catch (ValidationException $e) {
            $messages = [];
            foreach (array_keys($e->errors()) as $field) {
                $leaf = preg_match('/^translations\.[a-z]{2}\.(title|summary|body)$/', $field, $m) ? $m[1] : $field;
                $messages[$field] = in_array($leaf, ['category', 'language', 'title', 'summary', 'body', 'source_name', 'source_url'], true)
                    ? 'admin.news.errors.'.$leaf
                    : 'admin.news.errors.translations';
            }
            throw ValidationException::withMessages($messages);
        }
    }

    /** What the list shows of an article. @return array<string, mixed> */
    private static function item(NewsArticle $a): array
    {
        return [
            'id' => $a->id,
            'version' => self::version($a),
            'status' => $a->status,
            'category' => $a->category,
            'language' => $a->language,
            'title' => TypedText::clean($a->title),
            // The languages the team wrote a version in.
            'translations' => array_keys(array_filter((array) $a->translations, fn ($t) => is_array($t) && ($t['title'] ?? '') !== '')),
            'source_name' => TypedText::clean($a->source_name) ?: null,
            'is_example' => $a->is_example,
            'published_at' => $a->published_at?->toIso8601String(),
            'updated_at' => $a->updated_at?->toIso8601String(),
            'author' => TypedText::clean($a->author?->name) ?: null,
        ];
    }

    /** Everything the form edits. @return array<string, mixed> */
    private static function full(NewsArticle $a): array
    {
        return [
            'id' => $a->id,
            'version' => self::version($a),
            'status' => $a->status,
            'category' => $a->category,
            'language' => $a->language,
            'title' => (string) $a->title,
            'summary' => (string) $a->summary,
            'body' => (string) $a->body,
            'source_name' => (string) $a->source_name,
            'source_url' => (string) $a->source_url,
            'translations' => (object) collect((array) $a->translations)
                ->filter(fn ($t) => is_array($t))
                ->map(fn (array $t) => ['title' => (string) ($t['title'] ?? ''), 'summary' => (string) ($t['summary'] ?? ''), 'body' => (string) ($t['body'] ?? '')])
                ->all(),
            'is_example' => $a->is_example,
        ];
    }

    /** A code of the list given in the query (a filter), else null. */
    private static function code(mixed $value, string $list): ?string
    {
        return is_string($value) && in_array($value, Codes::list($list), true) ? $value : null;
    }
}
