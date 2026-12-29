<?php

use App\Models\AuditLog;
use App\Models\Club;
use App\Models\PlayerProfile;
use App\Models\Scholarship;
use App\Models\ScholarshipApplication;
use App\Models\User;
use App\Notifications\ScholarshipDeadlineNotice;
use App\Services\ScholarshipReminders;
use Database\Seeders\DemoSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Artisan;
use Inertia\Testing\AssertableInertia as Assert;

// Scholarships follow-ups, last part (decisions.md 2026-12-29): the deadline bell reminder (scholarships:remind), the
// women's football mark (clubs on their own rows, the Contactfoot team on its own rows; Women's football page, filter and
// tag on /scholarships) and the club form's texts through the same checker as the server.

/** @return array{0: Club, 1: User} a verified club and its member */
function sfuClub(): array
{
    $club = Club::factory()->verified()->create();
    $member = User::factory()->role('club')->create();
    $club->members()->attach($member->id, ['member_role' => 'owner']);

    return [$club, $member];
}

function sfuFields(array $overrides = []): array
{
    return $overrides + [
        'institution' => 'Maple Crest University', 'level' => 'u_sports', 'funding' => 'full',
        'deadline' => today()->addMonths(3)->toDateString(), 'age_min' => 18, 'age_max' => 22,
        'description' => 'One full scholarship (tuition, housing and meals) for a goalkeeper.',
        'how_to_apply' => "Apply on the university's official website and name our club.",
    ];
}

function sfuPost(User $member, Club $club, array $overrides = []): Scholarship
{
    return Scholarship::post($member, sfuFields($overrides) + ['club_id' => $club->id, 'free_declared' => true]);
}

function sfuTeamRow(array $overrides = []): Scholarship
{
    return Scholarship::create($overrides + ['institution' => 'Lakeside State University', 'country' => 'US', 'level' => 'ncaa_d1',
        'funding' => 'partial', 'deadline' => today()->addMonths(2)->toDateString()]);
}

function sfuPlayer(): User
{
    return PlayerProfile::factory()->aged(20)->create(['position' => 'striker'])->user->fresh();
}

function sfuTrack(User $player, Scholarship $s): ScholarshipApplication
{
    test()->actingAs($player)->post(route('scholarships.track', $s))->assertSessionHasNoErrors();

    return ScholarshipApplication::where('user_id', $player->id)->where('scholarship_id', $s->id)->sole();
}

function sfuBells(User $u): int
{
    return $u->notifications()->where('type', ScholarshipDeadlineNotice::TYPE)->count();
}

it('sends one bell a week before the deadline to members who track a listed scholarship still to prepare, however often it runs', function () {
    [$club, $member] = sfuClub();
    $soon = sfuPost($member, $club, ['deadline' => today()->addDays(Scholarship::BELL_DAYS)->toDateString()]);
    $later = sfuPost($member, $club, ['institution' => 'Silver Pine College', 'deadline' => today()->addDays(Scholarship::BELL_DAYS + 1)->toDateString()]);
    $closed = sfuPost($member, $club, ['institution' => 'Closed College', 'deadline' => today()->addDays(3)->toDateString()]);
    $hidden = sfuPost($member, $club, ['institution' => 'Hidden College', 'deadline' => today()->addDays(3)->toDateString()]);
    $removed = sfuTeamRow(['institution' => 'Removed University', 'deadline' => today()->addDays(2)->toDateString()]);

    [$a, $b, $sent, $laterPlayer, $closedPlayer, $hiddenPlayer, $removedPlayer] = array_map(fn () => sfuPlayer(), range(1, 7));
    sfuTrack($a, $soon);
    sfuTrack($b, $soon);
    sfuTrack($sent, $soon)->update(['status' => 'sent']);
    sfuTrack($laterPlayer, $later);
    sfuTrack($closedPlayer, $closed);
    sfuTrack($hiddenPlayer, $hidden);
    sfuTrack($removedPlayer, $removed);
    // A line added by hand (no scholarship behind it) gets no bell.
    $a->scholarshipApplications()->create(['institution' => 'Own University', 'deadline' => today()->addDays(2)->toDateString()]);
    $closed->closeByClub($member);
    $admin = User::factory()->admin()->create();
    $hidden->hide($admin, 'check');
    $removed->remove($admin, 'fake');

    $this->artisan('scholarships:remind')->expectsOutput('Scholarship reminders sent: 2')->assertSuccessful();
    $this->artisan('scholarships:remind')->expectsOutput('Scholarship reminders sent: 0')->assertSuccessful();
    expect(ScholarshipReminders::send())->toBe(0)
        ->and(sfuBells($a))->toBe(1)->and(sfuBells($b))->toBe(1)->and(sfuBells($sent))->toBe(0)
        ->and(sfuBells($laterPlayer))->toBe(0)->and(sfuBells($closedPlayer))->toBe(0)
        ->and(sfuBells($hiddenPlayer))->toBe(0)->and(sfuBells($removedPlayer))->toBe(0)
        ->and(sfuBells($member))->toBe(0);

    $bell = $a->notifications()->where('type', ScholarshipDeadlineNotice::TYPE)->sole();
    expect($bell->data)->toMatchArray(['key' => 'notifications.scholarship_deadline', 'tracked_scholarship_id' => $soon->id])
        ->and($bell->data['params'])->toBe(['institution' => 'Maple Crest University', 'date' => $soon->deadline->toDateString()]);
    // The bell links to the member's own "My applications" (base-aware route).
    $this->actingAs($a)->getJson(route('notifications.index'))->assertOk()
        ->assertJsonPath('items.0.key', 'notifications.scholarship_deadline')
        ->assertJsonPath('items.0.href', route('scholarships').'#my-applications');

    // Removing the line and tracking it again: still one bell for this member, scholarship and deadline.
    $this->actingAs($a)->delete(route('scholarships.destroy', ScholarshipApplication::where('user_id', $a->id)->where('scholarship_id', $soon->id)->sole()));
    sfuTrack($a, $soon);
    expect(ScholarshipReminders::send())->toBe(0)->and(sfuBells($a))->toBe(1);

    // A member tracking late (deadline already within the week) gets theirs at the next run.
    $late = sfuPlayer();
    sfuTrack($late, $soon);
    expect(ScholarshipReminders::send())->toBe(1)->and(sfuBells($late))->toBe(1);

    // The later one: reminded once its week comes (fixed clock).
    $this->travel(1)->days();
    expect(ScholarshipReminders::send())->toBe(1)->and(sfuBells($laterPlayer))->toBe(1);

    // The club moves the deadline: one bell for the new date once its week comes, then none again.
    $later->editByClub($member, sfuFields(['institution' => 'Silver Pine College', 'deadline' => today()->addDays(20)->toDateString()]));
    expect(ScholarshipReminders::send())->toBe(0);
    $this->travel(13)->days();
    expect(ScholarshipReminders::send())->toBe(1)->and(ScholarshipReminders::send())->toBe(0)->and(sfuBells($laterPlayer))->toBe(2);

    // Past the deadline: nothing more.
    $this->travel(30)->days();
    expect(ScholarshipReminders::send())->toBe(0);
});

it('sends no bell when the club is no longer verified, and the reminder runs every hour through the scheduler', function () {
    [$club, $member] = sfuClub();
    $s = sfuPost($member, $club, ['deadline' => today()->addDays(2)->toDateString()]);
    $player = sfuPlayer();
    sfuTrack($player, $s);
    $club->forceFill(['verification_status' => 'pending'])->save();
    expect(ScholarshipReminders::send())->toBe(0)->and(sfuBells($player))->toBe(0);

    $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains($e->command ?? '', 'scholarships:remind'));
    expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('0 * * * *')
        ->and(array_keys(Artisan::all()))->toContain('scholarships:remind');

    // Erasing the member's account takes their bells with it.
    $club->forceFill(['verification_status' => 'verified'])->save();
    expect(ScholarshipReminders::send())->toBe(1);
    $player->delete();
    expect(DatabaseNotification::where('type', ScholarshipDeadlineNotice::TYPE)->count())->toBe(0);
});

it('lets a club mark its own scholarship as women\'s football when posting and editing', function () {
    [$club, $member] = sfuClub();
    $this->actingAs($member)->post(route('scholarships.posted.store'), sfuFields(['is_womens' => true]) + ['club_id' => $club->id, 'free_declared' => true])
        ->assertSessionHasNoErrors();
    $s = Scholarship::sole();
    expect($s->is_womens)->toBeTrue();

    $this->actingAs($member)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p
        ->where('club.posted.0.is_womens', true)
        ->where('scholarships.0.is_womens', true)
        ->where('scholarships.0.can_mark', false));

    // Editing without the box takes the mark off (audit_log names the field); a wrong value is refused.
    $this->actingAs($member)->put(route('scholarships.posted.update', $s), sfuFields(['is_womens' => false]))->assertSessionHasNoErrors();
    expect($s->fresh()->is_womens)->toBeFalse()
        ->and(AuditLog::where('action', 'scholarship.edited')->latest('id')->first()->meta['fields'])->toBe(['is_womens']);
    $this->actingAs($member)->put(route('scholarships.posted.update', $s), sfuFields(['is_womens' => 'maybe']))
        ->assertSessionHasErrors(['is_womens' => 'scholarships.errors.invalid']);

    // "Copy my data" of the club's staff includes the mark.
    $this->actingAs($member)->get(route('account.export'))->assertOk()->assertJsonPath('club_scholarships.0.is_womens', false);
});

it('lets only an active admin mark the scholarships Contactfoot lists, never a club\'s', function () {
    [$club, $member] = sfuClub();
    $clubRow = sfuPost($member, $club);
    $team = sfuTeamRow();
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p
        ->where('scholarships', fn ($rows) => collect($rows)->firstWhere('id', $team->id)['can_mark'] === true
            && collect($rows)->firstWhere('id', $clubRow->id)['can_mark'] === false));

    $this->actingAs($admin)->post(route('scholarships.womens', $team), ['is_womens' => true])->assertSessionHasNoErrors();
    expect($team->fresh()->is_womens)->toBeTrue();
    $audit = AuditLog::where('action', 'scholarship.womens_marked')->sole();
    expect($audit->actor_id)->toBe($admin->id)->and($audit->target_id)->toBe($team->id)->and($audit->meta)->toBe(['is_womens' => true]);
    // The same mark again writes nothing.
    $this->actingAs($admin)->post(route('scholarships.womens', $team), ['is_womens' => true])->assertSessionHasNoErrors();
    expect(AuditLog::where('action', 'scholarship.womens_marked')->count())->toBe(1);

    // A club's row: 404 (its club marks it); players, club staff, guests and a suspended admin can't.
    $this->actingAs($admin)->post(route('scholarships.womens', $clubRow), ['is_womens' => true])->assertNotFound();
    $this->actingAs(sfuPlayer())->post(route('scholarships.womens', $team), ['is_womens' => false])->assertForbidden();
    $this->actingAs($member)->post(route('scholarships.womens', $team), ['is_womens' => false])->assertForbidden();
    $suspended = User::factory()->admin()->suspended()->create();
    $this->actingAs($suspended)->post(route('scholarships.womens', $team), ['is_womens' => false])->assertForbidden();
    auth()->logout();
    $this->post(route('scholarships.womens', $team), ['is_womens' => false])->assertRedirect();
    expect($team->fresh()->is_womens)->toBeTrue()->and($clubRow->fresh()->is_womens)->toBeFalse();

    // Only admins see the button: a player's page has can_mark false everywhere.
    $this->actingAs(sfuPlayer())->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p
        ->where('scholarships', fn ($rows) => collect($rows)->every(fn ($r) => $r['can_mark'] === false)));
});

it('lists marked scholarships on the Women\'s football page only while they are listed, and opens the filter from ?womens=1', function () {
    [$club, $member] = sfuClub();
    $marked = sfuPost($member, $club, ['is_womens' => true, 'deadline' => today()->addMonths(2)->toDateString()]);
    $team = sfuTeamRow(['is_womens' => true, 'deadline' => today()->addMonth()->toDateString()]);
    sfuPost($member, $club, ['institution' => 'Not Marked College']);
    $closed = sfuPost($member, $club, ['institution' => 'Closed College', 'is_womens' => true]);
    $closed->closeByClub($member);
    $hidden = sfuPost($member, $club, ['institution' => 'Hidden College', 'is_womens' => true]);
    $hidden->hide(User::factory()->admin()->create(), 'check');

    $this->get(route('womens_football'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->has('scholarships', 2)
        ->where('scholarships.0.id', $team->id) // soonest deadline first
        ->where('scholarships.0.club', null)
        ->where('scholarships.1.id', $marked->id)
        ->where('scholarships.1.club', $club->name)
        ->where('scholarships.1.institution', 'Maple Crest University')
        ->where('scholarships.1.level', 'u_sports')
        ->where('scholarships.1.deadline', $marked->deadline->toDateString()));

    // The club losing its verification: its row leaves the page.
    $club->forceFill(['verification_status' => 'pending'])->save();
    $this->get(route('womens_football'))->assertInertia(fn (Assert $p) => $p->has('scholarships', 1)->where('scholarships.0.id', $team->id));

    $this->get(route('scholarships', ['womens' => 1]))->assertInertia(fn (Assert $p) => $p->where('womensOnly', true));
    $this->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p->where('womensOnly', false));
});

it('refuses the texts the form warns about while the club types (the same signs as the shared checker)', function () {
    [$club, $member] = sfuClub();
    $cases = [
        ['description', 'Registration fee of 50 000 F to pay before the trial.', 'scholarships.errors.asks_for_money'],
        ['how_to_apply', 'Guaranteed visa and contract for the selected player.', 'scholarships.errors.guarantee'],
        ['how_to_apply', 'Send your video on WhatsApp to +225 07 12 34 56 78.', 'scholarships.errors.outside_contact'],
    ];
    foreach ($cases as [$field, $text, $error]) {
        $this->actingAs($member)->post(route('scholarships.posted.store'), sfuFields([$field => $text]) + ['club_id' => $club->id, 'free_declared' => true])
            ->assertSessionHasErrors([$field => $error]);
    }
    expect(Scholarship::count())->toBe(0);
});

it('marks the demo scholarship once, and db:seed twice keeps a mark the club took off', function () {
    $this->seed(DemoSeeder::class);
    $maple = Scholarship::where('institution', 'Maple Crest University')->whereNotNull('club_id')->sole();
    expect($maple->is_womens)->toBeTrue()
        ->and(AuditLog::where('action', DemoSeeder::WOMENS_SCHOLARSHIP_SEEDED_ACTION)->count())->toBe(1);
    $maple->forceFill(['is_womens' => false])->save();
    $this->seed(DemoSeeder::class);
    expect($maple->fresh()->is_womens)->toBeFalse()
        ->and(AuditLog::where('action', DemoSeeder::WOMENS_SCHOLARSHIP_SEEDED_ACTION)->count())->toBe(1);
});
