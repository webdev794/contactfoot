<?php

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Club;
use App\Models\CommunityPost;
use App\Models\Offer;
use App\Models\PlayerProfile;
use App\Models\Report;
use App\Models\TrialDay;
use App\Models\TrialDayRegistration;
use App\Models\User;
use App\Notifications\AdminDecisionNotice;
use App\Notifications\OfferRemovedNotice;
use App\Notifications\TrialDayNotice;
use App\Services\AdminReports;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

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

/** Undo of the latest decision on a case, as the Reports tab sends it. */
function arfUndoLatest(User $admin): void
{
    $latest = collect(AdminReports::decided())->first();
    expect($latest['undo'])->toBeTrue();
    AdminReports::undo($admin, $latest['id']);
}

/** The bells of one type (notifications.<key>) $user received. */
function arfBells(User $user, string $key): Collection
{
    return $user->notifications()->where('type', 'notifications.'.$key)->get()->pluck('data');
}

it('brings an offer the club had closed back as closed when a removal is undone, with no Put back (B240)', function () {
    [$club, $owner] = arfClub();
    $offer = arfOffer($club);
    $applicant = arfPlayer();
    Application::submit($applicant, $offer, 'I am interested.');
    $admin = arfAdmin();
    Report::create(['reporter_id' => arfPlayer()->id, 'type' => 'fake_club', 'reportable_type' => $offer->getMorphClass(), 'reportable_id' => $offer->id]);
    $offer->closeByClub($owner);
    expect(arfCase('offer', $offer->id)['actions'])->toBe(['in_progress', 'remove', 'handled', 'dismissed']);

    arfDecide($admin, 'offer', $offer->id, 'remove', 'Not a real club');
    expect($offer->fresh()->status)->toBe('removed')->and(arfBells($applicant, 'offer_removed'))->toHaveCount(1);
    arfUndoLatest($admin);

    $offer->refresh();
    expect($offer->status)->toBe('closed')
        ->and($offer->isHeldForMoneyReport())->toBeFalse()
        ->and(arfCase('offer', $offer->id)['actions'])->toBe(['in_progress', 'remove', 'handled', 'dismissed'])
        ->and(arfBells($owner, 'admin_offer_undone')->sole())->toMatchArray(['admin_page' => 'club_offers', 'params' => ['what' => 'positions.striker', 'club' => 'SK Testvik']])
        ->and(arfBells($owner, 'admin_offer_hidden_again'))->toHaveCount(0)
        ->and(arfBells($applicant, 'offer_back'))->toHaveCount(0)
        ->and(AuditLog::where('action', 'offer.restored')->where('target_id', $offer->id)->sole()->meta)->toBe(['from' => 'removed', 'to' => 'closed']);
    // Still closed for the club: no "Put back" anywhere, and the board doesn't show it.
    expect(Offer::publiclyVisible()->whereKey($offer->id)->exists())->toBeFalse();
});

it('brings a trial day the club had cancelled back as cancelled, its registrations untouched and no bell to players (B240)', function () {
    [$club, $owner] = arfClub();
    $day = arfTrialDay($club);
    $players = collect([arfPlayer(20), arfPlayer(22)]);
    foreach ($players as $p) {
        TrialDayRegistration::create(['trial_day_id' => $day->id, 'user_id' => $p->id]);
    }
    $admin = arfAdmin();
    Report::create(['reporter_id' => arfPlayer()->id, 'type' => 'fake_club', 'reportable_type' => $day->getMorphClass(), 'reportable_id' => $day->id]);
    $day->cancelByClub($owner);
    arfDecide($admin, 'trial_day', $day->id, 'remove', 'Fake club, removed.');
    $bells = $players->map(fn (User $p) => $p->notifications()->count())->all();
    arfUndoLatest($admin);

    expect($day->fresh()->status)->toBe('cancelled')
        ->and(TrialDayRegistration::where('trial_day_id', $day->id)->pluck('status')->all())->toBe(['registered', 'registered'])
        ->and($players->map(fn (User $p) => $p->notifications()->count())->all())->toBe($bells)
        ->and(arfBells($owner, 'admin_trial_day_undone')->sole())->toMatchArray(['params' => ['title' => 'Open trial day'], 'trial_day_id' => $day->id])
        ->and(arfCase('trial_day', $day->id)['actions'])->toBe(['in_progress', 'remove', 'handled', 'dismissed'])
        ->and(TrialDay::publiclyVisible()->whereKey($day->id)->exists())->toBeFalse();
});

it('puts a removed offer back on the board when its removal is undone, and tells the players who applied (B240)', function () {
    [$club, $owner] = arfClub();
    $offer = arfOffer($club);
    $applicant = arfPlayer();
    Application::submit($applicant, $offer, null);
    $admin = arfAdmin();
    Report::create(['reporter_id' => arfPlayer()->id, 'type' => 'fake_club', 'reportable_type' => $offer->getMorphClass(), 'reportable_id' => $offer->id]);
    arfDecide($admin, 'offer', $offer->id, 'remove', 'Fake club');
    arfUndoLatest($admin);

    expect($offer->fresh()->status)->toBe('published')
        ->and(arfBells($owner, 'admin_offer_undone'))->toHaveCount(1)
        ->and(arfBells($applicant, 'offer_back')->sole())->toMatchArray(['params' => ['what' => 'positions.striker', 'club' => 'SK Testvik'], 'offer_id' => $offer->id]);

    // Removed again, then its deadline passes: Undo would put it online against the rules, so it is refused.
    arfDecide($admin, 'offer', $offer->id, 'remove', 'Fake club after all');
    $offer->forceFill(['deadline' => now()->subDay()->toDateString()])->saveQuietly();
    expect(fn () => arfUndoLatest($admin))->toThrow(ValidationException::class);
    expect($offer->fresh()->status)->toBe('removed');
});

it('hides an item that was hidden before the decision again, with the money reason (B240, B119)', function () {
    [$club, $owner] = arfClub();
    $offer = arfOffer($club);
    $admin = arfAdmin();
    Report::create(['reporter_id' => arfPlayer()->id, 'type' => 'asks_for_money', 'reportable_type' => $offer->getMorphClass(), 'reportable_id' => $offer->id]);
    expect($offer->fresh()->status)->toBe('hidden');
    arfDecide($admin, 'offer', $offer->id, 'remove', 'They asked 50,000 F');
    arfUndoLatest($admin);

    expect($offer->fresh()->status)->toBe('hidden')
        ->and($offer->fresh()->isHeldForMoneyReport())->toBeTrue()
        ->and(arfBells($owner, 'admin_offer_hidden_again'))->toHaveCount(1)
        ->and(arfCase('offer', $offer->id)['actions'])->toBe(['in_progress', 'put_back', 'remove']);
});

it('keeps a shown post shown when "Keep the post" is undone: its reports and flag come back, no bell (B240)', function () {
    $admin = arfAdmin();
    $author = arfPlayer();
    $post = CommunityPost::publish($author, 'announcement', 'Open training on Saturday for U19 players.');
    $report = Report::create(['reporter_id' => arfPlayer()->id, 'type' => 'spam', 'reportable_type' => $post->getMorphClass(), 'reportable_id' => $post->id]);
    arfDecide($admin, 'post', $post->id, 'restore', 'Nothing wrong');
    $bells = $author->notifications()->count();
    arfUndoLatest($admin);
    expect($post->fresh()->status)->toBe('published')->and($report->fresh()->status)->toBe('open')
        ->and($author->notifications()->count())->toBe($bells);

    // A post the checker flagged (To check, no report): kept, then Undo: flagged and To check again, no bell.
    $flagged = CommunityPost::publish($author, 'question', 'Trials in Norway?');
    $flaggedAt = now()->subHour()->startOfSecond();
    $flagged->forceFill(['flagged_at' => $flaggedAt])->saveQuietly();
    arfDecide($admin, 'post', $flagged->id, 'restore', 'Nothing wrong');
    expect($flagged->fresh()->flagged_at)->toBeNull()->and(arfCase('post', $flagged->id))->toBeNull();
    arfUndoLatest($admin);
    expect($flagged->fresh())->status->toBe('published')->hidden_reason->toBeNull()
        ->and($flagged->fresh()->flagged_at->equalTo($flaggedAt))->toBeTrue()
        ->and(arfCase('post', $flagged->id)['state'])->toBe('to_check')
        ->and($author->notifications()->count())->toBe($bells)
        ->and(CommunityPost::visible()->whereKey($flagged->id)->exists())->toBeTrue();

    // A hidden post shown again, then Undo: hidden again with its reason, the usual "hidden" bell.
    $hidden = CommunityPost::publish($author, 'question', 'Is this academy real?');
    Report::create(['reporter_id' => arfPlayer()->id, 'type' => 'minor_safety', 'reportable_type' => $hidden->getMorphClass(), 'reportable_id' => $hidden->id]);
    expect($hidden->fresh()->hidden_reason)->toBe('reported_minor_safety');
    arfDecide($admin, 'post', $hidden->id, 'restore', 'Nothing about a child here');
    arfUndoLatest($admin);
    expect($hidden->fresh())->status->toBe('hidden')->hidden_reason->toBe('reported_minor_safety')
        ->and(arfBells($author, 'community_post_hidden'))->toHaveCount(2);
});

it('has a text in the 8 languages for every bell of the Administration, removed offers and trial days', function () {
    $types = [
        ...array_map(fn (string $k) => AdminDecisionNotice::typeFor($k), AdminDecisionNotice::KINDS),
        ...array_map(fn (string $k) => OfferRemovedNotice::typeFor($k), OfferRemovedNotice::KINDS),
        ...array_map(fn (string $k) => TrialDayNotice::typeFor($k), TrialDayNotice::KINDS),
    ];
    $dir = base_path('../packages/shared/src/i18n/locales');
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $texts = json_decode(file_get_contents("$dir/$lang.json"), true);
        foreach ($types as $type) {
            expect($texts[$type] ?? null)->toBeString("$type [$lang]");
        }
    }
});
