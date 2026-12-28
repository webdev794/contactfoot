<?php

use App\Models\Offer;
use App\Models\User;
use App\Services\OfferBoard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

// Phone app part 1 (mobile/, decisions.md 2026-12-24): the JSON API's Home endpoint for a guest. Numbers only, the
// same as the website's Home hero; the app translates the texts from the shared locale files.

it('gives the website Home\'s hero numbers as JSON, to guests, counting publicly visible offers only', function () {
    Offer::factory()->published()->create(['country' => 'NO']);
    Offer::factory()->published()->create(['country' => 'SN', 'published_at' => now()->subDays(5)]);
    Offer::factory()->create(['country' => 'MA']); // a draft
    $hidden = Offer::factory()->published()->create(['country' => 'GH']);
    DB::table('offers')->where('id', $hidden->id)->update(['status' => 'hidden']);

    $response = $this->getJson('/api/v1/home')->assertOk()->assertHeader('Content-Type', 'application/json');
    expect($response->json('stats'))->toBe(OfferBoard::heroStats())
        ->and($response->json('stats.open_offers'))->toBe(2)
        ->and($response->json('stats.countries_covered'))->toBe(2)
        ->and(route('api.home', [], false))->toBe('/api/v1/home');
});

it('is stateless: no session cookie, the same answer whoever is signed in on the website', function () {
    $response = $this->actingAs(User::factory()->role('admin')->create())->getJson('/api/v1/home')->assertOk();
    expect(array_keys($response->json()))->toBe(['stats', 'lang', 'offers', 'trial_days', 'app'])
        ->and(collect($response->headers->getCookies())->map->getName()->all())->not->toContain(config('session.cookie'));
});

it('answers the app running in a browser (Expo web) with CORS headers', function () {
    $this->getJson('/api/v1/home', ['Origin' => 'http://localhost:8081'])->assertOk()->assertHeader('Access-Control-Allow-Origin', '*');
    $this->call('OPTIONS', '/api/v1/home', [], [], [], [
        'HTTP_ORIGIN' => 'http://localhost:8081', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
    ])->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');
});

it('throttles the endpoint with its own limiter, by IP for guests', function () {
    RateLimiter::clear('api-home-m:ip:127.0.0.1');
    for ($i = 0; $i < 60; $i++) {
        $this->getJson('/api/v1/home')->assertOk();
    }
    $this->getJson('/api/v1/home')->assertStatus(429);
    // Another feature's limiter is not touched.
    $this->get(route('home'))->assertOk();
});
