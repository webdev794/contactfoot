<?php

namespace App\Http\Controllers;

use App\Models\CoachCareerEntry;
use App\Models\CoachProfile;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\Codes;
use App\Services\OfferBoard;
use App\Services\ProfilePhoto;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Network › Coaches (network_coaches.png; "Message" opens a conversation in Messages: coaches_message.png): public
 * directory of coach accounts whose coach passport (My passport) is listed. Licences are declared by the coaches:
 * "declared, not checked" unless an admin checked it (CoachProfile::markLicenceChecked). "Message" opens a
 * conversation through messages.contact (safety rules in App\Models\Conversation). Under-18 coaches are never shown.
 * Coaches show or hide their own profile here (or in My passport). Errors are translation keys (coaches.errors.*).
 * Each card also shows the coach's coaching career from My career (decisions.md 2026-12-24): the role still held and its
 * club, the number of entries and the latest entries in the card's "Career" section, declared by the coach (no check
 * level is sent: the page only ever says "declared"). Only listed coaches are on the page, so never an under-18's career.
 */
class CoachesController extends Controller
{
    /** Most profiles sent to the page (filtered in the browser). */
    public const MAX_COACHES = 300;

    /** Most career entries sent per coach (the latest first; the card says how many there are in all). */
    public const MAX_CAREER_SHOWN = 10;

    public function show(Request $request): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        $coaches = CoachProfile::inDirectory()->with('user:id,name', 'careerEntries')
            // Coach CV: diplomas checked by the Contactfoot team (a count only, never the diplomas or their documents).
            ->withCount(['diplomas as verified_diplomas_count' => fn ($q) => $q->where('status', 'verified')])
            ->get()
            ->sortBy([
                // Licences checked by Contactfoot first, licences the team could not confirm last (Administration).
                fn (CoachProfile $a, CoachProfile $b) => self::checkRank($a) <=> self::checkRank($b),
                fn (CoachProfile $a, CoachProfile $b) => ($b->availability_status === 'available') <=> ($a->availability_status === 'available'),
                fn (CoachProfile $a, CoachProfile $b) => strcasecmp($a->displayName(), $b->displayName()),
            ])
            ->take(self::MAX_COACHES);
        // Profile photos as this viewer may see them (guests: only public ones of adults), one batch for the page.
        $photos = ProfilePhoto::urlsFor($coaches->pluck('user_id'), $user, ProfilePhoto::SMALL);
        $coaches = $coaches->map(fn (CoachProfile $c) => $this->cardData($c) + ['photo' => $photos[$c->user_id] ?? null])->values();

        $own = $user?->isCoach() ? $user->coachProfile()->first() : null;

        return Inertia::render('coaches/index', [
            'stats' => OfferBoard::heroStats(),
            'coaches' => $coaches,
            'viewer' => [
                'id' => $user?->id,
                'isCoach' => (bool) $user?->isCoach(),
                // Why this account can't write to a coach at all (shown in the Message popup); the server checks again.
                'contactBlock' => match (true) {
                    $user === null => null,
                    $user->isSuspended() => 'suspended',
                    Conversation::isProtected($user) => 'clubs_only',
                    default => null,
                },
            ],
            'myProfile' => $own ? ['listed' => (bool) $own->listed, 'minor' => $own->isMinor()] : null,
            'options' => [
                'specialities' => Codes::positionsFor('coach'),
                'availability' => Codes::list('coach_availability'),
                'maxMessage' => Message::MAX_LENGTH,
            ],
        ]);
    }

    /** A coach shows or hides their own coach passport in the directory (also possible in My passport). */
    public function listing(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->isCoach(), 403);
        abort_if($user->isSuspended(), 403);
        $data = $request->validate(['listed' => ['required', 'boolean']], ['listed.*' => 'coaches.errors.invalid']);

        $profile = $user->coachProfile()->first();
        if ($profile === null) {
            throw ValidationException::withMessages(['listed' => 'coaches.errors.no_profile']);
        }
        if ($data['listed'] && $profile->isMinor()) {
            throw ValidationException::withMessages(['listed' => 'coaches.errors.minor']);
        }
        $profile->listed = (bool) $data['listed'];
        $profile->save();

        return to_route('coaches');
    }

    /** @return array<string, mixed> what the directory shows of a coach (all declared by the coach) */
    private function cardData(CoachProfile $c): array
    {
        // My career (coaches): the role still held (the latest started, careerEntries' order) and the latest entries.
        $now = $c->careerEntries->firstWhere('is_current', true);

        return [
            'id' => $c->user_id,
            // One rule for the name on the cards (CoachProfile::displayName, re-opened B148).
            'name' => $c->displayName(),
            'country' => $c->residence_country ?? $c->origin_country,
            'licence' => $c->declared_licence,
            'licence_checked' => $c->licence_checked_at !== null,
            // The Contactfoot team could not confirm the licence (Administration page).
            'licence_not_confirmed' => $c->licence_not_confirmed_at !== null,
            'speciality' => $c->speciality,
            'languages' => $c->languages ?? [],
            'availability_status' => $c->availability_status,
            'availability' => $c->availability,
            'current_club' => $c->current_club,
            'womens_football' => (bool) $c->womens_football,
            'current_role' => $now ? ['role' => $now->role, 'club' => $now->club_name] : null,
            'career_count' => $c->careerEntries->count(),
            // At least one diploma verified by the Contactfoot team: the card's "Verified diplomas" tag.
            'verified_diplomas' => (int) ($c->verified_diplomas_count ?? 0) > 0,
            'career' => $c->careerEntries->take(self::MAX_CAREER_SHOWN)->map(fn (CoachCareerEntry $e) => $e->publicData())->values()->all(),
        ];
    }

    /** Directory order: checked (0), declared (1), not confirmed (2). */
    private static function checkRank(CoachProfile $c): int
    {
        return ['checked' => 0, 'declared' => 1, 'not_confirmed' => 2][$c->checkState()];
    }
}
