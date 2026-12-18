<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * "Book" on Network › Photographers (photographer_popup1/2.png): a booking request (service, match date, venue) sent
 * as a message in My space › Messages, so Messages' safety rules apply (App\Models\Conversation, B50): under-18s and
 * players without a date of birth can't book (they ask a parent or guardian, who books from their own account);
 * club staff book for their club (the club's conversation with the photographer, as messages.contact). One
 * conversation per booker and photographer: later requests are new messages in it (message_id: the message carrying
 * this request, shown with its details). No payment: the photographer replies with a quote in Messages.
 * Send only through send(), after blockReason().
 */
class PhotoBooking extends Model
{
    /** Furthest match date accepted, in days from today. */
    public const MAX_DAYS_AHEAD = 365;

    protected $fillable = ['photographer_user_id', 'requester_user_id', 'club_id', 'service', 'match_date', 'venue', 'conversation_id', 'message_id'];

    protected function casts(): array
    {
        return ['match_date' => 'date'];
    }

    public function photographer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'photographer_user_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_user_id');
    }

    public function club(): BelongsTo
    {
        return $this->belongsTo(Club::class);
    }

    /** The club a club/academy account books for (as messages.contact: a verified one first), null for others. */
    public static function clubOf(User $by): ?Club
    {
        return $by->isClub() ? $by->clubs()->where('verification_status', 'verified')->first() ?? $by->clubs()->first() : null;
    }

    /**
     * Why $by may not send a booking request to $photographer now, null when allowed. Translation keys:
     * photographers.errors.* (own, minor, already_requested) or messages.errors.* (suspended, clubs_only, unavailable,
     * blocked...). $date and $service: also refuse the same request twice.
     */
    public static function blockReason(User $by, User $photographer, ?CarbonInterface $date = null, ?string $service = null): ?string
    {
        if ($by->isSuspended()) {
            return 'messages.errors.suspended';
        }
        if ($by->is($photographer)) {
            return 'photographers.errors.own';
        }
        // B50: protected users never talk person to person with an adult other than a verified club. A consented
        // guardian without a date of birth is not protected (Q19): they book for their child from their own account.
        if (Conversation::isProtected($by)) {
            return $by->isMinor() ? 'photographers.errors.minor' : 'messages.errors.clubs_only';
        }
        $club = self::clubOf($by);
        $reason = $club ? Conversation::clubBlockReason($club, $photographer, $by) : Conversation::directBlockReason($by, $photographer);
        if ($reason) {
            return 'messages.errors.'.$reason;
        }
        if (self::conversationFor($by, $photographer)?->isBlocked()) {
            return 'messages.errors.blocked';
        }
        if ($date && $service && self::query()->where('photographer_user_id', $photographer->id)
            ->when($club, fn (Builder $q) => $q->where('club_id', $club->id), fn (Builder $q) => $q->whereNull('club_id')->where('requester_user_id', $by->id))
            ->where('service', $service)->whereDate('match_date', $date->toDateString())->exists()) {
            return 'photographers.errors.already_requested';
        }

        return null;
    }

    /** Stores the request and sends it in Messages (check blockReason() first). */
    public static function send(User $by, User $photographer, string $service, CarbonInterface $date, string $venue, string $message): self
    {
        return DB::transaction(function () use ($by, $photographer, $service, $date, $venue, $message) {
            $club = self::clubOf($by);
            $booking = self::create([
                'photographer_user_id' => $photographer->id, 'requester_user_id' => $by->id, 'club_id' => $club?->id,
                'service' => $service, 'match_date' => $date->toDateString(), 'venue' => $venue,
            ]);
            $conversation = $club ? Conversation::openWithClub($club, $photographer, $by) : Conversation::openDirect($by, $photographer);
            $conversation->load('participants.user', 'club');
            // Messages' rules again on the conversation itself (blocked, the other side left...).
            if ($reason = $conversation->sendBlockReason($by)) {
                throw ValidationException::withMessages(['book' => 'messages.errors.'.$reason]);
            }
            $sent = $conversation->send($by, $message);
            $booking->forceFill(['conversation_id' => $conversation->id, 'message_id' => $sent->id])->save();

            return $booking;
        });
    }

    /** The existing conversation booking requests from $by to $photographer go to (direct, or the club's), if any. */
    public static function conversationFor(User $by, User $photographer): ?Conversation
    {
        $club = self::clubOf($by);
        $person = fn (int $id) => fn (Builder $q) => $q->where('user_id', $id)->where('role', ConversationParticipant::PERSON);

        return Conversation::query()->whereNull('context_type')
            ->when($club,
                fn (Builder $q) => $q->where('club_id', $club->id)->whereHas('participants', $person($photographer->id)),
                fn (Builder $q) => $q->whereNull('club_id')->whereHas('participants', $person($by->id))->whereHas('participants', $person($photographer->id)))
            ->orderByDesc('id')
            ->first();
    }
}
