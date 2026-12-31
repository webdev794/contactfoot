<?php

use App\Models\AuditLog;
use App\Models\Club;
use App\Models\CoachProfile;
use App\Models\CommunityPost;
use App\Models\CommunityPostLike;
use App\Models\Conversation;
use App\Models\Guardian;
use App\Models\PlayerProfile;
use App\Models\Report;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Inertia\Testing\AssertableInertia as Assert;

// Network › Community: guests read; signed-in adults post (club staff for their verified club); under-18s and players
// without a date of birth read, like and report only; one like per member and post; rule-based warning signs flag
// posts for moderators; reports for money / a minor at risk (or by several people) hide a post pending review;
// moderation through model methods writing audit_log. No contact starts from a post.

function cmProps($test, ?User $user): array
{
    $out = null;
    if ($user === null) {
        Auth::forgetGuards(); // a guest, even after actingAs() earlier in the test
    }
    ($user ? $test->actingAs($user) : $test)->get(route('community'))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $p->component('community/index');
            $out = $p->toArray()['props'];
        });

    return $out;
}

function cmPlayer(int $age = 21, array $profile = []): User
{
    return PlayerProfile::factory()->aged($age)->create(['position' => 'striker', 'residence_country' => 'GH', ...$profile])->user->fresh();
}

function cmPost(User $author, string $body = 'Has anyone done a trial in Norway?', string $category = 'question'): CommunityPost
{
    return CommunityPost::publish($author, $category, $body);
}

it('shows published posts to guests, signed with role and country, and is a built page', function () {
    $author = cmPlayer();
    cmPost($author, '<b>Hello</b> <script>alert(1)</script>');
    $props = cmProps($this, null);

    expect($props['posts'])->toHaveCount(1)
        ->and($props['posts'][0])->toMatchArray([
            'category' => 'question', 'author' => ['name' => $author->name, 'kind' => 'player', 'country' => 'GH'],
            'likes' => 0, 'liked' => false, 'mine' => false, 'hidden' => false,
            // Stored and sent as plain text: React shows it as text, never as HTML.
            'body' => '<b>Hello</b> <script>alert(1)</script>',
        ])
        ->and($props['viewer'])->toBe(['id' => null, 'postBlock' => null, 'postAs' => null])
        ->and($props['options']['categories'])->toBe(['question', 'tip', 'result', 'announcement']);
    // No email or phone of the author, and no way to contact them from a post.
    expect(json_encode($props['posts']))->not->toContain($author->email);
    $page = file_get_contents(resource_path('js/pages/community/index.tsx'));
    expect($page)->not->toContain('dangerouslySetInnerHTML')->not->toContain('messages.contact');
    expect(json_decode(file_get_contents(base_path('routes/pages.json')), true))->toContain(['id' => 'community', 'path' => '/community', 'built' => true]);
});

it('lets an adult post, tidies the text and refuses guests', function () {
    $player = cmPlayer();
    $this->post(route('community.store'), ['category' => 'tip', 'body' => 'x'])->assertRedirect(route('login'));

    $this->actingAs($player)->post(route('community.store'), ['category' => 'tip', 'body' => "  Sleep   well\r\n\r\n\r\n\r\nbefore a trial.  "])
        ->assertRedirect(route('community'))->assertSessionHasNoErrors();
    $post = CommunityPost::sole();
    expect($post->body)->toBe("Sleep well\n\nbefore a trial.")
        ->and($post->user_id)->toBe($player->id)->and($post->club_id)->toBeNull()
        ->and($post->status)->toBe('published')->and($post->flagged_at)->toBeNull();
    $props = cmProps($this, $player);
    expect($props['posts'][0]['mine'])->toBeTrue()
        ->and($props['viewer']['postAs'])->toBe(['name' => $player->name, 'kind' => 'player', 'country' => 'GH']);
});

it('validates posts with translation keys', function () {
    $player = cmPlayer();
    $this->actingAs($player)->post(route('community.store'), ['category' => 'gossip', 'body' => ''])
        ->assertSessionHasErrors(['category' => 'community.errors.category', 'body' => 'community.errors.body_required']);
    $this->actingAs($player)->post(route('community.store'), ['category' => 'tip', 'body' => str_repeat('a', CommunityPost::MAX_LENGTH + 1)])
        ->assertSessionHasErrors(['body' => 'community.errors.body_invalid']);
    $this->actingAs($player)->post(route('community.store'), ['category' => 'tip', 'body' => "  \n "])
        ->assertSessionHasErrors(['body' => 'community.errors.body_required']);
    expect(CommunityPost::count())->toBe(0);
});

it('keeps under-18s, players without a date of birth, guardians without consent and suspended accounts from posting; they still read (B50)', function () {
    $minor = cmPlayer(16);
    $noBirth = PlayerProfile::factory()->create(['date_of_birth' => null])->user->fresh();
    // A guardian whose link has no consent yet is still an account of unknown age (Q19).
    $guardian = User::factory()->create(['role' => 'player']);
    Guardian::create(['guardian_user_id' => $guardian->id, 'minor_user_id' => $minor->id, 'relationship' => 'parent', 'consent_at' => null]);
    $suspended = cmPlayer();
    $suspended->forceFill(['status' => 'suspended'])->save();
    $minorCoach = CoachProfile::factory()->create(['date_of_birth' => now()->subYears(17)->toDateString()])->user->fresh();

    foreach ([[$minor, 'minor'], [$noBirth, 'no_birth_date'], [$guardian, 'no_birth_date'], [$suspended, 'suspended'], [$minorCoach, 'minor']] as [$user, $reason]) {
        expect(cmProps($this, $user)['viewer'])->toMatchArray(['postBlock' => $reason, 'postAs' => null]);
        $this->actingAs($user)->post(route('community.store'), ['category' => 'tip', 'body' => 'Hello'])
            ->assertSessionHasErrors(['post' => 'community.errors.'.$reason]);
    }
    expect(CommunityPost::count())->toBe(0);
    expect(fn () => CommunityPost::publish($minor, 'tip', 'Hello'))->toThrow(AuthorizationException::class);

    // A coach without a date of birth is an adult account (Q17) and may post.
    $coach = CoachProfile::factory()->create(['date_of_birth' => null])->user->fresh();
    $this->actingAs($coach)->post(route('community.store'), ['category' => 'tip', 'body' => 'Hello'])->assertSessionHasNoErrors();
});

it('lets a consented guardian without a date of birth post, until the consent is withdrawn or the link removed (Q19, B76)', function () {
    $minor = cmPlayer(15);
    $guardian = User::factory()->create(['role' => 'player', 'name' => 'Akosua Mensah']);
    $link = Guardian::create(['guardian_user_id' => $guardian->id, 'minor_user_id' => $minor->id, 'relationship' => 'parent', 'consent_at' => now()]);

    expect(cmProps($this, $guardian)['viewer'])->toMatchArray(['postBlock' => null, 'postAs' => ['name' => 'Akosua Mensah', 'kind' => 'player', 'country' => null]]);
    $this->actingAs($guardian)->post(route('community.store'), ['category' => 'question', 'body' => 'Which boots for a 15-year-old winger?'])
        ->assertSessionHasNoErrors();
    expect(cmProps($this, null)['posts'])->toHaveCount(1);
    // The child stays an under-18: reads, doesn't post.
    expect(cmProps($this, $minor)['viewer']['postBlock'])->toBe('minor');

    // Consent withdrawn: unknown age again, the post is no longer shown and posting stops.
    $link->update(['consent_at' => null]);
    expect(cmProps($this, null)['posts'])->toBe([])
        ->and(cmProps($this, $guardian)['viewer']['postBlock'])->toBe('no_birth_date');
    $this->actingAs($guardian)->post(route('community.store'), ['category' => 'tip', 'body' => 'Hello'])
        ->assertSessionHasErrors(['post' => 'community.errors.no_birth_date']);
    $link->update(['consent_at' => now()]);
    expect(cmProps($this, null)['posts'])->toHaveCount(1);
    $link->delete();
    expect(cmProps($this, null)['posts'])->toBe([])
        ->and(CommunityPost::postBlockReason($guardian->fresh()))->toBe('no_birth_date');
});

it('lets club staff post only for their verified club, signed as the club, and hides club posts when the club loses verification', function () {
    $club = Club::factory()->verified()->create(['name' => 'Académie Horizon', 'country' => 'PT', 'level' => 'academy']);
    $staff = User::factory()->create(['role' => 'academy']);
    $club->members()->attach($staff->id, ['member_role' => 'owner']);
    $pending = Club::factory()->create(['name' => 'Étoile de Kribi']);
    $pendingStaff = User::factory()->create(['role' => 'club']);
    $pending->members()->attach($pendingStaff->id, ['member_role' => 'owner']);

    expect(cmProps($this, $pendingStaff)['viewer']['postBlock'])->toBe('club_unverified');
    $this->actingAs($pendingStaff)->post(route('community.store'), ['category' => 'announcement', 'body' => 'Trials soon'])
        ->assertSessionHasErrors(['post' => 'community.errors.club_unverified']);

    expect(cmProps($this, $staff)['viewer']['postAs'])->toBe(['name' => 'Académie Horizon', 'kind' => 'academy', 'country' => 'PT']);
    $this->actingAs($staff)->post(route('community.store'), ['category' => 'announcement', 'body' => 'Our U19 virtual trial is open.'])->assertSessionHasNoErrors();
    expect(CommunityPost::sole()->club_id)->toBe($club->id);
    $post = cmProps($this, null)['posts'][0];
    expect($post['author'])->toBe(['name' => 'Académie Horizon', 'kind' => 'academy', 'country' => 'PT'])
        ->and(json_encode($post))->not->toContain($staff->name);

    $club->forceFill(['verification_status' => 'pending'])->save();
    expect(cmProps($this, null)['posts'])->toBe([]);
});

it('counts one like per member and post, and lets members (also under-18s) unlike', function () {
    $post = cmPost(cmPlayer());
    $fan = cmPlayer();
    $minor = cmPlayer(16);

    $this->post(route('community.like', $post))->assertRedirect(route('login'));
    $this->actingAs($fan)->post(route('community.like', $post))->assertSessionHasNoErrors();
    $this->actingAs($fan)->post(route('community.like', $post))->assertSessionHasNoErrors();
    $this->actingAs($minor)->post(route('community.like', $post))->assertSessionHasNoErrors();
    expect(CommunityPostLike::count())->toBe(2);
    expect(cmProps($this, $fan)['posts'][0])->toMatchArray(['likes' => 2, 'liked' => true])
        ->and(cmProps($this, null)['posts'][0])->toMatchArray(['likes' => 2, 'liked' => false]);

    $this->actingAs($fan)->delete(route('community.unlike', $post))->assertSessionHasNoErrors();
    expect(CommunityPostLike::count())->toBe(1);

    $suspended = cmPlayer();
    $suspended->forceFill(['status' => 'suspended'])->save();
    $this->actingAs($suspended)->post(route('community.like', $post))->assertForbidden();
});

it('flags posts with warning signs for the moderators, without hiding them', function () {
    $author = cmPlayer();
    $this->actingAs($author)->post(route('community.store'), ['category' => 'announcement', 'body' => 'Trial in Europe: pay 100 000 FCFA, call me on +225 07 12 34 56 78'])
        ->assertSessionHasNoErrors();
    $post = CommunityPost::sole();
    expect($post->flags)->toBe(['asks_for_money'])->and($post->flagged_at)->not->toBeNull()->and($post->status)->toBe('published')
        ->and(AuditLog::where('action', 'community_post.flagged')->where('target_id', $post->id)->exists())->toBeTrue();
    // Readers see it with the same rule-based warning as Messages (in the browser).
    expect(cmProps($this, null)['posts'])->toHaveCount(1);

    // A low-risk sign alone ("today") is not flagged.
    $calm = cmPost($author, 'We won 3-1 today, great match!', 'result');
    expect($calm->flags)->toBe(['urgency'])->and($calm->flagged_at)->toBeNull();

    // B227: "momo" as a verb before an amount is a request; B228: a player called Momo in a list of scorers is not.
    $this->actingAs($author)->post(route('community.store'), ['category' => 'announcement', 'body' => 'Momo-moi 20 000 F avant l\'essai'])
        ->assertSessionHasNoErrors();
    $momo = CommunityPost::latest('id')->first();
    expect($momo->flags)->toBe(['asks_for_money'])->and($momo->flagged_at)->not->toBeNull();
    $scorers = cmPost($author, "Goals: Momo 23', Sarr 41'", 'result');
    expect($scorers->flags)->toBeNull()->and($scorers->flagged_at)->toBeNull();
});

it('hides a post reported for money or a minor at risk, or by three people, pending review, and tells the author', function () {
    $author = cmPlayer();
    $money = cmPost($author, 'Trials in Europe');
    $minorRisk = cmPost($author, 'Young players, come to my camp');
    $spam = cmPost($author, 'Visit my page');
    $reporter = cmPlayer(16); // under-18s report too

    // B105: the reason must be chosen (nothing preselected); none → error, nothing saved or hidden.
    $this->actingAs($reporter)->post(route('community.report', $money), ['type' => ''])->assertSessionHasErrors(['type' => 'community.errors.report_type']);
    expect(Report::count())->toBe(0)->and($money->fresh()->status)->toBe('published');

    $this->actingAs($reporter)->post(route('community.report', $money), ['type' => 'asks_for_money', 'anonymous' => true, 'description' => 'Asked 50 000 F'])
        ->assertSessionHasNoErrors();
    $this->actingAs($reporter)->post(route('community.report', $money), ['type' => 'asks_for_money'])->assertNotFound(); // already hidden
    expect($money->fresh())->toMatchArray(['status' => 'hidden', 'hidden_reason' => 'reported_asks_for_money'])
        ->and(Report::sole())->toMatchArray(['type' => 'asks_for_money', 'is_anonymous' => true, 'reportable_id' => $money->id])
        ->and($author->notifications()->where('type', 'notifications.community_post_hidden')->count())->toBe(1)
        ->and(AuditLog::where('action', 'community_post.hidden')->where('target_id', $money->id)->value('actor_id'))->toBeNull();

    $this->actingAs($reporter)->post(route('community.report', $minorRisk), ['type' => 'minor_safety'])->assertSessionHasNoErrors();
    expect($minorRisk->fresh()->status)->toBe('hidden');

    // Other reasons: one report keeps it shown; three different people hide it.
    foreach (range(1, 3) as $i) {
        $who = cmPlayer();
        $this->actingAs($who)->post(route('community.report', $spam), ['type' => 'spam'])->assertSessionHasNoErrors();
        $this->actingAs($who)->post(route('community.report', $spam), ['type' => 'spam'])->assertSessionHasNoErrors(); // stored once
        expect($spam->fresh()->status)->toBe($i < 3 ? 'published' : 'hidden');
    }
    expect(Report::where('reportable_id', $spam->id)->count())->toBe(3);

    // Others no longer see the hidden posts; the author sees them, marked hidden; the bell links to Community.
    expect(cmProps($this, null)['posts'])->toBe([]);
    $own = cmProps($this, $author)['posts'];
    expect(collect($own)->pluck('hidden')->unique()->all())->toBe([true])->and($own)->toHaveCount(3);
    $this->actingAs($author)->getJson(route('notifications.index'))->assertJsonPath('items.0.href', route('community'));
    // The report shows in the reporter's "My reports" on Contactfoot Protect.
    $this->actingAs($reporter)->get(route('protect'))->assertInertia(fn (Assert $p) => $p->where('myReports.0.about.kind', 'community_post'));
    // Nobody reports or likes their own post.
    $this->actingAs($author)->post(route('community.report', cmPost($author)), ['type' => 'spam'])->assertNotFound();
});

it('lets admins hide, approve or remove posts through model methods that write the audit log', function () {
    $admin = User::factory()->admin()->create();
    $post = cmPost(cmPlayer(), 'Pay the fee by Orange Money');
    expect(fn () => $post->hide(cmPlayer()))->toThrow(AuthorizationException::class);

    $post->hide($admin, 'checking');
    expect($post->fresh()->status)->toBe('hidden');
    expect($post->fresh()->flagged_at)->not->toBeNull();
    $post->approve($admin);
    // Approving clears the flag (the moderator checked it); the warning signs found stay in flags.
    expect($post->fresh())->toMatchArray(['status' => 'published', 'hidden_reason' => null, 'reviewed_by' => $admin->id, 'flagged_at' => null])
        ->and($post->fresh()->flags)->toBe(['asks_for_money']);
    $post->remove($admin, 'scam');
    expect($post->fresh()->status)->toBe('removed')
        ->and(AuditLog::where('actor_id', $admin->id)->where('target_id', $post->id)->pluck('action')->all())
        ->toBe(['community_post.hidden', 'community_post.approved', 'community_post.removed']);
    expect(cmProps($this, null)['posts'])->toBe([]);
    $this->actingAs(cmPlayer())->post(route('community.like', $post))->assertNotFound();
});

it('needs three new reporters to hide again a post a moderator approved (B78)', function () {
    $admin = User::factory()->admin()->create();
    $post = cmPost(cmPlayer(), 'Visit my page');
    $first = collect(range(1, 3))->map(fn () => cmPlayer());
    $first->each(fn (User $u) => $this->actingAs($u)->post(route('community.report', $post), ['type' => 'spam']));
    expect($post->fresh()->status)->toBe('hidden');

    $this->travel(1)->minutes();
    $post->fresh()->approve($admin);
    $this->travel(1)->minutes();
    // An earlier reporter with a new reason, then a new reporter: still shown (2 reporters since the approval).
    $this->actingAs($first[0])->post(route('community.report', $post), ['type' => 'harassment'])->assertSessionHasNoErrors();
    $this->actingAs(cmPlayer())->post(route('community.report', $post), ['type' => 'other'])->assertSessionHasNoErrors();
    expect($post->fresh()->status)->toBe('published');
    $this->actingAs(cmPlayer())->post(route('community.report', $post), ['type' => 'spam'])->assertSessionHasNoErrors();
    expect($post->fresh()->toArray())->toMatchArray(['status' => 'hidden', 'hidden_reason' => 'reported_by_several']);
    // A report for money still hides an approved post at once.
    $post->fresh()->approve($admin);
    $this->travel(1)->minutes();
    $this->actingAs(cmPlayer())->post(route('community.report', $post), ['type' => 'asks_for_money'])->assertSessionHasNoErrors();
    expect($post->fresh()->status)->toBe('hidden');
});

it('lets the author delete their post (kept for the moderators), and no one else', function () {
    $author = cmPlayer();
    $post = cmPost($author);
    $this->actingAs(cmPlayer())->delete(route('community.destroy', $post))->assertNotFound();
    $this->actingAs($author)->delete(route('community.destroy', $post))->assertRedirect(route('community'));
    expect($post->fresh()->status)->toBe('deleted')->and(cmProps($this, $author)['posts'])->toBe([]);
    $this->actingAs($author)->delete(route('community.destroy', $post))->assertNotFound();
});

it('leaves out posts of an author who is now under 18 or suspended', function () {
    $author = cmPlayer();
    cmPost($author);
    $author->playerProfile->update(['date_of_birth' => now()->subYears(16)->toDateString()]);
    expect(cmProps($this, null)['posts'])->toBe([]);

    $other = cmPlayer();
    $post = cmPost($other);
    $other->forceFill(['status' => 'suspended'])->save();
    expect(cmProps($this, null)['posts'])->toBe([]);
    $this->actingAs(cmPlayer())->post(route('community.like', $post))->assertNotFound();
});

it('never starts a conversation from Community', function () {
    $post = cmPost(cmPlayer());
    $minor = cmPlayer(16);
    $this->actingAs($minor)->post(route('community.like', $post));
    $this->actingAs(cmPlayer())->post(route('community.report', $post), ['type' => 'spam']);
    expect(Conversation::count())->toBe(0);
});

it('seeds the demo posts once and keeps the members\' own changes', function () {
    $this->seed(DemoSeeder::class);
    $posts = CommunityPost::orderBy('id')->get();
    expect($posts->pluck('category')->all())->toBe(['tip', 'announcement', 'result', 'question'])
        // Newest first on the page, as in the design.
        ->and(collect(cmProps($this, null)['posts'])->pluck('category')->all())->toBe(['tip', 'announcement', 'result', 'question'])
        ->and($posts[1]->club->name)->toBe('Académie Horizon')
        ->and($posts->whereNotNull('flagged_at'))->toHaveCount(0)
        ->and(CommunityPostLike::count())->toBe(22)
        ->and(AuditLog::where('action', DemoSeeder::COMMUNITY_SEEDED_ACTION)->count())->toBe(1);

    $posts[0]->deleteByAuthor($posts[0]->user);
    $posts[1]->unlike(User::where('email', 'test@example.com')->first());
    $this->seed(DemoSeeder::class);
    expect(CommunityPost::count())->toBe(4)->and($posts[0]->fresh()->status)->toBe('deleted')
        ->and(CommunityPostLike::count())->toBe(21);
});

it('exports posts and likes with the account data, and erases them with the account', function () {
    $author = cmPlayer();
    $post = cmPost($author);
    $post->like($author);
    $this->actingAs($author)->getJson(route('account.export'))->assertOk()
        ->assertJsonPath('communityPosts.0.body', 'Has anyone done a trial in Norway?')
        ->assertJsonPath('communityPostLikes.0.community_post_id', $post->id);
    $author->delete();
    expect(CommunityPost::count())->toBe(0)->and(CommunityPostLike::count())->toBe(0);
});

it('keeps reported or flagged posts for the moderators as "Deleted user" when the author erases the account (B79)', function () {
    $author = cmPlayer();
    $fan = cmPlayer();
    $plain = cmPost($author, 'Has anyone done a trial in Norway?');
    $liked = cmPost($author, 'Great match today');
    $flagged = cmPost($author, 'Pay 50000 FCFA fees by Western Union for a guaranteed contract');
    $reported = cmPost($author, 'Visit my page');
    $scam = cmPost($author, 'Pay the fee by Orange Money');
    $liked->like($fan);
    $flagged->like($fan);
    $reporter = cmPlayer();
    $this->actingAs($reporter)->post(route('community.report', $reported), ['type' => 'spam'])->assertSessionHasNoErrors();
    $this->actingAs($reporter)->post(route('community.report', $scam), ['type' => 'asks_for_money'])->assertSessionHasNoErrors();
    $scam->fresh()->deleteByAuthor($author); // deleted by the author after the report: still kept
    $own = cmPost($fan, 'My own post');
    $own->like($author);
    expect($flagged->fresh()->flagged_at)->not->toBeNull()->and($plain->fresh()->flagged_at)->toBeNull();

    $this->actingAs($author)->delete('/settings/profile', ['password' => 'password'])->assertRedirect('/');
    expect(User::find($author->id))->toBeNull();

    // Plain posts go with their likes; reported / flagged ones stay with no author and keep their status and likes.
    expect(CommunityPost::whereKey([$plain->id, $liked->id])->exists())->toBeFalse()
        ->and(CommunityPost::whereKey([$flagged->id, $reported->id, $scam->id])->pluck('user_id')->all())->toBe([null, null, null])
        ->and($scam->fresh()->status)->toBe('deleted')
        ->and(CommunityPostLike::where('community_post_id', $flagged->id)->count())->toBe(1)
        ->and(CommunityPostLike::where('community_post_id', $liked->id)->exists())->toBeFalse()
        // The account's own likes go.
        ->and(CommunityPostLike::where('community_post_id', $own->id)->exists())->toBeFalse();

    // Reports still point at their post: Protect "My reports" says "A Community post", the admin counter is unchanged.
    expect(Report::where('reportable_type', (new CommunityPost)->getMorphClass())->pluck('reportable_id')->sort()->values()->all())
        ->toBe(collect([$reported->id, $scam->id])->sort()->values()->all())
        ->and(Report::whereIn('status', ['open', 'reviewing'])->get()->every(fn (Report $r) => $r->reportable instanceof CommunityPost))->toBeTrue();
    $this->actingAs($reporter)->get(route('protect'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->where('myReports.0.about', ['kind' => 'community_post', 'text' => null])
        ->where('myReports.1.about', ['kind' => 'community_post', 'text' => null]));

    // Not shown to anyone any more (kept for moderators only), and nobody can like or report them.
    expect(collect(cmProps($this, $reporter)['posts'])->pluck('id')->all())->toBe([$own->id]);
    $this->actingAs($fan)->post(route('community.like', $reported))->assertNotFound();
    $this->actingAs($fan)->post(route('community.report', $flagged), ['type' => 'spam'])->assertNotFound();
    // Nothing of the author is left on the kept posts (no name, no id).
    $kept = CommunityPost::with('user')->find($flagged->id);
    expect($kept->user)->toBeNull()->and($kept->user_id)->toBeNull()
        ->and(json_encode($kept->toArray()))->not->toContain($author->name)->not->toContain($author->email);
});

it('has every Community text in all 8 languages, read from the page', function () {
    $dir = base_path('../packages/shared/src/i18n/locales');
    $source = file_get_contents(resource_path('js/pages/community/index.tsx')).file_get_contents(app_path('Http/Controllers/CommunityController.php'));
    preg_match_all("/'((?:community|opportunities|messages|agents|passport|pages|nav|home)(?:\\.[a-z_]+)+)'/", $source, $m);
    // Route names are not texts.
    $texts = array_diff($m[1], ['community.store', 'community.destroy', 'community.like', 'community.unlike', 'community.report', 'community.older']);
    $keys = array_unique([...$texts, 'notifications.community_post_hidden', 'protect.mine.community_post', 'messages.deleted_user',
        ...array_map(fn ($c) => "community_categories.$c", ['question', 'tip', 'result', 'announcement']),
        ...array_map(fn ($r) => "community.errors.$r", ['suspended', 'minor', 'no_birth_date', 'club_unverified'])]);
    expect(count($keys))->toBeGreaterThan(35);
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $messages = json_decode(file_get_contents("$dir/$lang.json"), true);
        expect(array_values(array_filter($keys, fn ($k) => ! isset($messages[$k]))))->toBe([], "$lang is missing keys");
        expect($messages['community.form.as'])->toContain('{who}');
    }
});
