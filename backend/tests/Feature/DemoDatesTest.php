<?php

use App\Models\Club;
use App\Models\Offer;
use App\Models\Report;
use App\Models\Scholarship;
use App\Models\User;
use App\Models\VirtualTrial;
use App\Services\DemoDates;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

// B57: demo deadlines and `php artisan demo:refresh-dates` (test site only).

function ddOffer(string $club): Offer
{
    return Offer::whereHas('club', fn ($q) => $q->where('name', $club))->whereNull('created_by')->sole();
}

/** Every deadline / published_at of the database, to compare before and after. */
function ddSnapshot(): array
{
    return [
        Offer::orderBy('id')->get(['id', 'status', 'deadline', 'published_at'])->map(fn ($o) => [$o->id, $o->status, $o->deadline?->toDateString(), $o->published_at?->toDateTimeString()])->all(),
        VirtualTrial::orderBy('id')->get(['id', 'status', 'deadline'])->map(fn ($t) => [$t->id, $t->status, $t->deadline?->toDateString()])->all(),
        Scholarship::orderBy('id')->pluck('deadline', 'id')->map(fn ($d) => $d?->toDateString())->all(),
        DB::table('scholarship_applications')->orderBy('id')->pluck('deadline', 'id')->all(),
    ];
}

it('seeds every demo deadline 6 to 12 months ahead', function () {
    $this->seed(DemoSeeder::class);

    $offers = Offer::whereNull('created_by')->get();
    expect(Offer::open()->count())->toBe(13)
        ->and($offers->every(fn ($o) => $o->deadline->between(today()->addDays(180), today()->addDays(365))))->toBeTrue()
        ->and(VirtualTrial::publiclyVisible()->count())->toBe(3)
        ->and(VirtualTrial::all()->every(fn ($t) => $t->deadline->gte(today()->addDays(180))))->toBeTrue()
        ->and(Scholarship::all()->every(fn ($s) => $s->deadline->gte(today()->addDays(180))))->toBeTrue()
        ->and(ddOffer('FC Rivière-Nord')->deadline->toDateString())->toBe(today()->addDays(DemoDates::OFFERS['FC Rivière-Nord'][4])->toDateString())
        ->and(Offer::open()->get()->filter->is_new->count())->toBe(2);

    // Right after seeding there is nothing to refresh.
    $before = ddSnapshot();
    expect(Artisan::call('demo:refresh-dates'))->toBe(0)
        ->and(Artisan::output())->toContain('Demo offers: 0 moved');
    expect(ddSnapshot())->toBe($before);
});

it('reopens the demo offers, trials and scholarships that went stale, and is idempotent', function () {
    $this->seed(DemoSeeder::class);
    $this->travel(400)->days();
    expect(Offer::open()->count())->toBe(0)->and(VirtualTrial::publiclyVisible()->count())->toBe(0)
        ->and(Scholarship::publiclyVisible()->count())->toBe(0);

    expect(Artisan::call('demo:refresh-dates'))->toBe(0);
    $output = Artisan::output();
    expect($output)->toContain('Demo offers: 14 moved (13 back on the board)')
        ->and($output)->toContain('Demo virtual trials: 3 moved')
        ->and($output)->toContain('Demo scholarships: 3 moved (1 tracker lines)')
        ->and($output)->toContain('Demo club scholarships: 2 moved (2 tracker lines), 0 already fine, 0 left as they are');

    $riviere = ddOffer('FC Rivière-Nord');
    expect(Offer::open()->count())->toBe(13)
        ->and($riviere->isOpen())->toBeTrue()
        ->and($riviere->deadline->toDateString())->toBe(today()->addDays(270)->toDateString())
        ->and($riviere->applications()->count())->toBe(4)
        ->and(Offer::open()->get()->filter->is_new->count())->toBe(2)
        ->and(VirtualTrial::publiclyVisible()->count())->toBe(3)
        // The three Contactfoot demo scholarships and the two the demo clubs posted.
        ->and(Scholarship::publiclyVisible()->count())->toBe(5)
        // The Étoile de Kribi draft can be published again once its club is verified.
        ->and(Offer::where('status', 'draft')->sole()->deadline->gte(today()->addDays(180)))->toBeTrue();
    $yaya = User::firstWhere('email', 'test@example.com');
    $tracked = $yaya->scholarshipApplications()->with('scholarship')->sole();
    expect($tracked->deadline->toDateString())->toBe($tracked->scholarship->deadline->toDateString());
    $ward = User::firstWhere('email', 'ward@example.com');
    expect($ward->trialBlockReason(VirtualTrial::whereHas('club', fn ($q) => $q->where('name', 'Académie Horizon'))->sole()))->toBeNull();

    // A second run the same day changes nothing.
    $after = ddSnapshot();
    expect(Artisan::call('demo:refresh-dates'))->toBe(0)
        ->and(Artisan::output())->toContain('Demo offers: 0 moved (0 back on the board), 14 already fine');
    expect(ddSnapshot())->toBe($after);
});

it('never touches rows of real users, nor offers posted through the site', function () {
    $this->seed(DemoSeeder::class);
    $clubUser = User::firstWhere('email', 'club@example.com');
    $riviere = Club::firstWhere('name', 'FC Rivière-Nord');

    // A real club with the same name and country, its own member and an offer.
    $real = Club::factory()->verified()->create(['name' => 'FC Rivière-Nord', 'country' => 'BE']);
    $realUser = User::factory()->club()->create();
    $real->members()->attach($realUser->id, ['member_role' => 'owner']);
    $realOffer = Offer::factory()->create(['club_id' => $real->id, 'created_by' => null, 'role' => 'player', 'type' => 'trial',
        'position' => 'attacking_midfielder', 'country' => 'BE', 'deadline' => today()->addDays(10)]);
    $realOffer->publish();
    $realTrial = VirtualTrial::create(['club_id' => $real->id, 'created_by' => $realUser->id, 'title' => 'Strikers aged 18 to 23',
        'country' => 'BE', 'age_min' => 18, 'age_max' => 23, 'drills' => ['sprint', 'shots'], 'deadline' => today()->addDays(10), 'free_trial_declared' => true]);
    // An offer club@ posted through My posted offers (created_by set) on the demo club.
    $posted = Offer::factory()->create(['club_id' => $riviere->id, 'created_by' => $clubUser->id, 'role' => 'player', 'type' => 'trial',
        'position' => 'attacking_midfielder', 'country' => 'BE', 'deadline' => today()->addDays(10)]);
    $posted->publish();
    // A scholarship that is not a demo one.
    $scholarship = Scholarship::create(['institution' => 'Lakeshore State University', 'country' => 'US', 'level' => 'ncaa_d2',
        'funding' => 'partial', 'deadline' => today()->addDays(10), 'is_demo' => false]);

    $this->travel(400)->days();
    expect(Artisan::call('demo:refresh-dates'))->toBe(0);

    expect($realOffer->fresh()->deadline->toDateString())->toBe(today()->subDays(390)->toDateString())
        ->and($realTrial->fresh()->deadline->toDateString())->toBe(today()->subDays(390)->toDateString())
        ->and($posted->fresh()->deadline->toDateString())->toBe(today()->subDays(390)->toDateString())
        ->and($scholarship->fresh()->deadline->toDateString())->toBe(today()->subDays(390)->toDateString())
        ->and(Offer::where('club_id', $riviere->id)->whereNull('created_by')->sole()->isOpen())->toBeTrue();

    // A demo club that a real user joined is no longer treated as demo.
    $atlas = Club::firstWhere('name', 'Atlas Union FC');
    $atlas->members()->attach($realUser->id, ['member_role' => 'staff']);
    $this->travel(400)->days();
    Artisan::call('demo:refresh-dates');
    expect(ddOffer('Atlas Union FC')->isOpen())->toBeFalse()->and(ddOffer('SK Nordvik')->isOpen())->toBeTrue();
});

it('keeps hidden, removed, reported and closed demo offers as they are, and respects verification', function () {
    $this->seed(DemoSeeder::class);
    $admin = User::firstWhere('email', 'admin@example.com');
    $hidden = Offer::where('status', 'hidden')->sole(); // the reported "visa guaranteed" offer
    $removed = ddOffer('EC Litoral');
    $removed->remove($admin, 'test');
    $reported = ddOffer('Al-Sahel SC');
    Report::create(['reporter_id' => User::firstWhere('email', 'test@example.com')->id, 'type' => 'fake_club',
        'reportable_type' => $reported->getMorphClass(), 'reportable_id' => $reported->id, 'description' => 'Looks fake.']);
    $closed = ddOffer('SK Nordvik');
    $closed->forceFill(['status' => 'closed'])->save(); // as closeByClub() does (the demo club has no member)
    $unverified = ddOffer('Harbour City FC');
    // The club lost its verification without the offer being hidden yet (column only): the model refuses to reopen it.
    $unverified->club->forceFill(['verification_status' => 'pending'])->saveQuietly();
    $snap = fn (Offer $o) => [$o->fresh()->status, $o->fresh()->deadline->toDateString()];
    $before = [$snap($hidden), $snap($removed), $snap($reported), $snap($unverified)];

    $this->travel(400)->days();
    expect(Artisan::call('demo:refresh-dates'))->toBe(0);
    $output = Artisan::output();

    expect([$snap($hidden), $snap($removed), $snap($reported), $snap($unverified)])->toBe($before)
        ->and($output)->toContain('open report')
        ->and($output)->toContain('club_not_verified')
        ->and(Offer::publiclyVisible()->whereKey([$hidden->id, $removed->id, $reported->id, $unverified->id, $closed->id])->count())->toBe(0);
    // Closed by the club: stays closed, but its deadline moved so the club can reopen it.
    expect($closed->fresh()->status)->toBe('closed')->and($closed->fresh()->deadline->gte(today()->addDays(180)))->toBeTrue();
});

it('refuses to run on the live site and changes nothing', function () {
    $this->seed(DemoSeeder::class);
    $this->travel(400)->days();
    $before = ddSnapshot();

    app()->detectEnvironment(fn () => 'production');
    expect(Artisan::call('demo:refresh-dates'))->toBe(1)
        ->and(Artisan::output())->toContain('Refused');
    expect(fn () => DemoDates::refresh())->toThrow(RuntimeException::class);
    app()->detectEnvironment(fn () => 'testing');

    expect(ddSnapshot())->toBe($before)->and(Offer::open()->count())->toBe(0);
});

it('keeps a demo trial whose club lost its verification, and finishes the run (B58)', function () {
    $this->seed(DemoSeeder::class);
    $admin = User::firstWhere('email', 'admin@example.com');
    $lakeshore = Club::firstWhere('name', 'Lakeshore United');
    $lakeshore->unverify($admin, 'test'); // hides its offers; its virtual trial stays "published" (hidden by the club check)
    $trial = VirtualTrial::where('club_id', $lakeshore->id)->sole();
    $before = $trial->deadline->toDateString();

    $this->travel(400)->days();
    expect(Artisan::call('demo:refresh-dates'))->toBe(0);
    $output = Artisan::output();

    expect($output)->toContain('Demo virtual trials: 2 moved, 0 already fine, 1 left as they are')
        ->and($output)->toContain("Virtual trial #{$trial->id} (Lakeshore United) kept: club_not_verified")
        ->and($output)->toContain('Demo scholarships: 3 moved')
        ->and($trial->fresh()->deadline->toDateString())->toBe($before);
});

it('leaves a trial the club posts later with the demo title alone (B59)', function () {
    $this->seed(DemoSeeder::class);
    $riviere = Club::firstWhere('name', 'FC Rivière-Nord');
    $posted = VirtualTrial::create(['club_id' => $riviere->id, 'created_by' => User::firstWhere('email', 'club@example.com')->id,
        'title' => 'Strikers aged 18 to 23', 'country' => 'BE', 'age_min' => 18, 'age_max' => 23, 'drills' => ['sprint', 'shots'],
        'deadline' => today()->addDays(10), 'free_trial_declared' => true]);

    $this->travel(400)->days();
    expect(Artisan::call('demo:refresh-dates'))->toBe(0)
        ->and(Artisan::output())->toContain('Demo virtual trials: 3 moved');

    expect($posted->fresh()->deadline->toDateString())->toBe(today()->subDays(390)->toDateString())
        ->and(VirtualTrial::where('club_id', $riviere->id)->orderBy('id')->first()->isOpen())->toBeTrue();
});
