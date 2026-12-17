<?php

namespace App\Models;

use App\Exceptions\CannotApply;
use App\Models\Concerns\ValidatesCodes;
use App\Notifications\ApplicationReceived;
use App\Notifications\ApplicationStatusChanged;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Notification;

/**
 * One application from one user to one offer (unique user+offer, also in the database).
 * status: sent | seen | trial_offered | contract | declined; every change is kept in statusHistory.
 */
class Application extends Model
{
    /** @use HasFactory<\Database\Factories\ApplicationFactory> */
    use HasFactory, ValidatesCodes;

    /** Statuses a member of the offer's club may set (My posted offers). */
    public const CLUB_STATUSES = ['seen', 'trial_offered', 'contract', 'declined'];

    /** Decisions that send a bell to the applicant and their guardians. */
    public const NOTIFIED_STATUSES = ['trial_offered', 'contract', 'declined'];

    protected $fillable = ['user_id', 'offer_id', 'message', 'media_id'];

    protected array $codeFields = ['status' => 'application_statuses'];

    protected $attributes = ['status' => 'sent'];

    protected function casts(): array
    {
        return ['status_changed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        // Apply rules on EVERY insert (B3), not only in submit(): minor without consented guardian,
        // missing date of birth, suspended user, wrong role, closed offer, duplicate.
        static::creating(function (Application $application) {
            $user = User::find($application->user_id);
            $offer = Offer::find($application->offer_id);
            if (! $user || ! $offer) {
                throw new CannotApply('invalid_application');
            }
            if ($reason = $user->applyBlockReason($offer)) {
                throw new CannotApply($reason);
            }
            $application->status_changed_at ??= now();
        });
        static::created(function (Application $application) {
            $application->statusHistory()->create([
                'from_status' => null,
                'to_status' => $application->status,
                'changed_by' => $application->user_id,
            ]);
        });
    }

    /**
     * Apply through the rules (role, open offer, one per offer, guardian for minors).
     *
     * @throws CannotApply
     */
    public static function submit(User $user, Offer $offer, ?string $message = null, ?Media $media = null): self
    {
        if ($reason = $user->applyBlockReason($offer)) {
            throw new CannotApply($reason);
        }
        if ($media && $media->user_id !== $user->id) {
            throw new CannotApply('media_not_owned');
        }

        $application = static::create([
            'user_id' => $user->id,
            'offer_id' => $offer->id,
            'message' => $message,
            'media_id' => $media?->id,
        ]);
        // Bell notification for the club's staff (database only, sent right away).
        Notification::send($offer->club?->members ?? [], new ApplicationReceived($application));

        return $application;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }

    public function media(): BelongsTo
    {
        return $this->belongsTo(Media::class);
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(ApplicationStatusHistory::class)->orderBy('created_at')->orderBy('id');
    }

    /** Move to a new status and record it in the history. */
    public function moveTo(string $status, ?User $by = null, ?string $note = null): void
    {
        $from = $this->status;
        if ($from === $status) {
            return;
        }
        $this->forceFill(['status' => $status, 'status_changed_at' => now()])->save();
        $this->statusHistory()->create([
            'from_status' => $from,
            'to_status' => $status,
            'changed_by' => $by?->id,
            'note' => $note,
        ]);
    }

    /**
     * A member of the offer's club moves the application (history kept by moveTo()). Trial offered, contract
     * and declined send one bell per decision to the applicant and their consented guardians (replies about a
     * minor go to the guardian too); setting the same decision again sends nothing.
     *
     * @throws AuthorizationException
     */
    public function decideByClub(User $member, string $status): void
    {
        if ($member->isSuspended() || ! $this->offer || ! $member->isMemberOf($this->offer->club_id)) {
            throw new AuthorizationException('Only the club\'s members decide on its applications.');
        }
        if (! in_array($status, self::CLUB_STATUSES, true) || $this->status === $status) {
            return;
        }
        $this->moveTo($status, $member);
        if (in_array($status, self::NOTIFIED_STATUSES, true)) {
            $this->notifyDecision($status);
        }
    }

    private function notifyDecision(string $status): void
    {
        $player = $this->user;
        if (! $player) {
            return;
        }
        $types = array_map(fn (string $s) => 'notifications.application_'.$s, self::NOTIFIED_STATUSES);
        $lastType = DatabaseNotification::query()
            ->whereMorphedTo('notifiable', $player)
            ->whereIn('type', $types)
            ->where('data->application_id', $this->id)
            ->latest()->latest('id')
            ->value('type');
        if ($lastType === 'notifications.application_'.$status) {
            return;
        }
        if ($lastType !== null) {
            // A change of mind (e.g. declined -> trial offered) leaves one bell: the old unread ones go.
            DatabaseNotification::query()
                ->whereIn('type', $types)
                ->where('data->application_id', $this->id)
                ->whereNull('read_at')
                ->delete();
        }
        $recipients = collect([$player])->concat($player->guardians()->wherePivotNotNull('consent_at')->get());
        Notification::send($recipients, new ApplicationStatusChanged($this));
    }

    /** Applications a user may see: their own, their wards', their clubs' offers'; admins see all. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->isAdmin()) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($user) {
            $q->where('user_id', $user->id)
                ->orWhereIn('user_id', Guardian::where('guardian_user_id', $user->id)->whereNotNull('consent_at')->select('minor_user_id'))
                ->orWhereIn('offer_id', Offer::whereIn('club_id', ClubMember::where('user_id', $user->id)->select('club_id'))->select('id'));
        });
    }
}
