<?php

// Regression tests for B3-B8 (notes/test.md) and the Q11 helper.

use App\Exceptions\CannotApply;
use App\Exceptions\OfferNotPublishable;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Club;
use App\Models\CoachProfile;
use App\Models\Guardian;
use App\Models\Media;
use App\Models\Offer;
use App\Models\PlayerProfile;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

function fixPlayer(?int $age = 22): User
{
    $f = PlayerProfile::factory();
    $profile = $age === null ? $f->create(['date_of_birth' => null]) : $f->aged($age)->create();

    return $profile->user->fresh();
}

// ---- B3: apply rules on every insert ----------------------------------------

it('B3: refuses Application::create and forceFill()->save() when the apply rules fail', function () {
    $open = Offer::factory()->published()->create(['age_min' => 15, 'age_max' => 25]);
    $insert = fn (User $u, Offer $o) => Application::create(['user_id' => $u->id, 'offer_id' => $o->id]);

    expect(fn () => $insert(fixPlayer(16), $open))->toThrow(CannotApply::class, 'guardian_required');
    expect(fn () => (new Application)->forceFill(['user_id' => fixPlayer(16)->id, 'offer_id' => $open->id])->save())
        ->toThrow(CannotApply::class, 'guardian_required');
    expect(fn () => $insert(fixPlayer(null), $open))->toThrow(CannotApply::class, 'date_of_birth_required');

    $suspended = fixPlayer();
    $suspended->update(['status' => 'suspended']);
    expect(fn () => $insert($suspended, $open))->toThrow(CannotApply::class, 'suspended');

    $coach = CoachProfile::factory()->create()->user;
    expect(fn () => $insert($coach, $open))->toThrow(CannotApply::class, 'wrong_role');
    expect(fn () => $insert(fixPlayer(), Offer::factory()->create()))->toThrow(CannotApply::class, 'offer_closed');

    // pending (unconsented) guardian link still refused; consented link allowed
    $minor = fixPlayer(16);
    $link = Guardian::factory()->pending()->create(['minor_user_id' => $minor->id]);
    expect(fn () => $insert($minor, $open))->toThrow(CannotApply::class, 'guardian_required');
    $link->update(['consent_at' => now()]);
    expect($insert($minor, $open)->exists)->toBeTrue();

    expect(Application::count())->toBe(1);
});

// ---- B4 / B7: read side is safe even after builder updates -------------------

it('B4: never lists an offer pushed to published by a builder update', function () {
    $pendingClubDraft = Offer::factory()->create(['club_id' => Club::factory()->create()->id]);
    $noTrial = Offer::factory()->create(['free_trial_declared' => false]);
    $noDeadline = Offer::factory()->create(['deadline' => null]);
    $past = Offer::factory()->create(['deadline' => now()->subDay()->toDateString()]);
    $good = Offer::factory()->published()->create();

    Offer::query()->whereKey([$pendingClubDraft->id, $noTrial->id, $noDeadline->id, $past->id])->update(['status' => 'published']);
    DB::table('offers')->where('id', $pendingClubDraft->id)->update(['status' => 'published']);

    expect(Offer::publiclyVisible()->pluck('id')->all())->toBe([$good->id])
        ->and(Offer::open()->pluck('id')->all())->toBe([$good->id]);
    foreach ([$pendingClubDraft, $noTrial, $noDeadline, $past] as $offer) {
        $offer->refresh();
        expect($offer->status)->toBe('published')
            ->and($offer->isPubliclyVisible())->toBeFalse()
            ->and(Gate::forUser(null)->allows('view', $offer))->toBeFalse()
            ->and(fixPlayer()->applyBlockReason($offer))->toBe('offer_closed');
    }
});

it('B4: hides offers of a club that lost its verification, without touching the offers', function () {
    $club = Club::factory()->verified()->create();
    $offer = Offer::factory()->published()->create(['club_id' => $club->id]);
    expect(Offer::publiclyVisible()->count())->toBe(1);

    Club::query()->whereKey($club->id)->update(['verification_status' => 'rejected']);
    expect(Offer::publiclyVisible()->count())->toBe(0)->and($offer->fresh()->isPubliclyVisible())->toBeFalse();
});

it('B7: never lists a minor\'s media publicly, whatever the visibility column says', function () {
    $adult = fixPlayer(25);
    $adultMedia = Media::factory()->create(['user_id' => $adult->id, 'visibility' => 'public']);

    $becomesMinor = fixPlayer(25);
    $media = Media::factory()->create(['user_id' => $becomesMinor->id, 'visibility' => 'public']);
    PlayerProfile::query()->where('user_id', $becomesMinor->id)->update(['date_of_birth' => now()->subYears(15)->toDateString()]);

    $minor = fixPlayer(15);
    $forced = Media::factory()->create(['user_id' => $minor->id]);
    Media::query()->whereKey($forced->id)->update(['visibility' => 'public']);

    $noDob = fixPlayer(null);
    $noDobMedia = Media::factory()->create(['user_id' => $noDob->id, 'visibility' => 'public']);

    expect($media->fresh()->visibility)->toBe('public')
        ->and($forced->fresh()->visibility)->toBe('public');
    expect(Media::publiclyVisible()->pluck('id')->all())->toBe([$adultMedia->id]);
    foreach ([$media, $forced, $noDobMedia] as $m) {
        expect(Gate::forUser(null)->allows('view', $m->fresh()))->toBeFalse();
    }
    expect(Gate::forUser(null)->allows('view', $adultMedia))->toBeTrue();
});

it('B7: lists an adult coach\'s public media and locks it when a coach DOB shows a minor', function () {
    $coach = CoachProfile::factory()->create(['date_of_birth' => now()->subYears(40)->toDateString()]);
    $media = Media::factory()->create(['user_id' => $coach->user_id, 'visibility' => 'public']);
    expect(Media::publiclyVisible()->pluck('id')->all())->toBe([$media->id]);

    $coach->update(['date_of_birth' => now()->subYears(17)->toDateString()]);
    expect($media->fresh()->visibility)->toBe('verified_clubs')
        ->and(Media::publiclyVisible()->count())->toBe(0);
});

// ---- B5: role, type and position fit together --------------------------------

it('B5: refuses offers whose role, type and position do not fit', function () {
    expect(fn () => Offer::factory()->create(['role' => 'coach', 'type' => 'trial', 'position' => 'assistant_coach']))
        ->toThrow(ValidationException::class);
    expect(fn () => Offer::factory()->create(['role' => 'player', 'type' => 'coaching_job', 'position' => 'striker']))
        ->toThrow(ValidationException::class);
    expect(fn () => Offer::factory()->create(['role' => 'player', 'position' => 'goalkeeping_coach']))
        ->toThrow(ValidationException::class);
    expect(fn () => Offer::factory()->forCoaches('striker')->create())->toThrow(ValidationException::class);

    expect(Offer::factory()->forCoaches('goalkeeping_coach')->create()->exists)->toBeTrue()
        ->and(Offer::factory()->create(['position' => null])->exists)->toBeTrue();
});

it('B5: refuses a coach speciality that is a player position and a player position that is a coach speciality', function () {
    expect(fn () => CoachProfile::factory()->create(['speciality' => 'striker']))->toThrow(ValidationException::class);
    expect(fn () => PlayerProfile::factory()->create(['position' => 'head_coach']))->toThrow(ValidationException::class);
});

// ---- B6: admin-only model actions --------------------------------------------

it('B6: refuses hide, remove and licence check by non-admins', function () {
    $offer = Offer::factory()->published()->create();
    $coach = CoachProfile::factory()->create();
    $player = fixPlayer();

    expect(fn () => $offer->hide($player))->toThrow(AuthorizationException::class);
    expect(fn () => $offer->remove($player))->toThrow(AuthorizationException::class);
    expect(fn () => $coach->markLicenceChecked($player))->toThrow(AuthorizationException::class);
    expect($offer->fresh()->status)->toBe('published')
        ->and($coach->fresh()->licence_checked_at)->toBeNull()
        ->and(AuditLog::count())->toBe(0);

    $admin = User::factory()->admin()->create();
    $offer->hide($admin);
    $coach->markLicenceChecked($admin);
    expect($offer->fresh()->status)->toBe('hidden')->and($coach->fresh()->licence_checked)->toBeTrue();
    $offer->remove($admin);
    expect($offer->fresh()->status)->toBe('removed');
});

it('B6: the automatic asks_for_money hide still works with no actor', function () {
    $offer = Offer::factory()->published()->create();
    App\Models\Report::factory()->create([
        'type' => 'asks_for_money', 'reportable_type' => $offer->getMorphClass(), 'reportable_id' => $offer->id,
    ]);
    expect($offer->fresh()->status)->toBe('hidden');
    expect(AuditLog::where('action', 'offer.hidden')->first()->actor_id)->toBeNull();
});

// ---- B8: deadline today allowed, yesterday refused ---------------------------

it('B8: publishes with a deadline of today (closes at the end of the day) and refuses yesterday', function () {
    $today = Offer::factory()->create(['deadline' => today()->toDateString()]);
    $today->publish();
    expect($today->isOpen())->toBeTrue()->and(Offer::publiclyVisible()->pluck('id')->all())->toBe([$today->id]);

    $yesterday = Offer::factory()->create(['deadline' => today()->subDay()->toDateString()]);
    expect(fn () => $yesterday->publish())->toThrow(OfferNotPublishable::class, 'deadline_passed');
});

// ---- Q11 helper ---------------------------------------------------------------

it('Q11: hidePublishedOffers() hides a club\'s live offers when an admin runs it', function () {
    $club = Club::factory()->verified()->create();
    Offer::factory()->published()->count(2)->create(['club_id' => $club->id]);
    Offer::factory()->create(['club_id' => $club->id]); // draft stays draft

    expect(fn () => $club->hidePublishedOffers(fixPlayer()))->toThrow(AuthorizationException::class);
    expect($club->hidePublishedOffers(User::factory()->admin()->create()))->toBe(2);
    expect($club->offers()->pluck('status')->sort()->values()->all())->toBe(['draft', 'hidden', 'hidden']);
});
