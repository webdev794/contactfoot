<?php

use App\Exceptions\ScholarshipRefused;
use App\Models\AuditLog;
use App\Models\Club;
use App\Models\PlayerProfile;
use App\Models\Scholarship;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Inertia\Testing\AssertableInertia as Assert;

// My space › Scholarships for clubs and academies (2026-12-23): a member of a verified club posts, edits, closes and
// reopens the club's own scholarships; players see them with the club's name and track them; the club sees how many
// players track each one, never who.

/** @return array{0: Club, 1: User} a club (verified or pending) and its member (role club or academy) */
function csClub(bool $verified = true, string $role = 'club'): array
{
    $club = $verified ? Club::factory()->verified()->create() : Club::factory()->create();
    $member = User::factory()->role($role)->create();
    $club->members()->attach($member->id, ['member_role' => 'owner']);

    return [$club, $member];
}

function csFields(array $overrides = []): array
{
    return $overrides + [
        'institution' => 'Maple Crest University', 'level' => 'u_sports', 'funding' => 'full',
        'deadline' => today()->addMonths(3)->toDateString(), 'age_min' => 18, 'age_max' => 22,
        'description' => 'One full scholarship (tuition, housing and meals) for a goalkeeper.',
        'how_to_apply' => "Apply on the university's official website and name our club.",
    ];
}

function csPost(User $member, Club $club, array $overrides = []): Scholarship
{
    return Scholarship::post($member, csFields($overrides) + ['club_id' => $club->id, 'free_declared' => true]);
}

function csPlayer(int $age = 20): User
{
    return PlayerProfile::factory()->aged($age)->create(['position' => 'striker'])->user->fresh();
}

it('lets a member of a verified club post a scholarship, listed at once with the club name', function () {
    [$club, $member] = csClub();
    $this->actingAs($member)->get(route('scholarships'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->where('mode', 'club')
        ->where('club.block', null)
        ->where('club.clubs.0.id', $club->id)
        ->where('club.clubs.0.verified', true)
        ->where('club.posted', [])
        ->where('options.levels.4', ['code' => 'u_sports', 'country' => 'CA']));

    $this->actingAs($member)->post(route('scholarships.posted.store'), csFields(['institution' => "  Maple\u{202E} Crest   University "]) + ['club_id' => $club->id, 'free_declared' => true])
        ->assertSessionHasNoErrors();

    $s = Scholarship::sole();
    expect($s->club_id)->toBe($club->id)
        ->and($s->institution)->toBe('Maple Crest University') // invisible characters out, spaces as one
        ->and($s->country)->toBe('CA') // from the level (U Sports)
        ->and($s->free_declared)->toBeTrue()
        ->and($s->is_demo)->toBeFalse()
        ->and($s->closed_at)->toBeNull()
        ->and($s->isOpen())->toBeTrue();
    $audit = AuditLog::where('action', 'scholarship.posted')->sole();
    expect($audit->actor_id)->toBe($member->id)->and($audit->target_id)->toBe($s->id)
        ->and($audit->meta)->toMatchArray(['by' => 'club', 'free_declared' => true]);

    // The club's own list.
    $this->actingAs($member)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p
        ->has('club.posted', 1)
        ->where('club.posted.0.state', 'open')
        ->where('club.posted.0.trackers', 0)
        ->where('club.posted.0.can_edit', true)
        ->where('club.posted.0.can_close', true)
        ->where('club.posted.0.can_reopen', false));

    // Players and guests see it under Open scholarships with the club's name and its texts.
    $player = csPlayer();
    $this->actingAs($player)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p
        ->where('mode', 'player')
        ->where('club', null)
        ->has('scholarships', 1)
        ->where('scholarships.0.club', $club->name)
        ->where('scholarships.0.country', 'CA')
        ->where('scholarships.0.about', $s->description)
        ->where('scholarships.0.how_to_apply', $s->how_to_apply)
        ->where('scholarships.0.is_demo', false)
        ->where('scholarships.0.block', null));
});

it('lets academies post too, only for their own club', function () {
    [$academy, $member] = csClub(true, 'academy');
    $other = Club::factory()->verified()->create();
    $this->actingAs($member)->post(route('scholarships.posted.store'), csFields() + ['club_id' => $other->id, 'free_declared' => true])
        ->assertSessionHasErrors(['club_id' => 'scholarships.errors.invalid']);
    $this->actingAs($member)->post(route('scholarships.posted.store'), csFields() + ['club_id' => $academy->id, 'free_declared' => true])
        ->assertSessionHasNoErrors();
    expect(Scholarship::sole()->club_id)->toBe($academy->id);
});

it('explains why an unverified, suspended or club-less account cannot post, and refuses every other role', function () {
    // Guests are sent to sign in.
    $this->post(route('scholarships.posted.store'), csFields())->assertRedirect(route('login'));

    [$pending, $pendingMember] = csClub(false);
    $this->actingAs($pendingMember)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p
        ->where('mode', 'club')->where('club.block', 'club_not_verified')->where('club.clubs.0.verified', false));
    $this->actingAs($pendingMember)->post(route('scholarships.posted.store'), csFields() + ['club_id' => $pending->id, 'free_declared' => true])
        ->assertSessionHasErrors(['scholarship' => 'scholarships.errors.club_not_verified']);

    $lonely = User::factory()->club()->create();
    $this->actingAs($lonely)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p->where('club.block', 'no_club')->where('club.clubs', []));
    $this->actingAs($lonely)->post(route('scholarships.posted.store'), csFields() + ['club_id' => $pending->id, 'free_declared' => true])
        ->assertSessionHasErrors(['club_id' => 'scholarships.errors.invalid']);

    // Suspended: refused the way Apply and Messages refuse it.
    [$club, $member] = csClub();
    $member->forceFill(['status' => 'suspended'])->save();
    $this->actingAs($member)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p->where('club.block', 'suspended'));
    $this->actingAs($member)->post(route('scholarships.posted.store'), csFields() + ['club_id' => $club->id, 'free_declared' => true])
        ->assertSessionHasErrors(['scholarship' => 'scholarships.errors.suspended']);

    // Players, other roles and admins: no club panel, and the posting routes answer 403.
    foreach ([csPlayer(), User::factory()->coach()->create(), User::factory()->role('agent')->create(), User::factory()->admin()->create()] as $user) {
        $this->actingAs($user)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p->where('club', null));
        $this->actingAs($user)->post(route('scholarships.posted.store'), csFields() + ['club_id' => $club->id, 'free_declared' => true])->assertForbidden();
    }
    expect(Scholarship::count())->toBe(0);
});

it('checks the form: required fields, codes, a deadline within a year, ages and lengths', function () {
    [$club, $member] = csClub();
    $post = fn (array $data) => $this->actingAs($member)->post(route('scholarships.posted.store'), $data);

    $post(['club_id' => $club->id, 'institution' => '', 'level' => '', 'funding' => '', 'deadline' => '', 'how_to_apply' => ''])
        ->assertSessionHasErrors([
            'institution' => 'scholarships.errors.institution_required', 'level' => 'scholarships.errors.level_required',
            'funding' => 'scholarships.errors.funding_required', 'deadline' => 'scholarships.errors.deadline_required',
            'how_to_apply' => 'scholarships.errors.how_to_apply_required', 'free_declared' => 'scholarships.errors.free_required',
        ]);
    $post(csFields(['level' => 'ncaa_d3', 'funding' => 'half', 'deadline' => today()->addYear()->addDay()->toDateString(), 'age_min' => 12,
        'age_max' => 40, 'institution' => str_repeat('a', 121), 'description' => str_repeat('b', 501), 'how_to_apply' => str_repeat('c', 301)])
        + ['club_id' => $club->id, 'free_declared' => true])
        ->assertSessionHasErrors([
            'level' => 'scholarships.errors.level_required', 'funding' => 'scholarships.errors.funding_required',
            'deadline' => 'scholarships.errors.club_deadline', 'age_min' => 'scholarships.errors.age_range', 'age_max' => 'scholarships.errors.age_range',
            'institution' => 'scholarships.errors.institution_invalid', 'description' => 'scholarships.errors.too_long', 'how_to_apply' => 'scholarships.errors.too_long',
        ]);
    $post(csFields(['deadline' => today()->subDay()->toDateString(), 'age_min' => 22, 'age_max' => 18]) + ['club_id' => $club->id, 'free_declared' => true])
        ->assertSessionHasErrors(['deadline' => 'scholarships.errors.club_deadline', 'age_max' => 'scholarships.errors.age_range']);
    // Only invisible characters (direction isolates, which the request's trimming keeps): as empty.
    $post(csFields(['institution' => "\u{200B}\u{2066}", 'how_to_apply' => "\u{2066}\u{2069}"]) + ['club_id' => $club->id, 'free_declared' => true])
        ->assertSessionHasErrors(['institution' => 'scholarships.errors.institution_required', 'how_to_apply' => 'scholarships.errors.how_to_apply_required']);
    expect(Scholarship::count())->toBe(0);

    // A maximum age alone ("up to 20"), no description: fine.
    $post(csFields(['age_min' => null, 'age_max' => 20, 'description' => '']) + ['club_id' => $club->id, 'free_declared' => true])->assertSessionHasNoErrors();
    expect(Scholarship::sole())->age_min->toBeNull()->age_max->toBe(20)->description->toBeNull();
});

it('refuses texts asking for money, promising a visa, or giving an outside contact, under their field', function () {
    [$club, $member] = csClub();
    $post = fn (array $o) => $this->actingAs($member)->post(route('scholarships.posted.store'), csFields($o) + ['club_id' => $club->id, 'free_declared' => true]);

    $post(['description' => 'Pay a 200 USD placement fee to our academy to get the scholarship.'])->assertSessionHasErrors(['description' => 'scholarships.errors.asks_for_money']);
    $post(['description' => 'Covers tuition fees, housing and meals.'])->assertSessionHasErrors(['description' => 'scholarships.errors.asks_for_money']);
    $post(['description' => 'Visa guaranteed for every player.'])->assertSessionHasErrors(['description' => 'scholarships.errors.guarantee']);
    $post(['how_to_apply' => 'Contact us on WhatsApp +225 07 00 00 00 00'])->assertSessionHasErrors(['how_to_apply' => 'scholarships.errors.outside_contact']);
    $post(['how_to_apply' => 'Apply at www.maplecrest.edu/athletics'])->assertSessionHasErrors(['how_to_apply' => 'scholarships.errors.outside_contact']);
    $post(['institution' => 'Maple Crest University, call +1 555 0100 200'])->assertSessionHasErrors(['institution' => 'scholarships.errors.outside_contact']);
    expect(Scholarship::count())->toBe(0);

    // The model refuses them too, whatever the way in: texts, no declaration, a club not verified.
    $row = fn (array $o) => csFields($o) + ['club_id' => $club->id, 'country' => 'CA', 'free_declared' => true];
    expect(fn () => Scholarship::create($row(['description' => 'Pay a 200 USD placement fee to our academy to get the scholarship.'])))
        ->toThrow(fn (ScholarshipRefused $e) => expect($e->reason)->toBe('asks_for_money'));
    expect(fn () => Scholarship::create(['free_declared' => false] + $row([])))
        ->toThrow(fn (ScholarshipRefused $e) => expect($e->reason)->toBe('free_required'));
    $pending = Club::factory()->create();
    expect(fn () => Scholarship::create(['club_id' => $pending->id] + $row([])))
        ->toThrow(fn (ScholarshipRefused $e) => expect($e->reason)->toBe('club_not_verified'));
    expect(Scholarship::count())->toBe(0);
});

it('refuses a guarantee with words between, a bare .edu address and "OM me" + an amount, and keeps an honest denial (B234)', function () {
    [$club, $member] = csClub();
    $post = fn (array $o) => $this->actingAs($member)->post(route('scholarships.posted.store'), csFields($o) + ['club_id' => $club->id, 'free_declared' => true]);

    $post(['how_to_apply' => 'Guaranteed pro contract after one season.'])->assertSessionHasErrors(['how_to_apply' => 'scholarships.errors.guarantee']);
    $post(['description' => 'Visado de estudiante garantizado.'])->assertSessionHasErrors(['description' => 'scholarships.errors.guarantee']);
    $post(['description' => 'Garantiertes Studentenvisum.'])->assertSessionHasErrors(['description' => 'scholarships.errors.guarantee']);
    $post(['how_to_apply' => 'Apply at maplecrest.edu'])->assertSessionHasErrors(['how_to_apply' => 'scholarships.errors.outside_contact']);
    $post(['institution' => 'maplecrest.edu'])->assertSessionHasErrors(['institution' => 'scholarships.errors.outside_contact']);
    $post(['description' => 'OM me 20 000 F before the trial.'])->assertSessionHasErrors(['description' => 'scholarships.errors.asks_for_money']);
    expect(Scholarship::count())->toBe(0);

    // Saying that nothing is guaranteed is no promise (en, fr, es).
    $post(['description' => 'One study place for a goalkeeper. No contract is guaranteed.'])->assertSessionHasNoErrors();
    $post(['description' => 'Une place d\'études. Pas de contrat garanti.'])->assertSessionHasNoErrors();
    $post(['description' => 'Una plaza de estudios. Ningún contrato está garantizado.'])->assertSessionHasNoErrors();
    expect(Scholarship::count())->toBe(3);
});

it('keeps the line breaks and joiners typed in "About" and "How to apply"; only direction characters go (B233)', function () {
    [$club, $member] = csClub();
    $about = "One full scholarship for a goalkeeper.\nHousing for the family 👨\u{200D}👩\u{200D}👧 nearby.";
    $steps = "1. Apply on the university website.\n2. Name our club in the athletics form.\n3. Wait for the coach.";
    $this->actingAs($member)->post(route('scholarships.posted.store'), csFields([
        'institution' => "Maple\nCrest   University",
        'description' => $about,
        'how_to_apply' => "1. Apply on the university website.\r\n2. Name our club in the \u{202E}athletics\u{202C} form.\n3. Wait for the coach.",
    ]) + ['club_id' => $club->id, 'free_declared' => true])->assertSessionHasNoErrors();

    $s = Scholarship::sole();
    expect($s->description)->toBe($about)
        ->and($s->how_to_apply)->toBe($steps)
        ->and($s->institution)->toBe('Maple Crest University'); // the name stays one line
    // Players see them as typed, and the club's edit form gets them back as typed.
    $this->actingAs(csPlayer())->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p
        ->where('scholarships.0.about', $about)->where('scholarships.0.how_to_apply', $steps));
    $this->actingAs($member)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p
        ->where('club.posted.0.description', $about)->where('club.posted.0.how_to_apply', $steps));
    // The details show the line breaks.
    expect(substr_count(file_get_contents(resource_path('js/pages/scholarships/index.tsx')), 'whitespace-pre-line'))->toBe(2);

    // Editing keeps them too; a text with nothing visible is still empty.
    $edited = "Step one.\n\nStep two.";
    $this->actingAs($member)->put(route('scholarships.posted.update', $s), csFields(['description' => $about, 'how_to_apply' => $edited]))
        ->assertSessionHasNoErrors();
    expect($s->fresh()->how_to_apply)->toBe($edited);
    $this->actingAs($member)->put(route('scholarships.posted.update', $s), csFields(['how_to_apply' => "\u{2060}\u{2066}\n\u{2069}"]))
        ->assertSessionHasErrors(['how_to_apply' => 'scholarships.errors.how_to_apply_required']);
    expect($s->fresh()->how_to_apply)->toBe($edited);
});

it('keeps a long word in a club\'s texts inside the page on a phone (B232)', function () {
    $page = file_get_contents(resource_path('js/pages/scholarships/index.tsx'));
    // Below lg one column that may shrink (an implicit column grows to the longest word), and the typed texts (university,
    // club, About, How to apply) break anywhere: "break-words" does not lower their min-content width.
    expect($page)->toContain('grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,400px)]')
        ->toContain('noValidate className="grid grid-cols-1 gap-3 sm:grid-cols-2"') // the club's form
        ->not->toContain('break-words')
        // 8: the Report dialog's university and club line too (decisions.md 2026-12-29).
        ->and(substr_count($page, '[overflow-wrap:anywhere]'))->toBe(8);
});

it("lets the club edit its scholarship (audit with the changed fields), never another club's or a Contactfoot one", function () {
    [$club, $member] = csClub();
    $s = csPost($member, $club);
    $edit = csFields(['funding' => 'partial', 'level' => 'naia', 'age_min' => null, 'age_max' => 20]);
    $this->actingAs($member)->put(route('scholarships.posted.update', $s), $edit)->assertSessionHasNoErrors();
    $s->refresh();
    expect($s->funding)->toBe('partial')->and($s->level)->toBe('naia')->and($s->country)->toBe('US')
        ->and($s->age_min)->toBeNull()->and($s->age_max)->toBe(20);
    expect(AuditLog::where('action', 'scholarship.edited')->sole()->meta['fields'])
        ->toEqualCanonicalizing(['funding', 'level', 'country', 'age_min', 'age_max']);

    // Nothing changed: no audit row. Texts are checked on every edit.
    $this->actingAs($member)->put(route('scholarships.posted.update', $s), $edit)->assertSessionHasNoErrors();
    $this->actingAs($member)->put(route('scholarships.posted.update', $s), csFields(['how_to_apply' => 'Email coach@maplecrest.edu']))
        ->assertSessionHasErrors(['how_to_apply' => 'scholarships.errors.outside_contact']);
    expect(AuditLog::where('action', 'scholarship.edited')->count())->toBe(1);

    // Another club's scholarship and the ones Contactfoot lists answer 404 (ids not revealed).
    [, $otherMember] = csClub();
    $this->actingAs($otherMember)->put(route('scholarships.posted.update', $s), csFields())->assertNotFound();
    $this->actingAs($otherMember)->post(route('scholarships.posted.close', $s))->assertNotFound();
    $this->actingAs($otherMember)->post(route('scholarships.posted.reopen', $s))->assertNotFound();
    $listed = Scholarship::create(['institution' => 'Lakeshore State University', 'country' => 'US', 'level' => 'ncaa_d2',
        'funding' => 'partial', 'deadline' => today()->addMonth()->toDateString()]);
    $this->actingAs($member)->put(route('scholarships.posted.update', $listed), csFields())->assertNotFound();
    $this->actingAs($member)->post(route('scholarships.posted.close', $listed))->assertNotFound();
    expect($s->fresh()->funding)->toBe('partial')->and($s->fresh()->closed_at)->toBeNull()->and($listed->fresh()->closed_at)->toBeNull();

    // A club no longer verified: no edits (it can still close).
    $club->forceFill(['verification_status' => 'rejected'])->save();
    $this->actingAs($member)->put(route('scholarships.posted.update', $s), csFields(['funding' => 'full']))
        ->assertSessionHasErrors(['scholarship' => 'scholarships.errors.club_not_verified']);
    $this->actingAs($member)->post(route('scholarships.posted.close', $s))->assertSessionHasNoErrors();
    expect($s->fresh()->closed_at)->not->toBeNull();
});

it('closes and reopens a scholarship: it leaves the list and trackers keep their line, "Closed by the club"', function () {
    [$club, $member] = csClub();
    $s = csPost($member, $club);
    $player = csPlayer(20);
    $this->actingAs($player)->post(route('scholarships.track', $s))->assertSessionHasNoErrors();

    $this->actingAs($member)->post(route('scholarships.posted.close', $s))->assertSessionHasNoErrors();
    expect($s->fresh()->closed_at)->not->toBeNull()->and(Scholarship::publiclyVisible()->count())->toBe(0)
        ->and(AuditLog::where('action', 'scholarship.closed')->where('actor_id', $member->id)->where('target_id', $s->id)->exists())->toBeTrue();
    $this->actingAs($member)->post(route('scholarships.posted.close', $s))->assertSessionHasErrors(['scholarship' => 'scholarships.errors.already_closed']);

    $this->actingAs($player)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p
        ->has('scholarships', 0)
        ->where('applications.0.scholarship_id', $s->id)
        ->where('applications.0.state', 'closed'));
    $this->actingAs(csPlayer(21))->post(route('scholarships.track', $s))->assertSessionHasErrors(['scholarship' => 'scholarships.errors.scholarship_closed']);
    $this->actingAs($member)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p
        ->where('club.posted.0.state', 'closed')
        ->where('club.posted.0.closed_on', today()->toDateString())
        ->where('club.posted.0.trackers', 1)
        ->where('club.posted.0.can_close', false)
        ->where('club.posted.0.can_reopen', true));

    $this->actingAs($member)->post(route('scholarships.posted.reopen', $s))->assertSessionHasNoErrors();
    expect($s->fresh()->closed_at)->toBeNull()->and(Scholarship::publiclyVisible()->count())->toBe(1)
        ->and(AuditLog::where('action', 'scholarship.reopened')->where('actor_id', $member->id)->exists())->toBeTrue();
    $this->actingAs($member)->post(route('scholarships.posted.reopen', $s))->assertSessionHasErrors(['scholarship' => 'scholarships.errors.not_closed']);
    $this->actingAs($player)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p
        ->where('applications.0.state', null)->where('scholarships.0.tracked', true));
    expect(Scholarship::count())->toBe(1); // never deleted
});

it('reopens only while the club is verified and the deadline is ahead', function () {
    [$club, $member] = csClub();
    $s = csPost($member, $club, ['deadline' => today()->addDays(5)->toDateString()]);
    $s->closeByClub($member);
    $this->travel(10)->days();

    $this->actingAs($member)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p
        ->where('club.posted.0.state', 'closed')->where('club.posted.0.can_reopen', false)->where('club.posted.0.can_edit', true));
    $this->actingAs($member)->post(route('scholarships.posted.reopen', $s))->assertSessionHasErrors(['scholarship' => 'scholarships.errors.deadline_passed']);

    // A new deadline keeps it closed; then it reopens, once the club is verified.
    $this->actingAs($member)->put(route('scholarships.posted.update', $s), csFields(['deadline' => today()->addMonth()->toDateString()]))->assertSessionHasNoErrors();
    expect($s->fresh()->closed_at)->not->toBeNull();
    $club->forceFill(['verification_status' => 'rejected'])->save();
    $this->actingAs($member)->post(route('scholarships.posted.reopen', $s))->assertSessionHasErrors(['scholarship' => 'scholarships.errors.club_not_verified']);
    $club->forceFill(['verification_status' => 'verified'])->save();
    $this->actingAs($member)->post(route('scholarships.posted.reopen', $s))->assertSessionHasNoErrors();
    expect($s->fresh()->isOpen())->toBeTrue();
});

it('lists at most 20 open scholarships per club', function () {
    [$club, $member] = csClub();
    for ($i = 0; $i < Scholarship::MAX_OPEN_PER_CLUB; $i++) {
        $last = csPost($member, $club, ['institution' => "University $i"]);
    }
    $more = csFields(['institution' => 'One more']) + ['club_id' => $club->id, 'free_declared' => true];
    $this->actingAs($member)->post(route('scholarships.posted.store'), $more)->assertSessionHasErrors(['scholarship' => 'scholarships.errors.too_many_open']);

    $last->closeByClub($member);
    $this->actingAs($member)->post(route('scholarships.posted.store'), $more)->assertSessionHasNoErrors();
    $this->actingAs($member)->post(route('scholarships.posted.reopen', $last))->assertSessionHasErrors(['scholarship' => 'scholarships.errors.too_many_open']);
});

it('shows the club how many players track each scholarship, never who', function () {
    [$club, $member] = csClub();
    $s = csPost($member, $club);
    $a = csPlayer(19);
    $b = csPlayer(21);
    foreach ([$a, $b] as $player) {
        $this->actingAs($player)->post(route('scholarships.track', $s))->assertSessionHasNoErrors();
    }

    $response = $this->actingAs($member)->get(route('scholarships'));
    $response->assertInertia(fn (Assert $p) => $p->where('club.posted.0.trackers', 2)->where('applications', []));
    $props = json_encode($response->viewData('page')['props']);
    expect($props)->not->toContain($a->name)->not->toContain($b->name)->not->toContain($a->email)->not->toContain($b->email);
});

it('marks tracked lines whose scholarship left the list, and reminds near the deadline', function () {
    [$club, $member] = csClub();
    $s = csPost($member, $club, ['deadline' => today()->addDays(10)->toDateString()]);
    $player = csPlayer(20);
    $this->actingAs($player)->post(route('scholarships.track', $s));
    $this->actingAs($player)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p
        ->where('applications.0.days_left', 10)->where('applications.0.state', null)->where('applications.0.status', 'to_prepare')
        ->where('options.remindDays', Scholarship::REMIND_DAYS));

    // The club loses its verification: hidden (checked at read time), back once verified again.
    $club->forceFill(['verification_status' => 'rejected'])->save();
    $this->actingAs($player)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p->has('scholarships', 0)->where('applications.0.state', 'unlisted'));
    $this->actingAs($member)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p
        ->where('club.block', 'club_not_verified')->where('club.posted.0.state', 'unlisted')
        ->where('club.posted.0.can_edit', false)->where('club.posted.0.can_close', true));
    $club->forceFill(['verification_status' => 'verified'])->save();
    $this->actingAs($player)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p->has('scholarships', 1)->where('applications.0.state', null));

    $this->travel(11)->days();
    $this->actingAs($player)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p
        ->has('scholarships', 0)->where('applications.0.state', 'passed')->where('applications.0.days_left', -1));
    $this->actingAs($member)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p->where('club.posted.0.state', 'expired'));
});

it("puts the club's scholarships in its members' data export and keeps them when a member erases the account", function () {
    [$club, $member] = csClub();
    $s = csPost($member, $club);
    $player = csPlayer();
    $this->actingAs($player)->post(route('scholarships.track', $s));

    $export = $this->actingAs($member)->getJson(route('account.export'))->assertOk()->json('club_scholarships');
    expect($export)->toHaveCount(1)
        ->and($export[0])->toMatchArray(['club' => $club->name, 'institution' => 'Maple Crest University', 'level' => 'u_sports',
            'funding' => 'full', 'how_to_apply' => $s->how_to_apply, 'closed_at' => null])
        ->and(json_encode($export))->not->toContain($player->name);
    expect($this->actingAs($player)->getJson(route('account.export'))->json('club_scholarships'))->toBe([]);

    $member->delete();
    expect($s->fresh())->not->toBeNull()->and($s->fresh()->club_id)->toBe($club->id)
        ->and($s->trackers()->count())->toBe(1);
});

it('seeds the two club demo scholarships once, tracked by two demo players, and never brings back a closed one', function () {
    $this->seed(DemoSeeder::class);
    $maple = Scholarship::where('institution', 'Maple Crest University')->sole();
    $silver = Scholarship::where('institution', 'Silver Pine College')->sole();
    expect($maple->club->name)->toBe('FC Rivière-Nord')->and($maple->is_demo)->toBeTrue()->and($maple->isOpen())->toBeTrue()
        ->and($maple->deadline->gte(today()->addDays(180)))->toBeTrue()
        ->and($silver->club->name)->toBe('Académie Horizon')->and($silver->is_demo)->toBeTrue()->and($silver->isOpen())->toBeTrue()
        ->and($maple->trackers()->count())->toBe(2)->and($silver->trackers()->count())->toBe(0)
        ->and(AuditLog::where('action', DemoSeeder::CLUB_SCHOLARSHIPS_SEEDED_ACTION)->count())->toBe(1);

    $clubUser = User::firstWhere('email', 'club@example.com');
    $this->actingAs($clubUser)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p
        ->where('club.block', null)->has('club.posted', 1)->where('club.posted.0.institution', 'Maple Crest University')
        ->where('club.posted.0.trackers', 2)->where('club.posted.0.is_demo', true));
    $academy = User::firstWhere('email', 'academy@example.com');
    $this->actingAs($academy)->get(route('scholarships'))->assertInertia(fn (Assert $p) => $p
        ->where('club.block', null)->where('club.posted.0.institution', 'Silver Pine College'));

    $maple->closeByClub($clubUser);
    $this->seed(DemoSeeder::class);
    expect(Scholarship::where('institution', 'Maple Crest University')->count())->toBe(1)
        ->and($maple->fresh()->closed_at)->not->toBeNull()
        ->and(AuditLog::where('action', DemoSeeder::CLUB_SCHOLARSHIPS_SEEDED_ACTION)->count())->toBe(1);
});
