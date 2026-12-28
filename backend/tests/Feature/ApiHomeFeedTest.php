<?php

use App\Models\Club;
use App\Models\Offer;
use App\Models\TrialDay;
use App\Models\User;
use Illuminate\Support\Facades\DB;

// Phone app part 6 (decisions.md 2026-12-28): GET /api/v1/home also gives the 3 newest public offers, the next 3
// public trial days (only what the website shows a guest, only the fields a card needs, country names in the app's
// language) and the newest app version with its download address from config.

function feedDay(?Club $club = null, array $over = []): TrialDay
{
    $club ??= Club::factory()->verified()->create();
    $day = new TrialDay(array_merge([
        'club_id' => $club->id, 'title' => 'Pro player trial day', 'city' => 'Abidjan', 'country' => 'CI', 'venue' => 'Stade Félix',
        'event_date' => now()->addDays(10)->toDateString(), 'start_time' => '09:00', 'age_min' => 18, 'age_max' => 24,
        'capacity' => 20, 'description' => 'Two sessions and a match. Bring shin pads to gate B.', 'free_trial_declared' => true,
    ], $over));
    $day->save();

    return $day;
}

function feedOffer(int $hoursAgo, array $over = []): Offer
{
    $offer = Offer::factory()->published()->create($over);
    $offer->forceFill(['published_at' => now()->subHours($hoursAgo)])->saveQuietly();

    return $offer;
}

it('lists the 3 newest publicly visible offers, newest first, with the card fields only', function () {
    $club = Club::factory()->verified()->create(['name' => 'FC Rivière-Nord', 'website' => 'https://club-secret.example.com']);
    $old = feedOffer(50, ['club_id' => $club->id]);
    $b = feedOffer(30, ['club_id' => $club->id, 'country' => 'SN', 'city' => 'Dakar', 'is_womens' => true]);
    $c = feedOffer(20, ['club_id' => $club->id]);
    $d = feedOffer(10, ['club_id' => $club->id, 'role' => 'coach', 'position' => 'assistant_coach', 'type' => 'coaching_job', 'age_min' => null, 'age_max' => null]);
    // Newer but not public: a draft, a hidden offer, a closed one (deadline passed), one of an unverified club.
    Offer::factory()->create(['club_id' => $club->id]);
    $hidden = feedOffer(1, ['club_id' => $club->id]);
    DB::table('offers')->where('id', $hidden->id)->update(['status' => 'hidden']);
    $closed = feedOffer(2, ['club_id' => $club->id]);
    DB::table('offers')->where('id', $closed->id)->update(['deadline' => now()->subDay()->toDateString()]);
    $lost = Club::factory()->verified()->create();
    feedOffer(3, ['club_id' => $lost->id]);
    $lost->forceFill(['verification_status' => 'pending'])->save();

    $json = $this->getJson('/api/v1/home?lang=en')->assertOk()->json();

    expect(array_column($json['offers'], 'id'))->toBe([$d->id, $c->id, $b->id])
        ->and($json['offers'][2])->toBe([
            'id' => $b->id, 'role' => 'player', 'position' => $b->position, 'type' => $b->type, 'level' => 'second_tier',
            'club' => 'FC Rivière-Nord', 'city' => 'Dakar', 'country' => 'SN',
            'country_name' => class_exists(Locale::class) ? 'Senegal' : null,
            'age_min' => 18, 'age_max' => 25, 'deadline' => $b->deadline->toDateString(), 'is_womens' => true,
        ])
        ->and($json['offers'][0]['role'])->toBe('coach')
        ->and($json['offers'][0]['age_min'])->toBeNull();
    // Never the description, the club's id or contact data.
    $raw = json_encode($json);
    expect($raw)->not->toContain('club-secret')
        ->and($raw)->not->toContain($b->description)
        ->and($raw)->not->toContain('club_id')
        ->and($old->id)->not->toBeIn(array_column($json['offers'], 'id'));
});

it('lists the next 3 trial days of the public list, never cancelled, hidden, removed, past or unverified-club ones', function () {
    $club = Club::factory()->verified()->create(['name' => 'Académie Horizon']);
    $later = feedDay($club, ['event_date' => now()->addDays(20)->toDateString()]);
    $noTime = feedDay($club, ['event_date' => now()->addDays(5)->toDateString(), 'start_time' => null]);
    $early = feedDay($club, ['event_date' => now()->addDays(5)->toDateString(), 'start_time' => '08:30', 'capacity' => 3, 'is_womens' => true]);
    $today = feedDay($club, ['event_date' => today()->toDateString(), 'start_time' => '17:00', 'title' => 'Evening trial', 'city' => 'Lomé', 'country' => 'TG', 'position' => 'goalkeeper']);
    // Sooner but not public.
    foreach (['cancelled', 'hidden', 'removed'] as $status) {
        feedDay($club, ['event_date' => now()->addDay()->toDateString()])->forceFill(['status' => $status])->saveQuietly();
    }
    feedDay($club, ['event_date' => now()->addDay()->toDateString()])->forceFill(['event_date' => now()->subDay()->toDateString()])->saveQuietly();
    $lost = Club::factory()->verified()->create();
    feedDay($lost, ['event_date' => now()->addDay()->toDateString()]);
    $lost->forceFill(['verification_status' => 'pending'])->save();
    // Places: only registrations still "registered" count.
    foreach (['registered', 'registered', 'withdrawn'] as $status) {
        DB::table('trial_day_registrations')->insert([
            'trial_day_id' => $early->id, 'user_id' => User::factory()->role('player')->create()->id,
            'status' => $status, 'registered_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    $json = $this->getJson('/api/v1/home?lang=fr')->assertOk()->json();

    expect(array_column($json['trial_days'], 'id'))->toBe([$today->id, $early->id, $noTime->id])
        ->and($json['trial_days'][0])->toBe([
            'id' => $today->id, 'title' => 'Evening trial', 'club' => 'Académie Horizon', 'city' => 'Lomé', 'country' => 'TG',
            'country_name' => class_exists(Locale::class) ? 'Togo' : null,
            'date' => today()->toDateString(), 'time' => '17:00', 'position' => 'goalkeeper', 'age_min' => 18, 'age_max' => 24,
            'is_womens' => false, 'spots_left' => 20,
        ])
        ->and($json['trial_days'][1]['spots_left'])->toBe(1)
        ->and($json['trial_days'][1]['is_womens'])->toBeTrue()
        ->and($json['trial_days'][2]['time'])->toBeNull()
        ->and($later->id)->not->toBeIn(array_column($json['trial_days'], 'id'));
    $raw = json_encode($json);
    expect($raw)->not->toContain('shin pads')->and($raw)->not->toContain('Stade Félix')->and($raw)->not->toContain('club_id');
});

it('gives guests and members the same answer, with nothing about the member', function () {
    feedOffer(5);
    feedDay();
    $member = User::factory()->role('player')->create(['name' => 'Kwame Mensah-Secret', 'email' => 'kwame-secret@example.com']);

    $guest = $this->getJson('/api/v1/home?lang=en')->assertOk()->json();
    $signedIn = $this->actingAs($member)->getJson('/api/v1/home?lang=en')->assertOk()->json();

    expect($signedIn)->toBe($guest)
        ->and(json_encode($signedIn))->not->toContain('Kwame')
        ->and(json_encode($signedIn))->not->toContain('kwame-secret');
});

it('gives empty lists when nothing is public', function () {
    feedDay()->forceFill(['status' => 'cancelled'])->saveQuietly();
    Offer::factory()->create();

    $json = $this->getJson('/api/v1/home')->assertOk()->json();
    expect($json['offers'])->toBe([])->and($json['trial_days'])->toBe([]);
});

it('names countries in the app\'s language: ?lang=, else the phone\'s language, else French', function () {
    feedOffer(5, ['country' => 'SN']);
    feedDay(null, ['country' => 'DE']);

    $name = fn (array $headers = [], string $query = '') => $this->getJson('/api/v1/home'.$query, $headers)->assertOk()->json();

    $ar = $name([], '?lang=ar');
    expect($ar['lang'])->toBe('ar')
        ->and($ar['offers'][0]['country_name'])->toBe('السنغال')
        ->and($ar['trial_days'][0]['country_name'])->toBe('ألمانيا');
    expect($name([], '?lang=zh')['offers'][0]['country_name'])->toBe('塞内加尔');
    // An unknown ?lang= is ignored: the phone's language (Accept-Language), else French.
    $de = $name(['Accept-Language' => 'de-DE,de;q=0.9'], '?lang=xx');
    expect($de['lang'])->toBe('de')->and($de['trial_days'][0]['country_name'])->toBe('Deutschland');
    $fr = $name(['Accept-Language' => 'ja-JP']);
    expect($fr['lang'])->toBe('fr')->and($fr['offers'][0]['country_name'])->toBe('Sénégal');
})->skip(! class_exists(Locale::class), 'PHP intl is not loaded');

it('gives the app\'s newest version and download address from config, both null when not set or not valid', function () {
    expect($this->getJson('/api/v1/home')->json('app'))->toBe(['latest_version' => null, 'download_url' => null]);

    config(['mobile_app.latest_version' => ' 1.2.0 ', 'mobile_app.download_url' => 'https://testcaresortwork.co.in/ContactFoot/downloads/contactfoot-1.2.0.apk']);
    expect($this->getJson('/api/v1/home')->json('app'))->toBe([
        'latest_version' => '1.2.0', 'download_url' => 'https://testcaresortwork.co.in/ContactFoot/downloads/contactfoot-1.2.0.apk',
    ]);

    foreach ([
        ['v1.2', 'https://example.com/app.apk'],          // not a version number
        ['1.2.0-beta', 'https://example.com/app.apk'],
        ['1.2.0', ''],                                    // no address
        ['', 'https://example.com/app.apk'],              // no version
        ['1.2.0', 'javascript:alert(1)'],                 // not a web address
        ['1.2.0', 'ftp://example.com/app.apk'],
        ['1.2.0', 'intent://example.com/app.apk'],
        ['1.2.0', 'https://exa mple.com/app.apk'],
        ['1.2.3.4.5', 'https://example.com/app.apk'],
    ] as [$version, $url]) {
        config(['mobile_app.latest_version' => $version, 'mobile_app.download_url' => $url]);
        expect($this->getJson('/api/v1/home')->json('app'))->toBe(['latest_version' => null, 'download_url' => null]);
    }
});

it('keeps the answer small', function () {
    foreach (range(1, 6) as $i) {
        feedOffer($i);
        feedDay(null, ['event_date' => now()->addDays($i)->toDateString()]);
    }
    $response = $this->getJson('/api/v1/home?lang=ar')->assertOk();
    expect($response->json('offers'))->toHaveCount(3)
        ->and($response->json('trial_days'))->toHaveCount(3)
        ->and(strlen($response->getContent()))->toBeLessThan(3000);
});
