<?php

use App\Models\Application;
use App\Models\Club;
use App\Models\CoachProfile;
use App\Models\Media;
use App\Models\Offer;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Services\ProfilePhoto;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

// Small profile photo copies for lists (decisions.md 2026-12-30 "Small profile photo copies"): made at upload from the
// stored JPEG, next to it on the private disk, served by the same viewer-bound link with ?size=small (an explicit opt-in:
// urlFor / urlsFor without a size are unchanged), made on first request for older photos, deleted with the photo.

beforeEach(fn () => Storage::fake('local'));

function ppsJpeg(int $w, int $h): string
{
    $img = imagecreatetruecolor($w, $h);
    imagefilledrectangle($img, 0, 0, intdiv($w, 2), $h, (int) imagecolorallocate($img, 200, 30, 30));
    ob_start();
    imagejpeg($img, null, 90);

    return (string) ob_get_clean();
}

function ppsPlayer(int $age = 24): User
{
    return PlayerProfile::factory()->aged($age)->create()->user;
}

function ppsUpload($test, User $user, int $w = 900, int $h = 1200): Media
{
    $test->actingAs($user)->post(route('passport.photo'), ['photo' => UploadedFile::fake()->createWithContent('me.jpg', ppsJpeg($w, $h))])
        ->assertSessionHasNoErrors();

    return ProfilePhoto::of($user);
}

function ppsClubStaff(): User
{
    $staff = User::factory()->club()->create();
    Club::factory()->verified()->create()->members()->attach($staff->id, ['member_role' => 'owner']);

    return $staff;
}

/** Width and height of JPEG bytes. @return array{int, int} */
function ppsSize(string $jpeg): array
{
    $info = getimagesizefromstring($jpeg);

    return [$info[0], $info[1]];
}

it('keeps a small copy next to the photo at upload, its shorter side 160 px, and serves it with ?size=small', function () {
    $player = ppsPlayer();
    $photo = ppsUpload($this, $player, 900, 1200);
    $small = ProfilePhoto::smallPath($photo->file_path);
    expect($small)->toBe(substr($photo->file_path, 0, -4).'.small.jpg')->toStartWith('photos/'.$player->id.'/');
    Storage::disk('local')->assertExists($small);
    expect(ppsSize(Storage::disk('local')->get($small)))->toBe([160, 213])
        ->and(ppsSize(Storage::disk('local')->get($photo->file_path)))->toBe([768, 1024])
        ->and(strlen(Storage::disk('local')->get($small)))->toBeLessThan(intdiv(strlen(Storage::disk('local')->get($photo->file_path)), 3));

    // Same link with one more parameter (path, expires and token unchanged); the default stays the large copy.
    $large = ProfilePhoto::urlFor($player, $player);
    $smallUrl = ProfilePhoto::urlFor($player, $player, ProfilePhoto::SMALL);
    expect($smallUrl)->toBe($large.'&size=small')
        ->and(ProfilePhoto::urlsFor([$player], $player))->toBe([$player->id => $large])
        ->and(ProfilePhoto::urlsFor([$player], $player, ProfilePhoto::SMALL))->toBe([$player->id => $smallUrl])
        ->and(ProfilePhoto::url($photo, $player, ProfilePhoto::SMALL))->toBe($smallUrl);
    $big = $this->actingAs($player)->get($large)->assertOk();
    expect(ppsSize($big->streamedContent()))->toBe([768, 1024]);
    $res = $this->get($smallUrl)->assertOk()->assertHeader('Content-Type', 'image/jpeg')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertHeader('X-Content-Type-Options', 'nosniff');
    expect(ppsSize($res->streamedContent()))->toBe([160, 213])
        ->and($res->headers->get('Cache-Control'))->toContain('private');

    // An unknown size: 404 (never another file).
    $this->get(str_replace('size=small', 'size=large', $smallUrl))->assertNotFound();
    $this->get(str_replace('size=small', 'size=../../x', $smallUrl))->assertNotFound();
});

it('keeps the same rules for the small copy: bound to the viewer, expiring, the policy checked again', function () {
    $player = ppsPlayer();
    $photo = ppsUpload($this, $player);
    $staff = ppsClubStaff();
    $url = ProfilePhoto::urlFor($player, $staff, ProfilePhoto::SMALL);
    $this->actingAs($staff)->get($url)->assertOk();

    // Another account, a guest, a changed token: refused.
    $this->actingAs(ppsPlayer())->get($url)->assertForbidden();
    expect(ProfilePhoto::urlFor($player, ppsPlayer(), ProfilePhoto::SMALL))->toBeNull()
        ->and(ProfilePhoto::urlsFor([$player], null, ProfilePhoto::SMALL))->toBe([$player->id => null]);
    $this->actingAs($staff)->get(preg_replace('/token=[0-9a-f]{4}/', 'token=0000', $url))->assertForbidden();
    auth()->forgetGuards();
    $this->get($url)->assertForbidden();

    // The policy is checked on each request: the club loses its verification.
    $staff->clubs()->first()->forceFill(['verification_status' => 'pending'])->save();
    $this->actingAs($staff->fresh())->get($url)->assertForbidden();

    // Expired after 60 minutes.
    $own = ProfilePhoto::urlFor($player, $player, ProfilePhoto::SMALL);
    $this->travel(61)->minutes();
    $this->actingAs($player)->get($own)->assertForbidden();
    expect($photo->fresh())->not->toBeNull();
});

it('makes the small copy on first request for a photo saved before small copies existed, and falls back to the large one', function () {
    $player = ppsPlayer();
    // An older photo: only the 1024 px file.
    $media = new Media(['kind' => 'photo', 'category' => 'portrait', 'visibility' => 'verified_clubs']);
    $media->file_path = 'photos/'.$player->id.'/'.Str::random(40).'.jpg';
    $media->user_id = $player->id;
    $media->save();
    Storage::disk('local')->put($media->file_path, ppsJpeg(1024, 683));
    $small = ProfilePhoto::smallPath($media->file_path);
    Storage::disk('local')->assertMissing($small);

    $res = $this->actingAs($player)->get(ProfilePhoto::url($media, $player, ProfilePhoto::SMALL))->assertOk();
    expect(ppsSize($res->streamedContent()))->toBe([240, 160]);
    Storage::disk('local')->assertExists($small);

    // A file that is not one of our stored copies (bigger than 1024 px) is never decoded: the large file is served.
    Storage::disk('local')->delete($small);
    Storage::disk('local')->put($media->file_path, ppsJpeg(1500, 1500));
    $res = $this->get(ProfilePhoto::url($media, $player, ProfilePhoto::SMALL))->assertOk();
    expect(ppsSize($res->streamedContent()))->toBe([1500, 1500]);
    Storage::disk('local')->assertMissing($small);
    // Not a picture at all: the stored file as before, no copy written.
    Storage::disk('local')->put($media->file_path, 'not a jpeg');
    expect($this->get(ProfilePhoto::url($media, $player, ProfilePhoto::SMALL))->assertOk()->streamedContent())->toBe('not a jpeg');
    Storage::disk('local')->assertMissing($small);
    expect(ProfilePhoto::smallJpeg('not a jpeg'))->toBeNull();
});

it('caps a long picture\'s small copy at 3 times its shorter side and never enlarges', function () {
    expect(ppsSize(ProfilePhoto::smallJpeg(ppsJpeg(1000, 200))))->toBe([480, 96])
        ->and(ppsSize(ProfilePhoto::smallJpeg(ppsJpeg(150, 120))))->toBe([150, 120]);
});

it('deletes the small copy with the photo: on Remove, on replace and with the account; "Copy my data" links the photo only', function () {
    $player = ppsPlayer();
    $first = ppsUpload($this, $player);
    $firstSmall = ProfilePhoto::smallPath($first->file_path);
    Storage::disk('local')->assertExists($firstSmall);

    // Replace: both files of the old photo go.
    $second = ppsUpload($this, $player, 400, 400);
    Storage::disk('local')->assertMissing($first->file_path);
    Storage::disk('local')->assertMissing($firstSmall);
    Storage::disk('local')->assertExists(ProfilePhoto::smallPath($second->file_path));

    // "Copy my data": the link to the photo itself, no second entry for the small copy.
    $export = $this->actingAs($player)->get(route('account.export'))->assertOk()->json('profile_photo');
    expect($export['link'])->not->toContain('size=')->and(array_keys($export))->toBe(['link', 'link_expires_in_minutes', 'visibility', 'uploaded_at']);

    // Remove.
    $this->actingAs($player)->delete(route('media.destroy', $second))->assertSessionHasNoErrors();
    Storage::disk('local')->assertMissing($second->file_path);
    Storage::disk('local')->assertMissing(ProfilePhoto::smallPath($second->file_path));

    // Account erasure.
    $third = ppsUpload($this, $player);
    $this->actingAs($player)->delete(route('profile.destroy'), ['password' => 'password'])->assertSessionHasNoErrors();
    Storage::disk('local')->assertMissing($third->file_path);
    Storage::disk('local')->assertMissing(ProfilePhoto::smallPath($third->file_path));
    expect(Storage::disk('local')->allFiles('photos/'.$player->id))->toBe([]);
});

it('uses the small copy on Network › Coaches and on My posted offers (applicants); other pages keep the default', function () {
    $coach = CoachProfile::factory()->create(['listed' => true, 'date_of_birth' => now()->subYears(35)->toDateString()]);
    ppsUpload($this, $coach->user);
    $coach->user->media()->first()->update(['visibility' => 'public']);
    auth()->forgetGuards();
    $this->app['auth']->guard()->logout();
    $this->get(route('coaches'))->assertOk()->assertInertia(function ($p) use ($coach) {
        $card = collect($p->toArray()['props']['coaches'])->firstWhere('id', $coach->user_id);
        expect($card['photo'])->toEndWith('&size=small');
    });

    $staff = ppsClubStaff();
    $offer = Offer::factory()->create(['club_id' => $staff->clubs()->first()->id, 'position' => 'striker', 'age_min' => 16, 'age_max' => 30]);
    $offer->publish();
    $player = PlayerProfile::factory()->aged(21)->create(['position' => 'striker'])->user;
    ppsUpload($this, $player);
    Application::submit($player, $offer->fresh());
    $this->actingAs($staff)->get(route('club_offers', ['offer' => $offer->id]))->assertOk()->assertInertia(function ($p) use ($staff) {
        $row = $p->toArray()['props']['applicants']['rows'][0];
        expect($row['applicant']['photo'])->toEndWith('&size=small');
        $this->actingAs($staff)->get($row['applicant']['photo'])->assertOk();
    });
    // My passport (the owner's own photo) keeps the stored copy.
    $this->actingAs($player)->get(route('passport'))->assertInertia(function ($p) {
        expect($p->toArray()['props']['photo']['current']['url'])->not->toContain('size=');
    });
});

it('shows the list photos through the shared avatar: decorative, the initials when a link fails (B296, B298)', function () {
    foreach (['pages/coaches/index.tsx', 'pages/club-offers/index.tsx'] as $page) {
        $src = (string) file_get_contents(resource_path('js/'.$page));
        expect($src)->toContain("from '@/components/network/player-avatar'")
            ->and(preg_match('/<PlayerAvatar url=\{\w+\.photo\} name=\{[^}]+\} decorative /', $src))->toBe(1, $page)
            ->and($src)->not->toMatch('/<img src=\{\w+\.photo\}/'); // no plain <img> without a fallback
    }
});
