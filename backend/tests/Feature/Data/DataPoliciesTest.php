<?php

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Club;
use App\Models\CoachProfile;
use App\Models\Guardian;
use App\Models\Media;
use App\Models\Offer;
use App\Models\PlayerProfile;
use App\Models\Report;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

function clubWithMember(bool $verified = true): array
{
    $club = $verified ? Club::factory()->verified()->create() : Club::factory()->create();
    $member = User::factory()->club()->create();
    $club->members()->attach($member->id);

    return [$club, $member];
}

function adultPlayer(): User
{
    return PlayerProfile::factory()->aged(22)->create()->user->fresh();
}

it('shows a club only the applications to its own offers', function () {
    [$clubA, $memberA] = clubWithMember();
    [$clubB, $memberB] = clubWithMember();
    $player = adultPlayer();
    $appA = Application::submit($player, Offer::factory()->published()->create(['club_id' => $clubA->id]));
    $appB = Application::submit($player, Offer::factory()->published()->create(['club_id' => $clubB->id]));

    expect(Gate::forUser($memberA)->allows('view', $appA))->toBeTrue()
        ->and(Gate::forUser($memberA)->allows('view', $appB))->toBeFalse()
        ->and(Gate::forUser($memberA)->allows('updateStatus', $appA))->toBeTrue()
        ->and(Gate::forUser($memberA)->allows('updateStatus', $appB))->toBeFalse()
        ->and(Gate::forUser($player)->allows('view', $appB))->toBeTrue()
        ->and(Gate::forUser($player)->allows('updateStatus', $appB))->toBeFalse();

    expect(Application::visibleTo($memberA)->pluck('id')->all())->toBe([$appA->id])
        ->and(Application::visibleTo($player)->count())->toBe(2)
        ->and(Application::visibleTo(User::factory()->admin()->create())->count())->toBe(2)
        ->and(Application::visibleTo(adultPlayer())->count())->toBe(0);
});

it('lets a guardian see the applications of their ward', function () {
    $minor = PlayerProfile::factory()->minor(16)->create()->user->fresh();
    $guardian = User::factory()->create();
    Guardian::factory()->create(['guardian_user_id' => $guardian->id, 'minor_user_id' => $minor->id]);
    $app = Application::submit($minor, Offer::factory()->published()->create(['age_min' => 15, 'age_max' => 18]));

    expect(Gate::forUser($guardian)->allows('view', $app))->toBeTrue()
        ->and(Application::visibleTo($guardian)->pluck('id')->all())->toBe([$app->id]);
});

it('returns the reason code when applying is refused', function () {
    $minor = PlayerProfile::factory()->minor(16)->create()->user->fresh();
    $response = Gate::forUser($minor)->inspect('create', [Application::class, Offer::factory()->published()->create(['age_min' => 15, 'age_max' => 18])]);
    expect($response->denied())->toBeTrue()->and($response->message())->toBe('guardian_required');
});

it('shows verified-clubs media only to the owner, admins and verified clubs', function () {
    $owner = adultPlayer();
    $media = Media::factory()->verifiedClubsOnly()->create(['user_id' => $owner->id]);
    [, $verifiedMember] = clubWithMember(true);
    [, $pendingMember] = clubWithMember(false);

    expect(Gate::forUser($owner)->allows('view', $media))->toBeTrue()
        ->and(Gate::forUser(User::factory()->admin()->create())->allows('view', $media))->toBeTrue()
        ->and(Gate::forUser($verifiedMember)->allows('view', $media))->toBeTrue()
        ->and(Gate::forUser($pendingMember)->allows('view', $media))->toBeFalse()
        ->and(Gate::forUser(adultPlayer())->allows('view', $media))->toBeFalse()
        ->and(Gate::forUser(null)->allows('view', $media))->toBeFalse();

    $public = Media::factory()->create(['user_id' => $owner->id, 'visibility' => 'public']);
    expect(Gate::forUser(null)->allows('view', $public))->toBeTrue();
});

it('never shows a minor\'s media to the public', function () {
    $minor = PlayerProfile::factory()->minor(16)->create()->user->fresh();
    $media = Media::factory()->create(['user_id' => $minor->id, 'visibility' => 'public']);

    expect(Gate::forUser(null)->allows('view', $media))->toBeFalse()
        ->and(Gate::forUser(adultPlayer())->allows('view', $media))->toBeFalse()
        ->and(Gate::forUser($minor)->allows('view', $media))->toBeTrue();
});

it('lets only admins verify clubs, moderate reports and read the audit log', function () {
    $admin = User::factory()->admin()->create();
    [$club, $member] = clubWithMember(false);
    $report = Report::factory()->create();
    $log = AuditLog::factory()->create();

    foreach ([$member, adultPlayer(), User::factory()->coach()->create()] as $user) {
        expect(Gate::forUser($user)->allows('verify', $club))->toBeFalse()
            ->and(Gate::forUser($user)->allows('viewAny', Report::class))->toBeFalse()
            ->and(Gate::forUser($user)->allows('moderate', $report))->toBeFalse()
            ->and(Gate::forUser($user)->allows('viewAny', AuditLog::class))->toBeFalse()
            ->and(Gate::forUser($user)->allows('view', $log))->toBeFalse();
    }

    expect(Gate::forUser($admin)->allows('verify', $club))->toBeTrue()
        ->and(Gate::forUser($admin)->allows('viewAny', Report::class))->toBeTrue()
        ->and(Gate::forUser($admin)->allows('moderate', $report))->toBeTrue()
        ->and(Gate::forUser($admin)->allows('viewAny', AuditLog::class))->toBeTrue()
        ->and(Gate::forUser($admin)->allows('delete', $log))->toBeFalse();
});

it('lets a user edit only their own profile', function () {
    $profile = PlayerProfile::factory()->create();
    $coach = CoachProfile::factory()->create();

    expect(Gate::forUser($profile->user)->allows('update', $profile))->toBeTrue()
        ->and(Gate::forUser(adultPlayer())->allows('update', $profile))->toBeFalse()
        ->and(Gate::forUser(User::factory()->admin()->create())->allows('update', $profile))->toBeFalse()
        ->and(Gate::forUser($coach->user)->allows('update', $coach))->toBeTrue()
        ->and(Gate::forUser($profile->user)->allows('update', $coach))->toBeFalse();
});

it('lets club members manage only their own offers and publish only when allowed', function () {
    [$club, $member] = clubWithMember(true);
    [$pendingClub, $pendingMember] = clubWithMember(false);
    $own = Offer::factory()->create(['club_id' => $club->id]);
    $draftOfPending = Offer::factory()->create(['club_id' => $pendingClub->id]);

    expect(Gate::forUser($member)->allows('update', $own))->toBeTrue()
        ->and(Gate::forUser($member)->allows('publish', $own))->toBeTrue()
        ->and(Gate::forUser($member)->allows('update', $draftOfPending))->toBeFalse()
        ->and(Gate::forUser($pendingMember)->allows('create', [Offer::class, $pendingClub]))->toBeTrue()
        ->and(Gate::forUser($pendingMember)->allows('publish', $draftOfPending))->toBeFalse()
        ->and(Gate::forUser(null)->allows('view', $own))->toBeFalse()
        ->and(Gate::forUser($member)->allows('moderate', $own))->toBeFalse()
        ->and(Gate::forUser(User::factory()->admin()->create())->allows('moderate', $own))->toBeTrue();

    $own->publish();
    expect(Gate::forUser(null)->allows('view', $own))->toBeTrue();
});

it('keeps pending clubs and minors\' passports out of public view', function () {
    [$pendingClub, $member] = clubWithMember(false);
    expect(Gate::forUser(null)->allows('view', $pendingClub))->toBeFalse()
        ->and(Gate::forUser($member)->allows('view', $pendingClub))->toBeTrue();

    $minorProfile = PlayerProfile::factory()->minor(15)->create();
    [, $verifiedMember] = clubWithMember(true);
    expect(Gate::forUser(null)->allows('view', $minorProfile))->toBeFalse()
        ->and(Gate::forUser($verifiedMember)->allows('view', $minorProfile))->toBeTrue()
        ->and(Gate::forUser(null)->allows('view', PlayerProfile::factory()->aged(25)->create()))->toBeTrue();
});
