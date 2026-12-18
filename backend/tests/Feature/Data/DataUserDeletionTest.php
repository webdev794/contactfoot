<?php

use App\Models\Application;
use App\Models\AuditLog;
use App\Models\CareerEntry;
use App\Models\Club;
use App\Models\ClubDocument;
use App\Models\Guardian;
use App\Models\Media;
use App\Models\Offer;
use App\Models\PlayerProfile;
use App\Models\Report;
use App\Models\User;
use Illuminate\Notifications\Notification;

it('erases a player\'s data and keeps only anonymised audit rows', function () {
    $profile = PlayerProfile::factory()->aged(20)->create();
    $user = $profile->user->fresh();
    CareerEntry::factory()->count(2)->create(['player_profile_id' => $profile->id]);
    $media = Media::factory()->create(['user_id' => $user->id]);
    $offer = Offer::factory()->published()->create();
    $application = Application::submit($user, $offer, 'Hi', $media);
    $application->moveTo('seen');
    $user->savedOffers()->attach(Offer::factory()->published()->create());
    $ward = PlayerProfile::factory()->minor(15)->create()->user;
    Guardian::factory()->create(['guardian_user_id' => $user->id, 'minor_user_id' => $ward->id]);
    $report = Report::factory()->create(['reporter_id' => $user->id]);
    $user->notify(new class extends Notification
    {
        public function via($n)
        {
            return ['database'];
        }

        public function toArray($n)
        {
            return ['key' => 'notifications.test', 'params' => []];
        }
    });
    $log = AuditLog::record($user, 'user.test_action', $offer);

    $user->delete();

    expect(PlayerProfile::count())->toBe(1) // only the ward's
        ->and(CareerEntry::count())->toBe(0)
        ->and(Media::where('user_id', $user->id)->count())->toBe(0)
        ->and(Application::count())->toBe(0)
        ->and(DB::table('application_status_history')->count())->toBe(0)
        ->and(DB::table('saved_offers')->count())->toBe(0)
        ->and(Guardian::count())->toBe(0)
        // The ward is told a guardian link was removed (no name: the account is erased, Q20).
        ->and(DB::table('notifications')->where('notifiable_id', $user->id)->count())->toBe(0)
        ->and(DB::table('notifications')->pluck('type')->all())->toBe(['notifications.guardian_removed'])
        ->and($ward->fresh()->notifications()->count())->toBe(1);

    expect($log->fresh())->not->toBeNull()->and($log->fresh()->actor_id)->toBeNull();
    expect($report->fresh()->reporter_id)->toBeNull();
    expect(Offer::find($offer->id))->not->toBeNull();
});

it('keeps the club and its offers when a club member deletes their account', function () {
    $club = Club::factory()->verified()->create();
    $member = User::factory()->club()->create();
    $club->members()->attach($member->id);
    $offer = Offer::factory()->published()->create(['club_id' => $club->id, 'created_by' => $member->id]);

    $member->delete();

    expect($club->fresh())->not->toBeNull()
        ->and($club->members()->count())->toBe(0)
        ->and($offer->fresh()->created_by)->toBeNull();
});

it('removes offers, applications and documents when a club is deleted', function () {
    $club = Club::factory()->verified()->create();
    $offer = Offer::factory()->published()->create(['club_id' => $club->id]);
    Application::factory()->create(['offer_id' => $offer->id]);
    ClubDocument::factory()->create(['club_id' => $club->id]);

    $club->delete();

    expect(Offer::count())->toBe(0)->and(Application::count())->toBe(0)
        ->and(ClubDocument::count())->toBe(0);
});
