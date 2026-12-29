<?php

use App\Models\Club;
use App\Models\CoachProfile;
use App\Models\Guardian;
use App\Models\Media;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Services\ProfilePhoto;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use League\Flysystem\UnableToCreateDirectory;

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

    return $orientation === null ? $jpeg : ppfWithExif($jpeg, $orientation, $make);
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

/** Adds an EXIF block (orientation + a camera name) right after APP0 of a JPEG. */
function ppfWithExif(string $jpeg, int $orientation, string $make = 'SECRETCAM-GPS-5.3364N'): string
{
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

/** A w × h JPEG in four coloured quarters: top-left red, top-right green, bottom-left blue, bottom-right yellow. */
function ppfQuad(int $w, int $h, ?int $orientation = null): string
{
    $img = imagecreatetruecolor($w, $h);
    $hw = intdiv($w, 2);
    $hh = intdiv($h, 2);
    imagefilledrectangle($img, 0, 0, $hw - 1, $hh - 1, (int) imagecolorallocate($img, 255, 0, 0));
    imagefilledrectangle($img, $hw, 0, $w - 1, $hh - 1, (int) imagecolorallocate($img, 0, 255, 0));
    imagefilledrectangle($img, 0, $hh, $hw - 1, $h - 1, (int) imagecolorallocate($img, 0, 0, 255));
    imagefilledrectangle($img, $hw, $hh, $w - 1, $h - 1, (int) imagecolorallocate($img, 255, 255, 0));
    ob_start();
    imagejpeg($img, null, 95);
    $jpeg = (string) ob_get_clean();

    return $orientation === null ? $jpeg : ppfWithExif($jpeg, $orientation);
}

/** The colour name of the centre of each quarter of a stored photo: [top-left, top-right, bottom-left, bottom-right]. */
function ppfQuarters(string $jpeg): array
{
    $img = imagecreatefromstring($jpeg);
    [$w, $h] = [imagesx($img), imagesy($img)];
    $name = function (int $x, int $y) use ($img) {
        $c = imagecolorat($img, $x, $y);
        $rgb = [($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF];
        $known = ['red' => [255, 0, 0], 'green' => [0, 255, 0], 'blue' => [0, 0, 255], 'yellow' => [255, 255, 0]];
        $best = null;
        foreach ($known as $n => $k) {
            $d = abs($rgb[0] - $k[0]) + abs($rgb[1] - $k[1]) + abs($rgb[2] - $k[2]);
            if ($best === null || $d < $best[1]) {
                $best = [$n, $d];
            }
        }

        return $best[1] < 120 ? $best[0] : 'unclear';
    };

    return [$name(intdiv($w, 4), intdiv($h, 4)), $name(intdiv(3 * $w, 4), intdiv($h, 4)), $name(intdiv($w, 4), intdiv(3 * $h, 4)), $name(intdiv(3 * $w, 4), intdiv(3 * $h, 4))];
}

/** A grey progressive JPEG: one DC scan then $acScans AC scans covering every block (the review's "scan bomb" shape). */
function ppfProgressive(int $w, int $h, int $acScans): string
{
    $seg = fn (int $m, string $d) => "\xFF".chr($m).pack('n', strlen($d) + 2).$d;
    $blocks = intdiv($w + 7, 8) * intdiv($h + 7, 8);
    $bits = function (array $codes): string {
        $buf = '';
        $acc = 0;
        $k = 0;
        foreach ($codes as [$code, $len]) {
            for ($i = $len - 1; $i >= 0; $i--) {
                $acc = ($acc << 1) | (($code >> $i) & 1);
                if (++$k === 8) {
                    $buf .= chr($acc).($acc === 0xFF ? "\x00" : '');
                    $acc = 0;
                    $k = 0;
                }
            }
        }
        if ($k > 0) {
            $pad = 8 - $k;
            $acc = ($acc << $pad) | ((1 << $pad) - 1);
            $buf .= chr($acc).($acc === 0xFF ? "\x00" : '');
        }

        return $buf;
    };
    $one = "\x01".str_repeat("\x00", 15);
    $j = "\xFF\xD8".$seg(0xDB, "\x00".str_repeat("\x01", 64)).$seg(0xC2, "\x08".pack('nn', $h, $w)."\x01\x01\x11\x00")
        .$seg(0xC4, "\x00".$one."\x00").$seg(0xDA, "\x01\x01\x00\x00\x00\x00").$bits(array_fill(0, $blocks, [0, 1]))
        .$seg(0xC4, "\x10".$one."\xE0");
    $scan = $seg(0xDA, "\x01\x01\x00\x01\x3F\x00").$bits([[0, 1], [max(0, $blocks - 16384), 14]]); // one EOB run for all blocks

    return $j.str_repeat($scan, $acScans)."\xFF\xD9";
}

/** Inserts $insert into a JPEG right before its first SOS (or at $at when given). */
function ppfInsert(string $jpeg, string $insert, ?int $at = null): string
{
    $at ??= strpos($jpeg, "\xFF\xDA");

    return substr($jpeg, 0, $at).$insert.substr($jpeg, $at);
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

it('shows every EXIF orientation 1–8 as a browser shows the original (B286), also without the exif extension (B284)', function () {
    // The quarters each orientation puts at [top-left, top-right, bottom-left, bottom-right] of what the viewer sees
    // (EXIF 2.3: 2 mirror, 3 half turn, 4 flip, 5 transpose, 6 quarter clockwise, 7 transverse, 8 quarter anticlockwise).
    $expected = [
        1 => ['red', 'green', 'blue', 'yellow'], 2 => ['green', 'red', 'yellow', 'blue'],
        3 => ['yellow', 'blue', 'green', 'red'], 4 => ['blue', 'yellow', 'red', 'green'],
        5 => ['red', 'blue', 'green', 'yellow'], 6 => ['blue', 'red', 'yellow', 'green'],
        7 => ['yellow', 'green', 'blue', 'red'], 8 => ['green', 'yellow', 'red', 'blue'],
    ];
    $player = ppfPlayer();
    foreach ($expected as $orientation => $quarters) {
        $upload = ppfQuad(400, 300, $orientation);
        expect(ProfilePhoto::jpegLayout($upload)['orientation'])->toBe($orientation); // read by our own parser, not ext-exif
        ppfUpload($this, $player, ppfFile($upload))->assertSessionHasNoErrors();
        $saved = Storage::disk('local')->get(ProfilePhoto::of($player)->file_path);
        expect(array_slice(getimagesizefromstring($saved), 0, 2))->toBe($orientation >= 5 ? [300, 400] : [400, 300], "orientation $orientation")
            ->and(ppfQuarters($saved))->toBe($quarters, "orientation $orientation");
    }

    // Pixel-exact on a 3 × 2 picture where every pixel has its own colour: the shown (x, y) comes from the stored one.
    $source = [
        1 => fn ($x, $y) => [$x, $y], 2 => fn ($x, $y) => [2 - $x, $y], 3 => fn ($x, $y) => [2 - $x, 1 - $y], 4 => fn ($x, $y) => [$x, 1 - $y],
        5 => fn ($x, $y) => [$y, $x], 6 => fn ($x, $y) => [$y, 1 - $x], 7 => fn ($x, $y) => [2 - $y, 1 - $x], 8 => fn ($x, $y) => [2 - $y, $x],
    ];
    foreach ($source as $orientation => $from) {
        $img = imagecreatetruecolor(3, 2);
        for ($x = 0; $x < 3; $x++) {
            for ($y = 0; $y < 2; $y++) {
                imagesetpixel($img, $x, $y, ($x + 1) * 0x100000 + ($y + 1) * 0x10);
            }
        }
        $out = ProfilePhoto::orient($img, $orientation);
        [$w, $h] = $orientation >= 5 ? [2, 3] : [3, 2];
        expect([imagesx($out), imagesy($out)])->toBe([$w, $h]);
        for ($x = 0; $x < $w; $x++) {
            for ($y = 0; $y < $h; $y++) {
                [$sx, $sy] = $from($x, $y);
                expect(imagecolorat($out, $x, $y))->toBe(($sx + 1) * 0x100000 + ($sy + 1) * 0x10, "orientation $orientation at $x,$y");
            }
        }
    }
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

// ---- Shared hosting safety (B279–B285, B288, B289) ---------------------------------------------------------------------

it('refuses a JPEG with more scans than a photo has before decoding it, and keeps normal progressive photos (B279)', function () {
    $player = ppfPlayer();
    // A progressive photo as phones, libjpeg and mozjpeg write it (about 10 scans) passes.
    $img = imagecreatetruecolor(400, 300);
    imageinterlace($img, true);
    ob_start();
    imagejpeg($img, null, 85);
    $progressive = (string) ob_get_clean();
    expect(ProfilePhoto::jpegLayout($progressive))->toMatchArray(['progressive' => true, 'width' => 400, 'height' => 300])
        ->and(ProfilePhoto::jpegLayout($progressive)['scans'])->toBeGreaterThan(5)->toBeLessThan(20);
    ppfUpload($this, $player, ppfFile($progressive))->assertSessionHasNoErrors();

    // 64 scans (1 DC + 63 AC) is the edge: allowed; 65 and the review's thousands: "unreadable" at once.
    expect(ProfilePhoto::jpegLayout(ppfProgressive(256, 256, 63))['scans'])->toBe(64);
    ppfUpload($this, $player, ppfFile(ppfProgressive(256, 256, 63)))->assertSessionHasNoErrors();
    $kept = ProfilePhoto::of($player)->id;
    foreach ([64, 2000] as $ac) {
        $started = microtime(true);
        ppfUpload($this, $player, ppfFile(ppfProgressive(256, 256, $ac)))->assertSessionHasErrors(['photo' => 'passport.photo.errors.unreadable']);
        expect(microtime(true) - $started)->toBeLessThan(2.0);
    }
    expect(ProfilePhoto::of($player)->id)->toBe($kept);

    // "FF DA" bytes inside a comment or an Exif block before the image, or in data after its end (motion photos), are no scans.
    $jpeg = ppfJpeg(300, 300);
    $comment = "\xFF\xFE".pack('n', 2 + 400).str_repeat("\xFF\xDA", 200);
    ppfUpload($this, $player, ppfFile(ppfInsert($jpeg, $comment).str_repeat("\xFF\xDA\x00\x08", 300)))->assertSessionHasNoErrors();
});

it('reads the JPEG size as libjpeg does: parameterless or unknown markers, stray bytes and a second frame are refused (B280)', function () {
    $player = ppfPlayer();
    // The review's file: SOI, TEM (or RST0) then two bytes getimagesize() reads as a length into a comment holding a fake
    // 300 × 300 frame; libjpeg skips both and reads the real one.
    $real = ppfJpeg(400, 400);
    $fakeSof = "\xFF\xC0".pack('n', 11)."\x08".pack('nn', 300, 300)."\x01\x01\x11\x00";
    $com = "\xFF\xFE".pack('n', 23)."\x00\x00".$fakeSof.str_repeat("\x00", 6);
    foreach (["\x01", "\xD0", "\xD7"] as $marker) {
        $bomb = "\xFF\xD8\xFF".$marker."\x00\x08".$com.substr($real, 2);
        expect(array_slice(getimagesizefromstring($bomb), 0, 2))->toBe([300, 300]) // what PHP alone would trust
            ->and(ProfilePhoto::jpegLayout($bomb))->toBeNull();
        ppfUpload($this, $player, ppfFile($bomb))->assertSessionHasErrors(['photo' => 'passport.photo.errors.unreadable']);
    }

    $sof = substr($real, $at = strpos($real, "\xFF\xC0"), 2 + unpack('n', substr($real, $at + 2, 2))[1]);
    $cases = [
        'second frame before the scan' => ppfInsert($real, $sof),
        'second frame after the scan' => ppfInsert($real, $sof, strrpos($real, "\xFF\xD9")),
        'unknown marker' => ppfInsert($real, "\xFF\x02\x00\x04ab"),
        'stray bytes between segments' => ppfInsert($real, "\x00\x00"),
        'scan before the frame' => "\xFF\xD8\xFF\xDA\x00\x08\x01\x01\x00\x00\x3F\x00".substr($real, 2),
        'cut before the scan' => substr($real, 0, strpos($real, "\xFF\xDA")),
    ];
    foreach ($cases as $case => $bytes) {
        expect(ProfilePhoto::jpegLayout($bytes))->toBeNull($case);
        ppfUpload($this, $player, ppfFile($bytes))->assertSessionHasErrors(['photo' => 'passport.photo.errors.unreadable']);
    }
    expect(ProfilePhoto::of($player))->toBeNull();
    // The plain file passes and its size is the walk's.
    expect(ProfilePhoto::jpegLayout($real))->toMatchArray(['width' => 400, 'height' => 400, 'progressive' => false, 'scans' => 1]);
    ppfUpload($this, $player, ppfFile($real))->assertSessionHasNoErrors();
});

it('refuses with a message instead of a fatal error when a photo would need too much memory, and raises a low limit only as needed (B281)', function () {
    $player = ppfPlayer();
    $mb = 1048576;
    $original = ini_get('memory_limit');
    try {
        // A 12-megapixel portrait (orientation 6) on a low limit: the limit goes up only by what it needs; resized first.
        $upload = ppfFile(ppfJpeg(4000, 3000, 6));
        gc_collect_cycles();
        $low = (int) ceil((memory_get_usage(true) + 24 * $mb) / $mb);
        ini_set('memory_limit', $low.'M');
        ppfUpload($this, $player, $upload)->assertSessionHasNoErrors();
        $raised = (int) ini_get('memory_limit');
        expect($raised)->toBeGreaterThan($low)->toBeLessThan($low + 100) // 4000 × 3000 ≈ 48 MB for GD + room
            ->and(array_slice(getimagesizefromstring(Storage::disk('local')->get(ProfilePhoto::of($player)->file_path)), 0, 2))->toBe([768, 1024]);
        $kept = ProfilePhoto::of($player)->id;
        ini_set('memory_limit', $original);

        // Over photos.max_memory_mb (the most one photo may take): refused before decoding, the old photo stays.
        config(['photos.max_memory_mb' => (int) ceil(memory_get_usage(true) / $mb) + 20]);
        ppfUpload($this, $player, ppfFile(ppfJpeg(2000, 2000)))->assertSessionHasErrors(['photo' => 'passport.photo.errors.too_big_to_process']);
        expect(ProfilePhoto::of($player)->id)->toBe($kept);
        // A header that claims a big picture is judged by its size before anything is decoded.
        $small = ppfJpeg(300, 300);
        $at = strpos($small, "\xFF\xC0") + 5;
        $claims = substr($small, 0, $at).pack('nn', 4900, 4900).substr($small, $at + 4);
        expect(ProfilePhoto::jpegLayout($claims))->toMatchArray(['width' => 4900, 'height' => 4900]);
        ppfUpload($this, $player, ppfFile($claims))->assertSessionHasErrors(['photo' => 'passport.photo.errors.too_big_to_process']);
        expect(ProfilePhoto::of($player)->id)->toBe($kept);
    } finally {
        ini_set('memory_limit', $original);
    }
});

it('runs one upload per account and a few decodes on the site at a time, with "try again in a moment" (B282, B285)', function () {
    $player = ppfPlayer();
    $own = Cache::lock('profile-photo-user:'.$player->id, 90);
    expect($own->get())->toBeTrue(); // an upload of this account is running
    ppfUpload($this, $player, ppfFile(ppfJpeg(300, 300)))->assertSessionHasErrors(['photo' => 'passport.photo.errors.busy']);
    ppfUpload($this, ppfPlayer(), ppfFile(ppfJpeg(300, 300)))->assertSessionHasNoErrors(); // other accounts go on
    $own->release();

    config(['photos.parallel' => 2, 'photos.wait_seconds' => 0]);
    $slots = [Cache::lock('profile-photo-decode:0', 90), Cache::lock('profile-photo-decode:1', 90)];
    expect($slots[0]->get())->toBeTrue();
    ppfUpload($this, $player, ppfFile(ppfJpeg(300, 300)))->assertSessionHasNoErrors(); // one slot left
    expect($slots[1]->get())->toBeTrue();
    ppfUpload($this, $player, ppfFile(ppfJpeg(320, 320)))->assertSessionHasErrors(['photo' => 'passport.photo.errors.busy']);
    expect(getimagesizefromstring(Storage::disk('local')->get(ProfilePhoto::of($player)->file_path))[0])->toBe(300);
    array_walk($slots, fn ($lock) => $lock->release());
    ppfUpload($this, $player, ppfFile(ppfJpeg(320, 320)))->assertSessionHasNoErrors();
    // The locks are free again after each upload, also after a refused one.
    expect(Cache::lock('profile-photo-user:'.$player->id, 1)->get())->toBeTrue()
        ->and(Cache::lock('profile-photo-decode:0', 1)->get())->toBeTrue();
});

it('never shows a stray older photo on the card, and the next upload removes every older one (B285)', function () {
    $player = ppfPlayer();
    $this->actingAs($player)->post(route('passport.card.share'))->assertSessionHasNoErrors();
    $token = (string) $player->playerProfile->fresh()->card_token;
    ppfUpload($this, $player, ppfFile(ppfJpeg(300, 300)))->assertSessionHasNoErrors();
    $stray = ProfilePhoto::of($player);
    $stray->update(['visibility' => 'public']);
    // A second row saved by an upload that ran at the same moment (before the per-account lock), public as well.
    Storage::disk('local')->put('photos/'.$player->id.'/other.jpg', ppfJpeg(300, 300));
    $current = new Media(['kind' => 'photo', 'category' => 'portrait', 'visibility' => 'public']);
    $current->forceFill(['user_id' => $player->id, 'file_path' => 'photos/'.$player->id.'/other.jpg'])->save();
    expect(ProfilePhoto::of($player)->id)->toBe($current->id);

    // The owner makes the photo they see clubs-only: the card shows no photo (not the stray public one).
    $this->actingAs($player)->patch(route('media.update', $current), ['visibility' => 'verified_clubs'])->assertSessionHasNoErrors();
    auth()->forgetGuards();
    $this->app['auth']->guard()->logout();
    $this->get(route('card.show', ['token' => $token]))->assertInertia(fn (Assert $page) => $page->where('card.photo', null));
    $this->get(route('card.photo', ['token' => $token, 'v' => $stray->id]))->assertNotFound();

    ppfUpload($this, $player, ppfFile(ppfJpeg(300, 300)))->assertSessionHasNoErrors();
    expect(Media::where('user_id', $player->id)->where('kind', 'photo')->count())->toBe(1);
    Storage::disk('local')->assertMissing($stray->file_path);
    Storage::disk('local')->assertMissing('photos/'.$player->id.'/other.jpg');
});

it('keeps the old photo and says so when the new file cannot be written (B283)', function () {
    $player = ppfPlayer();
    ppfUpload($this, $player, ppfFile(ppfJpeg(300, 300)))->assertSessionHasNoErrors();
    $old = ProfilePhoto::of($player);
    $fake = Storage::disk('local');
    $failing = fn (bool $throw) => new class($fake->getDriver(), $fake->getAdapter(), $fake->getConfig(), $throw) extends FilesystemAdapter
    {
        public function __construct($driver, $adapter, $config, private bool $throw)
        {
            parent::__construct($driver, $adapter, $config);
        }

        public function put($path, $contents, $options = [])
        {
            if ($this->throw) {
                throw new UnableToCreateDirectory('quota');
            }

            return false; // a full quota or a folder PHP may not write: the local disk answers false ('throw' => false)
        }
    };
    foreach ([false, true] as $throw) {
        Storage::set('local', $failing($throw));
        ppfUpload($this, $player, ppfFile(ppfJpeg(320, 320)))->assertSessionHasErrors(['photo' => 'passport.photo.errors.not_saved']);
        expect(Media::where('user_id', $player->id)->where('kind', 'photo')->pluck('id')->all())->toBe([$old->id]);
        Storage::disk('local')->assertExists($old->file_path);
        expect(Storage::disk('local')->files('photos/'.$player->id))->toBe([$old->file_path]);
    }
    Storage::set('local', $fake);
    expect($player->playerProfile->fresh()->completenessItems()['photo'])->toBeTrue();
});

it('checks the 200 px minimum on the stored copy, so a long and narrow picture is refused (B288)', function () {
    $player = ppfPlayer();
    // 300 × 1600 would be stored as 192 × 1024.
    ppfUpload($this, $player, ppfFile(ppfJpeg(300, 1600)))->assertSessionHasErrors(['photo' => 'passport.photo.errors.too_narrow']);
    ppfUpload($this, $player, ppfFile(ppfJpeg(1600, 300)))->assertSessionHasErrors(['photo' => 'passport.photo.errors.too_narrow']);
    ppfUpload($this, $player, ppfFile(ppfJpeg(380, 2000)))->assertSessionHasErrors(['photo' => 'passport.photo.errors.too_narrow']); // 195 px
    expect(ProfilePhoto::of($player))->toBeNull();
    // The edges: 390 × 2000 → 200 × 1024 and 200 × 1024 (not resized) are kept.
    foreach ([[390, 2000], [200, 1024]] as [$w, $h]) {
        ppfUpload($this, $player, ppfFile(ppfJpeg($w, $h)))->assertSessionHasNoErrors();
        expect(array_slice(getimagesizefromstring(Storage::disk('local')->get(ProfilePhoto::of($player)->file_path)), 0, 2))->toBe([200, 1024]);
    }
});

it('shows a minor\'s photo to the consenting guardian only, maps PHP\'s upload error and broken files, and keeps the stored completeness (B289)', function () {
    $minor = ppfPlayer(16);
    ppfUpload($this, $minor, ppfFile(ppfJpeg(300, 300)))->assertSessionHasNoErrors();
    $photo = ProfilePhoto::of($minor);
    $guardian = User::factory()->create(['role' => 'player']);
    Guardian::factory()->create(['guardian_user_id' => $guardian->id, 'minor_user_id' => $minor->id]);
    $pending = User::factory()->create(['role' => 'player']);
    Guardian::factory()->pending()->create(['guardian_user_id' => $pending->id, 'minor_user_id' => $minor->id]);
    $this->actingAs($guardian)->get(ProfilePhoto::url($photo, $guardian))->assertOk();
    expect(ProfilePhoto::url($photo, $pending))->toBeNull();
    $expires = now()->addHour()->timestamp;
    $this->actingAs($pending)->get(route('media.photo', ['media' => $photo->id, 'expires' => $expires, 'token' => ProfilePhoto::token($photo, $pending, $expires)]))->assertForbidden();

    // PHP refused the file itself (over upload_max_filesize): "too big"; a cut JPEG or a broken PNG: "unreadable".
    $player = ppfPlayer();
    $tmp = tempnam(sys_get_temp_dir(), 'ppf');
    file_put_contents($tmp, ppfJpeg(300, 300));
    $this->actingAs($player)->post(route('passport.photo'), ['photo' => new UploadedFile($tmp, 'me.jpg', 'image/jpeg', UPLOAD_ERR_INI_SIZE, true)])
        ->assertSessionHasErrors(['photo' => 'passport.photo.errors.too_big']);
    @unlink($tmp);
    $jpeg = ppfJpeg(300, 300);
    ppfUpload($this, $player, ppfFile(substr($jpeg, 0, 120)))->assertSessionHasErrors(['photo' => 'passport.photo.errors.unreadable']);
    $png = imagecreatetruecolor(300, 300);
    imagefilledellipse($png, 150, 150, 200, 120, (int) imagecolorallocate($png, 10, 200, 90));
    ob_start();
    imagepng($png);
    $png = (string) ob_get_clean();
    $idat = strpos($png, 'IDAT') + 8;
    ppfUpload($this, $player, ppfFile(substr($png, 0, $idat).str_repeat("\x55", 40).substr($png, $idat + 40), 'me.png'))
        ->assertSessionHasErrors(['photo' => 'passport.photo.errors.unreadable']);

    // Stored completeness (For clubs and Compare players sort by it): +10 with a photo, back after Remove.
    $before = (int) $player->playerProfile->fresh()->completeness;
    ppfUpload($this, $player, ppfFile($jpeg))->assertSessionHasNoErrors();
    expect((int) $player->playerProfile->fresh()->completeness)->toBe(min(100, $before + 10));
    $this->actingAs($player)->delete(route('media.destroy', ProfilePhoto::of($player)))->assertSessionHasNoErrors();
    expect((int) $player->playerProfile->fresh()->completeness)->toBe($before);

    // A kept "Public" becomes "Verified clubs only" when public is no longer allowed (here: the date of birth was removed).
    ppfUpload($this, $player, ppfFile($jpeg))->assertSessionHasNoErrors();
    ProfilePhoto::of($player)->update(['visibility' => 'public']);
    $player->playerProfile->forceFill(['date_of_birth' => null])->save();
    ppfUpload($this, $player->fresh(), ppfFile($jpeg))->assertSessionHasNoErrors();
    expect(ProfilePhoto::of($player)->visibility)->toBe('verified_clubs');
});

it('offers only the types this server can read (B284)', function () {
    expect(ProfilePhoto::supportedMimes())->toBe(['image/jpeg', 'image/png', 'image/webp']); // the local PHP has GD with WebP
    $this->actingAs(ppfPlayer())->get(route('passport'))->assertInertia(fn (Assert $page) => $page->where('photo.accept', 'image/jpeg,image/png,image/webp'));
});
