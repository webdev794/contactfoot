<?php

use App\Models\Application;
use App\Models\Club;
use App\Models\CoachProfile;
use App\Models\Guardian;
use App\Models\Media;
use App\Models\Offer;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Services\ProfilePhoto;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

// Profile photos where clubs see players and coaches, part 1 (decisions.md 2026-12-30 "Profile photos on My posted offers
// and Coaches"): ProfilePhoto::urlFor() is the only gate; lists use its batch form ProfilePhoto::urlsFor().

beforeEach(fn () => Storage::fake('local'));

/** A photo of the member (row + a small file on the fake private disk). */
function pplPhoto(User $user, string $visibility = 'verified_clubs'): Media
{
    $media = new Media(['kind' => 'photo', 'category' => 'portrait', 'visibility' => $visibility]);
    $media->file_path = 'photos/'.$user->id.'/'.Str::random(40).'.jpg';
    $media->user_id = $user->id;
    $media->save();
    $img = imagecreatetruecolor(200, 200);
    ob_start();
    imagejpeg($img);
    Storage::disk('local')->put($media->file_path, (string) ob_get_clean());

    return $media;
}

function pplStaff(bool $verified = true): User
{
    $staff = User::factory()->club()->create();
    ($verified ? Club::factory()->verified() : Club::factory())->create()->members()->attach($staff->id, ['member_role' => 'owner']);

    return $staff->fresh();
}

function pplCoach(int $age = 35): CoachProfile
{
    return CoachProfile::factory()->create(['listed' => true, 'date_of_birth' => now()->subYears($age)->subDays(10)->toDateString()]);
}

/** Queries run by a request. */
function pplQueries(callable $request): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $request();
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

it('gives the same links in a batch as urlFor gives one by one, for every kind of viewer and owner', function () {
    $publicAdult = PlayerProfile::factory()->aged(25)->create()->user;
    pplPhoto($publicAdult, 'public');
    $clubsOnly = PlayerProfile::factory()->aged(22)->create()->user;
    pplPhoto($clubsOnly);
    $minor = PlayerProfile::factory()->minor(16)->create()->user;
    pplPhoto($minor, 'public'); // Media::saving keeps a minor's photo for verified clubs
    $guardian = User::factory()->create(['role' => 'player']);
    Guardian::factory()->create(['guardian_user_id' => $guardian->id, 'minor_user_id' => $minor->id]);
    $coach = pplCoach()->user;
    pplPhoto($coach, 'public');
    $twoRows = PlayerProfile::factory()->aged(30)->create()->user; // a stray older row: the latest one counts
    pplPhoto($twoRows, 'public');
    $latest = pplPhoto($twoRows);
    $noPhoto = PlayerProfile::factory()->aged(28)->create()->user;
    $owners = [$publicAdult, $clubsOnly, $minor, $coach, $twoRows, $noPhoto];

    $viewers = [
        'guest' => null,
        'verified club' => pplStaff(),
        'unverified club' => pplStaff(false),
        'other player' => PlayerProfile::factory()->aged(30)->create()->user,
        'guardian' => $guardian,
        'admin' => User::factory()->admin()->create(),
        'suspended admin' => User::factory()->admin()->create(['status' => 'suspended']),
        'owner' => $clubsOnly,
    ];
    foreach ($viewers as $name => $viewer) {
        $batch = ProfilePhoto::urlsFor($owners, $viewer);
        expect(array_keys($batch))->toBe(array_map(fn (User $u) => $u->id, $owners), $name);
        foreach ($owners as $owner) {
            expect($batch[$owner->id])->toBe(ProfilePhoto::urlFor($owner, $viewer), "$name / owner {$owner->id}");
        }
    }
    // Spot checks of the rules themselves.
    expect(ProfilePhoto::urlsFor([$publicAdult->id, $clubsOnly->id, $minor->id], null))->toBe([$publicAdult->id => ProfilePhoto::urlFor($publicAdult, null), $clubsOnly->id => null, $minor->id => null])
        ->and(ProfilePhoto::urlsFor([$minor], $guardian)[$minor->id])->not->toBeNull()
        ->and(ProfilePhoto::urlsFor([$minor], $viewers['other player'])[$minor->id])->toBeNull()
        ->and(ProfilePhoto::urlsFor([$twoRows], $viewers['verified club'])[$twoRows->id])->toContain('/media/'.$latest->id.'/photo')
        ->and(ProfilePhoto::urlsFor([$twoRows], null)[$twoRows->id])->toBeNull() // the latest is not public
        ->and(ProfilePhoto::urlsFor([], null))->toBe([]);
});

it('shows each applicant\'s photo on "My posted offers" to the club, in a fixed number of queries', function () {
    $staff = pplStaff();
    $club = $staff->clubs()->first();
    $offer = Offer::factory()->create(['club_id' => $club->id, 'position' => 'striker', 'age_min' => 16, 'age_max' => 30]);
    $offer->publish();
    $withPhoto = PlayerProfile::factory()->aged(21)->create(['position' => 'striker'])->user;
    $photo = pplPhoto($withPhoto);
    $without = PlayerProfile::factory()->aged(22)->create(['position' => 'striker'])->user;
    Application::submit($withPhoto, $offer->fresh());
    Application::submit($without, $offer->fresh());

    $rows = function () use ($staff, $offer) {
        $out = null;
        $this->actingAs($staff)->get(route('club_offers', ['offer' => $offer->id]))->assertOk()
            ->assertInertia(function (Assert $p) use (&$out) {
                $out = collect($p->toArray()['props']['applicants']['rows'])->mapWithKeys(fn ($r) => [$r['applicant']['name'] => $r['applicant']['photo']]);
            });

        return $out;
    };
    $shown = $rows();
    $name = PlayerProfile::where('user_id', $withPhoto->id)->value('name');
    expect($shown[$name])->toBe(ProfilePhoto::urlFor($withPhoto, $staff, ProfilePhoto::SMALL))->toContain('/media/'.$photo->id.'/photo')
        ->and($shown[PlayerProfile::where('user_id', $without->id)->value('name')])->toBeNull();
    // The link works for this club member only.
    $this->actingAs($staff)->get($shown[$name])->assertOk();

    // Photos cost no query per applicant: five more applicants, then the same five with photos.
    $added = collect(range(1, 5))->map(function (int $i) use ($offer) {
        $u = PlayerProfile::factory()->aged(20 + $i)->create(['position' => 'striker'])->user;
        Application::submit($u, $offer->fresh());

        return $u;
    });
    $withoutPhotos = pplQueries(fn () => $rows());
    $added->each(fn (User $u, int $i) => pplPhoto($u, $i % 2 ? 'public' : 'verified_clubs'));
    expect(pplQueries(fn () => $rows()))->toBe($withoutPhotos)
        ->and($rows()->filter()->count())->toBe(6);
});

it('shows the coaches\' photos on Network › Coaches as urlFor says: guests only public ones of adults', function () {
    $public = pplCoach();
    $publicPhoto = pplPhoto($public->user, 'public');
    $clubsOnly = pplCoach();
    pplPhoto($clubsOnly->user);
    $none = pplCoach();

    $cards = function (?User $viewer) {
        $out = null;
        ($viewer ? $this->actingAs($viewer) : $this)->get(route('coaches'))->assertOk()
            ->assertInertia(function (Assert $p) use (&$out) {
                $out = collect($p->toArray()['props']['coaches'])->pluck('photo', 'id');
            });

        return $out;
    };
    $guest = $cards(null);
    expect($guest[$public->user_id])->toBe(ProfilePhoto::urlFor($public->user_id, null, ProfilePhoto::SMALL))->toContain('/media/'.$publicPhoto->id.'/photo')
        ->and($guest[$clubsOnly->user_id])->toBeNull()
        ->and($guest[$none->user_id])->toBeNull();
    $this->get($guest[$public->user_id])->assertOk(); // a guest's link opens for guests

    $staff = pplStaff();
    $club = $cards($staff);
    expect($club[$public->user_id])->not->toBeNull()
        ->and($club[$clubsOnly->user_id])->toBe(ProfilePhoto::urlFor($clubsOnly->user_id, $staff, ProfilePhoto::SMALL))->not->toBeNull()
        ->and($club[$none->user_id])->toBeNull();
    $player = PlayerProfile::factory()->aged(25)->create()->user;
    expect($cards($player)[$clubsOnly->user_id])->toBeNull();

    // A "public" photo of a coach whose age is unknown is not public (Media::isPublic): guests get the initials.
    $public->forceFill(['date_of_birth' => null])->save();
    expect($cards(null)[$public->user_id])->toBeNull();

    // Bounded queries: ten more coaches with photos cost no more photo queries.
    $before = pplQueries(fn () => $cards($staff));
    foreach (range(1, 10) as $i) {
        pplPhoto(pplCoach(30 + $i)->user, $i % 2 ? 'public' : 'verified_clubs');
    }
    $after = pplQueries(fn () => $cards($staff));
    expect($cards($staff)->filter()->count())->toBe(12)->and($after)->toBe($before);
});
