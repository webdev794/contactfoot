<?php

use App\Models\Application;
use App\Models\Club;
use App\Models\Media;
use App\Models\Offer;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

uses(TestCase::class);

// Runs the real command on a temporary SQLite file (RefreshDatabase's transaction forbids migrate:fresh).
beforeEach(function () {
    $this->seedDbFile = sys_get_temp_dir().'/cf-seed-'.uniqid().'.sqlite';
    touch($this->seedDbFile);
    config(['database.connections.sqlite.database' => $this->seedDbFile]);
    DB::purge('sqlite');
});

afterEach(function () {
    DB::purge('sqlite');
    @unlink($this->seedDbFile);
});

it('runs migrate:fresh --seed and builds the demo data', function () {
    expect(Artisan::call('migrate:fresh', ['--seed' => true, '--force' => true]))->toBe(0);

    $accounts = [
        'test@example.com' => 'player', 'coach@example.com' => 'coach', 'club@example.com' => 'club',
        'admin@example.com' => 'admin', 'minor@example.com' => 'player', 'guardian@example.com' => 'player',
        'ward@example.com' => 'player', 'newclub@example.com' => 'club',
        'academy@example.com' => 'academy', 'agent@example.com' => 'agent', 'scout@example.com' => 'scout',
        'photographer@example.com' => 'photographer', 'sponsor@example.com' => 'sponsor',
    ];
    foreach ($accounts as $email => $role) {
        $user = User::where('email', $email)->first();
        expect($user)->not->toBeNull("missing $email")->and($user->role)->toBe($role);
        expect(Hash::check('password', $user->password))->toBeTrue();
    }

    $yaya = User::where('email', 'test@example.com')->first();
    expect($yaya->name)->toBe('Yaya Kouamé')
        ->and($yaya->age())->toBe(21)
        ->and($yaya->playerProfile->position)->toBe('attacking_midfielder')
        ->and($yaya->playerProfile->strong_foot)->toBe('left')
        ->and($yaya->playerProfile->origin_country)->toBe('CI')
        ->and($yaya->playerProfile->plan)->toBe('player_pro')
        ->and($yaya->playerProfile->completeness)->toBe(80)
        ->and($yaya->savedOffers()->first()->club->name)->toBe('FC Rivière-Nord');

    $apps = $yaya->applications()->with('offer.club')->get()->mapWithKeys(fn ($a) => [$a->offer->club->name => $a->status]);
    expect($apps->all())->toEqual(['SK Nordvik' => 'seen', 'Al-Sahel SC' => 'trial_offered']);
    expect(Application::whereHas('offer.club', fn ($q) => $q->where('name', 'Al-Sahel SC'))->first()->statusHistory()->pluck('to_status')->all())
        ->toBe(['sent', 'seen', 'trial_offered']);

    $notes = $yaya->notifications()->orderByDesc('created_at')->get();
    // Message notifications come from the demo conversations (DemoSeeder::conversations() and sponsorConversation():
    // Sahel Telecom's first message, which Yaya answered, is read; its latest one is not).
    expect($notes)->toHaveCount(8)
        ->and($notes[0]->data)->toBe(['key' => 'notifications.new_match', 'params' => ['percent' => 88, 'club' => 'Kristall FK', 'country' => 'LV']])
        ->and($notes[1]->data['key'].' '.$notes[1]->data['params']['name'])->toBe('notifications.new_message Karim Benali')
        ->and($notes[2]->data['key'].' '.$notes[2]->data['params']['name'])->toBe('notifications.new_message FC Rivière-Nord')
        ->and($notes[3]->data)->toBe(['key' => 'notifications.video_viewed', 'params' => ['club' => 'SK Nordvik']])
        ->and($notes[4]->data['key'].' '.$notes[4]->data['params']['name'])->toBe('notifications.new_message Sahel Telecom')
        ->and($notes[4]->read_at)->toBeNull()
        ->and($notes[5]->data['params']['name'])->toBe('Kwame Asante')
        ->and($notes[5]->read_at)->not->toBeNull()
        ->and($notes[6]->data['key'])->toBe('notifications.trial_reminder')
        ->and($notes[6]->data['params']['city'])->toBe('Dakar')
        ->and($notes[7]->data['params']['name'])->toBe('Sahel Telecom')
        ->and($notes[7]->read_at)->not->toBeNull();

    $minor = User::where('email', 'minor@example.com')->first();
    expect($minor->age())->toBe(16)->and($minor->hasLinkedGuardian())->toBeFalse();
    expect(User::where('email', 'ward@example.com')->first()->hasLinkedGuardian())->toBeTrue();
    expect(Media::where('user_id', $minor->id)->pluck('visibility')->unique()->all())->toBe(['verified_clubs']);

    $clubUser = User::where('email', 'club@example.com')->first();
    expect($clubUser->clubs()->first()->name)->toBe('FC Rivière-Nord')->and($clubUser->isMemberOfVerifiedClub())->toBeTrue();

    expect(Offer::open()->count())->toBe(13)
        ->and(Offer::open()->whereHas('club', fn ($q) => $q->where('verification_status', '!=', 'verified'))->count())->toBe(0)
        ->and(Offer::where('status', 'draft')->count())->toBe(1)
        ->and(Offer::where('status', 'hidden')->count())->toBe(1)
        ->and(Club::where('verification_status', 'pending')->count())->toBe(1)
        ->and(Offer::open()->get()->filter->is_new->count())->toBe(2)
        ->and(Offer::open()->where('deadline', '<', today())->count())->toBe(0);

    expect(User::where('email', 'academy@example.com')->first()->clubs()->pluck('name')->all())->toBe(['Académie Horizon']);

    // Re-seeding is idempotent (no duplicates, nothing lost).
    $counts = fn () => [User::count(), Offer::count(), Application::count(), DB::table('club_members')->count(), DB::table('notifications')->count()];
    $before = $counts();
    expect(Artisan::call('db:seed', ['--force' => true]))->toBe(0);
    expect($counts())->toBe($before);
});
