<?php

use App\Models\AcademyPlayer;
use App\Models\AuditLog;
use App\Models\Club;
use App\Models\ClubShortlist;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Guardian;
use App\Models\Media;
use App\Models\Message;
use App\Models\PlayerProfile;
use App\Models\ScoutingNote;
use App\Models\TrialInvitation;
use App\Models\User;
use App\Notifications\NewMessage;
use Database\Seeders\DemoSeeder;
use Inertia\Testing\AssertableInertia as Assert;

// Network › For clubs: talent search, shortlist, scouting notes, academy tracker and trial invitations, for verified
// clubs/academies only. Players choose to be found; no private data on the cards; invitations go through Messages.

function tsProps($test, ?User $user, array $query = [], string $route = 'clubs'): array
{
    $out = null;
    ($user ? $test->actingAs($user) : $test)->get(route($route, $query))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $out = $p->toArray()['props'];
        });

    return $out;
}

/** A member of a club (verified unless said otherwise). */
function tsStaff(bool $verified = true, string $name = 'FC Test', string $role = 'club'): User
{
    $club = $verified ? Club::factory()->verified()->create(['name' => $name]) : Club::factory()->create(['name' => $name]);
    $staff = User::factory()->create(['role' => $role]);
    $club->members()->attach($staff->id, ['member_role' => 'owner']);

    return $staff->fresh();
}

function tsPlayer(string $name = 'Awa Diallo', int $age = 21, array $profile = []): User
{
    return PlayerProfile::factory()->aged($age)->create([
        'name' => $name, 'position' => 'striker', 'origin_country' => 'SN', 'residence_country' => 'SN', ...$profile,
    ])->user->fresh();
}

function tsNames(array $props): array
{
    return collect($props['search']['players'])->pluck('name')->sort()->values()->all();
}

it('is a built page that explains itself to everyone but verified clubs, and sends them no players', function () {
    tsPlayer();
    $page = collect(json_decode(file_get_contents(base_path('routes/pages.json')), true))->firstWhere('id', 'clubs');
    expect($page['built'])->toBeTrue();

    $cases = [
        [null, 'guest'],
        [tsPlayer('Other Player'), 'player'],
        [User::factory()->create(['role' => 'agent']), 'other'],
        [User::factory()->create(['role' => 'scout']), 'other'],
        [tsStaff(false, 'Pending FC'), 'club_unverified'],
        [User::factory()->create(['role' => 'club']), 'club_unverified'],
    ];
    foreach ($cases as [$user, $mode]) {
        $props = tsProps($this, $user);
        expect($props['mode'])->toBe($mode)
            ->and($props)->not->toHaveKey('search')
            ->and($props)->not->toHaveKey('notes')
            ->and($props)->not->toHaveKey('academy');
    }
    // A suspended member of a verified club gets nothing either.
    $suspended = tsStaff(true, 'Suspended FC');
    $suspended->forceFill(['status' => 'suspended'])->save();
    expect(tsProps($this, $suspended)['mode'])->toBe('other');

    $staff = tsStaff();
    $props = tsProps($this, $staff);
    expect($props['mode'])->toBe('recruiter')->and($props['clubName'])->toBe('FC Test')
        ->and(tsNames($props))->toBe(['Awa Diallo', 'Other Player']);
    // Academies too.
    expect(tsProps($this, tsStaff(true, 'Académie X', 'academy'))['mode'])->toBe('recruiter');
});

it('refuses every recruiter action to guests, players, other roles and unverified clubs', function () {
    $player = tsPlayer();
    $note = ScoutingNote::create(['club_id' => Club::factory()->verified()->create()->id, 'player_user_id' => $player->id, 'rating' => 3, 'body' => 'x']);
    $row = AcademyPlayer::create(['club_id' => $note->club_id, 'name' => 'Kid', 'category' => 'U15', 'goal' => 'Goal']);
    $calls = [
        ['post', route('clubs.shortlist', $player)], ['delete', route('clubs.unshortlist', $player)],
        ['post', route('clubs.invite', $player)], ['post', route('clubs.notes.store')], ['delete', route('clubs.notes.destroy', $note)],
        ['post', route('clubs.academy.store')], ['patch', route('clubs.academy.update', $row)], ['delete', route('clubs.academy.destroy', $row)],
    ];
    foreach ($calls as [$method, $url]) {
        $this->{$method}($url)->assertRedirect(route('login'));
    }
    $suspended = tsStaff(true, 'Suspended FC');
    $suspended->forceFill(['status' => 'suspended'])->save();
    foreach ([$player, User::factory()->create(['role' => 'agent']), tsStaff(false, 'Pending FC'), $suspended] as $user) {
        foreach ($calls as [$method, $url]) {
            $this->actingAs($user)->{$method}($url, ['trial_date' => now()->addDays(10)->toDateString(), 'message' => 'Hi', 'player_id' => $player->id, 'rating' => 5, 'body' => 'x', 'name' => 'A', 'category' => 'U15', 'goal' => 'B', 'progress' => 50])
                ->assertForbidden();
        }
    }
    expect(ClubShortlist::count())->toBe(0)->and(TrialInvitation::count())->toBe(0)->and(ScoutingNote::count())->toBe(1)
        ->and(AcademyPlayer::count())->toBe(1)->and(Conversation::count())->toBe(0);
});

it('lists only players who chose it, with a date of birth, on active player accounts, and no private data', function () {
    $staff = tsStaff();
    $shown = tsPlayer('Shown Player');
    tsPlayer('Hidden Player', 22, ['in_talent_search' => false]);
    tsPlayer('Suspended Player')->forceFill(['status' => 'suspended'])->save();
    tsPlayer('No Birth Date', 20, ['date_of_birth' => null]);
    tsPlayer('Now A Coach')->forceFill(['role' => 'coach'])->save();
    $minor = tsPlayer('Young Player', 16);

    $props = tsProps($this, $staff);
    expect(tsNames($props))->toBe(['Shown Player', 'Young Player']);
    $card = collect($props['search']['players'])->firstWhere('name', 'Shown Player');
    expect($card)->toMatchArray(['id' => $shown->id, 'age' => 21, 'minor' => false, 'country' => 'SN', 'position' => 'striker'])
        ->and($card)->not->toHaveKeys(['email', 'phone', 'date_of_birth', 'user'])
        ->and(json_encode($props['search']))->not->toContain($shown->email)
        ->and(json_encode($props['search']))->not->toContain($shown->playerProfile->date_of_birth->toDateString());
    expect(collect($props['search']['players'])->firstWhere('id', $minor->id))->toMatchArray(['minor' => true, 'age' => 16]);
});

it('filters by position, region, country of origin, sex, video, dual nationality, age and shortlist', function () {
    $staff = tsStaff();
    $club = $staff->clubs()->first();
    tsPlayer('Senegal Striker', 19, ['origin_country' => 'SN', 'position' => 'striker', 'sex' => 'male']);
    $ma = tsPlayer('Morocco Winger', 24, ['origin_country' => 'MA', 'position' => 'winger', 'second_nationality' => 'ES', 'sex' => 'male']);
    $ke = tsPlayer('Kenya Midfielder', 28, ['origin_country' => 'KE', 'position' => 'midfielder', 'sex' => 'female']);
    tsPlayer('French Keeper', 33, ['origin_country' => 'FR', 'position' => 'goalkeeper']);
    Media::factory()->create(['user_id' => $ke->id, 'kind' => 'video']);
    ClubShortlist::create(['club_id' => $club->id, 'player_user_id' => $ma->id]);

    $props = tsProps($this, $staff);
    expect($props['search']['total'])->toBe(4)
        ->and($props['search']['regionCounts'])->toMatchArray(['west_africa' => 1, 'north_africa' => 1, 'east_africa' => 1, 'central_africa' => 0])
        ->and($props['search']['countryCounts'])->toMatchArray(['SN' => 1, 'MA' => 1, 'KE' => 1, 'FR' => 1])
        ->and($props['search']['shortlistCount'])->toBe(1);

    expect(tsNames(tsProps($this, $staff, ['position' => 'winger'])))->toBe(['Morocco Winger'])
        ->and(tsNames(tsProps($this, $staff, ['region' => 'west_africa'])))->toBe(['Senegal Striker'])
        ->and(tsProps($this, $staff, ['region' => 'north_africa'])['search']['countryCounts'])->toBe(['MA' => 1])
        ->and(tsNames(tsProps($this, $staff, ['country' => 'KE'])))->toBe(['Kenya Midfielder'])
        ->and(tsNames(tsProps($this, $staff, ['sex' => 'female'])))->toBe(['Kenya Midfielder'])
        ->and(tsNames(tsProps($this, $staff, ['sex' => 'male'])))->toBe(['Morocco Winger', 'Senegal Striker'])
        ->and(tsNames(tsProps($this, $staff, ['video' => 1])))->toBe(['Kenya Midfielder'])
        ->and(tsNames(tsProps($this, $staff, ['dual' => 1])))->toBe(['Morocco Winger'])
        ->and(tsNames(tsProps($this, $staff, ['shortlist' => 1])))->toBe(['Morocco Winger'])
        // Age from the date of birth: "at most 24" keeps the 24-year-old, not the 28-year-old.
        ->and(tsNames(tsProps($this, $staff, ['max_age' => 24])))->toBe(['Morocco Winger', 'Senegal Striker'])
        ->and(tsNames(tsProps($this, $staff, ['max_age' => 19])))->toBe(['Senegal Striker']);

    // Unknown values are ignored; 30 (the slider's end) means any age.
    $props = tsProps($this, $staff, ['position' => 'head_coach', 'region' => 'mars', 'sex' => 'x', 'max_age' => 30]);
    expect($props['search']['total'])->toBe(4)->and($props['filters'])->toMatchArray(['position' => null, 'region' => null, 'sex' => null, 'max_age' => null]);
});

it('keeps the shortlist private to the club and only for searchable players', function () {
    $staff = tsStaff();
    $colleague = User::factory()->create(['role' => 'club']);
    $staff->clubs()->first()->members()->attach($colleague->id, ['member_role' => 'staff']);
    $other = tsStaff(true, 'Other FC');
    $player = tsPlayer();
    $hidden = tsPlayer('Hidden', 22, ['in_talent_search' => false]);

    $this->actingAs($staff)->post(route('clubs.shortlist', $player))->assertRedirect();
    $this->actingAs($staff)->post(route('clubs.shortlist', $player))->assertRedirect(); // twice: still one row
    $this->actingAs($staff)->post(route('clubs.shortlist', $hidden))->assertNotFound();
    expect(ClubShortlist::count())->toBe(1);

    expect(collect(tsProps($this, $colleague)['search']['players'])->firstWhere('id', $player->id)['shortlisted'])->toBeTrue()
        ->and(collect(tsProps($this, $other)['search']['players'])->firstWhere('id', $player->id)['shortlisted'])->toBeFalse()
        ->and(tsProps($this, $other)['search']['shortlistCount'])->toBe(0);
    // The player sees nothing of it.
    expect(json_encode(tsProps($this, $player)))->not->toContain('shortlist');

    // The player hides their passport: no longer shown or counted, the row stays for the club to remove.
    $player->playerProfile->update(['in_talent_search' => false]);
    expect(tsProps($this, $staff)['search']['shortlistCount'])->toBe(0);
    $this->actingAs($other)->delete(route('clubs.unshortlist', $player))->assertRedirect();
    expect(ClubShortlist::count())->toBe(1);
    $this->actingAs($colleague)->delete(route('clubs.unshortlist', $player))->assertRedirect();
    expect(ClubShortlist::count())->toBe(0);
});

it('invites an adult through Messages, with the trial date as context and a bell', function () {
    $staff = tsStaff();
    $club = $staff->clubs()->first();
    $player = tsPlayer();
    $date = now()->addDays(20)->toDateString();

    $this->actingAs($staff)->post(route('clubs.invite', $player), ['trial_date' => $date, 'message' => "  Hello,\r\n come to our trial.  "])
        ->assertRedirect()->assertSessionHasNoErrors();
    $invitation = TrialInvitation::sole();
    $conversation = Conversation::sole();
    expect($invitation->conversation_id)->toBe($conversation->id)
        ->and($invitation->trial_date->toDateString())->toBe($date)
        ->and($conversation->club_id)->toBe($club->id)
        ->and($conversation->context)->toBeInstanceOf(TrialInvitation::class)
        ->and(Message::sole()->body)->toBe("Hello,\n come to our trial.")
        ->and($player->unreadNotifications()->where('type', NewMessage::TYPE)->count())->toBe(1);

    $card = collect(tsProps($this, $staff)['search']['players'])->firstWhere('id', $player->id);
    expect($card['invited_for'])->toBe($date);

    // Messages shows the invitation and its date to both sides.
    $thread = tsProps($this, $player, ['c' => $conversation->id], 'messages')['thread'];
    expect($thread['context'])->toBe(['type' => 'invitation', 'date' => $date])->and($thread['title'])->toBe('FC Test');

    // Same date twice: refused; another date: a second invitation.
    $this->actingAs($staff)->post(route('clubs.invite', $player), ['trial_date' => $date, 'message' => 'Again'])
        ->assertSessionHasErrors(['invite' => 'clubs.errors.already_invited']);
    $this->actingAs($staff)->post(route('clubs.invite', $player), ['trial_date' => now()->addDays(40)->toDateString(), 'message' => 'Again'])
        ->assertSessionHasNoErrors();
    expect(TrialInvitation::count())->toBe(2);
});

it('validates the trial date and the message', function () {
    $staff = tsStaff();
    $player = tsPlayer();
    $send = fn (array $data) => $this->actingAs($staff)->post(route('clubs.invite', $player), $data);
    $send(['message' => 'Hi'])->assertSessionHasErrors(['trial_date' => 'clubs.errors.date_required']);
    $send(['trial_date' => today()->toDateString(), 'message' => 'Hi'])->assertSessionHasErrors(['trial_date' => 'clubs.errors.date_invalid']);
    $send(['trial_date' => today()->addYears(3)->toDateString(), 'message' => 'Hi'])->assertSessionHasErrors(['trial_date' => 'clubs.errors.date_invalid']);
    $send(['trial_date' => 'soon', 'message' => 'Hi'])->assertSessionHasErrors(['trial_date' => 'clubs.errors.date_invalid']);
    $send(['trial_date' => today()->addDay()->toDateString(), 'message' => '   '])->assertSessionHasErrors(['message' => 'clubs.errors.message_required']);
    $send(['trial_date' => today()->addDay()->toDateString(), 'message' => str_repeat('a', Message::MAX_LENGTH + 1)])->assertSessionHasErrors(['message' => 'clubs.errors.message_invalid']);
    // Players outside the search: 404.
    $hidden = tsPlayer('Hidden', 22, ['in_talent_search' => false]);
    $this->actingAs($staff)->post(route('clubs.invite', $hidden), ['trial_date' => today()->addDay()->toDateString(), 'message' => 'Hi'])->assertNotFound();
    expect(TrialInvitation::count())->toBe(0);
});

it('invites an under-18 only with a consented guardian, who gets a copy and the bell', function () {
    $staff = tsStaff();
    $minor = tsPlayer('Kofi Mensah', 15);
    $data = ['trial_date' => now()->addDays(10)->toDateString(), 'message' => 'Trial invitation'];

    $card = collect(tsProps($this, $staff)['search']['players'])->firstWhere('id', $minor->id);
    expect($card['inviteBlock'])->toBe('messages.errors.guardian_required');
    $this->actingAs($staff)->post(route('clubs.invite', $minor), $data)->assertSessionHasErrors(['invite' => 'messages.errors.guardian_required']);
    expect(TrialInvitation::count())->toBe(0)->and(Conversation::count())->toBe(0);

    // Guardian link without consent: still refused.
    $guardian = User::factory()->create(['role' => 'player']);
    $link = Guardian::create(['guardian_user_id' => $guardian->id, 'minor_user_id' => $minor->id, 'relationship' => 'parent']);
    $this->actingAs($staff)->post(route('clubs.invite', $minor), $data)->assertSessionHasErrors(['invite' => 'messages.errors.guardian_required']);

    $link->update(['consent_at' => now()]);
    expect(collect(tsProps($this, $staff)['search']['players'])->firstWhere('id', $minor->id)['inviteBlock'])->toBeNull();
    $this->actingAs($staff)->post(route('clubs.invite', $minor), $data)->assertSessionHasNoErrors();
    $conversation = Conversation::sole();
    expect($conversation->participants()->where('user_id', $guardian->id)->value('role'))->toBe(ConversationParticipant::GUARDIAN)
        ->and($guardian->unreadNotifications()->where('type', NewMessage::WARD_TYPE)->count())->toBe(1)
        ->and($minor->unreadNotifications()->count())->toBe(1);
});

it('lets only verified clubs invite: an unverified club, or one that lost its verification, cannot', function () {
    $staff = tsStaff();
    $club = $staff->clubs()->first();
    $player = tsPlayer();
    $admin = User::factory()->create();
    $admin->forceFill(['role' => 'admin'])->save();
    $club->unverify($admin);
    $this->actingAs($staff->fresh())->post(route('clubs.invite', $player), ['trial_date' => now()->addDays(5)->toDateString(), 'message' => 'Hi'])
        ->assertForbidden();
    expect(TrialInvitation::count())->toBe(0);
});

it('keeps scouting notes private to the club', function () {
    $staff = tsStaff();
    $other = tsStaff(true, 'Other FC');
    $player = tsPlayer();
    $hidden = tsPlayer('Hidden', 22, ['in_talent_search' => false]);

    $this->actingAs($staff)->post(route('clubs.notes.store'), ['player_id' => $player->id, 'rating' => 4, 'body' => ' Quick feet. '])
        ->assertSessionHasNoErrors();
    $note = ScoutingNote::sole();
    expect($note->body)->toBe('Quick feet.')->and($note->author_id)->toBe($staff->id);

    $props = tsProps($this, $staff);
    expect($props['notes'])->toHaveCount(1)
        ->and($props['notes'][0])->toMatchArray(['player' => 'Awa Diallo', 'rating' => 4, 'body' => 'Quick feet.', 'author' => $staff->name]);
    expect(tsProps($this, $other)['notes'])->toBe([]);
    expect(json_encode(tsProps($this, $player)))->not->toContain('Quick feet');

    // Other clubs can't delete it (404, ids not revealed).
    $this->actingAs($other)->delete(route('clubs.notes.destroy', $note))->assertNotFound();
    expect(ScoutingNote::count())->toBe(1);

    $this->actingAs($staff)->post(route('clubs.notes.store'), ['player_id' => $hidden->id, 'rating' => 4, 'body' => 'x'])
        ->assertSessionHasErrors(['player_id' => 'clubs.errors.player_required']);
    $this->actingAs($staff)->post(route('clubs.notes.store'), ['player_id' => $player->id, 'rating' => 6, 'body' => 'x'])
        ->assertSessionHasErrors(['rating' => 'clubs.errors.rating_invalid']);
    $this->actingAs($staff)->post(route('clubs.notes.store'), ['player_id' => $player->id, 'rating' => 3, 'body' => str_repeat('a', ScoutingNote::MAX_LENGTH + 1)])
        ->assertSessionHasErrors(['body' => 'clubs.errors.note_invalid']);

    $this->actingAs($staff)->delete(route('clubs.notes.destroy', $note))->assertRedirect();
    expect(ScoutingNote::count())->toBe(0);
});

it('removes notes, shortlist rows and invitations about a player who erases the account', function () {
    $staff = tsStaff();
    $player = tsPlayer();
    $this->actingAs($staff)->post(route('clubs.shortlist', $player));
    $this->actingAs($staff)->post(route('clubs.notes.store'), ['player_id' => $player->id, 'rating' => 4, 'body' => 'Note']);
    $this->actingAs($staff)->post(route('clubs.invite', $player), ['trial_date' => now()->addDays(5)->toDateString(), 'message' => 'Hi']);
    expect(ClubShortlist::count() + ScoutingNote::count() + TrialInvitation::count())->toBe(3);

    $player->delete();
    expect(ClubShortlist::count() + ScoutingNote::count() + TrialInvitation::count())->toBe(0);
});

it('keeps the academy tracker private to the club', function () {
    $staff = tsStaff();
    $other = tsStaff(true, 'Other FC');
    $this->actingAs($staff)->post(route('clubs.academy.store'), ['name' => 'Ismaël Bamba', 'category' => 'U17', 'goal' => 'Weaker foot'])
        ->assertSessionHasNoErrors();
    $row = AcademyPlayer::sole();
    expect(tsProps($this, $staff)['academy'])->toBe([['id' => $row->id, 'name' => 'Ismaël Bamba', 'category' => 'U17', 'goal' => 'Weaker foot', 'progress' => 0]])
        ->and(tsProps($this, $other)['academy'])->toBe([]);

    $this->actingAs($staff)->patch(route('clubs.academy.update', $row), ['progress' => 65])->assertSessionHasNoErrors();
    expect($row->fresh()->progress)->toBe(65);
    $this->actingAs($staff)->patch(route('clubs.academy.update', $row), ['progress' => 120])->assertSessionHasErrors(['progress' => 'clubs.errors.progress_invalid']);
    $this->actingAs($other)->patch(route('clubs.academy.update', $row), ['progress' => 5])->assertNotFound();
    $this->actingAs($other)->delete(route('clubs.academy.destroy', $row))->assertNotFound();
    $this->actingAs($staff)->post(route('clubs.academy.store'), ['name' => '', 'category' => 'U99', 'goal' => ''])
        ->assertSessionHasErrors(['name' => 'clubs.errors.name_required', 'category' => 'clubs.errors.category_invalid', 'goal' => 'clubs.errors.goal_required']);

    $this->actingAs($staff)->delete(route('clubs.academy.destroy', $row))->assertRedirect();
    expect(AcademyPlayer::count())->toBe(0);
});

it('lets a player show or hide the passport, on the page and in My passport, with men\'s or women\'s football', function () {
    $player = tsPlayer();
    expect(tsProps($this, $player)['myListing'])->toBe(['hasProfile' => true, 'inSearch' => true, 'hasBirthDate' => true, 'suspended' => false, 'shown' => true]);

    $this->actingAs($player)->put(route('clubs.listing'), ['in_talent_search' => false])->assertRedirect(route('clubs'));
    expect($player->playerProfile()->first()->in_talent_search)->toBeFalse()
        ->and(tsProps($this, tsStaff())['search']['total'])->toBe(0);
    $this->actingAs($player)->put(route('clubs.listing'), ['in_talent_search' => 'maybe'])->assertSessionHasErrors(['in_talent_search' => 'clubs.errors.invalid']);

    $form = ['name' => 'Awa Diallo', 'position' => 'winger', 'sex' => 'female', 'in_talent_search' => true, 'date_of_birth' => $player->playerProfile->date_of_birth->toDateString()];
    $this->actingAs($player)->put(route('passport.update'), $form)->assertSessionHasNoErrors();
    $p = $player->playerProfile()->first();
    expect($p->sex)->toBe('female')->and($p->in_talent_search)->toBeTrue();
    expect(tsProps($this, $player->fresh(), [], 'passport')['profile'])->toMatchArray(['sex' => 'female', 'in_talent_search' => true]);
    $this->actingAs($player)->put(route('passport.update'), [...$form, 'sex' => 'other'])->assertSessionHasErrors(['sex' => 'passport.errors.invalid_choice']);

    // Without a date of birth: never shown, whatever the choice; the page says why.
    $noDob = tsPlayer('No Dob', 20, ['date_of_birth' => null]);
    expect(tsProps($this, $noDob)['myListing'])->toMatchArray(['inSearch' => true, 'hasBirthDate' => false, 'shown' => false]);
    $this->actingAs(User::factory()->create(['role' => 'player']))->put(route('clubs.listing'), ['in_talent_search' => true])
        ->assertSessionHasErrors(['in_talent_search' => 'clubs.errors.no_profile']);
    $this->actingAs(tsStaff())->put(route('clubs.listing'), ['in_talent_search' => true])->assertForbidden();
});

it('only links videos the club may watch, never public links to a minor\'s media', function () {
    $staff = tsStaff();
    $adult = tsPlayer();
    $minor = tsPlayer('Young', 16);
    Media::factory()->create(['user_id' => $adult->id, 'kind' => 'video', 'visibility' => 'verified_clubs', 'title' => 'Highlights']);
    $minorVideo = Media::factory()->create(['user_id' => $minor->id, 'kind' => 'video', 'visibility' => 'public']);
    expect($minorVideo->fresh()->visibility)->toBe('verified_clubs');

    $cards = collect(tsProps($this, $staff)['search']['players'])->keyBy('id');
    expect($cards[$adult->id]['has_video'])->toBeTrue()->and($cards[$minor->id]['has_video'])->toBeTrue();
    // The link (when the video driver serves one) is bound to the viewer: a guest can't use the club's link.
    $url = $cards[$adult->id]['video']['url'] ?? null;
    if ($url) {
        $this->app['auth']->forgetGuards();
        $this->get($url)->assertForbidden();
    }
});

it('seeds the demo talent search once and keeps the club\'s later changes', function () {
    $this->seed(DemoSeeder::class);
    $club = User::where('email', 'club@example.com')->first();
    $props = tsProps($this, $club);
    $names = collect($props['search']['players'])->pluck('name');
    expect($names)->toContain('Aïcha Koné', 'Youssef El Idrissi', 'Tendai Moyo', 'Yaya Kouamé')
        ->and($props['search']['shortlistCount'])->toBe(2)
        ->and($props['notes'])->toHaveCount(2)
        ->and($props['academy'])->toHaveCount(3)
        ->and(TrialInvitation::count())->toBe(1)
        ->and(AuditLog::where('action', DemoSeeder::TALENT_SEEDED_ACTION)->count())->toBe(1)
        ->and(collect($props['search']['players'])->firstWhere('name', 'Aïcha Koné'))->toMatchArray(['sex' => 'female', 'second_nationality' => 'FR', 'shortlisted' => true]);

    ScoutingNote::query()->get()->each->delete();
    AcademyPlayer::first()->delete();
    $this->seed(DemoSeeder::class);
    expect(ScoutingNote::count())->toBe(0)->and(AcademyPlayer::count())->toBe(2)->and(TrialInvitation::count())->toBe(1)
        ->and(AuditLog::where('action', DemoSeeder::TALENT_SEEDED_ACTION)->count())->toBe(1);
});
