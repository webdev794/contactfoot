<?php

use App\Models\AuditLog;
use App\Models\CareerEntry;
use App\Models\Club;
use App\Models\Media;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Models\ValueSetting;
use App\Services\Codes;
use Database\Seeders\DemoSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

// Shareable player card (decisions.md 2026-12-28): a player 18 or over shares a public link /card/{token} from My passport
// (new link, sharing off); the public card shows only the player's public facts, with Open Graph tags and noindex; 404 for
// a link that is off, replaced, of a suspended or deleted account or of someone under 18.

function pcPlayer(int $age = 24, array $profile = []): PlayerProfile
{
    return PlayerProfile::factory()->aged($age)->create([
        'name' => 'Yaya Card', 'position' => 'striker', 'strong_foot' => 'right', 'height_cm' => 181,
        'origin_country' => 'CI', 'residence_country' => 'SN', 'current_club' => 'AS Lagune', ...$profile,
    ]);
}

/** Turns sharing on as the player and returns the token. */
function pcShare($test, PlayerProfile $p): string
{
    $test->actingAs($p->user)->post(route('passport.card.share'))->assertSessionHasNoErrors();
    auth()->forgetGuards();

    return (string) $p->fresh()->card_token;
}

function pcPassportCard($test, User $user): ?array
{
    $out = null;
    $test->actingAs($user->fresh())->get(route('passport'))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $out = $p->toArray()['props']['card'];
        });

    return $out;
}

it('lets an adult player share a card, make a new link and turn sharing off', function () {
    $p = pcPlayer();
    expect(pcPassportCard($this, $p->user))->toBe(['block' => null, 'url' => null, 'since' => null]);

    $token = pcShare($this, $p);
    expect($token)->toMatch('/^[A-Za-z0-9]{32}$/');
    $card = pcPassportCard($this, $p->user);
    expect($card['url'])->toBe(route('card.show', ['token' => $token]))->and($card['since'])->toBe(today()->toDateString());
    // Turning it on again keeps the same link.
    $this->actingAs($p->user)->post(route('passport.card.share'))->assertSessionHasNoErrors();
    expect($p->fresh()->card_token)->toBe($token);

    auth()->forgetGuards();
    $this->get(route('card.show', ['token' => $token]))->assertOk();

    // A new link: the old one stops at once.
    $this->actingAs($p->user)->post(route('passport.card.renew'))->assertSessionHasNoErrors();
    $new = (string) $p->fresh()->card_token;
    expect($new)->not->toBe($token)->toHaveLength(32);
    auth()->forgetGuards();
    $this->get(route('card.show', ['token' => $token]))->assertNotFound();
    $this->get(route('card.show', ['token' => $new]))->assertOk();

    // Sharing off: the link stops at once.
    $this->actingAs($p->user)->delete(route('passport.card.stop'))->assertSessionHasNoErrors();
    expect($p->fresh()->card_token)->toBeNull()->and(pcPassportCard($this, $p->user)['url'])->toBeNull();
    auth()->forgetGuards();
    $this->get(route('card.show', ['token' => $new]))->assertNotFound();
});

it('answers 404 for unknown, malformed or look-alike tokens', function () {
    $token = pcShare($this, pcPlayer());
    foreach ([strtolower($token), strtoupper($token)] as $lookAlike) {
        if ($lookAlike !== $token) {
            $this->get('/card/'.$lookAlike)->assertNotFound();
        }
    }
    $this->get('/card/'.substr($token, 0, 31))->assertNotFound();
    $this->get('/card/'.$token.'x')->assertNotFound();
    $this->get('/card/'.str_repeat('Z', 32))->assertNotFound();
});

it('never offers a card to under-18s or players without a date of birth, and a token of someone now under 18 is 404', function () {
    $minor = pcPlayer(16);
    expect(pcPassportCard($this, $minor->user))->toBe(['block' => 'minor', 'url' => null, 'since' => null]);
    $this->actingAs($minor->user)->post(route('passport.card.share'))->assertSessionHasErrors(['card' => 'player_card.errors.minor']);
    $this->actingAs($minor->user)->post(route('passport.card.renew'))->assertSessionHasErrors(['card' => 'player_card.errors.minor']);
    expect($minor->fresh()->card_token)->toBeNull();

    $noDob = pcPlayer(24, ['date_of_birth' => null]);
    expect(pcPassportCard($this, $noDob->user)['block'])->toBe('no_dob');
    $this->actingAs($noDob->user)->post(route('passport.card.share'))->assertSessionHasErrors(['card' => 'player_card.errors.no_dob']);

    $noProfile = User::factory()->create(['role' => 'player']);
    expect(pcPassportCard($this, $noProfile)['block'])->toBe('no_profile');
    $this->actingAs($noProfile)->post(route('passport.card.share'))->assertSessionHasErrors(['card' => 'player_card.errors.no_profile']);

    // Coaches, clubs and guests have no card.
    $this->actingAs(User::factory()->coach()->create())->post(route('passport.card.share'))->assertForbidden();
    auth()->forgetGuards();
    $this->post(route('passport.card.share'))->assertRedirect();

    // A token whose owner is now under 18 (date of birth changed in the database): 404 at read time.
    $adult = pcPlayer(25);
    $token = pcShare($this, $adult);
    PlayerProfile::whereKey($adult->id)->update(['date_of_birth' => now()->subYears(17)->toDateString()]);
    $this->get(route('card.show', ['token' => $token]))->assertNotFound();
    // ... and a passport saved under 18 turns sharing off for good.
    $adult->refresh()->save();
    expect($adult->fresh()->card_token)->toBeNull();
});

it('answers 404 while the account is suspended and after the account is deleted (the token goes with it)', function () {
    $p = pcPlayer();
    $token = pcShare($this, $p);
    $p->user->forceFill(['status' => 'suspended'])->save();
    $this->get(route('card.show', ['token' => $token]))->assertNotFound();
    expect(pcPassportCard($this, $p->user->fresh())['block'])->toBe('suspended');
    $this->actingAs($p->user->fresh())->post(route('passport.card.renew'))->assertForbidden();
    // Sharing off is still allowed.
    $p->user->forceFill(['status' => 'active'])->save();
    auth()->forgetGuards();
    $this->get(route('card.show', ['token' => $token]))->assertOk();

    $this->actingAs($p->user->fresh())->delete(route('profile.destroy'), ['password' => 'password'])->assertSessionHasNoErrors();
    expect(PlayerProfile::where('card_token', $token)->exists())->toBeFalse();
    auth()->forgetGuards();
    $this->get(route('card.show', ['token' => $token]))->assertNotFound();
});

it('shows only public facts: no private field, private media, value, guardian or contract data in the HTML or props', function () {
    $p = pcPlayer(24, ['bio' => 'Secret bio text', 'video_url' => 'https://example.org/private-video']);
    $user = $p->user;
    $user->forceFill(['phone' => '+221770000001'])->save();
    Media::factory()->create(['user_id' => $user->id, 'title' => 'Public highlights reel', 'visibility' => 'public']);
    Media::factory()->verifiedClubsOnly()->create(['user_id' => $user->id, 'title' => 'Private clubs-only video']);
    ValueSetting::create(['user_id' => $user->id, 'contract_months' => 7, 'contract_visible_to_clubs' => true, 'league_level' => 'african_top_flight']);
    $entry = CareerEntry::create(['player_profile_id' => $p->id, 'year' => 2025, 'season' => '2025/26', 'type' => 'season',
        'club_name' => 'AS Lagune', 'title' => 'Top scorer', 'matches' => 20, 'goals' => 9, 'assists' => 3]);
    $entry->setVerificationLevel('trial_day');
    $token = pcShare($this, $p);

    $response = $this->get(route('card.show', ['token' => $token]))->assertOk();
    $html = $response->getContent();
    foreach ([$user->email, '+221770000001', $p->date_of_birth->toDateString(), 'Secret bio text', 'private-video',
        'Private clubs-only video'] as $private) {
        expect($html)->not->toContain($private);
    }
    // The page's data (the HTML also lists the site's route names, e.g. guardian.*): no value, contract, guardian or ids.
    preg_match('/data-page="([^"]*)"/', $html, $m);
    $data = html_entity_decode($m[1] ?? '');
    expect($data)->toContain('Yaya Card');
    foreach (['contract', 'league_level', 'estimated', 'guardian', 'user_id', '"id"', 'date_of_birth', 'email', 'phone', 'bio'] as $private) {
        expect($data)->not->toContain($private);
    }
    $response->assertInertia(fn (Assert $page) => $page->component('card/show')
        ->where('viewer', ['kind' => 'guest'])
        ->where('card.name', 'Yaya Card')
        ->where('card.position', 'striker')
        ->where('card.age_group', ['from' => 24, 'to' => 26])
        ->where('card.current_club', 'AS Lagune')
        ->where('card.photo', null)
        ->has('card.videos', 1)
        ->where('card.videos.0.title', 'Public highlights reel')
        ->where('card.career.0.level', 'trial_day')
        ->where('card.career.0.club_name', 'AS Lagune')
        ->where('card', fn ($card) => array_keys($card->all()) === ['name', 'photo', 'position', 'strong_foot', 'height_cm',
            'origin_country', 'second_nationality', 'residence_country', 'age_group', 'current_club', 'completeness',
            'career', 'career_total', 'videos']));
});

it('shows a public photo only when it is public by the Media rules', function () {
    Storage::fake('local');
    $p = pcPlayer();
    $token = pcShare($this, $p);
    $private = Media::factory()->photo()->verifiedClubsOnly()->create(['user_id' => $p->user_id]);
    Storage::disk('local')->put($private->file_path, UploadedFile::fake()->image('p.jpg')->getContent());
    $this->get(route('card.photo', ['token' => $token]))->assertNotFound();
    $this->get(route('card.show', ['token' => $token]))
        ->assertInertia(fn (Assert $page) => $page->where('card.photo', null))
        ->assertSee('<meta property="og:image" content="'.url('images/contactfoot-card.png').'">', false);

    $public = Media::factory()->photo()->create(['user_id' => $p->user_id]);
    Storage::disk('local')->put($public->file_path, UploadedFile::fake()->image('q.jpg')->getContent());
    $photo = route('card.photo', ['token' => $token, 'v' => $public->id]);
    $this->get(route('card.show', ['token' => $token]))
        ->assertInertia(fn (Assert $page) => $page->where('card.photo', $photo))
        ->assertSee('<meta property="og:image" content="'.e($photo).'">', false);
    $this->get($photo)->assertOk();

    // Turning sharing off closes the photo too.
    $this->actingAs($p->user)->delete(route('passport.card.stop'));
    auth()->forgetGuards();
    $this->get($photo)->assertNotFound();
});

it('has Open Graph tags in the preview language and noindex', function () {
    $p = pcPlayer();
    $p->user->forceFill(['language' => 'en'])->save();
    $token = pcShare($this, $p);
    $url = route('card.show', ['token' => $token]);

    $this->withHeader('Accept-Language', 'en')->get($url)->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
        ->assertSee('<meta name="robots" content="noindex, nofollow">', false)
        ->assertSee('<meta property="og:title" content="Yaya Card – Striker">', false)
        ->assertSee('<meta property="og:description" content="AS Lagune · Côte d’Ivoire">', false)
        ->assertSee('<meta property="og:url" content="'.e($url).'">', false)
        ->assertSee('<title inertia>Yaya Card – Striker</title>', false);

    $this->get($url.'?lang=fr')->assertSee('<meta property="og:title" content="Yaya Card – Attaquant">', false);

    // No club and no country: the default description. Other pages have no Open Graph tags.
    $bare = pcPlayer(30, ['current_club' => null, 'origin_country' => null, 'residence_country' => null, 'position' => null]);
    $bare->user->forceFill(['language' => 'en'])->save();
    $this->withHeader('Accept-Language', 'en')->get(route('card.show', ['token' => pcShare($this, $bare)]))
        ->assertSee('<meta property="og:title" content="Yaya Card">', false)
        ->assertSee('<meta property="og:description" content="Player card on Contactfoot">', false)
        ->assertInertia(fn (Assert $page) => $page->where('card.age_group', ['from' => 30, 'to' => null]));
    $this->get(route('home'))->assertDontSee('og:title', false)->assertDontSee('noindex', false);
});

it('gives chat apps the preview in the card owner\'s language, and a visitor\'s own choice first (B266: the link has no ?lang=)', function () {
    $p = pcPlayer();
    $p->user->forceFill(['language' => 'ar'])->save();
    $token = pcShare($this, $p);
    $url = route('card.show', ['token' => $token]);
    $arabic = '<meta property="og:title" content="Yaya Card – '.__('card.positions.striker', [], 'ar').'">';

    // A chat app's server: no cookie, its own Accept-Language (or none): the owner's language.
    $this->get($url)->assertSee($arabic, false)->assertSee('<meta property="og:locale" content="ar">', false)
        ->assertSee('<meta property="og:description" content="AS Lagune · '.Locale::getDisplayRegion('und_CI', 'ar').'">', false);
    $this->withHeader('Accept-Language', 'en-US,en;q=0.9')->get($url)->assertSee($arabic, false);
    $this->flushHeaders();

    // The visitor's own choice: ?lang= on the address, the signed-in account's language, the language picked in this browser.
    $this->get($url.'?lang=pt')->assertSee('<meta property="og:title" content="Yaya Card – '.__('card.positions.striker', [], 'pt').'">', false);
    $club = User::factory()->create(['role' => 'club', 'language' => 'zh']);
    $this->actingAs($club)->get($url)->assertSee('<meta property="og:locale" content="zh">', false);
    auth()->forgetGuards();

    $this->withCookie('locale', 'de')->get($url)->assertSee('<meta property="og:locale" content="de">', false);

    // The link on My passport (and so the QR code) is exactly the shared link, whatever language the player browses in.
    $p->user->forceFill(['language' => 'en'])->save();
    $this->actingAs($p->user->fresh())->get(route('passport', ['lang' => 'ru']))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('card.url', $url));
    expect(parse_url($url, PHP_URL_QUERY))->toBeNull();
});

it('keeps the link preview position names equal to the shared translations', function () {
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $locale) {
        $shared = json_decode(file_get_contents(base_path("../packages/shared/src/i18n/locales/$locale.json")), true);
        $lang = require base_path("lang/$locale/card.php");
        foreach (Codes::positionsFor('player') as $position) {
            expect($lang['positions'][$position] ?? null)->toBe($shared["positions.$position"], "$locale $position");
        }
    }
});

it('lets verified clubs open the full passport through Compare players, guests sign in', function () {
    $p = pcPlayer(24, ['in_talent_search' => true]);
    $token = pcShare($this, $p);
    $club = Club::factory()->verified()->create();
    $staff = User::factory()->club()->create();
    $club->members()->attach($staff->id, ['member_role' => 'owner']);

    // The same link as the For clubs cards' Compare button (?player=, decisions.md 2026-12-29): the player in picker 1.
    $link = route('compare_players', ['player' => (string) $p->id]);
    $this->actingAs($staff)->get(route('card.show', ['token' => $token]))
        ->assertInertia(fn (Assert $page) => $page->where('viewer', ['kind' => 'club', 'compare' => $link]));
    $this->actingAs($staff)->get($link)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('selected.0', $p->id)->where('notice', null));
    $p->forceFill(['in_talent_search' => false])->save();
    $this->actingAs($staff)->get(route('card.show', ['token' => $token]))
        ->assertInertia(fn (Assert $page) => $page->where('viewer', ['kind' => 'club', 'compare' => null]));
    // An unverified club, another player and the owner get no link.
    $other = User::factory()->club()->create();
    Club::factory()->create()->members()->attach($other->id, ['member_role' => 'owner']);
    $this->actingAs($other)->get(route('card.show', ['token' => $token]))->assertInertia(fn (Assert $page) => $page->where('viewer', ['kind' => 'member']));
    $this->actingAs($p->user)->get(route('card.show', ['token' => $token]))->assertInertia(fn (Assert $page) => $page->where('viewer', ['kind' => 'owner']));
});

it('puts whether sharing is on in "Copy my data", never the token', function () {
    $p = pcPlayer();
    $this->actingAs($p->user)->get(route('account.export'))->assertOk()->assertJsonPath('player_card', ['shared' => false, 'shared_since' => null]);
    $token = pcShare($this, $p);
    $json = $this->actingAs($p->user)->get(route('account.export'))->assertOk();
    expect($json->json('player_card.shared'))->toBeTrue()->and($json->json('player_card.shared_since'))->not->toBeNull()
        ->and($json->getContent())->not->toContain($token);
});

it('has rate limits on the public card and on the switch', function () {
    $token = pcShare($this, pcPlayer());
    for ($i = 0; $i < 60; $i++) {
        $this->get(route('card.show', ['token' => $token]))->assertOk();
    }
    $this->get(route('card.show', ['token' => $token]))->assertStatus(429);
    $this->get(route('card.photo', ['token' => $token]))->assertStatus(429);

    $p = pcPlayer();
    for ($i = 0; $i < 10; $i++) {
        $this->actingAs($p->user)->post(route('passport.card.renew'))->assertSessionHasNoErrors();
    }
    $this->actingAs($p->user)->post(route('passport.card.renew'))->assertStatus(429);
});

it('turns the demo player card on once', function () {
    $this->seed(DemoSeeder::class);
    $yaya = User::where('email', 'test@example.com')->first()->playerProfile;
    expect($yaya->card_token)->not->toBeNull();
    $this->get(route('card.show', ['token' => $yaya->card_token]))->assertOk();
    $yaya->stopSharingCard();
    $this->seed(DemoSeeder::class);
    expect($yaya->fresh()->card_token)->toBeNull()
        ->and(AuditLog::where('action', DemoSeeder::PLAYER_CARD_SEEDED_ACTION)->count())->toBe(1);
});

it('explains in every language that a club organising a trial day can give "Checked at a trial day" too (B303)', function () {
    $club = [
        'fr' => 'club vérifié', 'en' => 'verified club', 'es' => 'club verificado', 'pt' => 'clube verificado',
        'de' => 'verifizierten Verein', 'ru' => 'проверенным клубом', 'zh' => '已认证俱乐部', 'ar' => 'النادي المُوثَّق',
    ];
    foreach ($club as $locale => $words) {
        $texts = json_decode(file_get_contents(base_path("../packages/shared/src/i18n/locales/$locale.json")), true);
        expect($texts['player_card.levels_note'])->toContain('{trial_day}')->toContain($words)->toContain('Contactfoot')
            ->and($texts['career.check.team_only'])->toContain($words)->toContain('Contactfoot');
    }
});
