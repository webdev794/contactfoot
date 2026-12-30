<?php

use App\Models\CareerEntry;
use App\Models\Club;
use App\Models\ContractConfirmation;
use App\Models\Guardian;
use App\Models\Media;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Models\ValueSetting;
use App\Services\ProfilePhoto;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

// Profile photos where clubs see players (decisions.md 2026-12-30): Network › For clubs cards, Data › Compare players
// columns and Free agents cards carry ProfilePhoto::urlFor($player, $viewer): the viewer's short-lived link, or null
// (initials). urlFor is the only gate; never a public address.

function pfcProps($test, ?User $user, string $route, array $query = []): array
{
    $out = null;
    if ($user === null) {
        auth()->forgetGuards();
    }
    ($user ? $test->actingAs($user) : $test)->get(route($route, $query))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $out = $p->toArray()['props'];
        });

    return $out;
}

function pfcStaff(bool $verified = true): User
{
    $club = $verified ? Club::factory()->verified()->create() : Club::factory()->create();
    $staff = User::factory()->create(['role' => 'club']);
    $club->members()->attach($staff->id, ['member_role' => 'owner']);

    return $staff->fresh();
}

function pfcPlayer(string $name, int $age = 22): PlayerProfile
{
    return PlayerProfile::factory()->aged($age)->create([
        'name' => $name, 'position' => 'striker', 'origin_country' => 'SN', 'residence_country' => 'SN', 'sex' => 'male',
    ]);
}

/** A stored profile photo (a small JPEG on the private disk), as ProfilePhoto saves it. */
function pfcPhoto(PlayerProfile $p, string $visibility = 'verified_clubs'): Media
{
    $image = imagecreatetruecolor(240, 240);
    ob_start();
    imagejpeg($image);
    $path = "photos/{$p->user_id}/".Str::random(20).'.jpg';
    Storage::disk('local')->put($path, (string) ob_get_clean());

    return Media::create(['user_id' => $p->user_id, 'kind' => 'photo', 'category' => 'portrait', 'file_path' => $path, 'visibility' => $visibility]);
}

/** A player listed on Free agents: declared months shown to clubs, confirmed by $club (their latest season's club). */
function pfcFreeAgent(PlayerProfile $p, Club $club): void
{
    ValueSetting::create(['user_id' => $p->user_id, 'contract_months' => 0, 'contract_set_on' => today(), 'contract_visible_to_clubs' => true]);
    CareerEntry::factory()->create(['player_profile_id' => $p->id, 'year' => 2026, 'type' => 'season', 'season' => '2026/27',
        'club_name' => $club->name, 'matches' => 10]);
    ContractConfirmation::decide($club, $p->user, ValueSetting::where('user_id', $p->user_id)->first(), ContractConfirmation::CONFIRMED, $club->members()->first());
}

/** The photo link a page gave $name, by the list's name field. */
function pfcPhotoOf(array $list, string $name): ?string
{
    return collect($list)->firstWhere('name', $name)['photo'] ?? null;
}

it('shows the photo on the For clubs cards to verified clubs through their own short-lived link, initials otherwise', function () {
    $staff = pfcStaff();
    $awa = pfcPlayer('Awa Diallo');
    $photo = pfcPhoto($awa);
    pfcPlayer('Grace Wanjiru'); // no photo

    $players = pfcProps($this, $staff, 'clubs')['search']['players'];
    $url = pfcPhotoOf($players, 'Awa Diallo');
    expect($url)->toStartWith(route('media.photo', ['media' => $photo->id]).'?expires=')->toEndWith('&size=small')->not->toContain($photo->file_path)
        ->and(pfcPhotoOf($players, 'Grace Wanjiru'))->toBeNull()
        ->and(collect($players)->firstWhere('name', 'Grace Wanjiru'))->toHaveKey('photo');
    $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');

    // The link is bound to the club member: another account (even another verified club's) or a guest gets 403.
    $this->actingAs(pfcStaff())->get($url)->assertForbidden();
    auth()->forgetGuards();
    $this->get($url)->assertForbidden();
});

it('gives no photo to anyone who is not a verified club on For clubs, Compare players and Free agents', function () {
    $club = Club::factory()->verified()->create(['name' => 'FC Lysa']);
    $club->members()->attach(User::factory()->create(['role' => 'club'])->id, ['member_role' => 'owner']);
    $awa = pfcPlayer('Awa Diallo');
    $photo = pfcPhoto($awa, 'public');
    pfcFreeAgent($awa, $club);

    $suspended = pfcStaff();
    $suspended->update(['status' => 'suspended']);
    $viewers = [null, pfcStaff(false), pfcPlayer('Other Player')->user, User::factory()->create(['role' => 'agent']), $suspended->fresh()];
    foreach ($viewers as $viewer) {
        foreach (['clubs', 'compare_players', 'free_agents'] as $route) {
            $props = json_encode(pfcProps($this, $viewer, $route));
            expect($props)->not->toContain('Awa Diallo')->not->toContain('/media/'.$photo->id.'/photo')
                ->not->toContain($photo->file_path);
        }
    }
});

it('shows the photo in the Compare players columns, and the player\'s own column shows their own', function () {
    $staff = pfcStaff();
    $awa = pfcPlayer('Awa Diallo');
    $photo = pfcPhoto($awa);
    $grace = pfcPlayer('Grace Wanjiru');

    $players = pfcProps($this, $staff, 'compare_players', ['players' => $awa->id.','.$grace->id])['players'];
    $url = pfcPhotoOf($players, 'Awa Diallo');
    expect($url)->toStartWith(route('media.photo', ['media' => $photo->id]).'?expires=')->toEndWith('&size=small')
        ->and(pfcPhotoOf($players, 'Grace Wanjiru'))->toBeNull();
    $this->actingAs($staff)->get($url)->assertOk();
    // Only the passport ids are picked; the pool (pickers) carries no photo.
    expect(collect(pfcProps($this, $staff, 'compare_players')['pool'])->first())->not->toHaveKey('photo');

    // "What clubs see when they compare you": the player's own photo, through the player's own link.
    $me = pfcProps($this, $awa->user, 'compare_players')['me'];
    expect($me['photo'])->toStartWith(route('media.photo', ['media' => $photo->id]).'?expires=');
    $this->actingAs($awa->user)->get($me['photo'])->assertOk();
    expect(pfcProps($this, $grace->user, 'compare_players')['me']['photo'])->toBeNull();
});

it('shows the photo on the Free agents cards to verified clubs and on the player\'s own card', function () {
    $club = Club::factory()->verified()->create(['name' => 'FC Lysa']);
    $club->members()->attach(User::factory()->create(['role' => 'club'])->id, ['member_role' => 'owner']);
    $awa = pfcPlayer('Awa Diallo');
    $photo = pfcPhoto($awa);
    pfcFreeAgent($awa, $club);
    $tendai = pfcPlayer('Tendai Moyo');
    pfcFreeAgent($tendai, $club);

    $staff = pfcStaff();
    $players = pfcProps($this, $staff, 'free_agents')['players'];
    $url = pfcPhotoOf($players, 'Awa Diallo');
    expect($url)->toStartWith(route('media.photo', ['media' => $photo->id]).'?expires=')->toEndWith('&size=small')
        ->and(pfcPhotoOf($players, 'Tendai Moyo'))->toBeNull();
    $this->actingAs($staff)->get($url)->assertOk();
    $this->actingAs($tendai->user)->get($url)->assertForbidden();

    $card = pfcProps($this, $awa->user, 'free_agents')['card'];
    expect($card['photo'])->toStartWith(route('media.photo', ['media' => $photo->id]).'?expires=');
});

it('treats minors exactly as ProfilePhoto::urlFor does: verified clubs see a consented minor\'s photo in the talent search', function () {
    $staff = pfcStaff();
    $minor = pfcPlayer('Junior Kone', 16);
    Guardian::create(['guardian_user_id' => User::factory()->create(['role' => 'player'])->id, 'minor_user_id' => $minor->user_id,
        'relationship' => 'parent', 'consent_at' => now()]);
    $photo = pfcPhoto($minor, 'public');
    expect($photo->fresh()->visibility)->toBe('verified_clubs'); // a minor's photo is never public

    $expected = ProfilePhoto::urlFor($minor->user_id, $staff);
    expect($expected)->not->toBeNull();
    $card = collect(pfcProps($this, $staff, 'clubs')['search']['players'])->firstWhere('name', 'Junior Kone');
    expect($card['minor'])->toBeTrue()->and($card['photo'])->toBe(ProfilePhoto::urlFor($minor->user_id, $staff, ProfilePhoto::SMALL));
    $column = collect(pfcProps($this, $staff, 'compare_players', ['players' => (string) $minor->id])['players'])->firstWhere('name', 'Junior Kone');
    expect($column['photo'])->toBe(ProfilePhoto::urlFor($minor->user_id, $staff, ProfilePhoto::SMALL));
    $this->actingAs($staff)->get($card['photo'])->assertOk();

    // Never on Free agents (adults only).
    pfcFreeAgent($minor, Club::factory()->verified()->create(['name' => 'Kribi FC']));
    expect(json_encode(pfcProps($this, $staff, 'free_agents')))->not->toContain('Junior Kone');
});

it('falls back to the initials when the photo row has no file', function () {
    $staff = pfcStaff();
    $awa = pfcPlayer('Awa Diallo');
    Media::create(['user_id' => $awa->user_id, 'kind' => 'photo', 'category' => 'portrait', 'file_path' => null]);

    expect(pfcPhotoOf(pfcProps($this, $staff, 'clubs')['search']['players'], 'Awa Diallo'))->toBeNull();
});

/** Queries run by a request. */
function pfcQueries(callable $request): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $request();
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

it('loads the photos of For clubs, Compare players and Free agents in a fixed number of queries (ProfilePhoto::urlsFor)', function () {
    $staff = pfcStaff();
    $lysa = Club::factory()->verified()->create(['name' => 'FC Lysa']);
    $lysa->members()->attach(User::factory()->create(['role' => 'club'])->id, ['member_role' => 'owner']);
    $first = pfcPlayer('Awa Diallo');
    pfcPhoto($first);
    pfcFreeAgent($first, $lysa);
    $others = collect(['Grace Wanjiru', 'Tendai Moyo', 'Samuel Owusu', 'Chinedu Okafor'])->map(function (string $name) use ($lysa) {
        $p = pfcPlayer($name);
        pfcFreeAgent($p, $lysa);

        return $p;
    });
    $picks = $first->id.','.$others[0]->id.','.$others[1]->id;
    $pages = [
        'clubs' => fn () => pfcProps($this, $staff, 'clubs')['search']['players'],
        'compare_players' => fn () => pfcProps($this, $staff, 'compare_players', ['players' => $picks])['players'],
        'free_agents' => fn () => pfcProps($this, $staff, 'free_agents')['players'],
    ];
    $before = collect($pages)->map(fn ($load) => pfcQueries($load));

    // Every other player gets a photo: the same number of queries, and each list shows every photo urlFor allows.
    $others->each(fn (PlayerProfile $p, int $i) => pfcPhoto($p, $i % 2 ? 'public' : 'verified_clubs'));
    foreach ($pages as $route => $load) {
        expect(pfcQueries($load))->toBe($before[$route], $route);
        $list = $load();
        expect(collect($list)->pluck('photo')->filter()->count())->toBe(count($list), $route);
        foreach ($list as $item) {
            $owner = PlayerProfile::where('name', $item['name'])->value('user_id');
            expect($item['photo'])->toBe(ProfilePhoto::urlFor($owner, $staff, ProfilePhoto::SMALL), $route.' '.$item['name']);
        }
    }
});
