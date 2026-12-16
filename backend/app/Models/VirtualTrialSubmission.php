<?php

namespace App\Models;

use App\Exceptions\TrialActionRefused;
use App\Models\Concerns\ValidatesCodes;
use App\Notifications\TrialSubmissionReceived;
use App\Notifications\TrialSubmissionReviewed;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Notification;

/**
 * One player's answer to one virtual trial (unique trial + player, also in the database).
 * status: draft (the player is adding videos, the club cannot see it) | sent | seen | shortlisted | declined.
 *
 * Same rules as Application::submit(): players only, open trial, a date of birth, and a consented
 * guardian for under-18s (User::trialBlockReason, checked on every insert and on send). Videos are the
 * player's own media: the club watches them through MediaPolicy (a minor's media is never public).
 * Club decisions go to the player and to their guardians (bell).
 */
class VirtualTrialSubmission extends Model
{
    use ValidatesCodes;

    /** Statuses a club may set. */
    public const CLUB_STATUSES = ['seen', 'shortlisted', 'declined'];

    protected $fillable = ['virtual_trial_id', 'user_id'];

    protected array $codeFields = ['status' => 'trial_submission_statuses'];

    protected $attributes = ['status' => 'draft'];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime', 'status_changed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(function (VirtualTrialSubmission $submission) {
            $user = User::find($submission->user_id);
            $trial = VirtualTrial::find($submission->virtual_trial_id);
            if (! $user || ! $trial) {
                throw new TrialActionRefused('trial_closed');
            }
            if ($reason = $user->trialBlockReason($trial)) {
                throw new TrialActionRefused($reason);
            }
        });
    }

    public function trial(): BelongsTo
    {
        return $this->belongsTo(VirtualTrial::class, 'virtual_trial_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function videos(): HasMany
    {
        return $this->hasMany(VirtualTrialVideo::class);
    }

    /** The player's draft for this trial (created on the first video). @throws TrialActionRefused */
    public static function draftFor(User $user, VirtualTrial $trial): self
    {
        $existing = static::where('virtual_trial_id', $trial->id)->where('user_id', $user->id)->first();
        if ($existing) {
            if ($existing->status !== 'draft') {
                throw new TrialActionRefused('already_sent');
            }
            if ($reason = $user->trialBlockReason($trial)) {
                throw new TrialActionRefused($reason);
            }

            return $existing;
        }

        return static::create(['virtual_trial_id' => $trial->id, 'user_id' => $user->id]);
    }

    /** Puts one of the player's own videos on a drill (replaces the one there). @throws TrialActionRefused */
    public function attach(string $drill, Media $media): void
    {
        $this->requireDraft();
        if (! in_array($drill, (array) $this->trial->drills, true)) {
            throw new TrialActionRefused('not_a_drill');
        }
        if ($media->user_id !== $this->user_id || $media->kind !== 'video') {
            throw new TrialActionRefused('media_not_owned');
        }
        $this->videos()->updateOrCreate(['drill' => $drill], ['media_id' => $media->id]);
    }

    /** @throws TrialActionRefused */
    public function detach(string $drill): void
    {
        $this->requireDraft();
        $this->videos()->where('drill', $drill)->delete();
    }

    /** Drill codes that have a video. @return list<string> */
    public function doneDrills(): array
    {
        return $this->videos()->whereNotNull('media_id')->pluck('drill')->all();
    }

    /** Sends the trial to the club: every drill needs a video. @throws TrialActionRefused */
    public function send(): void
    {
        $this->requireDraft();
        $trial = $this->trial;
        if ($reason = $this->user->trialBlockReason($trial)) {
            throw new TrialActionRefused($reason);
        }
        if (array_diff((array) $trial->drills, $this->doneDrills()) !== []) {
            throw new TrialActionRefused('videos_missing');
        }
        $this->forceFill(['status' => 'sent', 'sent_at' => now(), 'status_changed_at' => now()])->save();
        Notification::send($trial->club?->members ?? [], new TrialSubmissionReceived($this));
    }

    /** Club decision (seen, shortlisted, declined); the player and their guardians get a bell notification. */
    public function review(string $status): void
    {
        if ($this->status === 'draft' || ! in_array($status, self::CLUB_STATUSES, true) || $this->status === $status) {
            return;
        }
        $this->forceFill(['status' => $status, 'status_changed_at' => now()])->save();
        if ($status !== 'seen') {
            $this->notifyDecision($status);
        }
    }

    /**
     * Bell for a club decision (B41): once per decision. Setting the same decision again (e.g. shortlisted →
     * seen → shortlisted) sends nothing; a change (shortlisted ↔ declined) sends one update and removes the
     * still-unread bell of the old decision, so a mis-click in the club's select leaves a single bell.
     * Clubs' replies about a minor go to the guardian too (requirements: players under 18).
     */
    private function notifyDecision(string $status): void
    {
        $player = $this->user;
        $types = ['notifications.trial_shortlisted', 'notifications.trial_declined'];
        $lastType = DatabaseNotification::query()
            ->whereMorphedTo('notifiable', $player)
            ->whereIn('type', $types)
            ->where('data->submission_id', $this->id)
            ->latest()->latest('id')
            ->value('type');
        if ($lastType === 'notifications.trial_'.$status) {
            return;
        }

        $recipients = collect([$player])->concat($player->guardians()->wherePivotNotNull('consent_at')->get());
        if ($lastType !== null) {
            DatabaseNotification::query()
                ->whereIn('type', $types)
                ->where('data->submission_id', $this->id)
                ->whereNull('read_at')
                ->delete();
        }
        Notification::send($recipients, new TrialSubmissionReviewed($this));
    }

    private function requireDraft(): void
    {
        if ($this->status !== 'draft') {
            throw new TrialActionRefused('already_sent');
        }
    }
}
