<?php

use App\Http\Controllers\CoachCvController;
use App\Http\Controllers\PlayerCardController;
use App\Models\AdminDecision;
use App\Models\AgentProfile;
use App\Models\AuditLog;
use App\Models\CoachProfile;
use App\Models\PhotographerProfile;
use App\Models\PlayerProfile;
use App\Models\Report;
use App\Models\SponsorProfile;
use App\Models\SponsorText;
use App\Models\User;
use App\Services\AdminReports;
use App\Services\BellLinks;
use App\Services\ProfileReports;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

// "Report this profile" (decisions.md 2026-12-31; launch gate "Report button on any offer/profile (2 taps, anonymous
// option, rate-limited)"): signed-in members report a card of Network › Coaches, Licensed agents, Photographers or
// Sponsors, or a public player card; one report never hides anything; the team decides on Administration › Reports
// (filter "Profiles": hide with a reason, show again, handled, dismissed, Undo), money and minor reports first; the member
// reads the reason in a bell, never who reported.

function prpAdmin(): User
{
    return User::factory()->admin()->create(['name' => 'Team Admin']);
}

/** A signed-in member who reports (a player account). */
function prpMember(string $name = 'Awa Reporter'): User
{
    return User::factory()->create(['role' => 'player', 'name' => $name]);
}

function prpCoach(string $name = 'Moussa Traore', array $profile = []): CoachProfile
{
    $user = User::factory()->create(['role' => 'coach', 'name' => $name]);

    return CoachProfile::factory()->create([
        'user_id' => $user->id, 'name' => $name, 'declared_licence' => 'CAF B', 'speciality' => 'youth_coach',
        'residence_country' => 'SN', 'availability_status' => 'available', 'listed' => true, ...$profile,
    ])->fresh();
}

function prpAgent(string $name = 'Karim Benali'): AgentProfile
{
    $user = User::factory()->create(['role' => 'agent', 'name' => $name]);

    return AgentProfile::create([
        'user_id' => $user->id, 'country' => 'MA', 'work_countries' => ['FR'], 'languages' => ['fr'],
        'licence_number' => 'DEMO-'.$user->id, 'licence_body' => 'FIFA', 'listed' => true,
    ])->fresh();
}

function prpPhotographer(string $studio = 'Studio Lagune Sport'): PhotographerProfile
{
    $user = User::factory()->create(['role' => 'photographer', 'name' => 'Kwame Asante']);

    return PhotographerProfile::create([
        'user_id' => $user->id, 'name' => $studio, 'city' => 'Abidjan', 'country' => 'CI', 'services' => ['full_match'],
        'rate_from' => 25000, 'rate_currency' => 'XOF', 'delivery_hours' => 48, 'listed' => true,
    ])->fresh();
}

/** A listed sponsor programme whose texts the team approved. */
function prpSponsor(string $brand = 'Atlas Sportswear'): SponsorProfile
{
    $user = User::factory()->create(['role' => 'sponsor', 'name' => 'Owner of '.$brand]);
    $profile = SponsorProfile::create([
        'user_id' => $user->id, 'name' => $brand, 'kind' => 'kit_supplier', 'country' => 'MA',
        'offer' => 'Full kit for 20 young players each season.', 'listed' => true,
    ]);
    SponsorText::where('sponsor_profile_id', $profile->id)->update(['status' => SponsorText::APPROVED, 'decided_at' => now()]);

    return $profile->fresh();
}

/** An adult player in the clubs' talent search, with a public card link. */
function prpPlayer(string $name = 'Yaya Card'): PlayerProfile
{
    $user = User::factory()->create(['role' => 'player', 'name' => $name]);
    $profile = PlayerProfile::factory()->aged(24)->create([
        'user_id' => $user->id, 'name' => $name, 'position' => 'striker', 'residence_country' => 'SN', 'in_talent_search' => true,
    ]);
    $profile->shareCard();

    return $profile->fresh();
}

/** The case kind of Administration › Reports for a profile. */
function prpKind(Model $profile): string
{
    return (string) array_search($profile::class, ProfileReports::KINDS, true);
}

/** Where the "Report this profile" dialog posts for this profile. */
function prpUrl(Model $profile): string
{
    return $profile instanceof PlayerProfile
        ? route('card.report', ['token' => $profile->card_token])
        : route('profiles.report', ['directory' => array_search($profile::class, ProfileReports::DIRECTORIES, true), 'user' => $profile->user_id]);
}

/** The page that shows the profile's card. */
function prpPage(Model $profile): string
{
    return $profile instanceof PlayerProfile
        ? route('card.show', ['token' => $profile->card_token])
        : route(ProfileReports::bellPage($profile));
}

/** Sends the dialog as the page does. */
function prpReport($test, User $by, Model $profile, array $data = [])
{
    return $test->actingAs($by)->from(prpPage($profile))
        ->post(prpUrl($profile), $data + ['type' => 'fake_profile', 'description' => 'Uses the photos of someone else.']);
}

/** A report saved as the site saves it, $minutesAgo minutes ago. */
function prpSaved(User $by, Model $target, string $type, int $minutesAgo = 0, bool $anonymous = false): Report
{
    $report = Report::create([
        'reporter_id' => $by->id, 'is_anonymous' => $anonymous, 'type' => $type,
        'reportable_type' => $target->getMorphClass(), 'reportable_id' => $target->getKey(), 'description' => 'Please check this profile.',
    ]);
    $report->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->saveQuietly();

    return $report->fresh();
}

/** A page's props as $user sees it (null: a guest). */
function prpProps($test, ?User $user, string $route, array $query = []): array
{
    if ($user === null) {
        auth()->forgetGuards();
    }
    $out = null;
    ($user ? $test->actingAs($user) : $test)->get(route($route, $query))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $out = $p->toArray()['props'];
        });

    return $out;
}

/** The profile's case on the Profiles filter: in the queue, or in the list of profiles hidden by the team. */
function prpCase($test, User $admin, Model $profile): ?array
{
    $props = prpProps($test, $admin, 'admin.reports', ['type' => 'profiles']);
    $key = prpKind($profile).'-'.$profile->getKey();

    return collect($props['cases'])->firstWhere('key', $key) ?? collect($props['hiddenProfiles']['cases'] ?? [])->firstWhere('key', $key);
}

/** A decision on the profile's case, with the version the page showed. */
function prpDecide($test, User $admin, Model $profile, string $decision, ?string $reason = 'Checked with the member.')
{
    $case = prpCase($test, $admin, $profile);

    return $test->actingAs($admin)->from(route('admin.reports', ['type' => 'profiles']))
        ->post(route('admin.reports.decide', ['kind' => prpKind($profile), 'id' => $profile->getKey()]), [
            'decision' => $decision, 'version' => $case['version'] ?? 'x', 'reason' => $reason,
        ]);
}

function prpUndo($test, User $admin, int $decisionId)
{
    return $test->actingAs($admin)->from(route('admin.reports', ['type' => 'profiles']))
        ->post(route('admin.reports.undo', ['decision' => $decisionId]));
}

/** The latest bell of one type (notifications.<key>) $user received, or null. */
function prpBell(User $user, string $key): ?array
{
    return $user->notifications()->where('type', 'notifications.'.$key)->latest('id')->first()?->data;
}

it('lets signed-in members report the cards of the four directories and a public player card, once per reason while open', function () {
    $profiles = [prpCoach(), prpAgent(), prpPhotographer(), prpSponsor(), prpPlayer()];
    $player = $profiles[4];

    // Guests see the button on a player card and are sent to sign in; nothing is saved.
    auth()->forgetGuards();
    $this->get(prpPage($player))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('card/show')->where('report', route('card.report', ['token' => $player->card_token])));
    foreach ($profiles as $profile) {
        $this->post(prpUrl($profile), ['type' => 'other'])->assertRedirect(route('login'));
    }
    expect(Report::count())->toBe(0);

    $member = prpMember();
    foreach ($profiles as $profile) {
        prpReport($this, $member, $profile)->assertSessionHasNoErrors()->assertRedirect(prpPage($profile));
    }
    expect(Report::orderBy('id')->get()->map(fn (Report $r) => [$r->reportable_type, $r->reportable_id, $r->reporter_id, $r->type, $r->status, $r->is_anonymous, $r->description])->all())
        ->toBe(collect($profiles)->map(fn (Model $p) => [$p->getMorphClass(), $p->getKey(), $member->id, 'fake_profile', 'open', false, 'Uses the photos of someone else.'])->all());

    // Same reason while open: nothing new; another reason: a second report. A reason not offered or long details: refused.
    prpReport($this, $member, $profiles[0])->assertSessionHasNoErrors();
    expect(Report::count())->toBe(5);
    prpReport($this, $member, $profiles[0], ['type' => 'asks_for_money'])->assertSessionHasNoErrors();
    expect(Report::count())->toBe(6);
    prpReport($this, $member, $profiles[0], ['type' => 'fake_club'])->assertSessionHasErrors(['type' => 'messages.errors.report_type']);
    prpReport($this, $member, $profiles[0], ['type' => 'other', 'description' => str_repeat('a', 1001)])
        ->assertSessionHasErrors(['description' => 'messages.errors.report_details']);
    expect(Report::count())->toBe(6);

    // Any signed-in account may report (a club's staff here); never one's own card; nothing hidden by reports, even money
    // or a minor at risk: the team decides.
    $club = User::factory()->club()->create();
    prpReport($this, $club, $player, ['type' => 'minor_safety'])->assertSessionHasNoErrors();
    prpReport($this, $player->user, $player)->assertSessionHasErrors(['report' => 'not_available']);
    prpReport($this, $profiles[0]->user, $profiles[0])->assertSessionHasErrors(['report' => 'not_available']);
    $this->actingAs($player->user)->get(prpPage($player))->assertInertia(fn (Assert $p) => $p->where('report', null));
    foreach ($profiles as $profile) {
        expect($profile->fresh()->isHiddenByTeam())->toBeFalse()->and(ProfileReports::isShown($profile->fresh()))->toBeTrue();
    }
    expect(Report::count())->toBe(7);

    // A card not shown now (not listed, an unknown link), an unknown directory: not available / 404.
    $other = prpMember('Binta Reporter');
    prpReport($this, $other, prpCoach('Quiet Coach', ['listed' => false]))->assertSessionHasErrors(['report' => 'not_available']);
    $this->actingAs($other)->post(route('card.report', ['token' => str_repeat('a', PlayerProfile::CARD_TOKEN_LENGTH)]), ['type' => 'other'])
        ->assertSessionHasErrors(['report' => 'not_available']);
    $this->actingAs($other)->post('/profiles/club/'.$profiles[0]->user_id.'/report', ['type' => 'other'])->assertNotFound();

    // A suspended account: refused.
    prpReport($this, User::factory()->suspended()->create(['role' => 'player']), $profiles[1])->assertSessionHasErrors(['report' => 'suspended']);
    expect(Report::count())->toBe(7);

    // Once the team closed it, the same reason is a new report.
    prpReport($this, $other, $profiles[1])->assertSessionHasNoErrors();
    Report::where('reporter_id', $other->id)->sole()->resolve(prpAdmin(), 'dismissed');
    prpReport($this, $other, $profiles[1])->assertSessionHasNoErrors();
    expect(Report::where('reporter_id', $other->id)->orderBy('id')->pluck('status')->all())->toBe(['dismissed', 'open']);
});

it('limits profile reports to 10 an hour per account, behind the reports limiter', function () {
    $coach = prpCoach();
    $member = prpMember();
    foreach (range(1, ProfileReports::PER_HOUR) as $i) {
        RateLimiter::hit('profile-report:'.$member->id, 3600);
    }
    prpReport($this, $member, $coach)->assertSessionHasErrors(['report' => 'rate_limited']);
    expect(Report::count())->toBe(0);

    // Another account is not limited by it; a report sent again while open adds nothing and uses nothing up.
    $other = prpMember('Binta Reporter');
    prpReport($this, $other, $coach)->assertSessionHasNoErrors();
    prpReport($this, $other, $coach)->assertSessionHasNoErrors();
    expect(Report::count())->toBe(1)->and(RateLimiter::attempts('profile-report:'.$other->id))->toBe(1);

    foreach (['profiles.report', 'card.report'] as $name) {
        expect(collect(Route::getRoutes()->getByName($name)->gatherMiddleware()))->toContain('auth')->toContain('throttle:reports');
    }
});

it('keeps an anonymous report anonymous: no name for the team, and the member never learns who reported', function () {
    $coach = prpCoach();
    $member = prpMember();
    prpReport($this, $member, $coach, ['anonymous' => true, 'description' => "Line one\u{202E}\nline two"])->assertSessionHasNoErrors();
    $report = Report::sole();
    expect($report->is_anonymous)->toBeTrue()->and($report->reporter_id)->toBe($member->id)
        ->and($report->description)->toBe("Line one\nline two");

    $admin = prpAdmin();
    $case = prpCase($this, $admin, $coach);
    expect($case['reports'][0])->toMatchArray(['type' => 'fake_profile', 'anonymous' => true, 'by' => null])
        ->and(json_encode($case))->not->toContain('Awa Reporter')->not->toContain($member->email);

    // Hidden by the team: the coach reads the reason, never who reported or decided (bells, own page, Copy my data).
    prpDecide($this, $admin, $coach, 'hide', 'Photos of another coach.')->assertSessionHasNoErrors();
    $seen = json_encode([
        $coach->user->notifications()->get()->pluck('data')->all(),
        prpProps($this, $coach->user, 'coaches'),
        $this->actingAs($coach->user)->get(route('account.export'))->assertOk()->json(),
    ]);
    expect($seen)->toContain('Photos of another coach.')
        ->not->toContain('Awa Reporter')->not->toContain($member->email)->not->toContain('Line one')->not->toContain('Team Admin');
});

it('lists reported profiles under Profiles on the Reports tab, money and minor reports first, with what the decision needs', function () {
    $coach = prpCoach();
    $agent = prpAgent();
    $player = prpPlayer();
    $admin = prpAdmin();
    $awa = prpMember('Awa Reporter');
    $binta = prpMember('Binta Reporter');
    prpSaved($awa, $agent, 'asks_for_money', 30);
    prpSaved($binta, $player, 'minor_safety', 20, true);
    prpSaved($binta, $coach, 'fake_profile', 5);
    // A Protect report (not about a profile), the newest of all.
    $protect = Report::create(['reporter_id' => $awa->id, 'type' => 'fake_club', 'subject' => 'Fake agent', 'description' => 'Please check.']);

    $all = prpProps($this, $admin, 'admin.reports');
    expect(collect($all['cases'])->pluck('key')->all())->toBe([
        'player_profile-'.$player->id, 'agent_profile-'.$agent->id, 'report-'.$protect->id, 'coach_profile-'.$coach->id,
    ])
        ->and($all['counts'])->toMatchArray(['all' => 4, 'protect' => 1, 'offers' => 0, 'profiles' => 3])
        ->and($all['hiddenProfiles'])->toBeNull();

    $props = prpProps($this, $admin, 'admin.reports', ['type' => 'profiles']);
    expect($props['filter'])->toBe('profiles')
        ->and(collect($props['cases'])->pluck('key')->all())->toBe(['player_profile-'.$player->id, 'agent_profile-'.$agent->id, 'coach_profile-'.$coach->id])
        ->and($props['hiddenProfiles'])->toBe(['cases' => [], 'more' => false])
        ->and(prpProps($this, $admin, 'admin.reports', ['type' => 'offers'])['cases'])->toBe([]);
    [$playerCase, $agentCase, $coachCase] = $props['cases'];

    expect($coachCase)->toMatchArray(['kind' => 'coach_profile', 'state' => 'new', 'urgent' => false, 'actions' => ['in_progress', 'hide', 'handled', 'dismissed']])
        ->and($coachCase['about'])->toMatchArray([
            'name' => 'Moussa Traore', 'account' => 'Moussa Traore', 'role' => 'coach', 'account_status' => 'active', 'country' => 'SN',
            'licence' => 'CAF B', 'shown' => true, 'hidden' => null, 'link' => route('coaches'),
            'accounts' => route('admin.accounts', ['q' => 'Moussa Traore']),
        ])
        ->and($coachCase['reports'][0])->toMatchArray(['type' => 'fake_profile', 'anonymous' => false, 'by' => ['name' => 'Binta Reporter', 'role' => 'player']]);
    expect($agentCase)->toMatchArray(['kind' => 'agent_profile', 'urgent' => true])
        ->and($agentCase['about'])->toMatchArray(['name' => 'Karim Benali', 'role' => 'agent', 'country' => 'MA', 'licence' => 'FIFA DEMO-'.$agent->user_id, 'link' => route('agents')]);
    expect($playerCase)->toMatchArray(['kind' => 'player_profile', 'urgent' => true])
        ->and($playerCase['about'])->toMatchArray(['name' => 'Yaya Card', 'role' => 'player', 'shown' => true, 'link' => route('card.show', ['token' => $player->card_token])])
        ->and($playerCase['reports'][0])->toMatchArray(['type' => 'minor_safety', 'anonymous' => true, 'by' => null]);

    // Never an email or a date of birth.
    $json = json_encode($props['cases']);
    expect($json)->not->toContain($coach->user->email)->not->toContain($agent->user->email)->not->toContain($player->user->email)
        ->not->toContain('date_of_birth')->not->toContain($player->date_of_birth->toDateString());
});

it('hides a reported profile with a reason: off its directory and links, and the member reads the reason in a bell', function () {
    $coach = prpCoach();
    $coach->shareCv();
    $cv = $coach->fresh()->cv_token;
    $admin = prpAdmin();
    $member = prpMember();
    prpReport($this, $member, $coach, ['type' => 'asks_for_money', 'description' => 'Asked me for 200 euros.'])->assertSessionHasNoErrors();
    expect(prpCase($this, $admin, $coach)['urgent'])->toBeTrue();

    // A reason is needed (the member reads it).
    prpDecide($this, $admin, $coach, 'hide', '')->assertSessionHasErrors(['reason' => 'admin.errors.reason']);
    expect($coach->fresh()->isHiddenByTeam())->toBeFalse();

    prpDecide($this, $admin, $coach, 'hide', 'Asks players for money.')->assertSessionHasNoErrors();
    $coach = $coach->fresh();
    $decision = AdminDecision::where('decision', AdminDecision::HIDDEN)->sole();
    $audit = AuditLog::where('action', 'profile.hidden')->sole();
    expect($coach->team_hidden_reason)->toBe('Asks players for money.')->and($coach->team_hidden_at)->not->toBeNull()
        ->and(Report::sole()->status)->toBe('resolved')
        ->and([$decision->user_id, $decision->reason, $decision->decided_by])->toBe([$coach->user_id, 'Asks players for money.', $admin->id])
        ->and([$audit->actor_id, $audit->target_type, $audit->target_id, $audit->meta])->toBe([$admin->id, $coach->getMorphClass(), $coach->id, null]);

    $bell = prpBell($coach->user, 'admin_profile_hidden');
    expect($bell)->toBe(['key' => 'notifications.admin_profile_hidden', 'params' => ['reason' => 'Asks players for money.'], 'admin_page' => 'coaches'])
        ->and(BellLinks::href($bell))->toBe(route('coaches'));

    // Off the directory and the public CV link; no new report about it.
    expect(collect(prpProps($this, null, 'coaches')['coaches'])->pluck('id')->all())->not->toContain($coach->user_id)
        ->and(CoachProfile::inDirectory()->whereKey($coach->id)->exists())->toBeFalse();
    $this->get(route('cv.show', ['token' => $cv]))->assertNotFound();
    prpReport($this, prpMember('Late Reporter'), $coach)->assertSessionHasErrors(['report' => 'not_available']);

    // The coach's own page says so, with the reason; the CV can't be shared meanwhile.
    expect(prpProps($this, $coach->user, 'coaches')['myProfile']['teamHidden'])
        ->toBe(['reason' => 'Asks players for money.', 'since' => $coach->team_hidden_at->toIso8601String()])
        ->and(CoachCvController::ownerData($coach->user, $coach))->toMatchArray(['block' => 'hidden', 'url' => null, 'reason' => 'Asks players for money.']);
    $this->actingAs($coach->user)->post(route('passport.cv.share'))->assertSessionHasErrors(['cv' => 'coach_cv.errors.hidden']);

    // Out of the queue, on the list of profiles hidden by the team (to show it again); Undo offered.
    $props = prpProps($this, $admin, 'admin.reports', ['type' => 'profiles']);
    expect($props['cases'])->toBe([])->and($props['counts']['profiles'])->toBe(0)
        ->and($props['hiddenProfiles']['cases'])->toHaveCount(1);
    $hidden = $props['hiddenProfiles']['cases'][0];
    expect($hidden)->toMatchArray([
        'key' => 'coach_profile-'.$coach->id, 'state' => 'hidden', 'urgent' => false, 'actions' => ['restore'],
        'latest_at' => $coach->team_hidden_at->toIso8601String(),
    ])
        ->and($hidden['about'])->toMatchArray([
            'shown' => false, 'link' => null, 'hidden' => ['reason' => 'Asks players for money.', 'since' => $coach->team_hidden_at->toIso8601String()],
        ])
        ->and(collect(AdminReports::decided())->first())->toMatchArray(['kind' => 'coach_profile', 'label' => ['name' => 'Moussa Traore'], 'decision' => 'hidden', 'undo' => true]);
});

it('shows a hidden profile again, and Undo takes back a hide or a "Show again" with the member\'s bells', function () {
    $agent = prpAgent();
    $admin = prpAdmin();
    prpReport($this, prpMember(), $agent)->assertSessionHasNoErrors();
    prpDecide($this, $admin, $agent, 'hide', 'Licence number of someone else.')->assertSessionHasNoErrors();
    expect($agent->fresh()->isHiddenByTeam())->toBeTrue();

    // Undo of the hide: shown again, the report open again, a bell.
    prpUndo($this, $admin, AdminDecision::where('decision', AdminDecision::HIDDEN)->sole()->id)->assertSessionHasNoErrors();
    expect($agent->fresh()->isHiddenByTeam())->toBeFalse()->and(Report::sole()->status)->toBe('open')
        ->and(AgentProfile::inDirectory()->whereKey($agent->id)->exists())->toBeTrue()
        ->and(prpBell($agent->user, 'admin_profile_hide_undone'))->toBe(['key' => 'notifications.admin_profile_hide_undone', 'params' => [], 'admin_page' => 'agents'])
        ->and(prpCase($this, $admin, $agent))->toMatchArray(['state' => 'new', 'actions' => ['in_progress', 'hide', 'handled', 'dismissed']]);

    // Hidden again; later shown again from the list of hidden profiles: the member reads why.
    prpDecide($this, $admin, $agent, 'hide', 'Licence number of someone else.')->assertSessionHasNoErrors();
    $since = $agent->fresh()->team_hidden_at->toIso8601String();
    $this->travel(10)->minutes();
    expect(prpCase($this, $admin, $agent))->toMatchArray(['state' => 'hidden', 'actions' => ['restore']]);
    prpDecide($this, $admin, $agent, 'restore', 'Licence confirmed by the federation.')->assertSessionHasNoErrors();
    $shown = AdminDecision::where('decision', AdminDecision::RESTORED)->sole();
    expect($agent->fresh()->isHiddenByTeam())->toBeFalse()->and($shown->user_id)->toBe($agent->user_id)
        ->and(prpBell($agent->user, 'admin_profile_shown'))
        ->toBe(['key' => 'notifications.admin_profile_shown', 'params' => ['reason' => 'Licence confirmed by the federation.'], 'admin_page' => 'agents'])
        ->and(AuditLog::where('action', 'profile.shown')->count())->toBe(2)
        ->and(prpCase($this, $admin, $agent))->toBeNull();

    // Undo of "Show again": hidden again since the earlier time, with the earlier reason; not twice.
    prpUndo($this, $admin, $shown->id)->assertSessionHasNoErrors();
    $agent = $agent->fresh();
    expect($agent->team_hidden_at->toIso8601String())->toBe($since)->and($agent->team_hidden_reason)->toBe('Licence number of someone else.')
        ->and(prpBell($agent->user, 'admin_profile_hidden_again'))
        ->toBe(['key' => 'notifications.admin_profile_hidden_again', 'params' => ['reason' => 'Licence number of someone else.'], 'admin_page' => 'agents'])
        ->and(AuditLog::where('action', 'profile.hidden_again')->count())->toBe(1);
    prpUndo($this, $admin, $shown->id)->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
});

it('closes a profile case as handled or dismissed without hiding it or a bell, and refuses stale decisions and non-admins', function () {
    $photographer = prpPhotographer();
    $sponsor = prpSponsor();
    $admin = prpAdmin();
    $member = prpMember();
    prpReport($this, $member, $photographer, ['type' => 'inappropriate_content'])->assertSessionHasNoErrors();
    prpReport($this, $member, $sponsor, ['type' => 'other'])->assertSessionHasNoErrors();

    // A stale version, a decision not offered (not hidden: nothing to show again), other accounts, the model itself.
    $version = prpCase($this, $admin, $photographer)['version'];
    $decide = fn (User $by, string $decision, string $v) => $this->actingAs($by)->from(route('admin.reports'))
        ->post(route('admin.reports.decide', ['kind' => 'photographer_profile', 'id' => $photographer->id]), ['decision' => $decision, 'version' => $v, 'reason' => 'Checked with the member.']);
    $decide($admin, 'hide', 'stale')->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    $decide($admin, 'restore', $version)->assertSessionHasErrors(['decision' => 'admin.errors.invalid']);
    foreach ([$member, $photographer->user, User::factory()->admin()->suspended()->create()] as $user) {
        $decide($user, 'hide', $version)->assertForbidden();
    }
    expect(fn () => $photographer->hideByTeam($member, 'No.'))->toThrow(AuthorizationException::class)
        ->and($photographer->fresh()->isHiddenByTeam())->toBeFalse();

    prpDecide($this, $admin, $photographer, 'handled', 'Talked to the photographer.')->assertSessionHasNoErrors();
    prpDecide($this, $admin, $sponsor, 'dismissed', 'Nothing wrong found.')->assertSessionHasNoErrors();
    $profileBells = fn (User $u) => $u->notifications()->where('type', 'like', 'notifications.admin_profile_%')->count();
    expect(Report::orderBy('id')->pluck('status')->all())->toBe(['resolved', 'dismissed'])
        ->and(PhotographerProfile::inDirectory()->whereKey($photographer->id)->exists())->toBeTrue()
        ->and(SponsorProfile::inDirectory()->whereKey($sponsor->id)->exists())->toBeTrue()
        ->and($profileBells($photographer->user) + $profileBells($sponsor->user))->toBe(0)
        ->and(AdminDecision::whereNotNull('user_id')->count())->toBe(0);

    // Reported at the moment the team hid it: shown again, or kept hidden (handled).
    $photographer->hideByTeam($admin, 'Photos of minors without consent.');
    prpSaved($member, $photographer, 'minor_safety');
    expect(prpCase($this, $admin, $photographer))->toMatchArray(['state' => 'new', 'urgent' => true, 'actions' => ['in_progress', 'restore', 'handled']]);
    prpDecide($this, $admin, $photographer, 'handled', 'Kept hidden.')->assertSessionHasNoErrors();
    expect($photographer->fresh()->isHiddenByTeam())->toBeTrue()
        ->and(prpCase($this, $admin, $photographer))->toMatchArray(['state' => 'hidden', 'actions' => ['restore']]);
});

it('leaves a hidden profile out of its directory, the talent search, booking, applying and the public links until shown again', function () {
    $admin = prpAdmin();
    $coach = prpCoach();
    $coach->shareCv();
    $cv = $coach->fresh()->cv_token;
    $agent = prpAgent();
    $photographer = prpPhotographer();
    $sponsor = prpSponsor();
    $player = prpPlayer();
    $profiles = [$coach, $agent, $photographer, $sponsor, $player];

    $found = fn () => [
        collect(prpProps($this, null, 'coaches')['coaches'])->pluck('id')->contains($coach->user_id),
        collect(prpProps($this, null, 'agents')['agents'])->pluck('id')->contains($agent->user_id),
        collect(prpProps($this, null, 'photographers')['photographers'])->pluck('id')->contains($photographer->user_id),
        collect(prpProps($this, null, 'sponsors')['sponsors'])->pluck('id')->contains($sponsor->user_id),
        PlayerProfile::inTalentSearch()->whereKey($player->id)->exists(),
        PlayerProfile::findCard((string) $player->card_token) !== null,
        CoachProfile::findCv((string) $cv) !== null,
        collect($this->getJson(route('protect.agents', ['name' => 'Karim']))->json('agents'))->pluck('name')->contains('Karim Benali'),
    ];
    expect($found())->toBe(array_fill(0, 8, true));

    foreach ($profiles as $profile) {
        $profile->hideByTeam($admin, 'Checked after a report.');
    }
    expect($found())->toBe(array_fill(0, 8, false));
    $this->get(route('card.show', ['token' => $player->card_token]))->assertNotFound();
    $this->get(route('cv.show', ['token' => $cv]))->assertNotFound();
    $viewer = prpMember('Club Scout');
    $this->actingAs($viewer)->post(route('photographers.book', $photographer->user), ['service' => 'full_match'])->assertNotFound();
    $this->actingAs($viewer)->post(route('sponsors.apply', $sponsor->user))->assertNotFound();

    // Each member's own page says so, with the reason (the sponsor's own card is not pushed back onto its page).
    expect(prpProps($this, $coach->user, 'coaches')['myProfile']['teamHidden']['reason'])->toBe('Checked after a report.')
        ->and(prpProps($this, $agent->user, 'agents')['myProfile']['teamHidden']['reason'])->toBe('Checked after a report.')
        ->and(prpProps($this, $photographer->user, 'photographers')['myProfile']['teamHidden']['reason'])->toBe('Checked after a report.');
    $sponsorPage = prpProps($this, $sponsor->user, 'sponsors');
    expect($sponsorPage['myProfile']['teamHidden']['reason'])->toBe('Checked after a report.')
        ->and(collect($sponsorPage['sponsors'])->pluck('id')->all())->not->toContain($sponsor->user_id);
    $listing = prpProps($this, $player->user, 'clubs')['myListing'];
    expect($listing['shown'])->toBeFalse()->and($listing['teamHidden']['reason'])->toBe('Checked after a report.')
        ->and(PlayerCardController::ownerData($player->user, $player->fresh()))
        ->toBe(['block' => 'hidden', 'url' => null, 'since' => null, 'reason' => 'Checked after a report.']);
    $this->actingAs($player->user)->post(route('passport.card.share'))->assertSessionHasErrors(['card' => 'player_card.errors.hidden']);

    // Shown again: everything is back, the same links.
    foreach ($profiles as $profile) {
        $profile->showByTeam($admin);
    }
    expect($found())->toBe(array_fill(0, 8, true))
        ->and(PlayerCardController::ownerData($player->user, $player->fresh())['block'])->toBeNull();
});

it('lists the reporter\'s profile reports on Protect › My reports and in Copy my data, by the name on the card', function () {
    $sponsor = prpSponsor();
    $player = prpPlayer();
    $member = prpMember();
    prpReport($this, $member, $sponsor, ['type' => 'asks_for_money', 'description' => 'Asked for a fee to apply.'])->assertSessionHasNoErrors();
    prpReport($this, $member, $player, ['anonymous' => true])->assertSessionHasNoErrors();

    expect(collect(prpProps($this, $member, 'protect')['myReports'])->pluck('about')->all())->toBe([
        ['kind' => 'profile', 'text' => 'Yaya Card'],
        ['kind' => 'profile', 'text' => 'Atlas Sportswear'],
    ]);

    $mine = $this->actingAs($member)->get(route('account.export'))->assertOk()->json('reportsMade');
    expect($mine)->toHaveCount(2)
        ->and(collect($mine)->firstWhere('type', 'asks_for_money'))->toMatchArray([
            'reportable_type' => $sponsor->getMorphClass(), 'reportable_id' => $sponsor->id, 'description' => 'Asked for a fee to apply.',
            'is_anonymous' => false, 'status' => 'open',
        ])
        ->and(collect($mine)->firstWhere('type', 'fake_profile'))->toMatchArray(['is_anonymous' => true])
        ->and($mine[0])->not->toHaveKey('reporter_id');

    // The reported members' own data never names who reported.
    $theirs = json_encode([
        $this->actingAs($sponsor->user)->get(route('account.export'))->assertOk()->json(),
        $this->actingAs($player->user)->get(route('account.export'))->assertOk()->json(),
    ]);
    expect($theirs)->not->toContain('Awa Reporter')->not->toContain($member->email)->not->toContain('Asked for a fee');
});

it('has the new texts in all 8 languages, and the replaced ones are gone', function () {
    $keys = [
        'profile_report.button', 'profile_report.button_for', 'profile_report.title', 'profile_report.note', 'profile_report.thanks',
        'profile_report.not_available', 'profile_report.hidden.title', 'profile_report.hidden.text', 'profile_report.hidden.reason',
        'player_card.errors.hidden', 'coach_cv.errors.hidden', 'protect.mine.profile', 'admin.reports.filter.profiles',
        'admin.reports.action.hide', 'admin.reports.does.hide_profile', 'admin.reports.does.restore_profile',
        'admin.reports.decision.hidden', 'admin.reports.state.hidden', 'admin.reports.urgent', 'admin.reports.undo_profile',
        'admin.reports.profile.account', 'admin.reports.profile.open_account', 'admin.reports.hidden_list.title',
        ...array_map(fn ($t) => "profile_report.types.$t", ProfileReports::TYPES),
        ...array_map(fn ($k) => "admin.reports.kind.$k", array_keys(ProfileReports::KINDS)),
    ];
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $texts = json_decode(file_get_contents(base_path("../packages/shared/src/i18n/locales/$lang.json")), true);
        foreach ($keys as $key) {
            expect($texts[$key] ?? '')->not->toBe('', "$lang: $key");
        }
        foreach (['profile_hidden', 'profile_shown', 'profile_hidden_again'] as $bell) {
            expect($texts["notifications.admin_$bell"] ?? '')->toContain('{reason}');
        }
        expect($texts['notifications.admin_profile_hide_undone'] ?? '')->not->toBe('')
            ->and($texts['profile_report.button_for'])->toContain('{name}')
            ->and($texts)->not->toHaveKey('agents.card.report')->not->toHaveKey('messages.report.hint');
        // The bells' emails (BellEmails) have them too.
        $mail = require base_path("lang/$lang/bells.php");
        expect(json_encode($mail, JSON_UNESCAPED_UNICODE))->toContain('admin_profile_hidden')->toContain('admin_profile_hide_undone');
    }
});
