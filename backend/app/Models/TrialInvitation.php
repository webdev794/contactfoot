<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Invite to trial" (Network › For clubs, forclubsinvite_popup.png): a verified club invites a player to a trial on a
 * date. The invitation is sent as a message in My space › Messages, so Messages' safety rules apply
 * (App\Models\Conversation, B50): an under-18 is invited only with a consented guardian, who gets a copy of the
 * conversation and the bell; a player without a date of birth can't be invited. The player and guardians get the
 * Messages bell. One conversation per club and player: the first invitation opens it (context: that invitation)
 * unless a direct club–player conversation exists; later invitations are new messages in it (message_id: the
 * message carrying this invitation's date). A blocked conversation refuses new invitations. Send only through send().
 */
class TrialInvitation extends Model
{
    /** Furthest trial date accepted, in days from today. */
    public const MAX_DAYS_AHEAD = 730;

    protected $fillable = ['club_id', 'player_user_id', 'invited_by', 'trial_date', 'message', 'conversation_id', 'message_id'];

    protected function casts(): array
    {
        return ['trial_date' => 'date'];
    }

    public function club(): BelongsTo
    {
        return $this->belongsTo(Club::class);
    }

    public function player(): BelongsTo
    {
        return $this->belongsTo(User::class, 'player_user_id');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /**
     * Why $by (a member of $club) may not invite $player now, null when allowed. Translation keys: clubs.errors.*
     * (not_verified, already_invited) or messages.errors.* (Conversation::clubBlockReason: suspended, unavailable,
     * no_birth_date, guardian_required...; blocked: the club–player conversation is blocked). $date: also refuse a
     * second invitation for the same day.
     */
    public static function blockReason(Club $club, User $player, User $by, ?CarbonInterface $date = null): ?string
    {
        if (! $club->isVerified() || ! $by->isMemberOf($club) || ! $by->isClub()) {
            return 'clubs.errors.not_verified';
        }
        if (! $player->isPlayer()) {
            return 'messages.errors.unavailable';
        }
        if ($reason = Conversation::clubBlockReason($club, $player, $by)) {
            return 'messages.errors.'.$reason;
        }
        if (self::conversationFor($club, $player)?->isBlocked()) {
            return 'messages.errors.blocked';
        }
        if ($date && self::where('club_id', $club->id)->where('player_user_id', $player->id)
            ->whereDate('trial_date', $date->toDateString())->exists()) {
            return 'clubs.errors.already_invited';
        }

        return null;
    }

    /** Stores the invitation and sends it in Messages (check blockReason() first). */
    public static function send(Club $club, User $player, User $by, CarbonInterface $date, string $message): self
    {
        return DB::transaction(function () use ($club, $player, $by, $date, $message) {
            $invitation = self::create([
                'club_id' => $club->id, 'player_user_id' => $player->id, 'invited_by' => $by->id,
                'trial_date' => $date->toDateString(), 'message' => $message,
            ]);
            $conversation = self::conversationFor($club, $player);
            if ($conversation) {
                // Staff who joined the club since, and guardians linked since, get it too.
                $conversation->syncParticipants();
            } else {
                $conversation = Conversation::openWithClub($club, $player, $by, $invitation);
            }
            $conversation->load('participants.user', 'club');
            // Messages' rules again on the conversation itself (blocked, consent withdrawn, club unverified...).
            if ($reason = $conversation->sendBlockReason($by)) {
                throw ValidationException::withMessages(['invite' => 'messages.errors.'.$reason]);
            }
            $sent = $conversation->send($by, $message);
            $invitation->forceFill(['conversation_id' => $conversation->id, 'message_id' => $sent->id])->save();

            return $invitation;
        });
    }

    /**
     * The club–player conversation invitations go to: the latest one between $club and $player (as the person) that
     * is direct or about an invitation (not those about an application or a virtual trial). Null: none yet.
     */
    public static function conversationFor(Club $club, User $player): ?Conversation
    {
        return Conversation::where('club_id', $club->id)
            ->where(fn (Builder $q) => $q->whereNull('context_type')->orWhere('context_type', (new self)->getMorphClass()))
            ->whereHas('participants', fn (Builder $q) => $q->where('user_id', $player->id)->where('role', ConversationParticipant::PERSON))
            ->orderByDesc('id')
            ->first();
    }
}
