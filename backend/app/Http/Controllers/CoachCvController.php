<?php

namespace App\Http\Controllers;

use App\Models\CoachCareerEntry;
use App\Models\CoachDiploma;
use App\Models\CoachProfile;
use App\Models\Media;
use App\Models\User;
use App\Services\ProfilePhoto;
use App\Services\TypedText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Coach CV (Plans' Coach Pro feature "Coach CV and verified diplomas", free for now; decisions.md 2026-12-30), built
 * like the player card. On My passport a coach 18 or over (by date of birth) turns sharing on: the public link
 * /cv/{token}; a new link replaces the token (the old one answers 404 at once); turning sharing off removes it. The page
 * (guests too) shows only: the shown name, the photo when public by the Media rules, the current role, speciality,
 * countries and languages, the main licence with the team's check state, the VERIFIED diplomas (title, issuer, year;
 * never a document) and the coaching history with each entry's level. Never email, phone, the date of birth or an age,
 * documents, refused or waiting diplomas, ids. Link previews (Open Graph, noindex) as the player card's.
 * Texts: scripts/i18n/specs/69q-coach-cv.json; link previews: lang/<locale>/card.php (cv_*).
 */
class CoachCvController extends Controller
{
    /** At most this many career entries on a CV (current roles first, then the latest years). */
    public const MAX_ENTRIES = 20;

    public function share(Request $request): RedirectResponse
    {
        $this->shareable($request)->shareCv();

        return back();
    }

    public function renew(Request $request): RedirectResponse
    {
        $this->shareable($request)->newCvLink();

        return back();
    }

    /** Sharing off: always allowed to the coach (also under 18 or suspended). */
    public function stop(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->isCoach(), 403);
        $user->coachProfile()->first()?->stopSharingCv();

        return back();
    }

    public function show(Request $request, string $token): Response
    {
        $profile = CoachProfile::findCv($token);
        abort_if($profile === null, 404);
        /** @var User|null $viewer */
        $viewer = $request->user();
        $cv = $this->cv($profile, $token);

        return Inertia::render('coach-cv/show', [
            'cv' => $cv,
            'viewer' => $viewer === null ? 'guest' : ($viewer->id === $profile->user_id ? 'owner' : 'member'),
        ])->withViewData(['shareMeta' => $this->meta($cv, $token, PlayerCardController::previewLocaleFor($request, $profile->user))])
            ->toResponse($request)
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    /** The CV's photo: the coach's current photo when public by the Media rules, else 404. */
    public function photo(string $token): Response
    {
        $profile = CoachProfile::findCv($token);
        $photo = $profile ? $this->publicPhoto($profile) : null;
        abort_if($photo === null, 404);

        return Storage::disk('local')->response($photo->file_path, null, [
            'Cache-Control' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    /** Why the coach can't share a CV now (suspended, no_profile, no_dob, minor), or null. */
    public static function blockReason(User $user, ?CoachProfile $profile): ?string
    {
        return match (true) {
            $user->isSuspended() => 'suspended',
            $profile === null => 'no_profile',
            // Hidden by the Contactfoot team after a report (decisions.md 2026-12-31): no public CV until shown again.
            $profile->isHiddenByTeam() => 'hidden',
            $profile->date_of_birth === null => 'no_dob',
            ! $profile->canShareCv() => 'minor',
            default => null,
        };
    }

    /** What My passport shows in "Share my Coach CV" (coaches only). */
    public static function ownerData(User $user, ?CoachProfile $profile): array
    {
        $reason = self::blockReason($user, $profile);
        $token = $reason === null ? $profile?->cv_token : null;

        return [
            'block' => $reason,
            'url' => $token ? route('cv.show', ['token' => $token]) : null,
            'since' => $token ? $profile->cv_shared_at?->toDateString() : null,
            // The team's reason, only with block "hidden" (decisions.md 2026-12-31).
            ...($reason === 'hidden' ? ['reason' => $profile->team_hidden_reason] : []),
        ];
    }

    private function shareable(Request $request): CoachProfile
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->isCoach(), 403);
        abort_if($user->isSuspended(), 403);
        $profile = $user->coachProfile()->first();
        $reason = self::blockReason($user, $profile);
        if ($reason !== null) {
            throw ValidationException::withMessages(['cv' => "coach_cv.errors.$reason"]);
        }

        return $profile;
    }

    /** @return array<string, mixed> only the public facts of the CV */
    private function cv(CoachProfile $p, string $token): array
    {
        $photo = $this->publicPhoto($p);
        $entries = $p->careerEntries()->limit(self::MAX_ENTRIES)->get();
        $current = $entries->first(fn (CoachCareerEntry $e) => $e->is_current);
        $licence = TypedText::clean($p->declared_licence);

        return [
            'name' => $p->displayName(),
            'photo' => $photo ? route('cv.photo', ['token' => $token, 'v' => $photo->id]) : null,
            'speciality' => $p->speciality,
            'current_role' => $current ? ['role' => $current->role, 'club' => TypedText::clean($current->club_name)] : null,
            'origin_country' => $p->origin_country,
            'residence_country' => $p->residence_country,
            'languages' => array_values(array_filter((array) ($p->languages ?? []), 'is_string')),
            'availability' => $p->availability_status,
            // The main licence and the team's check (Administration › Verifications): checked, not confirmed or declared.
            'licence' => $licence !== '' ? [
                'name' => $licence,
                'state' => $p->licence_checked_at !== null ? 'checked' : ($p->licence_not_confirmed_at !== null ? 'not_confirmed' : 'declared'),
            ] : null,
            // Verified diplomas only, never the document.
            'diplomas' => $p->diplomas()->where('status', 'verified')->get()
                ->map(fn (CoachDiploma $d) => ['title' => $d->title, 'issuer' => $d->issuer, 'year' => $d->year])->values()->all(),
            'career' => $entries->map(fn (CoachCareerEntry $e) => [...$e->publicData(), 'verification' => $e->verification_level ?? 'declared'])->values()->all(),
            'career_total' => $p->careerEntries()->reorder()->count(),
        ];
    }

    /** The coach's CURRENT profile photo when it is public by the Media rules (never an older row). */
    private function publicPhoto(CoachProfile $p): ?Media
    {
        $photo = ProfilePhoto::of($p->user_id);

        return $photo && Media::publiclyVisible()->whereKey($photo->id)->exists() && Storage::disk('local')->exists($photo->file_path) ? $photo : null;
    }

    /**
     * Link previews: title = name + current role (else the speciality), description = the main licence and the country,
     * image = the public photo, else the site's logo; in $locale (PlayerCardController::previewLocaleFor).
     *
     * @param  array<string, mixed>  $cv
     * @return array<string, string>
     */
    private function meta(array $cv, string $token, string $locale): array
    {
        $code = $cv['current_role']['role'] ?? $cv['speciality'];
        $role = $code ? __("card.positions.$code", [], $locale) : null;
        $role = $role === "card.positions.$code" ? null : $role;
        $country = PlayerCardController::countryName($cv['residence_country'] ?? $cv['origin_country'], $locale);
        $description = implode(' · ', array_filter([$cv['licence']['name'] ?? null, $country]));

        return [
            'title' => $role ? __('card.title', ['name' => $cv['name'], 'position' => $role], $locale) : $cv['name'],
            'description' => $description !== '' ? $description : __('card.cv_description', [], $locale),
            'image' => $cv['photo'] ?? url('images/contactfoot-card.png'),
            'url' => route('cv.show', ['token' => $token]),
            'locale' => str_replace('-', '_', $locale),
        ];
    }
}
