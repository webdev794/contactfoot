<?php

namespace App\Http\Controllers;

use App\Models\CoachProfile;
use App\Models\Media;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Services\Codes;
use App\Services\OfferBoard;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * My space › My passport. Each user sees and edits only their own passport: players a PlayerProfile,
 * coaches a CoachProfile (created on first save). Other roles (clubs, admins, agents...) get a message,
 * not a form. Validation errors are translation keys (passport.errors.*) the page translates.
 */
class PassportController extends Controller
{
    /** Completeness items filled in the Edit popup (or the inline country lists): links open the popup. */
    public const FORM_ITEMS = [
        'name', 'position', 'strong_foot', 'date_of_birth', 'height_cm', 'origin_country', 'residence_country',
        'current_club', 'bio', 'speciality', 'declared_licence', 'languages', 'availability',
    ];

    public const MIN_AGE = 8;

    public const MAX_AGE = 80;

    public function show(Request $request): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        $mode = match (true) {
            ! $user => 'guest',
            $user->isPlayer() => 'player',
            $user->isCoach() => 'coach',
            default => 'other',
        };
        $profile = $user ? OfferBoard::ownProfile($user) : null;

        return Inertia::render('passport/index', [
            'stats' => OfferBoard::heroStats(),
            'mode' => $mode,
            'role' => $user?->role,
            'profile' => match (true) {
                $profile instanceof PlayerProfile => $this->playerData($profile),
                $profile instanceof CoachProfile => $this->coachData($profile),
                default => null,
            },
            'completeness' => $profile ? OfferBoard::completeness($profile) : null,
            // All training lessons finished (My space › Training).
            'trainingBadge' => $user && in_array($mode, ['player', 'coach'], true) && $user->hasTrainingBadge(),
            'formItems' => self::FORM_ITEMS,
            'media' => $profile ? $this->media($user) : [],
            'guardian' => $user && in_array($mode, ['player', 'coach'], true) ? [
                'minor' => $user->isMinor(),
                'linked' => $user->hasLinkedGuardian(),
            ] : null,
            // Minors this account is the (consented) guardian of: their passports are theirs to edit.
            'wards' => $user ? $user->countingWards()->pluck('name')->all() : [],
            // Guardian link (Q20): links, invitations sent (child) and received (parent), for players and coaches.
            'guardianPanel' => $user && in_array($mode, ['player', 'coach'], true) ? GuardianController::panel($user) : null,
            'options' => [
                'positions' => Codes::positionsFor($mode === 'coach' ? 'coach' : 'player'),
                'feet' => Codes::list('strong_foot'),
                'sexes' => Codes::list('player_sexes'),
                'languages' => Codes::list('languages'),
                'coachAvailability' => Codes::list('coach_availability'),
                'countries' => array_map(fn ($c) => ['code' => $c['code'], 'continent' => $c['continent']], Codes::entries('countries')),
                'continents' => Codes::list('continents'),
                'minAge' => self::MIN_AGE,
                'maxAge' => self::MAX_AGE,
            ],
            'openEdit' => $request->boolean('edit'),
        ]);
    }

    /** Edit popup: the whole passport. */
    public function update(Request $request): RedirectResponse
    {
        $user = $this->editor($request);
        if ($user->isPlayer()) {
            $profile = $user->playerProfile()->first() ?? new PlayerProfile(['user_id' => $user->id]);
            $data = $this->validatePassport($request, $profile, [
                'name' => ['required', 'string', 'max:100'],
                'position' => ['nullable', 'string', Rule::in(Codes::positionsFor('player'))],
                'strong_foot' => ['nullable', 'string', Codes::rule('strong_foot')],
                // Network › For clubs: men's or women's football (search filter), and whether verified clubs find the passport.
                'sex' => ['nullable', 'string', Codes::rule('player_sexes')],
                'in_talent_search' => ['sometimes', 'boolean'],
                'height_cm' => ['nullable', 'integer', 'between:120,230'],
                'residence_country' => ['nullable', 'string', Codes::rule('countries')],
                'current_club' => ['nullable', 'string', 'max:120'],
                'bio' => ['nullable', 'string', 'max:600'],
                'video_url' => ['nullable', 'string', 'max:500', 'url:http,https'],
            ]);
        } else {
            $profile = $user->coachProfile()->first() ?? new CoachProfile(['user_id' => $user->id]);
            $data = $this->validatePassport($request, $profile, [
                'name' => ['required', 'string', 'max:100'],
                'speciality' => ['nullable', 'string', Rule::in(Codes::positionsFor('coach'))],
                'declared_licence' => ['nullable', 'string', 'max:60'],
                'languages' => ['nullable', 'array', 'max:8'],
                'languages.*' => ['string', 'distinct', Codes::rule('languages')],
                'availability' => ['nullable', 'string', 'max:120'],
                // Network › Coaches: available / currently employed, and whether to appear in the directory.
                'availability_status' => ['nullable', 'string', Codes::rule('coach_availability')],
                'listed' => ['sometimes', 'boolean'],
                // Football › Women's football: "I coach in women's football" (declared).
                'womens_football' => ['sometimes', 'boolean'],
                'origin_country' => ['nullable', 'string', Codes::rule('countries')],
                'residence_country' => ['nullable', 'string', Codes::rule('countries')],
                'current_club' => ['nullable', 'string', 'max:120'],
                'bio' => ['nullable', 'string', 'max:600'],
            ]);
            $data['languages'] = array_values($data['languages'] ?? []) ?: null;
        }

        // Only the validated passport fields: user_id, plan, completeness and the licence check are never
        // taken from the request.
        $profile->fill($data);
        $profile->user_id = $user->id;
        // A player passport saved under 18 also withdraws the "show my contract to clubs" choice (PlayerProfile, B137).
        $profile->save();

        return back();
    }

    /** Player card: country of origin and second nationality, saved as soon as a list changes. */
    public function updateCountries(Request $request): RedirectResponse
    {
        $user = $this->editor($request);
        abort_unless($user->isPlayer(), 403);
        $data = $request->validate([
            'origin_country' => ['nullable', 'string', Codes::rule('countries')],
            'second_nationality' => ['nullable', 'string', Codes::rule('countries'), 'different:origin_country'],
        ], $this->messages());

        $profile = $user->playerProfile()->first() ?? new PlayerProfile(['user_id' => $user->id, 'name' => $user->name]);
        $profile->fill($data);
        // A request may send only one of the two lists: compare with the stored value too.
        if ($profile->second_nationality !== null && $profile->second_nationality === $profile->origin_country) {
            throw ValidationException::withMessages(['second_nationality' => 'passport.errors.same_country']);
        }
        $profile->user_id = $user->id;
        $profile->save();

        return back();
    }

    /** The signed-in player or coach editing their own passport (policies: own profile only). */
    private function editor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->isPlayer() || $user->isCoach(), 403);
        abort_if($user->isSuspended(), 403);
        $profile = OfferBoard::ownProfile($user);
        if ($profile) {
            Gate::authorize('update', $profile);
        }

        return $user;
    }

    /**
     * Date of birth rules shared by both passports, then the role's own fields.
     * - Age is computed from the date of birth (never typed).
     * - Once given, the date of birth cannot be removed (the under-18 rules depend on it).
     * - A minor cannot make themselves an adult by changing it (support/admin task).
     */
    private function validatePassport(Request $request, PlayerProfile|CoachProfile $profile, array $rules): array
    {
        $rules['date_of_birth'] = [
            $profile->date_of_birth ? 'required' : 'nullable',
            'date_format:Y-m-d',
            'before_or_equal:'.today()->subYears(self::MIN_AGE)->toDateString(),
            'after:'.today()->subYears(self::MAX_AGE)->toDateString(),
        ];
        $data = $request->validate($rules, $this->messages());

        if ($profile->isMinor() && ! empty($data['date_of_birth'])
            && Carbon::parse($data['date_of_birth'])->age >= User::ADULT_AGE) {
            throw ValidationException::withMessages(['date_of_birth' => 'passport.errors.minor_locked']);
        }

        return $data;
    }

    /** Error messages are translation keys (resources: scripts/i18n/specs/40-passport.json). */
    private function messages(): array
    {
        return [
            'required' => 'passport.errors.required',
            'date_of_birth.required' => 'passport.errors.dob_keep',
            'max' => 'passport.errors.too_long',
            'in' => 'passport.errors.invalid_choice',
            'languages.*.in' => 'passport.errors.invalid_choice',
            'distinct' => 'passport.errors.invalid_choice',
            'string' => 'passport.errors.invalid',
            'array' => 'passport.errors.invalid',
            'integer' => 'passport.errors.height_range',
            'between' => 'passport.errors.height_range',
            'date_format' => 'passport.errors.invalid_date',
            'date_of_birth.before_or_equal' => 'passport.errors.too_young',
            'date_of_birth.after' => 'passport.errors.too_old',
            'url' => 'passport.errors.invalid_url',
            'different' => 'passport.errors.same_country',
            'boolean' => 'passport.errors.invalid',
        ];
    }

    private function playerData(PlayerProfile $p): array
    {
        return [
            'name' => $p->name,
            'position' => $p->position,
            'strong_foot' => $p->strong_foot,
            'date_of_birth' => $p->date_of_birth?->toDateString(),
            'age' => $p->age,
            'height_cm' => $p->height_cm,
            'origin_country' => $p->origin_country,
            'second_nationality' => $p->second_nationality,
            'residence_country' => $p->residence_country,
            'current_club' => $p->current_club,
            'bio' => $p->bio,
            'video_url' => $p->video_url,
            'sex' => $p->sex,
            'in_talent_search' => (bool) $p->in_talent_search,
            'is_minor' => $p->isMinor(),
            // Q18: an under-18 appears in Network › For clubs only once a guardian has given consent.
            'has_guardian' => (bool) $p->user?->hasLinkedGuardian(),
        ];
    }

    private function coachData(CoachProfile $c): array
    {
        return [
            'name' => $c->name,
            'speciality' => $c->speciality,
            'declared_licence' => $c->declared_licence,
            'licence_checked' => $c->licence_checked,
            'licence_not_confirmed' => $c->licence_not_confirmed,
            'languages' => $c->languages ?? [],
            'availability' => $c->availability,
            'availability_status' => $c->availability_status,
            'listed' => (bool) $c->listed,
            'womens_football' => (bool) $c->womens_football,
            'date_of_birth' => $c->date_of_birth?->toDateString(),
            'age' => $c->age,
            'origin_country' => $c->origin_country,
            'residence_country' => $c->residence_country,
            'current_club' => $c->current_club,
            'bio' => $c->bio,
            'is_minor' => $c->isMinor(),
        ];
    }

    /** The owner's own media (owner view: every item, with its visibility). */
    private function media(User $user): array
    {
        return Media::where('user_id', $user->id)->latest()->get()
            ->map(fn (Media $m) => [
                'id' => $m->id,
                'kind' => $m->kind,
                'title' => $m->title,
                'category' => $m->category,
                'visibility' => $m->visibility,
                'seconds' => $m->duration_seconds,
            ])->all();
    }
}
