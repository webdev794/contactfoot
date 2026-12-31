<?php

use App\Http\Controllers\CommunityController;
use App\Models\Club;
use App\Models\CommunityPost;
use App\Models\PlayerProfile;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Inertia\Testing\AssertableInertia as Assert;

// Network › Community: "Show older posts" (decisions.md 2026-12-31 "Community: paging past 100 posts"): the first page
// keeps the newest 100; older pages of 50 come from community.older, keyset on (created_at, id), all categories or one;
// the same visibility rules on every page and for every viewer.

function cpAdult(int $age = 25): User
{
    return PlayerProfile::factory()->aged($age)->create(['position' => 'striker', 'residence_country' => 'SN'])->user->fresh();
}

/** $count posts by $author, one minute apart, the newest $minutesAgo ago; categories cycle through $categories. */
function cpPosts(User $author, int $count, int $minutesAgo = 0, array $categories = ['question', 'tip', 'result', 'announcement']): array
{
    $ids = [];
    for ($i = 0; $i < $count; $i++) {
        $post = new CommunityPost(['category' => $categories[$i % count($categories)], 'body' => "Post $i"]);
        $post->user_id = $author->id;
        $post->created_at = $post->updated_at = now()->subMinutes($minutesAgo + $count - $i);
        $post->save();
        $ids[] = $post->id;
    }

    return array_reverse($ids); // newest first
}

function cpFirst($test, ?User $viewer): array
{
    $out = null;
    if ($viewer === null) {
        Auth::forgetGuards();
    }
    ($viewer ? $test->actingAs($viewer) : $test)->get(route('community'))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $out = $p->toArray()['props'];
        });

    return $out;
}

function cpOlder($test, ?User $viewer, string $before, ?string $category = null): array
{
    if ($viewer === null) {
        Auth::forgetGuards();
    }

    return ($viewer ? $test->actingAs($viewer) : $test)
        ->getJson(route('community.older', array_filter(['before' => $before, 'category' => $category])))
        ->assertOk()->json();
}

/** Every page for $viewer (first page, then older pages until `more` is null): [ids per page]. */
function cpAllPages($test, ?User $viewer, ?string $category = null): array
{
    $first = cpFirst($test, $viewer);
    $pages = [collect($first['posts'])->filter(fn ($p) => ! $category || $p['category'] === $category)->pluck('id')->all()];
    $more = $first['more'];
    while ($more !== null) {
        $page = cpOlder($test, $viewer, $more, $category);
        $pages[] = collect($page['posts'])->pluck('id')->all();
        $more = $page['more'];
        expect(count($pages))->toBeLessThan(20);
    }

    return $pages;
}

it('shows 230 posts as a first page of 100, then pages of 50, newest first, each once', function () {
    $ids = cpPosts(cpAdult(), 230);

    $first = cpFirst($this, null);
    expect($first['posts'])->toHaveCount(CommunityController::FIRST_PAGE)
        ->and(array_column($first['posts'], 'id'))->toBe(array_slice($ids, 0, 100))
        ->and($first['more'])->toMatch('/^\d+\.\d+$/');

    $pages = cpAllPages($this, null);
    expect(array_map('count', $pages))->toBe([100, 50, 50, 30])
        ->and(array_merge(...$pages))->toBe($ids);
    // The last page says nothing is older; a page asked past the end is empty.
    $last = CommunityPost::find(end($ids));
    expect(cpOlder($this, null, $last->created_at->getTimestamp().'.'.$last->id))->toBe(['posts' => [], 'more' => null]);
    // Same shape as the first page's posts.
    expect(array_keys(cpOlder($this, null, $first['more'])['posts'][0]))
        ->toBe(['id', 'category', 'body', 'author', 'created_at', 'likes', 'liked', 'mine', 'hidden']);
});

it('keeps the pages stable when new posts come in (keyset on created_at and id)', function () {
    $author = cpAdult();
    $ids = cpPosts($author, 230, 10);
    $first = cpFirst($this, null);
    $before = cpOlder($this, null, $first['more']);

    // Five new posts (one in the same second as the cursor's post would still be ordered by id).
    cpPosts($author, 5);
    $this->actingAs($author)->post(route('community.store'), ['category' => 'tip', 'body' => 'Fresh tip'])->assertSessionHasNoErrors();
    $after = cpOlder($this, null, $first['more']);
    expect(array_column($after['posts'], 'id'))->toBe(array_column($before['posts'], 'id'))
        ->and(array_column($after['posts'], 'id'))->toBe(array_slice($ids, 100, 50))
        ->and($after['more'])->toBe($before['more']);

    // Posts written in the same second: ordered by id, none skipped or repeated across the cursor.
    CommunityPost::query()->update(['created_at' => now()->subHour()->startOfMinute()]);
    $pages = cpAllPages($this, null);
    expect(array_merge(...$pages))->toBe(CommunityPost::orderByDesc('id')->pluck('id')->all());
});

it('pages one category at a time, and refuses unknown categories and cursors', function () {
    $ids = cpPosts(cpAdult(), 230, 0, ['question', 'tip']); // newest first: the odd positions are 'tip'
    $tips = array_values(array_filter($ids, fn ($id) => CommunityPost::find($id)->category === 'tip'));
    expect($tips)->toHaveCount(115);

    $pages = cpAllPages($this, null, 'tip');
    // The first page holds 50 tips among its 100 posts; the tip pages go on from its cursor.
    expect(array_map('count', $pages))->toBe([50, 50, 15])
        ->and(array_merge(...$pages))->toBe($tips);
    foreach (cpOlder($this, null, cpFirst($this, null)['more'], 'tip')['posts'] as $post) {
        expect($post['category'])->toBe('tip');
    }

    $more = cpFirst($this, null)['more'];
    foreach ([['before' => $more, 'category' => 'gossip'], ['before' => 'abc'], ['before' => '1.2.3'], ['before' => '-5.1'], []] as $query) {
        $this->getJson(route('community.older', $query))->assertUnprocessable();
    }
});

it('never shows hidden, removed, deleted or ineligible posts on any page; the author sees their own hidden ones', function () {
    $author = cpAdult();
    $admin = User::factory()->admin()->create();
    $ids = cpPosts($author, 230);
    $hidden = [$ids[5], $ids[120], $ids[180]];
    $removed = [$ids[130]];
    $deleted = [$ids[160]];
    foreach ($hidden as $id) {
        CommunityPost::find($id)->hideBySystem('reported_asks_for_money');
    }
    CommunityPost::find($removed[0])->remove($admin, 'scam');
    CommunityPost::find($deleted[0])->deleteByAuthor($author);

    // Ineligible authors in the middle of the older pages.
    $suspended = cpAdult();
    $suspendedIds = cpPosts($suspended, 3, 150);
    $suspended->forceFill(['status' => 'suspended'])->save();
    $nowMinor = cpAdult();
    $minorIds = cpPosts($nowMinor, 3, 160);
    $nowMinor->playerProfile->update(['date_of_birth' => now()->subYears(16)->toDateString()]);
    $club = Club::factory()->create(['verification_status' => 'verified']);
    $staff = User::factory()->create(['role' => 'club']);
    $club->members()->attach($staff->id, ['member_role' => 'owner']);
    $clubPost = CommunityPost::publish($staff, 'announcement', 'Open trial for U19');
    $clubPost->forceFill(['created_at' => now()->subMinutes(170)])->save();
    $club->forceFill(['verification_status' => 'pending'])->save();

    $never = [...$hidden, ...$removed, ...$deleted, ...$suspendedIds, ...$minorIds, $clubPost->id];
    $minor = cpAdult(16);
    foreach ([null, cpAdult(), $minor, $admin, $staff] as $viewer) {
        $seen = array_merge(...cpAllPages($this, $viewer));
        expect(array_intersect($seen, $never))->toBe([])
            ->and($seen)->toBe(array_values(array_diff($ids, $never)));
        foreach (['question', 'tip', 'result', 'announcement'] as $category) {
            expect(array_intersect(array_merge(...cpAllPages($this, $viewer, $category)), $never))->toBe([]);
        }
    }

    // The author: their own hidden posts where they fall, marked; never the removed or deleted ones.
    $pages = cpAllPages($this, $author);
    $seen = array_merge(...$pages);
    expect($seen)->toBe(array_values(array_diff($ids, [...$removed, ...$deleted])))
        ->and(in_array($ids[120], $pages[1], true))->toBeTrue();
    $page = cpOlder($this, $author, cpFirst($this, $author)['more']);
    $own = collect($page['posts'])->firstWhere('id', $ids[120]);
    expect($own)->toMatchArray(['hidden' => true, 'mine' => true]);
});

it('fills a page past many posts the read-time age check leaves out, and never loops', function () {
    $adult = cpAdult();
    $ids = cpPosts($adult, 230);
    $later = cpAdult();
    $skipped = cpPosts($later, 260, 100); // older than every post of $adult except the last 130
    $later->playerProfile->update(['date_of_birth' => null]); // no date of birth: never shown (B50)

    $pages = cpAllPages($this, null);
    expect(array_merge(...$pages))->toBe($ids)
        ->and(array_intersect(array_merge(...$pages), $skipped))->toBe([]);
    foreach ($pages as $page) {
        expect(count($page))->toBeLessThanOrEqual(100);
    }

    // Only the hidden author's posts are left after a cursor: rows read in a few batches, then the next cursor.
    $only = cpAdult();
    $onlyIds = cpPosts($only, 400, 1000);
    $only->playerProfile->update(['date_of_birth' => null]);
    $top = CommunityPost::find($onlyIds[0]);
    $page = cpOlder($this, null, ($top->created_at->getTimestamp() + 1).'.'.$top->id);
    expect($page['posts'])->toBe([])->and($page['more'])->not->toBeNull(); // 300 rows read, 100 left
    $page = cpOlder($this, null, $page['more']);
    expect($page)->toBe(['posts' => [], 'more' => null]);
});

it('marks likes on older pages for the viewer, as on the first page', function () {
    $ids = cpPosts(cpAdult(), 150);
    $fan = cpAdult();
    $this->actingAs($fan)->post(route('community.like', $ids[120]))->assertSessionHasNoErrors();

    $page = cpOlder($this, $fan, cpFirst($this, $fan)['more']);
    $liked = collect($page['posts'])->firstWhere('id', $ids[120]);
    expect($liked)->toMatchArray(['liked' => true, 'likes' => 1])
        ->and(collect($page['posts'])->where('liked', true)->count())->toBe(1);
    expect(collect(cpOlder($this, null, cpFirst($this, null)['more'])['posts'])->firstWhere('id', $ids[120]))
        ->toMatchArray(['liked' => false, 'likes' => 1]);
});

it('tells the page which report reasons hide a post at once, and the page has paging texts in 8 languages', function () {
    expect(cpFirst($this, null)['options']['hidesAtOnce'])->toBe(CommunityPost::HIDING_REPORT_TYPES);
    $dir = base_path('../packages/shared/src/i18n/locales');
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $messages = json_decode(file_get_contents("$dir/$lang.json"), true);
        foreach (['show', 'loading', 'none', 'error'] as $key) {
            expect($messages["community.more.$key"] ?? '')->not->toBe('', "$lang community.more.$key");
        }
    }
});
