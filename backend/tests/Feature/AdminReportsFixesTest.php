<?php

use App\Models\Club;
use App\Models\Offer;
use App\Models\PlayerProfile;
use App\Models\Report;
use App\Models\TrialDay;
use App\Models\User;
use App\Services\AdminReports;
use Illuminate\Support\Facades\RateLimiter;

// Fixes of "Administration" part 2a found by the tester (job 3): B239 (a member's new report after the team closed the
// first one is saved on Opportunities and Trial days too), B240 (Undo brings the item back as it was before the decision).

function arfAdmin(): User
{
    return User::factory()->admin()->create(['name' => 'Team Admin']);
}

function arfPlayer(int $age = 21): User
{
    return PlayerProfile::factory()->aged($age)->create(['position' => 'striker'])->user->fresh();
}

/** A verified club with its owner. @return array{0: Club, 1: User} */
function arfClub(): array
{
    $club = Club::factory()->verified()->create(['name' => 'SK Testvik', 'country' => 'NO']);
    $owner = User::factory()->club()->create(['name' => 'Owner Testvik']);
    $club->members()->attach($owner->id, ['member_role' => 'owner']);

    return [$club, $owner];
}

function arfOffer(Club $club): Offer
{
    return Offer::factory()->published()->create(['club_id' => $club->id, 'position' => 'striker', 'description' => 'Free trial for strikers.']);
}

function arfTrialDay(Club $club): TrialDay
{
    $day = new TrialDay([
        'club_id' => $club->id, 'title' => 'Open trial day', 'city' => 'Bergen', 'country' => 'NO',
        'event_date' => now()->addDays(10)->toDateString(), 'start_time' => '09:00', 'age_min' => 18, 'age_max' => 24,
        'capacity' => 20, 'description' => 'Two sessions and a match.', 'free_trial_declared' => true,
    ]);
    $day->save();

    return $day;
}

/** The case as the Reports tab shows it now (its version is sent back with a decision). */
function arfCase(string $kind, int $id): ?array
{
    return collect(AdminReports::queue('all')['cases'])->firstWhere('key', $kind.'-'.$id);
}

function arfDecide(User $admin, string $kind, int $id, string $decision, ?string $reason = 'Checked with the club'): void
{
    AdminReports::decide($admin, $kind, $id, $decision, $reason, arfCase($kind, $id)['version'] ?? 'x');
}

it('saves a member\'s new report about an offer once the team closed the first one: a money report hides it again (B239)', function () {
    [$club] = arfClub();
    $offer = arfOffer($club);
    $player = arfPlayer();
    $admin = arfAdmin();
    $report = fn () => $this->actingAs($player)->from(route('opportunities'))
        ->post(route('offers.report', $offer), ['type' => 'asks_for_money', 'description' => 'They asked 20,000 F.']);

    $report()->assertSessionHasNoErrors();
    expect($offer->fresh()->status)->toBe('hidden');
    arfDecide($admin, 'offer', $offer->id, 'put_back', 'The club confirmed the trial is free');
    expect($offer->fresh()->status)->toBe('published')
        ->and(Report::where('reporter_id', $player->id)->sole()->status)->toBe('dismissed');

    // The club asks again: the same member reports the same offer for the same reason.
    $report()->assertSessionHasNoErrors();
    $reports = Report::where('reporter_id', $player->id)->orderBy('id')->get();
    expect($reports)->toHaveCount(2)
        ->and($reports->last()->status)->toBe('open')
        ->and($reports->last()->description)->toBe('They asked 20,000 F.')
        ->and($offer->fresh()->status)->toBe('hidden')
        ->and($offer->fresh()->isHeldForMoneyReport())->toBeTrue()
        ->and(arfCase('offer', $offer->id)['reports_total'])->toBe(1);

    // One open report is enough: another one while it is open (another reason, the offer visible again) is a new report,
    // the same reason again is not saved twice.
    arfDecide($admin, 'offer', $offer->id, 'put_back', 'Checked again');
    $this->actingAs($player)->post(route('offers.report', $offer), ['type' => 'fake_club'])->assertSessionHasNoErrors();
    $this->actingAs($player)->post(route('offers.report', $offer), ['type' => 'fake_club'])->assertSessionHasNoErrors();
    expect(Report::where('reporter_id', $player->id)->where('type', 'fake_club')->count())->toBe(1)
        ->and($offer->fresh()->status)->toBe('published');
});

it('saves a member\'s new report about a trial day once the team closed the first one: a money report hides it again (B239)', function () {
    [$club] = arfClub();
    $day = arfTrialDay($club);
    $player = arfPlayer();
    $admin = arfAdmin();
    $report = fn () => $this->actingAs($player)->from(route('trial_days'))
        ->post(route('trial_days.report', $day), ['type' => 'asks_for_money', 'anonymous' => true]);

    $report()->assertSessionHasNoErrors();
    expect($day->fresh()->status)->toBe('hidden');
    arfDecide($admin, 'trial_day', $day->id, 'put_back', 'Fine after all.');
    expect($day->fresh()->status)->toBe('published');

    $report()->assertSessionHasNoErrors();
    $reports = Report::where('reporter_id', $player->id)->orderBy('id')->get();
    expect($reports)->toHaveCount(2)
        ->and($reports->last()->is_anonymous)->toBeTrue()
        ->and($reports->last()->status)->toBe('open')
        ->and($day->fresh()->status)->toBe('hidden')
        ->and($day->fresh()->isHeldForMoneyReport())->toBeTrue();
});

it('keeps the hourly limit of reports on Opportunities and Trial days (B239)', function () {
    [$club] = arfClub();
    $player = arfPlayer();
    $offer = arfOffer($club);
    $day = arfTrialDay($club);
    foreach (range(1, 10) as $i) {
        RateLimiter::hit('offer-report:'.$player->id, 3600);
        RateLimiter::hit('trial-day-report:'.$player->id, 3600);
    }

    $this->actingAs($player)->post(route('offers.report', $offer), ['type' => 'asks_for_money'])
        ->assertSessionHasErrors(['report' => 'rate_limited']);
    $this->actingAs($player)->post(route('trial_days.report', $day), ['type' => 'asks_for_money'])
        ->assertSessionHasErrors(['report' => 'rate_limited']);
    expect(Report::where('reporter_id', $player->id)->count())->toBe(0)
        ->and($offer->fresh()->status)->toBe('published')
        ->and($day->fresh()->status)->toBe('published');
});
