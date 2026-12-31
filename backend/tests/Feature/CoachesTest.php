<?php

use App\Models\AuditLog;
use App\Models\Club;
use App\Models\CoachProfile;
use App\Models\Conversation;
use App\Models\Guardian;
use App\Models\Message;
use App\Models\PlayerProfile;
use App\Models\Report;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

// Network › Coaches: public directory of coach passports the coach chose to show (never under-18s, never suspended),
// licences declared ("checked" only after an admin check), "Message" through Messages' safety rules.

function chProps($test, ?User $user, string $route = 'coaches', array $query = []): array
{
    $out = null;
    ($user ? $test->actingAs($user) : $test)->get(route($route, $query))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $out = $p->toArray()['props'];
        });

    return $out;
}

function chCoach(string $name = 'Ousmane Fall', array $profile = []): User
{
    return CoachProfile::factory()->create([
        'name' => $name, 'declared_licence' => 'CAF A', 'speciality' => 'youth_coach', 'languages' => ['fr', 'en'],
        'residence_country' => 'SN', 'availability_status' => 'available', 'listed' => true, ...$profile,
    ])->user->fresh();
}

function chPlayer(int $age = 21): User
{
    return PlayerProfile::factory()->aged($age)->create(['position' => 'striker'])->user->fresh();
}

function chPassportForm(array $over = []): array
{
    return [
        'name' => 'Grace Mensah', 'speciality' => 'goalkeeping_coach', 'declared_licence' => 'CAF B', 'languages' => ['en'],
        'availability' => 'From January 2027', 'availability_status' => 'employed', 'listed' => true, ...$over,
    ];
}

it('shows listed coaches to guests, never under-18s, suspended or hidden ones, and is a built page', function () {
    chCoach('Ousmane Fall');
    chCoach('Hidden Coach', ['listed' => false]);
    chCoach('Suspended Coach')->forceFill(['status' => 'suspended'])->save();
    chCoach('Now A Player')->forceFill(['role' => 'player'])->save();
    $minor = chCoach('Young Coach', ['date_of_birth' => now()->subYears(17)->toDateString()]);
    // The model never stores a minor as listed; even when forced in the database, the page leaves them out.
    expect($minor->coachProfile->listed)->toBeFalse();
    DB::table('coach_profiles')->where('user_id', $minor->id)->update(['listed' => true]);
    chCoach('No Birth Date', ['date_of_birth' => null]);

    $props = chProps($this, null);
    expect(collect($props['coaches'])->pluck('name')->sort()->values()->all())->toBe(['No Birth Date', 'Ousmane Fall'])
        ->and(collect($props['coaches'])->firstWhere('name', 'Ousmane Fall'))->toMatchArray([
            'country' => 'SN', 'licence' => 'CAF A', 'licence_checked' => false, 'speciality' => 'youth_coach',
            'languages' => ['fr', 'en'], 'availability_status' => 'available',
        ])
        ->and($props['coaches'][0])->not->toHaveKey('date_of_birth')
        ->and($props['viewer'])->toBe(['id' => null, 'isCoach' => false, 'contactBlock' => null])
        ->and($props['myProfile'])->toBeNull()
        ->and($props['options']['availability'])->toBe(['available', 'employed']);

    $page = collect(json_decode(file_get_contents(base_path('routes/pages.json')), true))->firstWhere('id', 'coaches');
    expect($page['built'])->toBeTrue();
});

it('shows a coach on their 18th birthday, not the day before (B66)', function () {
    chCoach('Birthday Today', ['date_of_birth' => today()->subYears(18)->toDateString()]);
    $tomorrow = chCoach('Birthday Tomorrow', ['date_of_birth' => today()->subYears(18)->addDay()->toDateString()]);
    DB::table('coach_profiles')->where('user_id', $tomorrow->id)->update(['listed' => true]);

    expect(collect(chProps($this, null)['coaches'])->pluck('name')->all())->toBe(['Birthday Today']);
});

it('says "checked" only after an admin checked the licence, and a changed licence clears it', function () {
    $coach = chCoach();
    $admin = User::factory()->create();
    $admin->forceFill(['role' => 'admin'])->save();

    $coach->coachProfile->markLicenceChecked($admin);
    expect(chProps($this, null)['coaches'][0]['licence_checked'])->toBeTrue()
        ->and(AuditLog::where('action', 'coach.licence_checked')->count())->toBe(1);

    $this->actingAs($coach)->put(route('passport.update'), chPassportForm(['declared_licence' => 'UEFA B', 'date_of_birth' => $coach->coachProfile->date_of_birth->toDateString()]))->assertSessionHasNoErrors();
    expect(chProps($this, null)['coaches'][0]['licence_checked'])->toBeFalse();
});

it('saves the availability status and the directory choice from My passport', function () {
    $coach = User::factory()->create(['role' => 'coach', 'name' => 'Grace Mensah']);
    $this->actingAs($coach)->put(route('passport.update'), chPassportForm())->assertSessionHasNoErrors();
    $p = $coach->coachProfile()->first();
    expect($p->availability_status)->toBe('employed')->and($p->listed)->toBeTrue();
    expect(chProps($this, $coach->fresh(), 'passport')['profile'])->toMatchArray(['availability_status' => 'employed', 'listed' => true]);

    // Not sent: the choice is kept.
    $form = chPassportForm();
    unset($form['listed']);
    $this->actingAs($coach)->put(route('passport.update'), $form)->assertSessionHasNoErrors();
    expect($p->fresh()->listed)->toBeTrue();

    $this->actingAs($coach)->put(route('passport.update'), chPassportForm(['availability_status' => 'retired', 'listed' => 'maybe']))
        ->assertSessionHasErrors(['availability_status' => 'passport.errors.invalid_choice', 'listed' => 'passport.errors.invalid']);

    // Becoming an under-18 (birth date given now): taken out of the directory.
    $this->actingAs($coach)->put(route('passport.update'), chPassportForm(['date_of_birth' => now()->subYears(17)->toDateString()]))
        ->assertSessionHasNoErrors();
    expect($p->fresh()->listed)->toBeFalse();
});

it('lets a coach show or hide their own profile on the page', function () {
    $coach = chCoach('Pierre Ndongo', ['listed' => false]);
    $props = chProps($this, $coach);
    expect($props['viewer']['isCoach'])->toBeTrue()->and($props['myProfile'])->toBe(['listed' => false, 'minor' => false, 'teamHidden' => null])
        ->and($props['coaches'])->toBe([]);

    $this->actingAs($coach)->put(route('coaches.listing'), ['listed' => true])->assertRedirect(route('coaches'))->assertSessionHasNoErrors();
    expect(collect(chProps($this, null)['coaches'])->pluck('name')->all())->toBe(['Pierre Ndongo']);
    $this->actingAs($coach)->put(route('coaches.listing'), ['listed' => false])->assertSessionHasNoErrors();
    expect(chProps($this, null)['coaches'])->toBe([]);

    $this->actingAs($coach)->put(route('coaches.listing'), ['listed' => 'yes'])->assertSessionHasErrors(['listed' => 'coaches.errors.invalid']);
    $this->actingAs($coach)->put(route('coaches.listing'), [])->assertSessionHasErrors(['listed' => 'coaches.errors.invalid']);

    $minor = chCoach('Young Coach', ['date_of_birth' => now()->subYears(16)->toDateString()]);
    expect(chProps($this, $minor)['myProfile'])->toBe(['listed' => false, 'minor' => true, 'teamHidden' => null]);
    $this->actingAs($minor)->put(route('coaches.listing'), ['listed' => true])->assertSessionHasErrors(['listed' => 'coaches.errors.minor']);

    $noProfile = User::factory()->create(['role' => 'coach']);
    $this->actingAs($noProfile)->put(route('coaches.listing'), ['listed' => true])->assertSessionHasErrors(['listed' => 'coaches.errors.no_profile']);
    expect(CoachProfile::where('user_id', $noProfile->id)->exists())->toBeFalse();
});

it('keeps other accounts, suspended coaches and guests from changing a listing', function () {
    $this->put(route('coaches.listing'), ['listed' => true])->assertRedirect(route('login'));
    $this->actingAs(chPlayer())->put(route('coaches.listing'), ['listed' => true])->assertForbidden();
    $suspended = chCoach('Suspended', ['listed' => false]);
    $suspended->forceFill(['status' => 'suspended'])->save();
    $this->actingAs($suspended)->put(route('coaches.listing'), ['listed' => true])->assertForbidden();
    expect($suspended->coachProfile()->first()->listed)->toBeFalse();
});

it('opens a conversation in Messages from "Message", and keeps under-18s and players without a date of birth out', function () {
    $coach = chCoach();
    $adult = chPlayer(22);
    expect(chProps($this, $adult)['viewer']['contactBlock'])->toBeNull();

    $conversation = null;
    $this->actingAs($adult)->post(route('messages.contact', $coach), ['body' => 'Hello coach'])
        ->assertRedirect();
    $conversation = Conversation::first();
    expect($conversation)->not->toBeNull()
        ->and(Message::where('conversation_id', $conversation->id)->value('body'))->toBe('Hello coach');

    // A club writes as the club.
    $club = Club::factory()->verified()->create(['name' => 'FC Test']);
    $staff = User::factory()->club()->create();
    $club->members()->attach($staff->id, ['member_role' => 'owner']);
    $this->actingAs($staff)->post(route('messages.contact', $coach), ['body' => 'Job offer'])
        ->assertRedirect();
    expect(Conversation::where('club_id', $club->id)->count())->toBe(1);

    $minor = chPlayer(15);
    expect(chProps($this, $minor)['viewer']['contactBlock'])->toBe('clubs_only');
    $this->actingAs($minor)->from(route('coaches'))->post(route('messages.contact', $coach), ['body' => 'Hi'])
        ->assertSessionHasErrors(['message' => 'messages.errors.clubs_only']);
    $noDob = User::factory()->create(['role' => 'player']);
    expect(chProps($this, $noDob)['viewer']['contactBlock'])->toBe('clubs_only');
    // A consented guardian without a date of birth counts as an adult (Q19).
    Guardian::factory()->create(['guardian_user_id' => $noDob->id, 'minor_user_id' => $minor->id]);
    expect(chProps($this, $noDob)['viewer']['contactBlock'])->toBeNull();
    expect(Conversation::count())->toBe(2);
});

it('fills Protect\'s report form as a fake profile from "Report" on a coach card', function () {
    $props = chProps($this, null, 'protect', ['report' => 'Ousmane Fall', 'type' => 'fake_profile']);
    expect($props['prefill'])->toBe('Ousmane Fall')->and($props['prefillType'])->toBe('fake_profile')
        ->and($props['reportTypes'])->toContain('fake_profile', 'fake_club');
    expect(chProps($this, null, 'protect', ['report' => 'X', 'type' => 'nonsense'])['prefillType'])->toBeNull();
    expect(chProps($this, null, 'protect', ['type' => 'fake_profile'])['prefillType'])->toBeNull();

    $this->actingAs(chPlayer())->post(route('protect.report'), [
        'type' => 'fake_profile', 'subject' => 'Ousmane Fall', 'description' => 'Licence looks fake.',
    ])->assertSessionHasNoErrors();
    expect(Report::where('type', 'fake_profile')->where('subject', 'Ousmane Fall')->exists())->toBeTrue();
});

it('lists the demo coach once and keeps the coach\'s own choices', function () {
    $this->seed(DemoSeeder::class);
    $moussa = User::where('email', 'coach@example.com')->first();
    expect($moussa->coachProfile->listed)->toBeTrue()
        ->and($moussa->coachProfile->availability_status)->toBe('available')
        ->and($moussa->coachProfile->declared_licence)->toBe('CAF B')
        ->and(collect(chProps($this, null)['coaches'])->pluck('name')->all())->toContain('Moussa Traoré');

    $moussa->coachProfile->update(['listed' => false, 'availability_status' => 'employed']);
    $this->seed(DemoSeeder::class);
    $p = CoachProfile::where('user_id', $moussa->id)->sole();
    expect($p->listed)->toBeFalse()->and($p->availability_status)->toBe('employed');
});

it('keeps the demo coach hidden with no status after later seeds (B71)', function () {
    $this->seed(DemoSeeder::class);
    $moussa = User::where('email', 'coach@example.com')->first();
    $marker = fn () => AuditLog::where('action', DemoSeeder::COACH_LISTED_ACTION)->count();
    expect($marker())->toBe(1);

    // "Not said" + hidden: the state a never-seeded profile also has.
    $moussa->coachProfile->update(['listed' => false, 'availability_status' => null]);
    $this->seed(DemoSeeder::class);
    $this->seed(DemoSeeder::class);
    $p = CoachProfile::where('user_id', $moussa->id)->sole();
    expect($p->listed)->toBeFalse()->and($p->availability_status)->toBeNull()->and($marker())->toBe(1)
        ->and(collect(chProps($this, null)['coaches'])->pluck('name')->all())->not->toContain('Moussa Traoré');
});

it('lists the demo coach once on a database seeded before the directory existed (B71)', function () {
    $this->seed(DemoSeeder::class);
    $moussa = User::where('email', 'coach@example.com')->first();
    // As on a database seeded before Network › Coaches: no marker, profile not listed, no status.
    AuditLog::where('action', DemoSeeder::COACH_LISTED_ACTION)->delete();
    $moussa->coachProfile->update(['listed' => false, 'availability_status' => null]);

    $this->seed(DemoSeeder::class);
    $p = CoachProfile::where('user_id', $moussa->id)->sole();
    expect($p->listed)->toBeTrue()->and($p->availability_status)->toBe('available');

    $p->update(['listed' => false, 'availability_status' => null]);
    $this->seed(DemoSeeder::class);
    expect($p->fresh()->listed)->toBeFalse()->and($p->fresh()->availability_status)->toBeNull();

    // A profile chosen before the marker existed is only marked, never changed.
    AuditLog::where('action', DemoSeeder::COACH_LISTED_ACTION)->delete();
    $p->update(['listed' => false, 'availability_status' => 'employed']);
    $this->seed(DemoSeeder::class);
    expect($p->fresh()->listed)->toBeFalse()->and($p->fresh()->availability_status)->toBe('employed')
        ->and(AuditLog::where('action', DemoSeeder::COACH_LISTED_ACTION)->count())->toBe(1);
});

it('has every coaches text in all 8 languages, read from the page', function () {
    $dir = base_path('../packages/shared/src/i18n/locales');
    preg_match_all("/t\\('([a-z_]+(?:\\.[a-z_]+)+)'/", file_get_contents(resource_path('js/pages/coaches/index.tsx')), $m);
    $keys = array_unique([...$m[1], 'coaches.errors.invalid', 'coaches.errors.no_profile', 'coaches.errors.minor',
        'coach_availability.available', 'coach_availability.employed', 'passport.edit.availability_status',
        'passport.edit.availability_status_none', 'passport.edit.listed', 'coaches.mine.in_directory', 'coaches.mine.not_in_directory']);
    expect(count($keys))->toBeGreaterThan(30);
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $messages = json_decode(file_get_contents("$dir/$lang.json"), true);
        expect(array_values(array_filter($keys, fn ($k) => ! isset($messages[$k]))))->toBe([], "$lang is missing keys");
        // B65: the notes never say licences are not checked at all.
        expect($messages['coaches.note'])->toContain($messages['agents.card.checked'])
            ->and($messages['protect.agent.not_checked'])->toContain($messages['agents.card.checked']);
    }
});

it('tags the coaches with at least one diploma verified by the team, never a declared or refused one', function () {
    $verified = chCoach('Verified Coach');
    $verified->coachProfile->diplomas()->create(['title' => 'UEFA B', 'issuer' => 'FSF', 'year' => 2020])
        ->forceFill(['status' => 'verified'])->save();
    $verified->coachProfile->diplomas()->create(['title' => 'Futsal', 'issuer' => 'FSF', 'year' => 2021]);
    $other = chCoach('Declared Coach');
    $other->coachProfile->diplomas()->create(['title' => 'CAF C', 'issuer' => 'FSF', 'year' => 2019]);
    $other->coachProfile->diplomas()->create(['title' => 'CAF B', 'issuer' => 'FSF', 'year' => 2022])
        ->forceFill(['status' => 'refused'])->save();
    chCoach('No Diploma');

    $cards = collect(chProps($this, null)['coaches'])->keyBy('name');
    expect($cards['Verified Coach']['verified_diplomas'])->toBeTrue()
        ->and($cards['Declared Coach']['verified_diplomas'])->toBeFalse()
        ->and($cards['No Diploma']['verified_diplomas'])->toBeFalse()
        // A yes / no only: never the diplomas, their count or documents.
        ->and($cards['Verified Coach'])->not->toHaveKeys(['diplomas', 'verified_diplomas_count']);
});
