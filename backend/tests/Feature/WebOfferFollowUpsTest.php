<?php

use App\Models\Club;
use App\Models\Offer;
use App\Models\Report;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

// Follow-ups of "Found on the web" offers (job 45): Protect › My reports names a web offer by its organisation (B324);
// "Copy my data" never shows who typed a saved offer (B325).

function wfuWebOffer(User $admin, array $over = []): Offer
{
    $offer = Offer::createWebOffer($admin, [
        'source_url' => 'https://www.example.com/jobs/123', 'organisation' => 'Listener Athletic',
        'role' => 'player', 'type' => 'trial', 'position' => 'striker', 'country' => 'GH', 'city' => 'Accra', 'level' => null,
        'league' => null, 'age_min' => 18, 'age_max' => 23, 'requirement' => null,
        'description' => 'Two days of training and a friendly match for strikers.',
        'deadline' => today()->addDays(30)->toDateString(), 'free_trial_declared' => true, 'is_womens' => false, ...$over,
    ]);
    $offer->publishWebOffer($admin);

    return $offer->fresh();
}

/** @return list<array<string, mixed>> Protect › My reports as $user sees it */
function wfuMyReports($test, User $user): array
{
    $out = [];
    $test->actingAs($user)->get(route('protect'))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $p->component('protect/index');
            $out = $p->toArray()['props']['myReports'];
        });

    return $out;
}

it('names a reported web offer by its organisation in Protect › My reports, as a club offer by its club (B324)', function () {
    $admin = User::factory()->admin()->create();
    $striker = wfuWebOffer($admin);
    $coaching = wfuWebOffer($admin, ['organisation' => 'Coastal Coaches Network', 'role' => 'coach', 'type' => 'coaching_job', 'position' => null]);
    $club = Club::factory()->create(['name' => 'Golden Coast Academy']);
    $clubOffer = Offer::factory()->create(['club_id' => $club->id, 'position' => 'goalkeeper']);
    $player = User::factory()->create();
    foreach ([$striker, $coaching, $clubOffer] as $offer) {
        Report::openOnce(
            ['reporter_id' => $player->id, 'reportable_type' => $offer->getMorphClass(), 'reportable_id' => $offer->id, 'type' => 'fake_club'],
            ['is_anonymous' => false, 'description' => null],
        );
    }

    $about = collect(wfuMyReports($this, $player))->pluck('about')->all();
    expect($about)->toBe([
        ['kind' => 'offer', 'text' => 'Golden Coast Academy', 'position' => 'goalkeeper'],
        ['kind' => 'offer', 'text' => 'Coastal Coaches Network', 'position' => null],
        ['kind' => 'offer', 'text' => 'Listener Athletic', 'position' => 'striker'],
    ]);
});

it('never shows who typed a saved offer in "Copy my data", the offer itself stays (B325)', function () {
    $admin = User::factory()->admin()->create();
    $web = wfuWebOffer($admin);
    $staff = User::factory()->create();
    $clubOffer = Offer::factory()->create(['created_by' => $staff->id]);
    $player = User::factory()->create();
    $player->savedOffers()->attach([$web->id, $clubOffer->id]);

    $saved = $this->actingAs($player)->getJson(route('account.export'))->assertOk()->json('savedOffers');
    expect($saved)->toHaveCount(2);
    foreach ($saved as $row) {
        expect($row)->not->toHaveKey('created_by')->toHaveKey('id')->toHaveKey('position');
    }
    expect(collect($saved)->firstWhere('id', $web->id)['organisation'])->toBe('Listener Athletic')
        ->and(json_encode($saved))->not->toContain('"created_by"');
    // The column is still there for the team's pages.
    expect($web->fresh()->created_by)->toBe($admin->id)->and($clubOffer->fresh()->created_by)->toBe($staff->id);
});
