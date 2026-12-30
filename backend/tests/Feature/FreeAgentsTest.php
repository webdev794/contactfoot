<?php

use App\Http\Controllers\FreeAgentsController;
use App\Models\AuditLog;
use App\Models\CareerEntry;
use App\Models\Club;
use App\Models\ContractConfirmation;
use App\Models\Guardian;
use App\Models\Media;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Models\ValueSetting;
use App\Services\ContractStatus;
use Carbon\CarbonInterface;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

// Data › Free agents (decisions.md 2026-12-23): adults of the talent search whose contract status (declared on My
// estimated value and shown to clubs by the player's choice) their current club confirmed, for staff of verified clubs
// and academies; that club's staff confirm or reject what players naming it declared (audit_log); players see their own
// status; everyone else an explanation. Never under-18s or players without a date of birth, never a stale status.

function faProps($test, ?User $user): array
{
    $out = null;
    if ($user === null) {
        auth()->forgetGuards(); // a guest, even after requests made as someone
    }
    ($user ? $test->actingAs($user) : $test)->get(route('free_agents'))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $p->component('free-agents/index');
            $out = $p->toArray()['props'];
        });

    return $out;
}

/** A member of $club (a new verified club when null). */
function faStaff(?Club $club = null, string $role = 'club'): User
{
    $club ??= Club::factory()->verified()->create();
    $staff = User::factory()->create(['role' => $role]);
    $club->members()->attach($staff->id, ['member_role' => 'owner']);

    return $staff->fresh();
}

/**
 * A player (22 unless 'age' is given) who declared $months (0 = free agent, null = none) on $on, shown to clubs unless
 * $shown is false, with $club on their latest season in My career.
 */
function faPlayer(string $name, ?Club $club, ?int $months = 12, array $profile = [], ?CarbonInterface $on = null, bool $shown = true): PlayerProfile
{
    $age = $profile['age'] ?? 22;
    unset($profile['age']);
    $p = PlayerProfile::factory()->aged($age)->create([
        'name' => $name, 'position' => 'striker', 'origin_country' => 'SN', 'sex' => 'male', ...$profile,
    ]);
    ValueSetting::create(['user_id' => $p->user_id, 'contract_months' => $months,
        'contract_set_on' => $months === null ? null : ($on ?? today()), 'contract_visible_to_clubs' => $shown]);
    if ($club) {
        faSeason($p, $club->name);
    }

    return $p;
}

function faSeason(PlayerProfile $p, string $clubName, int $year = 2026, string $type = 'season'): CareerEntry
{
    return CareerEntry::factory()->create(['player_profile_id' => $p->id, 'year' => $year, 'type' => $type,
        'season' => $year.'/'.substr((string) ($year + 1), 2), 'club_name' => $clubName, 'matches' => 10]);
}

/** A club member answers through the page, sending the declaration the page showed (unless overridden). */
function faDecide($test, User $staff, PlayerProfile $p, string $decision = 'confirm', array $override = [])
{
    $s = ValueSetting::where('user_id', $p->user_id)->first();

    return $test->actingAs($staff)->post(route('free_agents.decide', $p->user_id), [
        'decision' => $decision, 'declared_on' => $s?->contract_set_on?->toDateString(), 'months' => $s?->contract_months, ...$override,
    ]);
}

function faNames(array $props, string $list = 'players'): array
{
    return collect($props[$list])->pluck('name')->all();
}

it('is a built page in the Data menu: the list for verified clubs, their own status for players, an explanation otherwise', function () {
    $page = collect(json_decode(file_get_contents(base_path('routes/pages.json')), true))->firstWhere('id', 'free_agents');
    expect($page['built'])->toBeTrue();

    $club = Club::factory()->verified()->create(['name' => 'Home FC']);
    $listed = faPlayer('Listed Player', $club, 0);
    faDecide($this, faStaff($club), $listed)->assertSessionHasNoErrors();

    $suspended = faStaff();
    $suspended->forceFill(['status' => 'suspended'])->save();
    $cases = [
        [null, 'guest'],
        [faStaff(Club::factory()->create()), 'club_unverified'],
        [User::factory()->create(['role' => 'club']), 'club_unverified'],
        [faStaff(Club::factory()->create(), 'academy'), 'club_unverified'],
        [$suspended, 'other'],
    ];
    foreach (['coach', 'agent', 'scout', 'photographer', 'sponsor', 'admin'] as $role) {
        $cases[] = [User::factory()->create(['role' => $role]), 'other'];
    }
    foreach ($cases as [$user, $mode]) {
        $props = faProps($this, $user);
        expect($props['mode'])->toBe($mode)
            ->and($props)->not->toHaveKey('players')->not->toHaveKey('confirmations')->not->toHaveKey('me')
            ->and(json_encode($props))->not->toContain('Listed Player');
    }

    expect(faProps($this, faStaff())['mode'])->toBe('recruiter')
        ->and(faProps($this, faStaff(null, 'academy'))['mode'])->toBe('recruiter');
    // A player sees their own status only, never the list.
    $other = faProps($this, PlayerProfile::factory()->aged(25)->create()->user);
    expect($other['mode'])->toBe('self')->and($other)->not->toHaveKey('players')
        ->and(json_encode($other))->not->toContain('Listed Player');
});

it('lists only adults of the talent search whose status their current club confirmed, free agents first', function () {
    // Make user ids and passport ids differ.
    User::factory()->count(3)->create();
    $club = Club::factory()->verified()->create(['name' => 'FC Rivière-Nord', 'level' => 'second_tier']);
    $staff = faStaff($club);
    $viewer = faStaff();

    $free = faPlayer('Zoe Free', $club, 0, ['sex' => 'female', 'origin_country' => 'KE']);
    $soon = faPlayer('Bob Soon', $club, 4, ['origin_country' => 'MA']);
    $later = faPlayer('Al Later', $club, 30, ['origin_country' => 'XK']);
    $soon->user->forceFill(['phone' => '+221770000000'])->save();
    ValueSetting::where('user_id', $soon->user_id)->update(['league_level' => 'african_top_flight', 'playing_time_pct' => 80]);
    Media::create(['user_id' => $soon->user_id, 'kind' => 'video', 'video_uid' => 'v1', 'title' => 'Clip', 'visibility' => 'verified_clubs']);
    foreach ([$free, $soon, $later] as $p) {
        faDecide($this, $staff, $p)->assertSessionHasNoErrors();
    }
    // Declared but not confirmed (waiting, or rejected): never listed.
    faPlayer('Not Decided', $club, 3);
    faDecide($this, $staff, faPlayer('Was Rejected', $club, 3), 'reject')->assertSessionHasNoErrors();

    $props = faProps($this, $viewer);
    $on = today()->toDateString();
    expect(faNames($props))->toBe(['Zoe Free', 'Bob Soon', 'Al Later'])
        ->and($props['total'])->toBe(3)
        ->and($props['counts'])->toBe(['free' => 1, 'soon' => 1, 'shortlist' => 0])
        ->and($props['confirmations'])->toBe([])
        ->and($props['options']['regions'])->toContain('west_africa');
    $cards = collect($props['players'])->keyBy('name');
    expect(array_keys($cards['Bob Soon']))->toBe(['id', 'name', 'photo', 'position', 'age', 'country', 'region', 'sex', 'has_video', 'shortlisted',
        'contract', 'club_level'])
        ->and($cards['Bob Soon'])->toMatchArray(['id' => $soon->user_id, 'position' => 'striker', 'age' => 22, 'country' => 'MA',
            'region' => 'north_africa', 'sex' => 'male', 'has_video' => true, 'shortlisted' => false, 'club_level' => 'second_tier'])
        ->and($cards['Bob Soon']['contract'])->toBe(['state' => 'months', 'months' => 4, 'club' => 'FC Rivière-Nord', 'confirmed_on' => $on, 'by_team' => false])
        ->and($cards['Zoe Free']['contract'])->toBe(['state' => 'free_agent', 'months' => null, 'club' => 'FC Rivière-Nord', 'confirmed_on' => $on, 'by_team' => false])
        ->and($cards['Zoe Free'])->toMatchArray(['region' => 'east_africa', 'sex' => 'female', 'has_video' => false])
        // A country outside Africa: no region.
        ->and($cards['Al Later']['region'])->toBeNull();
    // No email, phone, date of birth, estimated value or other private settings.
    $json = json_encode($props);
    expect($json)->not->toContain($soon->user->email)->not->toContain('+221770000000')
        ->not->toContain($soon->date_of_birth->toDateString())->not->toContain('african_top_flight')
        ->not->toContain('playing_time')->not->toContain('"estimate"')->not->toContain('_eur')
        ->not->toContain('Not Decided')->not->toContain('Was Rejected');

    // The shortlist star (Network › For clubs) counts the listed players in the club's shortlist.
    $this->actingAs($viewer)->post(route('clubs.shortlist', $free->user_id))->assertSessionHasNoErrors();
    $props = faProps($this, $viewer);
    expect($props['counts']['shortlist'])->toBe(1)->and($props['players'][0]['shortlisted'])->toBeTrue();

    // Confirmed, then: not shown any more, hidden from the search, suspended, under 18 after a corrected date of birth.
    ValueSetting::where('user_id', $later->user_id)->update(['contract_visible_to_clubs' => false]);
    expect(faNames(faProps($this, $viewer)))->toBe(['Zoe Free', 'Bob Soon']);
    $soon->update(['in_talent_search' => false]);
    expect(faNames(faProps($this, $viewer)))->toBe(['Zoe Free']);
    $soon->update(['in_talent_search' => true]);
    $soon->user->forceFill(['status' => 'suspended'])->save();
    expect(faNames(faProps($this, $viewer)))->toBe(['Zoe Free']);
    $free->update(['date_of_birth' => today()->subYears(17)->toDateString()]);
    expect(faProps($this, $viewer)['players'])->toBe([]);

    // Never an under-18 (even in the search with a consented guardian) or a passport without a date of birth, even
    // with a decision on file.
    $minor = faPlayer('Young Player', $club, 0, ['age' => 16]);
    Guardian::create(['guardian_user_id' => User::factory()->create()->id, 'minor_user_id' => $minor->user_id,
        'relationship' => 'parent', 'consent_at' => now()]);
    $noDate = faPlayer('No Date', $club, 0);
    $noDate->forceFill(['date_of_birth' => null])->saveQuietly();
    foreach ([$minor, $noDate] as $p) {
        ContractConfirmation::decide($club, $p->user, ValueSetting::where('user_id', $p->user_id)->first(), ContractConfirmation::CONFIRMED, null);
    }
    expect(faProps($this, $viewer)['players'])->toBe([])
        ->and(faNames(faProps($this, $staff), 'confirmations'))->not->toContain('Young Player')->not->toContain('No Date');

    // The confirming club loses its verification: its confirmations no longer count, and its staff see the explanation.
    $bob = faPlayer('Bob Again', $club, 5);
    faDecide($this, $staff, $bob)->assertSessionHasNoErrors();
    expect(faNames(faProps($this, $viewer)))->toBe(['Bob Again']);
    $club->forceFill(['verification_status' => 'pending'])->save();
    expect(faProps($this, $viewer)['players'])->toBe([])
        ->and(faProps($this, $staff)['mode'])->toBe('club_unverified');
});

it('lets the current club confirm or reject what the player declared, with who and when (audit log)', function () {
    $club = Club::factory()->verified()->create(['name' => 'FC Rivière-Nord']);
    $staff = faStaff($club);
    $declared = today()->subDays(3);
    // Names compared without case, accents, punctuation, extra spaces or invisible characters.
    $p = faPlayer('Jean Mukendi', null, 24, [], $declared);
    faSeason($p, "  fc  RIVIERE\u{200B}-nord. ");
    faPlayer('Elsewhere Player', Club::factory()->verified()->create(['name' => 'Elsewhere FC']), 6);

    $props = faProps($this, $staff);
    expect($props['players'])->toBe([])
        ->and($props['confirmations'])->toBe([[
            'id' => $p->user_id, 'name' => 'Jean Mukendi', 'position' => 'striker', 'age' => 22, 'state' => 'pending',
            'free_agent' => false, 'months' => 24, 'declared_months' => 24, 'declared_on' => $declared->toDateString(), 'decided_on' => null,
        ]]);

    faDecide($this, $staff, $p)->assertRedirect()->assertSessionHasNoErrors();
    $row = ContractConfirmation::sole();
    expect($row->only(['player_user_id', 'club_id', 'status', 'contract_months', 'decided_by']))
        ->toBe(['player_user_id' => $p->user_id, 'club_id' => $club->id, 'status' => 'confirmed', 'contract_months' => 24, 'decided_by' => $staff->id])
        // Fixed dates, never a running countdown.
        ->and($row->declared_on->toDateString())->toBe($declared->toDateString())
        ->and($row->contract_ends_on->toDateString())->toBe($declared->copy()->addMonthsNoOverflow(24)->toDateString())
        ->and($row->decided_at->isToday())->toBeTrue();
    $log = AuditLog::where('action', ContractConfirmation::CONFIRMED_ACTION)->sole();
    expect($log->actor_id)->toBe($staff->id)->and($log->target_id)->toBe($row->id)->and($log->meta)->toBe(['club_id' => $club->id]);
    expect(faNames(faProps($this, faStaff())))->toBe(['Jean Mukendi'])
        ->and(faProps($this, $staff)['confirmations'][0])->toMatchArray(['state' => 'confirmed', 'decided_on' => today()->toDateString()]);

    // Rejecting takes the player off the list (other clubs never learn why).
    faDecide($this, $staff, $p, 'reject')->assertSessionHasNoErrors();
    expect(ContractConfirmation::sole()->status)->toBe('rejected')
        ->and(AuditLog::where('action', ContractConfirmation::REJECTED_ACTION)->count())->toBe(1)
        ->and(faProps($this, faStaff())['players'])->toBe([])
        ->and(faProps($this, $staff)['confirmations'][0]['state'])->toBe('rejected');

    // A new declaration resets the decision: waiting again, with the new months and day.
    faDecide($this, $staff, $p)->assertSessionHasNoErrors();
    $this->actingAs($p->user)->put(route('value.settings'), ['contract_months' => 20])->assertSessionHasNoErrors();
    expect(ContractConfirmation::count())->toBe(0)
        ->and(faProps($this, $staff)['confirmations'][0])->toMatchArray(['state' => 'pending', 'declared_months' => 20, 'declared_on' => today()->toDateString()])
        ->and(faProps($this, faStaff())['players'])->toBe([]);
    // Other settings don't.
    faDecide($this, $staff, $p)->assertSessionHasNoErrors();
    $this->actingAs($p->user)->put(route('value.settings'), ['league_level' => 'african_top_flight', 'playing_time_pct' => 50])->assertSessionHasNoErrors();
    expect(ContractConfirmation::count())->toBe(1)->and(faNames(faProps($this, faStaff())))->toBe(['Jean Mukendi']);
});

it('refuses decisions from anyone but the current club, on another declaration, or about players who cannot be listed', function () {
    $club = Club::factory()->verified()->create(['name' => 'Home FC']);
    $staff = faStaff($club);
    $p = faPlayer('Declared', $club, 8);
    $changed = ['decision' => 'free_agents.errors.changed'];
    $body = ['decision' => 'confirm', 'declared_on' => today()->toDateString(), 'months' => 8];

    // Guests sign in first; players, unverified clubs and other roles are refused.
    $this->post(route('free_agents.decide', $p->user_id), $body)->assertRedirect(route('login'));
    foreach ([$p->user, faStaff(Club::factory()->create()), User::factory()->create(['role' => 'coach'])] as $user) {
        $this->actingAs($user)->post(route('free_agents.decide', $p->user_id), $body)->assertForbidden();
    }
    // Another verified club gets the same answer as for any player it can't decide about.
    faDecide($this, faStaff(), $p)->assertSessionHasErrors($changed);
    // Not the declaration the player has now (changed meanwhile).
    faDecide($this, $staff, $p, 'confirm', ['months' => 9])->assertSessionHasErrors($changed);
    faDecide($this, $staff, $p, 'confirm', ['declared_on' => today()->subDay()->toDateString()])->assertSessionHasErrors($changed);
    // Invalid answers.
    faDecide($this, $staff, $p, 'maybe')->assertSessionHasErrors(['decision' => 'free_agents.errors.invalid']);
    faDecide($this, $staff, $p, 'confirm', ['months' => 'x'])->assertSessionHasErrors(['months' => 'free_agents.errors.invalid']);
    faDecide($this, $staff, $p, 'confirm', ['declared_on' => 'soon'])->assertSessionHasErrors(['declared_on' => 'free_agents.errors.invalid']);

    // Players who can't be listed: under 18 (even with a consented guardian), not shown to clubs, out of the search,
    // out of date; and accounts that are not players.
    $minor = faPlayer('Minor', $club, 5, ['age' => 16]);
    Guardian::create(['guardian_user_id' => User::factory()->create()->id, 'minor_user_id' => $minor->user_id,
        'relationship' => 'parent', 'consent_at' => now()]);
    $notShown = faPlayer('Not Shown', $club, 5, [], null, false);
    $hidden = faPlayer('Hidden', $club, 5, ['in_talent_search' => false]);
    $old = faPlayer('Old', $club, 12, [], today()->subMonths(12));
    foreach ([$minor, $notShown, $hidden, $old] as $x) {
        faDecide($this, $staff, $x)->assertSessionHasErrors($changed);
    }
    $this->actingAs($staff)->post(route('free_agents.decide', $staff->id), $body)->assertSessionHasErrors($changed);
    // An account id that doesn't exist gets the same answer, so the answers don't tell which ids exist (B144); an id
    // that is not a number is no route at all.
    $this->actingAs($staff)->post(route('free_agents.decide', User::max('id') + 1000), $body)->assertSessionHasErrors($changed);
    $this->actingAs($staff)->post(url('free-agents/confirmations/99999999999999999999'), $body)->assertSessionHasErrors($changed);
    $this->actingAs($staff)->post(url('free-agents/confirmations/abc'), $body)->assertNotFound();

    expect(ContractConfirmation::count())->toBe(0)
        ->and(AuditLog::whereIn('action', [ContractConfirmation::CONFIRMED_ACTION, ContractConfirmation::REJECTED_ACTION])->count())->toBe(0)
        // The club's list shows none of them.
        ->and(faNames(faProps($this, $staff), 'confirmations'))->toBe(['Declared']);
});

it('takes the current club from the latest season or academy year, never a call-up, and only one verified club of that name', function () {
    $home = Club::factory()->verified()->create(['name' => 'Home FC']);
    $homeStaff = faStaff($home);
    $viewer = faStaff();
    $p = faPlayer('Mover', null, 10);
    faSeason($p, 'Home FC', 2025);
    faSeason($p, 'National Team U23', 2026, 'national_call_up');
    expect(ContractStatus::of($p->fresh())['club'])->toBe('Home FC');
    faDecide($this, $homeStaff, $p)->assertSessionHasNoErrors();
    expect(faNames(faProps($this, $viewer)))->toBe(['Mover']);

    // A newer season at another verified club: that club confirms again; the old club can't any more.
    $new = Club::factory()->verified()->create(['name' => 'New Club SC']);
    $newStaff = faStaff($new);
    faSeason($p, 'New Club SC', 2026);
    expect(faProps($this, $viewer)['players'])->toBe([])
        ->and(faProps($this, $homeStaff)['confirmations'])->toBe([])
        ->and(faProps($this, $newStaff)['confirmations'][0]['state'])->toBe('pending')
        ->and(faProps($this, $p->user)['me'])->toMatchArray(['state' => 'pending', 'club' => 'New Club SC']);
    faDecide($this, $homeStaff, $p)->assertSessionHasErrors(['decision' => 'free_agents.errors.changed']);
    faDecide($this, $newStaff, $p)->assertSessionHasNoErrors();
    expect(faNames(faProps($this, $viewer)))->toBe(['Mover'])
        ->and(collect(faProps($this, $viewer)['players'])->first()['contract']['club'])->toBe('New Club SC');

    // An academy year counts too.
    $academy = Club::factory()->verified()->create(['name' => 'Academy Nord', 'level' => 'academy']);
    $q = faPlayer('Academy Player', null, 3);
    faSeason($q, 'Academy Nord', 2026, 'academy');
    faDecide($this, faStaff($academy, 'academy'), $q)->assertSessionHasNoErrors();
    expect(faNames(faProps($this, $viewer)))->toBe(['Academy Player', 'Mover']);

    // A club that is not a verified Contactfoot club, or a name two verified clubs share: nobody can confirm. The player
    // is told which of the two (B142: the shared name used to read "not a verified club"); other clubs see neither.
    $unverified = Club::factory()->create(['name' => 'Waiting FC']);
    $r = faPlayer('At Waiting', $unverified, 4);
    Club::factory()->verified()->create(['name' => 'Twin FC']);
    Club::factory()->verified()->create(['name' => 'twin-fc']);
    $s = faPlayer('At Twin', null, 4);
    faSeason($s, 'Twin FC');
    expect(faProps($this, $r->user)['me'])->toMatchArray(['state' => 'club_not_found', 'club' => 'Waiting FC'])
        ->and(faProps($this, $s->user)['me'])->toMatchArray(['state' => 'club_ambiguous', 'club' => 'Twin FC', 'declared_months' => 4])
        ->and(ContractStatus::forClubs(ContractStatus::of($s->fresh())))->toBe(['state' => 'unconfirmed', 'months' => null, 'club' => null, 'confirmed_on' => null, 'by_team' => false])
        ->and(ContractStatus::forClubs(ContractStatus::of($r->fresh()))['state'])->toBe('unconfirmed');
    faDecide($this, faStaff($unverified), $r)->assertForbidden();
    foreach (Club::where('name', 'like', 'twin%')->get() as $twin) {
        faDecide($this, faStaff($twin), $s)->assertSessionHasErrors(['decision' => 'free_agents.errors.changed']);
    }
    // Its own text in the 8 languages, true for that case.
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $texts = json_decode(file_get_contents(base_path("../packages/shared/src/i18n/locales/$lang.json")), true);
        expect($texts['free_agents.self.state.club_ambiguous'] ?? null)->toBeString()->toContain('{club}')
            ->not->toBe($texts['free_agents.self.state.club_not_found']);
    }
    expect(json_decode(file_get_contents(base_path('../packages/shared/src/i18n/locales/en.json')), true)['free_agents.self.state.club_ambiguous'])
        ->toContain('More than one verified club on Contactfoot');
});

it('never shows a stale status: months counted down to the end, or a free agent status older than 6 months', function () {
    $club = Club::factory()->verified()->create(['name' => 'Home FC']);
    $staff = faStaff($club);
    $viewer = faStaff();
    $short = faPlayer('Short Contract', $club, 2);
    $free = faPlayer('Free Agent', $club, 0);
    foreach ([$short, $free] as $p) {
        faDecide($this, $staff, $p)->assertSessionHasNoErrors();
    }
    expect(collect(faProps($this, $viewer)['players'])->pluck('contract.state', 'name')->all())
        ->toBe(['Free Agent' => 'free_agent', 'Short Contract' => 'months']);

    $this->travel(1)->months();
    expect(collect(faProps($this, $viewer)['players'])->firstWhere('name', 'Short Contract')['contract']['months'])->toBe(1);
    // The contract has ended (it may have been renewed): never "free agent", off the list until updated.
    $this->travel(1)->months();
    expect(faNames(faProps($this, $viewer)))->toBe(['Free Agent'])
        ->and(faProps($this, $short->user)['me']['state'])->toBe('out_of_date')
        ->and(faNames(faProps($this, $staff), 'confirmations'))->toBe(['Free Agent']);
    // A free agent status is shown for 6 months after it was declared.
    $this->travel(4)->months();
    expect(faProps($this, $viewer)['players'])->toBe([])
        ->and(faProps($this, $free->user)['me']['state'])->toBe('out_of_date')
        ->and(faProps($this, $staff)['confirmations'])->toBe([]);
    // Declared again: the club confirms again.
    $this->actingAs($free->user)->put(route('value.settings'), ['contract_months' => 0])->assertSessionHasNoErrors();
    expect(faProps($this, $staff)['confirmations'][0]['state'])->toBe('pending');
    faDecide($this, $staff, $free)->assertSessionHasNoErrors();
    expect(faNames(faProps($this, $viewer)))->toBe(['Free Agent']);
});

it('shows players where their own status stands, and their card once listed', function () {
    $club = Club::factory()->verified()->create(['name' => 'Home FC']);
    $staff = faStaff($club);
    $state = fn (User $u) => faProps($this, $u)['me']['state'];

    expect($state(User::factory()->create(['role' => 'player'])))->toBe('no_profile')
        ->and($state(PlayerProfile::factory()->create(['date_of_birth' => null])->user))->toBe('no_birth_date')
        ->and($state(PlayerProfile::factory()->aged(16)->create()->user))->toBe('minor')
        ->and($state(PlayerProfile::factory()->aged(20)->create(['in_talent_search' => false])->user))->toBe('not_in_search')
        ->and($state(PlayerProfile::factory()->aged(20)->create()->user))->toBe('not_shared');

    $p = faPlayer('Me Myself', null, null);
    expect($state($p->user))->toBe('not_given');
    $this->actingAs($p->user)->put(route('value.settings'), ['contract_months' => 7])->assertSessionHasNoErrors();
    expect($state($p->user))->toBe('no_club');
    faSeason($p, 'Village FC');
    expect(faProps($this, $p->user)['me'])->toBe(['state' => 'club_not_found', 'free_agent' => false, 'declared_months' => 7,
        'club' => 'Village FC', 'declared_on' => today()->toDateString(), 'decided_on' => null, 'team_reason' => null]);
    faSeason($p, 'Home FC');
    $props = faProps($this, $p->user);
    expect($props['me'])->toMatchArray(['state' => 'pending', 'club' => 'Home FC'])->and($props['card'])->toBeNull();
    faDecide($this, $staff, $p, 'reject')->assertSessionHasNoErrors();
    expect(faProps($this, $p->user)['me'])->toMatchArray(['state' => 'rejected', 'decided_on' => today()->toDateString()]);
    faDecide($this, $staff, $p)->assertSessionHasNoErrors();
    $props = faProps($this, $p->user);
    expect($props['me'])->toMatchArray(['state' => 'confirmed', 'club' => 'Home FC', 'free_agent' => false])
        ->and($props['card'])->toMatchArray(['id' => $p->user_id, 'name' => 'Me Myself',
            'contract' => ['state' => 'months', 'months' => 7, 'club' => 'Home FC', 'confirmed_on' => today()->toDateString(), 'by_team' => false]])
        ->and($props)->not->toHaveKey('players')->not->toHaveKey('confirmations');

    // Suspended: the explanation only.
    $p->user->forceFill(['status' => 'suspended'])->save();
    expect(faProps($this, $p->user->fresh()))->toMatchArray(['mode' => 'other'])->not->toHaveKey('me');
});

it('has its own limiters with the translated message', function () {
    $staff = faStaff();
    for ($i = 0; $i < 60; $i++) {
        $this->actingAs($staff)->get(route('free_agents'))->assertOk();
    }
    $this->actingAs($staff)->get(route('free_agents'), ['X-Inertia' => 'true'])
        ->assertStatus(429)->assertSeeText('errors.too_many_requests', false);
    // A reload or a new tab (plain page load) gets the message in the account's language (B130).
    $staff->forceFill(['language' => 'ar'])->save();
    $ar = json_decode(file_get_contents(base_path('../packages/shared/src/i18n/locales/ar.json')), true);
    $this->actingAs($staff)->get(route('free_agents'))
        ->assertStatus(429)->assertSee('<html lang="ar" dir="rtl">', false)->assertSee($ar['errors.too_many_requests']);
    // Other pages are not affected.
    $this->actingAs($staff)->get(route('compare_players'))->assertOk();

    // Decisions: 30 a minute.
    $p = faPlayer('Someone', Club::recruitingFor($staff), 3);
    for ($i = 0; $i < 30; $i++) {
        faDecide($this, $staff, $p, $i % 2 ? 'reject' : 'confirm')->assertSessionHasNoErrors();
    }
    faDecide($this, $staff, $p)->assertStatus(429);
});

it('puts decisions in "copy my data" and erases them with the player or the club, keeping them without the staff member', function () {
    $club = Club::factory()->verified()->create(['name' => 'Home FC']);
    $staff = faStaff($club);
    $p = faPlayer('Exported Player', $club, 0);
    faDecide($this, $staff, $p)->assertSessionHasNoErrors();

    $this->actingAs($p->user)->getJson(route('account.export'))->assertOk()
        ->assertJsonPath('contract_confirmation.club', 'Home FC')
        ->assertJsonPath('contract_confirmation.status', 'confirmed')
        ->assertJsonPath('contract_confirmation.contract_months', 0)
        ->assertJsonPath('contract_confirmation.declared_on', today()->toDateString())
        ->assertJsonPath('contract_confirmation.contract_ends_on', null)
        ->assertJsonMissingPath('contract_confirmation.decided_by');
    $mine = $this->actingAs($staff)->getJson(route('account.export'))->assertOk()
        ->assertJsonPath('contract_decisions_made.0.club', 'Home FC')
        ->assertJsonPath('contract_decisions_made.0.status', 'confirmed');
    // No player data in the decisions (the staff member's own bells, such as "a status waits for you", are theirs: decisions.md 2026-12-29).
    expect(json_encode($mine->json('contract_decisions_made')))->not->toContain('Exported Player');

    // The staff member's account goes: the club's decision stays, without who took it.
    $this->actingAs($staff)->delete(route('profile.destroy'), ['password' => 'password'])->assertSessionHasNoErrors();
    expect(ContractConfirmation::sole()->decided_by)->toBeNull()
        ->and(faNames(faProps($this, faStaff())))->toBe(['Exported Player']);
    // The player's account goes: so does the decision.
    $this->actingAs($p->user)->delete(route('profile.destroy'), ['password' => 'password'])->assertSessionHasNoErrors();
    expect(ContractConfirmation::count())->toBe(0);
    // A club removed: its decisions go too.
    $q = faPlayer('Second Player', $club, 3);
    ContractConfirmation::decide($club, $q->user, ValueSetting::where('user_id', $q->user_id)->first(), ContractConfirmation::CONFIRMED, null);
    $club->delete();
    expect(ContractConfirmation::count())->toBe(0);
});

it('seeds the demo once: free agents confirmed by demo clubs and one status waiting for club@', function () {
    $this->seed(DemoSeeder::class);
    $this->seed(DemoSeeder::class);
    expect(AuditLog::where('action', DemoSeeder::FREE_AGENTS_SEEDED_ACTION)->count())->toBe(1);

    $club = User::firstWhere('email', 'club@example.com');
    $props = faProps($this, $club);
    expect(faNames($props))->toBe(['Grace Wanjiru', 'Tendai Moyo', 'Chinedu Okafor', 'Samuel Owusu', 'Lungile Dlamini',
        'Ousmane Camara', 'Awa Diallo', 'Karim Haddad'])
        ->and($props['counts'])->toBe(['free' => 2, 'soon' => 3, 'shortlist' => 1])
        ->and(faNames($props, 'confirmations'))->toBe(['Jean Mukendi'])
        ->and($props['confirmations'][0])->toMatchArray(['state' => 'pending', 'declared_months' => 24]);
    $grace = collect($props['players'])->firstWhere('name', 'Grace Wanjiru');
    expect($grace['contract'])->toMatchArray(['state' => 'free_agent', 'club' => 'FC Lysa Féminines'])
        ->and($grace['shortlisted'])->toBeTrue()
        ->and(collect($props['players'])->firstWhere('name', 'Karim Haddad')['contract'])->toMatchArray(['state' => 'months', 'months' => 30]);
    // Yaya (test@) names ASC Bouaké, which is not on Contactfoot: he is told why he is not listed.
    expect(faProps($this, User::firstWhere('email', 'test@example.com'))['me'])->toMatchArray(['state' => 'club_not_found', 'club' => 'ASC Bouaké']);

    // club@ confirms Jean Mukendi; a later seed keeps it.
    faDecide($this, $club, User::firstWhere('email', 'jean.mukendi@example.com')->playerProfile)->assertSessionHasNoErrors();
    $this->seed(DemoSeeder::class);
    expect(faProps($this, User::firstWhere('email', 'academy@example.com'))['players'])->toHaveCount(9);
});

it('matches club names written with letters that have no accent to take off, the same on every host (B141)', function () {
    // The club as written on Contactfoot, and the player's usual spelling of it in My career.
    $pairs = [['Bodø/Glimt', 'Bodo Glimt'], ['Rot-Weiß Essen', 'Rot-Weiss Essen'], ['Œil FC', 'Oeil FC'], ['Łódź KS', 'Lodz KS'],
        ['Kasımpaşa', 'Kasimpasa'], ['Þór Akureyri', 'Thor Akureyri'], ['Asante Kɔtɔkɔ', 'Asante Kotoko'], ['Ɗan Ƙasa FC', 'Dan Kasa FC'],
        ['Ɛtoile Ɓɩɣ Ɲɔ', 'Etoile Big No'], ['الأهلي', 'الاهلي'], ['ＦＣ Ｔｏｇｏ', 'FC Togo'], ["FC Rivie\u{0300}re-Nord", 'FC Riviere Nord'],
        ['Алёшки', 'Алешки'], ['ASC Bouaké', 'asc bouake']];
    foreach ($pairs as [$club, $typed]) {
        expect(ContractStatus::clubKey($typed))->toBe(ContractStatus::clubKey($club), $club);
    }
    // A letter without a plain spelling stays as typed (never dropped), and other names stay apart.
    expect(ContractStatus::clubKey('Bodø/Glimt'))->toBe('bodo glimt')
        ->and(ContractStatus::clubKey('Kaʃa FC'))->toBe('kaʃa fc')
        ->and(ContractStatus::clubKey('Twin FC'))->not->toBe(ContractStatus::clubKey('Twins FC'))
        ->and(ContractStatus::clubKey('Динамо Киев'))->not->toBe(ContractStatus::clubKey('Dinamo Kiev'));
    // The only step that depends on the host: intl's Normalizer, or the Symfony polyfill (installed with Laravel) on
    // hosts without intl. Both take the same accents off.
    foreach (array_merge(...$pairs) as $name) {
        expect(Symfony\Polyfill\Intl\Normalizer\Normalizer::normalize($name, Normalizer::FORM_KD))
            ->toBe(Normalizer::normalize($name, Normalizer::FORM_KD), $name);
    }

    // The tester's case: a player naming "Bodo Glimt" waits for Bodø/Glimt, which confirms; the player is listed.
    $club = Club::factory()->verified()->create(['name' => 'Bodø/Glimt']);
    $p = faPlayer('Norse Striker', null, 6);
    faSeason($p, 'Bodo Glimt');
    expect(faProps($this, $p->user)['me'])->toMatchArray(['state' => 'pending', 'club' => 'Bodø/Glimt']);
    faDecide($this, faStaff($club), $p)->assertSessionHasNoErrors();
    expect(faNames(faProps($this, faStaff())))->toBe(['Norse Striker']);
});

it('leaves control, annotation and tag characters out of the names and club names it sends (B143)', function () {
    $club = Club::factory()->verified()->create(['name' => "Harbour\u{001F}City\u{FFF9} FC\u{E0001}"]);
    $staff = faStaff($club);
    $p = faPlayer("Lungile \u{001C}דלמיני\u{0007} Dlamini", $club, 5);
    faDecide($this, $staff, $p)->assertSessionHasNoErrors();

    $viewer = faProps($this, faStaff());
    $mine = faProps($this, $staff);
    $own = faProps($this, $p->user);
    expect($viewer['players'][0]['name'])->toBe('Lungile דלמיני Dlamini')
        ->and($viewer['players'][0]['contract']['club'])->toBe('Harbour City FC')
        ->and($mine['clubName'])->toBe('Harbour City FC')
        ->and($mine['confirmations'][0]['name'])->toBe('Lungile דלמיני Dlamini')
        ->and($own['me']['club'])->toBe('Harbour City FC')
        ->and($own['card']['name'])->toBe('Lungile דלמיני Dlamini');
    $texts = implode('|', [$viewer['players'][0]['name'], $viewer['players'][0]['contract']['club'], $mine['clubName'],
        $mine['confirmations'][0]['name'], $own['me']['club'], $own['card']['name']]);
    expect(preg_match('/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{FFF9}-\x{FFFB}\x{E0000}-\x{E007F}]/u', $texts))->toBe(0);
});

it('counts the months left down to the stored end day, also at the end of a shorter month (B145)', function () {
    $this->travelTo(Carbon::parse('2026-01-31 10:00'));
    $club = Club::factory()->verified()->create(['name' => 'Home FC']);
    $staff = faStaff($club);
    $viewer = faStaff();
    $p = faPlayer('Month End', $club, 1);
    faDecide($this, $staff, $p)->assertSessionHasNoErrors();
    $settings = ValueSetting::where('user_id', $p->user_id)->first();
    expect(ContractConfirmation::sole()->contract_ends_on->toDateString())->toBe('2026-02-28')
        ->and($settings->contractEndsOn()->toDateString())->toBe('2026-02-28');

    $this->travelTo(Carbon::parse('2026-02-27 10:00'));
    expect(faProps($this, $viewer)['players'][0]['contract'])->toMatchArray(['state' => 'months', 'months' => 1]);
    // On the stored end day the contract has ended: "Out of date" and off the list (it said "1 month" until 1 March).
    $this->travelTo(Carbon::parse('2026-02-28 10:00'));
    expect($settings->monthsLeft())->toBe(0)
        ->and(ContractConfirmation::sole()->monthsLeft())->toBe(0)
        ->and(faProps($this, $viewer)['players'])->toBe([])
        ->and(faProps($this, $p->user)['me']['state'])->toBe('out_of_date');
    // A day of the month that every month has: unchanged (12 months from 23 December end on 23 December).
    $this->travelTo(Carbon::parse('2026-12-23 10:00'));
    $q = faPlayer('Mid Month', $club, 12);
    faDecide($this, $staff, $q)->assertSessionHasNoErrors();
    $this->travelTo(Carbon::parse('2027-12-22 10:00'));
    expect(faProps($this, $viewer)['players'][0]['contract'])->toMatchArray(['state' => 'months', 'months' => 1]);
    $this->travelTo(Carbon::parse('2027-12-23 10:00'));
    expect(faProps($this, $viewer)['players'])->toBe([]);
});

it('counts every player waiting for the club, beyond the rows it sends (B147)', function () {
    $club = Club::factory()->verified()->create(['name' => 'Big Club FC']);
    $staff = faStaff($club);
    $max = FreeAgentsController::MAX_CONFIRMATIONS;
    for ($i = 0; $i < $max + 2; $i++) {
        faPlayer("Waiting $i", $club, 6);
    }
    $props = faProps($this, $staff);
    expect($props['confirmations'])->toHaveCount($max)
        ->and($props['confirmationsWaiting'])->toBe($max + 2)
        ->and($props['confirmationsTotal'])->toBe($max + 2);
    // An answer brings the next waiting player into the list.
    faDecide($this, $staff, PlayerProfile::where('name', $props['confirmations'][0]['name'])->sole())->assertSessionHasNoErrors();
    $props = faProps($this, $staff);
    expect($props['confirmationsWaiting'])->toBe($max + 1)
        ->and($props['confirmationsTotal'])->toBe($max + 2)
        ->and(collect($props['confirmations'])->where('state', 'pending'))->toHaveCount($max);
    // Another club: nobody waiting for it.
    expect(faProps($this, faStaff()))->toMatchArray(['confirmationsWaiting' => 0, 'confirmationsTotal' => 0]);
});
