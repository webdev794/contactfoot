<?php

use App\Models\AdminDecision;
use App\Models\AgentProfile;
use App\Models\AuditLog;
use App\Models\Club;
use App\Models\ClubDocument;
use App\Models\CoachProfile;
use App\Models\Offer;
use App\Models\PhotographerProfile;
use App\Models\PlayerProfile;
use App\Models\Report;
use App\Models\SponsorProfile;
use App\Models\SponsorText;
use App\Models\User;
use App\Services\OfferBoard;
use Illuminate\Auth\Access\AuthorizationException;
use Inertia\Testing\AssertableInertia as Assert;

// Administration part 1 (decisions.md 2026-12-23): the moderation console's frame, the Verifications tab (clubs and
// academies, licences of agents and coaches, photographer and sponsor profiles) and the Accounts tab (find members,
// suspend or reactivate with a reason). Admin accounts only; every decision through model methods with audit_log, a row
// in admin_decisions and the member's bell; the public pages show the result.

function admAdmin(string $name = 'Team Admin'): User
{
    return User::factory()->admin()->create(['name' => $name]);
}

/** Props of an Administration tab as $user sees it. */
function admProps($test, User $user, string $route = 'admin', array $query = []): array
{
    $out = null;
    $test->actingAs($user)->get(route($route, $query))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out, $route) {
            $p->component($route === 'admin' ? 'admin/verifications' : 'admin/accounts');
            $out = $p->toArray()['props'];
        });

    return $out;
}

/** One item of the Verifications tab (waiting or decided list), or null. */
function admItem(array $props, string $kind, int $id, string $list = 'waiting'): ?array
{
    return collect($props['sections'][$kind][$list])->firstWhere('id', $id);
}

/** Sends a decision on an item as the page does (with the state and version it showed). */
function admDecide($test, User $admin, string $kind, int $id, string $decision, ?string $reason = null, ?array $item = null)
{
    $item ??= admItem(admProps($test, $admin), $kind, $id) ?? admItem(admProps($test, $admin), $kind, $id, 'decided');

    return $test->actingAs($admin)->from(route('admin'))->post(route('admin.verifications.decide', ['kind' => $kind, 'id' => $id]), [
        'decision' => $decision, 'state' => $item['state'] ?? 'waiting', 'version' => $item['version'] ?? 'x', 'reason' => $reason,
    ]);
}

/** A club waiting for verification, with its owner, a staff member and a federation document. */
function admClub(string $name = 'Etoile de Kribi', array $over = []): array
{
    $club = Club::factory()->create(['name' => $name, 'country' => 'CM', 'city' => 'Kribi', ...$over]);
    $owner = User::factory()->club()->create(['name' => 'Owner '.$name, 'email' => 'owner'.$club->id.'@example.com']);
    $staff = User::factory()->club()->create(['name' => 'Staff '.$name]);
    $club->members()->attach($owner->id, ['member_role' => 'owner']);
    $club->members()->attach($staff->id, ['member_role' => 'staff']);
    ClubDocument::factory()->create(['club_id' => $club->id, 'original_name' => 'fecafoot-affiliation.pdf']);

    return [$club->fresh(), $owner, $staff];
}

function admAgent(string $name = 'Karim Benali', array $profile = []): AgentProfile
{
    $user = User::factory()->create(['role' => 'agent', 'name' => $name]);

    return AgentProfile::create([
        'user_id' => $user->id, 'country' => 'MA', 'work_countries' => ['FR'], 'languages' => ['fr'],
        'licence_number' => 'DEMO-'.$user->id, 'licence_body' => 'FIFA', 'listed' => true, ...$profile,
    ])->fresh();
}

function admCoach(string $name = 'Moussa Traore', array $profile = []): CoachProfile
{
    return CoachProfile::factory()->create([
        'name' => $name, 'declared_licence' => 'CAF B', 'speciality' => 'youth_coach', 'residence_country' => 'SN',
        'availability_status' => 'available', 'listed' => true, ...$profile,
    ])->fresh();
}

function admPhotographer(string $studio = 'Studio Lagune Sport'): PhotographerProfile
{
    $user = User::factory()->create(['role' => 'photographer', 'name' => 'Kwame '.$studio]);

    return PhotographerProfile::create([
        'user_id' => $user->id, 'name' => $studio, 'city' => 'Abidjan', 'country' => 'CI', 'services' => ['full_match'],
        'rate_from' => 25000, 'rate_currency' => 'XOF', 'delivery_hours' => 48, 'listed' => true,
    ])->fresh();
}

/** A listed sponsor programme whose texts the team approved (part 2b, B84: players see approved texts only). */
function admSponsor(string $brand = 'Atlas Sportswear'): SponsorProfile
{
    $user = User::factory()->create(['role' => 'sponsor', 'name' => 'Owner of '.$brand]);
    $profile = SponsorProfile::create([
        'user_id' => $user->id, 'name' => $brand, 'kind' => 'kit_supplier', 'country' => 'MA',
        'offer' => 'Full kit for 20 young players each season.', 'listed' => true,
    ]);
    SponsorText::where('sponsor_profile_id', $profile->id)->update(['status' => SponsorText::APPROVED, 'decided_at' => now()]);

    return $profile->fresh();
}

/** The bell notifications of $user, newest first: key, params and page (in the order written: several share a second). */
function admBells(User $user): array
{
    return $user->notifications()->reorder()->get()->reverse()->map(fn ($n) => $n->data)->values()->all();
}

/** A directory page's list as a guest sees it. */
function admPublic($test, string $route, string $list): array
{
    $out = null;
    $test->get(route($route))->assertOk()->assertInertia(function (Assert $p) use (&$out, $list) {
        $out = $p->toArray()['props'][$list];
    });

    return $out;
}

// ---- Access ------------------------------------------------------------------------------------------------------------

it('opens the console only to active admin accounts', function () {
    [$club] = admClub();
    $agent = admAgent()->user;
    $posts = fn () => [
        [route('admin.verifications.decide', ['kind' => 'club', 'id' => $club->id]), ['decision' => 'verify', 'state' => 'waiting', 'version' => 'x']],
        [route('admin.accounts.suspend', $agent->id), ['status' => 'active', 'reason' => 'Fake agent']],
        [route('admin.accounts.reactivate', $agent->id), ['status' => 'suspended', 'reason' => 'Checked again']],
    ];

    // Guests are sent to sign in.
    foreach ([route('admin'), route('admin.accounts')] as $url) {
        $this->get($url)->assertRedirect(route('login'));
    }
    foreach ($posts() as [$url, $data]) {
        $this->post($url, $data)->assertRedirect(route('login'));
    }

    // Every other account type, and a suspended admin: 403, nothing changes.
    $others = collect(['player', 'coach', 'club', 'academy', 'agent', 'scout', 'photographer', 'sponsor'])
        ->map(fn (string $role) => User::factory()->create(['role' => $role]))
        ->push(User::factory()->admin()->suspended()->create());
    foreach ($others as $user) {
        foreach ([route('admin'), route('admin.accounts', ['q' => 'karim'])] as $url) {
            $this->actingAs($user)->get($url)->assertForbidden();
        }
        foreach ($posts() as [$url, $data]) {
            $this->actingAs($user)->post($url, $data)->assertForbidden();
        }
        $this->actingAs($user)->get(route('home'))->assertInertia(fn (Assert $p) => $p->where('auth.isAdmin', false));
    }
    expect($club->fresh()->verification_status)->toBe('pending')
        ->and($agent->fresh()->status)->toBe('active')
        ->and(AdminDecision::count())->toBe(0)
        ->and(AuditLog::count())->toBe(0);

    $admin = admAdmin();
    $this->actingAs($admin)->get(route('home'))->assertInertia(fn (Assert $p) => $p->where('auth.isAdmin', true));
    admProps($this, $admin);
    admProps($this, $admin, 'admin.accounts');

    // The model methods refuse a suspended admin too (not only the page).
    $suspended = User::factory()->admin()->suspended()->create();
    expect(fn () => $club->verify($suspended))->toThrow(AuthorizationException::class)
        ->and(fn () => admAgent('Other Agent')->markCheckedBy($suspended))->toThrow(AuthorizationException::class)
        ->and(fn () => $agent->suspendBy($suspended))->toThrow(AuthorizationException::class)
        ->and(fn () => $agent->suspendBy($agent))->toThrow(AuthorizationException::class);
});

it('gives a suspended admin the ordinary Home, with no counter or step leading to the console (B151)', function () {
    admClub();
    Report::create(['reporter_id' => User::factory()->create()->id, 'type' => 'other', 'subject' => 'A user', 'description' => 'Not about an offer']);
    $suspended = User::factory()->admin()->suspended()->create();

    $this->actingAs($suspended)->get(route('home'))->assertInertia(function (Assert $p) {
        $props = $p->toArray()['props'];
        expect($props['mode'])->toBe('member')
            ->and(collect($props['counters'])->pluck('page')->all())->not->toContain('admin')
            ->and(collect($props['nextSteps'])->pluck('page')->all())->not->toContain('admin');
    });
    // An active admin keeps the moderation queue.
    $this->actingAs(admAdmin())->get(route('home'))->assertInertia(fn (Assert $p) => $p->where('mode', 'admin')
        ->where('nextSteps.0.key', 'home.steps.verify_clubs'));
});

it('shows the console frame with read-only counters and is a built page', function () {
    admClub();
    admAgent();
    admPhotographer();
    $player = User::factory()->create(['role' => 'player']);
    $reported = Offer::factory()->published()->create();
    Report::create(['reporter_id' => $player->id, 'type' => 'fake_club', 'reportable_type' => Offer::class, 'reportable_id' => $reported->id, 'description' => 'Strange club']);
    Report::create(['reporter_id' => $player->id, 'type' => 'other', 'reportable_type' => Offer::class, 'reportable_id' => $reported->id, 'description' => 'Again']);
    $handled = Offer::factory()->published()->create();
    Report::create(['reporter_id' => $player->id, 'type' => 'other', 'reportable_type' => Offer::class, 'reportable_id' => $handled->id, 'description' => 'Old'])
        ->forceFill(['status' => 'resolved'])->save();
    Report::create(['reporter_id' => $player->id, 'type' => 'other', 'subject' => 'A user', 'description' => 'Not about an offer']);

    $props = admProps($this, admAdmin());
    // Open reports: 3 not handled (2 about one offer, 1 about a user); one offer with an open report; 3 items waiting.
    expect($props['counters'])->toBe(['open_reports' => 3, 'verifications' => 3, 'suspicious_offers' => 1])
        ->and($props['stats'])->toHaveKeys(['open_offers'])
        ->and(array_keys($props['sections']))->toBe(['club', 'agent', 'coach', 'photographer', 'sponsor'])
        ->and($props['options'])->toBe(['maxReason' => 300, 'minReason' => 3, 'maxWaiting' => 100, 'maxDecided' => 30]);

    $page = collect(json_decode(file_get_contents(base_path('routes/pages.json')), true))->firstWhere('id', 'admin');
    expect($page['built'])->toBeTrue()->and($page['adminOnly'])->toBeTrue();
});

// ---- Verifications: clubs -------------------------------------------------------------------------------------------------

it('lists clubs waiting for verification with what the admin checks, and verifies one with audit, history and bells', function () {
    [$club, $owner, $staff] = admClub();
    $admin = admAdmin();

    $item = admItem(admProps($this, $admin), 'club', $club->id);
    expect($item)->toMatchArray(['kind' => 'club', 'state' => 'waiting', 'name' => 'Etoile de Kribi', 'country' => 'CM', 'city' => 'Kribi', 'decision' => null])
        ->and($item['members'])->toBe([
            ['name' => 'Owner Etoile de Kribi', 'email' => $owner->email, 'role' => 'owner'],
            ['name' => 'Staff Etoile de Kribi', 'email' => $staff->email, 'role' => 'staff'],
        ])
        ->and($item['documents'][0])->toMatchArray(['type' => 'federation_registration', 'name' => 'fecafoot-affiliation.pdf']);

    admDecide($this, $admin, 'club', $club->id, 'verify', 'not kept', $item)->assertRedirect(route('admin'))->assertSessionHasNoErrors();

    $club->refresh();
    expect($club->verification_status)->toBe('verified')
        ->and($club->verified_by)->toBe($admin->id)
        ->and(AuditLog::where('action', 'club.verified')->where('actor_id', $admin->id)->where('target_id', $club->id)->count())->toBe(1)
        ->and(AdminDecision::sole()->only(['kind', 'decision', 'club_id', 'user_id', 'reason', 'decided_by']))->toBe([
            'kind' => 'club', 'decision' => 'verified', 'club_id' => $club->id, 'user_id' => null, 'reason' => null, 'decided_by' => $admin->id,
        ]);
    foreach ([$owner, $staff] as $member) {
        expect(admBells($member))->toBe([['key' => 'notifications.admin_club_verified', 'params' => ['club' => 'Etoile de Kribi'], 'admin_page' => 'club_offers']]);
        $this->actingAs($member)->getJson(route('notifications.index'))->assertJsonPath('items.0.href', route('club_offers'));
    }

    $props = admProps($this, $admin);
    expect(admItem($props, 'club', $club->id))->toBeNull()
        ->and(admItem($props, 'club', $club->id, 'decided'))->toMatchArray(['state' => 'verified'])
        ->and(admItem($props, 'club', $club->id, 'decided')['decision'])->toMatchArray(['decision' => 'verified', 'by' => 'Team Admin', 'reason' => null])
        ->and($props['counters']['verifications'])->toBe(0);
});

it('refuses a club with a reason shown to its staff only, and undoing waits again', function () {
    [$club, $owner] = admClub();
    $admin = admAdmin();
    $item = admItem(admProps($this, $admin), 'club', $club->id);

    // A refusal needs a reason of 3 to 300 characters (after cleaning).
    foreach ([null, '', '   ', 'ab', str_repeat('x', 301)] as $bad) {
        admDecide($this, $admin, 'club', $club->id, 'refuse', $bad, $item)->assertSessionHasErrors(['reason' => 'admin.errors.reason']);
    }
    expect($club->fresh()->verification_status)->toBe('pending')->and(AdminDecision::count())->toBe(0);

    admDecide($this, $admin, 'club', $club->id, 'refuse', "  The federation   letter\nis not readable.  ", $item)->assertSessionHasNoErrors();
    expect($club->fresh()->verification_status)->toBe('rejected')
        ->and(AuditLog::where('action', 'club.rejected')->count())->toBe(1)
        ->and(AdminDecision::sole()->reason)->toBe('The federation letter is not readable.')
        ->and(admBells($owner)[0])->toBe(['key' => 'notifications.admin_club_refused', 'params' => ['club' => 'Etoile de Kribi', 'reason' => 'The federation letter is not readable.'], 'admin_page' => 'club_offers']);

    // The club's staff see the reason on My posted offers; nobody else gets it.
    $this->actingAs($owner)->get(route('club_offers'))->assertInertia(fn (Assert $p) => $p
        ->where('clubs.0.verification', 'rejected')->where('clubs.0.refused_reason', 'The federation letter is not readable.'));
    expect($this->get(route('clubs'))->getContent())->not->toContain('not readable');

    $decided = admItem(admProps($this, $admin), 'club', $club->id, 'decided');
    expect($decided['state'])->toBe('refused')->and($decided['decision']['reason'])->toBe('The federation letter is not readable.');

    admDecide($this, $admin, 'club', $club->id, 'undo', null, $decided)->assertSessionHasNoErrors();
    expect($club->fresh()->verification_status)->toBe('pending')
        ->and(AuditLog::where('action', 'club.pending')->count())->toBe(1)
        ->and(AdminDecision::latest('id')->first()->decision)->toBe('undone')
        ->and(admBells($owner)[0]['key'])->toBe('notifications.admin_club_pending');
    $this->actingAs($owner)->get(route('club_offers'))->assertInertia(fn (Assert $p) => $p->where('clubs.0.refused_reason', null));
    expect(admItem(admProps($this, $admin), 'club', $club->id)['decision'])->toMatchArray(['decision' => 'undone', 'by' => 'Team Admin']);
});

it('hides the published offers of a club whose verification is undone (Q11) and does not republish them', function () {
    [$club, $owner] = admClub();
    $admin = admAdmin();
    admDecide($this, $admin, 'club', $club->id, 'verify')->assertSessionHasNoErrors();
    $offer = Offer::factory()->create(['club_id' => $club->id]);
    $offer->publish();
    expect($offer->fresh()->status)->toBe('published');

    admDecide($this, $admin, 'club', $club->id, 'undo')->assertSessionHasNoErrors();
    expect($club->fresh()->verification_status)->toBe('pending')
        ->and($offer->fresh()->status)->toBe('hidden')
        ->and(admBells($owner)[0]['key'])->toBe('notifications.admin_club_unverified');

    admDecide($this, $admin, 'club', $club->id, 'verify')->assertSessionHasNoErrors();
    expect($offer->fresh()->status)->toBe('hidden')
        ->and(AdminDecision::pluck('decision')->all())->toBe(['verified', 'undone', 'verified']);
});

it('tells the club\'s staff to reopen the hidden offers themselves once the club is verified again (B150)', function () {
    // Re-verifying never republishes them (Q11, as decided), so the bell must not promise they come back: it names the
    // page where staff reopen them (My posted offers, by its menu name in each language).
    $dir = base_path('../packages/shared/src/i18n/locales');
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $texts = json_decode(file_get_contents("$dir/$lang.json"), true);
        expect($texts['notifications.admin_club_unverified'])->toContain('{club}')->toContain($texts['nav.club_offers']);
    }
    expect(json_decode(file_get_contents("$dir/en.json"), true)['notifications.admin_club_unverified'])
        ->toBe('{club} is no longer verified: its published offers are hidden. Once Contactfoot verifies it again, reopen them on "My posted offers".');
});

it('applies a decision only to what the admin saw', function () {
    [$club] = admClub();
    $admin = admAdmin();
    $other = admAdmin('Second Admin');
    $item = admItem(admProps($this, $admin), 'club', $club->id);

    // A wrong version or state: nothing saved.
    admDecide($this, $admin, 'club', $club->id, 'verify', null, [...$item, 'version' => 'abc'])->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    admDecide($this, $admin, 'club', $club->id, 'undo', null, $item)->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    expect($club->fresh()->verification_status)->toBe('pending');

    // The club changed its facts after the page was loaded.
    $club->forceFill(['name' => 'Etoile de Kribi FC'])->save();
    admDecide($this, $admin, 'club', $club->id, 'verify', null, $item)->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    expect($club->fresh()->verification_status)->toBe('pending');

    // Two admins on the same club: the second decision (on the old page) is refused.
    $fresh = admItem(admProps($this, $admin), 'club', $club->id);
    admDecide($this, $other, 'club', $club->id, 'verify', null, $fresh)->assertSessionHasNoErrors();
    admDecide($this, $admin, 'club', $club->id, 'refuse', 'Fake documents', $fresh)->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    expect($club->fresh()->verification_status)->toBe('verified')->and(AdminDecision::count())->toBe(1);

    // A decision another kind does not have.
    admDecide($this, $admin, 'club', $club->id, 'check')->assertSessionHasErrors(['decision' => 'admin.errors.invalid']);
    $agent = admAgent();
    admDecide($this, $admin, 'agent', $agent->id, 'verify')->assertSessionHasErrors(['decision' => 'admin.errors.invalid']);
    expect($agent->fresh()->checkState())->toBe('declared');
});

it('answers crafted ids and kinds with 404', function () {
    $admin = admAdmin();
    $agent = admAgent();
    $coach = admCoach();
    $data = ['decision' => 'check', 'state' => 'waiting', 'version' => 'x'];

    foreach (['user', 'offer', 'admin', 'Club'] as $kind) {
        $this->actingAs($admin)->post("/admin/verifications/$kind/{$agent->id}", $data)->assertNotFound();
    }
    $this->actingAs($admin)->post('/admin/verifications/agent/abc', $data)->assertNotFound();
    $this->actingAs($admin)->post(route('admin.verifications.decide', ['kind' => 'club', 'id' => 999999]), ['decision' => 'verify', 'state' => 'waiting', 'version' => 'x'])->assertNotFound();
    $this->actingAs($admin)->post(route('admin.verifications.decide', ['kind' => 'sponsor', 'id' => 999999]), $data)->assertNotFound();

    // A profile left on an account of another type is not an agent's or a coach's licence.
    $agent->user->forceFill(['role' => 'player'])->save();
    $this->actingAs($admin)->post(route('admin.verifications.decide', ['kind' => 'agent', 'id' => $agent->id]), $data)->assertNotFound();
    $coach->user->forceFill(['role' => 'agent'])->save();
    $this->actingAs($admin)->post(route('admin.verifications.decide', ['kind' => 'coach', 'id' => $coach->id]), $data)->assertNotFound();

    $this->actingAs($admin)->post('/admin/accounts/999999/suspend', ['status' => 'active', 'reason' => 'Fake'])->assertNotFound();
    $this->actingAs($admin)->post('/admin/accounts/abc/suspend', ['status' => 'active', 'reason' => 'Fake'])->assertNotFound();
    expect(AdminDecision::count())->toBe(0)->and(AuditLog::count())->toBe(0);
});

// ---- Verifications: licences and profiles ---------------------------------------------------------------------------------

it('checks an agent licence: badge on the directory and Protect, history and bell; a changed licence asks again', function () {
    $agent = admAgent();
    $admin = admAdmin();
    $item = admItem(admProps($this, $admin), 'agent', $agent->id);
    expect($item)->toMatchArray(['state' => 'waiting', 'name' => 'Karim Benali', 'account' => 'Karim Benali', 'email' => $agent->user->email, 'licence' => 'DEMO-'.$agent->user_id, 'licence_body' => 'FIFA', 'listed' => true]);

    admDecide($this, $admin, 'agent', $agent->id, 'check', null, $item)->assertSessionHasNoErrors();
    $agent->refresh();
    expect($agent->checkState())->toBe('checked')
        ->and($agent->licence_checked_by)->toBe($admin->id)
        ->and(AuditLog::where('action', 'agent.licence_checked')->where('actor_id', $admin->id)->count())->toBe(1)
        ->and(AdminDecision::sole()->only(['kind', 'decision', 'user_id']))->toBe(['kind' => 'agent_licence', 'decision' => 'checked', 'user_id' => $agent->user_id])
        ->and(admBells($agent->user))->toBe([['key' => 'notifications.admin_licence_checked', 'params' => [], 'admin_page' => 'agents']])
        ->and(admPublic($this, 'agents', 'agents')[0])->toMatchArray(['licence_checked' => true, 'licence_not_confirmed' => false]);
    $this->actingAs($agent->user)->getJson(route('notifications.index'))->assertJsonPath('items.0.href', route('agents'));
    $this->getJson(route('protect.agents', ['name' => 'benali']))->assertJsonPath('agents.0.licence_checked', true);

    // The agent types a new licence number: it waits for a check again, and the page says why.
    $this->actingAs($agent->user)->put(route('agents.profile'), [
        'country' => 'MA', 'work_countries' => ['FR'], 'languages' => ['fr'], 'licence_number' => 'NEW-77', 'licence_body' => 'FIFA',
        'represents_minors' => false, 'listed' => true,
    ])->assertSessionHasNoErrors();
    expect($agent->fresh()->checkState())->toBe('declared')
        ->and(admPublic($this, 'agents', 'agents')[0]['licence_checked'])->toBeFalse()
        ->and(admItem(admProps($this, $admin), 'agent', $agent->id)['decision'])->toMatchArray(['decision' => 'changed', 'by' => null]);
});

it('marks a licence "not confirmed" with a reason the member alone sees, lists it last, and undo resets it', function () {
    $first = admAgent('Aaron Agent');
    $second = admAgent('Zoe Agent');
    $admin = admAdmin();

    admDecide($this, $admin, 'agent', $first->id, 'not_confirmed', 'x')->assertSessionHasErrors(['reason' => 'admin.errors.reason']);
    admDecide($this, $admin, 'agent', $first->id, 'not_confirmed', 'Not in the FIFA agent directory')->assertSessionHasNoErrors();

    $first->refresh();
    expect($first->checkState())->toBe('not_confirmed')
        ->and($first->licence_checked_at)->toBeNull()
        ->and(AuditLog::where('action', 'agent.licence_not_confirmed')->count())->toBe(1)
        ->and(AdminDecision::sole()->reason)->toBe('Not in the FIFA agent directory')
        ->and(admBells($first->user)[0])->toBe(['key' => 'notifications.admin_licence_not_confirmed', 'params' => ['reason' => 'Not in the FIFA agent directory'], 'admin_page' => 'agents']);

    // Directory: still listed, with the red badge, after the declared ones; the reason is never public.
    $list = admPublic($this, 'agents', 'agents');
    expect(collect($list)->pluck('name')->all())->toBe(['Zoe Agent', 'Aaron Agent'])
        ->and($list[1])->toMatchArray(['licence_checked' => false, 'licence_not_confirmed' => true])
        ->and($list[0])->toMatchArray(['licence_checked' => false, 'licence_not_confirmed' => false]);
    $this->getJson(route('protect.agents', ['name' => 'aaron']))->assertJsonPath('agents.0.licence_not_confirmed', true);
    expect($this->get(route('agents'))->getContent())->not->toContain('FIFA agent directory');

    admDecide($this, $admin, 'agent', $first->id, 'undo')->assertSessionHasNoErrors();
    expect($first->fresh()->checkState())->toBe('declared')
        ->and(AuditLog::where('action', 'agent.licence_check_undone')->count())->toBe(1)
        ->and(admBells($first->user)[0]['key'])->toBe('notifications.admin_licence_reset')
        ->and(admItem(admProps($this, $admin), 'agent', $first->id)['decision'])->toMatchArray(['decision' => 'undone', 'by' => 'Team Admin']);
});

it('checks coach licences: Coaches, Women\'s football and the coach\'s passport show the result', function () {
    $coach = admCoach('Moussa Traore', ['womens_football' => true]);
    $admin = admAdmin();

    admDecide($this, $admin, 'coach', $coach->id, 'not_confirmed', 'Licence not found at the CAF')->assertSessionHasNoErrors();
    expect(AuditLog::where('action', 'coach.licence_not_confirmed')->count())->toBe(1)
        ->and(admBells($coach->user)[0])->toMatchArray(['key' => 'notifications.admin_licence_not_confirmed', 'admin_page' => 'passport'])
        ->and(admPublic($this, 'coaches', 'coaches')[0])->toMatchArray(['licence_checked' => false, 'licence_not_confirmed' => true])
        ->and(admPublic($this, 'womens_football', 'coaches')[0])->toMatchArray(['licence_checked' => false, 'licence_not_confirmed' => true]);
    $this->actingAs($coach->user)->get(route('passport'))->assertInertia(fn (Assert $p) => $p
        ->where('profile.licence_checked', false)->where('profile.licence_not_confirmed', true));

    admDecide($this, $admin, 'coach', $coach->id, 'undo')->assertSessionHasNoErrors();
    admDecide($this, $admin, 'coach', $coach->id, 'check')->assertSessionHasNoErrors();
    expect(admPublic($this, 'coaches', 'coaches')[0])->toMatchArray(['licence_checked' => true, 'licence_not_confirmed' => false])
        ->and(AdminDecision::pluck('decision')->all())->toBe(['not_confirmed', 'undone', 'checked']);
    $this->actingAs($coach->user->fresh())->get(route('passport'))->assertInertia(fn (Assert $p) => $p->where('profile.licence_checked', true));
});

it('checks photographer and sponsor profiles, and a new name clears the check', function () {
    $photographer = admPhotographer();
    $sponsor = admSponsor();
    $admin = admAdmin();

    admDecide($this, $admin, 'photographer', $photographer->id, 'check')->assertSessionHasNoErrors();
    admDecide($this, $admin, 'sponsor', $sponsor->id, 'not_confirmed', 'The brand does not know this account')->assertSessionHasNoErrors();

    expect(AuditLog::where('action', 'photographer.checked')->count())->toBe(1)
        ->and(AuditLog::where('action', 'sponsor.not_confirmed')->count())->toBe(1)
        ->and(admPublic($this, 'photographers', 'photographers')[0])->toMatchArray(['checked' => true, 'not_confirmed' => false])
        ->and(admPublic($this, 'sponsors', 'sponsors')[0])->toMatchArray(['checked' => false, 'not_confirmed' => true])
        ->and(admBells($photographer->user)[0])->toBe(['key' => 'notifications.admin_profile_checked', 'params' => [], 'admin_page' => 'photographers'])
        ->and(admBells($sponsor->user)[0])->toBe(['key' => 'notifications.admin_profile_not_confirmed', 'params' => ['reason' => 'The brand does not know this account'], 'admin_page' => 'sponsors'])
        ->and($this->get(route('sponsors'))->getContent())->not->toContain('does not know this account');

    // Copies loaded before the decisions (as a form left open while the team decided): the stored check goes too.
    // "Not confirmed" stays until the team decides again (V2 of the part 1 verification).
    $photographer->update(['name' => 'Studio Lagune Sport 2']);
    $sponsor->update(['name' => 'Atlas Sportswear Group']);
    expect($photographer->fresh()->checkState())->toBe('declared')
        ->and($sponsor->fresh()->checkState())->toBe('not_confirmed');
    $props = admProps($this, $admin);
    expect(admItem($props, 'photographer', $photographer->id)['decision']['decision'])->toBe('changed')
        ->and(admItem($props, 'sponsor', $sponsor->id))->toBeNull()
        ->and(admItem($props, 'sponsor', $sponsor->id, 'decided'))->toMatchArray(['state' => 'not_confirmed', 'name' => 'Atlas Sportswear Group']);
});

it('asks again for an agent licence check when the account takes another name (B148)', function () {
    $agent = admAgent('Karim Benali');
    $other = admAgent('Aaron Agent');
    $admin = admAdmin();
    admDecide($this, $admin, 'agent', $agent->id, 'check')->assertSessionHasNoErrors();
    admDecide($this, $admin, 'agent', $other->id, 'not_confirmed', 'Not in the FIFA directory')->assertSessionHasNoErrors();
    $rename = fn (User $user, string $name) => $this->actingAs($user)->patch(route('profile.update'), ['name' => $name, 'email' => $user->email]);

    // The same name saved again keeps the check.
    $rename($agent->user, 'Karim Benali')->assertSessionHasNoErrors();
    expect($agent->fresh()->checkState())->toBe('checked');

    // Settings › Profile: a well-known agent's name. "Checked" goes; the licence waits for the team, "changed since".
    // "Not confirmed" stays until the team decides again (V2 of the part 1 verification).
    $rename($agent->user, 'Jorge Mendes')->assertSessionHasNoErrors();
    $rename($other->user, 'Aaron Agent Junior')->assertSessionHasNoErrors();
    expect($agent->fresh()->checkState())->toBe('declared')
        ->and($agent->fresh()->licence_checked_by)->toBeNull()
        ->and($other->fresh()->checkState())->toBe('not_confirmed')
        ->and(collect(admPublic($this, 'agents', 'agents'))->firstWhere('name', 'Jorge Mendes'))->toMatchArray(['licence_checked' => false, 'licence_not_confirmed' => false]);
    $this->getJson(route('protect.agents', ['name' => 'mendes']))->assertJsonPath('agents.0.name', 'Jorge Mendes')->assertJsonPath('agents.0.licence_checked', false);
    $item = admItem(admProps($this, $admin), 'agent', $agent->id);
    expect($item)->toMatchArray(['state' => 'waiting', 'name' => 'Jorge Mendes'])
        ->and($item['decision'])->toMatchArray(['decision' => 'changed', 'by' => null]);

    // Checked again under the new name. The country is not part of the check (decisions.md 2026-12-23): moving keeps it.
    admDecide($this, $admin, 'agent', $agent->id, 'check')->assertSessionHasNoErrors();
    $this->actingAs($agent->user)->put(route('agents.profile'), [
        'country' => 'SN', 'work_countries' => ['FR'], 'languages' => ['fr'], 'licence_number' => 'DEMO-'.$agent->user_id,
        'licence_body' => 'FIFA', 'represents_minors' => false, 'listed' => true,
    ])->assertSessionHasNoErrors();
    expect($agent->fresh()->country)->toBe('SN')->and($agent->fresh()->checkState())->toBe('checked');
});

it('asks again for a coach licence check when the name on the cards changes (B148)', function () {
    $coach = admCoach('Salma Benjelloun', ['womens_football' => true]);
    $admin = admAdmin();
    admDecide($this, $admin, 'coach', $coach->id, 'check')->assertSessionHasNoErrors();
    $passport = fn (string $name) => [
        'name' => $name, 'speciality' => 'youth_coach', 'declared_licence' => 'CAF B', 'residence_country' => 'SN',
        'date_of_birth' => $coach->date_of_birth->toDateString(), 'availability_status' => 'available', 'listed' => true,
        'womens_football' => true,
    ];

    // My passport saved with the same name: still checked. A new name: back to "declared, not checked" everywhere.
    $this->actingAs($coach->user)->put(route('passport.update'), $passport('Salma Benjelloun'))->assertSessionHasNoErrors();
    expect($coach->fresh()->checkState())->toBe('checked');
    $this->actingAs($coach->user)->put(route('passport.update'), $passport('Hervé Renard'))->assertSessionHasNoErrors();
    expect($coach->fresh()->checkState())->toBe('declared')
        ->and(admPublic($this, 'coaches', 'coaches')[0])->toMatchArray(['name' => 'Hervé Renard', 'licence_checked' => false])
        ->and(admPublic($this, 'womens_football', 'coaches')[0])->toMatchArray(['name' => 'Hervé Renard', 'licence_checked' => false])
        ->and(admItem(admProps($this, $admin), 'coach', $coach->id)['decision'])->toMatchArray(['decision' => 'changed']);
    $this->actingAs($coach->user->fresh())->get(route('passport'))->assertInertia(fn (Assert $p) => $p->where('profile.licence_checked', false));

    // Every new account name clears the check too (re-opened B148), whatever the passport's name: the admin page shows it
    // next to the passport's, and the cards show it when the passport has none.
    admDecide($this, $admin, 'coach', $coach->id, 'check')->assertSessionHasNoErrors();
    $this->actingAs($coach->user)->patch(route('profile.update'), ['name' => 'Someone Else', 'email' => $coach->user->email])->assertSessionHasNoErrors();
    $item = admItem(admProps($this, $admin), 'coach', $coach->id);
    expect($coach->fresh()->checkState())->toBe('declared')
        ->and($item)->toMatchArray(['state' => 'waiting', 'name' => 'Hervé Renard', 'account' => 'Someone Else'])
        ->and($item['decision'])->toMatchArray(['decision' => 'changed']);
    $unnamed = admCoach('');
    admDecide($this, $admin, 'coach', $unnamed->id, 'check')->assertSessionHasNoErrors();
    $this->actingAs($unnamed->user)->patch(route('profile.update'), ['name' => 'Famous Coach', 'email' => $unnamed->user->email])->assertSessionHasNoErrors();
    expect($unnamed->fresh()->checkState())->toBe('declared')
        ->and(collect(admPublic($this, 'coaches', 'coaches'))->firstWhere('name', 'Famous Coach'))->toMatchArray(['licence_checked' => false, 'licence_not_confirmed' => false]);
});

it('shows a passport named "0" as "0" everywhere and asks again after any account rename (re-opened B148)', function () {
    $coach = admCoach('Salma Benjelloun', ['womens_football' => true]);
    $admin = admAdmin();
    $passport = fn (string $name) => [
        'name' => $name, 'speciality' => 'youth_coach', 'declared_licence' => 'CAF B', 'residence_country' => 'SN',
        'date_of_birth' => $coach->date_of_birth->toDateString(), 'availability_status' => 'available', 'listed' => true,
        'womens_football' => true,
    ];

    // My passport accepts "0" (a digit): every page shows "0", never the account's name (PHP's `?:` read "0" as empty).
    $this->actingAs($coach->user)->put(route('passport.update'), $passport('0'))->assertSessionHasNoErrors();
    expect($coach->fresh()->name)->toBe('0')
        ->and(admPublic($this, 'coaches', 'coaches')[0]['name'])->toBe('0')
        ->and(admPublic($this, 'womens_football', 'coaches')[0]['name'])->toBe('0')
        ->and(admItem(admProps($this, $admin), 'coach', $coach->id))->toMatchArray(['name' => '0', 'account' => $coach->user->name])
        ->and(OfferBoard::passportCard($coach->user->fresh())['name'])->toBe('0');

    // Checked under "0", then the account takes a well-known coach's name: the check goes, the cards still read "0",
    // and the admin page lists it as waiting, "changed".
    admDecide($this, $admin, 'coach', $coach->id, 'check')->assertSessionHasNoErrors();
    expect(admPublic($this, 'coaches', 'coaches')[0])->toMatchArray(['name' => '0', 'licence_checked' => true]);
    $this->actingAs($coach->user)->patch(route('profile.update'), ['name' => 'Hervé Renard', 'email' => $coach->user->email])->assertSessionHasNoErrors();
    expect($coach->fresh()->checkState())->toBe('declared');
    foreach ([admPublic($this, 'coaches', 'coaches'), admPublic($this, 'womens_football', 'coaches')] as $list) {
        expect($list[0])->toMatchArray(['name' => '0', 'licence_checked' => false, 'licence_not_confirmed' => false])
            ->and(json_encode($list))->not->toContain('Renard');
    }
    $props = admProps($this, $admin);
    expect(admItem($props, 'coach', $coach->id))->toMatchArray(['state' => 'waiting', 'name' => '0', 'account' => 'Hervé Renard'])
        ->and(admItem($props, 'coach', $coach->id)['decision'])->toMatchArray(['decision' => 'changed'])
        ->and(admItem($props, 'coach', $coach->id, 'decided'))->toBeNull();

    // A passport name needs a letter or a digit: dots, dashes or direction characters alone are refused (players too).
    foreach (['...', '- -', "\u{202E}", "\u{2066}\u{2069}", "\u{202E}.\u{202C}"] as $name) {
        $this->actingAs($coach->user)->put(route('passport.update'), $passport($name))->assertSessionHasErrors(['name' => 'passport.errors.invalid']);
    }
    $player = PlayerProfile::factory()->aged(20)->create()->user;
    $this->actingAs($player)->put(route('passport.update'), ['name' => '..'])->assertSessionHasErrors(['name' => 'passport.errors.invalid']);
    expect($coach->fresh()->name)->toBe('0');
});

it('keeps "not confirmed" until the team decides again, while edits still clear "checked" (V2)', function () {
    $agent = admAgent('Aaron Agent');
    $coach = admCoach('Moussa Traore');
    $photographer = admPhotographer();
    $sponsor = admSponsor();
    $admin = admAdmin();
    $agentForm = AgentProfile::find($agent->id); // the agent's form, loaded before the team's decision
    $subjects = ['agent' => $agent, 'coach' => $coach, 'photographer' => $photographer, 'sponsor' => $sponsor];
    foreach ($subjects as $kind => $subject) {
        admDecide($this, $admin, $kind, $subject->id, 'not_confirmed', 'Could not be confirmed')->assertSessionHasNoErrors();
    }
    $before = admProps($this, $admin);
    $passport = fn (string $name) => [
        'name' => $name, 'speciality' => 'youth_coach', 'declared_licence' => 'CAF B', 'residence_country' => 'SN',
        'date_of_birth' => $coach->date_of_birth->toDateString(), 'availability_status' => 'available', 'listed' => true,
    ];

    // Edits of what the team checked: a new account name (a visible one: once names are saved cleaned, B155, a joiner
    // alone changes nothing), a new licence from the form loaded before the decision, a new passport name, a new city, and
    // the sponsor's text with U+2060 (saved cleaned, so the same text) and a new type.
    $this->actingAs($agent->user)->patch(route('profile.update'), ['name' => 'Aaron B. Agent', 'email' => $agent->user->email])->assertSessionHasNoErrors();
    $agentForm->update(['licence_number' => 'NEW-9']);
    $this->actingAs($coach->user)->put(route('passport.update'), $passport('Hervé Renard'))->assertSessionHasNoErrors();
    $this->actingAs($photographer->user)->put(route('photographers.profile'), [
        'name' => 'Studio Lagune Sport', 'city' => 'Dakar', 'country' => 'CI', 'services' => ['full_match'], 'rate_from' => 25000,
        'rate_currency' => 'XOF', 'delivery_hours' => 48, 'listed' => true,
    ])->assertSessionHasNoErrors();
    $this->actingAs($sponsor->user)->put(route('sponsors.profile'), [
        'name' => 'Atlas Sportswear', 'kind' => 'brand', 'country' => 'MA', 'offer' => "Full kit for 20 young\u{2060} players each season.",
        'listed' => true, 'pack' => null,
    ])->assertSessionHasNoErrors();
    expect($agent->fresh()->licence_number)->toBe('NEW-9')->and($photographer->fresh()->city)->toBe('Dakar');

    // Still red everywhere; the admin page keeps them with the decided ones (not waiting).
    foreach ($subjects as $subject) {
        expect($subject->fresh()->checkState())->toBe('not_confirmed');
    }
    expect(admPublic($this, 'agents', 'agents')[0])->toMatchArray(['licence_checked' => false, 'licence_not_confirmed' => true])
        ->and(admPublic($this, 'coaches', 'coaches')[0])->toMatchArray(['name' => 'Hervé Renard', 'licence_not_confirmed' => true])
        ->and(admPublic($this, 'photographers', 'photographers')[0])->toMatchArray(['city' => 'Dakar', 'not_confirmed' => true])
        ->and(admPublic($this, 'sponsors', 'sponsors')[0])->toMatchArray(['kind' => 'brand', 'not_confirmed' => true]);
    $this->getJson(route('protect.agents', ['name' => 'aaron']))->assertJsonPath('agents.0.licence_not_confirmed', true);
    $this->actingAs($coach->user->fresh())->get(route('passport'))->assertInertia(fn (Assert $p) => $p->where('profile.licence_not_confirmed', true));
    $props = admProps($this, $admin);
    foreach ($subjects as $kind => $subject) {
        expect(admItem($props, $kind, $subject->id))->toBeNull()
            ->and(admItem($props, $kind, $subject->id, 'decided'))->toMatchArray(['state' => 'not_confirmed']);
    }

    // A decision sent from the page loaded before the edits is refused ("changed"); the team decides again on what it
    // sees now: Undo (waiting), then Checked. A new edit then clears the green badge, "changed since".
    admDecide($this, $admin, 'coach', $coach->id, 'undo', null, admItem($before, 'coach', $coach->id, 'decided'))
        ->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    expect($coach->fresh()->checkState())->toBe('not_confirmed');
    admDecide($this, $admin, 'coach', $coach->id, 'undo')->assertSessionHasNoErrors();
    admDecide($this, $admin, 'coach', $coach->id, 'check')->assertSessionHasNoErrors();
    $this->actingAs($coach->user)->put(route('passport.update'), $passport('Moussa Traoré'))->assertSessionHasNoErrors();
    expect($coach->fresh()->checkState())->toBe('declared')
        ->and(admItem(admProps($this, $admin), 'coach', $coach->id)['decision'])->toMatchArray(['decision' => 'changed']);

    // A coach whose passport has no name of its own, not confirmed, renames the account: still red on the cards.
    $unnamed = admCoach('');
    admDecide($this, $admin, 'coach', $unnamed->id, 'not_confirmed', 'Licence unknown at the CAF')->assertSessionHasNoErrors();
    $this->actingAs($unnamed->user)->patch(route('profile.update'), ['name' => 'Famous Coach', 'email' => $unnamed->user->email])->assertSessionHasNoErrors();
    expect($unnamed->fresh()->checkState())->toBe('not_confirmed')
        ->and(collect(admPublic($this, 'coaches', 'coaches'))->firstWhere('name', 'Famous Coach'))->toMatchArray(['licence_checked' => false, 'licence_not_confirmed' => true]);
});

it('asks again for a sponsor profile check when its type, country or text changes, and a photographer\'s when it moves (B149)', function () {
    $sponsor = admSponsor();
    $photographer = admPhotographer();
    $admin = admAdmin();
    $programme = fn (array $over = []) => [
        'name' => 'Atlas Sportswear', 'kind' => 'kit_supplier', 'country' => 'MA', 'offer' => 'Full kit for 20 young players each season.',
        'listed' => true, 'pack' => null, ...$over,
    ];
    $studio = fn (array $over = []) => [
        'name' => 'Studio Lagune Sport', 'city' => 'Abidjan', 'country' => 'CI', 'services' => ['full_match'], 'rate_from' => 25000,
        'rate_currency' => 'XOF', 'delivery_hours' => 48, 'listed' => true, ...$over,
    ];
    $sponsorState = function (array $over) use ($sponsor, $programme) {
        $this->actingAs($sponsor->user)->put(route('sponsors.profile'), $programme($over))->assertSessionHasNoErrors();

        return $sponsor->fresh()->checkState();
    };

    // Saved again with a pack asked for, or hidden from the page: the programme is the same, still checked.
    admDecide($this, $admin, 'sponsor', $sponsor->id, 'check')->assertSessionHasNoErrors();
    expect($sponsorState(['pack' => 'visibility']))->toBe('checked')
        ->and($sponsorState(['listed' => false]))->toBe('checked');

    // A new text is never shown under the green badge (the word list misses some money requests, B89): the team reads it
    // again ("changed since"). The same for a new type or country. "Not confirmed" stays until the team decides again
    // (V2 of the part 1 verification).
    $text = 'Free boots for 10 young players each season.';
    expect($sponsorState(['offer' => $text]))->toBe('declared')
        ->and(admPublic($this, 'sponsors', 'sponsors')[0])->toMatchArray(['offer' => $text, 'checked' => false, 'not_confirmed' => false])
        ->and(admItem(admProps($this, $admin), 'sponsor', $sponsor->id)['decision'])->toMatchArray(['decision' => 'changed']);
    admDecide($this, $admin, 'sponsor', $sponsor->id, 'not_confirmed', 'The brand does not know this account')->assertSessionHasNoErrors();
    expect($sponsorState(['offer' => $text, 'kind' => 'brand']))->toBe('not_confirmed');
    admDecide($this, $admin, 'sponsor', $sponsor->id, 'undo')->assertSessionHasNoErrors();
    admDecide($this, $admin, 'sponsor', $sponsor->id, 'check')->assertSessionHasNoErrors();
    expect($sponsorState(['offer' => $text, 'kind' => 'brand', 'country' => 'SN']))->toBe('declared');

    // Photographers: services, rates and delivery are their own offer; a new city or country is checked again.
    admDecide($this, $admin, 'photographer', $photographer->id, 'check')->assertSessionHasNoErrors();
    $this->actingAs($photographer->user)->put(route('photographers.profile'), $studio(['services' => ['highlights', 'drone'], 'rate_from' => 30000]))->assertSessionHasNoErrors();
    expect($photographer->fresh()->checkState())->toBe('checked');
    $this->actingAs($photographer->user)->put(route('photographers.profile'), $studio(['city' => 'Dakar']))->assertSessionHasNoErrors();
    expect($photographer->fresh()->checkState())->toBe('declared')
        ->and(admPublic($this, 'photographers', 'photographers')[0])->toMatchArray(['city' => 'Dakar', 'checked' => false]);
    admDecide($this, $admin, 'photographer', $photographer->id, 'check')->assertSessionHasNoErrors();
    $this->actingAs($photographer->user)->put(route('photographers.profile'), $studio(['city' => 'Dakar', 'country' => 'SN']))->assertSessionHasNoErrors();
    expect($photographer->fresh()->checkState())->toBe('declared');
});

it('waits only for licences and profiles there is something to decide on', function () {
    $listed = admAgent('Listed Agent');
    $noLicence = admAgent('No Licence', ['licence_number' => '']);
    $suspended = admAgent('Suspended Agent');
    $suspended->user->forceFill(['status' => 'suspended'])->save();
    $player = admAgent('Now A Player');
    $player->user->forceFill(['role' => 'player'])->save();
    $hidden = admAgent('Not Listed', ['listed' => false]);
    $admin = admAdmin();

    $props = admProps($this, $admin);
    expect(collect($props['sections']['agent']['waiting'])->pluck('id')->sort()->values()->all())->toBe([$listed->id, $hidden->id])
        ->and($props['sections']['agent']['waitingTotal'])->toBe(2)
        ->and(admItem($props, 'agent', $hidden->id)['listed'])->toBeFalse();

    // Nothing to decide on: refused as "changed".
    admDecide($this, $admin, 'agent', $suspended->id, 'check', null, ['state' => 'waiting', 'version' => 'x'])->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    admDecide($this, $admin, 'agent', $noLicence->id, 'check', null, ['state' => 'waiting', 'version' => 'x'])->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    expect(AdminDecision::count())->toBe(0);
});

// ---- Accounts ------------------------------------------------------------------------------------------------------------

it('finds members by name or email for admins, never deleting anything', function () {
    // Fixed emails: a random one could contain the searched text.
    $admin = User::factory()->admin()->create(['name' => 'Team Admin', 'email' => 'team@example.com']);
    $other = User::factory()->admin()->create(['name' => 'Other Admin', 'email' => 'other@example.com']);
    $karim = User::factory()->create(['role' => 'agent', 'name' => 'Karim Benali', 'email' => 'k.benali@example.com']);
    $kar = User::factory()->create(['role' => 'player', 'name' => 'Ama Owusu', 'email' => 'karamba@example.com']);
    User::factory()->suspended()->create(['role' => 'player', 'name' => 'Suspended Player', 'email' => 'sp@example.com']);
    User::factory()->create(['role' => 'player', 'name' => '100% Player_one', 'email' => 'p1@example.com']);

    $props = admProps($this, $admin, 'admin.accounts');
    expect($props['results'])->toBeNull()->and($props['suspendedCount'])->toBe(1)->and($props['counters'])->toHaveKeys(['open_reports', 'verifications', 'suspicious_offers']);

    $props = admProps($this, $admin, 'admin.accounts', ['q' => '  KAR ']);
    expect($props['query'])->toBe('KAR')
        ->and(collect($props['results']['accounts'])->pluck('name')->all())->toBe(['Ama Owusu', 'Karim Benali'])
        ->and(collect($props['results']['accounts'])->firstWhere('id', $karim->id))->toMatchArray([
            'email' => 'k.benali@example.com', 'role' => 'agent', 'status' => 'active', 'locked' => null, 'last' => null,
        ])
        ->and($props['results']['more'])->toBeFalse()
        ->and(json_encode($props['results']))->not->toContain('password');

    expect(admProps($this, $admin, 'admin.accounts', ['q' => 'k'])['queryTooShort'])->toBeTrue()
        ->and(admProps($this, $admin, 'admin.accounts', ['q' => 'k'])['results'])->toBeNull()
        // LIKE wildcards are plain text.
        ->and(collect(admProps($this, $admin, 'admin.accounts', ['q' => '0%'])['results']['accounts'])->pluck('name')->all())->toBe(['100% Player_one'])
        ->and(admProps($this, $admin, 'admin.accounts', ['q' => '__'])['results']['accounts'])->toBe([])
        ->and(collect(admProps($this, $admin, 'admin.accounts', ['suspended' => 1])['results']['accounts'])->pluck('name')->all())->toBe(['Suspended Player']);

    $locked = collect(admProps($this, $admin, 'admin.accounts', ['q' => 'admin'])['results']['accounts'])->pluck('locked', 'id');
    expect($locked[$admin->id])->toBe('own_account')->and($locked[$other->id])->toBe('admin_account');

    User::factory()->count(51)->create(['role' => 'player', 'name' => 'Many Player']);
    $many = admProps($this, $admin, 'admin.accounts', ['q' => 'many']);
    expect($many['results']['accounts'])->toHaveCount(50)->and($many['results']['more'])->toBeTrue();
    expect(User::count())->toBe(57)->and($kar->fresh())->not->toBeNull();
});

it('finds names with capital letters beyond A–Z as written or in another case, also on Protect (B152)', function () {
    $admin = User::factory()->admin()->create(['name' => 'Team Admin', 'email' => 'team@example.com']);
    User::factory()->club()->create(['name' => 'Étoile de Kribi staff', 'email' => 'newclub@example.com']);
    User::factory()->create(['role' => 'player', 'name' => 'Иван Петров', 'email' => 'ivan.petrov@example.com']);
    User::factory()->create(['role' => 'player', 'name' => 'Etoile Plain', 'email' => 'plain@example.com']);
    User::factory()->create(['role' => 'agent', 'name' => 'Élodie Ünal', 'email' => 'eu@example.com']);
    User::factory()->create(['role' => 'agent', 'name' => 'Иван Агентов', 'email' => 'ia@example.com']);
    $names = fn (string $q) => collect(admProps($this, $admin, 'admin.accounts', ['q' => $q])['results']['accounts'])->pluck('name')->all();

    expect($names('Étoile'))->toBe(['Étoile de Kribi staff'])
        ->and($names('étoile'))->toBe(['Étoile de Kribi staff'])
        ->and($names('ÉTOILE DE'))->toBe(['Étoile de Kribi staff'])
        // "É" typed as "E" and a separate accent is the same letter.
        ->and($names("E\u{0301}toile"))->toBe(['Étoile de Kribi staff'])
        ->and($names('Иван'))->toBe(['Иван Агентов', 'Иван Петров'])
        ->and($names('иван п'))->toBe(['Иван Петров'])
        ->and($names('ПЕТРОВ'))->toBe(['Иван Петров'])
        ->and($names('ÜNAL'))->toBe(['Élodie Ünal'])
        // Accents count as typed; emails and wildcards as before.
        ->and($names('etoile'))->toBe(['Etoile Plain'])
        ->and($names('IVAN.P'))->toBe(['Иван Петров'])
        ->and($names('É%'))->toBe([]);

    // Protect's "Check an agent's licence": the same rule, agent accounts only.
    $this->getJson(route('protect.agents', ['name' => 'иван']))->assertJsonCount(1, 'agents')->assertJsonPath('agents.0.name', 'Иван Агентов');
    $this->getJson(route('protect.agents', ['name' => 'ÉLODIE']))->assertJsonPath('agents.0.name', 'Élodie Ünal');
    $this->getJson(route('protect.agents', ['name' => 'étoile']))->assertExactJson(['agents' => []]);
});

it('suspends and reactivates an account with a reason, with audit, history, bell and the existing suspension rules', function () {
    $admin = admAdmin();
    $agent = admAgent();
    $user = $agent->user;

    $this->actingAs($admin)->post(route('admin.accounts.suspend', $user->id), ['status' => 'active', 'reason' => ' '])->assertSessionHasErrors(['reason' => 'admin.errors.reason']);
    $this->actingAs($admin)->post(route('admin.accounts.suspend', $user->id), ['status' => 'active'])->assertSessionHasErrors(['reason' => 'admin.errors.reason']);
    $this->actingAs($admin)->post(route('admin.accounts.reactivate', $user->id), ['status' => 'suspended', 'reason' => 'Not suspended'])->assertSessionHasErrors(['reason' => 'admin.errors.changed']);
    expect($user->fresh()->status)->toBe('active');

    $this->actingAs($admin)->from(route('admin.accounts', ['q' => 'karim']))
        ->post(route('admin.accounts.suspend', $user->id), ['status' => 'active', 'reason' => 'Asked players for money'])
        ->assertRedirect(route('admin.accounts', ['q' => 'karim']))->assertSessionHasNoErrors();
    expect($user->fresh()->status)->toBe('suspended')
        ->and(AuditLog::where('action', 'user.suspended')->where('actor_id', $admin->id)->where('target_id', $user->id)->count())->toBe(1)
        ->and(AdminDecision::sole()->only(['kind', 'decision', 'user_id', 'reason', 'decided_by']))->toBe([
            'kind' => 'account', 'decision' => 'suspended', 'user_id' => $user->id, 'reason' => 'Asked players for money', 'decided_by' => $admin->id,
        ])
        ->and(admBells($user)[0])->toBe(['key' => 'notifications.admin_account_suspended', 'params' => ['reason' => 'Asked players for money']]);
    $this->actingAs($user)->getJson(route('notifications.index'))->assertJsonPath('items.0.href', null);

    // The site's rules for suspended accounts: out of the directory and the Protect lookup, no profile changes.
    expect(admPublic($this, 'agents', 'agents'))->toBe([]);
    $this->getJson(route('protect.agents', ['name' => 'karim']))->assertExactJson(['agents' => []]);
    $this->actingAs($user->fresh())->put(route('agents.profile'), ['country' => 'MA', 'licence_number' => 'X', 'listed' => true])->assertForbidden();
    $card = collect(admProps($this, $admin, 'admin.accounts', ['q' => 'karim'])['results']['accounts'])->first();
    expect($card['status'])->toBe('suspended')->and($card['last'])->toMatchArray(['decision' => 'suspended', 'by' => 'Team Admin', 'reason' => 'Asked players for money']);

    // Suspending twice (an old page) changes nothing.
    $this->actingAs($admin)->post(route('admin.accounts.suspend', $user->id), ['status' => 'active', 'reason' => 'Again'])->assertSessionHasErrors(['reason' => 'admin.errors.changed']);

    $this->actingAs($admin)->post(route('admin.accounts.reactivate', $user->id), ['status' => 'suspended', 'reason' => 'Explained: a misunderstanding'])->assertSessionHasNoErrors();
    expect($user->fresh()->status)->toBe('active')
        ->and(AuditLog::where('action', 'user.reactivated')->count())->toBe(1)
        ->and(AdminDecision::pluck('decision')->all())->toBe(['suspended', 'reactivated'])
        ->and(admBells($user)[0])->toBe(['key' => 'notifications.admin_account_reactivated', 'params' => ['reason' => 'Explained: a misunderstanding']])
        ->and(collect(admPublic($this, 'agents', 'agents'))->pluck('name')->all())->toBe(['Karim Benali']);
});

it('never suspends an admin account or the admin\'s own', function () {
    $admin = admAdmin();
    $other = admAdmin('Other Admin');

    $this->actingAs($admin)->post(route('admin.accounts.suspend', $admin->id), ['status' => 'active', 'reason' => 'Testing'])->assertSessionHasErrors(['reason' => 'admin.errors.own_account']);
    $this->actingAs($admin)->post(route('admin.accounts.suspend', $other->id), ['status' => 'active', 'reason' => 'Testing'])->assertSessionHasErrors(['reason' => 'admin.errors.admin_account']);
    expect($admin->fresh()->status)->toBe('active')->and($other->fresh()->status)->toBe('active')->and(AdminDecision::count())->toBe(0);
    expect(fn () => $other->suspendBy($admin))->toThrow(AuthorizationException::class);
});

// ---- Limits, data export ----------------------------------------------------------------------------------------------

it('limits admin decisions and searches with their own counters', function () {
    $admin = admAdmin();
    for ($i = 0; $i < 60; $i++) {
        $this->actingAs($admin)->post(route('admin.verifications.decide', ['kind' => 'club', 'id' => 999999]), []);
    }
    $this->actingAs($admin)->post(route('admin.verifications.decide', ['kind' => 'club', 'id' => 999999]), [], ['X-Inertia' => 'true'])
        ->assertStatus(429)->assertSeeText('errors.too_many_requests', false);
    $this->actingAs($admin)->post(route('admin.accounts.suspend', $admin->id), ['status' => 'active', 'reason' => 'x'])->assertStatus(429);
    // Searching is a separate counter.
    admProps($this, $admin, 'admin.accounts', ['q' => 'karim']);

    $second = admAdmin('Second Admin');
    for ($i = 0; $i < 60; $i++) {
        $this->actingAs($second)->get(route('admin.accounts', ['q' => 'ab'.$i]))->assertOk();
    }
    $this->actingAs($second)->get(route('admin.accounts', ['q' => 'karim']))->assertStatus(429)->assertDontSeeText('errors.too_many_requests');
    $this->actingAs($second)->get(route('admin'))->assertOk();
});

it('gives the member the decisions about them in their data export, and the admin the decisions they took', function () {
    $admin = admAdmin();
    $agent = admAgent();
    [$club, $owner] = admClub();
    admDecide($this, $admin, 'agent', $agent->id, 'not_confirmed', 'Licence unknown')->assertSessionHasNoErrors();
    admDecide($this, $admin, 'club', $club->id, 'refuse', 'Documents unreadable')->assertSessionHasNoErrors();

    $mine = $this->actingAs($agent->user)->getJson(route('account.export'))->assertOk()->json('admin_decisions');
    expect($mine)->toHaveCount(1)
        ->and($mine[0])->toMatchArray(['about' => 'agent_licence', 'decision' => 'not_confirmed', 'reason' => 'Licence unknown'])
        ->and($mine[0])->not->toHaveKey('decided_by');
    $staff = $this->actingAs($owner)->getJson(route('account.export'))->json('admin_decisions');
    expect($staff[0])->toMatchArray(['about' => 'club', 'club' => 'Etoile de Kribi', 'decision' => 'refused', 'reason' => 'Documents unreadable']);
    $made = $this->actingAs($admin)->getJson(route('account.export'))->json('admin_decisions_made');
    expect(collect($made)->pluck('decision')->all())->toBe(['not_confirmed', 'refused']);

    // Erasing the agent's account takes their decisions with it; the admin's audit rows stay.
    $agent->user->delete();
    expect(AdminDecision::where('kind', 'agent_licence')->count())->toBe(0)
        ->and(AuditLog::where('action', 'agent.licence_not_confirmed')->count())->toBe(1);
});

it('never names the admin who checked or verified something in "Copy my data", the dates stay (B322)', function () {
    $admin = admAdmin();
    $agent = admAgent();
    $coach = admCoach();
    $photographer = admPhotographer();
    $sponsor = admSponsor();
    [$club, $owner] = admClub();
    foreach ([$agent, $coach] as $profile) {
        $profile->markLicenceChecked($admin);
    }
    $photographer->markChecked($admin);
    $sponsor->markChecked($admin);
    $club->verify($admin);

    foreach ([
        [$agent->user, 'agentProfile', 'licence_checked_at'], [$coach->user, 'coachProfile', 'licence_checked_at'],
        [$photographer->user, 'photographerProfile', 'checked_at'], [$sponsor->user, 'sponsorProfile', 'checked_at'],
    ] as [$user, $key, $date]) {
        $export = $this->actingAs($user)->getJson(route('account.export'))->assertOk();
        expect($export->json($key.'.'.$date))->not->toBeNull()
            ->and($export->json($key))->not->toHaveKey('checked_by')->not->toHaveKey('licence_checked_by');
    }
    $clubs = $this->actingAs($owner)->getJson(route('account.export'))->assertOk()->json('clubs');
    expect($clubs[0]['verification_status'])->toBe('verified')->and($clubs[0])->not->toHaveKey('verified_by');
    // The columns are still there for the team's pages.
    expect($sponsor->fresh()->checked_by)->toBe($admin->id)->and($club->fresh()->verified_by)->toBe($admin->id);
});
