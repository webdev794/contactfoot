<?php

namespace App\Http\Controllers;

use App\Models\SponsorApplication;
use App\Models\SponsorProfile;
use App\Models\SponsorText;
use App\Models\User;
use App\Services\Codes;
use App\Services\ContractStatus;
use App\Services\OfferBoard;
use App\Services\ScamSignals;
use App\Services\TypedText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Network › Sponsors (network_sponsors.png): "For players" lists the programmes of sponsor accounts that filled in their
 * profile and chose to be shown (kit, mobile data, plans…; declared, never "verified"; no email/phone); "For brands and
 * the diaspora" shows the sponsor packs (indicative prices from the design). No payment system exists, so:
 * - "Apply" only stores an application (no message, no money); the sponsor gets a bell and may write to the applicant
 *   in Messages, where the B50 rules apply. Under-18s never apply: a consented parent applies for them and the sponsor
 *   sees and writes to the parent only (SponsorApplication).
 * - "Become a sponsor" is a request stored on the sponsor's profile (pack), no payment.
 * - The programme text may not ask for or offer money, nor give a phone/email/link (ScamSignals, same rules as Messages).
 * - Part 2b (B84): a new or changed name or text waits for the Contactfoot team (SponsorText); players see the last
 *   approved texts, and a profile never approved is not listed. The sponsor sees their own card as typed, with where
 *   the review stands in "My sponsor profile" and in the form.
 * - Women's football (decisions.md 2026-12-31): the sponsor may mark the programme "Women's football programme"; shown as
 *   saved, a tag on the card, and the programme is listed on Football › Women's football (WomensFootballController).
 * Errors are translation keys (sponsors.errors.*).
 */
class SponsorsController extends Controller
{
    /** Most programmes sent to the page. */
    public const MAX_SPONSORS = 300;

    public const MAX_NAME = 80;

    public const MAX_OFFER = 300;

    /** Most applications listed for the sponsor (newest first). */
    public const MAX_RECEIVED = 300;

    public function show(Request $request): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        // B83: the viewer's own applications, per sponsor: for themselves and/or for each child (the parent's own view:
        // the child's first name is shown to the parent only, never to the sponsor).
        $mine = $user ? $user->sponsorApplicationsMade()->with('forUser:id,name')->get()->groupBy('sponsor_profile_id') : collect();
        $children = $user ? SponsorApplication::childrenOf($user) : collect();

        $own = $user?->isSponsor() ? $user->sponsorProfile()->first() : null;
        $profiles = SponsorProfile::inDirectory()->with('approvedText')->get();
        // Part 2b: the sponsor's own programme shows on their page as typed, also while its first texts wait for the team.
        // Not while the Contactfoot team hides it after a report: the panel above the cards says so (decisions.md 2026-12-31).
        if ($own !== null && $own->listed && ! $user->isSuspended() && ! $own->isHiddenByTeam() && ! $profiles->contains('id', $own->id)) {
            $profiles->push($own);
        }
        $texts = fn (SponsorProfile $p) => $p->user_id === $user?->id ? null : $p->approvedText;

        $sponsors = $profiles
            ->sortBy([
                // Profiles checked by Contactfoot first, profiles the team could not confirm last (Administration).
                fn (SponsorProfile $a, SponsorProfile $b) => self::checkRank($a) <=> self::checkRank($b),
                fn (SponsorProfile $a, SponsorProfile $b) => self::byName($texts($a)->name ?? $a->name, $texts($b)->name ?? $b->name),
            ])
            ->take(self::MAX_SPONSORS)
            ->map(fn (SponsorProfile $p) => [
                'id' => $p->user_id,
                ...$this->profileData($p, $texts($p)),
                'applications' => ($mine[$p->id] ?? collect())->map(fn (SponsorApplication $a) => [
                    'id' => $a->id,
                    'for_child' => $a->for_child,
                    'child_id' => $a->for_child ? $a->for_user_id : null,
                    'child_name' => $a->for_child ? $this->firstName($a->forUser?->name) : null,
                    // B86: the child turned 18; the parent sees the application as ended (the sponsor no longer sees it).
                    'ended' => $a->hasEnded(),
                ])->values()->all(),
            ])
            ->values();

        $canSelf = $user !== null && SponsorApplication::blockReason($user, false) === null;
        $canChild = $children->isNotEmpty();

        return Inertia::render('sponsors/index', [
            'stats' => OfferBoard::heroStats(),
            'sponsors' => $sponsors,
            'viewer' => [
                'id' => $user?->id,
                'isSponsor' => (bool) $user?->isSponsor(),
                'canSelf' => $canSelf,
                'canChild' => $canChild,
                // The parent's own children they may apply for (first names: shown to the parent only).
                'children' => $children->map(fn (User $c) => ['id' => $c->id, 'name' => $this->firstName($c->name)])->all(),
                // Why this account can't apply at all (shown in the Apply popup); the server checks again.
                'applyBlock' => $user !== null && ! $canSelf && ! $canChild ? SponsorApplication::blockReason($user, false) : null,
            ],
            'myProfile' => $own ? [
                ...$this->profileData($own),
                'listed' => $own->listed,
                // Hidden by the Contactfoot team after a report (decisions.md 2026-12-31), with the reason it gave.
                'teamHidden' => $own->teamHidden(),
                'pack' => $own->pack,
                'pack_requested_at' => $own->pack_requested_at?->toIso8601String(),
                // Administration › Requests (2026-12-31): where the team stands on the pack request (never its note).
                'pack_status' => $own->pack && $own->pack_requested_at ? ($own->pack_review_status ?? 'waiting') : null,
                'pack_status_at' => $own->pack_review_status ? $own->pack_reviewed_at?->toIso8601String() : null,
                // Part 2b: approved, pending or refused (with the reason), and the texts players see meanwhile.
                'review' => $own->textReview(),
            ] : null,
            'received' => $own ? $this->received($own) : [],
            'options' => [
                'countries' => array_map(fn ($c) => ['code' => $c['code'], 'continent' => $c['continent']], Codes::entries('countries')),
                'continents' => Codes::list('continents'),
                'kinds' => Codes::list('sponsor_kinds'),
                'packs' => Codes::list('sponsor_packs'),
                'maxName' => self::MAX_NAME,
                'maxOffer' => self::MAX_OFFER,
            ],
            'openEdit' => $request->boolean('edit') && (bool) $user?->isSponsor(),
        ]);
    }

    /** A sponsor account saves its own programme (created on first save) and may ask for a pack. No payment is taken. */
    public function update(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->isSponsor(), 403);
        abort_if($user->isSuspended(), 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:'.self::MAX_NAME],
            'kind' => ['required', 'string', Codes::rule('sponsor_kinds')],
            'country' => ['required', 'string', Codes::rule('countries')],
            'offer' => ['required', 'string', 'max:'.self::MAX_OFFER],
            'listed' => ['sometimes', 'boolean'],
            'is_womens' => ['sometimes', 'boolean'],
            'pack' => ['nullable', 'string', Codes::rule('sponsor_packs')],
        ], [
            'name.*' => 'sponsors.errors.name',
            'kind.*' => 'sponsors.errors.kind',
            'country.*' => 'sponsors.errors.country',
            'offer.*' => 'sponsors.errors.offer',
            'listed.*' => 'sponsors.errors.invalid',
            'is_womens.*' => 'sponsors.errors.invalid',
            'pack.*' => 'sponsors.errors.pack',
        ]);

        // One line each, saved as the checker reads them and as the Administration page shows them (B154): without
        // invisible or direction-control characters, so a sentence typed backwards after a right-to-left override can't
        // pass the checker and read forwards on the page.
        $name = TypedText::clean($data['name']);
        $offer = TypedText::clean($data['offer']);
        $errors = [];
        foreach (['name' => [$name, 'sponsors.errors.name'], 'offer' => [$offer, 'sponsors.errors.offer']] as $field => [$value, $empty]) {
            $errors[$field] = $value === '' ? $empty : $this->unsafeText($value);
        }
        if ($errors = array_filter($errors)) {
            throw ValidationException::withMessages($errors);
        }

        $profile = SponsorProfile::firstOrNew(['user_id' => $user->id]);
        $profile->fill([
            'name' => $name,
            'kind' => $data['kind'],
            'country' => $data['country'],
            'offer' => $offer,
            'listed' => (bool) ($data['listed'] ?? true),
        ]);
        // Women's football (decisions.md 2026-12-31): a choice, shown as saved (no review, the check stays). A form sent
        // without the box (opened before it existed) keeps the mark.
        if (array_key_exists('is_womens', $data)) {
            $profile->is_womens = (bool) $data['is_womens'];
        }
        // A pack is only a request until payments exist; the date stays while the same pack is asked for.
        $pack = $data['pack'] ?? null;
        if ($pack !== $profile->pack || $profile->pack_requested_at === null) {
            $profile->pack_requested_at = $pack === null ? null : now();
        }
        $profile->pack = $pack;
        $profile->save();

        return to_route('sponsors');
    }

    /**
     * "Apply": an adult player for themselves, or a consented parent for their child (for_child + child_id; without
     * child_id, a parent with a single child applies for that child). One application per person applied for (B83).
     * No message, no money.
     */
    public function apply(Request $request, User $user): RedirectResponse
    {
        /** @var User $me */
        $me = $request->user();
        $profile = $this->listedProfileOf($user);

        $data = $request->validate([
            'for_child' => ['sometimes', 'boolean'],
            'child_id' => ['nullable', 'integer'],
        ], ['for_child.*' => 'sponsors.errors.invalid', 'child_id.*' => 'sponsors.errors.invalid']);
        $forChild = (bool) ($data['for_child'] ?? false);
        if ($reason = SponsorApplication::blockReason($me, $forChild)) {
            throw ValidationException::withMessages(['apply' => 'sponsors.errors.'.$reason]);
        }
        $child = null;
        if ($forChild) {
            $children = SponsorApplication::childrenOf($me);
            $child = isset($data['child_id'])
                ? $children->firstWhere('id', (int) $data['child_id'])
                : ($children->count() === 1 ? $children->first() : null);
            if ($child === null) {
                throw ValidationException::withMessages([
                    'apply' => $children->isEmpty() || isset($data['child_id']) ? 'sponsors.errors.not_guardian' : 'sponsors.errors.choose_child',
                ]);
            }
        }
        DB::transaction(function () use ($profile, $me, $forChild, $child) {
            $earlier = $profile->applications()->where('for_user_id', $child?->id ?? $me->id)->with('forUser')->lockForUpdate()->first();
            // B86: a parent's application made for this player before he turned 18 has ended; it gives way to his own.
            if ($earlier !== null && $child === null && $earlier->user_id !== $me->id && $earlier->hasEnded()) {
                $earlier->delete();
                $earlier = null;
            }
            if ($earlier !== null) {
                throw ValidationException::withMessages(['apply' => $child ? 'sponsors.errors.already_applied_child' : 'sponsors.errors.already_applied']);
            }

            SponsorApplication::submit($profile, $me, $forChild, $child);
        });

        return to_route('sponsors');
    }

    /**
     * Withdraws one of the signed-in user's applications to this sponsor (application = its id; B83: a parent may have
     * one for themselves and one per child), or all of them when no id is given. Nothing happens when there is none.
     */
    public function withdraw(Request $request, User $user): RedirectResponse
    {
        $profile = $user->isSponsor() ? $user->sponsorProfile()->first() : null;
        abort_if($profile === null, 404);
        $data = $request->validate(['application' => ['nullable', 'integer']], ['application.*' => 'sponsors.errors.invalid']);
        $profile->applications()
            ->where('user_id', $request->user()->id)
            ->when(isset($data['application']), fn ($q) => $q->whereKey((int) $data['application']))
            ->delete();

        return to_route('sponsors');
    }

    /** Only programmes shown on the page take applications (hidden, suspended or missing: 404). */
    private function listedProfileOf(User $user): SponsorProfile
    {
        $profile = $user->isSponsor() ? $user->sponsorProfile()->first() : null;
        abort_unless($profile?->isInDirectory(), 404);

        return $profile;
    }

    /** A sponsor's text may not ask for or offer money, nor give an outside contact (same signals as Messages). */
    private function unsafeText(string $value): ?string
    {
        $check = ScamSignals::check($value);
        if (in_array('asks_for_money', $check['flags'], true)) {
            return 'sponsors.errors.money';
        }
        if ($check['outsideContact'] || in_array('private_contact', $check['flags'], true)) {
            return 'sponsors.errors.contact';
        }

        return null;
    }

    /**
     * Applications to the sponsor's programme, newest first. Adults: name, position and country (what the Apply popup
     * says is shared). A parent applying for a child: the parent's name only, never the child's; dropped when the
     * consented link is gone. Never email, phone or date of birth.
     *
     * @return list<array<string, mixed>>
     */
    private function received(SponsorProfile $profile): array
    {
        return $profile->applications()
            ->with('user.playerProfile', 'user.coachProfile', 'forUser')
            ->latest('id')
            ->limit(self::MAX_RECEIVED)
            ->get()
            ->filter(fn (SponsorApplication $a) => $a->isShownToSponsor())
            ->map(fn (SponsorApplication $a) => [
                'id' => $a->id,
                'user_id' => $a->user_id,
                'name' => $a->user->name,
                'for_child' => $a->for_child,
                'position' => $a->for_child ? null : $a->user->playerProfile?->position,
                'country' => $a->for_child ? null : ($a->user->playerProfile?->origin_country ?? $a->user->playerProfile?->residence_country),
                'applied_at' => $a->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /** First name of a child, for the parent's own view ("for your child Kofi"). */
    private function firstName(?string $name): ?string
    {
        $name = trim((string) $name);

        return $name === '' ? null : explode(' ', $name)[0];
    }

    /**
     * @return array<string, mixed> what the page shows of a programme (all declared by the sponsor; cleaned as when saved,
     *                              B154, also for a text saved before). $texts: the approved version players see (part 2b);
     *                              null for the sponsor's own view (their texts as typed).
     */
    private function profileData(SponsorProfile $p, ?SponsorText $texts = null): array
    {
        return [
            ...self::card($p, $texts),
            // Women's football programme (decisions.md 2026-12-31): the card's tag.
            'womens' => (bool) $p->is_womens,
        ];
    }

    /**
     * What players read of a programme, also on Football › Women's football: name and text ($texts: the approved version
     * players see; null: as typed), type, country and the Contactfoot team's check.
     *
     * @return array{name: string, kind: string, country: string, offer: string, checked: bool, not_confirmed: bool}
     */
    public static function card(SponsorProfile $p, ?SponsorText $texts = null): array
    {
        return [
            'name' => TypedText::clean($texts->name ?? $p->name),
            'kind' => $p->kind,
            'country' => $p->country,
            'offer' => TypedText::clean($texts->offer ?? $p->offer),
            'checked' => $p->checked_at !== null,
            // The Contactfoot team could not confirm the profile (Administration page).
            'not_confirmed' => $p->not_confirmed_at !== null,
        ];
    }

    /** Page order: checked (0), declared (1), not confirmed (2). Also Football › Women's football. */
    public static function checkRank(SponsorProfile $p): int
    {
        return ['checked' => 0, 'declared' => 1, 'not_confirmed' => 2][$p->checkState()];
    }

    /**
     * Page order by name (B321), also Football › Women's football: as a reader expects it, without case or accents
     * ("Étoile Sport" with the E's, not after Z; the club-name key of Free agents, ContractStatus::clubKey), then as typed.
     */
    public static function byName(?string $a, ?string $b): int
    {
        return strcmp(ContractStatus::clubKey($a), ContractStatus::clubKey($b)) ?: strcmp((string) $a, (string) $b);
    }
}
