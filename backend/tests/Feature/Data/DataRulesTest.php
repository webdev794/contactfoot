<?php

use App\Exceptions\CannotApply;
use App\Exceptions\OfferNotPublishable;
use App\Models\Application;
use App\Models\Club;
use App\Models\Guardian;
use App\Models\Media;
use App\Models\Offer;
use App\Models\PlayerProfile;
use App\Models\Report;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

function dataPlayer(?int $age = 21, string $position = 'striker'): User
{
    $factory = PlayerProfile::factory()->state(['position' => $position]);
    $profile = $age === null ? $factory->state(['date_of_birth' => null])->create() : $factory->aged($age)->create();

    return $profile->user->fresh();
}

// ---- Age -----------------------------------------------------------------

it('computes age from the date of birth and flags minors', function () {
    $adult = dataPlayer(18);
    $minor = dataPlayer(17);

    expect($adult->age())->toBe(18)->and($adult->isMinor())->toBeFalse()
        ->and($minor->age())->toBe(17)->and($minor->isMinor())->toBeTrue()
        ->and($minor->playerProfile->age)->toBe(17)
        ->and($minor->playerProfile->toArray())->toHaveKey('age', 17);
    expect(Schema::hasColumn('player_profiles', 'age'))->toBeFalse();
});

it('turns 18 exactly on the birthday', function () {
    $profile = PlayerProfile::factory()->create(['date_of_birth' => now()->subYears(18)->addDay()->toDateString()]);
    expect($profile->isMinor())->toBeTrue();
    $profile->update(['date_of_birth' => now()->subYears(18)->toDateString()]);
    expect($profile->fresh()->isMinor())->toBeFalse();
});

// ---- Publishing ----------------------------------------------------------

it('publishes an offer of a verified club with a free-trial declaration and a deadline', function () {
    $offer = Offer::factory()->create();
    $offer->publish();

    expect($offer->fresh()->status)->toBe('published')
        ->and($offer->published_at)->not->toBeNull()
        ->and($offer->is_new)->toBeTrue();
});

it('refuses to publish when the club is not verified', function () {
    $offer = Offer::factory()->create(['club_id' => Club::factory()->create()->id]);
    expect(fn () => $offer->publish())->toThrow(OfferNotPublishable::class, 'club_not_verified');
    expect($offer->fresh()->status)->toBe('draft');
});

it('refuses to publish without the free-trial declaration', function () {
    $offer = Offer::factory()->create(['free_trial_declared' => false]);
    expect(fn () => $offer->publish())->toThrow(OfferNotPublishable::class, 'free_trial_not_declared');
});

it('refuses to publish without a deadline or with a past deadline', function () {
    $noDeadline = Offer::factory()->create(['deadline' => null]);
    expect(fn () => $noDeadline->publish())->toThrow(OfferNotPublishable::class, 'deadline_missing');

    $past = Offer::factory()->create(['deadline' => now()->subDay()->toDateString()]);
    expect(fn () => $past->publish())->toThrow(OfferNotPublishable::class, 'deadline_passed');
});

it('cannot bypass the publishing rule by writing the status directly', function () {
    $offer = Offer::factory()->create(['club_id' => Club::factory()->create()->id]);
    expect(fn () => $offer->forceFill(['status' => 'published'])->save())->toThrow(OfferNotPublishable::class);

    $published = Offer::factory()->published()->create();
    expect(fn () => $published->update(['free_trial_declared' => false]))->toThrow(OfferNotPublishable::class);
});

it('publishes after an admin verifies the club', function () {
    $club = Club::factory()->create();
    $offer = Offer::factory()->create(['club_id' => $club->id]);
    expect($offer->canBePublished())->toBeFalse();

    $club->verify(User::factory()->admin()->create());
    expect($offer->canBePublished())->toBeTrue();
    $offer->publish();
    expect($offer->status)->toBe('published');
});

it('only lets admins verify clubs and logs the decision', function () {
    $club = Club::factory()->create();
    expect(fn () => $club->verify(User::factory()->club()->create()))
        ->toThrow(Illuminate\Auth\Access\AuthorizationException::class);

    $admin = User::factory()->admin()->create();
    $club->verify($admin);
    $this->assertDatabaseHas('audit_log', ['actor_id' => $admin->id, 'action' => 'club.verified', 'target_id' => $club->id]);
});

// ---- Applying ------------------------------------------------------------

it('allows one application per user per offer', function () {
    $player = dataPlayer(21);
    $offer = Offer::factory()->published()->create();

    $application = Application::submit($player, $offer, 'Hello');
    expect($application->status)->toBe('sent')
        ->and($application->statusHistory)->toHaveCount(1);

    expect(fn () => Application::submit($player, $offer))->toThrow(CannotApply::class, 'already_applied');
    expect(fn () => Application::create(['user_id' => $player->id, 'offer_id' => $offer->id]))->toThrow(CannotApply::class, 'already_applied');
    // and the database unique index as the last line of defence
    expect(fn () => DB::table('applications')->insert(['user_id' => $player->id, 'offer_id' => $offer->id, 'status' => 'sent']))
        ->toThrow(QueryException::class);
    expect(Application::count())->toBe(1);
});

it('blocks an under-18 without a linked guardian and explains why', function () {
    $minor = dataPlayer(16);
    $offer = Offer::factory()->published()->create(['age_min' => 16, 'age_max' => 18, 'type' => 'academy_place']);

    expect($minor->canApply($offer))->toBeFalse()
        ->and($minor->applyBlockReason($offer))->toBe('guardian_required');
    expect(fn () => Application::submit($minor, $offer))->toThrow(CannotApply::class, 'guardian_required');

    // A link without consent does not count yet.
    $link = Guardian::factory()->pending()->create(['minor_user_id' => $minor->id]);
    expect($minor->canApply($offer))->toBeFalse();

    $link->update(['consent_at' => now()]);
    expect($minor->canApply($offer))->toBeTrue();
    Application::submit($minor, $offer);
    expect($minor->applications()->count())->toBe(1);
});

it('asks a player without a date of birth to add it before applying', function () {
    $player = dataPlayer(null);
    $offer = Offer::factory()->published()->create();
    expect($player->applyBlockReason($offer))->toBe('date_of_birth_required');
});

it('refuses closed offers, the wrong role and suspended accounts', function () {
    $player = dataPlayer(21);
    $draft = Offer::factory()->create();
    $coachJob = Offer::factory()->forCoaches()->published()->create();
    $open = Offer::factory()->published()->create();

    expect($player->applyBlockReason($draft))->toBe('offer_closed')
        ->and($player->applyBlockReason($coachJob))->toBe('wrong_role');

    $player->update(['status' => 'suspended']);
    expect($player->applyBlockReason($open))->toBe('suspended');
});

it('records every status change in the history', function () {
    $application = Application::submit(dataPlayer(21), Offer::factory()->published()->create());
    $clubUser = User::factory()->club()->create();
    $application->moveTo('seen', $clubUser);
    $application->moveTo('trial_offered', $clubUser, 'Trial on Monday');

    expect($application->fresh()->status)->toBe('trial_offered')
        ->and($application->statusHistory()->pluck('to_status')->all())->toBe(['sent', 'seen', 'trial_offered']);
    expect(fn () => $application->moveTo('hired'))->toThrow(ValidationException::class);
});

// ---- Media of minors -------------------------------------------------------

it('never makes a minor\'s media public', function () {
    $minor = dataPlayer(15);
    $media = Media::factory()->create(['user_id' => $minor->id, 'visibility' => 'public']);
    expect($media->fresh()->visibility)->toBe('verified_clubs');

    $media->update(['visibility' => 'public']);
    expect($media->fresh()->visibility)->toBe('verified_clubs');
});

it('locks down existing public media when a date of birth shows the user is a minor', function () {
    $player = dataPlayer(null);
    $media = Media::factory()->create(['user_id' => $player->id, 'visibility' => 'public']);
    expect($media->fresh()->visibility)->toBe('public');

    $player->playerProfile->update(['date_of_birth' => now()->subYears(16)->toDateString()]);
    expect($media->fresh()->visibility)->toBe('verified_clubs');
});

// ---- Codes, completeness, reports -----------------------------------------

it('rejects codes that are not in the shared lists', function () {
    expect(fn () => PlayerProfile::factory()->create(['position' => 'libero']))->toThrow(ValidationException::class);
    expect(fn () => PlayerProfile::factory()->create(['origin_country' => 'XX']))->toThrow(ValidationException::class);
    expect(fn () => User::factory()->create(['role' => 'manager']))->toThrow(ValidationException::class);
    expect(fn () => Offer::factory()->create(['type' => 'free_lunch']))->toThrow(ValidationException::class);
    expect(fn () => Offer::factory()->create(['age_min' => 20, 'age_max' => 18]))->toThrow(ValidationException::class);
});

it('updates profile completeness as items are added', function () {
    $profile = PlayerProfile::factory()->create(['bio' => null, 'current_club' => null]);
    $base = $profile->completeness;
    expect($base)->toBe(45); // passport fields only: no bio, club, career, video or photo

    Media::factory()->create(['user_id' => $profile->user_id]);
    expect($profile->fresh()->completeness)->toBe($base + 20);

    App\Models\CareerEntry::factory()->create(['player_profile_id' => $profile->id]);
    expect($profile->fresh()->completeness)->toBe($base + 30);
});

it('hides an offer at once when it is reported for asking money', function () {
    $offer = Offer::factory()->published()->create();
    Report::factory()->anonymous()->create([
        'type' => 'asks_for_money', 'reportable_type' => $offer->getMorphClass(), 'reportable_id' => $offer->id,
    ]);
    expect($offer->fresh()->status)->toBe('hidden');
    $this->assertDatabaseHas('audit_log', ['action' => 'offer.hidden', 'target_id' => $offer->id, 'actor_id' => null]);
});

it('never reveals an anonymous reporter', function () {
    $report = Report::factory()->anonymous()->create();
    expect($report->visibleReporter())->toBeNull()
        ->and($report->toArray())->not->toHaveKey('reporter_id');
    expect(Report::factory()->create()->visibleReporter())->toBeInstanceOf(User::class);
});
