<?php

use App\Models\Club;
use App\Models\Guardian;
use App\Models\PlayerProfile;
use App\Models\Scholarship;
use App\Models\ScholarshipApplication;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Inertia\Testing\AssertableInertia as Assert;

// My space › Scholarships: public page, open scholarships (verified clubs only), private tracker with the applying rules.

function scPlayer(int $age = 21): User
{
    return PlayerProfile::factory()->aged($age)->create(['position' => 'striker'])->user->fresh();
}

function scScholarship(array $attributes = []): Scholarship
{
    return Scholarship::create($attributes + [
        'institution' => 'Lakeshore State University', 'country' => 'US', 'level' => 'ncaa_d2',
        'funding' => 'partial', 'deadline' => today()->addMonth()->toDateString(), 'is_demo' => true,
    ]);
}

it('opens Scholarships for guests with the open scholarships and no tracker', function () {
    $s = scScholarship();
    scScholarship(['institution' => 'Closed College', 'deadline' => today()->subDay()->toDateString()]);

    $this->get(route('scholarships'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->component('scholarships/index')
        ->where('mode', 'guest')
        ->has('scholarships', 1)
        ->where('scholarships.0.id', $s->id)
        ->where('scholarships.0.initials', 'LS')
        ->where('scholarships.0.block', null)
        ->where('demo', true)
        ->where('applications', [])
        ->where('block', null));
});

it('shows a club scholarship only while the club is verified', function () {
    $club = Club::factory()->verified()->create();
    scScholarship(['club_id' => $club->id, 'is_demo' => false, 'free_declared' => true]);
    $this->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p->has('scholarships', 1)->where('demo', false));

    $club->forceFill(['verification_status' => 'rejected'])->save();
    $this->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p->has('scholarships', 0));
});

it('lets a player track a scholarship once, change its status and remove it', function () {
    $user = scPlayer();
    $s = scScholarship();

    $this->actingAs($user)->post(route('scholarships.track', $s))->assertSessionHasNoErrors();
    $this->actingAs($user)->post(route('scholarships.track', $s))->assertSessionHasErrors(['scholarship' => 'scholarships.errors.already_tracked']);
    expect($user->scholarshipApplications()->count())->toBe(1);
    $line = $user->scholarshipApplications()->first();
    expect($line->status)->toBe('to_prepare');

    $this->actingAs($user)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p
        ->where('mode', 'player')
        ->where('scholarships.0.tracked', true)
        ->where('applications.0.institution', 'Lakeshore State University')
        ->where('applications.0.level', 'ncaa_d2')
        ->where('applications.0.days_left', (int) today()->diffInDays($s->deadline, false))
        ->where('applications.0.status', 'to_prepare'));

    $this->actingAs($user)->patch(route('scholarships.update', $line), ['status' => 'interview'])->assertSessionHasNoErrors();
    expect($line->fresh()->status)->toBe('interview');
    $this->actingAs($user)->patch(route('scholarships.update', $line), ['status' => 'won'])->assertSessionHasErrors(['status' => 'scholarships.errors.status_invalid']);

    $this->actingAs($user)->delete(route('scholarships.destroy', $line))->assertSessionHasNoErrors();
    expect(ScholarshipApplication::count())->toBe(0);
});

it('lets a player add a university by hand', function () {
    $user = scPlayer();
    $this->actingAs($user)->post(route('scholarships.store'), ['institution' => '  Prairie   Valley College ', 'level' => 'NJCAA', 'deadline' => '2027-02-15'])
        ->assertSessionHasNoErrors();
    $line = $user->scholarshipApplications()->first();
    expect($line->institution)->toBe('Prairie Valley College')->and($line->level)->toBe('NJCAA')
        ->and($line->deadline->toDateString())->toBe('2027-02-15')->and($line->scholarship_id)->toBeNull();

    $this->actingAs($user)->post(route('scholarships.store'), ['institution' => '', 'deadline' => ''])
        ->assertSessionHasErrors(['institution' => 'scholarships.errors.institution_required', 'deadline' => 'scholarships.errors.deadline_required']);
    $this->actingAs($user)->post(route('scholarships.store'), ['institution' => str_repeat('a', 121), 'level' => str_repeat('b', 41), 'deadline' => '15/02/2027'])
        ->assertSessionHasErrors(['institution' => 'scholarships.errors.institution_invalid', 'level' => 'scholarships.errors.level_invalid', 'deadline' => 'scholarships.errors.deadline_invalid']);
    $this->actingAs($user)->post(route('scholarships.store'), ['institution' => 'X', 'deadline' => today()->addYears(6)->toDateString()])
        ->assertSessionHasErrors(['deadline' => 'scholarships.errors.deadline_invalid']);
    expect($user->scholarshipApplications()->count())->toBe(1);
});

it('applies the applying rules: players only, date of birth, guardian for under-18s, age range, open', function () {
    $s = scScholarship();

    $coach = User::factory()->create(['role' => 'coach']);
    $this->actingAs($coach)->post(route('scholarships.track', $s))->assertSessionHasErrors(['scholarship' => 'scholarships.errors.wrong_role']);
    $this->actingAs($coach)->post(route('scholarships.store'), ['institution' => 'X', 'deadline' => '2027-01-01'])->assertSessionHasErrors(['scholarship' => 'scholarships.errors.wrong_role']);
    $this->actingAs($coach)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p->where('mode', 'other')->where('block', null)->where('scholarships.0.block', null));

    $noDob = User::factory()->create(['role' => 'player']);
    $this->actingAs($noDob)->post(route('scholarships.track', $s))->assertSessionHasErrors(['scholarship' => 'scholarships.errors.date_of_birth_required']);
    $this->actingAs($noDob)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p
        ->where('block', 'date_of_birth_required')->where('scholarships.0.block', 'date_of_birth_required'));

    $minor = scPlayer(16);
    $this->actingAs($minor)->post(route('scholarships.track', $s))->assertSessionHasErrors(['scholarship' => 'scholarships.errors.guardian_required']);
    $this->actingAs($minor)->post(route('scholarships.store'), ['institution' => 'X', 'deadline' => '2027-01-01'])->assertSessionHasErrors(['scholarship' => 'scholarships.errors.guardian_required']);
    Guardian::factory()->create(['minor_user_id' => $minor->id]);
    $this->actingAs($minor)->post(route('scholarships.track', $s))->assertSessionHasNoErrors();

    $ranged = scScholarship(['institution' => 'Ranged University', 'age_min' => 18, 'age_max' => 23]);
    $old = scPlayer(30);
    $this->actingAs($old)->post(route('scholarships.track', $ranged))->assertSessionHasErrors(['scholarship' => 'scholarships.errors.age_out_of_range']);
    $this->actingAs(scPlayer(20))->post(route('scholarships.track', $ranged))->assertSessionHasNoErrors();

    $closed = scScholarship(['institution' => 'Closed College', 'deadline' => today()->subDay()->toDateString()]);
    $this->actingAs(scPlayer())->post(route('scholarships.track', $closed))->assertSessionHasErrors(['scholarship' => 'scholarships.errors.scholarship_closed']);

    $suspended = scPlayer();
    $suspended->forceFill(['status' => 'suspended'])->save();
    $this->actingAs($suspended)->post(route('scholarships.track', $s))->assertSessionHasErrors(['scholarship' => 'scholarships.errors.suspended']);
});

it('limits the tracker size', function () {
    $user = scPlayer();
    for ($i = 0; $i < ScholarshipApplication::MAX_PER_USER; $i++) {
        $user->scholarshipApplications()->create(['institution' => "U$i", 'deadline' => '2027-01-01']);
    }
    $this->actingAs($user)->post(route('scholarships.store'), ['institution' => 'One more', 'deadline' => '2027-01-01'])
        ->assertSessionHasErrors(['scholarship' => 'scholarships.errors.too_many']);
});

it('keeps each tracker private', function () {
    $owner = scPlayer();
    $line = $owner->scholarshipApplications()->create(['institution' => 'Mine', 'deadline' => '2027-01-01']);
    $other = scPlayer();

    // Guests are sent to sign in.
    $this->post(route('scholarships.store'), ['institution' => 'X', 'deadline' => '2027-01-01'])->assertRedirect(route('login'));
    $this->post(route('scholarships.track', scScholarship()))->assertRedirect(route('login'));
    $this->patch(route('scholarships.update', $line), ['status' => 'accepted'])->assertRedirect(route('login'));

    $this->actingAs($other)->patch(route('scholarships.update', $line), ['status' => 'accepted'])->assertNotFound();
    $this->actingAs($other)->delete(route('scholarships.destroy', $line))->assertNotFound();
    $this->actingAs($other)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p->where('applications', []));
    expect($line->fresh()->status)->toBe('to_prepare');

});

it('keeps a tracked line when the listing is removed, exports it and erases it with the account', function () {
    $user = scPlayer();
    $s = scScholarship();
    $this->actingAs($user)->post(route('scholarships.track', $s));
    $s->delete();
    $this->actingAs($user)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p
        ->where('applications.0.institution', 'Lakeshore State University')->where('applications.0.scholarship_id', null));

    expect($this->actingAs($user)->getJson(route('account.export'))->json('scholarshipApplications'))->toHaveCount(1);
    $user->delete();
    expect(ScholarshipApplication::count())->toBe(0);
});

it('seeds the three demo scholarships once, also on a database seeded before', function () {
    $this->seed(DemoSeeder::class);
    // The prototype's three universities, and the two scholarships demo clubs posted (ClubScholarshipsTest).
    expect(Scholarship::where('is_demo', true)->whereNull('club_id')->pluck('institution')->all())
        ->toEqualCanonicalizing(['Lakeshore State University', 'Prairie Valley College', 'Northern Lakes University'])
        ->and(Scholarship::where('is_demo', true)->whereNotNull('club_id')->count())->toBe(2);
    $yaya = User::where('email', 'test@example.com')->first();
    expect($yaya->scholarshipApplications()->pluck('status')->all())->toBe(['sent']);

    $this->seed(DemoSeeder::class);
    expect(Scholarship::count())->toBe(5)->and(ScholarshipApplication::count())->toBe(3);

    // A database seeded before scholarships existed gets them on the next db:seed (the clubs' ones only once).
    ScholarshipApplication::query()->delete();
    Scholarship::query()->delete();
    $this->seed(DemoSeeder::class);
    expect(Scholarship::count())->toBe(3)->and(ScholarshipApplication::count())->toBe(1);
});
