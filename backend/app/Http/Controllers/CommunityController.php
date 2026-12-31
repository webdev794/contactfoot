<?php

namespace App\Http\Controllers;

use App\Models\CommunityPost;
use App\Models\Conversation;
use App\Models\Report;
use App\Models\User;
use App\Services\Codes;
use App\Services\OfferBoard;
use App\Services\TypedText;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Network › Community (network_community.png): tips, questions, results and announcements. Guests read (as in the
 * design); signed-in adults post, like (one like per member and post) and report. Rules in App\Models\CommunityPost:
 * under-18s and players without a date of birth don't post (consented guardians may, Q19), club staff post for their
 * verified club, no contact button (no conversation ever starts from a post), rule-based warning signs flagged for
 * moderators and shown to readers, reports for money / a minor at risk hide the post pending review. Texts are plain
 * text (React escapes them). Errors are translation keys (community.errors.*). Reported or flagged posts of an erased
 * account stay for the moderators without an author (B79), never shown here.
 */
class CommunityController extends Controller
{
    /** Posts on the first page, newest first (as before paging; the category tabs filter what is loaded in the browser). */
    public const FIRST_PAGE = 100;

    /** Posts on each "Show older posts" page (decisions.md 2026-12-31 "Community: paging past 100 posts"). */
    public const PAGE = 50;

    /** Rows read per batch while filling a page (the read-time age check may leave some out), and batches at most. */
    private const BATCH = 2;

    private const ROUNDS = 3;

    private const WITH = ['user.playerProfile', 'user.coachProfile', 'user.agentProfile', 'user.photographerProfile', 'club'];

    public function show(Request $request): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        ['posts' => $posts, 'more' => $more] = $this->page($user, null, null, self::FIRST_PAGE);

        $block = $user ? CommunityPost::postBlockReason($user) : null;
        $club = $user ? CommunityPost::clubOf($user) : null;

        return Inertia::render('community/index', [
            'stats' => OfferBoard::heroStats(),
            'posts' => $this->present($posts, $user),
            // Where "Show older posts" goes on (keyset "created_at.id" of the last row read), null when nothing is older.
            'more' => $more,
            'viewer' => [
                'id' => $user?->id,
                // Why this account can't post (community.errors.*), null when it can; the server checks again.
                'postBlock' => $block,
                // How the post will be signed: shown under the form, so nobody is surprised.
                'postAs' => $user && ! $block ? ($club
                    ? ['name' => $club->name, 'kind' => $club->isAcademy() ? 'academy' : 'club', 'country' => $club->country]
                    : ['name' => $user->name, 'kind' => $user->role, 'country' => $this->countryOf($user)]) : null,
            ],
            'options' => [
                'categories' => Codes::list('community_categories'),
                'maxLength' => CommunityPost::MAX_LENGTH,
                'reportTypes' => Codes::list('report_types'),
                // A report for these reasons hides the post at once: the page drops it from the older pages it loaded.
                'hidesAtOnce' => CommunityPost::HIDING_REPORT_TYPES,
            ],
        ]);
    }

    /**
     * "Show older posts" (JSON): the next PAGE posts strictly older than `before` (keyset on created_at, id, so posts
     * written meanwhile never shift a page), all categories or one. Same rules as the first page for every viewer.
     */
    public function older(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        $data = $request->validate([
            'before' => ['required', 'string', 'regex:/^\d{1,11}\.\d{1,18}$/'],
            'category' => ['nullable', 'string', Codes::rule('community_categories')],
        ]);
        [$at, $id] = explode('.', $data['before']);
        ['posts' => $posts, 'more' => $more] = $this->page($user, $data['category'] ?? null, [(int) $at, (int) $id], self::PAGE);

        return response()->json(['posts' => $this->present($posts, $user), 'more' => $more]);
    }

    public function store(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate([
            'category' => ['required', 'string', Codes::rule('community_categories')],
            'body' => ['required', 'string', 'max:'.CommunityPost::MAX_LENGTH],
        ], [
            'category.*' => 'community.errors.category',
            'body.required' => 'community.errors.body_required',
            'body.*' => 'community.errors.body_invalid',
        ]);
        if ($reason = CommunityPost::postBlockReason($user)) {
            throw ValidationException::withMessages(['post' => 'community.errors.'.$reason]);
        }
        // Spaces tidied, at most two line breaks in a row; kept as plain text.
        // B154: no direction controls, so the page shows the post in the order the checker read it.
        $body = trim(preg_replace(["/[ \t]+/u", "/\n{3,}/u"], [' ', "\n\n"], str_replace("\r\n", "\n", TypedText::withoutDirectionControls($data['body']))));
        if ($body === '') {
            throw ValidationException::withMessages(['body' => 'community.errors.body_required']);
        }

        CommunityPost::publish($user, $data['category'], $body);

        return to_route('community');
    }

    /** The author deletes their own post (kept for the moderators). */
    public function destroy(Request $request, CommunityPost $post): RedirectResponse
    {
        abort_unless($post->user_id === $request->user()->id && in_array($post->status, ['published', 'hidden'], true), 404);
        $post->deleteByAuthor($request->user());

        return to_route('community');
    }

    public function like(Request $request, CommunityPost $post): RedirectResponse
    {
        $user = $this->actor($request, $post);
        $post->like($user);

        return back();
    }

    public function unlike(Request $request, CommunityPost $post): RedirectResponse
    {
        $user = $this->actor($request, $post);
        $post->unlike($user);

        return back();
    }

    /** Report a post to the moderators (Report model, admin queue). Same person and reason: stored once while open (Report::openOnce). */
    public function report(Request $request, CommunityPost $post): RedirectResponse
    {
        $user = $this->actor($request, $post);
        $data = $request->validate([
            'type' => ['required', Codes::rule('report_types')],
            'anonymous' => ['boolean'],
            'description' => ['nullable', 'string', 'max:1000'],
        ], ['type.*' => 'community.errors.report_type', 'description.*' => 'community.errors.report_details', 'anonymous.*' => 'community.errors.report_type']);
        abort_if($post->user_id === $user->id, 404);

        Report::openOnce([
            'reporter_id' => $user->id,
            'reportable_type' => $post->getMorphClass(),
            'reportable_id' => $post->id,
            'type' => $data['type'],
        ], ['is_anonymous' => (bool) ($data['anonymous'] ?? false), 'description' => $data['description'] ?? null]);

        return back();
    }

    // ---- Helpers ---------------------------------------------------------

    /**
     * One page, newest first: published posts others may see (CommunityPost::visible) and, for a signed-in viewer, their
     * own posts hidden pending review (marked; nobody else gets them), older than $before [unix time, id] when given.
     * Read-time age check: a person whose profile now says under 18 (or no date of birth, unless a consented guardian,
     * Q19) is not shown, so rows are read in batches until the page is full. `more` is the position of the last row
     * read ("unix.id"), null when no older row is left.
     *
     * @param  array{0: int, 1: int}|null  $before
     * @return array{posts: list<CommunityPost>, more: string|null}
     */
    private function page(?User $user, ?string $category, ?array $before, int $size): array
    {
        $take = $size * self::BATCH;
        // Rows strictly older than $last, newest first: the published list keeps the (status, created_at) index as
        // before paging; the viewer's own hidden posts come from a second small query, merged in order.
        $rowsAfter = function (?array $last, callable $scope) use ($category, $take) {
            $query = CommunityPost::query()->when($category, fn (Builder $q) => $q->where('category', $category))
                ->when($last, fn (Builder $q) => $q->where(function (Builder $w) use ($last) {
                    $at = Carbon::createFromTimestamp($last[0], config('app.timezone'));
                    $w->where('created_at', '<', $at)->orWhere(fn (Builder $same) => $same->where('created_at', $at)->where('id', '<', $last[1]));
                }));
            $scope($query);

            return $query->with(self::WITH)->withCount('likes')->orderByDesc('created_at')->orderByDesc('id')->limit($take)->get();
        };

        $kept = [];
        $last = $before;
        $more = true;
        for ($round = 0; $round < self::ROUNDS && $more && count($kept) < $size; $round++) {
            $rows = $rowsAfter($last, fn (Builder $q) => $q->visible());
            if ($user) {
                $own = $rowsAfter($last, fn (Builder $q) => $q->where('user_id', $user->id)->where('status', 'hidden'));
                $rows = $rows->concat($own)->sortBy([['created_at', 'desc'], ['id', 'desc']])->take($take);
            }
            $rows = $rows->values();
            $more = $rows->count() === $take;
            foreach ($rows as $i => $post) {
                $last = [(int) $post->created_at?->getTimestamp(), $post->id];
                // Read-time age check: a person whose profile now says under 18 (or no date of birth, unless a
                // consented guardian, Q19) is not shown; the viewer's own hidden posts are theirs to see.
                if ($post->status === 'hidden' || $post->club_id !== null || ! Conversation::isProtected($post->user)) {
                    $kept[] = $post;
                }
                if (count($kept) === $size) {
                    $more = $more || $i < $rows->count() - 1;
                    break;
                }
            }
        }

        return ['posts' => $kept, 'more' => $more && $last ? $last[0].'.'.$last[1] : null];
    }

    /**
     * @param  list<CommunityPost>  $posts
     * @return list<array<string, mixed>>
     */
    private function present(array $posts, ?User $user): array
    {
        $ids = array_map(fn (CommunityPost $p) => $p->id, $posts);
        $liked = $user && $ids ? $user->communityPostLikes()->whereIn('community_post_id', $ids)->pluck('community_post_id')->all() : [];

        return array_map(fn (CommunityPost $p) => [
            'id' => $p->id,
            'category' => $p->category,
            'body' => $p->body,
            'author' => $this->author($p),
            'created_at' => $p->created_at?->toIso8601String(),
            'likes' => (int) $p->likes_count,
            'liked' => in_array($p->id, $liked, true),
            'mine' => $user !== null && $p->user_id === $user->id,
            'hidden' => $p->status === 'hidden',
        ], $posts);
    }

    /** Signed-in, not suspended, and the post is one they may see (hidden/removed/deleted posts: 404). */
    private function actor(Request $request, CommunityPost $post): User
    {
        /** @var User $user */
        $user = $request->user();
        abort_if($user->isSuspended(), 403);
        abort_unless($post->isVisible(), 404);

        return $user;
    }

    /** @return array{name: string|null, kind: string|null, country: string|null} how a post is signed */
    private function author(CommunityPost $p): array
    {
        if ($p->club_id !== null) {
            return ['name' => $p->club?->name, 'kind' => $p->club?->isAcademy() ? 'academy' : 'club', 'country' => $p->club?->country];
        }

        return ['name' => $p->user?->name, 'kind' => $p->user?->role, 'country' => $p->user ? $this->countryOf($p->user) : null];
    }

    private function countryOf(User $user): ?string
    {
        return $user->playerProfile?->residence_country ?? $user->coachProfile?->residence_country
            ?? $user->agentProfile?->country ?? $user->photographerProfile?->country;
    }
}
