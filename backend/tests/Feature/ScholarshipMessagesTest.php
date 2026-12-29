<?php

use App\Models\Club;
use App\Models\CommunityPost;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Guardian;
use App\Models\Offer;
use App\Models\PlayerProfile;
use App\Models\Report;
use App\Models\Scholarship;
use App\Models\TrialDay;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

// Scholarships follow-ups (decisions.md 2026-12-29): "Message the club" on a club's scholarship (messages.scholarship, one
// conversation per person and scholarship, the Messages rules) and clear names in Contactfoot Protect › My reports.

/** @return array{0: Club, 1: User, 2: Scholarship} a verified club, its owner and a listed scholarship */
function smSetup(): array
{
    $club = Club::factory()->verified()->create(['name' => 'Lakeside FC']);
    $owner = User::factory()->club()->create(['email' => 'owner@lakeside.test']);
    $club->members()->attach($owner->id, ['member_role' => 'owner']);
    $s = Scholarship::post($owner, [
        'club_id' => $club->id, 'free_declared' => true, 'institution' => 'Maple Crest University', 'level' => 'u_sports',
        'funding' => 'full', 'deadline' => today()->addMonths(3)->toDateString(),
        'how_to_apply' => "Apply on the university's official website.",
    ]);

    return [$club, $owner, $s];
}

function smPlayer(int $age = 20): User
{
    return PlayerProfile::factory()->aged($age)->create(['position' => 'striker'])->user->fresh();
}

/** The /scholarships row of $s as $user sees it (null when not listed). */
function smRow($test, ?User $user, Scholarship $s): ?array
{
    $rows = null;
    ($user ? $test->actingAs($user) : $test)->get(route('scholarships'))->assertOk()
        ->assertInertia(function (Assert $p) use (&$rows) {
            $rows = $p->toArray()['props']['scholarships'];
        });

    return collect($rows)->firstWhere('id', $s->id);
}

function smMessage($test, User $user, Scholarship $s, array $data = [])
{
    return $test->actingAs($user)->from(route('scholarships'))->post(route('messages.scholarship', $s), $data);
}

/** Contactfoot Protect › "My reports" as $user sees it. */
function smMine($test, User $user): array
{
    $out = null;
    $test->actingAs($user)->get(route('protect'))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $out = $p->toArray()['props']['myReports'];
        });

    return $out;
}

it('opens ONE conversation with the posting club about the scholarship; the club answers from Messages', function () {
    [$club, $owner, $s] = smSetup();
    $player = smPlayer();

    expect(smRow($this, $player, $s))->toMatchArray(['message' => true, 'conversation' => null]);
    smMessage($this, $player, $s, ['body' => 'Is the scholarship open to goalkeepers?'])->assertSessionHasNoErrors()
        ->assertRedirect(route('messages', ['c' => Conversation::sole()->id]));
    $c = Conversation::sole();
    expect($c->club_id)->toBe($club->id)
        ->and($c->context_type)->toBe($s->getMorphClass())->and($c->context_id)->toBe($s->id)
        ->and($c->participants()->where('user_id', $owner->id)->value('role'))->toBe(ConversationParticipant::CLUB)
        ->and(smRow($this, $player, $s))->toMatchArray(['message' => true, 'conversation' => $c->id]);

    // Clicking again reopens it (never a second one); a coach gets their own.
    smMessage($this, $player, $s)->assertRedirect(route('messages', ['c' => $c->id]));
    $coach = User::factory()->coach()->create();
    smMessage($this, $coach, $s, ['body' => 'Hello'])->assertSessionHasNoErrors();
    expect(Conversation::count())->toBe(2);

    // The club reads it with the scholarship named and answers; no email in the page data.
    $this->actingAs($owner)->get(route('messages', ['c' => $c->id]))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->where('thread.context', ['type' => 'scholarship', 'title' => 'Maple Crest University'])
        ->where('thread.block', null));
    $this->actingAs($owner)->post(route('messages.send', $c), ['body' => 'Yes, goalkeepers too.'])->assertSessionHasNoErrors();
    $this->actingAs($player)->get(route('messages', ['c' => $c->id]))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->where('thread.title', 'Lakeside FC')
        ->where('thread.context.type', 'scholarship'));
    $page = $this->actingAs($player)->get(route('scholarships'))->viewData('page');
    expect(json_encode($page['props']['scholarships']))->not->toContain('owner@lakeside.test');
});

it('offers the button only on a club row, to guests, players and coaches who are not its members', function () {
    [$club, $owner, $s] = smSetup();
    $ours = Scholarship::create(['institution' => 'Contactfoot College', 'country' => 'US', 'level' => 'ncaa_d2',
        'funding' => 'partial', 'deadline' => today()->addMonth()->toDateString()]);

    // Guests sign in first.
    $this->post(route('messages.scholarship', $s))->assertRedirect(route('login'));
    expect(smRow($this, null, $s)['message'])->toBeTrue()
        ->and(smRow($this, null, $ours)['message'])->toBeFalse()
        ->and(smRow($this, User::factory()->coach()->create(), $s)['message'])->toBeTrue()
        ->and(smRow($this, $owner, $s)['message'])->toBeFalse()
        ->and(smRow($this, User::factory()->create(['role' => 'agent']), $s)['message'])->toBeFalse();

    // A Contactfoot row has no club to write to.
    smMessage($this, smPlayer(), $ours)->assertNotFound();
    expect(Conversation::count())->toBe(0);
});

it('refuses with the Messages reasons: suspended, other roles, own club, hidden, no longer listed', function () {
    [$club, $owner, $s] = smSetup();
    $player = smPlayer();

    $suspended = smPlayer();
    $suspended->forceFill(['status' => 'suspended'])->save();
    smMessage($this, $suspended, $s)->assertSessionHasErrors(['message' => 'messages.errors.suspended']);
    smMessage($this, User::factory()->create(['role' => 'agent']), $s)->assertSessionHasErrors(['message' => 'messages.errors.scholarship_players_only']);
    $otherClub = Club::factory()->verified()->create();
    $otherStaff = User::factory()->club()->create();
    $otherClub->members()->attach($otherStaff->id, ['member_role' => 'owner']);
    smMessage($this, $otherStaff, $s)->assertSessionHasErrors(['message' => 'messages.errors.scholarship_players_only']);
    smMessage($this, $owner, $s)->assertSessionHasErrors(['message' => 'messages.errors.unavailable']);

    // Hidden after an "asks for money" report: under review; removed by the team: no longer listed.
    $this->actingAs(smPlayer())->post(route('scholarships.report', $s), ['type' => 'asks_for_money'])->assertSessionHasNoErrors();
    expect($s->fresh()->status)->toBe('hidden');
    smMessage($this, $player, $s)->assertSessionHasErrors(['message' => 'messages.errors.under_review']);
    $admin = User::factory()->admin()->create();
    $s->fresh()->remove($admin, 'Asks for money');
    smMessage($this, $player, $s)->assertSessionHasErrors(['message' => 'messages.errors.scholarship_unavailable']);

    // Closed by the club, deadline passed, club no longer verified.
    $closed = Scholarship::post($owner, ['club_id' => $club->id, 'free_declared' => true, 'institution' => 'Silver Pine College',
        'level' => 'njcaa', 'funding' => 'partial', 'deadline' => today()->addMonth()->toDateString(), 'how_to_apply' => 'Apply online.']);
    $closed->closeByClub($owner);
    smMessage($this, $player, $closed)->assertSessionHasErrors(['message' => 'messages.errors.scholarship_unavailable']);
    $old = Scholarship::post($owner, ['club_id' => $club->id, 'free_declared' => true, 'institution' => 'Old College',
        'level' => 'njcaa', 'funding' => 'partial', 'deadline' => today()->addMonth()->toDateString(), 'how_to_apply' => 'Apply online.']);
    $this->travel(40)->days();
    smMessage($this, $player, $old)->assertSessionHasErrors(['message' => 'messages.errors.scholarship_unavailable']);
    $this->travelBack();
    $open = Scholarship::post($owner, ['club_id' => $club->id, 'free_declared' => true, 'institution' => 'Open College',
        'level' => 'njcaa', 'funding' => 'partial', 'deadline' => today()->addMonth()->toDateString(), 'how_to_apply' => 'Apply online.']);
    $club->forceFill(['verification_status' => 'pending'])->save();
    smMessage($this, $player, $open)->assertSessionHasErrors(['message' => 'messages.errors.scholarship_unavailable']);

    expect(Conversation::count())->toBe(0);
});

it('follows the under-18 rules: a counting parent or guardian link, who gets the read-only copy', function () {
    [, , $s] = smSetup();
    $minor = PlayerProfile::factory()->minor(16)->create(['position' => 'striker'])->user->fresh();
    smMessage($this, $minor, $s)->assertSessionHasErrors(['message' => 'messages.errors.own_guardian_required']);
    $noBirth = User::factory()->create(['role' => 'player']);
    smMessage($this, $noBirth, $s)->assertSessionHasErrors(['message' => 'messages.errors.date_of_birth_required']);
    expect(Conversation::count())->toBe(0);

    $parent = User::factory()->create(['role' => 'player']);
    Guardian::factory()->create(['guardian_user_id' => $parent->id, 'minor_user_id' => $minor->id]);
    smMessage($this, $minor, $s, ['body' => 'Hello, I am 16.'])->assertSessionHasNoErrors();
    $c = Conversation::sole();
    expect($c->participants()->where('user_id', $parent->id)->value('role'))->toBe(ConversationParticipant::GUARDIAN);
    $this->actingAs($parent)->post(route('messages.send', $c), ['body' => 'Hi'])->assertSessionHasErrors(['message' => 'messages.errors.read_only']);
});

it('stops the club writing about a scholarship held for a money report; the player still writes', function () {
    [, $owner, $s] = smSetup();
    $player = smPlayer();
    smMessage($this, $player, $s, ['body' => 'Hello'])->assertSessionHasNoErrors();
    $c = Conversation::sole();

    $this->actingAs(smPlayer())->post(route('scholarships.report', $s), ['type' => 'asks_for_money'])->assertSessionHasNoErrors();
    $this->actingAs($owner)->post(route('messages.send', $c), ['body' => 'Pay 100 USD'])->assertSessionHasErrors(['message' => 'messages.errors.under_review']);
    $this->actingAs($player)->post(route('messages.send', $c), ['body' => 'Still there?'])->assertSessionHasNoErrors();

    // Administration › Reports names it in a conversation case.
    $report = Report::create(['reporter_id' => $player->id, 'type' => 'harassment', 'reportable_type' => $c->getMorphClass(), 'reportable_id' => $c->id]);
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin)->get(route('admin.reports'))->assertOk()->assertInertia(function (Assert $p) use ($c) {
        $case = collect($p->toArray()['props']['cases'])->firstWhere('key', 'conversation-'.$c->id);
        expect($case['about']['context'])->toBe('scholarship');
    });
    expect($report->exists)->toBeTrue();
});

it('names every reported thing in Protect › My reports, never with the team note', function () {
    [$club, $owner, $s] = smSetup();
    $me = smPlayer();
    $me->forceFill(['name' => 'Kofi Reporter'])->save();
    $add = fn ($target, array $over = []) => Report::create(['reporter_id' => $me->id, 'type' => 'other']
        + ($target ? ['reportable_type' => $target->getMorphClass(), 'reportable_id' => $target->id] : []) + $over);

    $offer = Offer::factory()->published()->create(['club_id' => $club->id, 'position' => 'striker']);
    $add($offer);
    $day = new TrialDay(['club_id' => $club->id, 'title' => 'Open trial day', 'city' => 'Abidjan', 'country' => 'CI',
        'event_date' => '2027-01-20', 'start_time' => '09:00', 'capacity' => 20, 'free_trial_declared' => true]);
    $day->save();
    $add($day);
    $add($s);
    $ours = Scholarship::create(['institution' => 'Contactfoot College', 'country' => 'US', 'level' => 'ncaa_d2',
        'funding' => 'partial', 'deadline' => today()->addMonth()->toDateString()]);
    $add($ours);
    $agent = User::factory()->create(['role' => 'agent', 'name' => 'Agent Mike']);
    $add(Conversation::openDirect($agent, $me));
    smMessage($this, $me, $s);
    $add(Conversation::where('club_id', $club->id)->sole());
    $author = User::factory()->create(['role' => 'coach', 'name' => 'Post Author']);
    $add(CommunityPost::publish($author, 'question', 'Is this academy real?'));
    $add(null, ['subject' => "Agent \u{202E}Coach Joe", 'description' => 'Asked me for money.']);
    $gone = Offer::factory()->create(['club_id' => $club->id]);
    $add($gone);
    $gone->delete();
    $minor = PlayerProfile::factory()->minor(15)->create()->user->fresh();
    $parent = User::factory()->create(['role' => 'player', 'name' => 'Ibou Parent']);
    $link = Guardian::factory()->create(['guardian_user_id' => $parent->id, 'minor_user_id' => $minor->id]);
    Report::create(['reporter_id' => $minor->id, 'type' => 'other', 'reportable_type' => $link->getMorphClass(), 'reportable_id' => $link->id]);
    $closed = Report::where('reportable_type', $s->getMorphClass())->where('reportable_id', $s->id)->sole();
    $closed->resolve(User::factory()->admin()->create(), 'dismissed', 'Secret team note');

    $about = collect(smMine($this, $me))->pluck('about')->all();
    expect($about)->toBe([
        ['kind' => 'gone', 'text' => null],
        ['kind' => 'text', 'text' => 'Agent Coach Joe'],
        ['kind' => 'community_post', 'text' => 'Post Author'],
        ['kind' => 'conversation', 'text' => 'Lakeside FC'],
        ['kind' => 'conversation', 'text' => 'Agent Mike'],
        ['kind' => 'scholarship', 'text' => 'Contactfoot College', 'club' => null],
        ['kind' => 'scholarship', 'text' => 'Maple Crest University', 'club' => 'Lakeside FC'],
        ['kind' => 'trial_day', 'text' => 'Open trial day', 'club' => 'Lakeside FC', 'date' => '2027-01-20'],
        ['kind' => 'offer', 'text' => 'Lakeside FC', 'position' => 'striker'],
    ])->and(json_encode(smMine($this, $me)))->not->toContain('Secret team note');

    // The child sees the guardian's name; once the link ended, only its kind.
    expect(smMine($this, $minor)[0]['about'])->toBe(['kind' => 'guardian_link', 'text' => 'Ibou Parent']);
    $link->end($minor);
    expect(smMine($this, $minor)[0]['about'])->toBe(['kind' => 'guardian_link', 'text' => null]);
});
