<?php

use App\Models\Application;
use App\Models\Club;
use App\Models\CoachProfile;
use App\Models\Media;
use App\Models\Offer;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Services\Video\VideoStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');
    config(['video.driver' => 'local', 'video.local.disk' => 'local', 'video.local.max_mb' => 100, 'video.max_per_user' => 20]);
});

function vsPlayer(int $age = 21): User
{
    return PlayerProfile::factory()->aged($age)->create(['position' => 'striker'])->user->fresh();
}

/** A small file whose CONTENT is a real MP4 (or QuickTime) header, so finfo reads the real type. */
function vsVideo(string $name = 'match.mp4', string $brand = 'mp42'): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'vs');
    $head = $brand === 'qt' ? "\x00\x00\x00\x14ftypqt  \x00\x00\x00\x00qt  " : "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom";
    file_put_contents($path, $head.str_repeat("\x00", 4096));

    return new UploadedFile($path, $name, null, null, true);
}

function vsUpload($test, User $user, array $over = [])
{
    return $test->actingAs($user)->post(route('video_studio.store'), array_merge([
        'video' => vsVideo(),
        'title' => 'Final vs ASEC',
        'category' => 'full_match',
        'visibility' => 'verified_clubs',
        'seconds' => 125,
    ], $over));
}

function vsProps($test, ?User $user): array
{
    $out = null;
    ($user ? $test->actingAs($user) : $test)->get(route('video_studio'))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $p->component('video-studio/index');
            $out = $p->toArray()['props'];
        });

    return $out;
}

it('renders Video studio instead of coming soon, per role', function (?string $role, string $mode) {
    $user = match ($role) {
        null => null,
        'player' => vsPlayer(),
        'coach' => CoachProfile::factory()->create()->user->fresh(),
        default => User::factory()->role($role)->create(),
    };
    $props = vsProps($this, $user);
    expect($props['mode'])->toBe($mode)
        ->and($props['upload']['maxMb'])->toBeGreaterThan(0)
        ->and($props['upload']['accept'])->toContain('video/mp4');
})->with([
    'guest' => [null, 'guest'],
    'player' => ['player', 'owner'],
    'coach' => ['coach', 'owner'],
    'club' => ['club', 'other'],
    'scout' => ['scout', 'other'],
]);

it('uploads a video to the private disk and lists only the owner\'s videos with a watch link', function () {
    $user = vsPlayer();
    Media::factory()->create(); // someone else's

    vsUpload($this, $user)->assertRedirect()->assertSessionHasNoErrors();

    $media = Media::where('user_id', $user->id)->sole();
    expect($media->kind)->toBe('video')
        ->and($media->video_uid)->toBeNull()
        ->and($media->title)->toBe('Final vs ASEC')
        ->and($media->duration_seconds)->toBe(125)
        ->and($media->file_path)->toStartWith('videos/'.$user->id.'/')
        ->and($media->file_path)->toEndWith('.mp4');
    Storage::disk('local')->assertExists($media->file_path);
    expect(Storage::disk('public')->allFiles())->toBe([]);

    $props = vsProps($this, $user);
    expect($props['videos'])->toHaveCount(1)
        ->and($props['videos'][0]['id'])->toBe($media->id)
        ->and($props['videos'][0]['url'])->toContain('/media/'.$media->id.'/stream?')
        ->and($props['videos'][0]['url'])->toContain('token=');
});

it('stores MOV uploads with the extension of their real type', function () {
    $user = vsPlayer();
    vsUpload($this, $user, ['video' => vsVideo('clip.MOV', 'qt')])->assertSessionHasNoErrors();
    expect(Media::where('user_id', $user->id)->sole()->file_path)->toEndWith('.mov');
});

it('refuses a file that is not really a video, whatever its name', function () {
    $user = vsPlayer();
    $path = tempnam(sys_get_temp_dir(), 'vs');
    file_put_contents($path, '<?php echo "not a video";');

    vsUpload($this, $user, ['video' => new UploadedFile($path, 'evil.mp4', 'video/mp4', null, true)])
        ->assertSessionHasErrors(['video' => 'video_studio.errors.format']);
    expect(Media::count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('refuses videos over the configured size limit and when the account is full', function () {
    $user = vsPlayer();
    config(['video.local.max_mb' => 1]);
    vsUpload($this, $user, ['video' => UploadedFile::fake()->create('big.mp4', 2048, 'video/mp4')])
        ->assertSessionHasErrors(['video' => 'video_studio.errors.too_big']);

    config(['video.local.max_mb' => 100, 'video.max_per_user' => 1]);
    Media::factory()->create(['user_id' => $user->id]);
    vsUpload($this, $user)->assertSessionHasErrors(['video' => 'video_studio.errors.too_many']);
    expect(Media::where('user_id', $user->id)->count())->toBe(1);
});

it('reports when PHP allows less than the site limit', function () {
    expect(VideoStorage::iniBytes('40M'))->toBe(40 * 1024 * 1024)
        ->and(VideoStorage::iniBytes('1G'))->toBe(1024 ** 3)
        ->and(VideoStorage::iniBytes('0'))->toBe(0);

    $php = VideoStorage::phpUploadLimit();
    config(['video.local.max_mb' => 100000]);
    $props = vsProps($this, vsPlayer());
    expect($props['upload']['phpLower'])->toBe($php !== null)
        ->and($props['upload']['maxBytes'])->toBe($php ?? 100000 * 1048576);

    // B37: room is left for the other form fields, so a file at the limit never makes PHP refuse the request
    $post = VideoStorage::iniBytes((string) ini_get('post_max_size'));
    if ($post > 0) {
        expect($php)->toBeLessThanOrEqual($post - 65536);
    }
});

it('lets only players and coaches upload', function () {
    $this->actingAs(User::factory()->club()->create())->post(route('video_studio.store'), ['video' => vsVideo(), 'visibility' => 'verified_clubs'])->assertForbidden();
    auth()->logout();
    $this->post(route('video_studio.store'), ['video' => vsVideo(), 'visibility' => 'verified_clubs'])->assertRedirect(route('login'));

    $coach = CoachProfile::factory()->create()->user->fresh();
    vsUpload($this, $coach)->assertSessionHasNoErrors();
    expect(Media::where('user_id', $coach->id)->count())->toBe(1);
});

it('refuses uploads while the Cloudflare driver is selected (not set up yet)', function () {
    config(['video.driver' => 'cloudflare']);
    $user = vsPlayer();
    expect(vsProps($this, $user)['upload']['available'])->toBeFalse();
    vsUpload($this, $user)->assertSessionHasErrors(['video' => 'video_studio.errors.unavailable']);
    expect(Media::count())->toBe(0);
});

it('never lets a minor or a player without a date of birth make a video public', function () {
    $minor = vsPlayer(16);
    vsUpload($this, $minor, ['visibility' => 'public'])->assertSessionHasErrors(['visibility' => 'video_studio.errors.public_minor']);
    expect(vsProps($this, $minor)['publicBlock'])->toBe('minor');

    $noDob = PlayerProfile::factory()->create(['date_of_birth' => null])->user->fresh();
    vsUpload($this, $noDob, ['visibility' => 'public'])->assertSessionHasErrors(['visibility' => 'video_studio.errors.public_no_dob']);
    vsUpload($this, $noDob)->assertSessionHasNoErrors();
    $media = Media::where('user_id', $noDob->id)->sole();
    $this->patch(route('media.update', $media), ['visibility' => 'public'])->assertSessionHasErrors(['visibility' => 'video_studio.errors.public_no_dob']);
    expect($media->fresh()->visibility)->toBe('verified_clubs');

    $adult = vsPlayer(25);
    vsUpload($this, $adult, ['visibility' => 'public'])->assertSessionHasNoErrors();
    expect(Media::where('user_id', $adult->id)->sole()->isPublic())->toBeTrue();
});

it('changes title, category and visibility of own media only (studio and passport)', function () {
    $user = vsPlayer();
    $video = Media::factory()->verifiedClubsOnly()->create(['user_id' => $user->id]);
    $photo = Media::factory()->photo()->verifiedClubsOnly()->create(['user_id' => $user->id]);
    $other = Media::factory()->verifiedClubsOnly()->create();

    $this->actingAs($user)->patch(route('media.update', $video), ['title' => ' Best goals ', 'category' => 'skills', 'visibility' => 'public'])
        ->assertSessionHasNoErrors();
    expect($video->fresh())->title->toBe('Best goals')->category->toBe('skills')->visibility->toBe('public');

    $this->patch(route('media.update', $photo), ['visibility' => 'public'])->assertSessionHasNoErrors();
    expect($photo->fresh()->visibility)->toBe('public');

    $this->patch(route('media.update', $video), ['category' => 'portrait'])->assertSessionHasErrors('category');
    $this->patch(route('media.update', $other), ['visibility' => 'public'])->assertForbidden();
    expect($other->fresh()->visibility)->toBe('verified_clubs');
});

it('deletes own media with its file; applications keep going without the video', function () {
    $user = vsPlayer();
    vsUpload($this, $user)->assertSessionHasNoErrors();
    $media = Media::where('user_id', $user->id)->sole();
    $offer = Offer::factory()->published()->create();
    $application = Application::submit($user, $offer, 'Hello', $media);
    $other = Media::factory()->create();

    $this->actingAs($user)->delete(route('media.destroy', $other))->assertForbidden();
    $this->delete(route('media.destroy', $media))->assertRedirect();

    expect(Media::find($media->id))->toBeNull()
        ->and($application->fresh()->media_id)->toBeNull();
    Storage::disk('local')->assertMissing($media->file_path);
});

it('removes uploaded files when the account is erased', function () {
    $user = vsPlayer();
    vsUpload($this, $user)->assertSessionHasNoErrors();
    $path = Media::where('user_id', $user->id)->sole()->file_path;

    $user->delete();
    Storage::disk('local')->assertMissing($path);
});

it('streams a video only with a valid, unexpired link and only to people allowed to see it', function () {
    $owner = vsPlayer(16); // a minor: never public
    vsUpload($this, $owner)->assertSessionHasNoErrors();
    $media = Media::where('user_id', $owner->id)->sole();
    $storage = app(VideoStorage::class);

    $url = $storage->watchUrl($media, $owner);
    $this->actingAs($owner)->get($url)->assertOk()->assertHeader('Content-Type', 'video/mp4');

    // Range requests (seeking, iPhone playback)
    $this->withHeaders(['Range' => 'bytes=0-9'])->get($url)->assertStatus(206);
    $this->flushHeaders();

    // Tampered or expired links
    $this->get(route('media.stream', ['media' => $media->id, 'expires' => now()->addHour()->getTimestamp(), 'token' => 'x']))->assertForbidden();
    $this->travel(2)->hours();
    $this->get($url)->assertForbidden();
    $this->travelBack();

    // A link is bound to its viewer: someone else's copy does not work.
    $stranger = User::factory()->role('scout')->create();
    $this->actingAs($stranger)->get($url)->assertForbidden();
    $this->actingAs($stranger)->get($storage->watchUrl($media, $stranger))->assertForbidden(); // policy: not allowed

    // Member of a verified club: allowed (verified_clubs media)
    $clubUser = User::factory()->club()->create();
    Club::factory()->verified()->create()->members()->attach($clubUser->id);
    $this->actingAs($clubUser)->get($storage->watchUrl($media, $clubUser))->assertOk();

    // Guest: a minor's video is never public
    auth()->logout();
    $this->get($storage->watchUrl($media, null))->assertForbidden();
});

it('lets guests watch an adult\'s public video, never one of a player without a date of birth', function () {
    $adult = vsPlayer(25);
    vsUpload($this, $adult, ['visibility' => 'public'])->assertSessionHasNoErrors();
    $media = Media::where('user_id', $adult->id)->sole();
    auth()->logout();
    $storage = app(VideoStorage::class);
    $this->get($storage->watchUrl($media, null))->assertOk();

    // Date of birth removed directly in the database (cannot be done on the site): no longer public.
    PlayerProfile::where('user_id', $adult->id)->update(['date_of_birth' => null]);
    $this->get($storage->watchUrl($media->fresh(), null))->assertForbidden();
});

it('shows change visibility and delete on My passport (no more coming soon there)', function () {
    $user = vsPlayer();
    Media::factory()->create(['user_id' => $user->id]);
    $this->actingAs($user)->get(route('passport'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('passport/index')->has('media', 1));
    $this->patch(route('media.update', Media::where('user_id', $user->id)->sole()), ['visibility' => 'verified_clubs'])->assertSessionHasNoErrors();
});
