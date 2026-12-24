<?php

namespace App\Notifications;

use App\Models\Offer;
use App\Models\User;
use App\Services\TypedText;
use Illuminate\Notifications\Notification;

/**
 * Administration part 2b (decisions.md 2026-12-24): the Contactfoot team removed an offer (Offer::remove, from
 * Administration › Reports). Every player who applied gets a bell (removed), and their consented guardians one naming the
 * child (ward_removed, with ward_id so it goes when the link ends or the child's account is erased); back / ward_back when
 * the team put a removed offer back on the board (putBack, also an Undo, B240). Never the reason:
 * that one is for the club's staff (AdminDecisionNotice offer_removed). The bell links the offer (offer_id): applicants
 * and their guardians still see its card, read-only (OfferPolicy::view).
 * Params: what (the position or offer type as a translation key the bell translates), club; name for a guardian.
 */
class OfferRemovedNotice extends Notification
{
    public const KINDS = ['removed', 'ward_removed', 'back', 'ward_back'];

    public function __construct(public string $kind, public Offer $offer, public ?User $ward = null) {}

    public static function typeFor(string $kind): string
    {
        return 'notifications.offer_'.$kind;
    }

    /** @return list<string> */
    public static function wardTypes(): array
    {
        return [self::typeFor('ward_removed'), self::typeFor('ward_back')];
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function databaseType(object $notifiable): string
    {
        return self::typeFor($this->kind);
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        $params = [
            'what' => filled($this->offer->position) ? 'positions.'.$this->offer->position : 'offer_types.'.$this->offer->type,
            'club' => TypedText::clean($this->offer->club?->name),
        ];
        if ($this->ward) {
            $params['name'] = TypedText::clean($this->ward->playerProfile?->name ?: $this->ward->name);
        }

        return array_filter([
            'key' => self::typeFor($this->kind),
            'params' => $params,
            'offer_id' => $this->offer->id,
            'ward_id' => $this->ward?->id,
        ], fn ($v) => $v !== null);
    }
}
