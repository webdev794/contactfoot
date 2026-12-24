<?php

namespace App\Http\Controllers;

use App\Models\PlanGift;
use App\Models\PlanRequest;
use App\Models\User;
use App\Services\Codes;
use App\Services\OfferBoard;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Plans (plans.png, gift popup giftplayerproplans_popup.png): the five plans of the design with their indicative prices
 * in CFA francs and euros (packages/shared/src/plans.ts), "Refer a friend" (later) and "Gift a plan". Public page.
 *
 * There is no payment on Contactfoot for now (decisions.md), so nothing here takes or asks for a payment:
 * - "Choose" stores a request for the plan of the member's account type (PlanRequest; Photographer Pro stays on the
 *   photographer's profile, Network › Photographers), shown on the card with "Cancel my request".
 * - "Gift Player Pro" stores a gift request for the giver (PlanGift): for their own child under 18 through a parent or
 *   guardian link that counts, or for another player they declare 18 or over, named in free text. Nothing is sent to
 *   anyone and the name is never matched to an account.
 * Both are in "copy my data" and go with the account (erase). The page data holds only the viewer's own requests and,
 * for a parent, the first names of their children whose link counts (as on Sponsors). Errors are pricing.errors.* keys.
 */
class PlansController extends Controller
{
    public function show(Request $request): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        return Inertia::render('plans/index', [
            'stats' => OfferBoard::heroStats(),
            'viewer' => $user ? $this->viewer($user) : null,
            'options' => [
                'periods' => Codes::list('plan_periods'),
                'giftMonths' => PlanGift::MONTHS,
                'maxRecipient' => PlanGift::MAX_RECIPIENT,
            ],
        ]);
    }

    /** "Choose": asks for the plan of the member's account type, for a period. No payment; the date stays for the same plan. */
    public function request(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate([
            'plan' => ['required', 'string', Codes::rule('plans')],
            'period' => ['required', 'string', Codes::rule('plan_periods')],
        ], [
            'plan.*' => 'pricing.errors.invalid',
            'period.*' => 'pricing.errors.invalid',
        ]);
        if ($reason = PlanRequest::blockReason($user, $data['plan'])) {
            throw ValidationException::withMessages(['plan' => 'pricing.errors.'.$reason]);
        }

        DB::transaction(function () use ($user, $data) {
            $mine = PlanRequest::where('user_id', $user->id)->lockForUpdate()->first();
            if ($mine !== null && $mine->plan === $data['plan']) {
                $mine->update(['period' => $data['period']]);

                return;
            }
            PlanRequest::updateOrCreate(
                ['user_id' => $user->id],
                ['plan' => $data['plan'], 'period' => $data['period'], 'requested_at' => now()],
            );
        });

        return to_route('plans');
    }

    /** "Cancel my request": removes the member's plan request (nothing happens when there is none). */
    public function cancel(Request $request): RedirectResponse
    {
        $request->user()->planRequest()->delete();

        return to_route('plans');
    }

    /**
     * "Gift Player Pro": a gift request for the giver's own child (for = child, child_id) or for another player named
     * in free text (for = other, recipient, adult = the giver declares the player is 18 or over). No payment, nothing
     * sent to anyone. One request per child or per name, at most PlanGift::MAX_WAITING waiting.
     */
    public function gift(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        if ($reason = PlanGift::blockReason($user)) {
            throw ValidationException::withMessages(['gift' => 'pricing.errors.'.$reason]);
        }
        $data = $request->validate([
            'for' => ['required', 'string', Rule::in(['child', 'other'])],
            'child_id' => ['nullable', 'integer'],
            'recipient' => ['nullable', 'string', 'max:'.PlanGift::MAX_RECIPIENT],
            'adult' => ['sometimes', 'boolean'],
            'months' => ['required', 'integer', Rule::in(PlanGift::MONTHS)],
        ], [
            'for.*' => 'pricing.errors.invalid',
            'child_id.*' => 'pricing.errors.invalid',
            'recipient.*' => 'pricing.errors.recipient',
            'adult.*' => 'pricing.errors.adult',
            'months.*' => 'pricing.errors.months',
        ]);

        $child = null;
        $recipient = null;
        if ($data['for'] === 'child') {
            $child = PlanGift::childrenOf($user)->firstWhere('id', (int) ($data['child_id'] ?? 0));
            if ($child === null) {
                throw ValidationException::withMessages(['gift' => 'pricing.errors.not_guardian']);
            }
        } else {
            $recipient = PlanGift::cleanRecipient((string) ($data['recipient'] ?? ''));
            if (! PlanGift::isRecipient($recipient)) {
                throw ValidationException::withMessages(['recipient' => 'pricing.errors.recipient']);
            }
            // A player under 18 gets a gift only from their own parent or guardian (from that account, as "My child").
            if (! ($data['adult'] ?? false)) {
                throw ValidationException::withMessages(['adult' => 'pricing.errors.adult']);
            }
        }

        try {
            DB::transaction(function () use ($user, $child, $recipient, $data) {
                $mine = PlanGift::where('user_id', $user->id)->lockForUpdate()->get();
                $same = $child !== null
                    ? $mine->contains('for_user_id', $child->id)
                    : $mine->contains(fn (PlanGift $g) => PlanGift::sameRecipient($g->recipient, $recipient));
                if ($same) {
                    throw ValidationException::withMessages(['gift' => 'pricing.errors.already_asked']);
                }
                if ($mine->count() >= PlanGift::MAX_WAITING) {
                    throw ValidationException::withMessages(['gift' => 'pricing.errors.too_many']);
                }
                PlanGift::create([
                    'user_id' => $user->id,
                    'for_user_id' => $child?->id,
                    'recipient' => $recipient,
                    'months' => (int) $data['months'],
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            // The same child asked for twice at the same moment (unique index user_id + for_user_id). Any other database
            // error (e.g. "database is locked", another constraint) stays an error, never "already asked" (B226).
            throw ValidationException::withMessages(['gift' => 'pricing.errors.already_asked']);
        }

        return to_route('plans');
    }

    /** Cancels one of the member's own gift requests (anyone else's: 404). */
    public function cancelGift(Request $request, PlanGift $gift): RedirectResponse
    {
        abort_unless($gift->user_id === $request->user()->id, 404);
        $gift->delete();

        return to_route('plans');
    }

    /**
     * The viewer's own part of the page: the plan they can ask for and why not, their plan now, their request, a
     * photographer's Photographer Pro request, whether they can give, their children whose link counts (first names) and
     * their gift requests. Never anyone else's data, no date of birth, no email.
     *
     * @return array<string, mixed>
     */
    private function viewer(User $user): array
    {
        $plan = PlanRequest::planFor($user);
        $request = $user->planRequest()->first();
        $photographer = $user->isPhotographer() ? $user->photographerProfile()->first() : null;
        $gifts = $user->planGifts()->with('user', 'forUser')->latest('id')->get()
            ->map(function (PlanGift $g) {
                $counts = $g->linkCounts();

                return [
                    'id' => $g->id,
                    'for_child' => $g->for_user_id !== null,
                    // Another player: the name or number the giver typed. The giver's child: the first name only while
                    // the parent or guardian link counts (B223); once it is on hold, ended or the child is 18, this adult
                    // gets nothing new about the child (not even a changed name): the row says "Your child".
                    'name' => $g->for_user_id === null ? $g->recipient : ($counts ? $this->firstName($g->forUser?->name) : null),
                    'months' => $g->months,
                    'requested_at' => $g->created_at?->toIso8601String(),
                    'link_counts' => $counts,
                    // Administration › Requests (part 3b): the team's status (waiting, contacted, closed), never its note.
                    'status' => $g->review_status ?? 'waiting',
                    'status_at' => $g->review_status ? $g->reviewed_at?->toIso8601String() : null,
                ];
            })->values()->all();

        return [
            'plan' => $plan,
            'currentPlan' => PlanRequest::currentPlan($user),
            'isSponsor' => $user->isSponsor(),
            // Why the "Choose" button of the viewer's plan can't send a request (the server checks again).
            'requestBlock' => $plan === null ? 'wrong_role' : PlanRequest::blockReason($user, $plan),
            'request' => $request ? [
                'plan' => $request->plan,
                'period' => $request->period,
                'requested_at' => $request->requested_at?->toIso8601String(),
                'status' => $request->review_status ?? 'waiting',
                'status_at' => $request->review_status ? $request->reviewed_at?->toIso8601String() : null,
            ] : null,
            // Photographer Pro is asked for in the photographer's profile (Network › Photographers).
            'photographer' => $user->isPhotographer() ? [
                'hasProfile' => $photographer !== null,
                'requested_at' => $photographer?->pro_requested_at?->toIso8601String(),
                'status' => $photographer?->pro_requested_at ? ($photographer->pro_review_status ?? 'waiting') : null,
                'status_at' => $photographer?->pro_review_status ? $photographer->pro_reviewed_at?->toIso8601String() : null,
            ] : null,
            // With PlanGift::MAX_WAITING requests waiting, the gift popup says so before anything is typed (B224; the
            // server checks again when a gift is sent).
            'giftBlock' => PlanGift::blockReason($user) ?? (count($gifts) >= PlanGift::MAX_WAITING ? 'too_many' : null),
            'children' => PlanGift::childrenOf($user)
                ->map(fn (User $child) => ['id' => $child->id, 'name' => $this->firstName($child->name)])
                ->values()->all(),
            'gifts' => $gifts,
        ];
    }

    /** First name of a child, for the parent's own view ("your child Kofi"). */
    private function firstName(?string $name): ?string
    {
        $name = trim((string) $name);

        return $name === '' ? null : explode(' ', $name)[0];
    }
}
