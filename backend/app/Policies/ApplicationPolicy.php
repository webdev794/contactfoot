<?php

namespace App\Policies;

use App\Models\Application;
use App\Models\Offer;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/** Club members see only applications to their own club's offers. For lists use Application::visibleTo($user). */
class ApplicationPolicy
{
    public function view(User $user, Application $application): bool
    {
        return $user->isActiveAdmin()
            || $application->user_id === $user->id
            || $user->isGuardianOf($application->user)
            || $user->isMemberOf($application->offer->club_id);
    }

    /** Usage: Gate::inspect('create', [Application::class, $offer]) -> Response with the reason code as message. */
    public function create(User $user, Offer $offer): Response
    {
        $reason = $user->applyBlockReason($offer);

        return $reason === null ? Response::allow() : Response::deny($reason, $reason);
    }

    /** Move through the pipeline (seen, trial offered, declined...): members of the offer's club. */
    public function updateStatus(User $user, Application $application): bool
    {
        return ! $user->isSuspended() && $user->isMemberOf($application->offer->club_id);
    }

    /** The applicant withdraws (deletes) their own application. */
    public function delete(User $user, Application $application): bool
    {
        return $application->user_id === $user->id;
    }
}
