<?php

namespace App\Models;

use App\Exceptions\ScholarshipRefused;
use App\Models\Concerns\ValidatesCodes;
use App\Services\ScamSignals;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

/**
 * An open sports scholarship (My space › Scholarships, myspace_scholarship.png): a university or college in
 * the USA or Canada, its level (NCAA D1/D2, NAIA, NJCAA, U Sports), full or partial funding and a deadline.
 * Listed by Contactfoot (club_id null; today only the prototype's demo rows, is_demo) or posted by a verified
 * club/academy (decisions.md 2026-12-23: a short "About" text, how players apply, and the club's declaration that it
 * asks players for no money), shown only while that club is verified and the scholarship is neither closed by the
 * club (closed_at) nor past its deadline. Lists shown to anyone must use scopePubliclyVisible().
 *
 * Club rows follow the same safety rules as trial days: only a verified club lists, the club declares it asks for no
 * money, and its texts may not ask for money, promise a contract or visa, or give an outside contact (ScamSignals,
 * checked on every Eloquent save). Clubs change their rows only through post(), editByClub(), closeByClub() and
 * reopenByClub() (they write audit_log); rows are closed, never deleted, so the players' tracker lines keep their link.
 */
class Scholarship extends Model
{
    use ValidatesCodes;

    public const MAX_INSTITUTION = 120;

    public const MAX_DESCRIPTION = 500;

    public const MAX_HOW_TO_APPLY = 300;

    public const MIN_AGE = 14;

    public const MAX_AGE = 30;

    /** Open scholarships one club lists at the same time. */
    public const MAX_OPEN_PER_CLUB = 20;

    /** The tracker says "Deadline in N days" from this many days before the deadline. */
    public const REMIND_DAYS = 14;

    /** Each level is one country's university sport: a club's scholarship takes its country from its level. */
    public const LEVEL_COUNTRIES = ['ncaa_d1' => 'US', 'ncaa_d2' => 'US', 'naia' => 'US', 'njcaa' => 'US', 'u_sports' => 'CA'];

    /** ScamSignals flags that refuse a club's texts (as for trial days): payment, "guaranteed" visa or contract. */
    public const BLOCKED_FLAGS = ['asks_for_money' => 'asks_for_money', 'guaranteed_visa' => 'guarantee', 'guaranteed_contract' => 'guarantee'];

    /** The free texts a club types, checked by textBlockReason(). */
    public const TEXTS = ['institution', 'description', 'how_to_apply'];

    protected $fillable = [
        'club_id', 'institution', 'country', 'level', 'funding', 'deadline', 'age_min', 'age_max', 'is_demo',
        'description', 'how_to_apply', 'free_declared',
    ];

    protected $attributes = ['free_declared' => false];

    protected array $codeFields = [
        'country' => 'countries',
        'level' => 'scholarship_levels',
        'funding' => 'scholarship_funding',
    ];

    protected function casts(): array
    {
        return [
            'deadline' => 'date',
            'age_min' => 'integer',
            'age_max' => 'integer',
            'is_demo' => 'boolean',
            'free_declared' => 'boolean',
            'closed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Scholarship $s) {
            if ($s->age_min !== null && $s->age_max !== null && $s->age_min > $s->age_max) {
                throw ValidationException::withMessages(['age_max' => 'age_max must be at least age_min.']);
            }
            if ($s->club_id === null) {
                return; // listed by the Contactfoot team
            }
            // An open club row being listed (posted, reopened, new deadline or texts): every listing rule; a closed
            // row: its texts only (they are checked again when the club reopens it).
            if ($s->closed_at === null && $s->isDirty(['closed_at', 'club_id', 'deadline', 'free_declared', ...self::TEXTS])) {
                if ($reason = $s->listBlockReason()) {
                    throw new ScholarshipRefused($reason);
                }
            } elseif ($s->isDirty(self::TEXTS) && ($reason = self::textBlockReason($s->only(self::TEXTS)))) {
                throw new ScholarshipRefused($reason);
            }
        });
    }

    public function club(): BelongsTo
    {
        return $this->belongsTo(Club::class);
    }

    /** The players' private tracker lines that follow this scholarship (clubs only ever see how many). */
    public function trackers(): HasMany
    {
        return $this->hasMany(ScholarshipApplication::class);
    }

    // ---- Rules -----------------------------------------------------------

    /** Deadline today or later, not closed and, when a club posted it, the club is verified (re-checked at read time). */
    public function isOpen(): bool
    {
        return $this->deadline !== null && $this->deadline->gte(today()) && $this->closed_at === null
            && ($this->club_id === null
                || ($this->free_declared && Club::whereKey($this->club_id)->where('verification_status', 'verified')->exists()));
    }

    /** Use for EVERY list shown to players or guests. */
    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query->whereDate('deadline', '>=', today())
            ->whereNull('closed_at')
            ->where(fn (Builder $q) => $q->whereNull('club_id')
                ->orWhere(fn (Builder $c) => $c->where('free_declared', true)
                    ->whereHas('club', fn (Builder $v) => $v->where('verification_status', 'verified'))));
    }

    /** Not closed by the club and the deadline not passed (whether listed depends on the club's verification too). */
    public function scopeNotClosed(Builder $query): Builder
    {
        return $query->whereNull('closed_at')->whereDate('deadline', '>=', today());
    }

    /**
     * Why this club row cannot be listed, or null. Codes: club_not_verified, free_required, deadline_passed, then
     * textBlockReason()'s codes.
     */
    public function listBlockReason(): ?string
    {
        $club = Club::find($this->club_id); // fresh: verification may have just changed
        if (! $club?->isVerified()) {
            return 'club_not_verified';
        }
        if (! $this->free_declared) {
            return 'free_required';
        }
        if ($this->deadline === null || $this->deadline->lt(today())) {
            return 'deadline_passed';
        }

        return self::textBlockReason($this->only(self::TEXTS));
    }

    /**
     * The rule-based checker on a club's texts (not AI, not a guarantee; the same rule as trial days): asking for
     * money (fees, payment), a "guaranteed" contract or visa, or an outside contact (phone, email, link, app handle).
     * Codes: asks_for_money, guarantee, outside_contact.
     *
     * @param  array<array-key, string|null>  $texts
     */
    public static function textBlockReason(array $texts): ?string
    {
        foreach ($texts as $text) {
            if (blank($text)) {
                continue;
            }
            $check = ScamSignals::check((string) $text);
            foreach (self::BLOCKED_FLAGS as $flag => $reason) {
                if (in_array($flag, $check['flags'], true)) {
                    return $reason;
                }
            }
            if ($check['outsideContact'] || in_array('private_contact', $check['flags'], true)) {
                return 'outside_contact';
            }
        }

        return null;
    }

    /** For the club's own list: open (listed), unlisted (club not verified), expired (deadline passed) or closed. */
    public function clubState(): string
    {
        return match (true) {
            $this->closed_at !== null => 'closed',
            $this->deadline === null || $this->deadline->lt(today()) => 'expired',
            ! ($this->free_declared && $this->club?->isVerified()) => 'unlisted',
            default => 'open',
        };
    }

    // ---- Club actions ----------------------------------------------------

    /**
     * A member of a verified club or academy posts a scholarship (listed at once, audit_log "scholarship.posted").
     *
     * @param  array<string, mixed>  $data  club_id, free_declared and the fields of fillClub()
     *
     * @throws ScholarshipRefused
     */
    public static function post(User $member, array $data): self
    {
        $club = Club::find($data['club_id'] ?? null);
        if (! $club || $member->isSuspended() || ! $member->isClub() || ! $member->isMemberOf($club)) {
            throw new ScholarshipRefused('not_a_member');
        }
        if (! $club->isVerified()) {
            throw new ScholarshipRefused('club_not_verified');
        }
        self::requireRoomFor($club->id);
        $s = new self;
        $s->club_id = $club->id;
        $s->free_declared = (bool) ($data['free_declared'] ?? false);
        $s->fillClub($data);
        $s->save(); // the saving hook checks the listing rules
        AuditLog::record($member, 'scholarship.posted', $s, ['by' => 'club', 'free_declared' => $s->free_declared]);

        return $s;
    }

    /**
     * The club changes its scholarship (verified club; audit_log "scholarship.edited" with the names of the changed
     * fields). A closed scholarship stays closed; an expired one given a new deadline is listed again.
     *
     * @param  array<string, mixed>  $data  the fields of fillClub()
     *
     * @throws ScholarshipRefused
     */
    public function editByClub(User $member, array $data): void
    {
        $this->requireMember($member);
        if (! Club::whereKey($this->club_id)->where('verification_status', 'verified')->exists()) {
            throw new ScholarshipRefused('club_not_verified');
        }
        $wasCounted = $this->closed_at === null && $this->deadline !== null && $this->deadline->gte(today());
        $this->fillClub($data);
        if (! $this->isDirty()) {
            return;
        }
        if (! $wasCounted && $this->closed_at === null) {
            self::requireRoomFor($this->club_id, $this->id);
        }
        $fields = array_keys($this->getDirty());
        $this->save();
        AuditLog::record($member, 'scholarship.edited', $this, ['by' => 'club', 'fields' => $fields]);
    }

    /** The club closes its scholarship: it leaves the list; players who track it see "Closed by the club". */
    public function closeByClub(User $member): void
    {
        $this->requireMember($member);
        if ($this->closed_at !== null) {
            throw new ScholarshipRefused('already_closed');
        }
        $this->forceFill(['closed_at' => now()])->save();
        AuditLog::record($member, 'scholarship.closed', $this, ['by' => 'club']);
    }

    /** The club lists a closed scholarship again (every listing rule runs again: verified club, deadline, texts). */
    public function reopenByClub(User $member): void
    {
        $this->requireMember($member);
        if ($this->closed_at === null) {
            throw new ScholarshipRefused('not_closed');
        }
        self::requireRoomFor($this->club_id, $this->id);
        $this->forceFill(['closed_at' => null])->save(); // the saving hook checks the listing rules
        AuditLog::record($member, 'scholarship.reopened', $this, ['by' => 'club']);
    }

    /**
     * The fields a club fills in (already validated and cleaned): institution, level, funding, deadline, age_min,
     * age_max, description, how_to_apply. The country follows the level (USA or Canada).
     *
     * @param  array<string, mixed>  $data
     */
    private function fillClub(array $data): void
    {
        $this->fill([
            'institution' => $data['institution'],
            'level' => $data['level'],
            'country' => self::LEVEL_COUNTRIES[$data['level']] ?? null,
            'funding' => $data['funding'],
            'deadline' => $data['deadline'],
            'age_min' => $data['age_min'] ?? null,
            'age_max' => $data['age_max'] ?? null,
            'description' => $data['description'] ?? null,
            'how_to_apply' => $data['how_to_apply'] ?? null,
        ]);
    }

    /** @throws ScholarshipRefused when the club already lists MAX_OPEN_PER_CLUB scholarships */
    private static function requireRoomFor(int $clubId, ?int $except = null): void
    {
        $open = self::where('club_id', $clubId)->notClosed()->when($except, fn (Builder $q) => $q->whereKeyNot($except))->count();
        if ($open >= self::MAX_OPEN_PER_CLUB) {
            throw new ScholarshipRefused('too_many_open');
        }
    }

    /** @throws ScholarshipRefused */
    private function requireMember(User $member): void
    {
        if ($this->club_id === null || $member->isSuspended() || ! $member->isClub() || ! $member->isMemberOf($this->club_id)) {
            throw new ScholarshipRefused('not_a_member');
        }
    }
}
