<?php

use App\Exceptions\ScholarshipRefused;
use App\Models\AdminDecision;
use App\Models\AuditLog;
use App\Models\Club;
use App\Models\PlayerProfile;
use App\Models\Report;
use App\Models\Scholarship;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia as Assert;

// Scholarships: the Report button and moderation on Administration › Reports (decisions.md 2026-12-29). Anyone signed in
// reports a listed scholarship (reason, details, anonymous; one open report per member and scholarship); "asks for money"
// hides a club's scholarship pending review; the team puts it back, removes it or closes the case with a reason; hidden
// or removed scholarships leave the list and their trackers see "No longer available".

/** @return array{0: Club, 1: User} a verified club (Lakeside FC) and its owner */
function srpClub(): array
{
    $club = Club::factory()->verified()->create(['name' => 'Lakeside FC']);
    $owner = User::factory()->club()->create();
    $club->members()->attach($owner->id, ['member_role' => 'owner']);

    return [$club, $owner];
}

function srpScholarship(Club $club, User $owner, array $over = []): Scholarship
{
    return Scholarship::post($owner, $over + [
        'club_id' => $club->id, 'free_declared' => true, 'institution' => 'Maple Crest University', 'level' => 'u_sports',
        'funding' => 'full', 'deadline' => today()->addMonths(3)->toDateString(), 'age_min' => 18, 'age_max' => 22,
        'description' => 'One full scholarship for a goalkeeper.', 'how_to_apply' => "Apply on the university's official website.",
    ]);
}

function srpPlayer(int $age = 20): User
{
    return PlayerProfile::factory()->aged($age)->create(['position' => 'striker'])->user->fresh();
}

function srpReport($test, User $by, Scholarship $s, array $data = [])
{
    return $test->actingAs($by)->from(route('scholarships'))
        ->post(route('scholarships.report', $s), $data + ['type' => 'fake_club', 'description' => 'Please check this.']);
}

/** The case of a scholarship as the Reports tab shows it to $admin (null when not in the queue). */
function srpCase($test, User $admin, int $id, array $query = []): ?array
{
    $out = null;
    $test->actingAs($admin)->get(route('admin.reports', $query))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $out = $p->toArray()['props'];
        });

    return (collect($out['cases'])->firstWhere('key', 'scholarship-'.$id) ?? []) + ['_props' => $out];
}

function srpDecide($test, User $admin, Scholarship $s, string $decision, ?string $reason = 'Checked with the club')
{
    $case = srpCase($test, $admin, $s->id);

    return $test->actingAs($admin)->from(route('admin.reports'))->post(route('admin.reports.decide', ['kind' => 'scholarship', 'id' => $s->id]), [
        'decision' => $decision, 'version' => $case['version'] ?? 'x', 'reason' => $reason,
    ]);
}

function srpBell(User $user, string $key): ?array
{
    return $user->notifications()->where('type', 'notifications.'.$key)->latest('id')->first()?->data;
}

it('lets anyone signed in report a listed scholarship once while the report is open; guests sign in first', function () {
    [$club, $owner] = srpClub();
    $s = srpScholarship($club, $owner);
    $player = srpPlayer();

    // Guests: the route needs an account (the page opens the sign-in dialog).
    $this->post(route('scholarships.report', $s), ['type' => 'other'])->assertRedirect(route('login'));
    expect(Report::count())->toBe(0);

    // The page offers the reasons and marks what this member already reported.
    $this->actingAs($player)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p
        ->where('options.reportTypes', ['asks_for_money', 'fake_club', 'fake_profile', 'inappropriate_content', 'harassment', 'minor_safety', 'spam', 'other'])
        ->where('scholarships.0.reported', false));

    srpReport($this, $player, $s, ['anonymous' => true, 'description' => "Line one\u{202E}\nline two"])->assertSessionHasNoErrors();
    $report = Report::sole();
    expect($report->reporter_id)->toBe($player->id)->and($report->is_anonymous)->toBeTrue()->and($report->type)->toBe('fake_club')
        ->and($report->reportable_type)->toBe($s->getMorphClass())->and($report->reportable_id)->toBe($s->id)
        ->and($report->description)->toBe("Line one\nline two") // cleaned by the Report model
        ->and($s->fresh()->status)->toBe('published'); // only money reports hide it

    // One open report per member and scholarship, whatever the reason.
    srpReport($this, $player, $s, ['type' => 'asks_for_money'])->assertSessionHasErrors(['report' => 'scholarships.report.already']);
    expect(Report::count())->toBe(1)->and($s->fresh()->status)->toBe('published');
    $this->actingAs($player)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p->where('scholarships.0.reported', true));

    // Every role may report (a club account, an admin…); an invalid reason or a too long text is refused.
    $other = User::factory()->club()->create();
    srpReport($this, $other, $s, ['type' => 'nope'])->assertSessionHasErrors(['type' => 'messages.errors.report_type']);
    srpReport($this, $other, $s, ['description' => str_repeat('a', 1001)])->assertSessionHasErrors(['description' => 'messages.errors.report_details']);
    srpReport($this, $other, $s)->assertSessionHasNoErrors();
    expect(Report::count())->toBe(2);

    // Once the team closed the report, the same member may report again.
    $report->resolve(User::factory()->admin()->create(), 'dismissed');
    srpReport($this, $player, $s, ['type' => 'spam'])->assertSessionHasNoErrors();
    expect(Report::count())->toBe(3);

    // A scholarship that is not listed (closed by the club) can't be reported.
    $s->closeByClub($owner);
    srpReport($this, srpPlayer(), $s)->assertSessionHasErrors(['report' => 'scholarships.report.not_available']);
    expect(Report::count())->toBe(3);
});

it('limits scholarship reports to 10 an hour per account', function () {
    [$club, $owner] = srpClub();
    $s = srpScholarship($club, $owner);
    $player = srpPlayer();
    foreach (range(1, 9) as $i) {
        RateLimiter::hit('scholarship-report:'.$player->id, 3600);
    }
    srpReport($this, $player, $s)->assertSessionHasNoErrors(); // the 10th
    srpReport($this, $player, srpScholarship($club, $owner, ['institution' => 'Other University']))
        ->assertSessionHasErrors(['report' => 'opportunities.report.rate_limited']);
    expect(Report::count())->toBe(1);
});

it('hides a club scholarship reported for asking money: off the list, trackers see "No longer available", the club can only close it', function () {
    [$club, $owner] = srpClub();
    $s = srpScholarship($club, $owner);
    $tracker = srpPlayer();
    $this->actingAs($tracker)->post(route('scholarships.track', $s))->assertSessionHasNoErrors();

    srpReport($this, srpPlayer(), $s, ['type' => 'asks_for_money'])->assertSessionHasNoErrors();
    expect($s->fresh()->status)->toBe('hidden')->and($s->fresh()->isOpen())->toBeFalse()
        ->and(AuditLog::where('action', 'scholarship.hidden')->sole())->actor_id->toBeNull()
        ->meta->toBe(['reason' => 'reported_asks_for_money', 'by' => 'system']);

    // Gone from the public list; the tracker line stays with "No longer available" and can't be tracked again.
    $this->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p->where('scholarships', []));
    $this->actingAs($tracker)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p
        ->where('scholarships', [])->where('applications.0.state', 'unavailable')->where('applications.0.institution', 'Maple Crest University'));
    $this->actingAs(srpPlayer())->post(route('scholarships.track', $s))->assertSessionHasErrors(['scholarship' => 'scholarships.errors.scholarship_closed']);
    srpReport($this, srpPlayer(), $s)->assertSessionHasErrors(['report' => 'scholarships.report.not_available']);

    // The club sees why and may only close it (no edit, no reopen).
    $this->actingAs($owner)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p
        ->where('club.posted.0.state', 'hidden')->where('club.posted.0.can_edit', false)->where('club.posted.0.can_close', true));
    $this->actingAs($owner)->put(route('scholarships.posted.update', $s), [
        'institution' => 'Other University', 'level' => 'u_sports', 'funding' => 'full',
        'deadline' => today()->addMonths(2)->toDateString(), 'how_to_apply' => 'On the website.',
    ])->assertSessionHasErrors(['scholarship' => 'scholarships.errors.under_review']);
    expect($s->fresh()->institution)->toBe('Maple Crest University');
    $this->actingAs($owner)->post(route('scholarships.posted.close', $s))->assertSessionHasNoErrors();
    $this->actingAs($owner)->post(route('scholarships.posted.reopen', $s))->assertSessionHasErrors(['scholarship' => 'scholarships.errors.under_review']);
    expect($s->fresh()->closed_at)->not->toBeNull()->and($s->fresh()->status)->toBe('hidden');
});

it('never hides a scholarship Contactfoot lists itself on a report: the team decides', function () {
    $s = Scholarship::create(['institution' => 'Example State', 'country' => 'US', 'level' => 'ncaa_d1', 'funding' => 'full', 'deadline' => today()->addMonth()->toDateString(), 'is_demo' => true]);
    srpReport($this, srpPlayer(), $s, ['type' => 'asks_for_money'])->assertSessionHasNoErrors();
    expect($s->fresh()->status)->toBe('published');

    $admin = User::factory()->admin()->create();
    $case = srpCase($this, $admin, $s->id, ['type' => 'scholarships']);
    expect($case['actions'])->toBe(['in_progress', 'remove', 'handled', 'dismissed'])
        ->and($case['about'])->toMatchArray(['club' => null, 'title' => 'Example State', 'status' => 'published']);
    srpDecide($this, $admin, $s, 'remove', 'Not a real university')->assertSessionHasNoErrors();
    expect($s->fresh()->status)->toBe('removed')
        ->and(AdminDecision::where('decision', 'removed')->sole())->club_id->toBeNull();
});

it('lists scholarship cases on the Reports tab and puts one back, telling the club; Undo hides it again', function () {
    $admin = User::factory()->admin()->create(['name' => 'Team Admin']);
    [$club, $owner] = srpClub();
    $s = srpScholarship($club, $owner);
    $reporter = User::factory()->create(['name' => 'Kofi Reporter', 'role' => 'player']);
    srpReport($this, $reporter, $s, ['type' => 'asks_for_money', 'description' => 'They asked me for 200,000 F.'])->assertSessionHasNoErrors();
    srpReport($this, srpPlayer(), $s, ['anonymous' => true])->assertSessionHasErrors(['report' => 'scholarships.report.not_available']); // hidden now

    $case = srpCase($this, $admin, $s->id, ['type' => 'scholarships']);
    expect($case['kind'])->toBe('scholarship')->and($case['state'])->toBe('new')
        ->and($case['actions'])->toBe(['in_progress', 'put_back', 'remove'])
        ->and($case['about'])->toMatchArray(['club' => 'Lakeside FC', 'title' => 'Maple Crest University', 'country' => 'CA', 'level' => 'u_sports', 'status' => 'hidden', 'link' => null])
        ->and($case['reports'][0])->toMatchArray(['type' => 'asks_for_money', 'by' => ['name' => 'Kofi Reporter', 'role' => 'player'], 'details' => 'They asked me for 200,000 F.'])
        ->and($case['_props']['counts'])->toMatchArray(['all' => 1, 'scholarships' => 1, 'offers' => 0]);
    expect(srpCase($this, $admin, $s->id, ['type' => 'offers']))->not->toHaveKey('kind');

    // The reporter's Contactfoot Protect "My reports": Received, then In progress, then Closed.
    $mine = fn () => $this->actingAs($reporter)->get(route('protect'))->assertInertia(fn (Assert $p) => $p)->viewData('page')['props']['myReports'][0];
    expect($mine())->toMatchArray(['type' => 'asks_for_money', 'status' => 'open', 'about' => ['kind' => 'scholarship', 'text' => 'Maple Crest University', 'club' => 'Lakeside FC']]);
    srpDecide($this, $admin, $s, 'in_progress', null)->assertSessionHasNoErrors();
    expect($mine()['status'])->toBe('reviewing');
    // Hidden: it can't be only dismissed.
    srpDecide($this, $admin, $s, 'dismissed', 'Nothing wrong')->assertSessionHasErrors(['decision' => 'admin.errors.invalid']);

    srpDecide($this, $admin, $s, 'put_back', 'The club confirmed it asks for nothing')->assertSessionHasNoErrors();
    expect($s->fresh()->status)->toBe('published')->and($s->fresh()->isOpen())->toBeTrue()
        ->and($mine()['status'])->toBe('dismissed')
        ->and(srpBell($owner, 'admin_scholarship_put_back'))->toMatchArray([
            'admin_page' => 'scholarships', 'params' => ['institution' => 'Maple Crest University', 'club' => 'Lakeside FC', 'reason' => 'The club confirmed it asks for nothing'],
        ])
        ->and(AdminDecision::where('decision', 'put_back')->sole())->club_id->toBe($club->id)
        ->and(AuditLog::where('action', 'scholarship.put_back')->sole()->meta)->toBe(['from' => 'hidden']);
    // The reporter gets no bell (Protect's "My reports" shows the status) and never the team's note.
    expect($reporter->notifications()->count())->toBe(0)
        ->and(json_encode($mine()))->not->toContain('The club confirmed');
    $this->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p->where('scholarships.0.id', $s->id));
    // The bell opens My space › Scholarships.
    $this->actingAs($owner)->getJson(route('notifications.index'))->assertJsonPath('items.0.href', route('scholarships'));

    // Undo: hidden again for asking money, the report open again, the club told.
    $decided = srpCase($this, $admin, $s->id)['_props']['decided'][0] ?? null;
    expect($decided)->toMatchArray(['decision' => 'put_back', 'kind' => 'scholarship', 'undo' => true, 'label' => ['club' => 'Lakeside FC', 'title' => 'Maple Crest University']]);
    $this->actingAs($admin)->from(route('admin.reports'))->post(route('admin.reports.undo', ['decision' => $decided['id']]))->assertSessionHasNoErrors();
    expect($s->fresh()->status)->toBe('hidden')->and(Report::sole()->status)->toBe('open')
        ->and(srpBell($owner, 'admin_scholarship_hidden_again')['params'])->toBe(['institution' => 'Maple Crest University', 'club' => 'Lakeside FC'])
        ->and(AuditLog::where('action', 'scholarship.hidden')->latest('id')->first()->meta)->toBe(['reason' => 'asks_for_money']);
});

it('removes a reported scholarship for good and refuses to put back one that breaks the listing rules', function () {
    $admin = User::factory()->admin()->create();
    [$club, $owner] = srpClub();
    $s = srpScholarship($club, $owner);
    $tracker = srpPlayer();
    $this->actingAs($tracker)->post(route('scholarships.track', $s));
    srpReport($this, srpPlayer(), $s, ['type' => 'fake_club'])->assertSessionHasNoErrors();

    // Published: removed, handled or dismissed (the reason needs 3 to 300 characters).
    expect(srpCase($this, $admin, $s->id)['actions'])->toBe(['in_progress', 'remove', 'handled', 'dismissed']);
    srpDecide($this, $admin, $s, 'remove', 'no')->assertSessionHasErrors(['reason' => 'admin.errors.reason']);
    srpDecide($this, $admin, $s, 'remove', 'This university has no football programme')->assertSessionHasNoErrors();
    expect($s->fresh()->status)->toBe('removed')->and(Report::sole()->status)->toBe('resolved')
        ->and(srpBell($owner, 'admin_scholarship_removed')['params'])->toBe(['institution' => 'Maple Crest University', 'club' => 'Lakeside FC', 'reason' => 'This university has no football programme'])
        ->and(AuditLog::where('action', 'scholarship.removed')->sole()->meta)->toBe(['reason' => 'reported']);
    $this->actingAs($tracker)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p
        ->where('scholarships', [])->where('applications.0.state', 'unavailable'));
    $this->actingAs($owner)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p
        ->where('club.posted.0.state', 'removed')->where('club.posted.0.can_edit', false)->where('club.posted.0.can_reopen', false));
    $this->actingAs($owner)->post(route('scholarships.posted.close', $s))->assertSessionHasNoErrors();
    $this->actingAs($owner)->post(route('scholarships.posted.reopen', $s))->assertSessionHasErrors(['scholarship' => 'scholarships.errors.removed']);
    // A removed one no longer takes one of the club's 20 places.
    expect(Scholarship::where('club_id', $club->id)->notClosed()->where('status', '!=', 'removed')->count())->toBe(0);

    // A new report on another scholarship whose club lost its verification: it can't be put back.
    $other = srpScholarship($club, $owner, ['institution' => 'Silver Pine College']);
    srpReport($this, srpPlayer(), $other, ['type' => 'asks_for_money']);
    $club->forceFill(['verification_status' => 'pending'])->save();
    srpDecide($this, $admin, $other, 'put_back', 'Checked, nothing asked')->assertSessionHasErrors(['decision' => 'admin.reports.errors.club_not_verified']);
    expect($other->fresh()->status)->toBe('hidden');
    // Removing it still works (the listing rules don't stop a removal).
    srpDecide($this, $admin, $other, 'remove', 'The club asked players for money')->assertSessionHasNoErrors();
    expect($other->fresh()->status)->toBe('removed')
        ->and(AuditLog::where('action', 'scholarship.removed')->latest('id')->first()->meta)->toBe(['reason' => 'asks_for_money']);
});

it('lets only active admins moderate scholarships through the model methods', function () {
    [$club, $owner] = srpClub();
    $s = srpScholarship($club, $owner);
    $suspended = User::factory()->admin()->create(['status' => 'suspended']);
    foreach ([$owner, srpPlayer(), $suspended] as $user) {
        expect(fn () => $s->remove($user, 'x'))->toThrow(AuthorizationException::class)
            ->and(fn () => $s->putBack($user))->toThrow(AuthorizationException::class);
    }
    srpReport($this, srpPlayer(), $s);
    $this->actingAs($owner)->post(route('admin.reports.decide', ['kind' => 'scholarship', 'id' => $s->id]), ['decision' => 'remove', 'version' => 'x', 'reason' => 'Nope'])
        ->assertForbidden();
    expect($s->fresh()->status)->toBe('published');
    expect(fn () => $s->putBack(User::factory()->admin()->create()))->toThrow(ScholarshipRefused::class);
});

it('includes the status of the club scholarships and the scholarship reports in Copy my data', function () {
    [$club, $owner] = srpClub();
    $s = srpScholarship($club, $owner);
    $player = srpPlayer();
    srpReport($this, $player, $s, ['type' => 'asks_for_money', 'description' => 'They asked for money.']);

    $club_data = $this->actingAs($owner)->get(route('account.export'))->json();
    expect($club_data['club_scholarships'][0])->toMatchArray(['institution' => 'Maple Crest University', 'status' => 'hidden']);
    $mine = $this->actingAs($player)->get(route('account.export'))->json('reportsMade');
    expect($mine[0])->toMatchArray(['type' => 'asks_for_money', 'reportable_id' => $s->id, 'description' => 'They asked for money.']);

    // Erasing the reporter's account: the report stays for the team without who sent it; the scholarship stays with its club.
    $this->actingAs($player)->delete(route('profile.destroy'), ['password' => 'password'])->assertSessionHasNoErrors();
    expect(User::find($player->id))->toBeNull()->and(Report::sole()->reporter_id)->toBeNull()->and($s->fresh()->status)->toBe('hidden');
});

it('seeds one demo scholarship report once', function () {
    $this->seed(DemoSeeder::class);
    $report = Report::where('reportable_type', (new Scholarship)->getMorphClass())->sole();
    expect($report->reportable->institution)->toBe('Silver Pine College')->and($report->type)->toBe('other')
        ->and($report->reportable->status)->toBe('published');
    $this->seed(DemoSeeder::class);
    expect(Report::where('reportable_type', (new Scholarship)->getMorphClass())->count())->toBe(1);
});

it('B273: refuses to put back a removed scholarship (Put back or Undo) when the club already lists 20', function () {
    $admin = User::factory()->admin()->create();
    [$club, $owner] = srpClub();
    $s = srpScholarship($club, $owner);
    srpReport($this, srpPlayer(), $s, ['type' => 'fake_club']);
    srpDecide($this, $admin, $s, 'remove', 'No football programme there')->assertSessionHasNoErrors();
    // The removed row freed its place: the club fills all 20 again.
    foreach (range(1, Scholarship::MAX_OPEN_PER_CLUB) as $i) {
        srpScholarship($club, $owner, ['institution' => "College $i"]);
    }
    $decided = srpCase($this, $admin, $s->id)['_props']['decided'][0];
    $this->actingAs($admin)->from(route('admin.reports'))->post(route('admin.reports.undo', ['decision' => $decided['id']]))
        ->assertSessionHasErrors(['decision' => 'admin.reports.errors.scholarship_limit']);
    expect($s->fresh()->status)->toBe('removed')
        ->and(fn () => $s->fresh()->putBack($admin))->toThrow(ScholarshipRefused::class, 'too_many_open')
        ->and(fn () => $s->fresh()->hide($admin, 'reported'))->toThrow(ScholarshipRefused::class, 'too_many_open')
        ->and(Scholarship::where('club_id', $club->id)->publiclyVisible()->count())->toBe(20);

    // A free place again (one closed by the club): the Undo works.
    Scholarship::where('institution', 'College 1')->sole()->closeByClub($owner);
    $this->actingAs($admin)->from(route('admin.reports'))->post(route('admin.reports.undo', ['decision' => $decided['id']]))->assertSessionHasNoErrors();
    expect($s->fresh()->status)->toBe('published')->and(Scholarship::where('club_id', $club->id)->publiclyVisible()->count())->toBe(20);

    // A removed row the club had closed takes no place: it comes back closed even at 20.
    $two = Scholarship::where('institution', 'College 2')->sole();
    $two->closeByClub($owner);
    $closed = srpScholarship($club, $owner, ['institution' => 'Closed College']);
    $closed->closeByClub($owner);
    $two->fresh()->reopenByClub($owner); // 20 listed again
    $closed->remove($admin, 'reported');
    $closed->fresh()->putBack($admin);
    expect($closed->fresh()->status)->toBe('published')->and($closed->fresh()->closed_at)->not->toBeNull();
});

it('B274: the put back bell says a scholarship the club closed stays closed', function () {
    $admin = User::factory()->admin()->create();
    [$club, $owner] = srpClub();
    $s = srpScholarship($club, $owner);
    srpReport($this, srpPlayer(), $s, ['type' => 'asks_for_money']);
    $this->actingAs($owner)->post(route('scholarships.posted.close', $s))->assertSessionHasNoErrors();
    srpDecide($this, $admin, $s, 'put_back', 'Checked with the club: no fee asked')->assertSessionHasNoErrors();
    expect($s->fresh()->status)->toBe('published')->and($s->fresh()->closed_at)->not->toBeNull()
        ->and(srpBell($owner, 'admin_scholarship_put_back'))->toBeNull()
        ->and(srpBell($owner, 'admin_scholarship_put_back_closed'))->toMatchArray([
            'admin_page' => 'scholarships', 'params' => ['institution' => 'Maple Crest University', 'club' => 'Lakeside FC', 'reason' => 'Checked with the club: no fee asked'],
        ]);
    $this->actingAs($owner)->getJson(route('notifications.index'))->assertJsonPath('items.0.href', route('scholarships'));
});
