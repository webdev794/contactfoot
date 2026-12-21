<?php

use App\Models\AuditLog;
use App\Models\Club;
use App\Models\CoachProfile;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Guardian;
use App\Models\GuardianInvitation;
use App\Models\PhotographerProfile;
use App\Models\PlayerProfile;
use App\Models\Report;
use App\Models\SponsorProfile;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpKernel\Exception\HttpException;

// Guardian link (Q20): the child names a parent or guardian by email, the guardian accepts from their own account,
// the link counts only while the child is under 18 and both accounts are active, either side ends it, reports hold it.

function glChild(int $age = 15, string $name = 'Kofi Mensah'): User
{
    $user = PlayerProfile::factory()->aged($age)->create(['name' => $name, 'position' => 'winger'])->user;
    $user->forceFill(['name' => $name])->save();

    return $user->fresh();
}

/** An adult account as guardians sign up (Q10): a player without a passport. */
function glParent(string $email = 'akosua@example.org', string $name = 'Akosua Mensah'): User
{
    return User::factory()->create(['role' => 'player', 'email' => $email, 'name' => $name]);
}

function glProps($test, User $user, string $route = 'passport', array $query = []): array
{
    $out = null;
    $test->actingAs($user)->get(route($route, $query))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $out = $p->toArray()['props'];
        });

    return $out;
}

/** Child invites, parent accepts through the site: the link as it is really made. */
function glLink($test, User $child, User $parent): Guardian
{
    $test->actingAs($child)->post(route('guardian.invite'), ['email' => $parent->email])->assertSessionHasNoErrors();
    $invitation = GuardianInvitation::where('minor_user_id', $child->id)->latest('id')->firstOrFail();
    $test->actingAs($parent)->post(route('guardian.accept', $invitation), ['confirm' => true])->assertSessionHasNoErrors();

    return Guardian::where('minor_user_id', $child->id)->where('guardian_user_id', $parent->id)->firstOrFail();
}

/** Resets the guardian-invites limiter counters (array cache in tests) inside a long test. */
function glUnthrottle(): void
{
    cache()->flush();
}

it('answers a child the same way whether or not an account has the email, and rings only the existing account', function () {
    $child = glChild();
    $parent = glParent();

    $a = $this->actingAs($child)->from(route('passport'))->post(route('guardian.invite'), ['email' => ' AKOSUA@example.org ']);
    $b = $this->actingAs($child)->from(route('passport'))->post(route('guardian.invite'), ['email' => 'nobody-yet@example.org']);
    $a->assertRedirect(route('passport'))->assertSessionHasNoErrors();
    $b->assertRedirect(route('passport'))->assertSessionHasNoErrors();
    expect($a->headers->get('Location'))->toBe($b->headers->get('Location'));

    // Both wait, and the child sees both as "waiting", with no hint about accounts.
    $sent = glProps($this, $child)['guardianPanel']['sent'];
    expect(collect($sent)->pluck('email')->all())->toBe(['akosua@example.org', 'nobody-yet@example.org'])
        ->and(collect($sent)->pluck('declined')->unique()->all())->toBe([false])
        ->and(array_keys($sent[0]))->toBe(array_keys($sent[1]));
    expect(Guardian::count())->toBe(0)->and($child->hasLinkedGuardian())->toBeFalse();

    expect($parent->notifications()->pluck('type')->all())->toBe(['notifications.guardian_invited'])
        ->and($parent->notifications()->first()->data['params'])->toBe(['name' => 'Kofi Mensah']);
    expect(AuditLog::where('action', 'guardian.invited')->count())->toBe(2)
        ->and(AuditLog::where('action', 'guardian.invited')->get()->every(fn ($l) => $l->meta === null))->toBeTrue();
});

it('lets only an under-18 with a date of birth ask, never for themselves, twice, or too many', function () {
    $adult = glChild(20);
    $noDob = PlayerProfile::factory()->create(['date_of_birth' => null])->user->fresh();
    $agent = User::factory()->create(['role' => 'agent']);
    $child = glChild();
    $minorCoach = CoachProfile::factory()->create(['date_of_birth' => now()->subYears(17)->toDateString()])->user->fresh();

    $this->actingAs($adult)->post(route('guardian.invite'), ['email' => 'p@example.org'])->assertSessionHasErrors(['email' => 'guardian.errors.adult']);
    $this->actingAs($noDob)->post(route('guardian.invite'), ['email' => 'p@example.org'])->assertSessionHasErrors(['email' => 'guardian.errors.date_of_birth_required']);
    $this->actingAs($agent)->post(route('guardian.invite'), ['email' => 'p@example.org'])->assertSessionHasErrors(['email' => 'guardian.errors.wrong_role']);
    $this->actingAs($child)->post(route('guardian.invite'), ['email' => 'not-an-email'])->assertSessionHasErrors(['email' => 'guardian.errors.email']);
    $this->actingAs($child)->post(route('guardian.invite'), ['email' => strtoupper($child->email)])->assertSessionHasErrors(['email' => 'guardian.errors.own_email']);
    $this->actingAs($minorCoach)->post(route('guardian.invite'), ['email' => 'coach.parent@example.org'])->assertSessionHasNoErrors();

    glUnthrottle();
    $this->actingAs($child)->post(route('guardian.invite'), ['email' => 'p1@example.org'])->assertSessionHasNoErrors();
    $this->actingAs($child)->post(route('guardian.invite'), ['email' => 'P1@example.org'])->assertSessionHasErrors(['email' => 'guardian.errors.already_invited']);
    glUnthrottle();
    $this->actingAs($child)->post(route('guardian.invite'), ['email' => 'p2@example.org'])->assertSessionHasNoErrors();
    $this->actingAs($child)->post(route('guardian.invite'), ['email' => 'p3@example.org'])->assertSessionHasNoErrors();
    glUnthrottle();
    $this->actingAs($child)->post(route('guardian.invite'), ['email' => 'p4@example.org'])->assertSessionHasNoErrors();
    $this->actingAs($child)->post(route('guardian.invite'), ['email' => 'p5@example.org'])->assertSessionHasErrors(['email' => 'guardian.errors.too_many']);
    expect(GuardianInvitation::where('minor_user_id', $child->id)->count())->toBe(GuardianInvitation::MAX_GUARDIANS)
        ->and(GuardianInvitation::count())->toBe(GuardianInvitation::MAX_GUARDIANS + 1);

    // A child already linked to that parent can't ask again (pending + accepted for one account).
    $other = glChild(14, 'Ama Mensah');
    $parent = glParent();
    glUnthrottle();
    glLink($this, $other, $parent);
    $this->actingAs($other)->post(route('guardian.invite'), ['email' => $parent->email])->assertSessionHasErrors(['email' => 'guardian.errors.already_linked']);
});

it('never lets the child confirm the link: only the account with that email, ticking the box, 18 or over', function () {
    $child = glChild();
    $parent = glParent();
    $this->actingAs($child)->post(route('guardian.invite'), ['email' => $parent->email]);
    $invitation = GuardianInvitation::sole();

    // The child (or anyone else) can't accept or decline it: 404, ids not revealed.
    $this->actingAs($child)->post(route('guardian.accept', $invitation), ['confirm' => true])->assertNotFound();
    $this->actingAs($child)->post(route('guardian.decline', $invitation))->assertNotFound();
    $this->actingAs(glParent('stranger@example.org'))->post(route('guardian.accept', $invitation), ['confirm' => true])->assertNotFound();
    // Box not ticked.
    $this->actingAs($parent)->post(route('guardian.accept', $invitation))->assertSessionHasErrors(['guardian' => 'guardian.errors.confirm_required']);
    expect(Guardian::count())->toBe(0)->and($child->fresh()->hasLinkedGuardian())->toBeFalse();

    $this->actingAs($parent)->post(route('guardian.accept', $invitation), ['confirm' => true])->assertSessionHasNoErrors();
    $link = Guardian::sole();
    expect($link->consent_at)->not->toBeNull()
        ->and($link->counts())->toBeTrue()
        ->and($child->fresh()->hasLinkedGuardian())->toBeTrue()
        ->and($parent->fresh()->isConsentedGuardian())->toBeTrue()
        ->and(GuardianInvitation::count())->toBe(0)
        // The invitation's bell went with it; the child is told.
        ->and($parent->notifications()->count())->toBe(0)
        ->and($child->notifications()->pluck('type')->all())->toBe(['notifications.guardian_accepted'])
        ->and(AuditLog::where('action', 'guardian.accepted')->where('actor_id', $parent->id)->exists())->toBeTrue();
    expect(glProps($this, $parent)['wards'])->toBe(['Kofi Mensah']);
    expect(glProps($this, $child)['guardianPanel']['links'][0])->toMatchArray(['side' => 'child', 'name' => 'Akosua Mensah', 'state' => null]);
});

it('refuses an under-18 or another role as guardian, and a link set by hand to a minor does not count', function () {
    $child = glChild();
    $teen = glChild(16, 'Teen Sibling');
    $sponsor = User::factory()->create(['role' => 'sponsor', 'email' => 'brand@example.org']);
    $this->actingAs($child)->post(route('guardian.invite'), ['email' => $teen->email]);
    $this->actingAs($child)->post(route('guardian.invite'), ['email' => 'brand@example.org']);
    [$toTeen, $toSponsor] = GuardianInvitation::orderBy('id')->get()->all();

    // B97: an under-18 never sees it, and can't answer it by id.
    expect(glProps($this, $teen)['guardianPanel']['received'])->toBe([]);
    $this->actingAs($teen)->post(route('guardian.accept', $toTeen), ['confirm' => true])->assertNotFound();
    expect($toTeen->acceptBlockReason($teen, true))->toBe('guardian_minor');
    $this->actingAs($sponsor)->post(route('guardian.accept', $toSponsor), ['confirm' => true])->assertSessionHasErrors(['guardian' => 'guardian.errors.wrong_role']);
    expect(Guardian::count())->toBe(0)->and($sponsor->notifications()->count())->toBe(0);

    // B80: a row written by hand for an under-18 "guardian" gives nothing.
    $link = Guardian::create(['guardian_user_id' => $teen->id, 'minor_user_id' => $child->id, 'consent_at' => now()]);
    expect($link->counts())->toBeFalse()->and($child->fresh()->hasLinkedGuardian())->toBeFalse()
        ->and($teen->fresh()->isConsentedGuardian())->toBeFalse()->and($link->stateReason())->toBe('guardian_minor');
});

it('keeps an invitation for an email nobody uses yet, and rings the bell at sign-up and once at sign-in', function () {
    $child = glChild();
    $this->actingAs($child)->post(route('guardian.invite'), ['email' => 'new.parent@example.org']);
    auth()->logout();

    $this->post(route('register'), ['name' => 'New Parent', 'email' => 'new.parent@example.org', 'password' => 'password-123', 'password_confirmation' => 'password-123']);
    $parent = User::firstWhere('email', 'new.parent@example.org');
    expect($parent->notifications()->pluck('type')->all())->toBe(['notifications.guardian_invited']);
    auth()->logout();
    $this->post(route('login'), ['email' => 'new.parent@example.org', 'password' => 'password-123']);
    expect($parent->notifications()->count())->toBe(1);

    // Bell and Home lead to My passport's panel.
    $this->actingAs($parent)->getJson(route('notifications.index'))->assertJsonPath('items.0.href', route('passport', ['guardian' => 1]));
    expect(collect(glProps($this, $parent, 'home')['nextSteps'])->pluck('key'))->toContain('home.steps.guardian_invitation');
    expect(glProps($this, $parent)['guardianPanel']['received'][0])->toMatchArray(['child' => 'Kofi Mensah', 'block' => null]);
});

it('shows a decline to the child, who can remove it and ask again', function () {
    $child = glChild();
    $parent = glParent();
    $this->actingAs($child)->post(route('guardian.invite'), ['email' => $parent->email]);
    $invitation = GuardianInvitation::sole();

    $this->actingAs($parent)->post(route('guardian.decline', $invitation))->assertSessionHasNoErrors();
    expect(glProps($this, $child)['guardianPanel']['sent'][0]['declined'])->toBeTrue()
        ->and(glProps($this, $parent)['guardianPanel'])->toBeNull()
        ->and($child->notifications()->pluck('type')->all())->toBe(['notifications.guardian_declined'])
        ->and($parent->notifications()->count())->toBe(0);
    $this->actingAs($parent)->post(route('guardian.accept', $invitation), ['confirm' => true])->assertNotFound();

    // Asking again re-opens it; the child may also cancel it.
    $this->actingAs($child)->post(route('guardian.invite'), ['email' => $parent->email])->assertSessionHasNoErrors();
    expect($invitation->fresh()->declined_at)->toBeNull()->and($parent->notifications()->count())->toBe(1);
    $this->actingAs($parent)->delete(route('guardian.cancel', $invitation))->assertNotFound();
    $this->actingAs($child)->delete(route('guardian.cancel', $invitation))->assertSessionHasNoErrors();
    expect(GuardianInvitation::count())->toBe(0)->and($parent->notifications()->count())->toBe(0);
});

it('counts the link only while the child is under 18 and both accounts are active, read each time', function () {
    $child = glChild();
    $parent = glParent();
    $link = glLink($this, $child, $parent);
    expect($link->counts())->toBeTrue();

    $parent->forceFill(['status' => 'suspended'])->save();
    expect($link->counts())->toBeFalse()->and($child->fresh()->hasLinkedGuardian())->toBeFalse()->and($link->fresh()->stateReason())->toBe('unavailable');
    $parent->forceFill(['status' => 'active'])->save();
    $child->forceFill(['status' => 'suspended'])->save();
    expect($link->counts())->toBeFalse();
    $child->forceFill(['status' => 'active'])->save();
    expect($link->counts())->toBeTrue();

    // 18 today: the link stops counting, nothing is updated; the parent sees why.
    $child->playerProfile->forceFill(['date_of_birth' => now()->subYears(18)->toDateString()])->save();
    expect($link->counts())->toBeFalse()
        ->and($parent->fresh()->isConsentedGuardian())->toBeFalse()
        ->and(Conversation::isProtected($parent->fresh()))->toBeTrue()
        ->and(Guardian::count())->toBe(1);
    expect(glProps($this, $parent)['guardianPanel']['links'][0])->toMatchArray(['side' => 'guardian', 'state' => 'adult']);
    $child->playerProfile->forceFill(['date_of_birth' => now()->subYears(18)->addDay()->toDateString()])->save();
    expect($link->counts())->toBeTrue();
});

it('ends the link from either side and removes the adult rights and the guardian copy at once', function () {
    $child = glChild();
    $parent = glParent();
    $link = glLink($this, $child, $parent);
    $club = Club::factory()->verified()->create(['name' => 'FC Test']);
    $staff = User::factory()->club()->create();
    $club->members()->attach($staff->id, ['member_role' => 'owner']);
    $this->actingAs($child)->post(route('messages.contact', $staff), ['body' => 'Hello club'])->assertSessionHasNoErrors();
    $c = Conversation::sole();
    expect($c->participants()->where('user_id', $parent->id)->value('role'))->toBe(ConversationParticipant::GUARDIAN);
    expect(glProps($this, $parent, 'messages')['thread']['messages'])->toHaveCount(1);

    // Q19 rights while consented: post in Community, book a photographer, apply to sponsors for the child.
    $photographer = User::factory()->create(['role' => 'photographer']);
    PhotographerProfile::create(['user_id' => $photographer->id, 'name' => 'Studio', 'city' => 'Accra', 'country' => 'GH',
        'services' => ['full_match'], 'rate_from' => 100, 'rate_currency' => 'XOF', 'delivery_hours' => 48, 'listed' => true]);
    $sponsor = User::factory()->create(['role' => 'sponsor']);
    SponsorProfile::create(['user_id' => $sponsor->id, 'name' => 'Brand', 'kind' => 'kit_supplier', 'country' => 'GH', 'offer' => 'Boots', 'listed' => true]);
    expect(glProps($this, $parent, 'community')['viewer']['postBlock'])->toBeNull()
        ->and(glProps($this, $parent, 'photographers')['viewer']['bookBlock'])->toBeNull()
        ->and(glProps($this, $parent, 'sponsors')['viewer']['canChild'])->toBeTrue();

    // The child ends it.
    $this->actingAs($parent)->delete(route('guardian.end', Guardian::factory()->create()))->assertNotFound();
    $this->actingAs($child)->delete(route('guardian.end', $link))->assertSessionHasNoErrors();
    expect(Guardian::count())->toBe(1) // only the unrelated one
        ->and($child->fresh()->hasLinkedGuardian())->toBeFalse()
        ->and(Conversation::isProtected($parent->fresh()))->toBeTrue()
        ->and($c->participants()->where('user_id', $parent->id)->exists())->toBeFalse()
        ->and(glProps($this, $parent, 'messages')['thread'])->toBeNull()
        ->and(glProps($this, $parent, 'community')['viewer']['postBlock'])->not->toBeNull()
        ->and(glProps($this, $parent, 'photographers')['viewer']['bookBlock'])->toBe('clubs_only')
        ->and(glProps($this, $parent, 'sponsors')['viewer']['canChild'])->toBeFalse()
        ->and($parent->notifications()->pluck('type')->all())->toContain('notifications.guardian_ended')
        ->and(AuditLog::where('action', 'guardian.ended')->where('actor_id', $child->id)->exists())->toBeTrue();
    // The club and the child can't write any more (B50: guardian required).
    $this->actingAs($staff)->post(route('messages.send', $c), ['body' => 'Hi'])->assertSessionHasErrors(['message' => 'messages.errors.guardian_required']);

    // Linked again, then the guardian ends it.
    glUnthrottle();
    $again = glLink($this, $child, $parent);
    expect($c->participants()->where('user_id', $parent->id)->exists())->toBeTrue();
    $this->actingAs($parent)->delete(route('guardian.end', $again))->assertSessionHasNoErrors();
    expect($child->fresh()->hasLinkedGuardian())->toBeFalse()
        ->and($child->notifications()->where('type', 'notifications.guardian_ended')->exists())->toBeTrue();
});

it('hides an under-18 from the talent search again when the link ends or is on hold (Q18)', function () {
    $child = glChild();
    $parent = glParent();
    $club = Club::factory()->verified()->create();
    $staff = User::factory()->club()->create();
    $club->members()->attach($staff->id, ['member_role' => 'owner']);
    $names = fn () => collect(glProps($this, $staff, 'clubs')['search']['players'])->pluck('name')->all();

    expect($names())->not->toContain('Kofi Mensah');
    $link = glLink($this, $child, $parent);
    expect($names())->toContain('Kofi Mensah');
    Report::create(['reporter_id' => $child->id, 'type' => 'minor_safety', 'reportable_type' => $link->getMorphClass(), 'reportable_id' => $link->id]);
    expect($names())->not->toContain('Kofi Mensah');
});

it('puts the link on hold on any report about the guardian until an admin checks it', function () {
    $child = glChild();
    $parent = glParent();
    $link = glLink($this, $child, $parent);

    $this->actingAs($parent)->post(route('guardian.report', $link), ['type' => 'minor_safety'])->assertNotFound();
    $this->actingAs($child)->post(route('guardian.report', $link), ['type' => 'not-a-type'])->assertSessionHasErrors(['type' => 'guardian.errors.report_type']);
    $this->actingAs($child)->post(route('guardian.report', $link), ['type' => 'fake_profile', 'description' => 'Not my mother'])->assertSessionHasNoErrors();
    $link->refresh();
    expect($link->isOnHold())->toBeTrue()->and($link->counts())->toBeFalse()
        ->and($child->fresh()->hasLinkedGuardian())->toBeFalse()
        ->and($parent->fresh()->isConsentedGuardian())->toBeFalse()
        ->and(Report::sole()->reportable_id)->toBe($link->id)
        ->and(AuditLog::where('action', 'guardian.on_hold')->count())->toBe(1);
    expect(glProps($this, $child)['guardianPanel']['links'][0]['state'])->toBe('on_hold')
        ->and(glProps($this, $parent)['guardianPanel']['links'][0]['state'])->toBe('on_hold');

    // Only an admin releases it.
    expect(fn () => $link->releaseHold($parent))->toThrow(HttpException::class);
    $link->releaseHold(User::factory()->create(['role' => 'admin']));
    expect($link->fresh()->counts())->toBeTrue()->and(AuditLog::where('action', 'guardian.hold_released')->count())->toBe(1);

    // A report about the guardian's account holds every link they have.
    $second = glChild(12, 'Ama Mensah');
    glUnthrottle();
    $other = glLink($this, $second, $parent);
    Report::create(['reporter_id' => $child->id, 'type' => 'harassment', 'reportable_type' => $parent->getMorphClass(), 'reportable_id' => $parent->id]);
    expect($link->fresh()->isOnHold())->toBeTrue()->and($other->fresh()->isOnHold())->toBeTrue();
});

it('rate-limits invitations with its own limiter (translated 429)', function () {
    $child = glChild();
    foreach (range(1, 3) as $i) {
        $this->actingAs($child)->post(route('guardian.invite'), ['email' => "p$i@example.org"])->assertSessionHasNoErrors();
    }
    $this->actingAs($child)->post(route('guardian.invite'), ['email' => 'p4@example.org'])->assertStatus(429);
    expect(GuardianInvitation::count())->toBe(3);
});

it('exports the links and invitations, and erasing either account removes the link with the right effects', function () {
    $child = glChild();
    $parent = glParent();
    $link = glLink($this, $child, $parent);
    glUnthrottle();
    $this->actingAs($child)->post(route('guardian.invite'), ['email' => 'second.parent@example.org']);
    $other = glParent('third@example.org', 'Third Adult');
    $this->actingAs($child)->post(route('guardian.invite'), ['email' => $other->email]);

    $childData = $this->actingAs($child)->getJson(route('account.export'))->assertOk()->json();
    expect($childData['guardian_links'][0])->toMatchArray(['my_side' => 'child', 'other' => 'Akosua Mensah', 'counts_now' => true])
        ->and(collect($childData['guardian_invitations_sent'])->pluck('email')->all())->toBe(['second.parent@example.org', 'third@example.org'])
        ->and($childData)->not->toHaveKey('guardians')->not->toHaveKey('wards');
    $parentData = $this->actingAs($parent)->getJson(route('account.export'))->json();
    expect($parentData['guardian_links'][0])->toMatchArray(['my_side' => 'guardian', 'other' => 'Kofi Mensah'])
        ->and(json_encode($parentData))->not->toContain($child->email);
    expect($this->actingAs($other)->getJson(route('account.export'))->json('guardian_invitations_received.0.from'))->toBe('Kofi Mensah');

    // The child erases: links and invitations go, with the bells that name the child; the parent is told without a name.
    $child->delete();
    expect(Guardian::count())->toBe(0)->and(GuardianInvitation::count())->toBe(0)
        ->and($other->notifications()->where('type', 'notifications.guardian_invited')->count())->toBe(0)
        ->and($parent->fresh()->isConsentedGuardian())->toBeFalse()
        ->and($parent->notifications()->pluck('type')->all())->toBe(['notifications.guardian_removed']);

    // The guardian erases: the child loses the link (applying needs a guardian again) and is told.
    $kid = glChild(14, 'Ama Mensah');
    glUnthrottle();
    glLink($this, $kid, $parent);
    $kid->notifications()->delete();
    $parent->delete();
    expect($kid->fresh()->hasLinkedGuardian())->toBeFalse()
        ->and($kid->notifications()->pluck('type')->all())->toBe(['notifications.guardian_removed']);
});

it('removes the guardian copy and the bells naming the child when the child erases the account (B98)', function () {
    $child = glChild();
    $parent = glParent();
    glLink($this, $child, $parent);
    $club = Club::factory()->verified()->create(['name' => 'FC Test']);
    $staff = User::factory()->club()->create();
    $club->members()->attach($staff->id, ['member_role' => 'owner']);
    $this->actingAs($child)->post(route('messages.contact', $staff), ['body' => 'Hello club'])->assertSessionHasNoErrors();
    $c = Conversation::sole();
    $this->actingAs($staff)->post(route('messages.send', $c), ['body' => 'Welcome'])->assertSessionHasNoErrors();
    expect($parent->notifications()->where('data->conversation_id', $c->id)->exists())->toBeTrue();

    $child->delete();
    expect(Conversation::whereKey($c->id)->exists())->toBeTrue() // the club keeps it ("Deleted user")
        ->and($c->participants()->where('user_id', $parent->id)->exists())->toBeFalse()
        ->and($parent->notifications()->pluck('type')->all())->toBe(['notifications.guardian_removed'])
        ->and(json_encode($parent->notifications()->pluck('data')))->not->toContain('Kofi');
});

it('shows the panel to children and to invited or linked adults only', function () {
    $child = glChild();
    $adult = glChild(30, 'Adult Player');
    expect(glProps($this, $child)['guardianPanel'])->toMatchArray(['isChild' => true, 'inviteBlock' => null, 'links' => [], 'sent' => [], 'received' => []])
        ->and(glProps($this, $adult)['guardianPanel'])->toBeNull();
    // Home: link a parent or guardian, to the panel.
    $step = collect(glProps($this, $child, 'home')['nextSteps'])->firstWhere('key', 'home.steps.link_guardian');
    expect($step['query'])->toBe(['guardian' => 1]);
});

it('seeds a pending invitation for minor@ next to the consented guardian@ link, once', function () {
    $this->seed(DemoSeeder::class);
    $this->seed(DemoSeeder::class);

    $minor = User::firstWhere('email', 'minor@example.com');
    $parent = User::firstWhere('email', 'parent@example.com');
    $ward = User::firstWhere('email', 'ward@example.com');
    expect($parent)->not->toBeNull()->and($parent->role)->toBe('player')
        ->and(GuardianInvitation::where('minor_user_id', $minor->id)->pluck('email')->all())->toBe(['parent@example.com'])
        ->and($parent->notifications()->where('type', 'notifications.guardian_invited')->count())->toBe(1)
        ->and($minor->hasLinkedGuardian())->toBeFalse()
        ->and($ward->hasLinkedGuardian())->toBeTrue()
        ->and(AuditLog::where('action', DemoSeeder::GUARDIAN_INVITATION_ACTION)->count())->toBe(1);

    // Accepted, then seeded again: not brought back.
    GuardianInvitation::sole()->accept($parent);
    $this->seed(DemoSeeder::class);
    expect(GuardianInvitation::count())->toBe(0)->and($minor->fresh()->hasLinkedGuardian())->toBeTrue();
});

it('never shows a request to an under-18: no bell, Home step or panel entry, the child sees the usual answer (B97)', function () {
    $child = glChild(16, 'Ibrahima Sow');
    $teen = glChild(15, 'Kwame Teen');
    $adult = glParent('adult@example.org');

    $a = $this->actingAs($child)->from(route('passport'))->post(route('guardian.invite'), ['email' => $teen->email]);
    $b = $this->actingAs($child)->from(route('passport'))->post(route('guardian.invite'), ['email' => $adult->email]);
    $a->assertRedirect(route('passport'))->assertSessionHasNoErrors();
    $b->assertRedirect(route('passport'))->assertSessionHasNoErrors();
    [$toTeen, $toAdult] = GuardianInvitation::orderBy('id')->get()->all();
    expect(collect(glProps($this, $child)['guardianPanel']['sent'])->pluck('declined')->all())->toBe([false, false]);

    // Nothing for the teen: no bell (sent, sign-in), no Home step, no panel entry; answering by id: 404.
    GuardianInvitation::notifyInvitee($teen);
    expect($teen->notifications()->count())->toBe(0)
        ->and(collect(glProps($this, $teen, 'home')['nextSteps'])->pluck('key'))->not->toContain('home.steps.guardian_invitation')
        ->and(glProps($this, $teen)['guardianPanel']['received'])->toBe([]);
    expect($this->actingAs($teen)->getJson(route('account.export'))->json('guardian_invitations_received'))->toBe([]);
    $this->actingAs($teen)->post(route('guardian.decline', $toTeen))->assertNotFound();
    expect($toTeen->fresh()->declined_at)->toBeNull()->and($child->notifications()->count())->toBe(0);
    // The adult gets it as before.
    expect($adult->notifications()->count())->toBe(1)
        ->and(glProps($this, $adult)['guardianPanel']['received'][0]['child'])->toBe('Ibrahima Sow');

    // A player who signs up (no date of birth: may accept, Q19) gets the bell, which goes when a date of birth under 18
    // is saved; the request is then hidden.
    $this->actingAs($child)->post(route('guardian.invite'), ['email' => 'later.teen@example.org']);
    auth()->logout();
    $this->post(route('register'), ['name' => 'Later Teen', 'email' => 'later.teen@example.org', 'password' => 'password-123', 'password_confirmation' => 'password-123']);
    $later = User::firstWhere('email', 'later.teen@example.org');
    expect($later->notifications()->count())->toBe(1);
    PlayerProfile::factory()->aged(14)->create(['user_id' => $later->id]);
    expect($later->notifications()->count())->toBe(0)
        ->and(glProps($this, $later->fresh())['guardianPanel']['received'])->toBe([]);

    // Shown once 18 if it still waits (checked when read): the child is 18 too by then, so it can't be accepted.
    $this->travel(3)->years();
    $teen = $teen->fresh();
    GuardianInvitation::notifyInvitee($teen);
    expect($teen->notifications()->count())->toBe(1)
        ->and(glProps($this, $teen)['guardianPanel']['received'][0]['block'])->toBe('child_unavailable');
});

it('shows the invitee the child\'s name only if it passes the contact checker (B97)', function () {
    $child = glChild(16, 'Coach Ali WhatsApp 77 123 45 67');
    $parent = glParent();
    $this->actingAs($child)->post(route('guardian.invite'), ['email' => $parent->email])->assertSessionHasNoErrors();

    $bell = $this->actingAs($parent)->getJson(route('notifications.index'))->json('items.0');
    expect($bell['key'])->toBe('notifications.guardian_invited_unnamed')->and((array) $bell['params'])->toBe([])
        ->and($parent->notifications()->sole()->type)->toBe('notifications.guardian_invited')
        ->and(glProps($this, $parent)['guardianPanel']['received'][0]['child'])->toBeNull();
    expect(json_encode(glProps($this, $parent)))->not->toContain('WhatsApp')
        ->and($this->actingAs($parent)->getJson(route('account.export'))->json('guardian_invitations_received.0.from'))->toBeNull();

    // Declining still removes it (same type).
    $invitation = GuardianInvitation::sole();
    $this->actingAs($parent)->post(route('guardian.decline', $invitation))->assertSessionHasNoErrors();
    expect($parent->notifications()->count())->toBe(0);

    foreach (['Kofi Mensah', 'Aminata Sow-Diallo', "N'Golo Kanté", 'محمد صلاح', '王伟'] as $name) {
        expect(GuardianInvitation::shownName(new User(['name' => $name])))->toBe($name);
    }
    foreach (['Ali +221 77 123 45 67', 'ali@example.org', 'Telegram @ali_coach', 'Send 20000 F to join'] as $name) {
        expect(GuardianInvitation::shownName(new User(['name' => $name])))->toBeNull();
    }
});

it('holds the links of a guardian reported in Messages, not of guardians only reading a child\'s conversation (B96)', function () {
    $child = glChild();
    $parent = glParent();
    $link = glLink($this, $child, $parent);

    // The child's club conversation: the guardian only reads it. The club reporting it does not hold the link.
    $club = Club::factory()->verified()->create(['name' => 'FC Test']);
    $staff = User::factory()->club()->create();
    $club->members()->attach($staff->id, ['member_role' => 'owner']);
    $this->actingAs($child)->post(route('messages.contact', $staff), ['body' => 'Hello club'])->assertSessionHasNoErrors();
    $clubChat = Conversation::sole();
    $this->actingAs($staff)->post(route('messages.report', $clubChat), ['type' => 'harassment'])->assertSessionHasNoErrors();
    // Nor the guardian reporting it (the reporter is never held).
    $this->actingAs($parent)->post(route('messages.report', $clubChat), ['type' => 'fake_profile'])->assertSessionHasNoErrors();
    expect($link->fresh()->isOnHold())->toBeFalse()->and(Report::count())->toBe(2);

    // The guardian writes to a photographer with Q19 rights; the photographer reports that conversation: held.
    $photographer = User::factory()->create(['role' => 'photographer']);
    PhotographerProfile::create(['user_id' => $photographer->id, 'name' => 'Studio', 'city' => 'Accra', 'country' => 'GH',
        'services' => ['full_match'], 'rate_from' => 100, 'rate_currency' => 'XOF', 'delivery_hours' => 48, 'listed' => true]);
    $this->actingAs($parent)->post(route('messages.contact', $photographer), ['body' => 'Hello'])->assertSessionHasNoErrors();
    $direct = Conversation::whereKeyNot($clubChat->id)->sole();
    $second = glChild(12, 'Ama Mensah');
    glUnthrottle();
    $other = glLink($this, $second, $parent);
    $this->actingAs($photographer)->post(route('messages.report', $direct), ['type' => 'harassment'])->assertSessionHasNoErrors();

    $report = Report::latest('id')->first();
    expect($link->fresh()->isOnHold())->toBeTrue()->and($other->fresh()->isOnHold())->toBeTrue()
        ->and($child->fresh()->hasLinkedGuardian())->toBeFalse()
        ->and(AuditLog::where('action', 'guardian.on_hold')->pluck('meta')->map(fn ($m) => $m['report_id'] ?? null)->unique()->all())->toBe([$report->id])
        // No bell to the guardian (as for the panel report); both panels say "on hold".
        ->and($parent->notifications()->where('type', 'like', 'notifications.guardian%')->count())->toBe(0)
        ->and(glProps($this, $child)['guardianPanel']['links'][0]['state'])->toBe('on_hold');
});

/** A listed photographer (guardians may write to one with Q19 rights). */
function glPhotographer(string $email = 'studio@example.org'): User
{
    $photographer = User::factory()->create(['role' => 'photographer', 'email' => $email]);
    PhotographerProfile::create(['user_id' => $photographer->id, 'name' => 'Studio', 'city' => 'Accra', 'country' => 'GH',
        'services' => ['full_match'], 'rate_from' => 100, 'rate_currency' => 'XOF', 'delivery_hours' => 48, 'listed' => true]);

    return $photographer;
}

it('does not let a stranger hold a guardian\'s links with an empty or one-sided conversation (B102)', function () {
    $child = glChild();
    $parent = glParent();
    $link = glLink($this, $child, $parent);
    $stranger = PlayerProfile::factory()->aged(25)->create()->user;

    // Empty conversation opened by user id, then reported: saved for the admin, nothing held.
    $this->actingAs($stranger)->post(route('messages.contact', $parent))->assertSessionHasNoErrors();
    $chat = Conversation::sole();
    expect($chat->messages()->count())->toBe(0);
    $this->actingAs($stranger)->post(route('messages.report', $chat), ['type' => 'minor_safety'])->assertSessionHasNoErrors();
    expect($link->fresh()->isOnHold())->toBeFalse()->and(Report::count())->toBe(1);

    // One-sided: only the reporter wrote.
    $this->actingAs($stranger)->post(route('messages.send', $chat), ['body' => 'Hello, are you there?'])->assertSessionHasNoErrors();
    $this->actingAs($stranger)->post(route('messages.report', $chat), ['type' => 'harassment'])->assertSessionHasNoErrors();
    expect($link->fresh()->isOnHold())->toBeFalse()->and(Report::count())->toBe(2)
        ->and(AuditLog::where('action', 'guardian.on_hold')->count())->toBe(0)
        ->and($child->fresh()->hasLinkedGuardian())->toBeTrue();

    // Once the guardian really wrote there, a safety report holds the link (B96 kept).
    $this->actingAs($parent)->post(route('messages.send', $chat), ['body' => 'Who are you?'])->assertSessionHasNoErrors();
    $this->actingAs($stranger)->post(route('messages.report', $chat), ['type' => 'asks_for_money'])->assertSessionHasNoErrors();
    expect($link->fresh()->isOnHold())->toBeTrue();
});

it('holds a guardian\'s links only for safety report types (B102)', function () {
    $child = glChild();
    $parent = glParent();
    $link = glLink($this, $child, $parent);
    $photographer = glPhotographer();
    $this->actingAs($parent)->post(route('messages.contact', $photographer), ['body' => 'Hello'])->assertSessionHasNoErrors();
    $chat = Conversation::sole();

    foreach (['other', 'spam', 'fake_profile', 'fake_club'] as $type) {
        $this->actingAs($photographer)->post(route('messages.report', $chat), ['type' => $type])->assertSessionHasNoErrors();
    }
    expect($link->fresh()->isOnHold())->toBeFalse()->and(Report::count())->toBe(4);

    $this->actingAs($photographer)->post(route('messages.report', $chat), ['type' => 'inappropriate_content'])->assertSessionHasNoErrors();
    expect($link->fresh()->isOnHold())->toBeTrue()->and(AuditLog::where('action', 'guardian.on_hold')->count())->toBe(1);
});

it('lets one account hold guardian links with at most one report a day; later reports only go to the admin (B102)', function () {
    $photographer = glPhotographer();
    $links = [];
    $chats = [];
    foreach (['a', 'b', 'c'] as $i => $key) {
        $child = glChild(14 + $i, "Child $key");
        $parent = glParent("parent-$key@example.org", "Parent $key");
        glUnthrottle();
        $links[$key] = glLink($this, $child, $parent);
        $this->actingAs($parent)->post(route('messages.contact', $photographer), ['body' => 'Hello'])->assertSessionHasNoErrors();
        $chats[$key] = Conversation::whereHas('participants', fn ($q) => $q->where('user_id', $parent->id))->sole();
    }

    $this->actingAs($photographer)->post(route('messages.report', $chats['a']), ['type' => 'harassment'])->assertSessionHasNoErrors();
    $this->actingAs($photographer)->post(route('messages.report', $chats['b']), ['type' => 'minor_safety'])->assertSessionHasNoErrors();
    expect($links['a']->fresh()->isOnHold())->toBeTrue()
        ->and($links['b']->fresh()->isOnHold())->toBeFalse()
        ->and(Report::count())->toBe(2)
        ->and(AuditLog::where('action', 'guardian.on_hold')->count())->toBe(1);

    // Another account still can (the limit is per reporter), and the photographer again after 24 hours.
    $other = glPhotographer('studio2@example.org');
    $parentB = $links['b']->guardian;
    $this->actingAs($parentB)->post(route('messages.contact', $other), ['body' => 'Hello'])->assertSessionHasNoErrors();
    $otherChat = Conversation::whereHas('participants', fn ($q) => $q->where('user_id', $other->id))->sole();
    $this->actingAs($other)->post(route('messages.report', $otherChat), ['type' => 'harassment'])->assertSessionHasNoErrors();
    expect($links['b']->fresh()->isOnHold())->toBeTrue();

    $this->travel(25)->hours();
    glUnthrottle();
    $this->actingAs($photographer)->post(route('messages.report', $chats['c']), ['type' => 'harassment'])->assertSessionHasNoErrors();
    expect($links['c']->fresh()->isOnHold())->toBeTrue();
});

it('never holds through a child\'s club conversation or the guardian\'s own report, and the child\'s own report is not limited (B102)', function () {
    $child = glChild();
    $parent = glParent();
    $link = glLink($this, $child, $parent);
    $club = Club::factory()->verified()->create(['name' => 'FC Test']);
    $staff = User::factory()->club()->create();
    $club->members()->attach($staff->id, ['member_role' => 'owner']);
    $this->actingAs($child)->post(route('messages.contact', $staff), ['body' => 'Hello club'])->assertSessionHasNoErrors();
    $clubChat = Conversation::sole();
    $this->actingAs($staff)->post(route('messages.contact', $child), ['body' => 'Welcome'])->assertSessionHasNoErrors();

    foreach (['minor_safety', 'harassment', 'asks_for_money', 'inappropriate_content'] as $type) {
        $this->actingAs($staff)->post(route('messages.report', $clubChat), ['type' => $type])->assertSessionHasNoErrors();
    }
    // The guardian's own report of a conversation they wrote in holds nothing of theirs.
    $photographer = glPhotographer();
    $this->actingAs($parent)->post(route('messages.contact', $photographer), ['body' => 'Hello'])->assertSessionHasNoErrors();
    $direct = Conversation::whereKeyNot($clubChat->id)->sole();
    $this->actingAs($parent)->post(route('messages.report', $direct), ['type' => 'harassment'])->assertSessionHasNoErrors();
    expect($link->fresh()->isOnHold())->toBeFalse()->and(AuditLog::where('action', 'guardian.on_hold')->count())->toBe(0);

    // The child's own reports of the link hold it with any type, and are never limited (or counted).
    $this->actingAs($child)->post(route('guardian.report', $link), ['type' => 'other'])->assertSessionHasNoErrors();
    expect($link->fresh()->isOnHold())->toBeTrue();
    $link->releaseHold(User::factory()->create(['role' => 'admin']));
    $this->actingAs($child)->post(route('guardian.report', $link), ['type' => 'fake_profile'])->assertSessionHasNoErrors();
    expect($link->fresh()->isOnHold())->toBeTrue();
});

it('lets only an admin release a hold or end a link for both sides, written to the audit log (B102)', function () {
    $child = glChild();
    $parent = glParent();
    $link = glLink($this, $child, $parent);
    $admin = User::factory()->create(['role' => 'admin']);
    $stranger = glParent('someone@example.org', 'Someone');

    // Releasing a link that is not on hold changes nothing.
    $link->releaseHold($admin);
    expect(AuditLog::where('action', 'guardian.hold_released')->count())->toBe(0);

    $this->actingAs($child)->post(route('guardian.report', $link), ['type' => 'minor_safety'])->assertSessionHasNoErrors();
    expect(fn () => $link->fresh()->releaseHold($stranger))->toThrow(HttpException::class);
    $link->fresh()->releaseHold($admin);
    expect($link->fresh()->counts())->toBeTrue()
        ->and(AuditLog::where('action', 'guardian.hold_released')->sole()->actor_id)->toBe($admin->id);

    // Ending: a stranger can't; an admin can, both sides get a bell signed "Contactfoot".
    expect(fn () => $link->fresh()->end($stranger))->toThrow(HttpException::class);
    expect(Guardian::count())->toBe(1);
    $child->notifications()->delete();
    $parent->notifications()->delete();
    $link->fresh()->end($admin);
    expect(Guardian::count())->toBe(0)
        ->and(AuditLog::where('action', 'guardian.ended')->sole()->actor_id)->toBe($admin->id)
        ->and($child->fresh()->hasLinkedGuardian())->toBeFalse();
    foreach ([$child, $parent] as $user) {
        $bell = $user->notifications()->sole();
        expect(json_encode($bell->data))->toContain('Contactfoot')->not->toContain($admin->name);
    }
});

it('refuses changing an account email to one with a waiting guardian request, with the "email taken" message (B99c)', function () {
    $child = glChild();
    $adult = glParent('someone@example.org');
    $taken = glParent('taken@example.org');
    $this->actingAs($child)->post(route('guardian.invite'), ['email' => 'mum@example.org']);

    $toInvited = $this->actingAs($adult)->from(route('profile.edit'))->patch(route('profile.update'), ['name' => $adult->name, 'email' => 'mum@example.org']);
    $toTaken = $this->actingAs($adult)->from(route('profile.edit'))->patch(route('profile.update'), ['name' => $adult->name, 'email' => 'taken@example.org']);
    $toInvited->assertSessionHasErrors(['email' => 'account.errors.email_unavailable']);
    $toTaken->assertSessionHasErrors(['email' => 'account.errors.email_unavailable']);
    expect($adult->fresh()->email)->toBe('someone@example.org');
    // The child can't take it either.
    $this->actingAs($child)->patch(route('profile.update'), ['name' => $child->name, 'email' => 'mum@example.org'])
        ->assertSessionHasErrors(['email' => 'account.errors.email_unavailable']);

    // Other emails, and keeping one's own, still work; a declined request no longer blocks.
    $this->actingAs($adult)->patch(route('profile.update'), ['name' => 'New Name', 'email' => 'someone@example.org'])->assertSessionHasNoErrors();
    $this->actingAs($adult)->patch(route('profile.update'), ['name' => 'New Name', 'email' => 'other@example.org'])->assertSessionHasNoErrors();
    expect($adult->fresh()->email)->toBe('other@example.org');

    // Sign-up with that email still works (real parents), and gets the request.
    auth()->logout();
    $this->post(route('register'), ['name' => 'Mum', 'email' => 'mum@example.org', 'password' => 'password-123', 'password_confirmation' => 'password-123'])
        ->assertSessionHasNoErrors();
    $mum = User::firstWhere('email', 'mum@example.org');
    expect(glProps($this, $mum)['guardianPanel']['received'])->toHaveCount(1);
    // The invitee keeps their own email when saving the profile.
    $this->actingAs($mum)->patch(route('profile.update'), ['name' => 'Mum K', 'email' => 'mum@example.org'])->assertSessionHasNoErrors();

    // A declined request no longer blocks.
    $this->actingAs($child)->post(route('guardian.invite'), ['email' => 'dad@example.org']);
    GuardianInvitation::firstWhere('email', 'dad@example.org')->forceFill(['declined_at' => now()])->save();
    $this->actingAs($taken)->patch(route('profile.update'), ['name' => 'T', 'email' => 'dad@example.org'])->assertSessionHasNoErrors();
    expect($taken->fresh()->email)->toBe('dad@example.org');
});

it('checks the daily hold limit and holds under one lock per reporter, so simultaneous reports can\'t both hold (B104)', function () {
    $photographer = glPhotographer();
    $links = [];
    $chats = [];
    foreach (['a', 'b'] as $i => $key) {
        $child = glChild(14 + $i, "Child $key");
        $parent = glParent("parent-$key@example.org", "Parent $key");
        glUnthrottle();
        $links[$key] = glLink($this, $child, $parent);
        $this->actingAs($parent)->post(route('messages.contact', $photographer), ['body' => 'Hello'])->assertSessionHasNoErrors();
        $chats[$key] = Conversation::whereHas('participants', fn ($q) => $q->where('user_id', $parent->id))->sole();
    }

    // Another request by the same reporter is between its limit check and its hold (it owns the lock): this report
    // waits, then is only saved for the admin queue (no 500, nothing held).
    Guardian::$holdLockWait = 0;
    $busy = Cache::lock('guardian-holds:'.$photographer->id, 30);
    expect($busy->get())->toBeTrue();
    try {
        $this->actingAs($photographer)->post(route('messages.report', $chats['a']), ['type' => 'harassment'])
            ->assertRedirect()->assertSessionHasNoErrors();
    } finally {
        $busy->release();
        Guardian::$holdLockWait = 5;
    }
    expect(Report::count())->toBe(1)->and($links['a']->fresh()->isOnHold())->toBeFalse();

    // A lock of another reporter doesn't block this one.
    $otherLock = Cache::lock('guardian-holds:999999', 30);
    $otherLock->get();
    $this->actingAs($photographer)->post(route('messages.report', $chats['a']), ['type' => 'minor_safety'])->assertSessionHasNoErrors();
    $otherLock->release();
    expect($links['a']->fresh()->isOnHold())->toBeTrue();

    // The lock is free again after each report, and the limit is read inside it: the next report is limited.
    expect(Cache::lock('guardian-holds:'.$photographer->id, 1)->get())->toBeTrue();
    Cache::lock('guardian-holds:'.$photographer->id)->forceRelease();
    $this->actingAs($photographer)->post(route('messages.report', $chats['b']), ['type' => 'harassment'])->assertSessionHasNoErrors();
    expect($links['b']->fresh()->isOnHold())->toBeFalse()->and(AuditLog::where('action', 'guardian.on_hold')->count())->toBe(1);
});

it('needs a chosen reason to report a conversation or a link: nothing is preselected or held without one (B105)', function () {
    $child = glChild();
    $parent = glParent();
    $link = glLink($this, $child, $parent);
    $photographer = glPhotographer();
    $this->actingAs($parent)->post(route('messages.contact', $photographer), ['body' => 'Hello'])->assertSessionHasNoErrors();
    $chat = Conversation::sole();

    foreach ([[], ['type' => ''], ['type' => null]] as $body) {
        $this->actingAs($photographer)->post(route('messages.report', $chat), $body)->assertSessionHasErrors(['type' => 'messages.errors.report_type']);
        $this->actingAs($child)->post(route('guardian.report', $link), $body)->assertSessionHasErrors(['type' => 'guardian.errors.report_type']);
    }
    expect(Report::count())->toBe(0)->and($link->fresh()->isOnHold())->toBeFalse();
});
