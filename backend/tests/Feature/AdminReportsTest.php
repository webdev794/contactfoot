<?php

use App\Models\AdminDecision;
use App\Models\AuditLog;
use App\Models\Club;
use App\Models\CommunityPost;
use App\Models\Conversation;
use App\Models\Guardian;
use App\Models\Offer;
use App\Models\PlayerProfile;
use App\Models\Report;
use App\Models\TrialDay;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;

// Administration part 2a (decisions.md 2026-12-24): the Reports tab (one queue of the open reports grouped by what was
// reported, newest first; decisions with a reason through the model methods, admin_decisions, audit_log and the bells;
// Undo of the latest decision) and the Guardian links tab (links on hold: release or end with a reason, both sides get a
// bell). Admin accounts only (not suspended).

function arpAdmin(string $name = 'Team Admin'): User
{
    return User::factory()->admin()->create(['name' => $name]);
}

/** Props of the Reports tab (or the Guardian links tab) as $user sees it. */
function arpProps($test, User $user, string $route = 'admin.reports', array $query = []): array
{
    $out = null;
    $test->actingAs($user)->get(route($route, $query))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out, $route) {
            $p->component($route === 'admin.guardians' ? 'admin/guardians' : 'admin/reports');
            $out = $p->toArray()['props'];
        });

    return $out;
}

/** One case of the queue (kind and id), or null. */
function arpCase(array $props, string $kind, int $id): ?array
{
    return collect($props['cases'])->firstWhere('key', $kind.'-'.$id);
}

/** Sends a decision on a case as the page does (with the version it showed). */
function arpDecide($test, User $admin, string $kind, int $id, string $decision, ?string $reason = 'Checked with the club', array $extra = [])
{
    $case = arpCase(arpProps($test, $admin), $kind, $id);

    return $test->actingAs($admin)->from(route('admin.reports'))->post(route('admin.reports.decide', ['kind' => $kind, 'id' => $id]), [
        'decision' => $decision, 'version' => $case['version'] ?? 'x', 'reason' => $reason, ...$extra,
    ]);
}

/** Undo of a decision listed under the queue. */
function arpUndo($test, User $admin, int $decisionId)
{
    return $test->actingAs($admin)->from(route('admin.reports'))->post(route('admin.reports.undo', ['decision' => $decisionId]));
}

/** A report saved as the site saves it (the Report model's rules run: money hides, a report about a link holds it). */
function arpReport(?User $by, ?Model $target, string $type = 'fake_club', array $over = [], ?int $minutesAgo = null): Report
{
    $report = Report::create([
        'reporter_id' => $by?->id, 'type' => $type, 'reportable_type' => $target?->getMorphClass(), 'reportable_id' => $target?->getKey(),
        'description' => 'Please check this.', ...$over,
    ]);
    if ($minutesAgo !== null) {
        $report->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->saveQuietly();
    }

    return $report->fresh();
}

function arpPlayer(int $age = 21, string $name = 'Ama Player'): User
{
    $user = PlayerProfile::factory()->aged($age)->create(['position' => 'striker'])->user;
    $user->forceFill(['name' => $name])->save();

    return $user->fresh();
}

/** A verified club (SK Testvik) with its owner. */
function arpClub(): array
{
    $club = Club::factory()->verified()->create(['name' => 'SK Testvik', 'country' => 'NO']);
    $owner = User::factory()->club()->create(['name' => 'Owner Testvik']);
    $club->members()->attach($owner->id, ['member_role' => 'owner']);

    return [$club, $owner];
}

function arpOffer(?Club $club = null): Offer
{
    $club ??= arpClub()[0];

    return Offer::factory()->published()->create(['club_id' => $club->id, 'position' => 'striker', 'description' => 'Free trial for strikers.']);
}

function arpTrialDay(Club $club, array $over = []): TrialDay
{
    $day = new TrialDay([
        'club_id' => $club->id, 'title' => 'Open trial day', 'city' => 'Bergen', 'country' => 'NO',
        'event_date' => now()->addDays(10)->toDateString(), 'start_time' => '09:00', 'age_min' => 18, 'age_max' => 24,
        'capacity' => 20, 'description' => 'Two sessions and a match.', 'free_trial_declared' => true, ...$over,
    ]);
    $day->save();

    return $day;
}

/** A child of 15 and her guardian (an adult account), linked 12 days ago. */
function arpLink(): array
{
    $child = arpPlayer(15, 'Fatou Child');
    $guardian = User::factory()->create(['role' => 'player', 'name' => 'Ibou Parent']);
    $link = Guardian::factory()->create(['minor_user_id' => $child->id, 'guardian_user_id' => $guardian->id, 'consent_at' => now()->subDays(12)]);

    return [$link, $child, $guardian];
}

/** The bell of one type (notifications.<key>) $user received, or null. */
function arpBell(User $user, string $key): ?array
{
    return $user->notifications()->where('type', 'notifications.'.$key)->latest('id')->first()?->data;
}

it('opens the Reports and Guardian links tabs to active admins only, and their actions are rate limited', function () {
    $this->get(route('admin.reports'))->assertRedirect(route('login'));
    $this->get(route('admin.guardians'))->assertRedirect(route('login'));
    $report = arpReport(arpPlayer(), null, 'fake_club', ['subject' => 'Fake agent']);
    [$link] = arpLink();

    foreach ([arpPlayer(), User::factory()->club()->create(), User::factory()->admin()->suspended()->create()] as $user) {
        $this->actingAs($user)->get(route('admin.reports'))->assertForbidden();
        $this->actingAs($user)->get(route('admin.guardians'))->assertForbidden();
        $this->actingAs($user)->post(route('admin.reports.decide', ['kind' => 'report', 'id' => $report->id]), [
            'decision' => 'dismissed', 'version' => 'x', 'reason' => 'Nothing to do',
        ])->assertForbidden();
        $this->actingAs($user)->post(route('admin.reports.undo', ['decision' => 1]))->assertForbidden();
        $this->actingAs($user)->post(route('admin.guardians.decide', ['link' => $link->id]), [
            'decision' => 'end', 'version' => 'x', 'reason' => 'Nothing to do',
        ])->assertForbidden();
        $this->actingAs($user)->post(route('admin.guardians.undo', ['decision' => 1]))->assertForbidden();
    }
    expect($report->fresh()->status)->toBe('open')->and(AdminDecision::count())->toBe(0)->and($link->fresh())->not->toBeNull();

    foreach (['admin.reports.decide', 'admin.reports.undo', 'admin.guardians.decide', 'admin.guardians.undo'] as $name) {
        expect(Route::getRoutes()->getByName($name)->gatherMiddleware())->toContain('throttle:admin-actions');
    }
});

it('lets only active admins moderate through the model methods (B151)', function () {
    $suspended = User::factory()->admin()->suspended()->create();
    [$club] = arpClub();
    $offer = arpOffer($club);
    $day = arpTrialDay($club);
    $post = CommunityPost::publish(arpPlayer(), 'question', 'Any trials in Norway?');
    $report = arpReport(arpPlayer(), $offer);
    [$link] = arpLink();
    $link->forceFill(['on_hold_at' => now()])->save();

    expect(fn () => $offer->hide($suspended))->toThrow(AuthorizationException::class)
        ->and(fn () => $offer->remove($suspended))->toThrow(AuthorizationException::class)
        ->and(fn () => $day->remove($suspended))->toThrow(AuthorizationException::class)
        ->and(fn () => $post->remove($suspended))->toThrow(AuthorizationException::class)
        ->and(fn () => $report->resolve($suspended, 'resolved'))->toThrow(AuthorizationException::class)
        ->and(fn () => $report->reopen($suspended))->toThrow(AuthorizationException::class)
        ->and(fn () => $link->releaseHold($suspended))->toThrow(HttpException::class)
        ->and(fn () => $link->holdAgainBy($suspended))->toThrow(HttpException::class)
        ->and(fn () => $link->end($suspended))->toThrow(HttpException::class);
    expect($offer->fresh()->status)->toBe('published')->and($report->fresh()->status)->toBe('open')
        ->and($link->fresh()->isOnHold())->toBeTrue();
});

it('lists one case per reported item, newest first, with filters, counts and no reporter for anonymous reports', function () {
    $admin = arpAdmin();
    $ama = arpPlayer(name: 'Ama Reporter');
    $kofi = arpPlayer(name: 'Kofi Reporter');
    $secret = arpPlayer(name: 'Secret Reporter');
    $agent = User::factory()->create(['role' => 'agent', 'name' => 'Pushy Agent']);

    $text = arpReport($secret, null, 'asks_for_money', ['is_anonymous' => true, 'subject' => 'M. Okoro, agent', 'description' => 'Asks 300,000 F by Wave.'], 60);
    $offer = arpOffer();
    arpReport($ama, $offer, 'fake_club', [], 180);
    arpReport($kofi, $offer, 'fake_club', ['description' => 'No such club.'], 120);
    $account = arpReport($ama, $agent, 'spam', [], 240);
    $flagged = CommunityPost::publish(arpPlayer(name: 'Post Author'), 'question', 'Trials in Norway?');
    $flagged->forceFill(['flagged_at' => now()->subMinutes(30)])->saveQuietly();
    arpReport($kofi, null, 'spam', ['subject' => 'Already handled'])->resolve($admin, 'resolved', 'Done');

    $props = arpProps($this, $admin);
    expect($props['filter'])->toBe('all')
        ->and(collect($props['cases'])->pluck('key')->all())->toBe(['post-'.$flagged->id, 'report-'.$text->id, 'offer-'.$offer->id, 'report-'.$account->id])
        ->and($props['counts'])->toBe(['all' => 4, 'protect' => 2, 'offers' => 1, 'virtual_trials' => 0, 'scholarships' => 0, 'profiles' => 0, 'community' => 1, 'conversations' => 0, 'guardian' => 0])
        ->and($props['more'])->toBeFalse()
        ->and($props['waiting'])->toBe(['reports' => 4, 'guardians' => 0, 'sponsor_texts' => 0, 'contracts' => 0, 'requests' => 0])
        ->and($props['counters'])->toMatchArray(['open_reports' => 4, 'suspicious_offers' => 1]);

    // Contactfoot Protect's free text (a subject, no target), anonymous: the team never sees who sent it.
    $case = arpCase($props, 'report', $text->id);
    expect($case)->toMatchArray(['state' => 'new', 'about' => ['target' => 'text'], 'reports_total' => 1, 'actions' => ['in_progress', 'handled', 'dismissed']])
        ->and($case['reports'][0])->toMatchArray(['type' => 'asks_for_money', 'anonymous' => true, 'by' => null, 'subject' => 'M. Okoro, agent', 'details' => 'Asks 300,000 F by Wave.'])
        ->and(json_encode($props))->not->toContain('Secret Reporter')
        ->and(arpCase($props, 'report', $account->id)['about'])->toBe(['target' => 'other']);

    // Two reports about one offer: one case, newest report first, with the reporters' names and account types.
    $case = arpCase($props, 'offer', $offer->id);
    expect($case['reports_total'])->toBe(2)
        ->and(collect($case['reports'])->pluck('by')->all())->toBe([['name' => 'Kofi Reporter', 'role' => 'player'], ['name' => 'Ama Reporter', 'role' => 'player']])
        ->and($case['actions'])->toBe(['in_progress', 'remove', 'handled', 'dismissed'])
        ->and($case['about'])->toMatchArray(['club' => 'SK Testvik', 'what' => 'positions.striker', 'status' => 'published', 'text' => 'Free trial for strikers.', 'link' => route('opportunities', ['offer' => $offer->id])]);

    // A post flagged by the checker without a report waits as "to check".
    expect(arpCase($props, 'post', $flagged->id))->toMatchArray(['state' => 'to_check', 'reports_total' => 0, 'actions' => ['restore', 'remove']])
        ->and(arpCase($props, 'post', $flagged->id)['about'])->toMatchArray(['author' => 'Post Author', 'flagged' => true, 'status' => 'published']);

    // Never an email address of the members concerned.
    foreach ([$ama, $kofi, $secret, $agent, $admin] as $user) {
        expect(json_encode($props['cases']))->not->toContain($user->email);
    }

    $protect = arpProps($this, $admin, 'admin.reports', ['type' => 'protect']);
    expect($protect['filter'])->toBe('protect')->and(collect($protect['cases'])->pluck('key')->all())->toBe(['report-'.$text->id, 'report-'.$account->id])
        ->and(arpProps($this, $admin, 'admin.reports', ['type' => 'nonsense'])['filter'])->toBe('all');
    // The other tabs show the badges too.
    $this->actingAs($admin)->get(route('admin'))->assertInertia(fn (Assert $p) => $p->where('waiting.reports', 4)->where('waiting.guardians', 0));
});

it('takes a case in hand without a reason, closes it with one of 3 to 300 characters, and undoes it', function () {
    $admin = arpAdmin();
    $reporter = arpPlayer(name: 'Awa Reporter');
    $report = arpReport($reporter, null, 'fake_club', ['subject' => 'Étoile Dorée FC']);

    arpDecide($this, $admin, 'report', $report->id, 'in_progress', null)->assertSessionHasNoErrors();
    expect($report->fresh())->status->toBe('reviewing')->resolution_note->toBeNull();
    $props = arpProps($this, $admin);
    expect(arpCase($props, 'report', $report->id))->toMatchArray(['state' => 'in_progress', 'actions' => ['handled', 'dismissed']])
        ->and(arpCase($props, 'report', $report->id)['last'])->toMatchArray(['decision' => 'in_progress', 'by' => 'Team Admin', 'reason' => null])
        ->and($props['decided'])->toBe([]);

    // Too short (after trimming), too long, missing; not possible on this case; unknown; a page that is out of date.
    arpDecide($this, $admin, 'report', $report->id, 'handled', '  ab  ')->assertSessionHasErrors(['reason' => 'admin.errors.reason']);
    arpDecide($this, $admin, 'report', $report->id, 'handled', str_repeat('a', 301))->assertSessionHasErrors(['reason' => 'admin.errors.reason']);
    arpDecide($this, $admin, 'report', $report->id, 'dismissed', null)->assertSessionHasErrors(['reason' => 'admin.errors.reason']);
    arpDecide($this, $admin, 'report', $report->id, 'remove', 'Remove it')->assertSessionHasErrors(['decision' => 'admin.errors.invalid']);
    arpDecide($this, $admin, 'report', $report->id, 'in_progress', null)->assertSessionHasErrors(['decision' => 'admin.errors.invalid']);
    arpDecide($this, $admin, 'report', $report->id, 'erase', 'Remove it')->assertSessionHasErrors(['decision' => 'admin.errors.invalid']);
    $this->actingAs($admin)->post(route('admin.reports.decide', ['kind' => 'report', 'id' => $report->id]), [
        'decision' => 'handled', 'version' => 'old-version', 'reason' => 'Checked',
    ])->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    expect($report->fresh()->status)->toBe('reviewing')->and(AdminDecision::count())->toBe(1);

    arpDecide($this, $admin, 'report', $report->id, 'handled', str_repeat('a', 300))->assertSessionHasNoErrors();
    expect($report->fresh())->status->toBe('resolved')->resolution_note->toBe(str_repeat('a', 300))->handled_by->toBe($admin->id);
    $props = arpProps($this, $admin);
    $decision = AdminDecision::where('decision', 'handled')->sole();
    expect(arpCase($props, 'report', $report->id))->toBeNull()
        ->and($props['counters']['open_reports'])->toBe(0)
        ->and($props['decided'][0])->toMatchArray(['id' => $decision->id, 'kind' => 'report', 'decision' => 'handled', 'by' => 'Team Admin', 'reason' => str_repeat('a', 300), 'undo' => true])
        ->and($props['decided'][0]['label'])->toBe(['subject' => 'Étoile Dorée FC', 'type' => 'fake_club'])
        ->and($decision)->kind->toBe('report')->subject_type->toBe($report->getMorphClass())->subject_id->toBe($report->id)
        ->and($decision->user_id)->toBeNull()->and($decision->club_id)->toBeNull()
        ->and(AuditLog::where('action', 'report_case.handled')->sole()->meta)->toBe(['decision_id' => $decision->id, 'reports' => [$report->id]]);

    // The reporter's copy of their data shows the result, never the team's note or who closed it.
    $export = $this->actingAs($reporter)->get(route('account.export'))->assertOk()->getContent();
    expect($export)->toContain('resolved')->not->toContain(str_repeat('a', 300))->not->toContain('handled_by');

    arpUndo($this, $admin, $decision->id)->assertSessionHasNoErrors();
    expect($report->fresh())->status->toBe('open')->resolution_note->toBeNull()->handled_by->toBeNull()
        ->and(arpCase(arpProps($this, $admin), 'report', $report->id)['state'])->toBe('new')
        ->and(arpProps($this, $admin)['decided'][0])->toMatchArray(['decision' => 'undone', 'undo' => false]);
    arpUndo($this, $admin, $decision->id)->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    expect(AuditLog::where('action', 'report.reopened')->count())->toBe(1);
});

it('puts back an offer hidden after a money report and tells its club why; Undo hides it again under review', function () {
    $admin = arpAdmin();
    [$club, $owner] = arpClub();
    $offer = arpOffer($club);
    $report = arpReport(arpPlayer(), $offer, 'asks_for_money', ['is_anonymous' => true]);
    expect($offer->fresh()->status)->toBe('hidden')->and($offer->fresh()->isHeldForMoneyReport())->toBeTrue();

    $props = arpProps($this, $admin, 'admin.reports', ['type' => 'offers']);
    expect(arpCase($props, 'offer', $offer->id)['actions'])->toBe(['in_progress', 'put_back', 'remove'])
        ->and(arpCase($props, 'offer', $offer->id)['about'])->toMatchArray(['status' => 'hidden', 'link' => null])
        ->and($props['counters']['suspicious_offers'])->toBe(1);
    // Hidden: it can't be only dismissed (it would stay hidden with nobody to decide).
    arpDecide($this, $admin, 'offer', $offer->id, 'dismissed', 'Nothing wrong')->assertSessionHasErrors(['decision' => 'admin.errors.invalid']);

    arpDecide($this, $admin, 'offer', $offer->id, 'put_back', 'The club confirmed the trial is free')->assertSessionHasNoErrors();
    expect($offer->fresh()->status)->toBe('published')->and($offer->fresh()->isHeldForMoneyReport())->toBeFalse()
        ->and($report->fresh()->status)->toBe('dismissed')
        ->and(arpBell($owner, 'admin_offer_put_back'))->toMatchArray([
            'admin_page' => 'club_offers', 'params' => ['what' => 'positions.striker', 'club' => 'SK Testvik', 'reason' => 'The club confirmed the trial is free'],
        ])
        ->and(AdminDecision::where('decision', 'put_back')->sole())->club_id->toBe($club->id)->subject_id->toBe($offer->id);
    $props = arpProps($this, $admin);
    expect($props['counters'])->toMatchArray(['open_reports' => 0, 'suspicious_offers' => 0])->and($props['cases'])->toBe([])
        ->and($props['decided'][0])->toMatchArray(['decision' => 'put_back', 'undo' => true, 'label' => ['club' => 'SK Testvik', 'what' => 'positions.striker']]);

    // Undo: hidden again (for asking money: the club's messages through it are held again), the report open again.
    arpUndo($this, $admin, $props['decided'][0]['id'])->assertSessionHasNoErrors();
    expect($offer->fresh()->status)->toBe('hidden')->and($offer->fresh()->isHeldForMoneyReport())->toBeTrue()
        ->and($report->fresh()->status)->toBe('open')
        ->and(arpBell($owner, 'admin_offer_hidden_again')['params'])->toBe(['what' => 'positions.striker', 'club' => 'SK Testvik']);
    $props = arpProps($this, $admin);
    expect(arpCase($props, 'offer', $offer->id)['actions'])->toBe(['in_progress', 'put_back', 'remove'])
        ->and(collect($props['decided'])->pluck('decision')->all())->toBe(['undone', 'put_back'])
        ->and(collect($props['decided'])->pluck('undo')->all())->toBe([false, false]);
});

it('removes a reported offer when it can not be put back, and a new report blocks Undo', function () {
    $admin = arpAdmin();
    [$club, $owner] = arpClub();
    $offer = arpOffer($club);
    $money = arpReport(arpPlayer(), $offer, 'asks_for_money');
    // The deadline passed while it was hidden: the publishing rules refuse it.
    $offer->forceFill(['deadline' => today()->subDay()->toDateString()])->saveQuietly();

    arpDecide($this, $admin, 'offer', $offer->id, 'put_back', 'Checked')->assertSessionHasErrors(['decision' => 'admin.reports.errors.date_passed']);
    expect($offer->fresh()->status)->toBe('hidden')->and($money->fresh()->status)->toBe('open')->and(AdminDecision::count())->toBe(0);

    arpDecide($this, $admin, 'offer', $offer->id, 'remove', 'They asked 50,000 F for the trial')->assertSessionHasNoErrors();
    expect($offer->fresh()->status)->toBe('removed')->and($money->fresh()->status)->toBe('resolved')
        // B119: removed for asking money, the club still can't write through it.
        ->and($offer->fresh()->isHeldForMoneyReport())->toBeTrue()
        ->and(arpBell($owner, 'admin_offer_removed')['params'])->toBe(['what' => 'positions.striker', 'club' => 'SK Testvik', 'reason' => 'They asked 50,000 F for the trial'])
        ->and(AuditLog::where('action', 'offer.removed')->latest('id')->first()->meta)->toBe(['reason' => 'asks_for_money'])
        ->and(AuditLog::where('action', 'report_case.removed')->sole()->meta)->toMatchArray(['reports' => [$money->id], 'from' => 'hidden']);
    $decision = AdminDecision::where('decision', 'removed')->sole();

    // Someone reports the removed offer again: Undo is no longer possible, the case is back in the queue.
    $again = arpReport(arpPlayer(), $offer, 'fake_club');
    $props = arpProps($this, $admin);
    expect($props['decided'][0])->toMatchArray(['id' => $decision->id, 'undo' => false])
        ->and(arpCase($props, 'offer', $offer->id)['actions'])->toBe(['in_progress', 'put_back', 'handled', 'dismissed'])
        ->and(arpCase($props, 'offer', $offer->id)['last'])->toMatchArray(['decision' => 'removed', 'reason' => 'They asked 50,000 F for the trial']);
    arpUndo($this, $admin, $decision->id)->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    expect($offer->fresh()->status)->toBe('removed')->and($again->fresh()->status)->toBe('open');

    // The new report is closed as handled: the offer stays removed.
    arpDecide($this, $admin, 'offer', $offer->id, 'handled', 'Already removed')->assertSessionHasNoErrors();
    expect($again->fresh()->status)->toBe('resolved')->and(arpProps($this, $admin)['cases'])->toBe([]);
});

it('removes a trial day reported for money, refuses to put back a past one, and tells the club', function () {
    $admin = arpAdmin();
    [$club, $owner] = arpClub();
    $day = arpTrialDay($club);
    $report = arpReport(arpPlayer(), $day, 'asks_for_money');
    expect($day->fresh()->status)->toBe('hidden');

    $case = arpCase(arpProps($this, $admin, 'admin.reports', ['type' => 'offers']), 'trial_day', $day->id);
    expect($case['actions'])->toBe(['in_progress', 'put_back', 'remove'])
        ->and($case['about'])->toMatchArray(['club' => 'SK Testvik', 'title' => 'Open trial day', 'city' => 'Bergen', 'status' => 'hidden', 'link' => null]);

    $day->forceFill(['event_date' => today()->subDay()->toDateString()])->saveQuietly();
    arpDecide($this, $admin, 'trial_day', $day->id, 'put_back', 'Checked')->assertSessionHasErrors(['decision' => 'admin.reports.errors.date_passed']);
    expect($day->fresh()->status)->toBe('hidden');

    arpDecide($this, $admin, 'trial_day', $day->id, 'remove', 'They asked 20,000 F per player')->assertSessionHasNoErrors();
    expect($day->fresh()->status)->toBe('removed')->and($day->fresh()->isHeldForMoneyReport())->toBeTrue()
        ->and($report->fresh()->status)->toBe('resolved')
        ->and(arpBell($owner, 'admin_trial_day_removed'))->toMatchArray([
            'trial_day_id' => $day->id, 'params' => ['title' => 'Open trial day', 'reason' => 'They asked 20,000 F per player'],
        ]);
    $this->actingAs($owner)->getJson(route('notifications.index'))->assertOk()
        ->assertJsonPath('items.0.key', 'notifications.admin_trial_day_removed')
        ->assertJsonPath('items.0.href', route('trial_days', ['event' => $day->id]));
});

it('shows a hidden Community post again or removes a reported one, tells its author, and checks flagged posts', function () {
    $admin = arpAdmin();
    $author = arpPlayer(name: 'Kojo Author');
    $post = CommunityPost::publish($author, 'question', 'Is this academy real?');
    $money = arpReport(arpPlayer(), $post, 'asks_for_money');
    expect($post->fresh()->status)->toBe('hidden');

    $case = arpCase(arpProps($this, $admin, 'admin.reports', ['type' => 'community']), 'post', $post->id);
    expect($case['actions'])->toBe(['in_progress', 'restore', 'remove'])
        ->and($case['about'])->toMatchArray(['author' => 'Kojo Author', 'author_role' => 'player', 'category' => 'question', 'status' => 'hidden', 'text' => 'Is this academy real?']);

    arpDecide($this, $admin, 'post', $post->id, 'restore', 'Nothing about money in this post')->assertSessionHasNoErrors();
    expect($post->fresh()->status)->toBe('published')->and($money->fresh()->status)->toBe('dismissed')
        ->and(arpBell($author, 'admin_post_restored'))->toMatchArray(['admin_page' => 'community', 'params' => ['reason' => 'Nothing about money in this post']])
        ->and(AdminDecision::where('decision', 'restored')->sole()->user_id)->toBe($author->id);

    // Published and reported once (nothing hidden): removed for good.
    $spam = CommunityPost::publish($author, 'question', 'Who wants new boots? Ask me.');
    $report = arpReport(arpPlayer(), $spam, 'spam');
    expect($spam->fresh()->status)->toBe('published');
    arpDecide($this, $admin, 'post', $spam->id, 'remove', 'Adverts are not allowed')->assertSessionHasNoErrors();
    expect($spam->fresh()->status)->toBe('removed')->and($report->fresh()->status)->toBe('resolved')
        ->and(arpBell($author, 'admin_post_removed')['params'])->toBe(['reason' => 'Adverts are not allowed']);

    // Undo: shown again as it was before the decision (B240; the author is told), the report open again.
    $decided = arpProps($this, $admin)['decided'];
    expect($decided[0])->toMatchArray(['decision' => 'removed', 'undo' => true, 'label' => ['author' => 'Kojo Author', 'text' => 'Who wants new boots? Ask me.']]);
    arpUndo($this, $admin, $decided[0]['id'])->assertSessionHasNoErrors();
    expect($spam->fresh()->status)->toBe('published')->and($report->fresh()->status)->toBe('open')
        ->and(arpBell($author, 'admin_post_undone'))->toMatchArray(['admin_page' => 'community'])
        ->and(arpCase(arpProps($this, $admin), 'post', $spam->id)['actions'])->toBe(['in_progress', 'restore', 'remove']);

    // Flagged by the checker, never reported: kept (flag cleared) without a bell, the author never knew.
    $flagged = CommunityPost::publish($author, 'question', 'Trials in Norway?');
    $flagged->forceFill(['flagged_at' => now()])->saveQuietly();
    $bells = $author->notifications()->count();
    arpDecide($this, $admin, 'post', $flagged->id, 'restore', 'Nothing wrong')->assertSessionHasNoErrors();
    expect($flagged->fresh())->status->toBe('published')->flagged_at->toBeNull()
        ->and($author->notifications()->count())->toBe($bells)
        ->and(arpCase(arpProps($this, $admin), 'post', $flagged->id))->toBeNull();
});

it('shows a reported conversation up to the report and warns or suspends one of the people who wrote in it', function () {
    $admin = arpAdmin();
    $player = arpPlayer(name: 'Yaw Player');
    $photo = User::factory()->create(['role' => 'photographer', 'name' => 'Kwame Lens']);
    $conversation = Conversation::openDirect($photo, $player);
    $conversation->send($photo, 'Hello, I film matches.');
    $conversation->send($player, 'How much?');
    $conversation->send($photo, 'Send 25,000 F first by Wave.');
    $report = arpReport($player, $conversation, 'asks_for_money', ['description' => 'He wants money first.']);
    $this->travel(5)->minutes();
    $conversation->send($photo, 'Written after the report.');

    $case = arpCase(arpProps($this, $admin, 'admin.reports', ['type' => 'conversations']), 'conversation', $conversation->id);
    expect($case['actions'])->toBe(['in_progress', 'warn', 'suspend', 'no_action', 'handled'])
        ->and($case['about'])->toMatchArray(['club' => null, 'people' => ['Kwame Lens', 'Yaw Player'], 'context' => null, 'messages_total' => 4])
        ->and(collect($case['about']['messages'])->pluck('text')->all())->toBe(['Hello, I film matches.', 'How much?', 'Send 25,000 F first by Wave.'])
        ->and(collect($case['accounts'])->map(fn (array $a) => [$a['name'], $a['role'], $a['reporter'], $a['minor']])->all())
        ->toBe([['Kwame Lens', 'photographer', false, false], ['Yaw Player', 'player', true, false]]);

    // Only an account that wrote in it (never an admin or anyone else).
    arpDecide($this, $admin, 'conversation', $conversation->id, 'warn', 'Do not ask for money', ['account' => arpPlayer()->id])
        ->assertSessionHasErrors(['decision' => 'admin.errors.invalid']);
    arpDecide($this, $admin, 'conversation', $conversation->id, 'warn', 'Do not ask for money', ['account' => $admin->id])
        ->assertSessionHasErrors(['decision' => 'admin.errors.invalid']);
    arpDecide($this, $admin, 'conversation', $conversation->id, 'warn', 'Do not ask for money')
        ->assertSessionHasErrors(['decision' => 'admin.errors.invalid']);

    arpDecide($this, $admin, 'conversation', $conversation->id, 'warn', 'Do not ask for money', ['account' => $photo->id])->assertSessionHasNoErrors();
    expect($report->fresh()->status)->toBe('resolved')->and($photo->fresh()->status)->toBe('active')
        ->and(arpBell($photo, 'admin_account_warned'))->toMatchArray(['conversation_id' => $conversation->id, 'params' => ['reason' => 'Do not ask for money']])
        ->and(AuditLog::where('action', 'user.warned')->sole())->target_id->toBe($photo->id)->actor_id->toBe($admin->id)
        ->and(arpProps($this, $admin)['decided'][0])->toMatchArray(['decision' => 'warned', 'undo' => false]);
    arpUndo($this, $admin, AdminDecision::where('decision', 'warned')->sole()->id)->assertSessionHasErrors(['decision' => 'admin.errors.changed']);

    // A new report about the same conversation: the account is suspended, as on Accounts (bell with the reason).
    $second = arpReport($player, $conversation, 'harassment');
    arpDecide($this, $admin, 'conversation', $conversation->id, 'suspend', 'Second money request', ['account' => $photo->id])->assertSessionHasNoErrors();
    expect($photo->fresh()->status)->toBe('suspended')->and($second->fresh()->status)->toBe('resolved')
        ->and(arpBell($photo, 'admin_account_suspended')['params'])->toBe(['reason' => 'Second money request'])
        ->and(AdminDecision::where('kind', 'account')->sole())->decision->toBe('suspended')->user_id->toBe($photo->id)
        ->and(AdminDecision::where('kind', 'report')->orderBy('id')->pluck('decision')->all())->toBe(['warned', 'suspended']);

    // A crafted Warn of a writer already suspended is refused (the page offers Warn to active accounts only).
    $fourth = arpReport($player, $conversation, 'fake_club');
    arpDecide($this, $admin, 'conversation', $conversation->id, 'warn', 'Do not ask for money', ['account' => $photo->id])
        ->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    expect($fourth->fresh()->status)->toBe('open')->and(AuditLog::where('action', 'user.warned')->count())->toBe(1);

    // No action: closes the case, the reports dismissed.
    $third = arpReport($player, $conversation, 'spam');
    arpDecide($this, $admin, 'conversation', $conversation->id, 'no_action', 'Already suspended')->assertSessionHasNoErrors();
    expect($third->fresh()->status)->toBe('dismissed')->and(arpProps($this, $admin)['cases'])->toBe([]);
});

it('lists guardian links on hold and releases one: both sides told, the reports dismissed; Undo holds it again', function () {
    $admin = arpAdmin();
    [$link, $child, $guardian] = arpLink();
    $report = arpReport($child, $link, 'minor_safety', ['description' => 'It is not my father.']);
    expect($link->fresh()->isOnHold())->toBeTrue()->and($child->fresh()->hasLinkedGuardian())->toBeFalse();

    $props = arpProps($this, $admin, 'admin.guardians');
    $item = $props['held']['links'][0];
    expect($props['held']['total'])->toBe(1)->and($props['waiting'])->toBe(['reports' => 1, 'guardians' => 1, 'sponsor_texts' => 0, 'contracts' => 0, 'requests' => 0])
        ->and($item)->toMatchArray(['id' => $link->id, 'held_by' => 'report', 'linked_since' => now()->subDays(12)->toDateString(), 'last' => null])
        ->and($item['child'])->toMatchArray(['name' => 'Fatou Child', 'role' => 'player', 'status' => 'active', 'age' => 15])
        ->and($item['guardian'])->toMatchArray(['name' => 'Ibou Parent', 'status' => 'active'])
        ->and($item['reports'])->toHaveCount(1)
        ->and($item['reports'][0])->toMatchArray(['id' => $report->id, 'type' => 'minor_safety', 'about' => 'link', 'by_child' => true, 'details' => 'It is not my father.'])
        ->and(json_encode($props))->not->toContain($guardian->email)->not->toContain($child->email);
    // On the Reports tab the case points to this tab (only "In progress" there).
    $case = arpCase(arpProps($this, $admin, 'admin.reports', ['type' => 'guardian']), 'guardian', $link->id);
    expect($case['actions'])->toBe(['in_progress'])
        ->and($case['about'])->toBe(['child' => 'Fatou Child', 'guardian' => 'Ibou Parent', 'on_hold' => true, 'link' => route('admin.guardians')]);

    $decide = fn (array $data) => $this->actingAs($admin)->from(route('admin.guardians'))->post(route('admin.guardians.decide', ['link' => $link->id]), $data);
    $decide(['decision' => 'release', 'version' => $item['version'], 'reason' => ' no '])->assertSessionHasErrors(['reason' => 'admin.errors.reason']);
    $decide(['decision' => 'release', 'version' => $item['version'], 'reason' => str_repeat('b', 301)])->assertSessionHasErrors(['reason' => 'admin.errors.reason']);
    $decide(['decision' => 'pause', 'version' => $item['version'], 'reason' => 'Called both'])->assertSessionHasErrors(['decision' => 'admin.errors.invalid']);
    $decide(['decision' => 'release', 'version' => 'old', 'reason' => 'Called both'])->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    expect($link->fresh()->isOnHold())->toBeTrue()->and(AdminDecision::count())->toBe(0);

    $decide(['decision' => 'release', 'version' => $item['version'], 'reason' => 'Called both, it is her father'])->assertSessionHasNoErrors();
    expect($link->fresh()->isOnHold())->toBeFalse()->and($child->fresh()->hasLinkedGuardian())->toBeTrue()
        ->and($report->fresh())->status->toBe('dismissed')->resolution_note->toBe('Called both, it is her father')
        // The result, not the reason (a safety check), each with the other side's name.
        ->and(arpBell($child, 'guardian_released')['params'])->toBe(['name' => 'Ibou Parent'])
        ->and(arpBell($guardian, 'guardian_released')['params'])->toBe(['name' => 'Fatou Child'])
        ->and(AdminDecision::sole())->kind->toBe('guardian_link')->decision->toBe('released')->user_id->toBeNull()->subject_id->toBe($link->id)
        ->and(AuditLog::where('action', 'guardian_case.released')->sole()->meta['reports'])->toBe([$report->id]);
    $props = arpProps($this, $admin, 'admin.guardians');
    expect($props['held']['links'])->toBe([])
        ->and($props['decided'][0])->toMatchArray(['decision' => 'released', 'child' => 'Fatou Child', 'guardian' => 'Ibou Parent', 'reason' => 'Called both, it is her father', 'by' => 'Team Admin', 'undo' => true])
        ->and(arpProps($this, $admin)['cases'])->toBe([]);
    // The same page sent twice: changed.
    $decide(['decision' => 'end', 'version' => $item['version'], 'reason' => 'Called both'])->assertSessionHasErrors(['decision' => 'admin.errors.changed']);

    // Undo: on hold again "by the team", the report open again.
    $this->actingAs($admin)->post(route('admin.guardians.undo', ['decision' => $props['decided'][0]['id']]))->assertSessionHasNoErrors();
    expect($link->fresh()->isOnHold())->toBeTrue()->and($report->fresh()->status)->toBe('open')
        // Both were told "it counts again": now "on hold again" (job 3 note).
        ->and(arpBell($child, 'guardian_held_again')['params'])->toBe(['name' => 'Ibou Parent'])
        ->and(arpBell($guardian, 'guardian_held_again')['params'])->toBe(['name' => 'Fatou Child']);
    $props = arpProps($this, $admin, 'admin.guardians');
    expect($props['held']['links'][0]['held_by'])->toBe('team')
        ->and(collect($props['decided'])->pluck('decision')->all())->toBe(['undone', 'released'])
        ->and(collect($props['decided'])->pluck('undo')->all())->toBe([false, false]);
    $this->actingAs($admin)->post(route('admin.guardians.undo', ['decision' => $props['decided'][1]['id']]))->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
});

it('ends a guardian link on hold: deleted, both sides told by "Contactfoot", the reports closed, no Undo', function () {
    $admin = arpAdmin();
    [$link, $child, $guardian] = arpLink();
    $report = arpReport($child, $link, 'minor_safety');
    $item = arpProps($this, $admin, 'admin.guardians')['held']['links'][0];

    $this->actingAs($admin)->post(route('admin.guardians.decide', ['link' => $link->id]), [
        'decision' => 'end', 'version' => $item['version'], 'reason' => 'Not her parent',
    ])->assertSessionHasNoErrors();
    expect(Guardian::find($link->id))->toBeNull()->and($report->fresh()->status)->toBe('resolved')
        ->and(arpBell($child, 'guardian_ended')['params'])->toBe(['name' => 'Contactfoot'])
        ->and(arpBell($guardian, 'guardian_ended')['params'])->toBe(['name' => 'Contactfoot'])
        ->and(AdminDecision::sole())->decision->toBe('ended')->reason->toBe('Not her parent')
        ->and(AuditLog::where('action', 'guardian_case.ended')->sole()->meta['reports'])->toBe([$report->id]);
    $props = arpProps($this, $admin, 'admin.guardians');
    expect($props['held'])->toBe(['links' => [], 'total' => 0])
        ->and($props['decided'][0])->toMatchArray(['decision' => 'ended', 'child' => 'Fatou Child', 'guardian' => 'Ibou Parent', 'undo' => false])
        ->and(arpProps($this, $admin)['cases'])->toBe([]);
    $this->actingAs($admin)->post(route('admin.guardians.undo', ['decision' => $props['decided'][0]['id']]))->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
});

it('releases a link held by a report about the guardian\'s account, which stays on the Reports tab', function () {
    $admin = arpAdmin();
    [$link, $child, $guardian] = arpLink();
    $report = arpReport(arpPlayer(name: 'Worried Coach'), $guardian, 'harassment');
    expect($link->fresh()->isOnHold())->toBeTrue();

    $item = arpProps($this, $admin, 'admin.guardians')['held']['links'][0];
    expect($item['reports'][0])->toMatchArray(['id' => $report->id, 'about' => 'account', 'by_child' => false, 'by' => ['name' => 'Worried Coach', 'role' => 'player']]);
    $this->actingAs($admin)->post(route('admin.guardians.decide', ['link' => $link->id]), [
        'decision' => 'release', 'version' => $item['version'], 'reason' => 'The report is about something else',
    ])->assertSessionHasNoErrors();
    expect($link->fresh()->isOnHold())->toBeFalse()->and($report->fresh()->status)->toBe('open')
        ->and(arpCase(arpProps($this, $admin), 'report', $report->id)['about'])->toBe(['target' => 'other']);
});

it('saves a new report from the same member once the team closed the first one (the rules run again)', function () {
    $admin = arpAdmin();
    [$link, $child] = arpLink();
    $report = fn () => $this->actingAs($child)->post(route('guardian.report', $link), ['type' => 'minor_safety', 'description' => 'Not my father.']);
    $report()->assertSessionHasNoErrors();
    $report()->assertSessionHasNoErrors();
    expect(Report::count())->toBe(1)->and($link->fresh()->isOnHold())->toBeTrue();

    $item = arpProps($this, $admin, 'admin.guardians')['held']['links'][0];
    $this->actingAs($admin)->post(route('admin.guardians.decide', ['link' => $link->id]), [
        'decision' => 'release', 'version' => $item['version'], 'reason' => 'Checked by phone',
    ])->assertSessionHasNoErrors();
    expect($link->fresh()->isOnHold())->toBeFalse();
    $report()->assertSessionHasNoErrors();
    expect(Report::count())->toBe(2)->and($link->fresh()->isOnHold())->toBeTrue();

    // Messages: the same.
    $player = arpPlayer(name: 'Yaw Player');
    $agent = User::factory()->create(['role' => 'agent', 'name' => 'Pushy Agent']);
    $conversation = Conversation::openDirect($agent, $player);
    $conversation->send($agent, 'Pay 100,000 F and I sign you.');
    $send = fn () => $this->actingAs($player)->post(route('messages.report', $conversation), ['type' => 'asks_for_money']);
    $send();
    $send();
    expect(Report::where('reportable_id', $conversation->id)->where('reportable_type', $conversation->getMorphClass())->count())->toBe(1);
    arpDecide($this, $admin, 'conversation', $conversation->id, 'no_action', 'Asked him to explain')->assertSessionHasNoErrors();
    $send();
    expect(Report::where('reportable_id', $conversation->id)->where('reportable_type', $conversation->getMorphClass())->count())->toBe(2)->and(arpCase(arpProps($this, $admin), 'conversation', $conversation->id)['state'])->toBe('new');
});

it('seeds the demo reports and one guardian link on hold once', function () {
    $this->seed(DemoSeeder::class);
    $admin = User::firstWhere('email', 'admin@example.com');
    $fatou = User::firstWhere('email', 'fatou.ndiaye@example.com');
    $ibou = User::firstWhere('email', 'ibou.ndiaye@example.com');
    $link = Guardian::where('minor_user_id', $fatou->id)->sole();
    expect($fatou->isMinor())->toBeTrue()->and($link->guardian_user_id)->toBe($ibou->id)->and($link->isOnHold())->toBeTrue()
        ->and(arpProps($this, $admin, 'admin.guardians')['held']['total'])->toBe(1);

    $props = arpProps($this, $admin);
    expect($props['counts']['guardian'])->toBe(1)->and($props['counts']['conversations'])->toBeGreaterThanOrEqual(1)
        ->and($props['counts']['community'])->toBeGreaterThanOrEqual(1)->and($props['counts']['offers'])->toBeGreaterThanOrEqual(2);
    // A reported trial day, not an offer: demo:refresh-dates leaves offers with an open report as they are.
    $camp = TrialDay::where('title', 'Goalkeeper camp')->sole();
    expect(arpCase($props, 'trial_day', $camp->id)['actions'])->toBe(['in_progress', 'remove', 'handled', 'dismissed'])
        ->and(Offer::whereHas('reports', fn ($q) => $q->whereIn('status', Report::OPEN_STATUSES))->where('status', 'published')->count())->toBe(0);
    $protect = collect(arpProps($this, $admin, 'admin.reports', ['type' => 'protect'])['cases']);
    $okoro = $protect->firstWhere('reports.0.subject', 'M. Okoro, agent (WhatsApp)');
    expect($okoro['reports'][0])->toMatchArray(['anonymous' => true, 'by' => null, 'type' => 'asks_for_money'])
        ->and($protect->firstWhere('reports.0.subject', 'Étoile Dorée FC (Abidjan)')['state'])->toBe('in_progress');

    $reports = Report::count();
    $this->seed(DemoSeeder::class);
    expect(Report::count())->toBe($reports)->and(Guardian::where('minor_user_id', $fatou->id)->count())->toBe(1)
        ->and(AuditLog::where('action', DemoSeeder::ADMIN_REPORTS_SEEDED_ACTION)->count())->toBe(1);
});
