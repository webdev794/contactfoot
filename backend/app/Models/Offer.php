<?php

namespace App\Models;

use App\Exceptions\OfferNotPublishable;
use App\Models\Concerns\HeldForMoneyReport;
use App\Models\Concerns\ValidatesCodes;
use App\Notifications\OfferRemovedNotice;
use App\Services\Codes;
use Database\Factories\OfferFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Trial, pro contract, academy place or coaching job posted by a club.
 * status: draft | published | closed (by the club) | hidden (pending review) | removed.
 * Rule: cannot become "published" unless the club is verified, free_trial_declared is true and a
 * deadline is set (checked on every Eloquent save). Offer checker follow-ups (2026-12-29): a club (publishByClub) or the
 * team (putBack) can't put an offer online while its texts (city, league, requirement, description) ask for money, promise
 * a "guaranteed" contract or visa, or give an outside contact (textBlockReason(), the trial days' rule), and a published
 * offer's texts are checked again on every save. publish() itself doesn't read them (the demo's reported offer).
 *
 * NEVER mass-update offers.status (or code columns) with Offer::query()->update() or DB::table():
 * builder updates skip model events, so the rules above would not run. Change offers one by one
 * through the model (publish(), publishByClub(), closeByClub(), hide(), remove(), putBack()). As a second line of defence every public listing
 * must use scopePubliclyVisible(), which re-checks the rules at read time.
 */
class Offer extends Model
{
    /** @use HasFactory<OfferFactory> */
    use HasFactory, HeldForMoneyReport, ValidatesCodes;

    public const NEW_DAYS = 7;

    /** The texts players read that the rule-based checker reads before an offer goes or stays online. */
    public const CHECKED_TEXTS = ['city', 'league', 'requirement', 'description'];

    protected $fillable = [
        'club_id', 'created_by', 'role', 'position', 'type', 'country', 'city', 'level', 'league',
        'age_min', 'age_max', 'requirement', 'description', 'deadline', 'free_trial_declared', 'is_womens',
    ];

    protected $appends = ['is_new', 'continent'];

    protected array $codeFields = [
        'role' => 'roles',
        'position' => 'positions',
        'type' => 'offer_types',
        'country' => 'countries',
        'level' => 'offer_levels',
        'status' => 'offer_statuses',
    ];

    protected $attributes = ['status' => 'draft', 'free_trial_declared' => false, 'is_womens' => false];

    protected function casts(): array
    {
        return [
            'deadline' => 'date',
            'published_at' => 'datetime',
            'free_trial_declared' => 'boolean',
            'is_womens' => 'boolean',
            'age_min' => 'integer',
            'age_max' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Offer $offer) {
            if (! in_array($offer->role, ['player', 'coach'], true)) {
                throw ValidationException::withMessages(['role' => 'An offer is for a player or a coach.']);
            }
            // Role, type and position must fit together (B5).
            $coachPositions = Codes::positionsFor('coach');
            if ($offer->role === 'coach' && $offer->type !== 'coaching_job') {
                throw ValidationException::withMessages(['type' => 'A coach offer must be a coaching_job.']);
            }
            if ($offer->type === 'coaching_job' && $offer->role !== 'coach') {
                throw ValidationException::withMessages(['role' => 'A coaching_job is for coaches.']);
            }
            if ($offer->position !== null) {
                $allowed = $offer->role === 'coach' ? $coachPositions : Codes::positionsFor('player');
                if (! in_array($offer->position, $allowed, true)) {
                    throw ValidationException::withMessages(['position' => "Position {$offer->position} does not fit a {$offer->role} offer."]);
                }
            }
            if ($offer->age_min !== null && $offer->age_max !== null && $offer->age_min > $offer->age_max) {
                throw ValidationException::withMessages(['age_max' => 'age_max must be at least age_min.']);
            }
            if ($offer->status === 'published' && $offer->isDirty(['status', 'free_trial_declared', 'deadline', 'club_id'])) {
                if ($reason = $offer->publishBlockReason()) {
                    throw new OfferNotPublishable($reason);
                }
                $offer->published_at ??= now();
            } elseif ($offer->status === 'published' && $offer->isDirty(self::CHECKED_TEXTS)
                && ($reason = self::textBlockReason($offer->only(self::CHECKED_TEXTS)))) {
                // An edit of a published offer: its texts are read again (the other rules were checked when it went online).
                throw new OfferNotPublishable($reason);
            }
        });
    }

    // ---- Relations -------------------------------------------------------

    public function club(): BelongsTo
    {
        return $this->belongsTo(Club::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function applications(): HasMany
    {
        return $this->hasMany(Application::class);
    }

    public function savedBy(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'saved_offers')->withTimestamps();
    }

    public function reports(): MorphMany
    {
        return $this->morphMany(Report::class, 'reportable');
    }

    // ---- Attributes ------------------------------------------------------

    protected function isNew(): Attribute
    {
        return Attribute::get(fn () => $this->published_at !== null && $this->published_at->gt(now()->subDays(self::NEW_DAYS)));
    }

    protected function continent(): Attribute
    {
        return Attribute::get(fn () => Codes::continentOf($this->country));
    }

    // ---- Publishing ------------------------------------------------------

    /** Reason code why this offer cannot be published, or null: club_not_verified, free_trial_not_declared, deadline_missing, deadline_passed. */
    public function publishBlockReason(): ?string
    {
        $club = Club::find($this->club_id); // fresh: verification may have just changed
        if (! $club?->isVerified()) {
            return 'club_not_verified';
        }
        if (! $this->free_trial_declared) {
            return 'free_trial_not_declared';
        }
        if ($this->deadline === null) {
            return 'deadline_missing';
        }
        // An offer closes at the END of its deadline day: a deadline of today is still allowed,
        // yesterday is refused (same rule in isOpen() and scopePubliclyVisible()).
        if ($this->deadline->lt(today())) {
            return 'deadline_passed';
        }

        return null;
    }

    /**
     * Offer checker follow-ups (2026-12-29): the rule-based checker (ScamSignals, not AI) on the offer's texts, with the
     * trial days' rule (TrialDay::textBlockReason): asking for money, a "guaranteed" contract or visa, an outside contact
     * (players apply and write through Contactfoot). Codes: asks_for_money, guarantee, outside_contact. Urgency and identity
     * papers stay warnings in the club's form only.
     *
     * @param  array<array-key, string|null>  $texts
     */
    public static function textBlockReason(array $texts): ?string
    {
        return TrialDay::textBlockReason(array_values($texts));
    }

    public function canBePublished(): bool
    {
        return $this->publishBlockReason() === null;
    }

    /** @throws OfferNotPublishable */
    public function publish(): void
    {
        $this->status = 'published';
        $this->save();
    }

    // ---- Club actions (My posted offers, ClubOffersController) -------------
    // A member of the offer's club publishes, closes, reopens and deletes drafts only through these methods:
    // they re-check membership and the publishing rules, and leave a row in audit_log (actor = the member).

    /**
     * Why a member of the club may not publish (or reopen) this offer now, or null. Codes: removed,
     * under_review (hidden by Contactfoot), already_published, then publishBlockReason()'s codes, then textBlockReason()'s codes
     * (offer checker follow-ups 2026-12-29), then description_required. An offer
     * hidden only because its club lost its verification (Q11) may be republished once the club is verified again.
     */
    public function clubPublishBlockReason(): ?string
    {
        return match (true) {
            $this->status === 'removed' => 'removed',
            $this->status === 'hidden' && ! $this->isHiddenForClubVerification() => 'under_review',
            $this->status === 'published' => 'already_published',
            // The club's form asks for a description to publish; a draft saved without one, or an offer
            // edited while closed, must not go online through Publish/Reopen either (B56).
            default => $this->publishBlockReason() ?? self::textBlockReason($this->only(self::CHECKED_TEXTS))
                ?? (blank($this->description) ? 'description_required' : null),
        };
    }

    /**
     * Publishes a draft, or reopens a closed offer (or one hidden while the club was not verified).
     *
     * @throws OfferNotPublishable
     */
    public function publishByClub(User $member): void
    {
        self::requireMember($member, $this);
        if ($reason = $this->clubPublishBlockReason()) {
            throw new OfferNotPublishable($reason);
        }
        $from = $this->status;
        $this->publish();
        AuditLog::record($member, $from === 'draft' ? 'offer.published' : 'offer.reopened', $this, ['by' => 'club']);
    }

    /** The club stops taking applications (applications already sent stay). Only a published offer closes. */
    public function closeByClub(User $member): void
    {
        self::requireMember($member, $this);
        if ($this->status !== 'published') {
            throw new OfferNotPublishable('not_published');
        }
        $this->forceFill(['status' => 'closed'])->save();
        AuditLog::record($member, 'offer.closed', $this, ['by' => 'club']);
    }

    /** Deletes a draft (never published, so no application points to it). Other offers are closed instead. */
    public function deleteDraftByClub(User $member): void
    {
        self::requireMember($member, $this);
        if ($this->status !== 'draft' || $this->applications()->exists()) {
            throw new OfferNotPublishable('not_a_draft');
        }
        $this->delete();
    }

    /** Hidden by the system when the club lost its verification (Q11), not by a moderator. */
    public function isHiddenForClubVerification(): bool
    {
        if ($this->status !== 'hidden') {
            return false;
        }
        $last = AuditLog::where('action', 'offer.hidden')
            ->where('target_type', $this->getMorphClass())->where('target_id', $this->id)
            ->latest('created_at')->latest('id')->first();

        return ($last?->meta['reason'] ?? null) === 'club_not_verified';
    }

    private static function requireMember(User $user, Offer $offer): void
    {
        if ($user->isSuspended() || ! $user->isMemberOf($offer->club_id)) {
            throw new AuthorizationException('Only the club\'s members manage its offers.');
        }
    }

    /** Admin hides the offer pending review. */
    public function hide(User $admin, ?string $reason = null): void
    {
        self::requireAdmin($admin);
        $this->forceFill(['status' => 'hidden'])->save();
        AuditLog::record($admin, 'offer.hidden', $this, array_filter(['reason' => $reason]));
    }

    /** Automatic hide by the system (e.g. reported for asking money); audit row has no actor. */
    public function hideBySystem(string $reason): void
    {
        $this->forceFill(['status' => 'hidden'])->save();
        AuditLog::record(null, 'offer.hidden', $this, ['reason' => $reason, 'by' => 'system']);
    }

    /**
     * The Contactfoot team removes the offer (Administration › Reports). Part 2b: every player who applied, and their
     * consented guardians, get a bell that Contactfoot removed it, without the reason (OfferRemovedNotice).
     */
    public function remove(User $admin, ?string $reason = null): void
    {
        self::requireAdmin($admin);
        $from = $this->status;
        $this->forceFill(['status' => 'removed'])->save();
        AuditLog::record($admin, 'offer.removed', $this, array_filter(['reason' => $reason]));
        if ($from !== 'removed') {
            $this->notifyApplicants('removed');
        }
    }

    /**
     * An admin checked the hidden (or removed) offer and puts it back on the board; the publishing rules are checked
     * again. "Asks for money" reports made before no longer hold its club's messages (B119, isHeldForMoneyReport()).
     * A removed offer back on the board: the players told it was removed (and their guardians) get a bell (B240).
     *
     * Its texts are read too (offer checker follow-ups 2026-12-29): an offer that asks for money stays off the board.
     *
     * @throws OfferNotPublishable not_hidden, textBlockReason()'s codes, or publishBlockReason()'s codes
     */
    public function putBack(User $admin): void
    {
        self::requireAdmin($admin);
        if (! in_array($this->status, ['hidden', 'removed'], true)) {
            throw new OfferNotPublishable('not_hidden');
        }
        if ($reason = self::textBlockReason($this->only(self::CHECKED_TEXTS))) {
            throw new OfferNotPublishable($reason);
        }
        $from = $this->status;
        $this->publish();
        AuditLog::record($admin, 'offer.put_back', $this, ['from' => $from]);
        if ($from === 'removed') {
            $this->notifyApplicants('back');
        }
    }

    /**
     * Undo of a team decision (Administration › Reports, B240): the offer goes back to the status it had before the
     * decision. hidden / removed: through hide() / remove() with the reason it had then ($reason: asks_for_money keeps its
     * club's messages held, B119; club_not_verified, isHiddenForClubVerification()); published: through putBack() (the
     * publishing rules again); closed / draft: as the club left it, nothing else changes. The caller tells the club's staff.
     *
     * @throws OfferNotPublishable when the publishing rules refuse it now (back to published)
     */
    public function restoreBy(User $admin, string $status, ?string $reason = null): void
    {
        self::requireAdmin($admin);
        match ($status) {
            'hidden' => $this->hide($admin, $reason),
            'removed' => $this->remove($admin, $reason),
            'published' => $this->putBack($admin),
            'closed', 'draft' => $this->restoreClubStatus($admin, $status),
        };
    }

    private function restoreClubStatus(User $admin, string $status): void
    {
        $from = $this->status;
        $this->forceFill(['status' => $status])->save();
        AuditLog::record($admin, 'offer.restored', $this, ['from' => $from, 'to' => $status]);
    }

    /** Bell to every player who applied and their consented guardians (removed: Contactfoot removed it; back: on the board again). */
    private function notifyApplicants(string $kind): void
    {
        $this->applications()->with('user')->get()->each(function (Application $application) use ($kind) {
            if ($application->user) {
                $application->user->notify(new OfferRemovedNotice($kind, $this));
                Notification::send($application->user->countingGuardians()->get(), new OfferRemovedNotice('ward_'.$kind, $this, $application->user));
            }
        });
    }

    /** Moderation (Administration › Reports): an admin account that is not suspended (B151). */
    private static function requireAdmin(User $user): void
    {
        if (! $user->isActiveAdmin()) {
            throw new AuthorizationException('Only admins moderate offers.');
        }
    }

    /** Live: published, club verified, free trial declared, deadline today or later (re-checked, whatever the status column says). */
    public function isOpen(): bool
    {
        return $this->status === 'published'
            && $this->free_trial_declared
            && $this->deadline !== null && $this->deadline->gte(today())
            && (bool) Club::whereKey($this->club_id)->where('verification_status', 'verified')->exists();
    }

    public function isPubliclyVisible(): bool
    {
        return $this->isOpen();
    }

    // ---- Scopes ----------------------------------------------------------

    /**
     * Use for EVERY public listing (offers board, club pages, search, API). Re-checks the publishing
     * rules at read time, so an offer pushed to "published" by a builder update, or whose club lost
     * its verification, still never shows.
     */
    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query->where('status', 'published')
            ->where('free_trial_declared', true)
            ->whereNotNull('deadline')
            ->whereDate('deadline', '>=', today()) // closes at the end of the deadline day
            ->whereHas('club', fn (Builder $q) => $q->where('verification_status', 'verified'));
    }

    /** Alias of publiclyVisible(): live on the board. */
    public function scopeOpen(Builder $query): Builder
    {
        return $this->scopePubliclyVisible($query);
    }

    public function scopeInContinent(Builder $query, string $continent): Builder
    {
        $countries = collect(Codes::entries('countries'))->where('continent', $continent)->pluck('code')->all();

        return $query->whereIn('country', $countries);
    }
}
