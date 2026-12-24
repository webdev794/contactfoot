<?php

namespace App\Models;

use App\Models\Concerns\ValidatesCodes;
use App\Services\Codes;
use App\Services\ScamSignals;
use App\Services\TypedText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

/**
 * One entry of a coach's coaching career (My space › My career for coach accounts, decisions.md 2026-12-24): the club or
 * team, the coach's role there (a coach speciality: head coach, assistant coach…), the team (men's, women's or a youth
 * team with its age group), its country and level, the years (from, to, or still held: is_current) and optional short
 * achievements. Declared by the coach: verification_level stays "declared" (nobody can mark a coach entry checked yet:
 * Administration part 3), and any change to what the coach declared makes it "declared" again.
 *
 * Shown to others only on Network › Coaches, with the coach's passport when the coach chose to show it there (never an
 * under-18: CoachProfile::inDirectory), with "declared" wording only (publicData()).
 *
 * Every save, whatever the path (page, demo seed, a later admin screen), cleans the two typed texts (TypedText::clean:
 * no invisible or direction-control characters, one line) and refuses them when the rule-based checker reads a request
 * for money, a "guaranteed" contract or visa, or an outside contact (ScamSignals, the rule of trial days and scholarships).
 * Errors are translation keys (coach_career.errors.*, scripts/i18n/specs/73-coach-career.json).
 */
class CoachCareerEntry extends Model
{
    use ValidatesCodes;

    public const MAX_CLUB = 120;

    public const MAX_ACHIEVEMENTS = 200;

    /** What the coach declares: changing any of it makes a checked entry "declared" again. */
    public const DECLARED_FIELDS = [
        'start_year', 'end_year', 'is_current', 'club_name', 'role', 'team_category', 'age_group', 'country', 'level',
        'achievements',
    ];

    /** ScamSignals flags that refuse a text (as on trial days and scholarships): payment, "guaranteed" visa or contract. */
    public const BLOCKED_FLAGS = ['asks_for_money' => 'asks_for_money', 'guaranteed_visa' => 'guarantee', 'guaranteed_contract' => 'guarantee'];

    protected $fillable = [
        'start_year', 'end_year', 'is_current', 'club_name', 'role', 'team_category', 'age_group', 'country', 'level',
        'achievements',
    ];

    protected $attributes = ['is_current' => false, 'verification_level' => 'declared'];

    protected array $codeFields = [
        'role' => 'positions',
        'team_category' => 'coach_team_categories',
        'age_group' => 'youth_age_groups',
        'country' => 'countries',
        'level' => 'offer_levels',
        'verification_level' => 'verification_levels',
    ];

    protected function casts(): array
    {
        return [
            'start_year' => 'integer',
            'end_year' => 'integer',
            'is_current' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (CoachCareerEntry $entry) {
            if (! in_array($entry->role, Codes::positionsFor('coach'), true)) {
                throw ValidationException::withMessages(['role' => 'career.errors.invalid_choice']);
            }
            // Only a youth team has an age group, and it needs one.
            if ($entry->team_category !== 'youth') {
                $entry->age_group = null;
            } elseif ($entry->age_group === null) {
                throw ValidationException::withMessages(['age_group' => 'coach_career.errors.age_group']);
            }
            // A role still held has no end year; an end year equal to the start is a single year.
            if ($entry->is_current || $entry->end_year === $entry->start_year) {
                $entry->end_year = null;
            }
            if ($entry->end_year !== null && $entry->end_year < $entry->start_year) {
                throw ValidationException::withMessages(['end_year' => 'career.errors.end_before_start']);
            }

            $entry->club_name = TypedText::clean($entry->club_name);
            $achievements = TypedText::clean($entry->achievements);
            $entry->achievements = $achievements === '' ? null : $achievements; // "0" is a text, not "nothing"
            if (! preg_match('/[\p{L}\p{N}]/u', $entry->club_name)) {
                throw ValidationException::withMessages(['club_name' => 'career.errors.required']);
            }
            $errors = [];
            foreach (['club_name', 'achievements'] as $field) {
                if ($reason = self::textBlockReason($entry->{$field})) {
                    $errors[$field] = 'coach_career.errors.'.$reason;
                }
            }
            if ($errors) {
                throw ValidationException::withMessages($errors);
            }

            // What was checked is no longer what is shown: "declared" again.
            if ($entry->exists && $entry->isDirty(self::DECLARED_FIELDS)) {
                $entry->verification_level = 'declared';
            }
        });
    }

    public function coachProfile(): BelongsTo
    {
        return $this->belongsTo(CoachProfile::class);
    }

    /** Roles still held first (the latest started first), then the latest years, then the newest entry. */
    public function scopeInCareerOrder(Builder $query): Builder
    {
        return $query->orderByDesc('is_current')
            ->orderByRaw('COALESCE(end_year, start_year) DESC')
            ->orderByDesc('start_year')
            ->orderByDesc('id');
    }

    /**
     * The rule-based checker on a typed text (not AI, not a guarantee): asking for money (fees, payment), a
     * "guaranteed" contract or visa, or an outside contact (phone, email, link, app handle). Codes: asks_for_money,
     * guarantee, outside_contact; null when the text passes (or is empty).
     */
    public static function textBlockReason(?string $text): ?string
    {
        if ($text === null || trim($text) === '') {
            return null;
        }
        $check = ScamSignals::check($text);
        foreach (self::BLOCKED_FLAGS as $flag => $reason) {
            if (in_array($flag, $check['flags'], true)) {
                return $reason;
            }
        }

        return $check['outsideContact'] || in_array('private_contact', $check['flags'], true) ? 'outside_contact' : null;
    }

    /**
     * What Network › Coaches shows of an entry: everything the coach declared, never an id or a check level (the
     * directory only ever says "declared" of a coach's career).
     *
     * @return array<string, mixed>
     */
    public function publicData(): array
    {
        return [
            'start_year' => $this->start_year,
            'end_year' => $this->end_year,
            'is_current' => (bool) $this->is_current,
            'club_name' => $this->club_name,
            'role' => $this->role,
            'team_category' => $this->team_category,
            'age_group' => $this->age_group,
            'country' => $this->country,
            'level' => $this->level,
            'achievements' => $this->achievements,
        ];
    }

    /**
     * The coach's own view (My career): the public data, the entry's id (edit / delete) and its check level.
     *
     * @return array<string, mixed>
     */
    public function ownerData(): array
    {
        return ['id' => $this->id, ...$this->publicData(), 'verification' => $this->verification_level ?? 'declared'];
    }
}
