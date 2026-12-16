<?php

use App\Exceptions\TrialActionRefused;
use App\Models\Club;
use App\Models\Guardian;
use App\Models\Media;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Models\VirtualTrial;
use App\Models\VirtualTrialSubmission;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Storage::fake('local');
    config(['video.driver' => 'local', 'video.local.disk' => 'local', 'video.local.max_mb' => 100, 'video.max_per_user' => 20]);
});

function vtClub(bool $verified = true): array
{
    $club = ($verified ? Club::factory()->verified() : Club::factory())->create(['country' => 'BE']);
    $staff = User::factory()->club()->create();
    $club->members()->attach($staff->id, ['member_role' => 'owner']);

    return [$club, $staff];
}

function vtTrial(?Club $club = null, array $over = []): VirtualTrial
{
    $club ??= vtClub()[0];

    return VirtualTrial::create(array_merge([
        'club_id' => $club->id, 'title' => 'Strikers aged 18 to 23', 'position' => 'striker', 'country' => 'BE',
        'age_min' => 18, 'age_max' => 23, 'drills' => ['sprint', 'shots'], 'deadline' => now()->addDays(10)->toDateString(),
        'free_trial_declared' => true,
    ], $over));
}

function vtPlayer(int $age = 21): User
{
    return PlayerProfile::factory()->aged($age)->create(['position' => 'striker'])->user->fresh();
}

function vtVideo(User $user): Media
{
    return Media::factory()->verifiedClubsOnly()->create(['user_id' => $user->id]);
}

function vtProps($test, ?User $user, array $query = []): array
{
    $out = null;
    ($user ? $test->actingAs($user) : $test)->get(route('virtual_trials', $query))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $p->component('virtual-trials/index');
            $out = $p->toArray()['props'];
        });

    return $out;
}

/** Player answers every drill with own videos and sends. */
function vtSend($test, User $player, VirtualTrial $trial): void
{
    foreach ($trial->drills as $drill) {
        $test->actingAs($player)->post(route('virtual_trials.attach', [$trial, $drill]), ['media_id' => vtVideo($player)->id])->assertSessionHasNoErrors();
    }
    $test->actingAs($player)->post(route('virtual_trials.send', $trial))->assertSessionHasNoErrors();
}

it('renders the page per role instead of coming soon', function (?string $role, string $mode) {
    $trial = vtTrial();
    $user = match ($role) {
        null => null,
        'player' => vtPlayer(),
        default => User::factory()->role($role)->create(),
    };
    $props = vtProps($this, $user);
    expect($props['mode'])->toBe($mode)
        ->and(collect($props['trials'])->pluck('id')->all())->toContain($trial->id);
})->with([
    [null, 'guest'],
    ['player', 'player'],
    ['coach', 'other'],
    ['agent', 'other'],
    ['admin', 'other'],
]);

it('only lists trials of verified clubs, open, free and before the deadline', function () {
    $open = vtTrial();
    [$pending] = vtClub(false);
    $unverified = new VirtualTrial(['club_id' => $pending->id, 'title' => 'x', 'country' => 'BE', 'drills' => ['sprint', 'shots'], 'deadline' => now()->addDay()->toDateString(), 'free_trial_declared' => true]);
    expect(fn () => $unverified->save())->toThrow(TrialActionRefused::class);
    expect(fn () => vtTrial(null, ['free_trial_declared' => false]))->toThrow(TrialActionRefused::class);
    expect(fn () => vtTrial(null, ['deadline' => now()->subDay()->toDateString()]))->toThrow(TrialActionRefused::class);

    $closed = vtTrial();
    $closed->close();
    // Club loses its verification after publishing: hidden at once.
    $lost = vtTrial();
    $lost->club->forceFill(['verification_status' => 'pending'])->save();

    $ids = collect(vtProps($this, null)['trials'])->pluck('id')->all();
    expect($ids)->toBe([$open->id])
        ->and(VirtualTrial::publiclyVisible()->pluck('id')->all())->toBe([$open->id]);
});

it('refuses wrong drills, too few or repeated drills and coach positions', function () {
    expect(fn () => vtTrial(null, ['drills' => ['sprint']]))->toThrow(Illuminate\Validation\ValidationException::class);
    expect(fn () => vtTrial(null, ['drills' => ['sprint', 'sprint']]))->toThrow(Illuminate\Validation\ValidationException::class);
    expect(fn () => vtTrial(null, ['drills' => ['sprint', 'moonwalk']]))->toThrow(Illuminate\Validation\ValidationException::class);
    expect(fn () => vtTrial(null, ['position' => 'assistant_coach']))->toThrow(Illuminate\Validation\ValidationException::class);
});

it('lets a player answer each drill with own videos and send the trial to the club', function () {
    [$club, $staff] = vtClub();
    $trial = vtTrial($club);
    $player = vtPlayer();

    // Not complete yet: cannot send.
    $this->actingAs($player)->post(route('virtual_trials.attach', [$trial, 'sprint']), ['media_id' => vtVideo($player)->id])->assertSessionHasNoErrors();
    $this->actingAs($player)->post(route('virtual_trials.send', $trial))->assertSessionHasErrors(['trial' => 'virtual_trials.errors.videos_missing']);

    $props = vtProps($this, $player);
    $row = collect($props['trials'])->firstWhere('id', $trial->id);
    expect($row['submission']['status'])->toBe('draft')
        ->and(array_keys(array_filter($row['submission']['videos'])))->toBe(['sprint']);

    // Draft is invisible to the club.
    expect(vtProps($this, $staff, ['trial' => $trial->id])['review']['submissions'])->toBe([]);

    $this->actingAs($player)->post(route('virtual_trials.attach', [$trial, 'shots']), ['media_id' => vtVideo($player)->id])->assertSessionHasNoErrors();
    $this->actingAs($player)->post(route('virtual_trials.send', $trial))->assertSessionHasNoErrors();

    $submission = VirtualTrialSubmission::firstWhere('user_id', $player->id);
    expect($submission->status)->toBe('sent')->and($submission->sent_at)->not->toBeNull();
    // Club bell, linked to the trial page.
    expect($staff->notifications()->first()->data['key'])->toBe('notifications.trial_received');
    $this->actingAs($staff)->getJson(route('notifications.index'))->assertJsonPath('items.0.href', route('virtual_trials', ['trial' => $trial->id]));

    // After sending: no more changes.
    $this->actingAs($player)->delete(route('virtual_trials.detach', [$trial, 'sprint']))->assertSessionHasErrors(['trial' => 'virtual_trials.errors.already_sent']);
    $this->actingAs($player)->post(route('virtual_trials.attach', [$trial, 'sprint']), ['media_id' => vtVideo($player)->id])->assertSessionHasErrors(['trial' => 'virtual_trials.errors.already_sent']);
    $this->actingAs($player)->post(route('virtual_trials.send', $trial))->assertSessionHasErrors(['trial' => 'virtual_trials.errors.already_sent']);

    // Home counter and next step.
    $this->actingAs($player)->get(route('home'))->assertInertia(fn (Assert $p) => $p
        ->where('counters', fn ($c) => collect($c)->firstWhere('key', 'home.counters.virtual_trials_sent')['value'] === 1)
        ->where('nextSteps', fn ($s) => ! collect($s)->contains('key', 'home.steps.first_trial')));
});

it('shows the first-trial step on Home and counts 0 before anything is sent', function () {
    vtTrial();
    $player = vtPlayer();
    $this->actingAs($player)->get(route('home'))->assertInertia(fn (Assert $p) => $p
        ->where('counters', fn ($c) => collect($c)->firstWhere('key', 'home.counters.virtual_trials_sent')['value'] === 0)
        ->where('nextSteps', fn ($s) => collect($s)->contains(fn ($x) => $x['key'] === 'home.steps.first_trial' && $x['page'] === 'virtual_trials')));
});

it('uploads a new video for a drill into Video studio, never public', function () {
    $trial = vtTrial();
    $player = vtPlayer();
    $path = tempnam(sys_get_temp_dir(), 'vt');
    file_put_contents($path, "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom".str_repeat("\x00", 4096));
    $file = new UploadedFile($path, 'sprint.mp4', null, null, true);

    $this->actingAs($player)->post(route('virtual_trials.attach', [$trial, 'sprint']), [
        'video' => $file, 'title' => '30 m sprint', 'category' => 'skills', 'visibility' => 'verified_clubs', 'seconds' => 12,
    ])->assertSessionHasNoErrors();

    $media = Media::where('user_id', $player->id)->sole();
    expect($media->visibility)->toBe('verified_clubs')->and($media->title)->toBe('30 m sprint');
    expect(VirtualTrialSubmission::firstWhere('user_id', $player->id)->doneDrills())->toBe(['sprint']);
});

it('refuses other players\' videos, unknown drills and non-players', function () {
    $trial = vtTrial();
    $player = vtPlayer();
    $other = vtPlayer();

    $this->actingAs($player)->post(route('virtual_trials.attach', [$trial, 'sprint']), ['media_id' => vtVideo($other)->id])
        ->assertSessionHasErrors(['trial' => 'virtual_trials.errors.media_not_owned']);
    $this->actingAs($player)->post(route('virtual_trials.attach', [$trial, 'juggling']), ['media_id' => vtVideo($player)->id])
        ->assertSessionHasErrors(['trial' => 'virtual_trials.errors.not_a_drill']);
    $this->actingAs(User::factory()->coach()->create())->post(route('virtual_trials.attach', [$trial, 'sprint']), ['media_id' => 1])->assertForbidden();
    expect(VirtualTrialSubmission::count())->toBe(0);
});

it('sends guests to sign in', function () {
    $trial = vtTrial();
    $this->post(route('virtual_trials.send', $trial))->assertRedirect(route('login'));
    $this->post(route('virtual_trials.store'))->assertRedirect(route('login'));
});

it('applies the under-18 and date of birth rules like applications', function () {
    $trial = vtTrial(null, ['age_min' => 16, 'age_max' => 19]);
    $minor = PlayerProfile::factory()->minor(16)->create()->user->fresh();
    $this->actingAs($minor)->post(route('virtual_trials.attach', [$trial, 'sprint']), ['media_id' => vtVideo($minor)->id])
        ->assertSessionHasErrors(['trial' => 'virtual_trials.errors.guardian_required']);
    expect(collect(vtProps($this, $minor)['trials'])->firstWhere('id', $trial->id)['block'])->toBe('guardian_required');

    $noDob = PlayerProfile::factory()->create(['date_of_birth' => null])->user->fresh();
    $this->actingAs($noDob)->post(route('virtual_trials.attach', [$trial, 'sprint']), ['media_id' => vtVideo($noDob)->id])
        ->assertSessionHasErrors(['trial' => 'virtual_trials.errors.date_of_birth_required']);

    // Model rule, not only the controller.
    expect(fn () => VirtualTrialSubmission::create(['virtual_trial_id' => $trial->id, 'user_id' => $minor->id]))->toThrow(TrialActionRefused::class);

    // With a consented guardian the minor can send; the guardian gets the club's decision too.
    $guardian = User::factory()->create(['role' => 'player']);
    Guardian::factory()->create(['guardian_user_id' => $guardian->id, 'minor_user_id' => $minor->id]);
    vtSend($this, $minor, $trial);
    $submission = VirtualTrialSubmission::firstWhere('user_id', $minor->id);
    expect($submission->status)->toBe('sent');
    // The minor's videos stay out of public lists.
    expect(Media::publiclyVisible()->where('user_id', $minor->id)->count())->toBe(0);

    $staff = $trial->club->members()->first();
    $this->actingAs($staff)->patch(route('virtual_trials.review', $submission), ['status' => 'shortlisted'])->assertSessionHasNoErrors();
    expect($minor->notifications()->first()->data['key'])->toBe('notifications.trial_shortlisted')
        ->and($guardian->notifications()->first()->data['key'])->toBe('notifications.trial_shortlisted');
});

it('lets the club post, review and close its own trials only', function () {
    [$club, $staff] = vtClub();
    $this->actingAs($staff)->post(route('virtual_trials.store'), [
        'club_id' => $club->id, 'title' => 'U19 virtual trial', 'position' => null, 'country' => 'BE', 'age_min' => 16, 'age_max' => 19,
        'deadline' => now()->addDays(20)->toDateString(), 'drills' => ['sprint', 'slalom', 'wall_passes'], 'free_trial_declared' => true,
    ])->assertSessionHasNoErrors();
    $trial = VirtualTrial::sole();
    expect($trial->status)->toBe('published')->and($trial->drills)->toBe(['sprint', 'slalom', 'wall_passes'])->and($trial->created_by)->toBe($staff->id);

    // Must declare free, 2-6 drills, own club.
    $base = ['club_id' => $club->id, 'title' => 'T', 'country' => 'BE', 'deadline' => now()->addDays(5)->toDateString(), 'drills' => ['sprint', 'shots']];
    $this->actingAs($staff)->post(route('virtual_trials.store'), $base)->assertSessionHasErrors(['free_trial_declared' => 'virtual_trials.errors.free_trial']);
    $this->actingAs($staff)->post(route('virtual_trials.store'), [...$base, 'free_trial_declared' => true, 'drills' => ['sprint']])->assertSessionHasErrors(['drills' => 'virtual_trials.errors.drills_count']);
    [$otherClub] = vtClub();
    $this->actingAs($staff)->post(route('virtual_trials.store'), [...$base, 'free_trial_declared' => true, 'club_id' => $otherClub->id])->assertSessionHasErrors('club_id');

    $player = vtPlayer(18); // inside the trial's 16-19 range
    vtSend($this, $player, $trial);
    $props = vtProps($this, $staff, ['trial' => $trial->id]);
    expect($props['mode'])->toBe('club')
        ->and($props['review']['allowed'])->toBeTrue()
        ->and($props['review']['submissions'])->toHaveCount(1)
        ->and($props['review']['submissions'][0]['videos'])->toHaveCount(3);

    $submission = VirtualTrialSubmission::sole();
    // Another club cannot review or close.
    [, $otherStaff] = vtClub();
    $this->actingAs($otherStaff)->patch(route('virtual_trials.review', $submission), ['status' => 'declined'])->assertForbidden();
    $this->actingAs($otherStaff)->post(route('virtual_trials.close', $trial))->assertForbidden();
    // Players cannot review.
    $this->actingAs($player)->patch(route('virtual_trials.review', $submission), ['status' => 'shortlisted'])->assertForbidden();

    $this->actingAs($staff)->patch(route('virtual_trials.review', $submission), ['status' => 'declined'])->assertSessionHasNoErrors();
    expect($submission->fresh()->status)->toBe('declined')
        ->and($player->notifications()->first()->data['key'])->toBe('notifications.trial_declined');
    $this->actingAs($staff)->patch(route('virtual_trials.review', $submission), ['status' => 'draft'])->assertSessionHasErrors('status');

    $this->actingAs($staff)->post(route('virtual_trials.close', $trial))->assertRedirect();
    expect($trial->fresh()->status)->toBe('closed');
    // The player still sees the trial they sent, with its status.
    $row = collect(vtProps($this, $player)['trials'])->firstWhere('id', $trial->id);
    expect($row['open'])->toBeFalse()->and($row['submission']['status'])->toBe('declined');
});

it('keeps an unverified club from posting and reviewing', function () {
    [$club, $staff] = vtClub(false);
    $this->actingAs($staff)->post(route('virtual_trials.store'), [
        'club_id' => $club->id, 'title' => 'T', 'country' => 'BE', 'deadline' => now()->addDays(5)->toDateString(),
        'drills' => ['sprint', 'shots'], 'free_trial_declared' => true,
    ])->assertSessionHasErrors(['club_id' => 'virtual_trials.errors.club_not_verified']);
    expect(VirtualTrial::count())->toBe(0);

    // A trial whose club lost its verification: no review, no videos.
    [$club2, $staff2] = vtClub();
    $trial = vtTrial($club2);
    $player = vtPlayer();
    vtSend($this, $player, $trial);
    $club2->forceFill(['verification_status' => 'pending'])->save();
    $props = vtProps($this, $staff2, ['trial' => $trial->id]);
    expect($props['review']['allowed'])->toBeFalse()->and($props['review']['submissions'])->toBe([]);
    $this->actingAs($staff2)->patch(route('virtual_trials.review', VirtualTrialSubmission::sole()), ['status' => 'seen'])->assertForbidden();
});

it('keeps the drill row when the video is deleted and exports submissions with the account data', function () {
    $trial = vtTrial();
    $player = vtPlayer();
    vtSend($this, $player, $trial);
    Media::where('user_id', $player->id)->first()->delete();
    $staff = $trial->club->members()->first();
    $videos = vtProps($this, $staff, ['trial' => $trial->id])['review']['submissions'][0]['videos'];
    expect(collect($videos)->where('missing', true))->toHaveCount(1);

    $this->actingAs($player)->get(route('account.export'))->assertOk()->assertJsonCount(1, 'virtualTrialSubmissions');
});

it('has every virtual trials text in all 8 languages', function () {
    $dir = base_path('../packages/shared/src/i18n/locales');
    $keys = ['virtual_trials.subtitle', 'notifications.trial_received', 'notifications.trial_shortlisted', 'notifications.trial_declined'];
    foreach (App\Services\Codes::list('drills') as $d) {
        array_push($keys, "drills.$d.name", "drills.$d.hint");
    }
    foreach (['suspended', 'wrong_role', 'trial_closed', 'date_of_birth_required', 'guardian_required', 'already_sent', 'not_a_drill', 'media_not_owned',
        'videos_missing', 'club_not_verified', 'free_trial_not_declared', 'deadline_missing', 'deadline_passed'] as $reason) {
        $keys[] = "virtual_trials.errors.$reason";
    }
    foreach (['sent', 'seen', 'shortlisted', 'declined'] as $s) {
        array_push($keys, "virtual_trials.status.$s", "virtual_trials.status_note.$s");
    }
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $messages = json_decode(file_get_contents("$dir/$lang.json"), true);
        expect(array_values(array_filter($keys, fn ($k) => ! isset($messages[$k]))))->toBe([], "$lang is missing keys");
    }
});

it('sends one bell per club decision, not for each change of the select (B41)', function () {
    $trial = vtTrial(null, ['age_min' => 16, 'age_max' => 19]);
    $minor = vtPlayer(16);
    $guardian = User::factory()->create(['role' => 'player']);
    Guardian::factory()->create(['guardian_user_id' => $guardian->id, 'minor_user_id' => $minor->id]);
    vtSend($this, $minor, $trial);
    $submission = VirtualTrialSubmission::firstWhere('user_id', $minor->id);
    $staff = $trial->club->members()->first();
    $review = fn (string $status) => $this->actingAs($staff)->patch(route('virtual_trials.review', $submission), ['status' => $status])->assertSessionHasNoErrors();
    $keys = fn (User $u) => $u->notifications()->get()->pluck('data.key')->sort()->values()->all();

    // "Seen" sends nothing.
    $review('seen');
    expect($keys($minor))->toBe([])->and($keys($guardian))->toBe([]);

    // First decision: one bell each.
    $review('shortlisted');
    expect($keys($minor))->toBe(['notifications.trial_shortlisted'])->and($keys($guardian))->toBe(['notifications.trial_shortlisted']);

    // The same decision again (through "seen"): nothing new.
    $review('seen');
    $review('shortlisted');
    expect($minor->notifications()->count())->toBe(1)->and($guardian->notifications()->count())->toBe(1);

    // A change while the old bell is unread (mis-click): the old bell is replaced by the update.
    $review('declined');
    expect($keys($minor))->toBe(['notifications.trial_declined'])->and($keys($guardian))->toBe(['notifications.trial_declined']);

    // Once read, a change back adds one update and keeps the read bell.
    $minor->unreadNotifications->markAsRead();
    $guardian->unreadNotifications->markAsRead();
    $review('shortlisted');
    expect($keys($minor))->toBe(['notifications.trial_declined', 'notifications.trial_shortlisted'])
        ->and($keys($guardian))->toBe(['notifications.trial_declined', 'notifications.trial_shortlisted'])
        ->and($minor->unreadNotifications()->count())->toBe(1);
    $review('shortlisted'); // unchanged status: ignored
    expect($minor->notifications()->count())->toBe(2);
});
