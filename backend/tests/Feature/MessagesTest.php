<?php

use App\Models\Application;
use App\Models\Club;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Guardian;
use App\Models\Message;
use App\Models\Offer;
use App\Models\PlayerProfile;
use App\Models\Report;
use App\Models\User;
use App\Models\VirtualTrial;
use App\Models\VirtualTrialSubmission;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia as Assert;

// My space › Messages: protected inbox, safety rules for under-18s, guardians' copy, block/report, unread counts.

function msgPlayer(int $age = 21): User
{
    return PlayerProfile::factory()->aged($age)->create(['position' => 'striker'])->user->fresh();
}

function msgClub(bool $verified = true): array
{
    $club = ($verified ? Club::factory()->verified() : Club::factory())->create(['name' => 'FC Test', 'country' => 'BE']);
    $staff = User::factory()->club()->create(['name' => 'Club Staff']);
    $club->members()->attach($staff->id, ['member_role' => 'owner']);

    return [$club, $staff];
}

function msgMinorWithGuardian(): array
{
    $minor = msgPlayer(15);
    $guardian = User::factory()->create(['name' => 'Parent']);
    Guardian::factory()->create(['guardian_user_id' => $guardian->id, 'minor_user_id' => $minor->id]);

    return [$minor->fresh(), $guardian];
}

function msgProps($test, User $user, array $query = []): array
{
    $out = null;
    $test->actingAs($user)->get(route('messages', $query))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $p->component('messages/index');
            $out = $p->toArray()['props'];
        });

    return $out;
}

it('shows guests a sign-in prompt and no conversations', function () {
    $this->get(route('messages'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->component('messages/index')->where('mode', 'guest')->where('conversations', [])->where('thread', null));
    $this->post(route('messages.contact', User::factory()->create()))->assertRedirect(route('login'));
});

it('lets two adults talk through the Contact button and counts unread conversations', function () {
    $agent = User::factory()->role('agent')->create(['name' => 'Awa Agent']);
    $player = msgPlayer();

    $this->actingAs($agent)->post(route('messages.contact', $player), ['body' => 'Hello, could you send your stats?'])
        ->assertRedirect(route('messages', ['c' => Conversation::first()->id]));
    // Same pair again: same conversation.
    $this->actingAs($agent)->post(route('messages.contact', $player));
    expect(Conversation::count())->toBe(1)->and(Message::count())->toBe(1);

    expect(Conversation::unreadCountFor($player))->toBe(1)->and(Conversation::unreadCountFor($agent))->toBe(0);
    $this->actingAs($player)->getJson(route('messages.unread'))->assertJson(['messages' => 1, 'notifications' => 1]);
    expect($player->notifications()->first()->data)->toMatchArray(['key' => 'notifications.new_message', 'params' => ['name' => 'Awa Agent']]);

    // Opening the inbox shows and reads the conversation.
    $props = msgProps($this, $player);
    expect($props['thread']['title'])->toBe('Awa Agent')
        ->and($props['thread']['kind'])->toBe('agent')
        ->and($props['thread']['messages'][0])->toMatchArray(['mine' => false, 'body' => 'Hello, could you send your stats?'])
        ->and($props['thread']['block'])->toBeNull();
    expect(Conversation::unreadCountFor($player))->toBe(0);

    $c = Conversation::first();
    $this->actingAs($player)->post(route('messages.send', $c), ['body' => "  Sure,\r\nhere they are  "])->assertSessionHasNoErrors();
    expect(Message::latest('id')->first()->body)->toBe("Sure,\nhere they are");
    $this->actingAs($player)->post(route('messages.send', $c), ['body' => '   '])->assertSessionHasErrors(['body' => 'messages.errors.body_required']);
    $this->actingAs($player)->post(route('messages.send', $c), ['body' => str_repeat('a', Message::MAX_LENGTH + 1)])->assertSessionHasErrors(['body' => 'messages.errors.body_invalid']);
});

it('rings the bell only for the first unread message of a conversation', function () {
    $a = User::factory()->role('agent')->create();
    $b = msgPlayer();
    $c = Conversation::openDirect($a, $b);
    foreach (['one', 'two', 'three'] as $text) {
        $this->actingAs($a)->post(route('messages.send', $c), ['body' => $text]);
    }
    expect($b->notifications()->count())->toBe(1);

    // B51: reading the conversation also reads its bell, and while it is open new messages don't ring.
    msgProps($this, $b, ['c' => $c->id]);
    expect($b->unreadNotifications()->count())->toBe(0);
    $this->actingAs($a)->post(route('messages.send', $c), ['body' => 'four']);
    expect($b->notifications()->count())->toBe(1);
    $this->travel(20)->seconds();
    msgProps($this, $b, ['c' => $c->id]); // the inbox's 30-s reload
    $this->actingAs($a)->post(route('messages.send', $c), ['body' => 'five']);
    expect($b->notifications()->count())->toBe(1);

    // Closed (not reloaded for a while): the next message rings, even though "five" is still unread.
    $this->travel(2)->minutes();
    $this->actingAs($a)->post(route('messages.send', $c), ['body' => 'six']);
    $this->actingAs($a)->post(route('messages.send', $c), ['body' => 'seven']);
    expect($b->notifications()->count())->toBe(2)->and($b->unreadNotifications()->count())->toBe(1);
    $this->actingAs($b)->getJson(route('messages.unread'))->assertJson(['messages' => 1, 'notifications' => 1]);
});

it('clears only the bell of the conversation that is read (B51)', function () {
    $a = User::factory()->role('agent')->create();
    $b = msgPlayer();
    $one = Conversation::openDirect($a, $b);
    $one->send($a, 'one');
    $two = Conversation::openDirect(User::factory()->role('scout')->create(), $b);
    $two->load('participants.user')->send($two->participants->firstWhere('user_id', '!=', $b->id)->user, 'two');
    expect($b->unreadNotifications()->count())->toBe(2);

    $props = msgProps($this, $b, ['c' => $one->id]);
    expect($b->unreadNotifications()->count())->toBe(1)
        ->and($b->unreadNotifications()->first()->data['conversation_id'])->toBe($two->id)
        ->and($props['notifications']['unread'])->toBe(1);
});

it('hides other people\'s conversations', function () {
    $c = Conversation::openDirect(User::factory()->role('agent')->create(), msgPlayer());
    $stranger = msgPlayer();
    $this->actingAs($stranger)->post(route('messages.send', $c), ['body' => 'hi'])->assertNotFound();
    $this->actingAs($stranger)->post(route('messages.block', $c))->assertNotFound();
    $this->actingAs($stranger)->post(route('messages.report', $c), ['type' => 'spam'])->assertNotFound();
    expect(msgProps($this, $stranger, ['c' => $c->id])['thread'])->toBeNull();
});

it('lets only verified clubs write first to an under-18, with the guardian copied read-only', function () {
    [$minor, $guardian] = msgMinorWithGuardian();
    $adult = User::factory()->role('agent')->create();
    $coach = User::factory()->coach()->create();

    $this->actingAs($adult)->post(route('messages.contact', $minor), ['body' => 'hi'])->assertSessionHasErrors(['message' => 'messages.errors.protected']);
    $this->actingAs($coach)->post(route('messages.contact', $minor))->assertSessionHasErrors(['message' => 'messages.errors.protected']);
    $this->actingAs($guardian)->post(route('messages.contact', $minor))->assertSessionHasErrors(['message' => 'messages.errors.protected']);
    [, $unverifiedStaff] = msgClub(false);
    $this->actingAs($unverifiedStaff)->post(route('messages.contact', $minor))->assertSessionHasErrors(['message' => 'messages.errors.protected']);
    expect(Conversation::count())->toBe(0);

    [$club, $staff] = msgClub();
    $this->actingAs($staff)->post(route('messages.contact', $minor), ['body' => 'We liked your video.'])->assertSessionHasNoErrors();
    $c = Conversation::first();
    expect($c->club_id)->toBe($club->id)
        ->and($c->participants()->where('user_id', $guardian->id)->value('role'))->toBe(ConversationParticipant::GUARDIAN);
    expect($guardian->notifications()->first()->data)->toMatchArray(['key' => 'notifications.ward_message', 'params' => ['name' => 'FC Test', 'ward' => $minor->name]]);

    // The minor sees the club; the guardian reads, cannot write, can block.
    expect(msgProps($this, $minor)['thread'])->toMatchArray(['title' => 'FC Test', 'kind' => 'club', 'block' => null]);
    $g = msgProps($this, $guardian)['thread'];
    expect($g)->toMatchArray(['title' => 'FC Test', 'ward' => $minor->name, 'role' => 'guardian', 'block' => 'read_only']);
    $this->actingAs($minor)->post(route('messages.send', $c), ['body' => 'Thank you']);
    expect(msgProps($this, $guardian)['thread']['messages'][1]['mine'])->toBeTrue(); // the child's side
    $this->actingAs($guardian)->post(route('messages.send', $c), ['body' => 'hello'])->assertSessionHasErrors(['message' => 'messages.errors.read_only']);
    $this->actingAs($guardian)->post(route('messages.block', $c));
    $this->actingAs($staff)->post(route('messages.send', $c), ['body' => 'still there?'])->assertSessionHasErrors(['message' => 'messages.errors.blocked']);

    // The club loses its verification: it no longer writes to the minor.
    $this->actingAs($guardian)->delete(route('messages.unblock', $c));
    $club->forceFill(['verification_status' => 'rejected'])->save();
    $this->actingAs($staff)->post(route('messages.send', $c), ['body' => 'hi'])->assertSessionHasErrors(['message' => 'messages.errors.protected']);
});

it('tells the guardian whom the child wrote to (B49)', function () {
    [$minor, $guardian] = msgMinorWithGuardian();
    [, $staff] = msgClub();
    $this->actingAs($staff)->post(route('messages.contact', $minor), ['body' => 'Hello']);
    msgProps($this, $guardian); // reads the club's message
    $this->travel(1)->minutes(); // and closes it (an open conversation rings no bell, B51)
    $this->actingAs($minor)->post(route('messages.send', Conversation::first()), ['body' => 'Thank you'])->assertSessionHasNoErrors();
    expect($guardian->notifications()->count())->toBe(2)
        ->and($guardian->notifications()->get()->pluck('data.params')->all())->toContain(['name' => $minor->name, 'ward' => 'FC Test']);
});

it('refuses under-18s without a guardian and players without a date of birth', function () {
    [, $staff] = msgClub();
    $lonelyMinor = msgPlayer(16);
    $this->actingAs($staff)->post(route('messages.contact', $lonelyMinor))->assertSessionHasErrors(['message' => 'messages.errors.guardian_required']);
    $noDob = User::factory()->create();
    $this->actingAs($staff)->post(route('messages.contact', $noDob))->assertSessionHasErrors(['message' => 'messages.errors.no_birth_date']);

    // Writing first themselves: to a verified club, and only to one (B50).
    $this->actingAs($lonelyMinor)->post(route('messages.contact', $staff))->assertSessionHasErrors(['message' => 'messages.errors.own_guardian_required']);
    $this->actingAs($noDob)->post(route('messages.contact', $staff))->assertSessionHasErrors(['message' => 'messages.errors.date_of_birth_required']);
    $coach = User::factory()->coach()->create();
    $this->actingAs($lonelyMinor)->post(route('messages.contact', $coach))->assertSessionHasErrors(['message' => 'messages.errors.clubs_only']);
    $this->actingAs($noDob)->post(route('messages.contact', $coach))->assertSessionHasErrors(['message' => 'messages.errors.clubs_only']);
    [$minor] = msgMinorWithGuardian();
    $this->actingAs($minor)->post(route('messages.contact', $coach), ['body' => 'Can you train me?'])->assertSessionHasErrors(['message' => 'messages.errors.clubs_only']);
    expect(Conversation::count())->toBe(0);

    $this->actingAs($coach)->post(route('messages.contact', User::factory()->admin()->create()))->assertSessionHasErrors(['message' => 'messages.errors.unavailable']);
    $this->actingAs($coach)->post(route('messages.contact', $coach))->assertSessionHasErrors(['message' => 'messages.errors.unavailable']);
});

it('keeps every adult but a verified club out of conversations with a protected player (B50)', function () {
    [$minor, $guardian] = msgMinorWithGuardian();
    $adults = [
        User::factory()->role('agent')->create(), User::factory()->role('scout')->create(), User::factory()->role('photographer')->create(),
        User::factory()->coach()->create(), User::factory()->role('sponsor')->create(), msgPlayer(25),
    ];
    // The minor can't open a direct conversation with any of them, nor contact an unverified club.
    foreach ($adults as $adult) {
        $this->actingAs($minor)->post(route('messages.contact', $adult), ['body' => 'hi'])->assertSessionHasErrors(['message' => 'messages.errors.clubs_only']);
    }
    [$unverified, $unverifiedStaff] = msgClub(false);
    $this->actingAs($minor)->post(route('messages.contact', $unverifiedStaff), ['body' => 'hi'])->assertSessionHasErrors(['message' => 'messages.errors.clubs_only']);
    expect(Conversation::count())->toBe(0);

    // Conversations opened under the old rules stay readable, but nobody writes in them any more.
    $direct = Conversation::openDirect($minor, $adults[0]);
    $withUnverified = Conversation::openWithClub($unverified, $minor, $minor);
    foreach ([$direct, $withUnverified] as $c) {
        $this->actingAs($minor)->post(route('messages.send', $c), ['body' => 'hi'])->assertSessionHasErrors(['message' => 'messages.errors.clubs_only']);
    }
    $this->actingAs($adults[0])->post(route('messages.send', $direct), ['body' => 'hi'])->assertSessionHasErrors(['message' => 'messages.errors.protected']);
    $this->actingAs($unverifiedStaff)->post(route('messages.send', $withUnverified), ['body' => 'hi'])->assertSessionHasErrors(['message' => 'messages.errors.protected']);
    expect(Message::count())->toBe(0)
        ->and(msgProps($this, $adults[0])['thread']['block'])->toBe('protected')
        ->and(msgProps($this, $minor, ['c' => $direct->id])['thread']['block'])->toBe('clubs_only');

    // A player without a date of birth is protected too, until an adult date of birth is added.
    $noDob = User::factory()->create(['name' => 'No Dob']);
    $old = Conversation::openDirect($adults[0], $noDob);
    $this->actingAs($noDob)->post(route('messages.contact', $adults[1]))->assertSessionHasErrors(['message' => 'messages.errors.clubs_only']);
    $this->actingAs($adults[0])->post(route('messages.send', $old), ['body' => 'hi'])->assertSessionHasErrors(['message' => 'messages.errors.protected']);
    PlayerProfile::factory()->aged(20)->create(['user_id' => $noDob->id]);
    $this->actingAs($adults[0])->post(route('messages.send', $old), ['body' => 'hi'])->assertSessionHasNoErrors();
});

it('lets a consented guardian without a date of birth write like an adult, until the consent is withdrawn or the link removed (Q19, B76)', function () {
    [$minor, $guardian] = msgMinorWithGuardian();
    [, $staff] = msgClub();
    [, $unverifiedStaff] = msgClub(false);
    $coach = User::factory()->coach()->create();
    expect($guardian->dateOfBirth())->toBeNull()->and(Conversation::isProtected($guardian))->toBeFalse()
        ->and(Conversation::isProtected($minor))->toBeTrue();

    // Opens a direct conversation with an adult, who answers; clubs (verified or not) write and are written to.
    $this->actingAs($guardian)->post(route('messages.contact', $coach), ['body' => 'Can you train my son?'])->assertSessionHasNoErrors();
    $direct = Conversation::whereNull('club_id')->sole();
    $this->actingAs($coach)->post(route('messages.send', $direct), ['body' => 'Yes'])->assertSessionHasNoErrors();
    $this->actingAs($staff)->post(route('messages.contact', $guardian), ['body' => 'Hello'])->assertSessionHasNoErrors();
    $this->actingAs($guardian)->post(route('messages.contact', $unverifiedStaff), ['body' => 'Hello'])->assertSessionHasNoErrors();
    expect(Message::count())->toBe(4);
    // The child's rules don't change: nobody but a verified club writes to them, the guardian included.
    $this->actingAs($guardian)->post(route('messages.contact', $minor))->assertSessionHasErrors(['message' => 'messages.errors.protected']);

    // Consent withdrawn: unknown age again (B50 rules), old conversations readable but closed to writing.
    Guardian::where('guardian_user_id', $guardian->id)->update(['consent_at' => null]);
    $guardian = $guardian->fresh();
    expect(Conversation::isProtected($guardian))->toBeTrue();
    $this->actingAs($guardian)->post(route('messages.send', $direct), ['body' => 'Still there?'])->assertSessionHasErrors(['message' => 'messages.errors.clubs_only']);
    $this->actingAs($coach)->post(route('messages.send', $direct), ['body' => 'Yes'])->assertSessionHasErrors(['message' => 'messages.errors.protected']);
    $this->actingAs($guardian)->post(route('messages.contact', User::factory()->role('agent')->create()))->assertSessionHasErrors(['message' => 'messages.errors.clubs_only']);
    $this->actingAs($staff)->post(route('messages.contact', $guardian))->assertSessionHasErrors(['message' => 'messages.errors.no_birth_date']);

    // Consent given again, then the link removed: protected again.
    Guardian::where('guardian_user_id', $guardian->id)->update(['consent_at' => now()]);
    $this->actingAs($coach)->post(route('messages.send', $direct), ['body' => 'Back'])->assertSessionHasNoErrors();
    Guardian::where('guardian_user_id', $guardian->id)->delete();
    $this->actingAs($coach)->post(route('messages.send', $direct), ['body' => 'Hello?'])->assertSessionHasErrors(['message' => 'messages.errors.protected']);
    expect(Conversation::isProtected($guardian->fresh()))->toBeTrue();
});

it('stops writing with a minor when the guardian\'s consent is withdrawn or the club loses verification (B50)', function () {
    [$minor, $guardian] = msgMinorWithGuardian();
    [$club, $staff] = msgClub();
    $this->actingAs($minor)->post(route('messages.contact', $staff), ['body' => 'Hello club'])->assertSessionHasNoErrors();
    $c = Conversation::first();
    expect($c->club_id)->toBe($club->id);
    $this->actingAs($staff)->post(route('messages.send', $c), ['body' => 'Hello Kofi'])->assertSessionHasNoErrors();

    Guardian::where('minor_user_id', $minor->id)->update(['consent_at' => null]);
    $this->actingAs($staff)->post(route('messages.send', $c), ['body' => 'Still there?'])->assertSessionHasErrors(['message' => 'messages.errors.guardian_required']);
    $this->actingAs($minor)->post(route('messages.send', $c), ['body' => 'Yes'])->assertSessionHasErrors(['message' => 'messages.errors.own_guardian_required']);
    // What was written stays readable for the child; the guardian's copy is hidden while the link does not count (Q20).
    expect(msgProps($this, $minor)['thread']['messages'])->toHaveCount(2)
        ->and(msgProps($this, $guardian)['thread'])->toBeNull();

    Guardian::where('minor_user_id', $minor->id)->update(['consent_at' => now()]);
    expect(msgProps($this, $guardian)['thread']['messages'])->toHaveCount(2);
    $this->actingAs($staff)->post(route('messages.send', $c), ['body' => 'Welcome back'])->assertSessionHasNoErrors();

    $club->forceFill(['verification_status' => 'pending'])->save();
    $this->actingAs($staff)->post(route('messages.send', $c), ['body' => 'hi'])->assertSessionHasErrors(['message' => 'messages.errors.protected']);
    $this->actingAs($minor)->post(route('messages.send', $c), ['body' => 'hi'])->assertSessionHasErrors(['message' => 'messages.errors.clubs_only']);
    expect(Message::count())->toBe(3);
});

it('opens one conversation per application, from either side', function () {
    [$club, $staff] = msgClub();
    $offer = Offer::factory()->published()->create(['club_id' => $club->id, 'position' => 'striker']);
    $player = msgPlayer();
    $application = Application::submit($player, $offer);

    $this->actingAs($player)->post(route('messages.application', $application), ['body' => 'When is the trial?'])->assertSessionHasNoErrors();
    $this->actingAs($staff)->post(route('messages.application', $application));
    expect(Conversation::count())->toBe(1);
    $c = Conversation::first();
    expect($c->context_id)->toBe($application->id);

    $props = msgProps($this, $staff);
    expect($props['thread'])->toMatchArray(['title' => $player->name, 'kind' => 'player'])
        ->and($props['thread']['context'])->toBe(['type' => 'application', 'position' => 'striker', 'role' => 'player']);
    expect(msgProps($this, $player)['thread']['title'])->toBe('FC Test');

    // Not the applicant, not the club: 404.
    $this->actingAs(msgPlayer())->post(route('messages.application', $application))->assertNotFound();
});

it('opens a conversation from a sent virtual trial only', function () {
    [$club, $staff] = msgClub();
    $trial = VirtualTrial::create(['club_id' => $club->id, 'title' => 'Strikers', 'country' => 'BE', 'drills' => ['sprint', 'shots'],
        'deadline' => now()->addDays(10)->toDateString(), 'free_trial_declared' => true]);
    $player = msgPlayer();
    $submission = VirtualTrialSubmission::draftFor($player, $trial);
    $this->actingAs($staff)->post(route('messages.trial', $submission))->assertNotFound(); // draft

    $submission->forceFill(['status' => 'sent', 'sent_at' => now()])->saveQuietly();
    $this->actingAs($staff)->post(route('messages.trial', $submission), ['body' => 'You are shortlisted'])->assertSessionHasNoErrors();
    $this->actingAs($player)->post(route('messages.trial', $submission));
    expect(Conversation::count())->toBe(1)
        ->and(msgProps($this, $player)['thread']['context'])->toBe(['type' => 'trial', 'title' => 'Strikers']);
});

it('reports a conversation once per reason into the moderators\' queue', function () {
    $a = User::factory()->role('agent')->create();
    $b = msgPlayer();
    $c = Conversation::openDirect($a, $b);
    $this->actingAs($b)->post(route('messages.report', $c), ['type' => 'asks_for_money', 'description' => 'Asked 100 000 F'])->assertSessionHasNoErrors();
    $this->actingAs($b)->post(route('messages.report', $c), ['type' => 'asks_for_money']);
    $this->actingAs($b)->post(route('messages.report', $c), ['type' => 'nope'])->assertSessionHasErrors(['type' => 'messages.errors.report_type']);
    expect(Report::count())->toBe(1)
        ->and(Report::first()->reportable->is($c))->toBeTrue();
});

it('keeps the conversation for the other side when an account is erased, as "Deleted user"', function () {
    $a = User::factory()->role('agent')->create();
    $b = msgPlayer();
    $c = Conversation::openDirect($a, $b);
    $c->send($a, 'Hello');
    $c->load('participants.user');
    $c->send($b, 'Hi');

    $a->delete();
    $props = msgProps($this, $b);
    expect($props['thread']['title'])->toBeNull()
        ->and($props['thread']['messages'][0])->toMatchArray(['mine' => false, 'author' => null, 'body' => 'Hello'])
        ->and($props['thread']['block'])->toBe('closed');

    // Last person gone: the conversation goes too.
    $b->delete();
    expect(Conversation::count())->toBe(0)->and(Message::count())->toBe(0);
});

it('exports the user\'s conversations with their messages', function () {
    $a = User::factory()->role('agent')->create(['name' => 'Agent A']);
    $b = msgPlayer();
    Conversation::openDirect($a, $b)->send($a, 'Hello there');

    $json = $this->actingAs($b)->get(route('account.export'))->assertOk()->json();
    expect($json['conversations'][0]['participants'][0])->toBe(['name' => 'Agent A', 'role' => 'person'])
        ->and($json['conversations'][0]['messages'][0])->toMatchArray(['from' => 'Agent A', 'body' => 'Hello there']);
});

it('exports the club side as the club, like the inbox (B52)', function () {
    [$minor, $guardian] = msgMinorWithGuardian();
    [$club, $staff] = msgClub();
    $colleague = User::factory()->club()->create(['name' => 'Second Staff']);
    $club->members()->attach($colleague->id, ['member_role' => 'member']);
    $this->actingAs($staff)->post(route('messages.contact', $minor), ['body' => 'Hello']);
    $c = Conversation::first();
    $c->load('participants.user', 'club')->send($minor, 'Thanks');
    $c->load('participants.user', 'club')->send($colleague, 'See you');

    foreach ([$minor, $guardian] as $viewer) {
        $export = $this->actingAs($viewer)->get(route('account.export'))->json('conversations.0');
        $names = collect($export['participants'])->pluck('name')->all();
        expect($names)->toContain('FC Test')->not->toContain('Club Staff')->not->toContain('Second Staff')
            ->and(collect($export['participants'])->where('role', 'club'))->toHaveCount(1)
            ->and(collect($export['messages'])->pluck('from')->all())->toBe(
                $viewer->is($minor) ? ['FC Test', 'me', 'FC Test'] : ['FC Test', $minor->name, 'FC Test']);
    }
    // Club staff keep their own data complete: their colleagues' names, as in their inbox.
    $export = $this->actingAs($staff)->get(route('account.export'))->json('conversations.0');
    expect(collect($export['participants'])->pluck('name')->all())->toContain('Second Staff', $minor->name)
        ->and(collect($export['messages'])->pluck('from')->all())->toBe(['me', $minor->name, 'Second Staff']);
});

it('feeds the Home counter, the Home step and the shared unread numbers', function () {
    $a = User::factory()->role('agent')->create();
    $b = msgPlayer();
    Conversation::openDirect($a, $b)->send($a, 'Hello');

    $this->actingAs($b)->get(route('home'))->assertInertia(fn (Assert $p) => $p
        ->where('notifications.messages', 1)
        ->where('counters', fn ($counters) => collect($counters)->firstWhere('key', 'home.counters.unread_messages')['value'] === 1)
        ->where('nextSteps.0', ['key' => 'home.steps.unread', 'params' => ['count' => 1], 'page' => 'messages']));

    // The bell links the notification to the conversation.
    $this->actingAs($b)->getJson(route('notifications.index'))
        ->assertJsonPath('items.0.href', route('messages', ['c' => Conversation::first()->id]));
});

it('rate-limits sending with its own limiter', function () {
    $a = User::factory()->role('agent')->create();
    $c = Conversation::openDirect($a, msgPlayer());
    for ($i = 0; $i < 30; $i++) {
        $this->actingAs($a)->post(route('messages.send', $c), ['body' => "m$i"]);
    }
    $this->actingAs($a)->post(route('messages.send', $c), ['body' => 'one too many'])->assertTooManyRequests();
    // Other features keep their own counters.
    $this->actingAs($a)->get(route('messages'))->assertOk();
    RateLimiter::clear('messages');
});

it('seeds the demo conversations once', function () {
    $this->seed(DemoSeeder::class);
    $count = Conversation::count();
    // Six demo conversations, FC Rivière-Nord's demo trial invitation to Youssef El Idrissi (Network › For clubs) and
    // Sahel Telecom's answer to Yaya's sponsor application (Network › Sponsors).
    expect($count)->toBe(8)->and(Message::count())->toBeGreaterThan(7);
    // B53: those who replied (Awa, Kofi, the photographer) have no bell left for it, already after the first seed.
    foreach (ConversationParticipant::with('user')->get() as $p) {
        if ((int) $p->last_read_message_id >= (int) Message::where('conversation_id', $p->conversation_id)->max('id')) {
            expect($p->user->unreadNotifications()->where('data->conversation_id', $p->conversation_id)->count())->toBe(0);
        }
    }
    $this->seed(DemoSeeder::class);
    expect(Conversation::count())->toBe($count);

    $guardian = User::where('email', 'guardian@example.com')->first();
    $kofi = collect(msgProps($this, $guardian)['conversations'])->firstWhere('ward', 'Kofi Mensah');
    expect($kofi['title'])->toBe('FC Rivière-Nord');
    expect(Conversation::unreadCountFor(User::where('email', 'test@example.com')->first()))->toBe(3);

    // B51: club@ read Awa's reply, so no unread bell for it; an older seed's bell is cleared by the next db:seed.
    $club = User::where('email', 'club@example.com')->first();
    $awa = Conversation::whereNotNull('context_type')->where('context_type', (new Application)->getMorphClass())->first();
    $bell = fn () => $club->unreadNotifications()->where('data->conversation_id', $awa->id)->count();
    expect($bell())->toBe(0);
    $club->notifications()->where('data->conversation_id', $awa->id)->update(['read_at' => null]);
    expect($bell())->toBeGreaterThan(0);
    $this->seed(DemoSeeder::class);
    expect($bell())->toBe(0)->and(Conversation::count())->toBe($count);
});
