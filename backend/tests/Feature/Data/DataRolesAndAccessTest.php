<?php

// B9 (applicants keep read access to their offer), Q11 (losing verification hides offers), extra roles.

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Club;
use App\Models\Guardian;
use App\Models\Media;
use App\Models\Offer;
use App\Models\PlayerProfile;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

function rolesPlayer(int $age = 22): User
{
    return PlayerProfile::factory()->aged($age)->create()->user->fresh();
}

// ---- B9 -----------------------------------------------------------------------

it('B9: lets an applicant and their guardian view the offer after it closes, is hidden or the club loses verification', function () {
    $admin = User::factory()->admin()->create();
    $club = Club::factory()->verified()->create();
    $offer = Offer::factory()->published()->create(['club_id' => $club->id, 'age_min' => 15, 'age_max' => 25]);
    $applicant = rolesPlayer();
    Application::submit($applicant, $offer);

    $ward = rolesPlayer(16);
    $guardian = User::factory()->create();
    Guardian::factory()->create(['guardian_user_id' => $guardian->id, 'minor_user_id' => $ward->id]);
    Application::submit($ward, $offer);
    $pendingGuardian = User::factory()->create();
    Guardian::factory()->pending()->create(['guardian_user_id' => $pendingGuardian->id, 'minor_user_id' => $ward->id]);

    $other = rolesPlayer();
    $check = function () use ($offer, $applicant, $guardian, $pendingGuardian, $other) {
        $offer->refresh();
        expect($offer->isPubliclyVisible())->toBeFalse()
            ->and(Gate::forUser($applicant)->allows('view', $offer))->toBeTrue()
            ->and(Gate::forUser($guardian)->allows('view', $offer))->toBeTrue()
            ->and(Gate::forUser($pendingGuardian)->allows('view', $offer))->toBeFalse()
            ->and(Gate::forUser($other)->allows('view', $offer))->toBeFalse()
            ->and(Gate::forUser(null)->allows('view', $offer))->toBeFalse()
            ->and(Gate::forUser($applicant)->allows('update', $offer))->toBeFalse()
            ->and(Offer::publiclyVisible()->whereKey($offer->id)->exists())->toBeFalse();
    };

    // closed (deadline passed)
    Offer::query()->whereKey($offer->id)->update(['deadline' => now()->subDay()->toDateString()]);
    $check();

    // hidden by an admin
    Offer::query()->whereKey($offer->id)->update(['deadline' => now()->addDays(5)->toDateString()]);
    $offer->refresh()->hide($admin);
    $check();

    // club loses verification
    Offer::query()->whereKey($offer->id)->update(['status' => 'published']);
    Club::query()->whereKey($club->id)->update(['verification_status' => 'rejected']);
    $check();
});

// ---- Q11 ----------------------------------------------------------------------

it('Q11: rejecting or unverifying a club hides its published offers with the admin as actor', function (string $action) {
    $admin = User::factory()->admin()->create();
    $club = Club::factory()->verified()->create();
    $live = Offer::factory()->published()->count(2)->create(['club_id' => $club->id]);
    $draft = Offer::factory()->create(['club_id' => $club->id]);
    $other = Offer::factory()->published()->create();

    $club->{$action}($admin);

    expect($live->map(fn ($o) => $o->fresh()->status)->unique()->all())->toBe(['hidden'])
        ->and($draft->fresh()->status)->toBe('draft')
        ->and($other->fresh()->status)->toBe('published');
    expect(AuditLog::where('action', 'offer.hidden')->where('actor_id', $admin->id)->count())->toBe(2)
        ->and(AuditLog::where('action', 'club.'.($action === 'reject' ? 'rejected' : 'pending'))->count())->toBe(1);
})->with(['reject', 'unverify']);

it('Q11: re-verifying a club does not republish its hidden offers', function () {
    $admin = User::factory()->admin()->create();
    $club = Club::factory()->verified()->create();
    $offer = Offer::factory()->published()->create(['club_id' => $club->id]);

    $club->reject($admin);
    $club->verify($admin);

    expect($offer->fresh()->status)->toBe('hidden')
        ->and($offer->fresh()->canBePublished())->toBeTrue();
});

it('Q11: only admins can unverify a club', function () {
    $club = Club::factory()->verified()->create();
    expect(fn () => $club->unverify(rolesPlayer()))->toThrow(Illuminate\Auth\Access\AuthorizationException::class);
    expect($club->fresh()->isVerified())->toBeTrue();
});

// ---- Extra roles ------------------------------------------------------------------

it('accepts the new role codes and has a helper for each', function () {
    $helpers = ['academy' => 'isAcademy', 'agent' => 'isAgent', 'scout' => 'isScout', 'photographer' => 'isPhotographer', 'sponsor' => 'isSponsor'];
    foreach ($helpers as $role => $method) {
        $user = User::factory()->role($role)->create();
        expect($user->{$method}())->toBeTrue();
        foreach (array_diff($helpers, [$method]) as $otherMethod) {
            expect($user->{$otherMethod}())->toBeFalse();
        }
    }
    expect(User::factory()->role('academy')->create()->isClub())->toBeTrue()
        ->and(User::factory()->role('agent')->create()->isClub())->toBeFalse();
});

it('lets an academy user manage an academy club like a club user', function () {
    $academyClub = Club::factory()->verified()->create(['level' => 'academy']);
    $user = User::factory()->role('academy')->create();
    $academyClub->members()->attach($user->id);
    $offer = Offer::factory()->create(['club_id' => $academyClub->id, 'type' => 'academy_place', 'age_min' => 16, 'age_max' => 18]);
    $app = Application::submit(rolesPlayer(18), tap($offer)->publish());

    expect($academyClub->isAcademy())->toBeTrue()
        ->and($user->isMemberOfVerifiedClub())->toBeTrue()
        ->and(Gate::forUser($user)->allows('create', [Offer::class, $academyClub]))->toBeTrue()
        ->and(Gate::forUser($user)->allows('update', $offer))->toBeTrue()
        ->and(Gate::forUser($user)->allows('view', $app))->toBeTrue()
        ->and(Gate::forUser($user)->allows('updateStatus', $app))->toBeTrue();
});

it('refuses applications from agents, scouts, photographers, sponsors, clubs and academies', function () {
    $offer = Offer::factory()->published()->create();
    foreach (['agent', 'scout', 'photographer', 'sponsor', 'club', 'academy', 'admin'] as $role) {
        expect(User::factory()->role($role)->create()->applyBlockReason($offer))->toBe('wrong_role');
    }
});

it('does not show verified-clubs media to scouts and agents yet (no verification for them)', function () {
    $media = Media::factory()->verifiedClubsOnly()->create(['user_id' => rolesPlayer()->id]);
    foreach (['scout', 'agent', 'photographer', 'sponsor'] as $role) {
        expect(Gate::forUser(User::factory()->role($role)->create())->allows('view', $media))->toBeFalse();
    }
});
