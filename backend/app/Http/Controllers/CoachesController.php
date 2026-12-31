<?php

namespace App\Http\Controllers;

use App\Models\CoachCareerEntry;
use App\Models\CoachProfile;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\Codes;
use App\Services\DirectoryPages;
use App\Services\OfferBoard;
use App\Services\ProfilePhoto;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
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
 * Paging (decisions.md 2026-12-31 "Directories: paging past 300 profiles"): the first 300 coaches come with the page as
 * before; "Show more" loads the next ones (more(): JSON, the page's filters done here, App\Services\DirectoryPages).
 */
class CoachesController extends Controller
{
    /** Most career entries sent per coach (the latest first; the card says how many there are in all). */
    public const MAX_CAREER_SHOWN = 10;

    public function show(Request $request): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        $all = $this->directory();
        ['rows' => $first, 'more' => $more] = DirectoryPages::slice($all, null, DirectoryPages::FIRST_PAGE, fn () => true);

        $own = $user?->isCoach() ? $user->coachProfile()->first() : null;

        return Inertia::render('coaches/index', [
            'stats' => OfferBoard::heroStats(),
            'coaches' => $this->cards($first, $user),
            // Where "Show more" goes on (the position of the last coach sent), null when every coach is on the page.
            'more' => $more,
            // The filters' option lists with their counts over the whole directory, not only this page.
            'facets' => [
                'countries' => DirectoryPages::counts($all, fn (CoachProfile $c) => [self::country($c)]),
                'specialities' => DirectoryPages::counts($all, fn (CoachProfile $c) => [$c->speciality]),
                'licences' => DirectoryPages::counts($all, fn (CoachProfile $c) => [self::licenceLevel($c->declared_licence)]),
                'availability' => DirectoryPages::counts($all, fn (CoachProfile $c) => [$c->availability_status]),
                'languages' => DirectoryPages::counts($all, fn (CoachProfile $c) => $c->languages ?? []),
            ],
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
            // teamHidden: hidden by the Contactfoot team after a report (decisions.md 2026-12-31), with the reason it gave.
            'myProfile' => $own ? ['listed' => (bool) $own->listed, 'minor' => $own->isMinor(), 'teamHidden' => $own->teamHidden()] : null,
            'options' => [
                'specialities' => Codes::positionsFor('coach'),
                'availability' => Codes::list('coach_availability'),
                'maxMessage' => Message::MAX_LENGTH,
            ],
        ]);
    }

    /**
     * "Show more" (JSON): the next coaches after the cursor `after` that pass the page's filters (country, speciality,
     * licence level, availability, language and the search words), in the directory's order. Same rules as the first
     * page for every viewer (listed, coach account not suspended, not under 18; photos as this viewer may see them).
     */
    public function more(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        $after = DirectoryPages::after($request, 2);
        $filters = $request->validate([
            'country' => ['nullable', 'string', Codes::rule('countries')],
            'speciality' => ['nullable', 'string', Rule::in(Codes::positionsFor('coach'))],
            'licence' => ['nullable', 'string', 'max:200'],
            'availability' => ['nullable', 'string', Codes::rule('coach_availability')],
            'language' => ['nullable', 'string', Codes::rule('languages')],
        ]);
        $words = DirectoryPages::words($request, ['countries' => 'countries', 'positions' => 'positions', 'languages' => 'languages']);

        $all = $this->directory();
        // The search reads the clubs of the career entries on the cards (the latest MAX_CAREER_SHOWN), as the page does.
        $clubs = $words === [] ? [] : $this->careerClubs(array_map(fn (CoachProfile $c) => $c->id, array_values($all)));
        $keep = function (CoachProfile $c) use ($filters, $words, $clubs): bool {
            if (($filters['country'] ?? null) && self::country($c) !== $filters['country']) {
                return false;
            }
            if (($filters['speciality'] ?? null) && $c->speciality !== $filters['speciality']) {
                return false;
            }
            if (($filters['licence'] ?? null) !== null && $filters['licence'] !== '' && self::licenceLevel($c->declared_licence) !== $filters['licence']) {
                return false;
            }
            if (($filters['availability'] ?? null) && $c->availability_status !== $filters['availability']) {
                return false;
            }
            if (($filters['language'] ?? null) && ! in_array($filters['language'], $c->languages ?? [], true)) {
                return false;
            }
            if ($words === []) {
                return true;
            }
            $text = DirectoryPages::fold(implode(' ', array_filter([$c->displayName(), $c->declared_licence, $c->current_club, ...($clubs[$c->id] ?? [])])));

            return DirectoryPages::matchesWords($words, $text, [
                'countries' => array_filter([self::country($c)]),
                'positions' => array_filter([$c->speciality]),
                'languages' => $c->languages ?? [],
            ]);
        };
        ['rows' => $rows, 'more' => $more] = DirectoryPages::slice($all, $after, DirectoryPages::PAGE, $keep);

        return response()->json(['items' => $this->cards($rows, $user), 'more' => $more]);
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

    /**
     * Every coach in the directory by position (App\Services\DirectoryPages), without their career yet: licences
     * checked by Contactfoot first and licences the team could not confirm last (Administration), available coaches
     * first, then the name (the order the page always had).
     *
     * @return array<string, CoachProfile>
     */
    private function directory(): array
    {
        $rows = [];
        foreach (CoachProfile::inDirectory()->with('user:id,name')->get() as $c) {
            $rows[self::position($c)] = $c;
        }

        return $rows;
    }

    private static function position(CoachProfile $c): string
    {
        return DirectoryPages::position(self::checkRank($c).($c->availability_status === 'available' ? '0' : '1'), $c->displayName(), $c->user_id);
    }

    /**
     * The cards of one page, with their career, diplomas count and photos loaded for these coaches only.
     *
     * @param  list<CoachProfile>  $rows
     * @return list<array<string, mixed>>
     */
    private function cards(array $rows, ?User $user): array
    {
        $coaches = (new Collection($rows))->load('careerEntries')
            // Coach CV: diplomas checked by the Contactfoot team (a count only, never the diplomas or their documents).
            ->loadCount(['diplomas as verified_diplomas_count' => fn ($q) => $q->where('status', 'verified')]);
        // Profile photos as this viewer may see them (guests: only public ones of adults), one batch for the page.
        $photos = ProfilePhoto::urlsFor($coaches->pluck('user_id'), $user, ProfilePhoto::SMALL);

        return $coaches->map(fn (CoachProfile $c) => $this->cardData($c) + [
            'photo' => $photos[$c->user_id] ?? null,
            // The coach's place in the directory's order (merging "Show more" pages in the browser).
            'pos' => self::position($c),
        ])->values()->all();
    }

    /**
     * The clubs of each coach's career entries shown on the card (the latest MAX_CAREER_SHOWN), by profile id.
     *
     * @param  list<int>  $profileIds
     * @return array<int, list<string>>
     */
    private function careerClubs(array $profileIds): array
    {
        $clubs = [];
        foreach (array_chunk($profileIds, 500) as $ids) {
            foreach (CoachCareerEntry::whereIn('coach_profile_id', $ids)->inCareerOrder()->get(['id', 'coach_profile_id', 'club_name']) as $e) {
                if (count($clubs[$e->coach_profile_id] ?? []) < self::MAX_CAREER_SHOWN) {
                    $clubs[$e->coach_profile_id][] = (string) $e->club_name;
                }
            }
        }

        return $clubs;
    }

    /** The country on the card: where the coach lives, else where they come from. */
    private static function country(CoachProfile $c): ?string
    {
        return $c->residence_country ?? $c->origin_country;
    }

    /** "caf  b" and "CAF B" are one licence level in the filter (as licenceLevel() of pages/coaches/index.tsx). */
    public static function licenceLevel(?string $licence): string
    {
        $spaced = preg_replace('/[\s\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]+/u', ' ', (string) $licence);

        return mb_strtoupper(trim(is_string($spaced) ? $spaced : (string) $licence), 'UTF-8');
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
