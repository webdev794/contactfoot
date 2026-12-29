<?php

use App\Models\Club;
use App\Models\CoachProfile;
use App\Models\Media;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Services\ProfilePhoto;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

// My passport › Profile photo (decisions.md 2026-12-29 "Profile photo"): one photo per player or coach, re-saved by the
// server as a new JPEG (upright, resized, no EXIF), on the private disk, seen only through short-lived links bound to the
// viewer (MediaPolicy::view); the public player card shows it only when public by the Media rules (adult, sharing on).

beforeEach(fn () => Storage::fake('local'));

/** JPEG bytes of a w × h picture, with an optional EXIF block (orientation + a camera name). */
function ppfJpeg(int $w, int $h, ?int $orientation = null, string $make = 'SECRETCAM-GPS-5.3364N'): string
{
    $img = imagecreatetruecolor($w, $h);
    imagefilledrectangle($img, 0, 0, intdiv($w, 2), $h, (int) imagecolorallocate($img, 200, 30, 30));
    ob_start();
    imagejpeg($img, null, 90);
    $jpeg = (string) ob_get_clean();
    if ($orientation === null) {
        return $jpeg;
    }
    // TIFF (little endian): IFD0 with Make (ASCII) and Orientation (SHORT); data after the IFD.
    $makeData = $make."\0";
    $tiff = 'II'.pack('v', 42).pack('V', 8).pack('v', 2)
        .pack('vvVV', 0x010F, 2, strlen($makeData), 38)
        .pack('vvVvv', 0x0112, 3, 1, $orientation, 0)
        .pack('V', 0).$makeData;
    $app1 = "\xFF\xE1".pack('n', strlen($tiff) + 8)."Exif\0\0".$tiff;
    $app0Length = unpack('n', substr($jpeg, 4, 2))[1];

    return substr($jpeg, 0, 4 + $app0Length).$app1.substr($jpeg, 4 + $app0Length);
}

function ppfFile(string $bytes, string $name = 'me.jpg'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $bytes);
}

function ppfPlayer(int $age = 24): User
{
    return PlayerProfile::factory()->aged($age)->create(['name' => 'Photo Player'])->user;
}

function ppfUpload($test, User $user, UploadedFile $file)
{
    return $test->actingAs($user)->post(route('passport.photo'), ['photo' => $file]);
}

function ppfVerifiedStaff(): User
{
    $staff = User::factory()->club()->create();
    Club::factory()->verified()->create()->members()->attach($staff->id, ['member_role' => 'owner']);

    return $staff;
}

it('stores one photo per player or coach as a new JPEG on the private disk, and a new one replaces the old', function () {
    $player = ppfPlayer();
    ppfUpload($this, $player, ppfFile(ppfJpeg(400, 300)))->assertSessionHasNoErrors();
    $first = ProfilePhoto::of($player);
    expect($first)->not->toBeNull()
        ->and($first->kind)->toBe('photo')->and($first->category)->toBe('portrait')->and($first->visibility)->toBe('verified_clubs')
        ->and($first->file_path)->toStartWith('photos/'.$player->id.'/')->toEndWith('.jpg');
    Storage::disk('local')->assertExists($first->file_path);
    expect(getimagesizefromstring(Storage::disk('local')->get($first->file_path))['mime'])->toBe('image/jpeg');

    // PNG (with transparency) and WebP are saved as JPEG too; the old photo's row and file go; the visibility stays.
    $first->update(['visibility' => 'public']);
    $png = imagecreatetruecolor(300, 300);
    imagesavealpha($png, true);
    imagefill($png, 0, 0, (int) imagecolorallocatealpha($png, 0, 0, 0, 127));
    ob_start();
    imagepng($png);
    ppfUpload($this, $player, ppfFile((string) ob_get_clean(), 'me.png'))->assertSessionHasNoErrors();
    $second = ProfilePhoto::of($player);
    expect(Media::where('user_id', $player->id)->where('kind', 'photo')->count())->toBe(1)
        ->and($second->id)->not->toBe($first->id)->and($second->visibility)->toBe('public');
    Storage::disk('local')->assertMissing($first->file_path);
    $pixel = imagecolorat(imagecreatefromstring(Storage::disk('local')->get($second->file_path)), 5, 5);
    expect($pixel & 0xFF)->toBeGreaterThan(240); // transparent → white

    $webp = imagecreatetruecolor(300, 300);
    ob_start();
    imagewebp($webp);
    ppfUpload($this, $player, ppfFile((string) ob_get_clean(), 'me.webp'))->assertSessionHasNoErrors();
    expect(Media::where('user_id', $player->id)->where('kind', 'photo')->count())->toBe(1);

    // Coaches too.
    $coach = CoachProfile::factory()->create()->user;
    ppfUpload($this, $coach, ppfFile(ppfJpeg(300, 300)))->assertSessionHasNoErrors();
    expect(ProfilePhoto::of($coach))->not->toBeNull();
});

it('refuses other formats, fake images, too small, too big and too many pixels, other roles, guests and suspended accounts', function () {
    $player = ppfPlayer();
    $gif = imagecreatetruecolor(300, 300);
    ob_start();
    imagegif($gif);
    ppfUpload($this, $player, ppfFile((string) ob_get_clean(), 'me.gif'))->assertSessionHasErrors(['photo' => 'passport.photo.errors.format']);
    ppfUpload($this, $player, ppfFile('<?php echo "hi"; ?>', 'me.jpg'))->assertSessionHasErrors(['photo' => 'passport.photo.errors.format']);
    $this->actingAs($player)->post(route('passport.photo'), [])->assertSessionHasErrors(['photo' => 'passport.photo.errors.required']);
    ppfUpload($this, $player, ppfFile(ppfJpeg(300, 199)))->assertSessionHasErrors(['photo' => 'passport.photo.errors.too_small']);
    ppfUpload($this, $player, ppfFile(ppfJpeg(200, 200)))->assertSessionHasNoErrors(); // the edge is allowed

    config(['photos.max_mb' => 1]);
    ppfUpload($this, $player, ppfFile(ppfJpeg(300, 300).str_repeat("\0", 1048576)))->assertSessionHasErrors(['photo' => 'passport.photo.errors.too_big']);
    config(['photos.max_mb' => 15, 'photos.max_pixels' => 300 * 300 - 1]);
    ppfUpload($this, $player, ppfFile(ppfJpeg(300, 300)))->assertSessionHasErrors(['photo' => 'passport.photo.errors.too_many_pixels']);
    config(['photos.max_pixels' => 25_000_000]);
    expect(Media::where('user_id', $player->id)->count())->toBe(1);

    $this->actingAs(User::factory()->club()->create())->post(route('passport.photo'), ['photo' => ppfFile(ppfJpeg(300, 300))])->assertForbidden();
    $suspended = ppfPlayer();
    $suspended->forceFill(['status' => 'suspended'])->save();
    ppfUpload($this, $suspended, ppfFile(ppfJpeg(300, 300)))->assertForbidden();
    auth()->forgetGuards();
    $this->app['auth']->guard()->logout();
    $this->post(route('passport.photo'), ['photo' => ppfFile(ppfJpeg(300, 300))])->assertRedirect(route('login'));
});

it('removes EXIF and GPS data, turns phone photos upright and resizes large ones', function () {
    $player = ppfPlayer();
    $upload = ppfJpeg(300, 200, 6);
    expect($upload)->toContain('Exif')->toContain('SECRETCAM')
        ->and(exif_read_data('data://image/jpeg;base64,'.base64_encode($upload))['Orientation'] ?? null)->toBe(6);
    ppfUpload($this, $player, ppfFile($upload))->assertSessionHasNoErrors();
    $saved = Storage::disk('local')->get(ProfilePhoto::of($player)->file_path);
    expect($saved)->not->toContain('Exif')->not->toContain('SECRETCAM')->not->toContain('GPS');
    expect(array_slice(getimagesizefromstring($saved), 0, 2))->toBe([200, 300]); // turned a quarter: upright

    ppfUpload($this, $player, ppfFile(ppfJpeg(2400, 1200)))->assertSessionHasNoErrors();
    expect(array_slice(getimagesizefromstring(Storage::disk('local')->get(ProfilePhoto::of($player)->file_path)), 0, 2))->toBe([1024, 512]);
});

it('serves the photo only through short-lived links bound to the viewer, never at a public address', function () {
    $player = ppfPlayer();
    ppfUpload($this, $player, ppfFile(ppfJpeg(300, 300)))->assertSessionHasNoErrors();
    $photo = ProfilePhoto::of($player);
    // The private disk (storage/app/private), never public/ or the public disk.
    expect(config('filesystems.disks.local.root'))->toBe(storage_path('app/private'))
        ->and(Storage::disk('local')->path($photo->file_path))->not->toContain(public_path());
    expect($this->get('/storage/'.$photo->file_path)->status())->toBeIn([403, 404]);

    $url = null;
    $this->actingAs($player)->get(route('passport'))->assertInertia(function (Assert $page) use (&$url, $photo) {
        $page->where('photo.current.id', $photo->id)->where('photo.current.visibility', 'verified_clubs')->where('photo.current.public', false)
            ->where('photo.minSide', 200)->where('photo.maxMb', fn ($mb) => $mb >= 1)
            ->where('media', fn ($media) => collect($media)->where('kind', 'photo')->isEmpty()); // own panel, not in the list
        $url = $page->toArray()['props']['photo']['current']['url'];
    });
    expect($url)->toStartWith(route('media.photo', ['media' => $photo->id]).'?expires=')->not->toContain($photo->file_path);
    $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertHeader('X-Robots-Tag', 'noindex, nofollow')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    // Without the token, with a changed token, for another viewer (the link is bound to the account) or a guest: refused.
    $this->get(route('media.photo', ['media' => $photo->id]))->assertForbidden();
    $this->get(preg_replace('/token=[0-9a-f]{4}/', 'token=0000', $url))->assertForbidden();
    $this->actingAs(ppfVerifiedStaff())->get($url)->assertForbidden();
    auth()->forgetGuards();
    $this->app['auth']->guard()->logout();
    $this->get($url)->assertForbidden();

    // The link expires (60 minutes).
    $this->travel(61)->minutes();
    $this->actingAs($player)->get($url)->assertForbidden();
    // A video id or an unknown id: 404.
    $video = Media::factory()->create(['user_id' => $player->id]);
    $this->get(route('media.photo', ['media' => $video->id, 'expires' => now()->addHour()->timestamp, 'token' => ProfilePhoto::token($video, $player, now()->addHour()->timestamp)]))->assertNotFound();
});

it('shows the photo to verified clubs, the guardian and the team, not to other members or guests unless public and adult', function () {
    $player = ppfPlayer();
    ppfUpload($this, $player, ppfFile(ppfJpeg(300, 300)))->assertSessionHasNoErrors();
    $photo = ProfilePhoto::of($player);

    $staff = ppfVerifiedStaff();
    $this->actingAs($staff)->get(ProfilePhoto::url($photo, $staff))->assertOk();
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin)->get(ProfilePhoto::url($photo, $admin))->assertOk();
    $unverified = User::factory()->club()->create();
    Club::factory()->create()->members()->attach($unverified->id, ['member_role' => 'owner']);
    $other = ppfPlayer();
    foreach ([$unverified, $other, null] as $viewer) {
        expect(ProfilePhoto::url($photo, $viewer))->toBeNull();
        $expires = now()->addHour()->timestamp;
        $forged = route('media.photo', ['media' => $photo->id, 'expires' => $expires, 'token' => ProfilePhoto::token($photo, $viewer, $expires)]);
        $viewer ? $this->actingAs($viewer)->get($forged)->assertForbidden() : $this->get($forged)->assertForbidden();
    }

    // Public (adult): guests too.
    $this->actingAs($player)->patch(route('media.update', $photo), ['visibility' => 'public'])->assertSessionHasNoErrors();
    auth()->forgetGuards();
    $this->app['auth']->guard()->logout();
    $this->get(ProfilePhoto::url($photo->fresh(), null))->assertOk();
});

it('never makes a minor\'s photo public, on a card or for guests', function () {
    $minor = ppfPlayer(16);
    ppfUpload($this, $minor, ppfFile(ppfJpeg(300, 300)))->assertSessionHasNoErrors();
    $photo = ProfilePhoto::of($minor);
    $this->actingAs($minor)->patch(route('media.update', $photo), ['visibility' => 'public'])
        ->assertSessionHasErrors(['visibility' => 'video_studio.errors.public_minor']);
    $photo->forceFill(['visibility' => 'public'])->save(); // even written directly: locked by Media::saving
    expect($photo->fresh()->visibility)->toBe('verified_clubs')->and(ProfilePhoto::url($photo->fresh(), null))->toBeNull();
    $this->actingAs($minor)->get(route('passport'))->assertInertia(fn (Assert $page) => $page->where('photo.current.public', false));

    // Verified clubs see it (the existing Media rules).
    $staff = ppfVerifiedStaff();
    $this->actingAs($staff)->get(ProfilePhoto::url($photo, $staff))->assertOk();

    // No date of birth: not public either (a new photo keeps "verified clubs only").
    $noDob = PlayerProfile::factory()->create(['date_of_birth' => null])->user;
    ppfUpload($this, $noDob, ppfFile(ppfJpeg(300, 300)))->assertSessionHasNoErrors();
    $this->actingAs($noDob)->patch(route('media.update', ProfilePhoto::of($noDob)), ['visibility' => 'public'])
        ->assertSessionHasErrors(['visibility' => 'video_studio.errors.public_no_dob']);
});

it('puts the photo on the shared card and its link preview only when public and the card is on', function () {
    $player = ppfPlayer();
    $this->actingAs($player)->post(route('passport.card.share'))->assertSessionHasNoErrors();
    $token = (string) $player->playerProfile->fresh()->card_token;
    ppfUpload($this, $player, ppfFile(ppfJpeg(300, 300)))->assertSessionHasNoErrors();
    $photo = ProfilePhoto::of($player);
    auth()->forgetGuards();
    $this->app['auth']->guard()->logout();

    // Verified clubs only: initials and the site's logo in the preview.
    $this->get(route('card.show', ['token' => $token]))->assertInertia(fn (Assert $page) => $page->where('card.photo', null))
        ->assertSee('<meta property="og:image" content="'.url('images/contactfoot-card.png').'">', false);
    $this->get(route('card.photo', ['token' => $token]))->assertNotFound();

    $this->actingAs($player)->patch(route('media.update', $photo), ['visibility' => 'public'])->assertSessionHasNoErrors();
    auth()->forgetGuards();
    $this->app['auth']->guard()->logout();
    $card = route('card.photo', ['token' => $token, 'v' => $photo->id]);
    $this->get(route('card.show', ['token' => $token]))->assertInertia(fn (Assert $page) => $page->where('card.photo', $card))
        ->assertSee('<meta property="og:image" content="'.e($card).'">', false);
    $this->get($card)->assertOk();

    // A new photo changes the link (?v=), the old file is gone.
    ppfUpload($this, $player, ppfFile(ppfJpeg(320, 320)))->assertSessionHasNoErrors();
    $new = ProfilePhoto::of($player);
    auth()->forgetGuards();
    $this->app['auth']->guard()->logout();
    $this->get(route('card.show', ['token' => $token]))
        ->assertInertia(fn (Assert $page) => $page->where('card.photo', route('card.photo', ['token' => $token, 'v' => $new->id])));

    // Sharing off: no card, no photo.
    $this->actingAs($player)->delete(route('passport.card.stop'));
    auth()->forgetGuards();
    $this->app['auth']->guard()->logout();
    $this->get($card)->assertNotFound();
});

it('removes the photo with Delete and with the account, and puts a link in "Copy my data"', function () {
    $player = ppfPlayer();
    ppfUpload($this, $player, ppfFile(ppfJpeg(300, 300)))->assertSessionHasNoErrors();
    $photo = ProfilePhoto::of($player);

    $export = $this->actingAs($player)->get(route('account.export'))->assertOk()->json();
    expect($export['profile_photo']['visibility'])->toBe('verified_clubs')
        ->and($export['profile_photo']['link'])->toStartWith(route('media.photo', ['media' => $photo->id]).'?expires=');
    $this->get($export['profile_photo']['link'])->assertOk();

    // Others cannot delete it; the owner can (row and file).
    $this->actingAs(ppfPlayer())->delete(route('media.destroy', $photo))->assertForbidden();
    $this->actingAs($player)->delete(route('media.destroy', $photo))->assertSessionHasNoErrors();
    Storage::disk('local')->assertMissing($photo->file_path);
    expect(ProfilePhoto::of($player))->toBeNull();
    expect($this->actingAs($player)->get(route('account.export'))->json('profile_photo'))->toBeNull();

    // Erasing the account deletes the file.
    ppfUpload($this, $player, ppfFile(ppfJpeg(300, 300)))->assertSessionHasNoErrors();
    $path = ProfilePhoto::of($player)->file_path;
    Storage::disk('local')->assertExists($path);
    $this->actingAs($player)->delete(route('profile.destroy'), ['password' => 'password'])->assertSessionHasNoErrors();
    Storage::disk('local')->assertMissing($path);
    expect(Media::where('user_id', $player->id)->exists())->toBeFalse();
});

it('limits uploads per minute', function () {
    $player = ppfPlayer();
    for ($i = 0; $i < 10; $i++) {
        $this->actingAs($player)->post(route('passport.photo'), [])->assertSessionHasErrors('photo');
    }
    $this->actingAs($player)->post(route('passport.photo'), [])->assertStatus(429);
});
