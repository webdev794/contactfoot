<?php

namespace App\Http\Controllers;

use App\Models\SponsorApplication;
use App\Models\SponsorProfile;
use App\Models\User;
use App\Services\Codes;
use App\Services\OfferBoard;
use App\Services\ScamSignals;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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

        // The viewer's own applications: sponsor_profile_id => for_child.
        $mine = $user ? $user->sponsorApplicationsMade()->pluck('for_child', 'sponsor_profile_id')->all() : [];

        $sponsors = SponsorProfile::inDirectory()
            ->get()
            ->sortBy([
                fn (SponsorProfile $a, SponsorProfile $b) => ($b->checked_at !== null) <=> ($a->checked_at !== null),
                fn (SponsorProfile $a, SponsorProfile $b) => strcasecmp($a->name, $b->name),
            ])
            ->take(self::MAX_SPONSORS)
            ->map(fn (SponsorProfile $p) => [
                'id' => $p->user_id,
                ...$this->profileData($p),
                'applied' => array_key_exists($p->id, $mine),
            ])
            ->values();

        $canSelf = $user !== null && SponsorApplication::blockReason($user, false) === null;
        $canChild = $user !== null && SponsorApplication::blockReason($user, true) === null;
        $own = $user?->isSponsor() ? $user->sponsorProfile()->first() : null;

        return Inertia::render('sponsors/index', [
            'stats' => OfferBoard::heroStats(),
            'sponsors' => $sponsors,
            'viewer' => [
                'id' => $user?->id,
                'isSponsor' => (bool) $user?->isSponsor(),
                'canSelf' => $canSelf,
                'canChild' => $canChild,
                // Why this account can't apply at all (shown in the Apply popup); the server checks again.
                'applyBlock' => $user !== null && ! $canSelf && ! $canChild ? SponsorApplication::blockReason($user, false) : null,
            ],
            'myProfile' => $own ? [
                ...$this->profileData($own),
                'listed' => $own->listed,
                'pack' => $own->pack,
                'pack_requested_at' => $own->pack_requested_at?->toIso8601String(),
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
            'pack' => ['nullable', 'string', Codes::rule('sponsor_packs')],
        ], [
            'name.*' => 'sponsors.errors.name',
            'kind.*' => 'sponsors.errors.kind',
            'country.*' => 'sponsors.errors.country',
            'offer.*' => 'sponsors.errors.offer',
            'listed.*' => 'sponsors.errors.invalid',
            'pack.*' => 'sponsors.errors.pack',
        ]);

        $text = fn (string $v) => trim((string) preg_replace('/\s+/u', ' ', $v));
        $name = $text($data['name']);
        $offer = $text($data['offer']);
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
        // A pack is only a request until payments exist; the date stays while the same pack is asked for.
        $pack = $data['pack'] ?? null;
        if ($pack !== $profile->pack || $profile->pack_requested_at === null) {
            $profile->pack_requested_at = $pack === null ? null : now();
        }
        $profile->pack = $pack;
        $profile->save();

        return to_route('sponsors');
    }

    /** "Apply": an adult player for themselves, or a consented parent for their child (for_child). No message, no money. */
    public function apply(Request $request, User $user): RedirectResponse
    {
        /** @var User $me */
        $me = $request->user();
        $profile = $this->listedProfileOf($user);

        $data = $request->validate(['for_child' => ['sometimes', 'boolean']], ['for_child.*' => 'sponsors.errors.invalid']);
        $forChild = (bool) ($data['for_child'] ?? false);
        if ($reason = SponsorApplication::blockReason($me, $forChild)) {
            throw ValidationException::withMessages(['apply' => 'sponsors.errors.'.$reason]);
        }
        if ($profile->applications()->where('user_id', $me->id)->exists()) {
            throw ValidationException::withMessages(['apply' => 'sponsors.errors.already_applied']);
        }

        SponsorApplication::submit($profile, $me, $forChild);

        return to_route('sponsors');
    }

    /** Withdraws the signed-in user's application to this sponsor (nothing happens when there is none). */
    public function withdraw(Request $request, User $user): RedirectResponse
    {
        $profile = $user->isSponsor() ? $user->sponsorProfile()->first() : null;
        abort_if($profile === null, 404);
        $profile->applications()->where('user_id', $request->user()->id)->delete();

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
            ->with('user.playerProfile', 'user.coachProfile')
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

    /** @return array<string, mixed> what the page shows of a programme (all declared by the sponsor) */
    private function profileData(SponsorProfile $p): array
    {
        return [
            'name' => $p->name,
            'kind' => $p->kind,
            'country' => $p->country,
            'offer' => $p->offer,
            'checked' => $p->checked_at !== null,
        ];
    }
}
