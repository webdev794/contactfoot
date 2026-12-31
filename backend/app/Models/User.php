<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Http\Controllers\PassportController;
use App\Models\Concerns\ValidatesCodes;
use App\Notifications\ContractStatusNotice;
use App\Notifications\GuardianNotice;
use App\Notifications\OfferRemovedNotice;
use App\Notifications\TrialDayAttendanceNotice;
use App\Notifications\TrialDayNotice;
use App\Services\Codes;
use Carbon\CarbonInterface;
use Database\Factories\UserFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, ValidatesCodes;

    public const ADULT_AGE = 18;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'phone',
        'language',
        'status',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        // Data saver (decisions.md 2026-12-30): shown to its owner only, through the shared `dataSaver` prop and "Copy my data".
        'data_saver',
    ];

    /** Same defaults as the database, so a fresh model has them before it is reloaded. */
    protected $attributes = [
        'role' => 'player',
        'language' => 'fr',
        'status' => 'active',
        'data_saver' => 'auto',
        // Bell emails (decisions.md 2026-12-30): Settings › Emails, both on by default.
        'email_updates' => true,
        'email_messages' => true,
    ];

    /** Data saver choices (decisions.md 2026-12-30): auto = on with mobile data or a slow connection (spec default). */
    public const DATA_SAVER_CHOICES = ['auto', 'on', 'off'];

    /** @var array<string, string> */
    protected array $codeFields = [
        'role' => 'roles',
        'language' => 'languages',
        'status' => 'user_statuses',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => 'string',
            'language' => 'string',
            'status' => 'string',
            'email_updates' => 'boolean',
            'email_messages' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // "Erase my data": DB foreign keys remove profile, media, applications, saved offers,
        // guardian links and memberships; audit rows keep actor_id = null. Notifications are
        // polymorphic (no foreign key possible), so they are removed here. This hook only runs for
        // $user->delete(): app code must ALWAYS delete accounts one by one through the model,
        // never with User::query()->delete() or DB::table('users')->delete().
        static::deleting(function (User $user) {
            $user->notifications()->delete();
            // One by one through the model, so uploaded files are removed from the disk too.
            $user->media()->get()->each->delete();
            // Coaches' diplomas (decisions.md 2026-12-30): one by one too, so their documents leave the private disk.
            CoachDiploma::whereHas('coachProfile', fn ($q) => $q->where('user_id', $user->id))->get()->each->delete();
            // Photographers: portfolio (decisions.md 2026-12-31): one by one too, so the photos leave the private disk.
            $user->portfolioItems()->get()->each->delete();
            // Messages: attachments (decisions.md 2026-12-31): the files this account sent are deleted; their messages stay for
            // the other side (as below) and show "File deleted".
            MessageAttachment::whereIn('message_id', $user->messages()->select('id'))->get()->each->removeFile();
            // Messages: the user's own texts stay for the other side as "Deleted user" (messages.user_id is
            // set to null by the database); their participant rows go. Remember their conversations so that
            // the ones nobody else takes part in any more are removed after the delete.
            $user->conversationIdsBeforeDelete = $user->conversationParticipants()->pluck('conversation_id')->all();
            // Community (B79): posts that were reported or flagged stay for the moderators with no author
            // (community_posts.user_id set to null by the database, shown as "Deleted user"); the others go now,
            // with their likes. The user's own likes go with the account (foreign key).
            $user->communityPosts()->whereNull('flagged_at')->whereDoesntHave('reports')->delete();
            // Guardian link (Q20): the links go with the account (foreign keys), so every "consented guardian" rule
            // stops for the other side at once; the other side gets a bell without the erased name. The child's
            // invitations go one by one (their bells name the child), and bells naming this account are removed.
            $others = Guardian::where('guardian_user_id', $user->id)->pluck('minor_user_id')
                ->merge(Guardian::where('minor_user_id', $user->id)->pluck('guardian_user_id'))->unique();
            // B98: an erased child's guardians lose their copy of the child's conversations and its bells (they name
            // the child), as when the link ends.
            Guardian::where('minor_user_id', $user->id)->get()->each->removeGuardianCopy();
            $user->guardianInvitationsSent()->get()->each->delete();
            DatabaseNotification::whereIn('type', GuardianNotice::types())
                ->where(fn ($q) => $q->where('data->guardian_child_id', $user->id)->orWhere('data->guardian_user_id', $user->id))
                ->delete();
            // Football › Trial days: the guardians' bells naming this child go with the account.
            DatabaseNotification::whereIn('type', [...TrialDayNotice::wardTypes(), ...TrialDayAttendanceNotice::wardTypes()])->where('data->ward_id', $user->id)->delete();
            // Administration part 2b: so do the bells "Contactfoot removed the offer {name} applied to".
            DatabaseNotification::whereIn('type', OfferRemovedNotice::wardTypes())->where('data->ward_id', $user->id)->delete();
            // Free agents: the club staff's bells naming this player (a contract status waiting for them) go too.
            DatabaseNotification::whereIn('type', ContractStatusNotice::types())->where('data->contract_player_id', $user->id)->delete();
            User::whereIn('id', $others)->get()->each->notify(new GuardianNotice('guardian_removed', [], null, null));
        });
        static::deleted(function (User $user) {
            Conversation::whereIn('id', $user->conversationIdsBeforeDelete)
                ->whereDoesntHave('participants', fn ($q) => $q->where('role', '!=', ConversationParticipant::GUARDIAN))
                ->get()->each->delete();
        });
        // Administration (B148): the account's name is part of what the Contactfoot team checked on an agent's licence
        // (Licensed agents and Protect's agent check show it with the badge) and on a coach's (the admin page shows it
        // next to the passport's; the cards show it when the passport has no name of its own: CoachProfile::displayName).
        // A new name must be checked again, as a new licence is (AdminChecked): else a checked account could take a
        // well-known agent's or coach's name and keep "Licence checked". Every rename, whatever the passport's name
        // (re-opened B148: a passport named "0" was read as no name by one page and as a name by this hook).
        static::updated(function (User $user) {
            if ($user->wasChanged('name')) {
                AgentProfile::clearStoredChecks(fn (Builder $q) => $q->where('user_id', $user->id));
                CoachProfile::clearStoredChecks(fn (Builder $q) => $q->where('user_id', $user->id));
            }
        });
    }

    /** @var list<int> Set while the account is erased (see booted()). */
    public array $conversationIdsBeforeDelete = [];

    // ---- Relations -------------------------------------------------------

    /** The user's places in conversations (My space › Messages). */
    public function conversationParticipants(): HasMany
    {
        return $this->hasMany(ConversationParticipant::class);
    }

    /** Messages the user wrote. */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    public function playerProfile(): HasOne
    {
        return $this->hasOne(PlayerProfile::class);
    }

    public function coachProfile(): HasOne
    {
        return $this->hasOne(CoachProfile::class);
    }

    /** Network › Licensed agents directory profile (agent accounts). */
    public function agentProfile(): HasOne
    {
        return $this->hasOne(AgentProfile::class);
    }

    /** Network › Photographers directory profile (photographer accounts). */
    public function photographerProfile(): HasOne
    {
        return $this->hasOne(PhotographerProfile::class);
    }

    /** Network › Photographers: the photographer's portfolio photos (decisions.md 2026-12-31). */
    public function portfolioItems(): HasMany
    {
        return $this->hasMany(PortfolioItem::class);
    }

    /** Booking requests this user sent to photographers (Network › Photographers). */
    public function photoBookingsMade(): HasMany
    {
        return $this->hasMany(PhotoBooking::class, 'requester_user_id');
    }

    /** Booking requests this photographer received. */
    public function photoBookingsReceived(): HasMany
    {
        return $this->hasMany(PhotoBooking::class, 'photographer_user_id');
    }

    /** Network › Sponsors programme (sponsor accounts). */
    public function sponsorProfile(): HasOne
    {
        return $this->hasOne(SponsorProfile::class);
    }

    /** Applications this user sent to sponsors (Network › Sponsors; also those sent for their child). */
    public function sponsorApplicationsMade(): HasMany
    {
        return $this->hasMany(SponsorApplication::class);
    }

    /** Applications this sponsor received (through their programme). */
    public function sponsorApplicationsReceived(): HasManyThrough
    {
        return $this->hasManyThrough(SponsorApplication::class, SponsorProfile::class);
    }

    /** Plans: this member's request for the plan of their account type (no payment for now). */
    public function planRequest(): HasOne
    {
        return $this->hasOne(PlanRequest::class);
    }

    /** Plans › "Gift a plan": gift requests this member made (also those for their child). */
    public function planGifts(): HasMany
    {
        return $this->hasMany(PlanGift::class);
    }

    /** Network › Community posts written by this account (also those posted for its club). */
    public function communityPosts(): HasMany
    {
        return $this->hasMany(CommunityPost::class);
    }

    /** Network › Community likes given by this account. */
    public function communityPostLikes(): HasMany
    {
        return $this->hasMany(CommunityPostLike::class);
    }

    public function media(): HasMany
    {
        return $this->hasMany(Media::class);
    }

    public function applications(): HasMany
    {
        return $this->hasMany(Application::class);
    }

    /** Virtual trials this player answered (drafts included). */
    public function virtualTrialSubmissions(): HasMany
    {
        return $this->hasMany(VirtualTrialSubmission::class);
    }

    /** Training lessons this user finished (My space › Training). */
    /** Football › Trial days: the player's registrations (registered or withdrawn). */
    public function trialDayRegistrations(): HasMany
    {
        return $this->hasMany(TrialDayRegistration::class);
    }

    /** Data › My estimated value: the player's own settings (private, only the value page reads them). */
    public function valueSetting(): HasOne
    {
        return $this->hasOne(ValueSetting::class);
    }

    /** Data › Free agents: the current club's decision on the contract status this player declared (one at most). */
    public function contractConfirmation(): HasOne
    {
        return $this->hasOne(ContractConfirmation::class, 'player_user_id');
    }

    public function trainingCompletions(): HasMany
    {
        return $this->hasMany(TrainingLessonCompletion::class);
    }

    /** Lines of the player's private scholarship tracker (My space › Scholarships). */
    public function scholarshipApplications(): HasMany
    {
        return $this->hasMany(ScholarshipApplication::class);
    }

    /** Administration: the Contactfoot team's decisions about this member (licence / profile checks, suspension), with the reason. */
    public function adminDecisions(): HasMany
    {
        return $this->hasMany(AdminDecision::class);
    }

    /** Reports this user sent (Contactfoot Protect "My reports", offers, conversations), anonymous ones included. */
    public function reportsMade(): HasMany
    {
        return $this->hasMany(Report::class, 'reporter_id');
    }

    /** All training lessons finished: the "Contactfoot Ready" badge (lesson codes still in the list only). */
    public function hasTrainingBadge(): bool
    {
        $lessons = Codes::list('training_lessons');

        return $this->trainingCompletions()->whereIn('lesson', $lessons)->count() === count($lessons);
    }

    public function savedOffers(): BelongsToMany
    {
        return $this->belongsToMany(Offer::class, 'saved_offers')->withTimestamps();
    }

    public function clubs(): BelongsToMany
    {
        return $this->belongsToMany(Club::class, 'club_members')->withPivot('member_role')->withTimestamps();
    }

    /** Guardian links where this user is the minor. */
    public function guardianLinks(): HasMany
    {
        return $this->hasMany(Guardian::class, 'minor_user_id');
    }

    /** Guardians of this (minor) user; only consented links count as "linked". */
    public function guardians(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'guardians', 'minor_user_id', 'guardian_user_id')
            ->withPivot(['relationship', 'consent_at', 'on_hold_at'])->withTimestamps();
    }

    /** Minors this user is guardian of. */
    public function wards(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'guardians', 'guardian_user_id', 'minor_user_id')
            ->withPivot(['relationship', 'consent_at', 'on_hold_at'])->withTimestamps();
    }

    /** Guardians of this child whose link counts now (Guardian::scopeCounting). */
    public function countingGuardians(): BelongsToMany
    {
        return $this->guardians()->whereIn('guardians.id', Guardian::counting()->select('guardians.id'));
    }

    /** Children this user is the parent or guardian of through a link that counts now (Guardian::scopeCounting). */
    public function countingWards(): BelongsToMany
    {
        return $this->wards()->whereIn('guardians.id', Guardian::counting()->select('guardians.id'));
    }

    /** Links where this user is the parent or guardian (counting or not). */
    public function wardLinks(): HasMany
    {
        return $this->hasMany(Guardian::class, 'guardian_user_id');
    }

    /** Invitations this child sent to a parent or guardian (Q20). */
    public function guardianInvitationsSent(): HasMany
    {
        return $this->hasMany(GuardianInvitation::class, 'minor_user_id');
    }

    // ---- Roles and status ------------------------------------------------

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function isPlayer(): bool
    {
        return $this->role === 'player';
    }

    public function isCoach(): bool
    {
        return $this->role === 'coach';
    }

    /** Club staff. Academy accounts behave like clubs (club dashboard, membership, applicants). */
    public function isClub(): bool
    {
        return in_array($this->role, ['club', 'academy'], true);
    }

    public function isAcademy(): bool
    {
        return $this->role === 'academy';
    }

    public function isAgent(): bool
    {
        return $this->role === 'agent';
    }

    public function isScout(): bool
    {
        return $this->role === 'scout';
    }

    public function isPhotographer(): bool
    {
        return $this->role === 'photographer';
    }

    public function isSponsor(): bool
    {
        return $this->role === 'sponsor';
    }

    /**
     * Scouts and agents may later see verified_clubs media once their own verification exists.
     * TODO: add scout/agent verification (e.g. licence check by an admin) and return true here for
     * verified ones. Until then they are treated like ordinary users.
     */
    public function isVerifiedScoutOrAgent(): bool
    {
        return false;
    }

    public function isSuspended(): bool
    {
        return $this->status === 'suspended';
    }

    /** An admin account that may act on the Administration page (a suspended admin may not). */
    public function isActiveAdmin(): bool
    {
        return $this->isAdmin() && ! $this->isSuspended();
    }

    /**
     * Administration › Accounts (decisions.md 2026-12-23): the Contactfoot team suspends this account. Only the status
     * changes: every rule the site already has for suspended accounts applies (no applying, posting, writing, recruiting;
     * left out of directories, the talent search and guardian links). Never an admin account or the admin's own.
     * Audit user.suspended (the reason is in admin_decisions, AdminAccounts).
     */
    public function suspendBy(User $admin): void
    {
        self::requireAccountAdmin($admin, $this);
        $this->forceFill(['status' => 'suspended'])->save();
        AuditLog::record($admin, 'user.suspended', $this);
    }

    /** Administration › Accounts: back to active (audit user.reactivated). */
    public function reactivateBy(User $admin): void
    {
        self::requireAccountAdmin($admin, $this);
        $this->forceFill(['status' => 'active'])->save();
        AuditLog::record($admin, 'user.reactivated', $this);
    }

    /**
     * The passport that holds this account's date of birth (players: the player passport, coaches: the coach passport),
     * when it has one; null otherwise (other account types have no date of birth).
     */
    public function passportWithDateOfBirth(): PlayerProfile|CoachProfile|null
    {
        $profile = match (true) {
            $this->isPlayer() => $this->playerProfile()->first(),
            $this->isCoach() => $this->coachProfile()->first(),
            default => null,
        };

        return $profile?->date_of_birth !== null ? $profile : null;
    }

    /**
     * Administration › Accounts (B33 follow-up, decisions.md 2026-12-29): the Contactfoot team corrects the date of birth
     * of this member's passport ($decision: the AdminDecision with the reason and the two dates). Saved through the
     * passport model, so the rules a passport saved under 18 already applies run as when the member saves it (public media
     * to verified clubs only, player card and "show my contract" off, a coach out of Network › Coaches, guardian request
     * bells forgotten); everything else follows the age at read time (guardian links, Messages, applications, the talent
     * search, Free agents, Plans). Never an admin account or one's own; the date must be one a member could type
     * (PassportController::MIN_AGE / MAX_AGE). Audit user.dob_corrected with the decision's id and whether the account
     * was / is under 18: no date in it (audit rows outlive the account; the dates stay in the decision, which goes with it).
     * A correction that makes the member 18 or over works like an 18th birthday (2026-12-29): each parent or guardian
     * whose link counted and no longer does gets one neutral bell (guardian_dob_corrected: no date, never the team's
     * reason); the member's guardian requests still waiting stay as they are (nobody can accept them any more:
     * GuardianInvitation::acceptBlockReason child_unavailable; the member may cancel them).
     */
    public function correctDateOfBirthBy(User $admin, CarbonInterface $date, AdminDecision $decision): void
    {
        self::requireAccountAdmin($admin, $this);
        $profile = $this->passportWithDateOfBirth();
        if ($profile === null || ! self::dateOfBirthAllowed($date)) {
            throw new \InvalidArgumentException('Only an existing date of birth, to a date a member could type.');
        }
        $wasMinor = $profile->isMinor();
        $counted = Guardian::counting()->where('minor_user_id', $this->id)->pluck('guardian_user_id');
        $profile->date_of_birth = $date->toDateString();
        $profile->save();
        $this->setRelation($profile instanceof PlayerProfile ? 'playerProfile' : 'coachProfile', $profile);
        $stopped = $counted->diff(Guardian::counting()->where('minor_user_id', $this->id)->pluck('guardian_user_id'));
        foreach (User::whereKey($stopped->all())->get() as $guardian) {
            $guardian->notify(new GuardianNotice('guardian_dob_corrected', ['name' => $this->name], $this->id, $guardian->id));
        }
        AuditLog::record($admin, 'user.dob_corrected', $this, [
            'decision' => $decision->id,
            'was_minor' => $wasMinor,
            'is_minor' => $profile->isMinor(),
        ]);
    }

    /** A date of birth a member may have: at least PassportController::MIN_AGE years ago (so never in the future), under MAX_AGE. */
    public static function dateOfBirthAllowed(CarbonInterface $date): bool
    {
        return $date->toDateString() <= today()->subYears(PassportController::MIN_AGE)->toDateString()
            && $date->toDateString() > today()->subYears(PassportController::MAX_AGE)->toDateString();
    }

    private static function requireAccountAdmin(User $admin, User $account): void
    {
        if (! $admin->isActiveAdmin() || $account->isAdmin() || $account->is($admin)) {
            throw new AuthorizationException('Only admins suspend or reactivate member accounts.');
        }
    }

    public function isMemberOf(Club|int $club): bool
    {
        $id = $club instanceof Club ? $club->id : $club;

        return $this->clubs()->whereKey($id)->exists();
    }

    public function isMemberOfVerifiedClub(): bool
    {
        return $this->clubs()->where('verification_status', 'verified')->exists();
    }

    // ---- Age (always computed from date of birth, never stored) ----------

    public function dateOfBirth(): ?CarbonInterface
    {
        return $this->playerProfile?->date_of_birth ?? $this->coachProfile?->date_of_birth;
    }

    public function age(): ?int
    {
        return $this->dateOfBirth()?->age;
    }

    public function isMinor(): bool
    {
        $age = $this->age();

        return $age !== null && $age < self::ADULT_AGE;
    }

    /** A parent or guardian link that counts now (Guardian::scopeCounting: consent, not on hold, under 18, both active). */
    public function hasLinkedGuardian(): bool
    {
        return Guardian::counting()->where('minor_user_id', $this->id)->exists();
    }

    /**
     * Q19 (B76): parent or guardian of at least one linked child whose consent is given (guardians.consent_at, the
     * same link B50 uses). Such an account counts as an adult without a date of birth for Messages, booking
     * photographers and posting in Community (Conversation::isProtected), never for the clubs' talent search.
     */
    public function isConsentedGuardian(): bool
    {
        return Guardian::counting()->where('guardian_user_id', $this->id)->exists();
    }

    /** $this is $minor's parent or guardian through a link that counts now (Guardian::scopeCounting). */
    public function isGuardianOf(User $minor): bool
    {
        return Guardian::counting()->where('guardian_user_id', $this->id)->where('minor_user_id', $minor->id)->exists();
    }

    // ---- Applying --------------------------------------------------------

    /**
     * Why this user cannot apply to the offer, or null when they can.
     * Codes (for translation): web_offer, suspended, wrong_role, offer_closed, already_applied,
     * date_of_birth_required, age_out_of_range, guardian_required.
     */
    public function applyBlockReason(Offer $offer): ?string
    {
        // "Found on the web" offers (decisions.md 2026-12-31): players apply on the original site, never through Contactfoot.
        if ($offer->isWebOffer()) {
            return 'web_offer';
        }
        if ($this->isSuspended()) {
            return 'suspended';
        }
        // Only players and coaches apply (agent, scout, photographer, sponsor, club, academy, admin: wrong_role).
        if ($this->role !== $offer->role) {
            return 'wrong_role';
        }
        if (! $offer->isOpen()) {
            return 'offer_closed';
        }
        if ($this->applications()->where('offer_id', $offer->id)->exists()) {
            return 'already_applied';
        }
        // A player without a date of birth could be a minor: ask for it first.
        if ($this->isPlayer() && $this->dateOfBirth() === null) {
            return 'date_of_birth_required';
        }
        // Age range (Q16): checked for any role, but only when the offer sets one (coach offers usually don't).
        if ($reason = $this->ageRangeBlockReason($offer->age_min, $offer->age_max)) {
            return $reason;
        }
        if ($this->isMinor() && ! $this->hasLinkedGuardian()) {
            return 'guardian_required';
        }

        return null;
    }

    /**
     * Age range rule shared by offers and virtual trials (Q16): age from the date of birth today, bounds
     * inclusive, either bound may be missing. No range: null. A range but no date of birth:
     * date_of_birth_required (players never get here without one). Outside: age_out_of_range.
     */
    public function ageRangeBlockReason(?int $min, ?int $max): ?string
    {
        if ($min === null && $max === null) {
            return null;
        }
        $age = $this->age();
        if ($age === null) {
            return 'date_of_birth_required';
        }

        return ($min !== null && $age < $min) || ($max !== null && $age > $max) ? 'age_out_of_range' : null;
    }

    /** True when the user's known age is outside the range (unknown age or no range: false). */
    public function isOutsideAgeRange(?int $min, ?int $max): bool
    {
        return $this->ageRangeBlockReason($min, $max) === 'age_out_of_range';
    }

    /**
     * Why this user cannot answer a virtual trial, or null. Same rules as applyBlockReason(): players
     * only, open trial, a date of birth, inside the trial's age range, a consented guardian for under-18s.
     */
    public function trialBlockReason(VirtualTrial $trial): ?string
    {
        if ($this->isSuspended()) {
            return 'suspended';
        }
        if (! $this->isPlayer()) {
            return 'wrong_role';
        }
        if (! $trial->isOpen()) {
            return 'trial_closed';
        }
        if ($this->dateOfBirth() === null) {
            return 'date_of_birth_required';
        }
        if ($reason = $this->ageRangeBlockReason($trial->age_min, $trial->age_max)) {
            return $reason;
        }
        if ($this->isMinor() && ! $this->hasLinkedGuardian()) {
            return 'guardian_required';
        }

        return null;
    }

    /**
     * Why this user cannot register for a trial day, or null (Football › Trial days). Same rules as applying: players
     * only, open event, a date of birth, inside the event's age range (Q16), a consented guardian for under-18s; and
     * one registration per event, a free place. Codes (trial_days.errors.*): suspended, wrong_role, trial_day_closed,
     * already_registered, date_of_birth_required, age_out_of_range, guardian_required, full.
     */
    public function trialDayBlockReason(TrialDay $day): ?string
    {
        if ($this->isSuspended()) {
            return 'suspended';
        }
        if (! $this->isPlayer()) {
            return 'wrong_role';
        }
        if (! $day->isOpen()) {
            return 'trial_day_closed';
        }
        if ($this->trialDayRegistrations()->where('trial_day_id', $day->id)->where('status', 'registered')->exists()) {
            return 'already_registered';
        }
        if ($this->dateOfBirth() === null) {
            return 'date_of_birth_required';
        }
        if ($reason = $this->ageRangeBlockReason($day->age_min, $day->age_max)) {
            return $reason;
        }
        if ($this->isMinor() && ! $this->hasLinkedGuardian()) {
            return 'guardian_required';
        }
        if ($day->spotsLeft() <= 0) {
            return 'full';
        }

        return null;
    }

    /**
     * Why this user cannot add a line to the scholarship tracker, or null. Same rules as applying
     * (applyBlockReason / trialBlockReason): players only, a date of birth, a consented guardian for
     * under-18s; for a listed scholarship also: still open, not tracked yet, inside its age range (Q16).
     * Codes (scholarships.errors.*): suspended, wrong_role, scholarship_closed, already_tracked,
     * date_of_birth_required, age_out_of_range, guardian_required, too_many.
     */
    public function scholarshipBlockReason(?Scholarship $scholarship = null): ?string
    {
        if ($this->isSuspended()) {
            return 'suspended';
        }
        if (! $this->isPlayer()) {
            return 'wrong_role';
        }
        if ($scholarship) {
            if (! $scholarship->isOpen()) {
                return 'scholarship_closed';
            }
            if ($this->scholarshipApplications()->where('scholarship_id', $scholarship->id)->exists()) {
                return 'already_tracked';
            }
        }
        if ($this->dateOfBirth() === null) {
            return 'date_of_birth_required';
        }
        if ($scholarship && ($reason = $this->ageRangeBlockReason($scholarship->age_min, $scholarship->age_max))) {
            return $reason;
        }
        if ($this->isMinor() && ! $this->hasLinkedGuardian()) {
            return 'guardian_required';
        }
        if ($this->scholarshipApplications()->count() >= ScholarshipApplication::MAX_PER_USER) {
            return 'too_many';
        }

        return null;
    }

    public function canApply(Offer $offer): bool
    {
        return $this->applyBlockReason($offer) === null;
    }
}
