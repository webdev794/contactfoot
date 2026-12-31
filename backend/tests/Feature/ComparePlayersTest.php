<?php

use App\Models\AuditLog;
use App\Models\CareerEntry;
use App\Models\Club;
use App\Models\ClubShortlist;
use App\Models\ContractConfirmation;
use App\Models\Guardian;
use App\Models\Media;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Models\ValueSetting;
use App\Services\ContractStatus;
use App\Services\EstimatedValue;
use Database\Seeders\DemoSeeder;
use Inertia\Testing\AssertableInertia as Assert;

// Data › Compare players: verified clubs compare up to three players of their talent search (same rules as
// Network › For clubs, Q18); players see only their own column; everyone else an explanation. Real data only: no email,
// phone, date of birth, user ids or estimated value; the contract status only by the player's choice and once the
// player's current club confirmed it (Free agents), never for under-18s; no AI ratings (Q15).

function cpProps($test, ?User $user, array $query = []): array
{
    $out = null;
    ($user ? $test->actingAs($user) : $test)->get(route('compare_players', $query))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $p->component('compare-players/index');
            $out = $p->toArray()['props'];
        });

    return $out;
}

/** A member of a club (verified unless said otherwise). */
function cpStaff(bool $verified = true, string $role = 'club'): User
{
    $club = $verified ? Club::factory()->verified()->create() : Club::factory()->create();
    $staff = User::factory()->create(['role' => $role]);
    $club->members()->attach($staff->id, ['member_role' => 'owner']);

    return $staff->fresh();
}

function cpPlayer(string $name, int $age = 22, array $profile = []): PlayerProfile
{
    return PlayerProfile::factory()->aged($age)->create([
        'name' => $name, 'position' => 'striker', 'origin_country' => 'SN', 'residence_country' => 'SN', 'height_cm' => 180,
        'strong_foot' => 'left', 'sex' => 'male', ...$profile,
    ]);
}

/** The "My settings" props of My estimated value. */
function cpValueSettings($test, User $user): ?array
{
    $out = null;
    $test->actingAs($user)->get(route('value'))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $out = $p->toArray()['props']['settings'];
        });

    return $out;
}

/** The contract cell clubs get (ContractStatus::forClubs). */
function cpContract(string $state, ?int $months = null, ?string $club = null, ?string $on = null): array
{
    return ['state' => $state, 'months' => $months, 'club' => $club, 'confirmed_on' => $on, 'by_team' => false];
}

/** Names $club on the player's latest season (My career) and lets a member of it decide on what the player declared. */
function cpConfirm(PlayerProfile $player, Club $club, string $status = ContractConfirmation::CONFIRMED): void
{
    if (! CareerEntry::where('player_profile_id', $player->id)->where('club_name', $club->name)->exists()) {
        CareerEntry::factory()->create(['player_profile_id' => $player->id, 'year' => 2026, 'type' => 'season', 'season' => '2026/27',
            'club_name' => $club->name, 'matches' => 0]);
    }
    $staff = $club->members()->first();
    if ($staff === null) {
        $staff = User::factory()->create(['role' => 'club']);
        $club->members()->attach($staff->id, ['member_role' => 'owner']);
    }
    ContractConfirmation::decide($club, $player->user, ValueSetting::where('user_id', $player->user_id)->first(), $status, $staff);
}

function cpNames(array $props, string $list = 'players'): array
{
    return collect($props[$list])->pluck('name')->all();
}

it('is a built page in the Data menu that explains itself and sends no player data to anyone but verified clubs', function () {
    cpPlayer('Awa Diallo');
    $page = collect(json_decode(file_get_contents(base_path('routes/pages.json')), true))->firstWhere('id', 'compare_players');
    expect($page['built'])->toBeTrue();

    $suspended = cpStaff();
    $suspended->forceFill(['status' => 'suspended'])->save();
    $cases = [
        [null, 'guest'],
        [cpStaff(false), 'club_unverified'],
        [User::factory()->create(['role' => 'club']), 'club_unverified'],
        [cpStaff(false, 'academy'), 'club_unverified'],
        [$suspended, 'other'],
    ];
    foreach (['coach', 'agent', 'scout', 'photographer', 'sponsor', 'admin'] as $role) {
        $cases[] = [User::factory()->create(['role' => $role]), 'other'];
    }
    foreach ($cases as [$user, $mode]) {
        $props = cpProps($this, $user);
        expect($props['mode'])->toBe($mode)
            ->and($props)->not->toHaveKeys(['pool'])->not->toHaveKey('players')->not->toHaveKey('me')->not->toHaveKey('selected')
            ->and(json_encode($props))->not->toContain('Awa Diallo');
    }

    expect(cpProps($this, cpStaff())['mode'])->toBe('recruiter')
        ->and(cpProps($this, cpStaff(true, 'academy'))['mode'])->toBe('recruiter');
});

it('offers exactly the players of the talent search, shortlist first, under-18s only with a consented guardian (Q18)', function () {
    $staff = cpStaff();
    $club = Club::recruitingFor($staff);
    $adult = cpPlayer('Adult Player');
    $starred = cpPlayer('Zed Starred');
    cpPlayer('Hidden Player', 22, ['in_talent_search' => false]);
    PlayerProfile::factory()->create(['name' => 'No Birth Date', 'date_of_birth' => null]);
    $suspended = cpPlayer('Suspended Player');
    $suspended->user->forceFill(['status' => 'suspended'])->save();
    cpPlayer('Minor Alone', 16);
    $minor = cpPlayer('Minor Guarded', 16);
    Guardian::create(['guardian_user_id' => User::factory()->create()->id, 'minor_user_id' => $minor->user_id,
        'relationship' => 'parent', 'consent_at' => now()]);
    $pending = cpPlayer('Minor Pending', 16);
    Guardian::create(['guardian_user_id' => User::factory()->create()->id, 'minor_user_id' => $pending->user_id, 'relationship' => 'parent']);
    ClubShortlist::create(['club_id' => $club->id, 'player_user_id' => $starred->user_id, 'added_by' => $staff->id]);

    $props = cpProps($this, $staff);
    $pool = collect($props['pool']);
    expect($pool->pluck('name')->first())->toBe('Zed Starred')
        ->and($pool->first()['shortlisted'])->toBeTrue()
        ->and($pool->pluck('name')->sort()->values()->all())->toBe(['Adult Player', 'Minor Guarded', 'Zed Starred'])
        // Pickers carry the passport id only (never the user id, email or date of birth).
        ->and(array_keys($pool->first()))->toBe(['key', 'name', 'position', 'shortlisted'])
        ->and($pool->firstWhere('name', 'Adult Player')['key'])->toBe($adult->id)
        // Without a choice: the first players of the pool, shortlist first.
        ->and(cpNames($props))->toBe(['Zed Starred', ...array_values(array_diff($pool->pluck('name')->all(), ['Zed Starred']))])
        ->and($props['selected'])->toBe($pool->pluck('key')->all());

    // The minor is marked, and his contract is never shown.
    $minorColumn = collect($props['players'])->firstWhere('name', 'Minor Guarded');
    expect($minorColumn['minor'])->toBeTrue()->and($minorColumn['contract'])->toBe(cpContract('minor'));
});

it('keeps only picks from the talent search, each in its own picker, without repeats, at most three', function () {
    $staff = cpStaff();
    $a = cpPlayer('Alpha');
    $b = cpPlayer('Bravo');
    $c = cpPlayer('Charlie');
    $d = cpPlayer('Delta');
    $hidden = cpPlayer('Hidden', 22, ['in_talent_search' => false]);
    $minor = cpPlayer('Minor', 16);

    // One part per picker: a hidden player, an under-18 without a guardian, a repeat or junk leave that picker empty
    // (B128: nobody moves into another picker); only the first three parts are read.
    $props = cpProps($this, $staff, ['players' => "{$c->id},{$hidden->id},{$a->id},{$b->id}"]);
    expect(cpNames($props))->toBe(['Charlie', 'Alpha'])
        ->and($props['selected'])->toBe([$c->id, null, $a->id])
        ->and(json_encode($props))->not->toContain('"Hidden"');
    $props = cpProps($this, $staff, ['players' => "{$c->id},{$c->id},{$minor->id},{$d->id}"]);
    expect(cpNames($props))->toBe(['Charlie'])->and($props['selected'])->toBe([$c->id])
        ->and(json_encode($props['players']))->not->toContain('"Minor"');
    $props = cpProps($this, $staff, ['players' => "x,-3,{$b->id}"]);
    expect(cpNames($props))->toBe(['Bravo'])->and($props['selected'])->toBe([null, null, $b->id]);
    $props = cpProps($this, $staff, ['players' => ",{$d->id},"]);
    expect(cpNames($props))->toBe(['Delta'])->and($props['selected'])->toBe([null, $d->id]);
    $props = cpProps($this, $staff, ['players' => " {$a->id} ,+{$b->id},{$c->id}"]);
    expect(cpNames($props))->toBe(['Alpha', 'Bravo', 'Charlie'])->and($props['selected'])->toBe([$a->id, $b->id, $c->id]);

    // A user id instead of a passport id does not pick that player (ids are passport ids); nothing valid: no picks
    // (B127: picker 1 then shows "Choose a player").
    foreach ([(string) (PlayerProfile::max('id') + 50), '', ',,', "{$hidden->id}"] as $junk) {
        $props = cpProps($this, $staff, ['players' => $junk]);
        expect($props['players'])->toBe([])->and($props['selected'])->toBe([]);
    }

    // An array or junk parameter is ignored.
    expect(cpProps($this, $staff, ['players' => ['1', '2']])['players'])->toBe([]);
});

it('shows real data only: no email, phone, date of birth, user ids or estimated value', function () {
    // Make user ids and passport ids differ.
    User::factory()->count(5)->create();
    $staff = cpStaff();
    $p = cpPlayer('Real Data', 23, ['height_cm' => 183, 'sex' => 'female', 'strong_foot' => 'both']);
    $p->user->forceFill(['phone' => '+221770000000'])->save();
    ValueSetting::create(['user_id' => $p->user_id, 'league_level' => 'african_top_flight', 'playing_time_pct' => 80,
        'contract_months' => 10, 'contract_set_on' => today()]);

    $props = cpProps($this, $staff, ['players' => (string) $p->id]);
    $col = $props['players'][0];
    expect(array_keys($col))->toBe(['key', 'name', 'photo', 'position', 'age', 'minor', 'country', 'height_cm', 'strong_foot', 'sex',
        'contract', 'season', 'completeness', 'reliability', 'has_video'])
        ->and($col)->toMatchArray(['key' => $p->id, 'name' => 'Real Data', 'age' => 23, 'country' => 'SN', 'height_cm' => 183,
            'strong_foot' => 'both', 'sex' => 'female', 'minor' => false, 'has_video' => false, 'reliability' => 'none', 'season' => null])
        // Value settings are private unless the player chose to show the contract.
        ->and($col['contract'])->toBe(cpContract('not_shared'));

    $json = json_encode($props);
    expect($json)->not->toContain($p->user->email)
        ->not->toContain('+221770000000')
        ->not->toContain($p->date_of_birth->toDateString())
        ->not->toContain('african_top_flight')
        ->not->toContain('_eur')
        ->not->toContain('"user_id"')
        ->not->toContain('"estimate"')
        ->and($props)->not->toHaveKey('me');
});

it('leaves invisible and direction-control characters out of the names (B138)', function () {
    $staff = cpStaff();
    // A right-to-left override, and a pop-directional-isolate typed before it (it closed the picker's FSI … PDI early).
    $jean = cpPlayer("Jean \u{202E}idnekuM");
    $karim = cpPlayer("Karim \u{2069}\u{202E}dadaH");
    $mixed = cpPlayer("\u{200F}Awa\u{2066} \u{200B}\u{FEFF}Diallo\u{202C}  ");
    // A name made only of such characters: the account name is shown instead.
    $blank = cpPlayer("\u{202E}\u{2069}\u{200B}");
    $blank->user->forceFill(['name' => "Blank \u{202D}Account"])->save();

    $props = cpProps($this, $staff, ['players' => "{$jean->id},{$karim->id},{$mixed->id}"]);
    $pool = collect($props['pool'])->keyBy('key');
    expect($pool[$jean->id]['name'])->toBe('Jean idnekuM')
        ->and($pool[$karim->id]['name'])->toBe('Karim dadaH')
        ->and($pool[$mixed->id]['name'])->toBe('Awa Diallo')
        ->and($pool[$blank->id]['name'])->toBe('Blank Account')
        ->and(cpNames($props))->toBe(['Jean idnekuM', 'Karim dadaH', 'Awa Diallo']);
    // No bidi control, isolate, zero-width or BOM character anywhere in the names sent.
    $names = implode('', [...$pool->pluck('name')->all(), ...cpNames($props)]);
    expect(preg_match('/[\x{061C}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{FEFF}]/u', $names))->toBe(0);

    // B143: control characters too. U+001C–U+001F end a paragraph or a segment (U+001C ended the option's isolation, so
    // an Arabic picker turned the words around): they become a space; other C0 / C1 controls, interlinear annotation
    // characters and tag characters (boxes, or invisible) are left out.
    $lungile = cpPlayer("Lungile \u{001C}דלמיני Dlamini");
    $samuel = cpPlayer("Samuel\u{001D}Owusu\u{001E}\u{001F}Jr\u{0085}");
    $tendai = cpPlayer("Ten\u{0000}dai\u{0007}\u{001B}\u{007F}\u{009B} Moyo\u{FFF9}\u{FFFA}\u{FFFB}\u{E0001}\u{E0041}\u{E007F}");
    $tagged = cpPlayer("\u{E0001}\u{FFF9}\u{0001}");
    $tagged->user->forceFill(['name' => "Tagged\u{001E}Account"])->save();
    $props = cpProps($this, $staff, ['players' => "{$lungile->id},{$samuel->id},{$tendai->id}"]);
    $pool = collect($props['pool'])->keyBy('key');
    expect($pool[$lungile->id]['name'])->toBe('Lungile דלמיני Dlamini')
        ->and($pool[$samuel->id]['name'])->toBe('Samuel Owusu Jr')
        ->and($pool[$tendai->id]['name'])->toBe('Tendai Moyo')
        ->and($pool[$tagged->id]['name'])->toBe('Tagged Account')
        ->and(cpNames($props))->toBe(['Lungile דלמיני Dlamini', 'Samuel Owusu Jr', 'Tendai Moyo']);
    $names = implode('', [...$pool->pluck('name')->all(), ...cpNames($props)]);
    expect(preg_match('/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{FFF9}-\x{FFFB}\x{E0000}-\x{E007F}]/u', $names))->toBe(0);
});

it('shows the latest season, passport completeness, best check level and video', function () {
    $staff = cpStaff();
    $p = cpPlayer('Career Man');
    CareerEntry::factory()->create(['player_profile_id' => $p->id, 'year' => 2023, 'type' => 'season', 'season' => '2023/24', 'club_name' => 'Old FC', 'matches' => 30, 'goals' => 20, 'assists' => 1]);
    $latest = CareerEntry::factory()->create(['player_profile_id' => $p->id, 'year' => 2025, 'type' => 'season', 'season' => '2025/26', 'club_name' => 'New FC', 'matches' => 12, 'goals' => 4, 'assists' => 3]);
    CareerEntry::factory()->create(['player_profile_id' => $p->id, 'year' => 2026, 'type' => 'national_call_up', 'club_name' => 'Senegal U20', 'matches' => 2, 'goals' => 1, 'assists' => 0]);
    $latest->setVerificationLevel('trial_day');
    Media::create(['user_id' => $p->user_id, 'kind' => 'video', 'video_uid' => 'v1', 'title' => 'Clip', 'visibility' => 'verified_clubs']);
    $other = cpPlayer('No Career');

    $props = cpProps($this, $staff, ['players' => "{$p->id},{$other->id}"]);
    [$col, $empty] = $props['players'];
    expect($col['season'])->toMatchArray(['matches' => 12, 'goals' => 4, 'assists' => 3, 'year' => 2025, 'club' => 'New FC', 'level' => 'trial_day'])
        ->and($col['reliability'])->toBe('trial_day')
        ->and($col['has_video'])->toBeTrue()
        ->and($col['completeness'])->toBe($p->fresh()->completeness)
        // B135: no career entries at all is "none", never "declared".
        ->and($empty['season'])->toBeNull()->and($empty['has_video'])->toBeFalse()->and($empty['reliability'])->toBe('none');

    // One declared entry without matches: "declared", no season.
    CareerEntry::factory()->create(['player_profile_id' => $other->id, 'year' => 2024, 'type' => 'season', 'season' => '2024/25', 'club_name' => 'Bench FC', 'matches' => 0]);
    $empty = cpProps($this, $staff, ['players' => (string) $other->id])['players'][0];
    expect($empty['reliability'])->toBe('declared')->and($empty['season'])->toBeNull();
});

it('shows the latest season with matches even when goals and assists were left blank (B125)', function () {
    $staff = cpStaff();
    // A goalkeeper whose only season has matches but no goals / assists typed.
    $keeper = cpPlayer('Keeper', 24, ['position' => 'goalkeeper']);
    CareerEntry::factory()->create(['player_profile_id' => $keeper->id, 'year' => 2025, 'type' => 'season', 'season' => '2025/26', 'club_name' => 'Gloves FC', 'matches' => 25, 'goals' => null, 'assists' => null]);
    // A newer season with blank goals / assists after an older one with numbers: the newer one is the latest.
    $striker = cpPlayer('Striker');
    CareerEntry::factory()->create(['player_profile_id' => $striker->id, 'year' => 2025, 'type' => 'season', 'season' => '2025/26', 'club_name' => 'Old FC', 'matches' => 14, 'goals' => 9, 'assists' => 2]);
    CareerEntry::factory()->create(['player_profile_id' => $striker->id, 'year' => 2026, 'type' => 'season', 'season' => '2026', 'club_name' => 'New FC', 'matches' => 10, 'goals' => null, 'assists' => 3]);
    $other = cpPlayer('Other');
    CareerEntry::factory()->create(['player_profile_id' => $other->id, 'year' => 2025, 'type' => 'academy', 'season' => '2025/26', 'club_name' => 'Academy', 'matches' => 8, 'goals' => 1, 'assists' => 1]);

    $cols = collect(cpProps($this, $staff, ['players' => "{$keeper->id},{$striker->id},{$other->id}"])['players'])->keyBy('name');
    expect($cols['Keeper']['season'])->toMatchArray(['matches' => 25, 'goals' => null, 'assists' => null, 'year' => 2025, 'club' => 'Gloves FC'])
        ->and($cols['Striker']['season'])->toMatchArray(['matches' => 10, 'goals' => null, 'assists' => 3, 'year' => 2026, 'club' => 'New FC'])
        ->and($cols['Other']['season'])->toMatchArray(['matches' => 8, 'goals' => 1, 'assists' => 1]);

    // My estimated value keeps counting goals + assists from the latest entry that has them (its factor needs them).
    expect(EstimatedValue::stats($keeper->fresh()))->toBeNull()
        ->and(EstimatedValue::stats($striker->fresh()))->toMatchArray(['matches' => 10, 'goals' => 0, 'assists' => 3]);
    CareerEntry::where('player_profile_id', $striker->id)->where('year', 2026)->update(['assists' => null]);
    expect(EstimatedValue::stats($striker->fresh()))->toMatchArray(['matches' => 14, 'goals' => 9, 'assists' => 2]);
});

it('shows the contract status only when the player chose to and the current club confirmed it, never for an under-18 (B136)', function () {
    // B315: month counts below (subMonths) overflow at a month's end (31 Dec - 6 months = 1 Jul): run on the 15th.
    $this->travelTo(today()->setDay(15)->setTime(12, 0));
    $staff = cpStaff();
    $club = Club::factory()->verified()->create(['name' => 'Confirm FC']);
    $on = today()->toDateString();
    $shared = cpPlayer('Shared');
    $free = cpPlayer('Free');
    $notGiven = cpPlayer('Not Given');
    ValueSetting::create(['user_id' => $shared->user_id, 'contract_months' => 14, 'contract_set_on' => today()->subMonths(2), 'contract_visible_to_clubs' => true]);
    ValueSetting::create(['user_id' => $free->user_id, 'contract_months' => 0, 'contract_set_on' => today(), 'contract_visible_to_clubs' => true]);
    ValueSetting::create(['user_id' => $notGiven->user_id, 'league_level' => 'local_amateur', 'contract_visible_to_clubs' => true]);
    $cols = fn (PlayerProfile ...$players) => collect(cpProps($this, $staff, ['players' => implode(',', array_map(fn ($p) => $p->id, $players))])['players'])
        ->keyBy('name')->map(fn ($c) => $c['contract']);

    // Declared and shown, but no club confirmed it yet: "not confirmed" (never why), no months.
    expect($cols($shared, $free, $notGiven)->all())->toBe([
        'Shared' => cpContract('unconfirmed'), 'Free' => cpContract('unconfirmed'), 'Not Given' => cpContract('not_given'),
    ]);

    // Confirmed by the club named on the latest season: counted down from the day it was saved (14 two months ago →
    // 12), with the club's name and the day; a typed 0 is "free agent".
    cpConfirm($shared, $club);
    cpConfirm($free, $club);
    expect($cols($shared, $free)->all())->toBe([
        'Shared' => cpContract('months', 12, 'Confirm FC', $on), 'Free' => cpContract('free_agent', null, 'Confirm FC', $on),
    ]);
    // Rejected: "not confirmed" too.
    cpConfirm($shared, $club, ContractConfirmation::REJECTED);
    expect($cols($shared)['Shared'])->toBe(cpContract('unconfirmed'));

    // Months counted down to 0 are no "free agent" declaration (only a typed 0 is): "out of date" until updated, even
    // when confirmed; a free agent status is out of date 6 months after it was declared.
    $ran = cpPlayer('Ran Out');
    ValueSetting::create(['user_id' => $ran->user_id, 'contract_months' => 12, 'contract_set_on' => today()->subMonths(12), 'contract_visible_to_clubs' => true]);
    $last = cpPlayer('Last Month');
    ValueSetting::create(['user_id' => $last->user_id, 'contract_months' => 12, 'contract_set_on' => today()->subMonths(11), 'contract_visible_to_clubs' => true]);
    $oldFree = cpPlayer('Old Free');
    ValueSetting::create(['user_id' => $oldFree->user_id, 'contract_months' => 0, 'contract_set_on' => today()->subMonthsNoOverflow(6), 'contract_visible_to_clubs' => true]);
    foreach ([$ran, $last, $oldFree] as $p) {
        cpConfirm($p, $club);
    }
    expect($cols($ran, $last, $oldFree)->all())->toBe([
        'Ran Out' => cpContract('out_of_date'), 'Last Month' => cpContract('months', 1, 'Confirm FC', $on), 'Old Free' => cpContract('out_of_date'),
    ]);
    expect(cpProps($this, $ran->user)['myStatus']['contract'])->toBe('out_of_date')
        // My estimated value asks the player for the months left now (empty box with a note).
        ->and(cpValueSettings($this, $ran->user))->toMatchArray(['contract_months' => null, 'contract_ran_out' => true])
        ->and(cpValueSettings($this, $oldFree->user))->toMatchArray(['contract_months' => null, 'contract_ran_out' => true]);

    // Saving the months again is a new declaration: not confirmed until the club confirms it again.
    $this->actingAs($ran->user)->put(route('value.settings'), ['contract_months' => 24])->assertSessionHasNoErrors();
    expect($cols($ran)['Ran Out'])->toBe(cpContract('unconfirmed'))
        ->and(ContractConfirmation::where('player_user_id', $ran->user_id)->exists())->toBeFalse();
    cpConfirm($ran, $club);
    expect($cols($ran)['Ran Out'])->toBe(cpContract('months', 24, 'Confirm FC', $on));
    $this->actingAs($ran->user)->put(route('value.settings'), ['contract_months' => 0])->assertSessionHasNoErrors();
    cpConfirm($ran, $club);
    expect($cols($ran)['Ran Out'])->toBe(cpContract('free_agent', null, 'Confirm FC', $on));

    // An under-18 (with a consented guardian, so in the search) is never shown, even with the flag set and confirmed.
    $minor = cpPlayer('Minor', 16);
    Guardian::create(['guardian_user_id' => User::factory()->create()->id, 'minor_user_id' => $minor->user_id, 'relationship' => 'parent', 'consent_at' => now()]);
    ValueSetting::create(['user_id' => $minor->user_id, 'contract_months' => 20, 'contract_set_on' => today(), 'contract_visible_to_clubs' => true]);
    cpConfirm($minor, $club);
    expect($cols($minor)['Minor'])->toBe(cpContract('minor'));
});

it('lets adults (not under-18s) choose to show their contract on My estimated value', function () {
    $adult = cpPlayer('Adult')->user;
    $props = cpValueSettings($this, $adult);
    expect($props)->toMatchArray(['contract_visible_to_clubs' => false, 'contract_shareable' => true]);

    $this->actingAs($adult)->put(route('value.settings'), ['contract_visible_to_clubs' => true])->assertSessionHasNoErrors();
    expect($adult->valueSetting()->first()->contract_visible_to_clubs)->toBeTrue();
    $this->actingAs($adult)->put(route('value.settings'), ['contract_visible_to_clubs' => 'maybe'])->assertSessionHasErrors(['contract_visible_to_clubs' => 'value.errors.invalid_choice']);
    $this->actingAs($adult)->put(route('value.settings'), ['contract_visible_to_clubs' => false])->assertSessionHasNoErrors();
    expect($adult->valueSetting()->first()->contract_visible_to_clubs)->toBeFalse();

    foreach ([cpPlayer('Minor', 16)->user, PlayerProfile::factory()->create(['date_of_birth' => null])->user] as $player) {
        expect(cpValueSettings($this, $player)['contract_shareable'])->toBeFalse();
        $this->actingAs($player)->put(route('value.settings'), ['contract_visible_to_clubs' => true])
            ->assertSessionHasErrors(['contract_visible_to_clubs' => 'value.errors.share_minor']);
        expect(ValueSetting::where('user_id', $player->id)->value('contract_visible_to_clubs'))->not->toBeTrue();
    }
});

it('withdraws the contract choice when the date of birth is corrected to an under-18 one (B137)', function () {
    $player = cpPlayer('Was Adult', 20);
    ValueSetting::create(['user_id' => $player->user_id, 'contract_months' => 10, 'contract_set_on' => today(), 'contract_visible_to_clubs' => true]);
    $passport = fn (string $dob) => ['name' => 'Was Adult', 'date_of_birth' => $dob, 'position' => 'striker'];
    $shared = fn (PlayerProfile $p) => (bool) ValueSetting::where('user_id', $p->user_id)->value('contract_visible_to_clubs');

    // Another adult date keeps it.
    $this->actingAs($player->user)->put(route('passport.update'), $passport(today()->subYears(25)->toDateString()))->assertSessionHasNoErrors();
    expect($shared($player))->toBeTrue();

    // The real (under-18) date: the choice goes, so it does not come back on its own at 18; the months stay private.
    $this->actingAs($player->user)->put(route('passport.update'), $passport(today()->subYears(17)->toDateString()))->assertSessionHasNoErrors();
    $settings = ValueSetting::where('user_id', $player->user_id)->first();
    expect($settings->contract_visible_to_clubs)->toBeFalse()->and($settings->contract_months)->toBe(10)
        ->and(cpValueSettings($this, $player->user))->toMatchArray(['contract_visible_to_clubs' => false, 'contract_shareable' => false]);
    $this->travel(1)->years();
    expect(ContractStatus::forClubs(ContractStatus::of($player->fresh())))->toBe(cpContract('not_shared'))
        ->and(cpValueSettings($this, $player->user))->toMatchArray(['contract_visible_to_clubs' => false, 'contract_shareable' => true]);

    // Any save of a passport without a date of birth or under 18 does the same (model rule, not only My passport);
    // saving an adult passport again changes nothing.
    $adult = cpPlayer('Other Adult', 30);
    $noDate = cpPlayer('No Date', 30);
    foreach ([$adult, $noDate] as $p) {
        ValueSetting::create(['user_id' => $p->user_id, 'contract_months' => 6, 'contract_set_on' => today(), 'contract_visible_to_clubs' => true]);
    }
    $adult->update(['height_cm' => 181]);
    $noDate->update(['date_of_birth' => null]);
    expect($shared($adult))->toBeTrue()->and($shared($noDate))->toBeFalse();
});

it('gives a player only their own column, never other players', function () {
    $other = cpPlayer('Someone Else');
    $me = cpPlayer('Me Myself');
    ValueSetting::create(['user_id' => $me->user_id, 'contract_months' => 9, 'contract_set_on' => today(), 'league_level' => 'african_top_flight']);

    $props = cpProps($this, $me->user, ['players' => (string) $other->id]);
    expect($props['mode'])->toBe('self')
        ->and($props)->not->toHaveKey('pool')->not->toHaveKey('players')
        ->and($props['me']['name'])->toBe('Me Myself')
        ->and($props['myStatus'])->toBe(['hasProfile' => true, 'listed' => true, 'contract' => 'not_shared'])
        ->and($props['me']['contract'])->toBe(cpContract('not_shared'))
        ->and(json_encode($props))->not->toContain('Someone Else')->not->toContain('"estimate"')->not->toContain('african_top_flight');

    // Shared: the column shows what clubs see (not confirmed until the player's club confirms it).
    ValueSetting::where('user_id', $me->user_id)->update(['contract_visible_to_clubs' => true]);
    $props = cpProps($this, $me->user);
    expect($props['myStatus']['contract'])->toBe('unconfirmed')->and($props['me']['contract'])->toBe(cpContract('unconfirmed'));
    cpConfirm($me, Club::factory()->verified()->create(['name' => 'My Club']));
    $props = cpProps($this, $me->user);
    expect($props['myStatus']['contract'])->toBe('months')
        ->and($props['me']['contract'])->toBe(cpContract('months', 9, 'My Club', today()->toDateString()));

    // Hidden from the search: told so (clubs can't compare them).
    $me->update(['in_talent_search' => false]);
    expect(cpProps($this, $me->user)['myStatus']['listed'])->toBeFalse();

    // A player without a passport, and an under-18 (contract never shown).
    $bare = User::factory()->create(['role' => 'player']);
    expect(cpProps($this, $bare))->toMatchArray(['mode' => 'self', 'me' => null])
        ->and(cpProps($this, $bare)['myStatus'])->toBe(['hasProfile' => false, 'listed' => false, 'contract' => 'minor']);
    $minor = cpPlayer('Young', 16);
    expect(cpProps($this, $minor->user)['myStatus'])->toMatchArray(['listed' => false, 'contract' => 'minor']);

    // A suspended player gets the explanation only.
    $me->user->forceFill(['status' => 'suspended'])->save();
    expect(cpProps($this, $me->user->fresh()))->toMatchArray(['mode' => 'other'])->not->toHaveKey('me');
});

it('stops when the club loses its verification (Q11)', function () {
    $staff = cpStaff();
    cpPlayer('Someone');
    expect(cpProps($this, $staff)['mode'])->toBe('recruiter');
    Club::recruitingFor($staff)->forceFill(['verification_status' => 'pending'])->save();
    $props = cpProps($this, $staff);
    expect($props['mode'])->toBe('club_unverified')->and($props)->not->toHaveKey('players');
});

it('has its own limiter with the translated message', function () {
    $staff = cpStaff();
    for ($i = 0; $i < 60; $i++) {
        $this->actingAs($staff)->get(route('compare_players'))->assertOk();
    }
    $this->actingAs($staff)->get(route('compare_players'), ['X-Inertia' => 'true'])
        ->assertStatus(429)->assertSeeText('errors.too_many_requests', false);
    // B130: a reload or a new tab (plain page load) gets the message in the account's language, with a way back.
    $staff->forceFill(['language' => 'ar'])->save();
    $ar = json_decode(file_get_contents(base_path('../packages/shared/src/i18n/locales/ar.json')), true);
    $this->actingAs($staff)->get(route('compare_players'))
        ->assertStatus(429)->assertHeader('Retry-After')
        ->assertSee('<html lang="ar" dir="rtl">', false)
        ->assertSee($ar['errors.too_many_requests'])->assertSee($ar['coming_soon.back'])
        ->assertDontSee('Too Many Requests');
    // Other pages are not affected.
    $this->actingAs($staff)->get(route('clubs'))->assertOk();
});

it('seeds the demo once: contracts shown by choice (confirmed by clubs on Free agents) and seasons for club@\'s comparison', function () {
    $this->seed(DemoSeeder::class);
    $this->seed(DemoSeeder::class);
    expect(AuditLog::where('action', DemoSeeder::COMPARE_SEEDED_ACTION)->count())->toBe(1);

    $club = User::firstWhere('email', 'club@example.com');
    $props = cpProps($this, $club);
    $pool = collect($props['pool']);
    $key = fn (string $name) => $pool->firstWhere('name', $name)['key'];
    // Shortlist (Aïcha Koné, Grace Wanjiru from the Free agents demo, Yaya Kouamé) first, as the default comparison.
    expect($pool->take(3)->pluck('name')->all())->toBe(['Aïcha Koné', 'Grace Wanjiru', 'Yaya Kouamé'])
        ->and($pool->take(3)->pluck('shortlisted')->all())->toBe([true, true, true])
        ->and(cpNames($props))->toBe(['Aïcha Koné', 'Grace Wanjiru', 'Yaya Kouamé']);

    // Yaya, Aïcha and Youssef name clubs that are not on Contactfoot: shown by choice, never confirmed.
    $cols = collect(cpProps($this, $club, ['players' => implode(',', [$key('Yaya Kouamé'), $key('Aïcha Koné'), $key('Youssef El Idrissi')])])['players'])->keyBy('name');
    expect($cols['Yaya Kouamé']['contract'])->toBe(cpContract('unconfirmed'))
        ->and($cols['Yaya Kouamé']['season'])->toMatchArray(['matches' => 14, 'goals' => 5, 'assists' => 4])
        ->and($cols['Yaya Kouamé']['reliability'])->toBe('trial_day') // part 3c: no club can confirm ASC Bouaké
        ->and($cols['Aïcha Koné']['contract'])->toBe(cpContract('unconfirmed'))
        ->and($cols['Aïcha Koné']['season'])->toMatchArray(['matches' => 16, 'goals' => 11, 'assists' => 4])
        ->and($cols['Youssef El Idrissi']['contract'])->toBe(cpContract('unconfirmed'))
        ->and($cols['Youssef El Idrissi']['reliability'])->toBe('trial_day');
    // Grace Wanjiru: free agent, confirmed by FC Lysa Féminines.
    $grace = collect(cpProps($this, $club, ['players' => (string) $key('Grace Wanjiru')])['players'])->first();
    expect($grace['contract'])->toMatchArray(['state' => 'free_agent', 'months' => null, 'club' => 'FC Lysa Féminines']);

    // A player who hides the contract again keeps it hidden after the next seed.
    $yaya = User::firstWhere('email', 'test@example.com');
    $yaya->valueSetting->update(['contract_visible_to_clubs' => false]);
    $entries = CareerEntry::count();
    $this->seed(DemoSeeder::class);
    expect($yaya->valueSetting->fresh()->contract_visible_to_clubs)->toBeFalse()->and(CareerEntry::count())->toBe($entries);
});
