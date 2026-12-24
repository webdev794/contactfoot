<?php

namespace App\Models;

use App\Http\Middleware\SetLocale;
use App\Models\Concerns\ValidatesCodes;
use App\Services\Codes;
use App\Services\TypedText;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Validator;

/**
 * Football › News and scores: an article written by a Contactfoot admin (no user or club posts: clubs announce in
 * Community, which has the scam checker and reports). Plain text only (React shows it as text), no images, an optional
 * link to the original source (http/https only). No AI: nothing is summarised or translated automatically; an admin
 * may add versions in other site languages (`translations`), otherwise readers see the original with its language.
 *
 * status changes ONLY through the methods below (they write audit_log); the admin screen is Administration › News
 * (part 2b, Admin\NewsController). Public lists use scopePublished().
 */
class NewsArticle extends Model
{
    use ValidatesCodes;

    public const MAX_TITLE = 200;

    public const MAX_SUMMARY = 400;

    public const MAX_BODY = 10000;

    protected $fillable = ['category', 'language', 'title', 'summary', 'body', 'translations', 'source_name', 'source_url'];

    protected array $codeFields = [
        'category' => 'news_categories',
        'status' => 'news_article_statuses',
    ];

    protected $attributes = ['status' => 'draft', 'is_example' => false];

    protected function casts(): array
    {
        return [
            'translations' => 'array',
            'is_example' => 'boolean',
            'published_at' => 'datetime',
        ];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    // ---- Admin actions (each writes audit_log) ----------------------------

    /** An admin writes an article: saved as a draft, or published at once. */
    public static function write(User $admin, array $data, bool $publish = false): self
    {
        self::requireAdmin($admin);
        $article = new self(self::validated($data));
        $article->created_by = $admin->id;
        $article->updated_by = $admin->id;
        // Set for a draft too (not left to the column default), so the audit row below says what was written.
        $article->status = $publish ? 'published' : 'draft';
        if ($publish) {
            $article->published_at = now();
        }
        $article->save();
        AuditLog::record($admin, 'news_article.created', $article, ['status' => $article->status]);

        return $article;
    }

    /**
     * An admin changes the texts, category or source (status and date stay). Missing keys keep their value (B111:
     * an edit without `translations` or `source_url` no longer erases them); give a key as null or '' to clear it.
     */
    public function edit(User $admin, array $data): void
    {
        self::requireAdmin($admin);
        $this->fill(self::validated([...$this->only($this->fillable), ...$data]));
        $this->updated_by = $admin->id;
        $changed = array_keys($this->getDirty());
        $this->save();
        AuditLog::record($admin, 'news_article.edited', $this, ['fields' => $changed]);
    }

    /** An admin publishes a draft or a hidden article (first publication date kept). */
    public function publish(User $admin): void
    {
        self::requireAdmin($admin);
        $this->forceFill(['status' => 'published', 'published_at' => $this->published_at ?? now(), 'updated_by' => $admin->id])->save();
        AuditLog::record($admin, 'news_article.published', $this);
    }

    /** An admin takes the article off the site (kept in the database for the audit). */
    public function hide(User $admin, ?string $reason = null): void
    {
        self::requireAdmin($admin);
        $this->forceFill(['status' => 'hidden', 'updated_by' => $admin->id])->save();
        AuditLog::record($admin, 'news_article.hidden', $this, array_filter(['reason' => $reason]));
    }

    private static function requireAdmin(User $user): void
    {
        if (! $user->isAdmin() || $user->isSuspended()) {
            throw new AuthorizationException('Only Contactfoot admins write news.');
        }
    }

    /**
     * Checks an admin's input (the rules of the admin form). Texts are trimmed; empty optional texts become null. Part 2b:
     * typed texts are cleaned first (TypedText): the title, summary and source on one line without invisible or
     * direction characters, the body without direction characters (line breaks kept); a version in another language
     * left empty is no version.
     *
     * @return array<string, mixed>
     */
    public static function validated(array $data): array
    {
        $data = self::cleanTyped($data);
        $locales = array_keys(SetLocale::LOCALES);
        $validated = Validator::make($data, [
            'category' => ['required', 'string', Codes::rule('news_categories')],
            'language' => ['required', 'string', 'in:'.implode(',', $locales)],
            'title' => ['required', 'string', 'max:'.self::MAX_TITLE],
            'summary' => ['nullable', 'string', 'max:'.self::MAX_SUMMARY],
            'body' => ['nullable', 'string', 'max:'.self::MAX_BODY],
            'translations' => ['nullable', 'array'],
            'translations.*' => ['array'],
            'translations.*.title' => ['required', 'string', 'max:'.self::MAX_TITLE],
            'translations.*.summary' => ['nullable', 'string', 'max:'.self::MAX_SUMMARY],
            'translations.*.body' => ['nullable', 'string', 'max:'.self::MAX_BODY],
            'source_name' => ['nullable', 'string', 'max:120'],
            'source_url' => ['nullable', 'string', 'max:500', 'url:http,https'],
        ])->after(function ($v) use ($data, $locales) {
            foreach (array_keys((array) ($data['translations'] ?? [])) as $locale) {
                if (! in_array($locale, $locales, true) || $locale === ($data['language'] ?? null)) {
                    $v->errors()->add('translations', "Invalid translation language [$locale].");
                }
            }
        })->validate();

        $clean = fn (?string $s) => ($s = trim((string) $s)) === '' ? null : str_replace("\r\n", "\n", $s);
        $translations = null;
        foreach ((array) ($validated['translations'] ?? []) as $locale => $t) {
            $translations[$locale] = ['title' => $clean($t['title']), 'summary' => $clean($t['summary'] ?? null), 'body' => $clean($t['body'] ?? null)];
        }

        return [
            'category' => $validated['category'],
            'language' => $validated['language'],
            'title' => $clean($validated['title']),
            'summary' => $clean($validated['summary'] ?? null),
            'body' => $clean($validated['body'] ?? null),
            'translations' => $translations,
            'source_name' => $clean($validated['source_name'] ?? null),
            'source_url' => $clean($validated['source_url'] ?? null),
        ];
    }

    /** @return array<string, mixed> the input with its typed texts cleaned (non-texts are left for the rules to refuse) */
    private static function cleanTyped(array $data): array
    {
        $line = fn (mixed $v) => is_string($v) ? TypedText::clean($v) : $v;
        $free = fn (mixed $v) => is_string($v) ? TypedText::withoutDirectionControls($v) : $v;
        foreach (['title', 'summary', 'source_name', 'source_url'] as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = $line($data[$field]);
            }
        }
        if (array_key_exists('body', $data)) {
            $data['body'] = $free($data['body']);
        }
        if (is_array($data['translations'] ?? null)) {
            foreach ($data['translations'] as $locale => $t) {
                if (! is_array($t)) {
                    continue;
                }
                $t = ['title' => $line($t['title'] ?? null), 'summary' => $line($t['summary'] ?? null), 'body' => $free($t['body'] ?? null)];
                if (collect($t)->every(fn (mixed $v) => $v === null || (is_string($v) && trim($v) === ''))) {
                    unset($data['translations'][$locale]);
                } else {
                    $data['translations'][$locale] = $t;
                }
            }
        }

        return $data;
    }

    // ---- Reading ----------------------------------------------------------

    /** Use for EVERY list or page shown to readers: published, publication date reached. */
    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', 'published')->whereNotNull('published_at')->where('published_at', '<=', now());
    }

    public function isPublished(): bool
    {
        return $this->status === 'published' && $this->published_at !== null && $this->published_at->lte(now());
    }

    /**
     * Texts in the reader's language when an admin wrote that version, else the original. `language` is the language
     * of the texts returned when it differs from the reader's (the page says "In English"), null otherwise.
     *
     * @return array{title: string, summary: string|null, body: string|null, language: string|null}
     */
    public function localized(string $locale): array
    {
        $t = $locale !== $this->language ? ($this->translations[$locale] ?? null) : null;
        if (is_array($t) && ($t['title'] ?? '') !== '') {
            return ['title' => $t['title'], 'summary' => $t['summary'] ?? null, 'body' => $t['body'] ?? null, 'language' => null];
        }

        return [
            'title' => $this->title, 'summary' => $this->summary, 'body' => $this->body,
            'language' => $locale === $this->language ? null : $this->language,
        ];
    }
}
