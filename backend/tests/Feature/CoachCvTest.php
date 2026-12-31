<?php

use App\Models\AdminDecision;
use App\Models\AuditLog;
use App\Models\CoachCareerEntry;
use App\Models\CoachDiploma;
use App\Models\CoachProfile;
use App\Models\User;
use App\Services\Codes;
use Database\Seeders\DemoSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

// Coaches: the team's checks of coaching career entries, verified diplomas and the public Coach CV (decisions.md
// 2026-12-30).

beforeEach(fn () => Storage::fake('local'));

function cvCoach(?int $age = 38, array $profile = [], string $name = 'Moussa Traoré'): User
{
    return CoachProfile::factory()->create([
        'name' => $name, 'speciality' => 'head_coach', 'residence_country' => 'ML', 'listed' => true,
        'declared_licence' => 'CAF A', 'languages' => ['fr', 'en'],
        'date_of_birth' => $age === null ? null : now()->subYears($age)->subMonths(2)->toDateString(), ...$profile,
    ])->user->fresh();
}

function cvEntry(User $coach, array $over = []): CoachCareerEntry
{
    return $coach->coachProfile()->first()->careerEntries()->create(array_merge([
        'start_year' => 2019, 'end_year' => 2022, 'is_current' => false, 'club_name' => 'Académie Sahel Espoir',
        'role' => 'head_coach', 'team_category' => 'youth', 'age_group' => 'U17', 'country' => 'ML', 'level' => 'academy',
        'achievements' => 'Regional U17 cup winners.',
    ], $over));
}

function cvPdf(string $name = 'caf-a.pdf'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj << >> endobj\ntrailer << >>\n%%EOF\n");
}

function cvAddDiploma($test, User $coach, array $over = [], ?UploadedFile $file = null)
{
    return $test->actingAs($coach)->post(route('career.diplomas.store'), array_merge(
        ['title' => 'CAF A licence', 'issuer' => 'CAF', 'year' => 2020],
        $file ? ['document' => $file] : [],
        $over,
    ));
}

function cvProps($test, User $user, string $route, array $query = [], string $component = ''): array
{
    $out = null;
    $test->actingAs($user)->get(route($route, $query))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out, $component) {
            if ($component !== '') {
                $p->component($component);
            }
            $out = $p->toArray()['props'];
        });

    return $out;
}

function cvAdminCard($test, User $admin, string $q = 'moussa'): array
{
    return cvProps($test, $admin, 'admin.career_checks', ['who' => 'coaches', 'q' => $q], 'admin/career-checks')['coachResults']['coaches'][0];
}

// ---- Part 1: the team checks coaches' career entries -----------------------------------------------------------------

it('lets a coach ask for a check of their own entry only', function () {
    $coach = cvCoach();
    $entry = cvEntry($coach);
    $other = cvCoach(40, [], 'Other Coach');

    $this->actingAs($other)->post(route('career.coach.check', $entry))->assertForbidden();
    $this->actingAs(User::factory()->create(['role' => 'player']))->post(route('career.coach.check', $entry))->assertForbidden();
    expect($entry->fresh()->verification_requested_at)->toBeNull();

    $this->actingAs($coach)->post(route('career.coach.check', $entry))->assertRedirect();
    expect($entry->fresh()->verification_requested_at)->not->toBeNull()
        ->and(cvProps($this, $coach, 'career')['coach']['entries'][0])->toMatchArray(['verification' => 'declared', 'check_requested' => true]);

    $coach->forceFill(['status' => 'suspended'])->save();
    $this->actingAs($coach->fresh())->post(route('career.coach.check', $entry))->assertForbidden();
});

it('lets an active admin mark a coach entry checked and back to declared, with a reason, a bell and the audit', function () {
    $admin = User::factory()->admin()->create(['name' => 'Team Admin']);
    $coach = cvCoach();
    $entry = cvEntry($coach);
    $entry->requestCheck();

    $props = cvProps($this, $admin, 'admin.career_checks', ['who' => 'coaches', 'requested' => 1], 'admin/career-checks');
    expect($props['coachRequestedCount'])->toBe(1)->and($props['results'])->toBeNull();
    $card = $props['coachResults']['coaches'][0];
    expect($card)->toMatchArray(['name' => 'Moussa Traoré', 'email' => $coach->email, 'licence' => ['name' => 'CAF A', 'state' => 'declared']])
        ->and($card)->not->toHaveKey('date_of_birth')
        ->and($card['entries'][0])->toMatchArray(['verification' => 'declared', 'level' => 'academy', 'club_name' => 'Académie Sahel Espoir'])
        ->and($card['entries'][0]['requested_on'])->not->toBeNull();
    $version = $card['entries'][0]['version'];
    $decide = fn (string $decision, ?string $reason = 'Confirmed with the academy.', ?string $v = null) => $this->actingAs($admin)
        ->post(route('admin.career_checks.coach_entry', $entry->id), ['decision' => $decision, 'version' => $v ?? cvAdminCard($this, $admin)['entries'][0]['version'], 'reason' => $reason]);

    $decide('team_checked', 'ok')->assertSessionHasErrors(['reason' => 'admin.errors.reason']);
    $decide('trial_day')->assertSessionHasErrors(['decision' => 'admin.errors.invalid']);
    $decide('team_checked')->assertSessionHasNoErrors();
    $entry->refresh();
    expect($entry->verification_level)->toBe('team_checked')->and($entry->team_checked_at)->not->toBeNull()
        ->and($entry->verification_requested_at)->toBeNull()
        ->and(AuditLog::where('action', 'coach_career.checked')->where('actor_id', $admin->id)->exists())->toBeTrue()
        ->and(AdminDecision::where('kind', 'coach_career_check')->where('user_id', $coach->id)->value('reason'))->toBe('Confirmed with the academy.')
        ->and(DatabaseNotification::where('notifiable_id', $coach->id)->where('type', 'notifications.admin_coach_career_checked')->sole()->data['params'])
        ->toBe(['club' => 'Académie Sahel Espoir', 'year' => '2019', 'reason' => 'Confirmed with the academy.'])
        ->and(cvProps($this, $coach, 'career')['coach']['entries'][0]['verification'])->toBe('team_checked');

    // The same page again: changed. Back to "Declared" from the new version.
    $decide('team_checked', 'Again.', $version)->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    $decide('declared', 'Wrong coach at that academy.')->assertSessionHasNoErrors();
    expect($entry->fresh()->verification_level)->toBe('declared')
        ->and(AuditLog::where('action', 'coach_career.declared')->exists())->toBeTrue()
        ->and(DatabaseNotification::where('notifiable_id', $coach->id)->where('type', 'notifications.admin_coach_career_declared')->exists())->toBeTrue();

    // "Back to Declared" needs a check or a request to answer.
    $version = cvAdminCard($this, $admin)['entries'][0]['version'];
    $decide('declared', 'Nothing to answer.')->assertSessionHasErrors(['decision' => 'admin.errors.changed']);

    // Only active admins.
    $this->actingAs($coach)->get(route('admin.career_checks', ['who' => 'coaches']))->assertForbidden();
    $this->actingAs($coach)->post(route('admin.career_checks.coach_entry', $entry->id), ['decision' => 'team_checked', 'version' => $version, 'reason' => 'abc'])->assertForbidden();
    $off = User::factory()->admin()->create(['status' => 'suspended']);
    $this->actingAs($off)->post(route('admin.career_checks.coach_entry', $entry->id), ['decision' => 'team_checked', 'version' => $version, 'reason' => 'abc'])->assertForbidden();
    expect($entry->fresh()->verification_level)->toBe('declared');
});

it('makes a checked coach entry "declared" again when the coach changes it, and drops the request', function () {
    $admin = User::factory()->admin()->create();
    $coach = cvCoach();
    $entry = cvEntry($coach);
    $entry->markCheckedByTeam($admin);
    expect($entry->fresh()->verification_level)->toBe('team_checked');

    $entry->fresh()->update(['achievements' => 'Regional U17 cup winners twice.']);
    expect($entry->fresh()->only(['verification_level', 'team_checked_at', 'verification_requested_at']))
        ->toBe(['verification_level' => 'declared', 'team_checked_at' => null, 'verification_requested_at' => null]);

    $entry->fresh()->requestCheck();
    $entry->fresh()->update(['level' => 'first_tier']);
    expect($entry->fresh()->verification_requested_at)->toBeNull();

    expect(fn () => $entry->fresh()->markCheckedByTeam($coach))->toThrow(AuthorizationException::class);
});

// ---- Part 2: verified diplomas ---------------------------------------------------------------------------------------

it('lets a coach add a diploma with a private document, and refuses other files, big files and money texts', function () {
    $coach = cvCoach();

    cvAddDiploma($this, $coach, [], cvPdf())->assertSessionHasNoErrors();
    $diploma = CoachDiploma::sole();
    expect($diploma->only(['title', 'issuer', 'year', 'status', 'original_name']))
        ->toBe(['title' => 'CAF A licence', 'issuer' => 'CAF', 'year' => 2020, 'status' => 'declared', 'original_name' => 'caf-a.pdf'])
        ->and($diploma->file_path)->toStartWith('coach-diplomas/')
        ->and($diploma->file_path)->toEndWith('.pdf')
        ->and(Storage::disk('local')->exists($diploma->file_path))->toBeTrue()
        ->and($diploma->toArray())->not->toHaveKey('file_path');
    $own = cvProps($this, $coach, 'career')['coach']['diplomas'][0];
    expect($own)->toMatchArray(['title' => 'CAF A licence', 'has_document' => true, 'status' => 'declared', 'requested' => false])
        ->and($own)->not->toHaveKey('file_path');

    // A PNG is fine; a text file named .pdf, an executable or a file over the limit is not.
    cvAddDiploma($this, $coach, ['title' => 'UEFA B'], UploadedFile::fake()->image('scan.png', 400, 300))->assertSessionHasNoErrors();
    cvAddDiploma($this, $coach, ['title' => 'Fake'], UploadedFile::fake()->createWithContent('x.pdf', 'just text'))
        ->assertSessionHasErrors(['document' => 'diplomas.errors.document_type']);
    cvAddDiploma($this, $coach, ['title' => 'Big'], UploadedFile::fake()->create('big.pdf', CoachDiploma::MAX_KB + 1, 'application/pdf'))
        ->assertSessionHasErrors(['document' => 'diplomas.errors.document_size']);
    cvAddDiploma($this, $coach, ['title' => 'Send 20 000 F by Orange Money to get it'])
        ->assertSessionHasErrors(['title' => 'coach_career.errors.asks_for_money']);
    cvAddDiploma($this, $coach, ['title' => "\u{200B} "])->assertSessionHasErrors(['title' => 'diplomas.errors.required']);
    cvAddDiploma($this, $coach, ['year' => (int) today()->year + 1])->assertSessionHasErrors(['year']);
    expect(CoachDiploma::count())->toBe(2);

    // Other roles can't add one.
    cvAddDiploma($this, User::factory()->create(['role' => 'player']))->assertForbidden();
});

it('opens a diploma document only for its coach and active admins', function () {
    $coach = cvCoach();
    cvAddDiploma($this, $coach, [], cvPdf())->assertSessionHasNoErrors();
    $diploma = CoachDiploma::sole();
    $url = route('career.diplomas.document', $diploma->id);

    $this->actingAs($coach)->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin)->get($url)->assertOk();
    expect(AuditLog::where('action', 'coach_diploma.opened')->where('actor_id', $admin->id)->count())->toBe(1);

    foreach ([cvCoach(40, [], 'Other Coach'), User::factory()->create(['role' => 'club']), User::factory()->admin()->create(['status' => 'suspended'])] as $other) {
        $this->actingAs($other)->get($url)->assertNotFound();
    }
    auth()->logout();
    $this->get($url)->assertRedirect();
    $coach->forceFill(['status' => 'suspended'])->save();
    $this->actingAs($coach->fresh())->get($url)->assertNotFound();
});

it('sends the coach back to My career with diplomas.errors.missing when the document is gone, and the page gets it', function () {
    $coach = cvCoach();
    cvAddDiploma($this, $coach, [], cvPdf())->assertSessionHasNoErrors();
    $diploma = CoachDiploma::sole();
    Storage::disk('local')->delete($diploma->file_path);
    $url = route('career.diplomas.document', $diploma->id);

    $this->actingAs($coach)->get($url)->assertRedirect(route('career'))->assertSessionHasErrors(['document' => 'diplomas.errors.missing']);
    $this->actingAs($coach)->followingRedirects()->get($url)->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('career/index')->where('errors.document', 'diplomas.errors.missing'));

    // B314: the admin lands on Career checks › Coaches searching for that coach, with the message.
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin)->get($url)->assertRedirect(route('admin.career_checks', ['who' => 'coaches', 'q' => 'Moussa Traoré']))
        ->assertSessionHasErrors(['document' => 'diplomas.errors.missing']);
    $this->actingAs($admin)->followingRedirects()->get($url)->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('admin/career-checks')->where('errors.document', 'diplomas.errors.missing')
            ->where('query', 'Moussa Traoré')->where('coachResults', fn ($r) => collect($r['coaches'])->pluck('id')->contains($coach->id)));
    // A name too short to search for: the account's email instead.
    $coach->coachProfile->forceFill(['name' => 'M'])->save();
    $this->actingAs($admin)->get($url)->assertRedirect(route('admin.career_checks', ['who' => 'coaches', 'q' => $coach->email]));
    $page = file_get_contents(resource_path('js/pages/admin/career-checks.tsx'));
    expect($page)->toContain("docError === 'diplomas.errors.missing'")->toContain('useScrollIntoView(missingRef, missing)');
});

it('lets the team verify or refuse a diploma, and a change makes it "declared" again', function () {
    $admin = User::factory()->admin()->create();
    $coach = cvCoach();
    cvAddDiploma($this, $coach, [], cvPdf())->assertSessionHasNoErrors();
    $diploma = CoachDiploma::sole();

    $this->actingAs(cvCoach(40, [], 'Other Coach'))->post(route('career.diplomas.check', $diploma))->assertForbidden();
    $this->actingAs($coach)->post(route('career.diplomas.check', $diploma))->assertRedirect();
    expect($diploma->fresh()->verification_requested_at)->not->toBeNull();

    $card = cvAdminCard($this, $admin);
    expect($card['diplomas'][0])->toMatchArray(['title' => 'CAF A licence', 'status' => 'declared', 'document' => route('career.diplomas.document', $diploma->id), 'document_missing' => false]);
    $decide = fn (string $decision, ?string $reason = null) => $this->actingAs($admin)->post(route('admin.career_checks.diploma', $diploma->id), [
        'decision' => $decision, 'version' => cvAdminCard($this, $admin)['diplomas'][0]['version'], 'reason' => $reason,
    ]);

    $decide('refused')->assertSessionHasErrors(['reason' => 'admin.errors.reason']);
    $decide('verified')->assertSessionHasNoErrors();
    expect($diploma->fresh()->only(['status', 'verification_requested_at']))->toBe(['status' => 'verified', 'verification_requested_at' => null])
        ->and(AuditLog::where('action', 'coach_diploma.verified')->exists())->toBeTrue()
        ->and(AdminDecision::where('kind', 'coach_diploma')->where('decision', 'verified')->where('user_id', $coach->id)->exists())->toBeTrue()
        ->and(DatabaseNotification::where('notifiable_id', $coach->id)->where('type', 'notifications.admin_diploma_verified')->exists())->toBeTrue();
    $decide('verified')->assertSessionHasErrors(['decision' => 'admin.errors.changed']);

    $decide('refused', 'The federation has no record of it.')->assertSessionHasNoErrors();
    expect($diploma->fresh()->only(['status', 'refusal_reason']))->toBe(['status' => 'refused', 'refusal_reason' => 'The federation has no record of it.'])
        ->and(cvProps($this, $coach, 'career')['coach']['diplomas'][0]['refusal_reason'])->toBe('The federation has no record of it.');
    // A refused diploma is changed before a new request.
    $this->actingAs($coach)->post(route('career.diplomas.check', $diploma))->assertRedirect();
    expect($diploma->fresh()->verification_requested_at)->toBeNull();

    $decide('verified')->assertSessionHasNoErrors();
    $oldFile = $diploma->fresh()->file_path;
    // Editing a verified diploma (a new document) makes it "declared" again; the old file goes.
    $this->actingAs($coach)->post(route('career.diplomas.update', $diploma), ['title' => 'CAF A licence', 'issuer' => 'CAF', 'year' => 2020, 'document' => cvPdf('new.pdf')])
        ->assertSessionHasNoErrors();
    $fresh = $diploma->fresh();
    expect($fresh->status)->toBe('declared')->and($fresh->file_path)->not->toBe($oldFile)
        ->and(Storage::disk('local')->exists($oldFile))->toBeFalse();
    $decide('verified')->assertSessionHasNoErrors();
    $this->actingAs($coach)->post(route('career.diplomas.update', $diploma), ['title' => 'CAF A licence', 'issuer' => 'CAF', 'year' => 2021])->assertSessionHasNoErrors();
    expect($diploma->fresh()->status)->toBe('declared');
    // Removing the document deletes it.
    $file = $diploma->fresh()->file_path;
    $this->actingAs($coach)->post(route('career.diplomas.update', $diploma), ['title' => 'CAF A licence', 'issuer' => 'CAF', 'year' => 2021, 'remove_document' => true])->assertSessionHasNoErrors();
    expect($diploma->fresh()->file_path)->toBeNull()->and(Storage::disk('local')->exists($file))->toBeFalse();

    // Another coach can't edit or delete it; the coach deletes it.
    $this->actingAs(cvCoach(40, [], 'Other Coach'))->delete(route('career.diplomas.destroy', $diploma))->assertForbidden();
    $this->actingAs($coach)->delete(route('career.diplomas.destroy', $diploma))->assertRedirect();
    expect(CoachDiploma::count())->toBe(0);
});

it('keeps an under-18 coach\'s diplomas private: allowed, but no Coach CV', function () {
    $minor = cvCoach(16);
    cvAddDiploma($this, $minor, ['year' => (int) today()->year], cvPdf())->assertSessionHasNoErrors();
    expect(CoachDiploma::count())->toBe(1);
    $this->actingAs($minor)->post(route('passport.cv.share'))->assertSessionHasErrors(['cv' => 'coach_cv.errors.minor']);
    expect($minor->coachProfile()->first()->cv_token)->toBeNull()
        ->and(cvProps($this, $minor, 'passport')['cv'])->toBe(['block' => 'minor', 'url' => null, 'since' => null]);
});

it('exports the diplomas and the CV state, and erases the documents with the account', function () {
    $coach = cvCoach();
    cvAddDiploma($this, $coach, [], cvPdf())->assertSessionHasNoErrors();
    $diploma = CoachDiploma::sole();
    $diploma->decide(User::factory()->admin()->create(), 'refused', 'Unreadable scan.');
    $this->actingAs($coach)->post(route('passport.cv.share'))->assertSessionHasNoErrors();
    $token = $coach->coachProfile()->first()->cv_token;

    $json = $this->actingAs($coach)->get(route('account.export'))->assertOk()->json();
    $raw = json_encode($json);
    expect($raw)->toContain('Unreadable scan.')->toContain('CAF A licence')
        ->not->toContain($diploma->file_path)->not->toContain($token)
        ->and($json['coach_cv']['shared'])->toBeTrue();

    $file = $diploma->file_path;
    $coach->delete();
    expect(CoachDiploma::count())->toBe(0)->and(Storage::disk('local')->exists($file))->toBeFalse();
    $this->get(route('cv.show', $token))->assertNotFound();
});

// ---- Part 3: the Coach CV --------------------------------------------------------------------------------------------

it('shares a public Coach CV with only the public facts, verified diplomas and the entries\' levels', function () {
    $admin = User::factory()->admin()->create();
    $coach = cvCoach();
    $current = cvEntry($coach, ['start_year' => 2023, 'end_year' => null, 'is_current' => true, 'club_name' => 'Stade Malien', 'role' => 'assistant_coach', 'age_group' => 'U19']);
    $checked = cvEntry($coach);
    $checked->markCheckedByTeam($admin);
    cvAddDiploma($this, $coach, [], cvPdf())->assertSessionHasNoErrors();
    cvAddDiploma($this, $coach, ['title' => 'UEFA B licence', 'issuer' => 'FFF'])->assertSessionHasNoErrors();
    cvAddDiploma($this, $coach, ['title' => 'Refused diploma'])->assertSessionHasNoErrors();
    CoachDiploma::where('title', 'CAF A licence')->sole()->decide($admin, 'verified');
    CoachDiploma::where('title', 'Refused diploma')->sole()->decide($admin, 'refused', 'No record.');

    expect(cvProps($this, $coach, 'passport')['cv'])->toBe(['block' => null, 'url' => null, 'since' => null]);
    $this->actingAs($coach)->post(route('passport.cv.share'))->assertSessionHasNoErrors();
    $profile = $coach->coachProfile()->first();
    $url = cvProps($this, $coach->fresh(), 'passport')['cv']['url'];
    expect($url)->toBe(route('cv.show', $profile->cv_token))->and(strlen($profile->cv_token))->toBe(32)
        ->and(parse_url($url, PHP_URL_QUERY))->toBeNull();

    auth()->logout();
    $response = $this->get($url)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')
        ->assertSee('<meta property="og:title" content="Moussa Traoré – ', false);
    $response->assertInertia(fn (Assert $p) => $p->component('coach-cv/show')->where('viewer', 'guest')
        ->where('cv.name', 'Moussa Traoré')
        ->where('cv.current_role', ['role' => 'assistant_coach', 'club' => 'Stade Malien'])
        ->where('cv.licence', ['name' => 'CAF A', 'state' => 'declared'])
        ->where('cv.diplomas', [['title' => 'CAF A licence', 'issuer' => 'CAF', 'year' => 2020]])
        ->where('cv.career.0.verification', 'declared')->where('cv.career.0.level', 'academy')
        ->where('cv.career.1.verification', 'team_checked')->where('cv.career.1.level', 'academy')
        ->where('cv.languages', ['fr', 'en'])
        ->where('cv.photo', null));
    $html = $response->getContent();
    foreach ([$coach->email, 'date_of_birth', 'coach-diplomas', 'career/diplomas', 'UEFA B licence', 'Refused diploma', 'No record.'] as $secret) {
        expect($html)->not->toContain($secret, $secret);
    }
    $this->get(route('cv.photo', $profile->cv_token))->assertNotFound();
    $this->actingAs($coach)->get($url)->assertInertia(fn (Assert $p) => $p->where('viewer', 'owner'));
});

it('answers 404 for a replaced, stopped, suspended, under-18 or unknown CV link', function () {
    $coach = cvCoach();
    $this->actingAs($coach)->post(route('passport.cv.share'))->assertSessionHasNoErrors();
    $first = $coach->coachProfile()->first()->cv_token;
    // Turning it on again keeps the link.
    $this->actingAs($coach)->post(route('passport.cv.share'));
    expect($coach->coachProfile()->first()->cv_token)->toBe($first);

    $this->actingAs($coach)->post(route('passport.cv.renew'))->assertSessionHasNoErrors();
    $second = $coach->coachProfile()->first()->cv_token;
    expect($second)->not->toBe($first);
    auth()->logout();
    $this->get(route('cv.show', $first))->assertNotFound();
    $this->get(route('cv.show', $second))->assertOk();
    $this->get(route('cv.show', strtolower($second)))->assertNotFound();
    $this->get(route('cv.show', 'short'))->assertNotFound();

    $coach->forceFill(['status' => 'suspended'])->save();
    $this->get(route('cv.show', $second))->assertNotFound();
    $coach->forceFill(['status' => 'active'])->save();
    $this->get(route('cv.show', $second))->assertOk();

    // Now under 18 by a corrected date of birth (read time, and the save turns sharing off).
    $profile = $coach->coachProfile()->first();
    CoachProfile::whereKey($profile->id)->update(['date_of_birth' => now()->subYears(17)->toDateString()]);
    $this->get(route('cv.show', $second))->assertNotFound();
    $profile->refresh()->save();
    expect($profile->fresh()->cv_token)->toBeNull();

    $adult = cvCoach(30, [], 'Adult Coach');
    $this->actingAs($adult)->post(route('passport.cv.share'));
    $token = $adult->coachProfile()->first()->cv_token;
    $this->actingAs($adult)->delete(route('passport.cv.stop'))->assertRedirect();
    auth()->logout();
    $this->get(route('cv.show', $token))->assertNotFound();
});

it('lets only coaches 18 and over with a date of birth share a CV', function () {
    $noDob = cvCoach(null);
    $this->actingAs($noDob)->post(route('passport.cv.share'))->assertSessionHasErrors(['cv' => 'coach_cv.errors.no_dob']);
    $noProfile = User::factory()->create(['role' => 'coach']);
    $this->actingAs($noProfile)->post(route('passport.cv.share'))->assertSessionHasErrors(['cv' => 'coach_cv.errors.no_profile']);
    $player = User::factory()->create(['role' => 'player']);
    $this->actingAs($player)->post(route('passport.cv.share'))->assertForbidden();
    $this->actingAs($player)->delete(route('passport.cv.stop'))->assertForbidden();
    expect(cvProps($this, $player, 'passport')['cv'])->toBeNull();
    auth()->logout();
    $this->post(route('passport.cv.share'))->assertRedirect();
});

it('keeps the link preview coach roles equal to the shared translations', function () {
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $locale) {
        $shared = json_decode(file_get_contents(base_path("../packages/shared/src/i18n/locales/$locale.json")), true);
        $lang = require base_path("lang/$locale/card.php");
        expect($lang['cv_description'] ?? '')->not->toBe('');
        foreach (Codes::positionsFor('coach') as $role) {
            expect($lang['positions'][$role] ?? null)->toBe($shared["positions.$role"], "$locale $role");
        }
    }
});

it('seeds the demo coach CV once: a verified diploma, a checked entry, a check waiting, the CV shared', function () {
    $this->seed(DemoSeeder::class);
    $this->seed(DemoSeeder::class);
    $moussa = User::where('email', 'coach@example.com')->sole()->coachProfile;
    expect($moussa->diplomas()->pluck('status', 'title')->all())->toBe(['CAF B licence' => 'verified'])
        ->and($moussa->careerEntries()->where('verification_level', 'team_checked')->pluck('club_name')->all())->toBe(['Académie Sahel Espoir'])
        ->and($moussa->careerEntries()->whereNotNull('verification_requested_at')->pluck('club_name')->all())->toBe(['AS Bamako Centre'])
        ->and($moussa->cv_token)->not->toBeNull()
        ->and(AuditLog::where('action', DemoSeeder::COACH_CV_SEEDED_ACTION)->count())->toBe(1);
    $this->get(route('cv.show', $moussa->cv_token))->assertOk();
});
