<?php

namespace App\Policies;

use App\Models\Club;
use App\Models\Guardian;
use App\Models\Offer;
use App\Models\User;

class OfferPolicy
{
    /**
     * Live offers are public (rules re-checked). Otherwise (draft, hidden, removed, closed, club not
     * verified) only: the club's members, admins, users who applied to it and the guardians of a
     * ward who applied (read-only, for the application tracker; B9). Lists still use publiclyVisible().
     */
    public function view(?User $user, Offer $offer): bool
    {
        // A web offer (decisions.md 2026-12-31) as the board shows it: never to players under 18 or without a date of
        // birth. It has no club and nobody applies to it, so otherwise only the team sees it.
        if ($offer->isPubliclyVisible($user)) {
            return true;
        }
        if (! $user || $offer->isWebOffer()) {
            return (bool) $user?->isActiveAdmin();
        }

        return $user->isActiveAdmin()
            || $user->isMemberOf($offer->club_id)
            || $offer->applications()->where('user_id', $user->id)->exists()
            || $offer->applications()->whereIn('user_id', Guardian::counting()
                ->where('guardian_user_id', $user->id)->select('minor_user_id'))->exists();
    }

    /** A club member may write drafts even while the club is pending; publishing needs verification. */
    public function create(User $user, Club $club): bool
    {
        return ! $user->isSuspended() && $user->isMemberOf($club);
    }

    public function update(User $user, Offer $offer): bool
    {
        return ! $user->isSuspended() && $user->isMemberOf($offer->club_id) && $offer->status !== 'removed';
    }

    public function publish(User $user, Offer $offer): bool
    {
        return $this->update($user, $offer) && $offer->canBePublished();
    }

    public function delete(User $user, Offer $offer): bool
    {
        return $user->isMemberOf($offer->club_id) || $user->isActiveAdmin();
    }

    /** Hide or remove an offer (moderation): admins only. */
    public function moderate(User $user, Offer $offer): bool
    {
        return $user->isActiveAdmin();
    }

    /** View the applicants of an offer: its club's members (admins too). */
    public function viewApplications(User $user, Offer $offer): bool
    {
        return $user->isActiveAdmin() || $user->isMemberOf($offer->club_id);
    }
}
