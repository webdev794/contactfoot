<?php

use App\Models\Media;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Services\Video\VideoStorage;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

// Data saver (decisions.md 2026-12-30): the account's choice (auto / on / off) saved on the server, shown to its owner
// only (shared prop `dataSaver`, "Copy my data"), and every video page sends url + low_url + size (VideoStorage::playback)
// for the shared player (resources/js/components/media/saver-video.tsx; rule in packages/shared/src/dataSaver.ts).

beforeEach(function () {
    Storage::fake('local');
    config(['video.driver' => 'local', 'video.local.disk' => 'local']);
});

function dsLocalVideo(User $owner, int $bytes = 3000, string $visibility = 'verified_clubs'): Media
{
    $path = 'videos/'.$owner->id.'/clip.mp4';
    Storage::disk('local')->put($path, str_repeat("\x00", $bytes));

    return Media::create(['user_id' => $owner->id, 'kind' => 'video', 'file_path' => $path, 'title' => 'Clip',
        'category' => 'highlights', 'visibility' => $visibility]);
}

it('shares the account\'s own choice on every page, null for guests', function () {
    $this->get(route('home'))->assertInertia(fn (Assert $p) => $p->where('dataSaver', null));

    $user = User::factory()->create();
    expect($user->fresh()->data_saver)->toBe('auto');
    $this->actingAs($user)->get(route('passport'))->assertInertia(fn (Assert $p) => $p->where('dataSaver', 'auto'));
});

it('saves the choice for every account type and shows it on the next page', function (string $role) {
    $user = User::factory()->role($role)->create();
    foreach (['on', 'off', 'auto'] as $choice) {
        $this->actingAs($user)->from(route('passport'))->patch(route('data-saver.update'), ['data_saver' => $choice])
            ->assertRedirect(route('passport'))->assertSessionHasNoErrors();
        expect($user->fresh()->data_saver)->toBe($choice);
        $this->actingAs($user->fresh())->get(route('appearance'))->assertInertia(fn (Assert $p) => $p->where('dataSaver', $choice));
    }
})->with(['player', 'coach', 'club', 'scout', 'admin']);

it('refuses other values and guests', function () {
    $user = User::factory()->create();
    foreach (['', 'max', 'ON', 1, null] as $bad) {
        $this->actingAs($user)->patch(route('data-saver.update'), ['data_saver' => $bad])->assertSessionHasErrors('data_saver');
    }
    $this->actingAs($user)->patch(route('data-saver.update'), [])->assertSessionHasErrors('data_saver');
    expect($user->fresh()->data_saver)->toBe('auto');

    auth()->forgetGuards();
    $this->patch(route('data-saver.update'), ['data_saver' => 'on'])->assertRedirect(route('login'));
});

it('changes only the signed-in account, whatever ids are sent', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $this->actingAs($user)->patch(route('data-saver.update'), ['data_saver' => 'on', 'user_id' => $other->id, 'id' => $other->id])
        ->assertSessionHasNoErrors();
    expect($user->fresh()->data_saver)->toBe('on')->and($other->fresh()->data_saver)->toBe('auto');
});

it('shows the choice to its owner only: hidden from every serialized user, kept in "Copy my data"', function () {
    $user = User::factory()->create();
    $user->data_saver = 'on';
    $user->save();

    expect($user->fresh()->toArray())->not->toHaveKey('data_saver');
    // The page's auth.user never carries it (only the owner's own `dataSaver` prop does).
    $this->actingAs($user)->get(route('passport'))->assertInertia(fn (Assert $p) => $p->where('dataSaver', 'on')
        ->where('auth.user', fn ($u) => ! array_key_exists('data_saver', $u->all())));

    $export = $this->actingAs($user)->get(route('account.export'))->assertOk()->json();
    expect($export['user']['data_saver'])->toBe('on');
});

it('has its own limiter', function () {
    expect(collect(Route::getRoutes()->getByName('data-saver.update')->gatherMiddleware()))->toContain('throttle:data-saver');
    $user = User::factory()->create();
    RateLimiter::clear('data-saver-m:'.$user->id);
    for ($i = 0; $i < 20; $i++) {
        $this->actingAs($user)->patch(route('data-saver.update'), ['data_saver' => $i % 2 ? 'on' : 'off'])->assertRedirect();
    }
    $this->actingAs($user)->patch(route('data-saver.update'), ['data_saver' => 'on'])->assertStatus(429);
});

it('gives each video its link, no low-quality link (one file on our server) and its size', function () {
    $owner = User::factory()->create();
    $media = dsLocalVideo($owner, 3000);
    $play = app(VideoStorage::class)->playback($media, $owner);
    expect($play['url'])->toContain('/media/'.$media->id.'/stream?')
        ->and($play['low_url'])->toBeNull()
        ->and($play['size'])->toBe(3000);

    // A Cloudflare video (driver not set up yet) and nothing: no link, no size.
    $cloud = Media::factory()->create(['user_id' => $owner->id]);
    expect(app(VideoStorage::class)->playback($cloud, $owner))->toBe(['url' => null, 'low_url' => null, 'size' => null])
        ->and(app(VideoStorage::class)->playback(null, $owner))->toBe(['url' => null, 'low_url' => null, 'size' => null]);

    // A file that is gone: still the link (the player shows its error), no size.
    Storage::disk('local')->delete($media->file_path);
    expect(app(VideoStorage::class)->playback($media, $owner)['size'])->toBeNull();
});

it('passes url, low_url and size on Video studio and the public player card', function () {
    $p = PlayerProfile::factory()->aged(24)->create(['name' => 'Saver Player', 'position' => 'striker']);
    $media = dsLocalVideo($p->user, 4096, 'public');

    $this->actingAs($p->user)->get(route('video_studio'))->assertInertia(fn (Assert $page) => $page
        ->where('videos.0.id', $media->id)
        ->where('videos.0.size', 4096)
        ->where('videos.0.low_url', null)
        ->where('videos.0.url', fn ($url) => str_contains((string) $url, '/media/'.$media->id.'/stream?')));

    $this->actingAs($p->user)->post(route('passport.card.share'))->assertSessionHasNoErrors();
    $token = (string) $p->fresh()->card_token;
    auth()->forgetGuards();
    $this->get(route('card.show', ['token' => $token]))->assertInertia(fn (Assert $page) => $page
        ->where('dataSaver', null)
        ->where('card.videos.0.size', 4096)
        ->where('card.videos.0.low_url', null)
        ->where('card.videos.0', fn ($v) => array_keys($v->all()) === ['title', 'category', 'seconds', 'url', 'low_url', 'size']));
});

it('ships the small Home poster the data saver uses', function () {
    $small = public_path('images/home-poster-small.webp');
    expect(is_file($small))->toBeTrue()
        ->and(filesize($small))->toBeLessThan(filesize(public_path('images/home-poster.webp')) / 2);
});
