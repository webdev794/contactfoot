<?php

use App\Exceptions\TrialActionRefused;
use App\Models\AdminDecision;
use App\Models\AuditLog;
use App\Models\Club;
use App\Models\Guardian;
use App\Models\Media;
use App\Models\PlayerProfile;
use App\Models\Report;
use App\Models\User;
use App\Models\VirtualTrial;
use App\Models\VirtualTrialSubmission;
use Database\Seeders\DemoSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

// Virtual trials follow-ups (decisions.md 2026-12-31): a parent or guardian whose link counts sees the trials their child
// sent, read only; anyone signed in reports a club's trial ("asks for money" hides it pending review and holds the club's
// messages through it, B117); the team decides on Administration › Reports (filter "Virtual trials"): put back, remove,
// handled, dismissed, with the club's staff's bells and Undo.

beforeEach(function () {
    Storage::fake('local');
    config(['video.driver' => 'local', 'video.local.disk' => 'local', 'video.local.max_mb' => 100, 'video.max_per_user' => 20]);
});

/** @return array{0: Club, 1: User} a verified club (Lakeside FC) and its owner */
function vtmClub(): array
{
    $club = Club::factory()->verified()->create(['name' => 'Lakeside FC', 'country' => 'BE']);
    $owner = User::factory()->club()->create();
    $club->members()->attach($owner->id, ['member_role' => 'owner']);

    return [$club, $owner];
}

function vtmTrial(Club $club, array $over = []): VirtualTrial
{
    return VirtualTrial::create(array_merge([
        'club_id' => $club->id, 'title' => 'U19 virtual trial', 'position' => null, 'country' => 'BE',
        'age_min' => 15, 'age_max' => 23, 'drills' => ['sprint', 'shots'], 'deadline' => now()->addDays(10)->toDateString(),
        'free_trial_declared' => true,
    ], $over));
}

function vtmPlayer(int $age = 21): User
{
    return PlayerProfile::factory()->aged($age)->create(['position' => 'striker'])->user->fresh();
}

/** A child (16) with a consented parent: [child, parent, link]. */
function vtmFamily(): array
{
    $child = PlayerProfile::factory()->minor(16)->create(['name' => 'Kwame Child'])->user->fresh();
    $parent = User::factory()->create(['role' => 'player', 'email' => 'parent.vtm@example.com']);
    $link = Guardian::factory()->create(['guardian_user_id' => $parent->id, 'minor_user_id' => $child->id, 'consent_at' => now()]);

    return [$child, $parent, $link];
}

/** The player sends the trial with their own videos (the controller's flow). */
function vtmSend($test, User $player, VirtualTrial $trial): VirtualTrialSubmission
{
    foreach ($trial->drills as $drill) {
        $media = Media::factory()->verifiedClubsOnly()->create(['user_id' => $player->id]);
        $test->actingAs($player)->post(route('virtual_trials.attach', [$trial, $drill]), ['media_id' => $media->id])->assertSessionHasNoErrors();
    }
    $test->actingAs($player)->post(route('virtual_trials.send', $trial))->assertSessionHasNoErrors();

    return VirtualTrialSubmission::where('virtual_trial_id', $trial->id)->where('user_id', $player->id)->sole();
}

function vtmProps($test, ?User $user, string $route = 'virtual_trials', array $query = []): array
{
    $out = null;
    ($user ? $test->actingAs($user) : $test)->get(route($route, $query))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $out = $p->toArray()['props'];
        });

    return $out;
}

function vtmReport($test, User $by, VirtualTrial $trial, array $data = [])
{
    return $test->actingAs($by)->from(route('virtual_trials'))
        ->post(route('virtual_trials.report', $trial), $data + ['type' => 'fake_club', 'description' => 'Please check this.']);
}

function vtmCase($test, User $admin, int $id, array $query = []): ?array
{
    return collect(vtmProps($test, $admin, 'admin.reports', $query)['cases'])->firstWhere('key', 'virtual_trial-'.$id);
}

function vtmDecide($test, User $admin, VirtualTrial $trial, string $decision, ?string $reason = 'Checked with the club')
{
    $case = vtmCase($test, $admin, $trial->id);

    return $test->actingAs($admin)->from(route('admin.reports'))->post(route('admin.reports.decide', ['kind' => 'virtual_trial', 'id' => $trial->id]), [
        'decision' => $decision, 'version' => $case['version'] ?? 'x', 'reason' => $reason,
    ]);
}

function vtmBell(User $user, string $key): ?array
{
    return $user->notifications()->where('type', 'notifications.'.$key)->latest('id')->first()?->data;
}

it('shows a parent or guardian whose link counts the trials their child sent, read only, and nothing else', function () {
    [$club, $owner] = vtmClub();
    $trial = vtmTrial($club);
    $draftTrial = vtmTrial($club, ['title' => 'Goalkeepers only']);
    [$child, $parent, $link] = vtmFamily();
    $submission = vtmSend($this, $child, $trial);
    // A draft (one video, not sent) is never shown.
    $media = Media::factory()->verifiedClubsOnly()->create(['user_id' => $child->id]);
    $this->actingAs($child)->post(route('virtual_trials.attach', [$draftTrial, 'sprint']), ['media_id' => $media->id])->assertSessionHasNoErrors();
    $this->actingAs($owner)->patch(route('virtual_trials.review', $submission), ['status' => 'shortlisted'])->assertSessionHasNoErrors();

    $props = vtmProps($this, $parent);
    expect($props['wardTrials'])->toHaveCount(1);
    $ward = $props['wardTrials'][0];
    expect($ward['ward'])->toBe(['id' => $child->id, 'name' => 'Kwame Child'])
        ->and(collect($ward['trials'])->pluck('id')->all())->toBe([$trial->id])
        ->and($ward['trials'][0])->toMatchArray(['club' => 'Lakeside FC', 'title' => 'U19 virtual trial', 'status' => 'published'])
        ->and($ward['trials'][0]['submission'])->toMatchArray(['status' => 'shortlisted', 'sent_at' => today()->toDateString(), 'videos' => ['sprint' => true, 'shots' => true]]);
    // Read only, no private data: no video links, no email, no date of birth.
    $json = json_encode($props['wardTrials']);
    expect($json)->not->toContain('url')->not->toContain($child->email)->not->toContain('date_of_birth')
        ->not->toContain((string) $child->playerProfile->date_of_birth?->toDateString());

    // A deleted video shows as missing (false), the drill stays.
    Media::where('user_id', $child->id)->first()->delete();
    $videos = vtmProps($this, $parent)['wardTrials'][0]['trials'][0]['submission']['videos'];
    expect(array_values($videos))->toContain(false);

    // Links on hold or not consented: nothing. Another adult, the club, a guest: nothing.
    $link->forceFill(['on_hold_at' => now()])->save();
    expect(vtmProps($this, $parent)['wardTrials'])->toBe([]);
    $link->forceFill(['on_hold_at' => null, 'consent_at' => null])->save();
    expect(vtmProps($this, $parent)['wardTrials'])->toBe([]);
    expect(vtmProps($this, vtmPlayer())['wardTrials'])->toBe([])
        ->and(vtmProps($this, $owner)['wardTrials'])->toBe([])
        ->and(vtmProps($this, null)['wardTrials'])->toBe([]);
});

it('lets anyone signed in report a trial on the list once while the report is open; money hides it pending review', function () {
    [$club, $owner] = vtmClub();
    $trial = vtmTrial($club);
    $player = vtmPlayer();

    // Guests sign in first.
    $this->post(route('virtual_trials.report', $trial), ['type' => 'other'])->assertRedirect(route('login'));
    expect(vtmProps($this, $player)['options']['reportTypes'])->toContain('asks_for_money');

    vtmReport($this, $player, $trial, ['anonymous' => true, 'description' => "Line one\u{202E}\nline two"])->assertSessionHasNoErrors();
    $report = Report::sole();
    expect($report->reporter_id)->toBe($player->id)->and($report->is_anonymous)->toBeTrue()
        ->and($report->reportable_type)->toBe($trial->getMorphClass())->and($report->reportable_id)->toBe($trial->id)
        ->and($report->description)->toBe("Line one\nline two")
        ->and($trial->fresh()->status)->toBe('published');

    // Same reason while open: nothing new. Invalid reason / too long: refused.
    vtmReport($this, $player, $trial)->assertSessionHasNoErrors();
    expect(Report::count())->toBe(1);
    vtmReport($this, $player, $trial, ['type' => 'nope'])->assertSessionHasErrors(['type' => 'messages.errors.report_type']);
    vtmReport($this, $player, $trial, ['description' => str_repeat('a', 1001)])->assertSessionHasErrors(['description' => 'messages.errors.report_details']);

    // "Asks for money": hidden at once, off the list, no new videos, an audit row without an actor.
    vtmReport($this, vtmPlayer(), $trial, ['type' => 'asks_for_money'])->assertSessionHasNoErrors();
    expect($trial->fresh()->status)->toBe('hidden')
        ->and(VirtualTrial::publiclyVisible()->whereKey($trial->id)->exists())->toBeFalse()
        ->and(AuditLog::where('action', 'virtual_trial.hidden')->sole()->meta)->toBe(['reason' => 'reported_asks_for_money', 'by' => 'system'])
        ->and(collect(vtmProps($this, vtmPlayer())['trials'])->pluck('id')->all())->not->toContain($trial->id);
    $late = vtmPlayer();
    $media = Media::factory()->verifiedClubsOnly()->create(['user_id' => $late->id]);
    $this->actingAs($late)->post(route('virtual_trials.attach', [$trial, 'sprint']), ['media_id' => $media->id])
        ->assertSessionHasErrors(['trial' => 'virtual_trials.errors.trial_closed']);

    // A hidden trial can't be reported by someone who never sent it.
    vtmReport($this, vtmPlayer(), $trial)->assertSessionHasErrors(['report' => 'not_available']);

    // The club sees it hidden, may not close it, and can't write to the players through it (B117).
    $clubRow = collect(vtmProps($this, $owner)['trials'])->firstWhere('id', $trial->id);
    expect($clubRow['status'])->toBe('hidden')->and($clubRow['messaging_blocked'])->toBeTrue();
    $this->actingAs($owner)->post(route('virtual_trials.close', $trial))->assertSessionHasErrors(['trial' => 'virtual_trials.errors.not_published']);
    expect($trial->fresh()->status)->toBe('hidden');

    // Protect › My reports names it as the reporter saw it.
    $this->actingAs($player)->get(route('protect'))->assertInertia(fn (Assert $p) => $p
        ->where('myReports.0.about', ['kind' => 'virtual_trial', 'text' => 'U19 virtual trial', 'club' => 'Lakeside FC']));
});

it('lets a player who sent a closed trial, or their parent, report it; the club cannot message through a money-held trial', function () {
    [$club, $owner] = vtmClub();
    $trial = vtmTrial($club);
    [$child, $parent] = vtmFamily();
    $submission = vtmSend($this, $child, $trial);
    $trial->close();

    // Closed: off the list, but the child and the parent may still report it; a stranger may not.
    vtmReport($this, vtmPlayer(), $trial)->assertSessionHasErrors(['report' => 'not_available']);
    vtmReport($this, $parent, $trial)->assertSessionHasNoErrors();
    vtmReport($this, $child, $trial, ['type' => 'asks_for_money'])->assertSessionHasNoErrors();
    expect(Report::count())->toBe(2)
        // Only a published trial is hidden by a money report: closed stays closed, the team decides.
        ->and($trial->fresh()->status)->toBe('closed');

    // A money-held published trial: the club can't open a conversation through it, the player still can.
    $open = vtmTrial($club, ['title' => 'Second trial']);
    $adult = vtmPlayer();
    $sent = vtmSend($this, $adult, $open);
    vtmReport($this, vtmPlayer(), $open, ['type' => 'asks_for_money'])->assertSessionHasNoErrors();
    expect($open->fresh()->status)->toBe('hidden');
    $this->actingAs($owner)->post(route('messages.trial', $sent), ['body' => 'Hello'])->assertSessionHasErrors(['message' => 'messages.errors.under_review']);
    $this->actingAs($adult)->post(route('messages.trial', $sent), ['body' => 'Hello'])->assertSessionHasNoErrors();
});

it('puts reported trials on the Reports tab, its own filter, with no private data, for admins only', function () {
    [$club, $owner] = vtmClub();
    $trial = vtmTrial($club, ['position' => 'striker']);
    $child = vtmFamily()[0];
    vtmSend($this, $child, $trial);
    $reporter = vtmPlayer();
    vtmReport($this, $reporter, $trial, ['type' => 'fake_club'])->assertSessionHasNoErrors();
    $admin = User::factory()->admin()->create();

    $props = vtmProps($this, $admin, 'admin.reports', ['type' => 'virtual_trials']);
    expect($props['filter'])->toBe('virtual_trials')->and($props['counts']['virtual_trials'])->toBe(1)
        ->and($props['counts']['all'])->toBeGreaterThanOrEqual(1)->and($props['counts']['offers'])->toBe(0);
    $case = collect($props['cases'])->firstWhere('key', 'virtual_trial-'.$trial->id);
    expect($case['kind'])->toBe('virtual_trial')->and($case['state'])->toBe('new')
        ->and($case['actions'])->toBe(['in_progress', 'remove', 'handled', 'dismissed'])
        ->and($case['about'])->toMatchArray([
            'club' => 'Lakeside FC', 'title' => 'U19 virtual trial', 'position' => 'striker', 'drills' => ['sprint', 'shots'],
            'status' => 'published', 'sent' => 1, 'link' => route('virtual_trials', ['trial' => $trial->id]),
        ])
        ->and($case['reports'][0]['by']['name'])->toBe($reporter->name);
    // Never the players who sent it, emails or dates of birth.
    $json = json_encode($case);
    expect($json)->not->toContain($child->email)->not->toContain($reporter->email)->not->toContain($owner->email)
        ->not->toContain('Kwame Child')->not->toContain('date_of_birth');
    // In "All" too; not in "Offers and trial days".
    expect(vtmCase($this, $admin, $trial->id))->not->toBeNull()
        ->and(vtmCase($this, $admin, $trial->id, ['type' => 'offers']))->toBeNull();

    // Other roles: 403 on the tab and the decision; the model refuses a non-admin too.
    foreach ([$owner, $reporter, User::factory()->admin()->create(['status' => 'suspended'])] as $user) {
        $this->actingAs($user)->get(route('admin.reports'))->assertForbidden();
        $this->actingAs($user)->post(route('admin.reports.decide', ['kind' => 'virtual_trial', 'id' => $trial->id]), [
            'decision' => 'remove', 'version' => $case['version'], 'reason' => 'Not allowed here',
        ])->assertForbidden();
    }
    expect(fn () => $trial->remove($owner))->toThrow(AuthorizationException::class)
        ->and($trial->fresh()->status)->toBe('published');
});

it('removes a trial with a reason, tells the club staff, and Undo brings it back as it was', function () {
    [$club, $owner] = vtmClub();
    $trial = vtmTrial($club);
    $player = vtmPlayer();
    vtmSend($this, $player, $trial);
    $reporter = vtmPlayer();
    vtmReport($this, $reporter, $trial)->assertSessionHasNoErrors();
    $admin = User::factory()->admin()->create(['name' => 'Team Admin']);

    vtmDecide($this, $admin, $trial, 'remove', 'Fake club collecting videos')->assertSessionHasNoErrors();
    expect($trial->fresh()->status)->toBe('removed')
        ->and(Report::sole()->status)->toBe('resolved')
        ->and(vtmBell($owner, 'admin_virtual_trial_removed'))->toMatchArray([
            'trial_id' => $trial->id, 'params' => ['title' => 'U19 virtual trial', 'reason' => 'Fake club collecting videos'],
        ])
        ->and(AuditLog::where('action', 'virtual_trial.removed')->where('actor_id', $admin->id)->exists())->toBeTrue()
        ->and(AuditLog::where('action', 'report_case.removed')->sole()->meta)->toMatchArray(['from' => 'published'])
        ->and(AdminDecision::where('subject_type', $trial->getMorphClass())->sole())->toMatchArray([
            'decision' => AdminDecision::REMOVED, 'club_id' => $club->id, 'reason' => 'Fake club collecting videos',
        ]);
    // The bell opens the trial on Virtual trials; the player who sent it keeps their sent trial, with the note.
    $item = collect($this->actingAs($owner)->getJson(route('notifications.index'))->assertOk()->json('items'))
        ->firstWhere('key', 'notifications.admin_virtual_trial_removed');
    expect($item['href'])->toBe(route('virtual_trials', ['trial' => $trial->id]));
    expect(collect(vtmProps($this, $player)['trials'])->firstWhere('id', $trial->id)['status'])->toBe('removed')
        ->and(VirtualTrial::publiclyVisible()->whereKey($trial->id)->exists())->toBeFalse();
    // Removed: the case left the queue; the club can't close it.
    expect(vtmCase($this, $admin, $trial->id))->toBeNull();
    expect(fn () => $trial->fresh()->close())->toThrow(TrialActionRefused::class);

    // Undo: published again, the report open again, the staff told.
    $decided = collect(vtmProps($this, $admin, 'admin.reports')['decided'])->firstWhere('kind', 'virtual_trial');
    expect($decided)->toMatchArray(['decision' => AdminDecision::REMOVED, 'undo' => true, 'label' => ['club' => 'Lakeside FC', 'title' => 'U19 virtual trial']]);
    $this->actingAs($admin)->from(route('admin.reports'))->post(route('admin.reports.undo', ['decision' => $decided['id']]))->assertSessionHasNoErrors();
    expect($trial->fresh()->status)->toBe('published')
        ->and(Report::sole()->status)->toBe('open')
        ->and(vtmBell($owner, 'admin_virtual_trial_undone'))->toMatchArray(['trial_id' => $trial->id, 'params' => ['title' => 'U19 virtual trial']])
        ->and(vtmCase($this, $admin, $trial->id))->not->toBeNull();
});

it('puts a money-hidden trial back through the rules, and Undo hides it again with its messages held', function () {
    [$club, $owner] = vtmClub();
    $trial = vtmTrial($club);
    vtmReport($this, vtmPlayer(), $trial, ['type' => 'asks_for_money'])->assertSessionHasNoErrors();
    expect($trial->fresh()->status)->toBe('hidden');
    $admin = User::factory()->admin()->create();

    // Hidden: put back or remove only (never left hidden with nobody to decide).
    expect(vtmCase($this, $admin, $trial->id)['actions'])->toBe(['in_progress', 'put_back', 'remove']);

    // The rules again: a passed deadline refuses it.
    $trial->forceFill(['deadline' => now()->subDay()->toDateString()])->saveQuietly();
    vtmDecide($this, $admin, $trial, 'put_back')->assertSessionHasErrors(['decision' => 'admin.reports.errors.date_passed']);
    expect($trial->fresh()->status)->toBe('hidden');
    $trial->forceFill(['deadline' => now()->addDays(5)->toDateString()])->saveQuietly();

    vtmDecide($this, $admin, $trial, 'put_back', 'The fee was a misunderstanding')->assertSessionHasNoErrors();
    expect($trial->fresh()->status)->toBe('published')
        ->and($trial->fresh()->isHeldForMoneyReport())->toBeFalse()
        ->and(Report::sole()->status)->toBe('dismissed')
        ->and(vtmBell($owner, 'admin_virtual_trial_put_back')['params'])->toBe(['title' => 'U19 virtual trial', 'reason' => 'The fee was a misunderstanding']);

    $decided = collect(vtmProps($this, $admin, 'admin.reports')['decided'])->firstWhere('kind', 'virtual_trial');
    $this->actingAs($admin)->from(route('admin.reports'))->post(route('admin.reports.undo', ['decision' => $decided['id']]))->assertSessionHasNoErrors();
    expect($trial->fresh()->status)->toBe('hidden')
        ->and($trial->fresh()->isHeldForMoneyReport())->toBeTrue()
        ->and(vtmBell($owner, 'admin_virtual_trial_hidden_again')['params'])->toBe(['title' => 'U19 virtual trial'])
        ->and(Report::sole()->status)->toBe('open');
    // A second Undo of the same decision: refused.
    $this->actingAs($admin)->from(route('admin.reports'))->post(route('admin.reports.undo', ['decision' => $decided['id']]))
        ->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
});

it('closes a case on a trial as handled or dismissed without touching it, and refuses a stale version', function () {
    [$club, $owner] = vtmClub();
    $trial = vtmTrial($club);
    vtmReport($this, vtmPlayer(), $trial)->assertSessionHasNoErrors();
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->from(route('admin.reports'))->post(route('admin.reports.decide', ['kind' => 'virtual_trial', 'id' => $trial->id]), [
        'decision' => 'dismissed', 'version' => 'stale', 'reason' => 'Nothing wrong',
    ])->assertSessionHasErrors(['decision' => 'admin.errors.changed']);
    vtmDecide($this, $admin, $trial, 'dismissed', 'Nothing wrong found')->assertSessionHasNoErrors();
    expect($trial->fresh()->status)->toBe('published')->and(Report::sole()->status)->toBe('dismissed')
        ->and($owner->notifications()->count())->toBe(0);
});

it('seeds Kofi\'s sent trial once, so guardian@ sees it, and keeps what changed later', function () {
    $this->seed(DemoSeeder::class);
    $guardian = User::where('email', 'guardian@example.com')->first();
    $ward = User::where('email', 'ward@example.com')->first();
    $submission = VirtualTrialSubmission::where('user_id', $ward->id)->sole();
    expect($submission->status)->toBe('shortlisted')
        ->and(AuditLog::where('action', DemoSeeder::WARD_VIRTUAL_TRIAL_SEEDED_ACTION)->count())->toBe(1)
        ->and($guardian->notifications()->where('type', 'notifications.trial_shortlisted')->count())->toBe(1);
    $wards = vtmProps($this, $guardian)['wardTrials'];
    expect($wards)->toHaveCount(1)->and($wards[0]['ward']['name'])->toBe('Kofi Mensah')
        ->and($wards[0]['trials'][0])->toMatchArray(['club' => 'Académie Horizon', 'submission' => [...$wards[0]['trials'][0]['submission'], 'status' => 'shortlisted']]);

    $submission->delete();
    $this->seed(DemoSeeder::class);
    expect(VirtualTrialSubmission::where('user_id', $ward->id)->count())->toBe(0);
});

it('has the new texts in all 8 languages', function () {
    $keys = [
        'virtual_trials.report.title', 'virtual_trials.report.thanks', 'virtual_trials.report.not_available',
        'virtual_trials.ward.title', 'virtual_trials.ward.note', 'virtual_trials.moderation.hidden', 'virtual_trials.moderation.removed',
        'virtual_trials.moderation.hidden_tag', 'virtual_trials.moderation.removed_tag', 'virtual_trials.errors.not_published',
        'admin.reports.kind.virtual_trial', 'admin.reports.filter.virtual_trials', 'admin.reports.does.put_back_virtual_trial',
        'admin.reports.does.remove_virtual_trial', 'admin.reports.open_virtual_trial', 'admin.reports.drills', 'admin.reports.trial_sent.other',
        'notifications.admin_virtual_trial_put_back', 'notifications.admin_virtual_trial_removed',
        'notifications.admin_virtual_trial_hidden_again', 'notifications.admin_virtual_trial_undone', 'protect.mine.virtual_trial',
    ];
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $texts = json_decode(file_get_contents(base_path("../packages/shared/src/i18n/locales/$lang.json")), true);
        foreach ($keys as $key) {
            expect($texts[$key] ?? '')->not->toBe('', "$lang: $key");
        }
        expect($texts['messages.errors.under_review'])->not->toBe('');
    }
});
