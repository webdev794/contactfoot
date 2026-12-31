<?php

use App\Models\AuditLog;
use App\Models\PhotographerProfile;
use App\Models\PlayerProfile;
use App\Models\PortfolioItem;
use App\Models\User;
use App\Services\ProfilePhoto;
use Database\Seeders\DemoSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

// Network › Photographers › Portfolio (decisions.md 2026-12-31 "Photographers: portfolio"): a photographer adds up to 12
// photos of its own work (re-saved by the server, never a player under 18: confirmed for each photo), visitors see the
// public ones on the cards (PortfolioItem::publiclyVisible), the team hides one with a reason, erased with the account.

function pfPhotographer(string $studio = 'Studio Lagune Sport', array $profile = []): User
{
    $user = User::factory()->create(['role' => 'photographer', 'name' => 'Kwame '.$studio]);
    PhotographerProfile::create([
        'user_id' => $user->id, 'name' => $studio, 'city' => 'Abidjan', 'country' => 'CI',
        'services' => ['full_match'], 'listed' => true, ...$profile,
    ]);

    return $user->fresh();
}

function pfJpeg(int $w = 900, int $h = 600): string
{
    $img = imagecreatetruecolor($w, $h);
    imagefilledrectangle($img, 0, 0, intdiv($w, 2), $h, (int) imagecolorallocate($img, 30, 140, 60));
    ob_start();
    imagejpeg($img, null, 90);

    return (string) ob_get_clean();
}

function pfPng(int $w = 400, int $h = 300): string
{
    $img = imagecreatetruecolor($w, $h);
    ob_start();
    imagepng($img);

    return (string) ob_get_clean();
}

function pfFile(?string $bytes = null, string $name = 'match.jpg'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $bytes ?? pfJpeg());
}

function pfAdd($test, User $user, array $over = [])
{
    return $test->actingAs($user)->post(route('photographers.portfolio.store'), ['photo' => pfFile(), 'caption' => 'Derby day', 'no_minors' => '1', ...$over]);
}

function pfProps($test, ?User $user): array
{
    $out = null;
    ($user ? $test->actingAs($user) : $test)->get(route('photographers'))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $p->component('photographers/index');
            $out = $p->toArray()['props'];
        });

    return $out;
}

/** A stored photo row with its file, as an upload would leave it. */
function pfItem(User $user, array $over = []): PortfolioItem
{
    $path = PortfolioItem::FOLDER.'/'.$user->id.'/'.Str::random(20).'.jpg';
    Storage::disk('local')->put($path, pfJpeg());
    $item = new PortfolioItem(['caption' => $over['caption'] ?? null]);
    $item->user_id = $user->id;
    $item->file_path = $path;
    $item->no_minors_confirmed_at = now();
    foreach ($over as $k => $v) {
        $item->{$k} = $v;
    }
    $item->save();

    return $item;
}

it('lets a photographer add a photo: re-saved as a new JPEG with a small copy, shown on its card to guests', function () {
    $photographer = pfPhotographer();
    pfAdd($this, $photographer, ['caption' => "  Derby\u{202E}  day  "])->assertSessionHasNoErrors();

    $item = PortfolioItem::sole();
    $disk = Storage::disk('local');
    expect($item->user_id)->toBe($photographer->id)
        ->and($item->caption)->toBe('Derby day')
        ->and($item->no_minors_confirmed_at)->not->toBeNull()
        ->and($item->file_path)->toStartWith('portfolio/'.$photographer->id.'/')
        ->and($disk->exists($item->file_path))->toBeTrue()
        ->and($disk->exists(ProfilePhoto::smallPath($item->file_path)))->toBeTrue()
        ->and(getimagesizefromstring($disk->get($item->file_path))[2])->toBe(IMAGETYPE_JPEG)
        ->and(array_slice(getimagesizefromstring($disk->get(ProfilePhoto::smallPath($item->file_path))), 0, 2))->toBe([240, 160]);

    // The photographer's own list says it is public now.
    $own = pfProps($this, $photographer)['myPortfolio'];
    expect($own['items'])->toHaveCount(1)->and($own['items'][0]['public'])->toBeTrue()->and($own['max'])->toBe(12);

    // Guests see it on the card, never the stored path.
    auth()->logout();
    $card = collect(pfProps($this, null)['photographers'])->firstWhere('id', $photographer->id);
    expect($card['portfolio'])->toHaveCount(1)
        ->and($card['portfolio'][0])->toMatchArray(['id' => $item->id, 'caption' => 'Derby day'])
        ->and(json_encode($card))->not->toContain($item->file_path);
    $this->get($card['portfolio'][0]['url'])->assertOk()->assertHeader('Content-Type', 'image/jpeg')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->get($card['portfolio'][0]['thumb'])->assertOk();
    $this->get(route('photographers.portfolio.photo', ['item' => $item->id, 'size' => 'huge']))->assertNotFound();
});

it('accepts PNG and refuses wrong types (by the bytes), too small photos, a missing confirmation and long captions', function () {
    $photographer = pfPhotographer();
    pfAdd($this, $photographer, ['photo' => pfFile(pfPng(), 'shot.png')])->assertSessionHasNoErrors();

    // A text file named .jpg, a GIF: refused by their content.
    pfAdd($this, $photographer, ['photo' => pfFile('<?php echo 1; ?> not a picture', 'shot.jpg')])
        ->assertSessionHasErrors(['photo' => 'passport.photo.errors.format']);
    $gif = imagecreatetruecolor(300, 300);
    ob_start();
    imagegif($gif);
    pfAdd($this, $photographer, ['photo' => pfFile((string) ob_get_clean(), 'shot.jpg')])
        ->assertSessionHasErrors(['photo' => 'passport.photo.errors.format']);
    pfAdd($this, $photographer, ['photo' => pfFile(pfJpeg(120, 120))])->assertSessionHasErrors(['photo' => 'passport.photo.errors.too_small']);
    pfAdd($this, $photographer, ['photo' => null])->assertSessionHasErrors(['photo' => 'passport.photo.errors.required']);
    pfAdd($this, $photographer, ['no_minors' => '0'])->assertSessionHasErrors(['no_minors' => 'photographers.portfolio.errors.no_minors']);
    pfAdd($this, $photographer, ['no_minors' => null])->assertSessionHasErrors(['no_minors' => 'photographers.portfolio.errors.no_minors']);
    pfAdd($this, $photographer, ['caption' => str_repeat('a', 121)])->assertSessionHasErrors(['caption' => 'photographers.portfolio.errors.caption']);

    expect(PortfolioItem::count())->toBe(1)
        // Only the accepted photo and its small copy are on the disk.
        ->and(Storage::disk('local')->allFiles('portfolio'))->toHaveCount(2);
});

it('keeps at most 12 photos per photographer and needs a profile first', function () {
    $photographer = pfPhotographer();
    foreach (range(1, PortfolioItem::MAX_PER_PHOTOGRAPHER) as $_) {
        pfItem($photographer);
    }
    pfAdd($this, $photographer)->assertSessionHasErrors(['photo' => 'photographers.portfolio.errors.full']);
    expect(PortfolioItem::count())->toBe(12);
    // Another photographer's photos do not count.
    pfAdd($this, pfPhotographer('Other Studio'))->assertSessionHasNoErrors();

    $noProfile = User::factory()->create(['role' => 'photographer']);
    pfAdd($this, $noProfile)->assertSessionHasErrors(['photo' => 'photographers.portfolio.errors.no_profile']);
    expect(PortfolioItem::where('user_id', $noProfile->id)->exists())->toBeFalse();
});

it('refuses other accounts: guests, players, suspended photographers, and removing or hiding someone else\'s photo', function () {
    $photographer = pfPhotographer();
    $item = pfItem($photographer);
    $other = pfPhotographer('Other Studio');
    $player = PlayerProfile::factory()->aged(24)->create()->user;

    $this->post(route('photographers.portfolio.store'), ['photo' => pfFile(), 'no_minors' => '1'])->assertRedirect(route('login'));
    pfAdd($this, $player)->assertForbidden();
    $suspended = pfPhotographer('Suspended Studio');
    $suspended->forceFill(['status' => 'suspended'])->save();
    pfAdd($this, $suspended)->assertForbidden();

    $this->actingAs($other)->delete(route('photographers.portfolio.destroy', $item))->assertForbidden();
    $this->actingAs($player)->delete(route('photographers.portfolio.destroy', $item))->assertForbidden();
    // Only the team hides a photo.
    $this->actingAs($other)->post(route('photographers.portfolio.hide', $item), ['reason' => 'Shows a child'])->assertForbidden();
    $this->actingAs($photographer)->post(route('photographers.portfolio.hide', $item), ['reason' => 'Shows a child'])->assertForbidden();

    expect($item->fresh()->hidden_at)->toBeNull()->and(PortfolioItem::count())->toBe(1);
});

it('shows guests only public photos: a hidden, unconfirmed or suspended profile and a photo the team hid are never served', function () {
    $photographer = pfPhotographer();
    $item = pfItem($photographer);
    $admin = User::factory()->admin()->create();
    $guestSees = fn () => collect(pfProps($this, null)['photographers'])->firstWhere('id', $photographer->id)['portfolio'] ?? null;
    $url = route('photographers.portfolio.photo', $item);

    expect($guestSees())->toHaveCount(1);
    $this->get($url)->assertOk();

    // Profile hidden from the directory: no card, and the photo's address answers 404 to guests and other members.
    $photographer->photographerProfile->update(['listed' => false]);
    expect($guestSees())->toBeNull();
    $this->get($url)->assertNotFound();
    $this->actingAs(pfPhotographer('Other Studio'))->get($url)->assertNotFound();
    // The photographer and the team still see it.
    $this->actingAs($photographer)->get($url)->assertOk();
    $this->actingAs($admin)->get($url)->assertOk();
    expect(pfProps($this, $photographer)['myPortfolio']['items'][0]['public'])->toBeFalse();
    $photographer->photographerProfile->update(['listed' => true]);

    // Not confirmed by the team: the card stays (red badge), its photos do not.
    $photographer->photographerProfile->forceFill(['not_confirmed_at' => now()])->save();
    auth()->logout();
    expect($guestSees())->toBe([]);
    $this->get($url)->assertNotFound();
    $photographer->photographerProfile->forceFill(['not_confirmed_at' => null])->save();

    // Suspended photographer: out of the directory, photos too.
    $photographer->forceFill(['status' => 'suspended'])->save();
    $this->get($url)->assertNotFound();
    $photographer->forceFill(['status' => 'active'])->save();

    // A photo without the "no player under 18" confirmation is never public.
    $unconfirmed = pfItem($photographer, ['no_minors_confirmed_at' => null]);
    $this->get(route('photographers.portfolio.photo', $unconfirmed))->assertNotFound();
    expect($guestSees())->toHaveCount(1);
});

it('lets the team hide a photo with a reason and show it again, with audit rows; the photographer sees why', function () {
    $photographer = pfPhotographer();
    $item = pfItem($photographer);
    $admin = User::factory()->admin()->create();
    $url = route('photographers.portfolio.photo', $item);

    $this->actingAs($admin)->post(route('photographers.portfolio.hide', $item), ['reason' => ' x '])
        ->assertSessionHasErrors(['reason' => 'photographers.portfolio.errors.reason']);
    $this->actingAs($admin)->post(route('photographers.portfolio.hide', $item), ['reason' => 'A player under 18 is recognisable.'])
        ->assertSessionHasNoErrors();
    expect($item->fresh()->hidden_at)->not->toBeNull()
        ->and(AuditLog::where('action', 'portfolio.hidden')->where('target_id', $item->id)->exists())->toBeTrue();

    // The team still sees it on the card, marked hidden, with the reason; guests don't.
    $card = collect(pfProps($this, $admin)['photographers'])->firstWhere('id', $photographer->id);
    expect($card['portfolio'][0])->toMatchArray(['hidden' => true, 'hidden_reason' => 'A player under 18 is recognisable.']);
    auth()->logout();
    expect(collect(pfProps($this, null)['photographers'])->firstWhere('id', $photographer->id)['portfolio'])->toBe([]);
    $this->get($url)->assertNotFound();
    // The photographer sees it with the reason, never who hid it.
    $own = pfProps($this, $photographer)['myPortfolio']['items'][0];
    expect($own)->toMatchArray(['hidden' => true, 'public' => false, 'hidden_reason' => 'A player under 18 is recognisable.'])
        ->and($own)->not->toHaveKey('hidden_by');

    $this->actingAs($admin)->post(route('photographers.portfolio.show', $item))->assertSessionHasNoErrors();
    expect($item->fresh()->hidden_at)->toBeNull()
        ->and(AuditLog::where('action', 'portfolio.shown')->exists())->toBeTrue();
    auth()->logout();
    $this->get($url)->assertOk();
});

it('lets the photographer remove a photo with its files', function () {
    $photographer = pfPhotographer();
    pfAdd($this, $photographer)->assertSessionHasNoErrors();
    $item = PortfolioItem::sole();
    $files = [$item->file_path, ProfilePhoto::smallPath($item->file_path)];

    $this->actingAs($photographer)->delete(route('photographers.portfolio.destroy', $item))->assertRedirect();
    expect(PortfolioItem::count())->toBe(0)
        ->and(Storage::disk('local')->exists($files[0]))->toBeFalse()
        ->and(Storage::disk('local')->exists($files[1]))->toBeFalse();
    $this->get(route('photographers.portfolio.photo', $item->id))->assertNotFound();
});

it('puts the portfolio in "copy my data" without the stored path, and erases the photos with the account', function () {
    $photographer = pfPhotographer();
    pfAdd($this, $photographer)->assertSessionHasNoErrors();
    $item = PortfolioItem::sole();

    $export = $this->actingAs($photographer)->getJson(route('account.export'))->assertOk()
        ->assertJsonPath('portfolioItems.0.caption', 'Derby day')
        ->json();
    expect(json_encode($export))->not->toContain($item->file_path)
        ->and($export['portfolioItems'][0])->not->toHaveKey('hidden_by');

    $photographer->delete();
    expect(PortfolioItem::count())->toBe(0)
        ->and(Storage::disk('local')->allFiles('portfolio'))->toBe([]);
});

it('seeds four drawn demo photos for Studio Lagune Sport once, and keeps the photographer\'s removals', function () {
    $this->seed(DemoSeeder::class);
    $main = User::where('email', 'photographer@example.com')->first();
    expect($main->portfolioItems()->count())->toBe(4)
        ->and(PortfolioItem::publiclyVisible()->where('user_id', $main->id)->count())->toBe(4)
        ->and(AuditLog::where('action', DemoSeeder::PORTFOLIO_SEEDED_ACTION)->count())->toBe(1);
    foreach ($main->portfolioItems as $item) {
        expect(Storage::disk('local')->exists($item->file_path))->toBeTrue()
            ->and(Storage::disk('local')->exists(ProfilePhoto::smallPath($item->file_path)))->toBeTrue()
            ->and($item->caption)->toContain('(example)');
    }

    $main->portfolioItems()->first()->delete();
    $this->seed(DemoSeeder::class);
    expect($main->portfolioItems()->count())->toBe(3);
});

it('has every portfolio text in all 8 languages, read from the component and the controller', function () {
    $dir = base_path('../packages/shared/src/i18n/locales');
    $source = file_get_contents(resource_path('js/components/photographers/portfolio.tsx'))
        .file_get_contents(app_path('Http/Controllers/PhotographerPortfolioController.php'));
    preg_match_all("/'((?:photographers|passport)(?:\\.[a-z_]+)+)'/", $source, $m);
    // Route names are not texts.
    $keys = array_values(array_diff(array_unique($m[1]), [
        'photographers.portfolio.store', 'photographers.portfolio.destroy', 'photographers.portfolio.photo',
        'photographers.portfolio.hide', 'photographers.portfolio.show',
    ]));
    expect(count($keys))->toBeGreaterThan(25);
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $messages = json_decode(file_get_contents("$dir/$lang.json"), true);
        expect(array_values(array_filter($keys, fn ($k) => ! isset($messages[$k]))))->toBe([], "$lang is missing keys");
        expect($messages['photographers.portfolio.photo_n'])->toContain('{n}')->toContain('{total}');
        expect($messages['photographers.portfolio.report_subject'])->toContain('{name}')->toContain('{id}');
    }
});

it('fills Protect\'s report form as inappropriate content from "Report this photo"', function () {
    expect(file_get_contents(resource_path('js/components/photographers/portfolio.tsx')))
        ->toContain("t('photographers.portfolio.report_subject', { name, id: photo.id }))}&type=inappropriate_content");
    $this->get(route('protect', ['report' => 'Studio Lagune Sport: portfolio photo #3', 'type' => 'inappropriate_content']))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('prefill', 'Studio Lagune Sport: portfolio photo #3')->where('prefillType', 'inappropriate_content'));
});
