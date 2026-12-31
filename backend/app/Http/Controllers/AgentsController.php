<?php

namespace App\Http\Controllers;

use App\Models\AgentProfile;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\Codes;
use App\Services\DirectoryPages;
use App\Services\OfferBoard;
use App\Services\TypedText;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Network › Licensed agents (network_licensedagent.png, Contact popup agents_contact.png): public directory of
 * agent accounts that filled in their directory profile. Licences are declared by the agents and not checked by
 * Contactfoot yet: the page says "licence declared, not checked" and links to FIFA's directory (same wording as
 * Contactfoot Protect); "checked" only when an admin set licence_checked_at. "Contact" opens a conversation through
 * messages.contact (safety rules in App\Models\Conversation: under-18s and players without a date of birth can't
 * write to agents). Agent accounts edit their own profile here. Errors are translation keys (agents.errors.*).
 * Paging (decisions.md 2026-12-31 "Directories: paging past 300 profiles"): the first 300 agents come with the page as
 * before; "Show more" loads the next ones (more(): JSON, the page's filters done here, App\Services\DirectoryPages).
 */
class AgentsController extends Controller
{
    public const MAX_OTHER_LANGUAGES = 100;

    public const MAX_LICENCE_NUMBER = 40;

    public const MAX_LICENCE_BODY = 80;

    public const MAX_SPECIALITIES = 160;

    public function show(Request $request): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        $all = $this->directory();
        ['rows' => $first, 'more' => $more] = DirectoryPages::slice($all, null, DirectoryPages::FIRST_PAGE, fn () => true);

        $own = $user?->isAgent() ? $user->agentProfile()->first() : null;

        return Inertia::render('agents/index', [
            'stats' => OfferBoard::heroStats(),
            'agents' => array_map(fn (AgentProfile $a) => $this->card($a), $first),
            // Where "Show more" goes on (the position of the last agent sent), null when every agent is on the page.
            'more' => $more,
            // The filters' option lists with their counts over the whole directory, not only this page.
            'facets' => [
                // The agent's country and the countries they place players in (the country filter reads both).
                'countries' => DirectoryPages::counts($all, fn (AgentProfile $a) => self::countries($a)),
                'languages' => DirectoryPages::counts($all, fn (AgentProfile $a) => $a->languages ?? []),
                'minors' => count(array_filter($all, fn (AgentProfile $a) => (bool) $a->represents_minors)),
            ],
            'viewer' => [
                'id' => $user?->id,
                'isAgent' => (bool) $user?->isAgent(),
                // Why this account can't contact an agent at all (shown in the Contact popup); the server checks again.
                'contactBlock' => match (true) {
                    $user === null => null,
                    $user->isSuspended() => 'suspended',
                    Conversation::isProtected($user) => 'clubs_only',
                    default => null,
                },
            ],
            // teamHidden: hidden by the Contactfoot team after a report (decisions.md 2026-12-31), with the reason it gave.
            'myProfile' => $own ? $this->profileData($own) + ['listed' => $own->listed, 'teamHidden' => $own->teamHidden()] : null,
            'options' => [
                'countries' => array_map(fn ($c) => ['code' => $c['code'], 'continent' => $c['continent']], Codes::entries('countries')),
                'continents' => Codes::list('continents'),
                'languages' => Codes::list('languages'),
                'maxWorkCountries' => AgentProfile::MAX_WORK_COUNTRIES,
                'maxOtherLanguages' => self::MAX_OTHER_LANGUAGES,
                'maxLicenceNumber' => self::MAX_LICENCE_NUMBER,
                'maxLicenceBody' => self::MAX_LICENCE_BODY,
                'maxSpecialities' => self::MAX_SPECIALITIES,
                'maxMessage' => Message::MAX_LENGTH,
            ],
            'openEdit' => $request->boolean('edit'),
        ]);
    }

    /**
     * "Show more" (JSON): the next agents after the cursor `after` that pass the page's filters (country, also where they
     * place players; language; agents who represent under-18s; the search words), in the directory's order. Same rules
     * as the first page for every viewer (listed, agent account not suspended).
     */
    public function more(Request $request): JsonResponse
    {
        $after = DirectoryPages::after($request, 1);
        $filters = $request->validate([
            'country' => ['nullable', 'string', Codes::rule('countries')],
            'language' => ['nullable', 'string', Codes::rule('languages')],
            'minors' => ['nullable', 'in:1'],
        ]);
        $words = DirectoryPages::words($request, ['countries' => 'countries', 'languages' => 'languages']);

        $keep = function (AgentProfile $a) use ($filters, $words): bool {
            if (($filters['country'] ?? null) && ! in_array($filters['country'], self::countries($a), true)) {
                return false;
            }
            if (($filters['language'] ?? null) && ! in_array($filters['language'], $a->languages ?? [], true)) {
                return false;
            }
            if (($filters['minors'] ?? null) && ! $a->represents_minors) {
                return false;
            }
            if ($words === []) {
                return true;
            }
            $text = DirectoryPages::fold(implode(' ', array_filter([$a->user?->name, $a->other_languages, $a->specialities, $a->licence_body])));

            return DirectoryPages::matchesWords($words, $text, ['countries' => self::countries($a), 'languages' => $a->languages ?? []]);
        };
        ['rows' => $rows, 'more' => $more] = DirectoryPages::slice($this->directory(), $after, DirectoryPages::PAGE, $keep);

        return response()->json(['items' => array_map(fn (AgentProfile $a) => $this->card($a), $rows), 'more' => $more]);
    }

    /** An agent account saves its own directory profile (created on first save). */
    public function update(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->isAgent(), 403);
        abort_if($user->isSuspended(), 403);

        $data = $request->validate([
            'country' => ['required', 'string', Codes::rule('countries')],
            'work_countries' => ['nullable', 'array', 'max:'.AgentProfile::MAX_WORK_COUNTRIES],
            'work_countries.*' => ['string', Codes::rule('countries')],
            'languages' => ['nullable', 'array'],
            'languages.*' => ['string', Codes::rule('languages')],
            'other_languages' => ['nullable', 'string', 'max:'.self::MAX_OTHER_LANGUAGES],
            'licence_number' => ['required', 'string', 'max:'.self::MAX_LICENCE_NUMBER],
            'licence_body' => ['nullable', 'string', 'max:'.self::MAX_LICENCE_BODY],
            'specialities' => ['nullable', 'string', 'max:'.self::MAX_SPECIALITIES],
            'represents_minors' => ['sometimes', 'boolean'],
            'listed' => ['sometimes', 'boolean'],
        ], [
            'country.*' => 'agents.errors.country',
            'work_countries.max' => 'agents.errors.work_countries_max',
            'work_countries.*' => 'agents.errors.work_countries',
            'languages.*' => 'agents.errors.languages',
            'other_languages.*' => 'agents.errors.other_languages',
            'licence_number.*' => 'agents.errors.licence_number',
            'licence_body.*' => 'agents.errors.licence_body',
            'specialities.*' => 'agents.errors.specialities',
            'represents_minors.*' => 'agents.errors.invalid',
            'listed.*' => 'agents.errors.invalid',
        ]);

        // B154: stored without direction controls (shown in the order typed, as the Administration page shows them).
        $text = fn (?string $v) => ($v = trim(preg_replace('/\s+/u', ' ', TypedText::withoutDirectionControls($v)))) === '' ? null : $v;
        $licence = $text($data['licence_number']);
        if ($licence === null) {
            return back()->withErrors(['licence_number' => 'agents.errors.licence_number']);
        }
        // Work countries: other than the base country, without repeats.
        $work = array_values(array_unique(array_diff($data['work_countries'] ?? [], [$data['country']])));

        AgentProfile::updateOrCreate(['user_id' => $user->id], [
            'country' => $data['country'],
            'work_countries' => $work ?: null,
            'languages' => array_values(array_unique($data['languages'] ?? [])) ?: null,
            'other_languages' => $text($data['other_languages'] ?? null),
            'licence_number' => $licence,
            'licence_body' => $text($data['licence_body'] ?? null),
            'specialities' => $text($data['specialities'] ?? null),
            'represents_minors' => (bool) ($data['represents_minors'] ?? false),
            'listed' => (bool) ($data['listed'] ?? true),
        ]);

        return to_route('agents');
    }

    /**
     * Every agent in the directory by position (App\Services\DirectoryPages): licences checked by Contactfoot first,
     * licences the team could not confirm last (Administration), then the name (the order the page always had).
     *
     * @return array<string, AgentProfile>
     */
    private function directory(): array
    {
        $rows = [];
        foreach (AgentProfile::inDirectory()->with('user:id,name')->get() as $a) {
            $rows[self::position($a)] = $a;
        }

        return $rows;
    }

    private static function position(AgentProfile $a): string
    {
        return DirectoryPages::position((string) self::checkRank($a), (string) $a->user?->name, $a->user_id);
    }

    /** @return array<string, mixed> an agent's card */
    private function card(AgentProfile $a): array
    {
        return [
            'id' => $a->user_id,
            'name' => $a->user?->name,
            ...$this->profileData($a),
            // The agent's place in the directory's order (merging "Show more" pages in the browser).
            'pos' => self::position($a),
        ];
    }

    /**
     * The agent's country, then the other countries they place players in.
     *
     * @return list<string>
     */
    private static function countries(AgentProfile $a): array
    {
        return array_values(array_unique(array_filter([$a->country, ...($a->work_countries ?? [])])));
    }

    /** @return array<string, mixed> what the directory shows of a profile (all declared by the agent) */
    private function profileData(AgentProfile $a): array
    {
        return [
            'country' => $a->country,
            'work_countries' => $a->work_countries ?? [],
            'languages' => $a->languages ?? [],
            'other_languages' => $a->other_languages,
            'licence_number' => $a->licence_number,
            'licence_body' => $a->licence_body,
            'specialities' => $a->specialities,
            'represents_minors' => $a->represents_minors,
            'licence_checked' => $a->licence_checked_at !== null,
            // The Contactfoot team could not confirm the licence (Administration page).
            'licence_not_confirmed' => $a->licence_not_confirmed_at !== null,
        ];
    }

    /** Directory order: checked (0), declared (1), not confirmed (2). */
    private static function checkRank(AgentProfile $a): int
    {
        return ['checked' => 0, 'declared' => 1, 'not_confirmed' => 2][$a->checkState()];
    }
}
