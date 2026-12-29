<?php

namespace App\Models;

use App\Exceptions\ScholarshipRefused;
use App\Models\Concerns\HeldForMoneyReport;
use App\Models\Concerns\ValidatesCodes;
use App\Services\ScamSignals;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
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
 *
 * Moderation (decisions.md 2026-12-29): status published | hidden (pending review) | removed (by the Contactfoot team),
 * apart from the club's own close. Anyone signed in reports a listed scholarship; an "asks for money" report hides a
 * club's scholarship at once (Report::created, hideBySystem()), as offers and trial days. The team decides on
 * Administration › Reports (AdminReports): putBack() (the listing rules again), remove(), and Undo through restoreBy().
 * Only listed while published. NEVER mass-update scholarships.status: one by one through these methods (audit_log).
 *
 * Follow-ups (decisions.md 2026-12-29): is_womens marks a women's football scholarship (the club in its form, the
 * Contactfoot team on its own rows through markWomensByTeam()); the trackers get a bell a week before the deadline
 * (BELL_DAYS, App\Services\ScholarshipReminders, scholarships:remind).
 */
class Scholarship extends Model
{
    // Messages about a club's scholarship (decisions.md 2026-12-29): the club doesn't write in them while it is held for
    // an "asks for money" report (B117 / B119 rule, Conversation::contextHeldForMoney).
    use HeldForMoneyReport, ValidatesCodes;

    public const MAX_INSTITUTION = 120;

    public const MAX_DESCRIPTION = 500;

    public const MAX_HOW_TO_APPLY = 300;

    public const MIN_AGE = 14;

    public const MAX_AGE = 30;

    /** Open scholarships one club lists at the same time. */
    public const MAX_OPEN_PER_CLUB = 20;

    /** The tracker says "Deadline in N days" from this many days before the deadline. */
    public const REMIND_DAYS = 14;

    /**
     * The bell reminder (scholarships:remind, decisions.md 2026-12-29) goes once the deadline is this many days away or
     * fewer: one week to finish the application, inside the page's two-week reminder window.
     */
    public const BELL_DAYS = 7;

    /** Each level is one country's university sport: a club's scholarship takes its country from its level. */
    public const LEVEL_COUNTRIES = ['ncaa_d1' => 'US', 'ncaa_d2' => 'US', 'naia' => 'US', 'njcaa' => 'US', 'u_sports' => 'CA'];

    /** ScamSignals flags that refuse a club's texts (as for trial days): payment, "guaranteed" visa or contract. */
    public const BLOCKED_FLAGS = ['asks_for_money' => 'asks_for_money', 'guaranteed_visa' => 'guarantee', 'guaranteed_contract' => 'guarantee'];

    /** The free texts a club types, checked by textBlockReason(). */
    public const TEXTS = ['institution', 'description', 'how_to_apply'];

    protected $fillable = [
        'club_id', 'institution', 'country', 'level', 'funding', 'deadline', 'age_min', 'age_max', 'is_demo',
        'description', 'how_to_apply', 'free_declared', 'is_womens',
    ];

    protected $attributes = ['free_declared' => false, 'is_womens' => false, 'status' => 'published'];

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
            'is_womens' => 'boolean',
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
            // An open club row being listed (posted, reopened, put back by the team, new deadline or texts): every listing
            // rule; a closed, hidden or removed row: its texts only (checked again when it is listed again).
            if ($s->closed_at === null && $s->status === 'published'
                && $s->isDirty(['closed_at', 'club_id', 'deadline', 'free_declared', 'status', ...self::TEXTS])) {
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

    /** Reports about this scholarship (Report button on /scholarships). */
    public function reports(): MorphMany
    {
        return $this->morphMany(Report::class, 'reportable');
    }

    // ---- Rules -----------------------------------------------------------

    /**
     * Published (not hidden or removed by the team), deadline today or later, not closed and, when a club posted it, the
     * club is verified (re-checked at read time). Same rule as scopePubliclyVisible().
     */
    public function isOpen(): bool
    {
        return $this->status === 'published' && $this->deadline !== null && $this->deadline->gte(today()) && $this->closed_at === null
            && ($this->club_id === null
                || ($this->free_declared && Club::whereKey($this->club_id)->where('verification_status', 'verified')->exists()));
    }

    /** Use for EVERY list shown to players or guests. */
    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query->where('scholarships.status', 'published')
            ->whereDate('deadline', '>=', today())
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

    /**
     * For the club's own list: removed (by Contactfoot), hidden (while Contactfoot checks a report), closed, expired
     * (deadline passed), unlisted (club not verified) or open (listed).
     */
    public function clubState(): string
    {
        return match (true) {
            $this->status === 'removed' => 'removed',
            $this->status === 'hidden' => 'hidden',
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
        $this->requireNotModerated();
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
        $this->requireNotModerated();
        self::requireRoomFor($this->club_id, $this->id);
        $this->forceFill(['closed_at' => null])->save(); // the saving hook checks the listing rules
        AuditLog::record($member, 'scholarship.reopened', $this, ['by' => 'club']);
    }

    // ---- Women's football mark (decisions.md 2026-12-29) -------------------

    /**
     * The Contactfoot team marks one of its own scholarships (club_id null) as women's football, or takes the mark off
     * (audit_log "scholarship.womens_marked"). A club's scholarship is marked by the club itself (post / editByClub).
     * Nothing is written when the mark doesn't change.
     *
     * @throws ScholarshipRefused not_team_row for a club's scholarship
     */
    public function markWomensByTeam(User $admin, bool $womens): void
    {
        self::requireAdmin($admin);
        if ($this->club_id !== null) {
            throw new ScholarshipRefused('not_team_row');
        }
        if ($this->is_womens === $womens) {
            return;
        }
        $this->forceFill(['is_womens' => $womens])->save();
        AuditLog::record($admin, 'scholarship.womens_marked', $this, ['is_womens' => $womens]);
    }

    // ---- Moderation (Administration › Reports, decisions.md 2026-12-29) ---

    /** Admin hides the scholarship pending review (Undo of a decision). */
    public function hide(User $admin, ?string $reason = null): void
    {
        self::requireAdmin($admin);
        $this->requireRoomBack();
        $this->forceFill(['status' => 'hidden'])->save();
        AuditLog::record($admin, 'scholarship.hidden', $this, array_filter(['reason' => $reason]));
    }

    /** Automatic hide by the system (a club's scholarship reported for asking money); the audit row has no actor. */
    public function hideBySystem(string $reason): void
    {
        $this->forceFill(['status' => 'hidden'])->save();
        AuditLog::record(null, 'scholarship.hidden', $this, ['reason' => $reason, 'by' => 'system']);
    }

    /**
     * The Contactfoot team removes the scholarship: it leaves the list for good, players who track it see "No longer
     * available", the club can't change or reopen it (its staff get a bell with the reason, AdminReports).
     */
    public function remove(User $admin, ?string $reason = null): void
    {
        self::requireAdmin($admin);
        $this->forceFill(['status' => 'removed'])->save();
        AuditLog::record($admin, 'scholarship.removed', $this, array_filter(['reason' => $reason]));
    }

    /**
     * An admin checked the hidden (or removed) scholarship and puts it back: a club's row is listed again only through
     * the listing rules (verified club, no money declared, deadline ahead, texts; ScholarshipRefused otherwise). A row the
     * club closed stays closed.
     *
     * @throws ScholarshipRefused not_hidden, too_many_open (B273), or listBlockReason()'s codes
     */
    public function putBack(User $admin): void
    {
        self::requireAdmin($admin);
        if (! in_array($this->status, ['hidden', 'removed'], true)) {
            throw new ScholarshipRefused('not_hidden');
        }
        $this->requireRoomBack();
        $from = $this->status;
        $this->forceFill(['status' => 'published'])->save(); // the saving hook checks the listing rules
        AuditLog::record($admin, 'scholarship.put_back', $this, ['from' => $from]);
    }

    /**
     * Undo of a team decision (Administration › Reports): back to the status it had before the decision, hidden / removed
     * through hide() / remove() with the reason it had then, published through putBack() (the listing rules again).
     *
     * @throws ScholarshipRefused when the listing rules refuse it now (back to published)
     */
    public function restoreBy(User $admin, string $status, ?string $reason = null): void
    {
        self::requireAdmin($admin);
        match ($status) {
            'hidden' => $this->hide($admin, $reason),
            'removed' => $this->remove($admin, $reason),
            default => $this->putBack($admin),
        };
    }

    /** Moderation: an admin account that is not suspended (B151). */
    private static function requireAdmin(User $user): void
    {
        if (! $user->isActiveAdmin()) {
            throw new AuthorizationException('Only admins moderate scholarships.');
        }
    }

    /** @throws ScholarshipRefused under_review (hidden while checked) or removed (by Contactfoot): the club can't change it */
    private function requireNotModerated(): void
    {
        if ($this->status !== 'published') {
            throw new ScholarshipRefused($this->status === 'removed' ? 'removed' : 'under_review');
        }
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
            'is_womens' => (bool) ($data['is_womens'] ?? false),
        ]);
    }

    /**
     * B273: a removed club row freed its place; coming back (put back, or hidden again by an Undo) while not closed, it
     * needs one of the MAX_OPEN_PER_CLUB places again. A closed row (or one past its deadline) takes no place.
     *
     * @throws ScholarshipRefused too_many_open
     */
    private function requireRoomBack(): void
    {
        if ($this->status === 'removed' && $this->club_id !== null && $this->closed_at === null && $this->deadline?->gte(today())) {
            self::requireRoomFor($this->club_id, $this->id);
        }
    }

    /** @throws ScholarshipRefused when the club already lists MAX_OPEN_PER_CLUB scholarships */
    private static function requireRoomFor(int $clubId, ?int $except = null): void
    {
        // A scholarship removed by the team no longer takes a place; one hidden while checked still does.
        $open = self::where('club_id', $clubId)->notClosed()->where('status', '!=', 'removed')->when($except, fn (Builder $q) => $q->whereKeyNot($except))->count();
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
