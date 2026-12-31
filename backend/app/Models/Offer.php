<?php

namespace App\Models;

use App\Exceptions\OfferNotPublishable;
use App\Models\Concerns\HeldForMoneyReport;
use App\Models\Concerns\ValidatesCodes;
use App\Notifications\OfferRemovedNotice;
use App\Services\Codes;
use App\Services\TypedText;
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
 *
 * "Found on the web" offers (client request 2026-12-17, decisions.md 2026-12-31): source = web. The Contactfoot team pastes
 * the link of an announcement seen on another site (https, never fetched by the server) on Administration › Web offers
 * and fills in the offer: no club (club_id null), the organisation as free text, the team's free-trial check, the checker
 * on its texts (organisation included). Written only through createWebOffer() / editWebOffer() / publishWebOffer() /
 * unpublishWebOffer() / removeWebOffer() (audit_log; the team's reasons in admin_decisions). Nobody applies to one through
 * Contactfoot (User::applyBlockReason: web_offer): players apply on the original site. Shown only where the page shows the
 * tag "Found on the web, not verified" and the note: scopePubliclyVisible($viewer) / isPubliclyVisible($viewer) with the
 * viewer, never to players under 18 or without a date of birth (webOffersShownTo()).
 */
class Offer extends Model
{
    /** @use HasFactory<OfferFactory> */
    use HasFactory, HeldForMoneyReport, ValidatesCodes;

    public const NEW_DAYS = 7;

    /** The texts players read that the rule-based checker reads before an offer goes or stays online. */
    public const CHECKED_TEXTS = ['city', 'league', 'requirement', 'description'];

    /** Offers written by a club's staff (My posted offers). */
    public const SOURCE_CLUB = 'club';

    /** "Found on the web" offers written by the Contactfoot team (Administration › Web offers). */
    public const SOURCE_WEB = 'web';

    /** Longest link of a web offer (https only). */
    public const MAX_SOURCE_URL = 500;

    /** Longest organisation name of a web offer. */
    public const MAX_ORGANISATION = 120;

    /** Web offers are for adults: an age range the team gives starts at 18 or later (players under 18 never see them). */
    public const WEB_MIN_AGE = 18;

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

    protected $attributes = ['status' => 'draft', 'free_trial_declared' => false, 'is_womens' => false, 'source' => self::SOURCE_CLUB, 'is_example' => false];

    protected function casts(): array
    {
        return [
            'deadline' => 'date',
            'published_at' => 'datetime',
            'free_trial_declared' => 'boolean',
            'is_womens' => 'boolean',
            'is_example' => 'boolean',
            'age_min' => 'integer',
            'age_max' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Offer $offer) {
            self::checkSource($offer);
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
            if ($offer->status === 'published' && $offer->isDirty(['status', 'free_trial_declared', 'deadline', 'club_id', 'source', 'source_url', 'organisation'])) {
                if ($reason = $offer->publishBlockReason()) {
                    throw new OfferNotPublishable($reason);
                }
                $offer->published_at ??= now();
            } elseif ($offer->status === 'published' && $offer->isDirty($offer->checkedTexts())
                && ($reason = self::textBlockReason($offer->only($offer->checkedTexts())))) {
                // An edit of a published offer: its texts are read again (the other rules were checked when it went online).
                throw new OfferNotPublishable($reason);
            }
        });
    }

    /**
     * Where the offer comes from, checked on every save: a club offer has its club and no link; a web offer (decisions.md
     * 2026-12-31) has no club, an https link, its organisation, and an age range of adults only (WEB_MIN_AGE).
     */
    private static function checkSource(Offer $offer): void
    {
        $fail = fn (string $field, string $message) => throw ValidationException::withMessages([$field => $message]);
        if ($offer->source === self::SOURCE_CLUB) {
            if ($offer->club_id === null) {
                $fail('club_id', 'A club offer needs its club.');
            }
            if ($offer->source_url !== null || $offer->organisation !== null) {
                $fail('source', 'Only web offers have a link and an organisation.');
            }

            return;
        }
        if ($offer->source !== self::SOURCE_WEB) {
            $fail('source', 'An offer comes from a club or from the web.');
        }
        if ($offer->club_id !== null) {
            $fail('club_id', 'A web offer is never a Contactfoot club\'s offer.');
        }
        if (! self::isValidSourceUrl($offer->source_url)) {
            $fail('source_url', 'A web offer needs its https link.');
        }
        $organisation = (string) $offer->organisation;
        if (trim($organisation) === '' || mb_strlen($organisation) > self::MAX_ORGANISATION) {
            $fail('organisation', 'A web offer needs its organisation.');
        }
        foreach (['age_min', 'age_max'] as $bound) {
            if ($offer->{$bound} !== null && $offer->{$bound} < self::WEB_MIN_AGE) {
                $fail($bound, 'Web offers are for adults.');
            }
        }
    }

    /** The texts the rule-based checker reads for this offer: a web offer's organisation too. @return list<string> */
    public function checkedTexts(): array
    {
        return $this->isWebOffer() ? [...self::CHECKED_TEXTS, 'organisation'] : self::CHECKED_TEXTS;
    }

    // ---- Web offers (decisions.md 2026-12-31) ------------------------------

    public function isWebOffer(): bool
    {
        return $this->source === self::SOURCE_WEB;
    }

    /**
     * A web offer's link: https only, at most MAX_SOURCE_URL characters, a host name with a dot, no user name or password
     * in it, no spaces or invisible characters. The server never opens it.
     */
    public static function isValidSourceUrl(?string $url): bool
    {
        if ($url === null || $url === '' || mb_strlen($url) > self::MAX_SOURCE_URL || preg_match('/[\s\x{0000}-\x{001F}\x{007F}-\x{009F}]/u', $url)
            || TypedText::clean($url) !== $url || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($url);

        return is_array($parts) && strtolower($parts['scheme'] ?? '') === 'https' && ! isset($parts['user']) && ! isset($parts['pass'])
            && is_string($parts['host'] ?? null) && str_contains(trim($parts['host'], '.'), '.');
    }

    /**
     * The host the link goes to, as the tag shows it ("linkedin.com"): lower case, without "www." (a valid link is plain
     * ASCII: an international name is refused, so a look-alike letter can't pass for another site's name). Null when there
     * is no valid link.
     */
    public function sourceHost(): ?string
    {
        if (! self::isValidSourceUrl($this->source_url)) {
            return null;
        }
        $host = strtolower(trim((string) parse_url((string) $this->source_url, PHP_URL_HOST), '.'));

        return preg_replace('/^www\./', '', $host);
    }

    /**
     * Who may see web offers (decisions.md 2026-12-31): guests (with the tag and the note) and every account except players
     * under 18 or without a date of birth (any account under 18 too): their offers go through verified clubs and guardians.
     */
    public static function webOffersShownTo(?User $viewer): bool
    {
        if ($viewer === null) {
            return true;
        }

        return ! $viewer->isMinor() && ! ($viewer->isPlayer() && $viewer->dateOfBirth() === null);
    }

    /**
     * The team writes a web offer (a draft; publishWebOffer() puts it online). $fields: organisation, source_url and the
     * fields a club fills (role, type, position, country, city, level, league, age_min, age_max, requirement, description,
     * deadline, free_trial_declared, is_womens), checked by the caller (Admin\WebOffersController).
     */
    public static function createWebOffer(User $admin, array $fields): self
    {
        self::requireAdmin($admin);
        $offer = new self;
        $offer->forceFill([...self::webFields($fields), 'source' => self::SOURCE_WEB, 'club_id' => null, 'created_by' => $admin->id, 'status' => 'draft']);
        $offer->save();
        AuditLog::record($admin, 'web_offer.created', $offer);

        return $offer;
    }

    /**
     * The team changes a web offer's fields (not a removed one). A published one stays online only if the rules still hold
     * (the saving hook: deadline, free-trial check, the checker on its texts): OfferNotPublishable otherwise.
     *
     * @throws OfferNotPublishable
     */
    public function editWebOffer(User $admin, array $fields): void
    {
        self::requireAdmin($admin);
        $this->requireWeb(['draft', 'published', 'closed', 'hidden']);
        $this->forceFill(self::webFields($fields));
        $changed = array_keys($this->getDirty());
        $this->save();
        AuditLog::record($admin, 'web_offer.edited', $this, ['fields' => $changed]);
    }

    /**
     * The team puts a draft or unpublished web offer on the board (publishBlockReason(), then the checker on its texts). A
     * hidden one (after a report) goes back from Administration › Reports.
     *
     * @throws OfferNotPublishable
     */
    public function publishWebOffer(User $admin): void
    {
        self::requireAdmin($admin);
        $this->requireWeb(['draft', 'closed']);
        if ($reason = $this->webPublishBlockReason()) {
            throw new OfferNotPublishable($reason);
        }
        $this->publish();
        AuditLog::record($admin, 'web_offer.published', $this);
    }

    /**
     * Why the team can't put this web offer on the board now, or null: publishBlockReason()'s codes, then the checker's
     * (textBlockReason(), organisation included), then description_required (as a club's offer, B237).
     */
    public function webPublishBlockReason(): ?string
    {
        return $this->publishBlockReason() ?? self::textBlockReason($this->only($this->checkedTexts()))
            ?? (TypedText::clean($this->description) === '' ? 'description_required' : null);
    }

    /** The team takes a web offer off the board (it can publish it again); the reason stays for the team (admin_decisions). */
    public function unpublishWebOffer(User $admin, string $reason): void
    {
        self::requireAdmin($admin);
        $this->requireWeb(['published']);
        $this->forceFill(['status' => 'closed'])->save();
        AdminDecision::record($admin, AdminDecision::WEB_OFFER, AdminDecision::UNPUBLISHED, null, null, $reason, $this);
        AuditLog::record($admin, 'web_offer.unpublished', $this);
    }

    /** The team removes a web offer for good (saved copies and reports keep pointing to it); the reason stays for the team. */
    public function removeWebOffer(User $admin, string $reason): void
    {
        self::requireAdmin($admin);
        $this->requireWeb(['draft', 'published', 'closed', 'hidden']);
        $this->forceFill(['status' => 'removed'])->save();
        AdminDecision::record($admin, AdminDecision::WEB_OFFER, AdminDecision::REMOVED, null, null, $reason, $this);
        AuditLog::record($admin, 'web_offer.removed', $this);
    }

    /** @param list<string> $statuses the statuses the team's action starts from */
    private function requireWeb(array $statuses): void
    {
        if (! $this->isWebOffer()) {
            throw new AuthorizationException('Only web offers are written on Administration › Web offers.');
        }
        if (! in_array($this->status, $statuses, true)) {
            throw new OfferNotPublishable('changed');
        }
    }

    /** @return array<string, mixed> the columns of a web offer the team fills */
    private static function webFields(array $fields): array
    {
        return collect($fields)->only([
            'organisation', 'source_url', 'role', 'type', 'position', 'country', 'city', 'level', 'league', 'age_min', 'age_max',
            'requirement', 'description', 'deadline', 'free_trial_declared', 'is_womens',
        ])->all();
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

    /**
     * Reason code why this offer cannot be published, or null: club_not_verified, free_trial_not_declared, deadline_missing,
     * deadline_passed. A web offer has no club: its link and organisation instead (source_invalid; checkSource() refuses
     * saving one without them anyway).
     */
    public function publishBlockReason(): ?string
    {
        if ($this->isWebOffer()) {
            if ($this->club_id !== null || ! self::isValidSourceUrl($this->source_url) || blank($this->organisation)) {
                return 'source_invalid';
            }
        } elseif (! Club::find($this->club_id)?->isVerified()) { // fresh: verification may have just changed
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
        if ($reason = self::textBlockReason($this->only($this->checkedTexts()))) {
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

    /**
     * Live: published, free trial declared, deadline today or later, and its club verified (re-checked, whatever the status
     * column says). A web offer: no club, its https link and organisation instead.
     */
    public function isOpen(): bool
    {
        if ($this->status !== 'published' || ! $this->free_trial_declared || $this->deadline === null || $this->deadline->lt(today())) {
            return false;
        }

        return $this->isWebOffer()
            ? $this->club_id === null && self::isValidSourceUrl($this->source_url) && filled($this->organisation)
            : $this->source === self::SOURCE_CLUB && Club::whereKey($this->club_id)->where('verification_status', 'verified')->exists();
    }

    /**
     * Live and shown to this viewer. $webOffersFor: false (the default) for a page that does not show web offers (they are
     * never visible there); the viewer (null: a guest) where the page shows their tag and note: a web offer is visible
     * unless the viewer is a player under 18 or without a date of birth (webOffersShownTo()).
     */
    public function isPubliclyVisible(User|false|null $webOffersFor = false): bool
    {
        return $this->isOpen() && (! $this->isWebOffer() || ($webOffersFor !== false && self::webOffersShownTo($webOffersFor)));
    }

    // ---- Scopes ----------------------------------------------------------

    /**
     * Use for EVERY public listing (offers board, club pages, search, API). Re-checks the publishing
     * rules at read time, so an offer pushed to "published" by a builder update, or whose club lost
     * its verification, still never shows.
     *
     * Web offers (decisions.md 2026-12-31) have the same rules (published, the free-trial check, deadline today or later)
     * with their link and organisation instead of a verified club. They are left out unless the caller passes the viewer
     * (null: a guest) as $webOffersFor: only pages that show the "Found on the web, not verified" tag and the note do so
     * (Opportunities). Even then they are left out for players under 18 or without a date of birth (webOffersShownTo()).
     */
    public function scopePubliclyVisible(Builder $query, User|false|null $webOffersFor = false): Builder
    {
        $query->where('status', 'published')
            ->where('free_trial_declared', true)
            ->whereNotNull('deadline')
            ->whereDate('deadline', '>=', today()); // closes at the end of the deadline day
        $clubOffers = fn (Builder $q) => $q->where('source', self::SOURCE_CLUB)
            ->whereHas('club', fn (Builder $c) => $c->where('verification_status', 'verified'));
        if ($webOffersFor === false || ! self::webOffersShownTo($webOffersFor)) {
            return $query->where($clubOffers);
        }

        return $query->where(fn (Builder $q) => $q->where($clubOffers)
            ->orWhere(fn (Builder $w) => $w->where('source', self::SOURCE_WEB)->whereNull('club_id')
                ->where('source_url', 'like', 'https://%')->whereNotNull('organisation')));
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
