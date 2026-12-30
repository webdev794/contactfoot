<?php

use App\Models\Application;
use App\Models\Club;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Guardian;
use App\Models\Offer;
use App\Models\PlayerProfile;
use App\Models\Report;
use App\Models\User;
use App\Notifications\NewMessage;

// Messages: a parent or guardian whose link counts replies in their child's conversations with clubs (decisions.md
// 2026-12-30 "Messages: guardians reply"): as themselves, marked "parent or guardian of {child}" for every reader, with
// the other writers' safety (block, reports, suspension, limiter); never starts one for the child; B117 still stops the
// club side only.

function grSetup(): array
{
    $club = Club::factory()->verified()->create(['name' => 'FC Rivière']);
    $staff = User::factory()->club()->create(['name' => 'Coach Staff']);
    $club->members()->attach($staff->id, ['member_role' => 'owner']);
    $minor = PlayerProfile::factory()->minor(15)->create(['position' => 'striker'])->user->fresh();
    $minor->forceFill(['name' => 'Kofi Junior'])->save();
    $guardian = User::factory()->create(['name' => 'Awa Mensah', 'role' => 'player']);
    $link = Guardian::factory()->create(['guardian_user_id' => $guardian->id, 'minor_user_id' => $minor->id]);
    $offer = Offer::factory()->create(['club_id' => $club->id, 'position' => 'striker', 'age_min' => 14, 'age_max' => 30]);
    $offer->publish();
    $application = Application::submit($minor, $offer->fresh());
    test()->actingAs($staff)->post(route('messages.application', $application), ['body' => 'Thanks for applying.'])->assertSessionHasNoErrors();

    return [$club, $staff, $minor->fresh(), $guardian, $link, Conversation::sole(), $application];
}

function grSend($test, User $user, Conversation $c, string $body = 'Hello from the family.')
{
    return $test->actingAs($user)->post(route('messages.send', $c), ['body' => $body]);
}

it('lets the parent or guardian reply while the link counts, marked for the club, the child and themselves', function () {
    [, $staff, $minor, $guardian, , $c] = grSetup();
    expect(msgProps($this, $guardian, ['c' => $c->id])['thread'])->toMatchArray(['role' => 'guardian', 'ward' => 'Kofi Junior', 'block' => null]);
    msgProps($this, $minor, ['c' => $c->id]); // the child read the club's message (and its bell)
    $this->travel(1)->minutes(); // and closed it (an open conversation rings no bell, B51)

    grSend($this, $guardian, $c, "  Kofi's mother here:\r\n  we can come on Saturday.  ")->assertSessionHasNoErrors()->assertRedirect(route('messages', ['c' => $c->id]));
    $message = $c->messages()->latest('id')->first();
    expect($message->user_id)->toBe($guardian->id)->and($message->by_guardian)->toBeTrue()
        ->and($message->body)->toBe("Kofi's mother here:\n we can come on Saturday.");

    // The club sees who wrote (the guardian's own name) and for whom.
    $club = msgProps($this, $staff, ['c' => $c->id])['thread'];
    expect($club['show_authors'])->toBeTrue()
        ->and(collect($club['messages'])->last())->toMatchArray(['mine' => false, 'author' => 'Awa Mensah', 'guardian_of' => 'Kofi Junior'])
        ->and(collect($club['messages'])->first()['guardian_of'])->toBeNull(); // the club's own message
    // The child too, and the guardian on their own side.
    $child = msgProps($this, $minor, ['c' => $c->id])['thread'];
    expect($child['show_authors'])->toBeTrue()
        ->and(collect($child['messages'])->last())->toMatchArray(['mine' => false, 'author' => 'Awa Mensah', 'guardian_of' => 'Kofi Junior']);
    expect(collect(msgProps($this, $guardian, ['c' => $c->id])['thread']['messages'])->last())
        ->toMatchArray(['mine' => true, 'author' => 'Awa Mensah', 'guardian_of' => 'Kofi Junior']);

    // Bells: "New message from Awa Mensah, parent or guardian of Kofi Junior" for the club staff and the child.
    foreach ([$staff, $minor] as $reader) {
        expect($reader->notifications()->where('type', NewMessage::GUARDIAN_TYPE)->sole()->data)
            ->toMatchArray(['key' => 'notifications.guardian_message', 'params' => ['name' => 'Awa Mensah', 'ward' => 'Kofi Junior'], 'conversation_id' => $c->id]);
    }
    // Reading the conversation reads that bell too.
    msgProps($this, $staff, ['c' => $c->id]);
    expect($staff->unreadNotifications()->where('type', NewMessage::GUARDIAN_TYPE)->count())->toBe(0);

    // The club answers; the guardian's "Copy my data" marks their message.
    grSend($this, $staff, $c, 'See you on Saturday.')->assertSessionHasNoErrors();
    $export = $this->actingAs($guardian)->get(route('account.export'))->assertOk()->json('conversations');
    expect(collect($export)->firstWhere('id', $c->id)['messages'])->toContain(['from' => 'me', 'body' => "Kofi's mother here:\n we can come on Saturday.", 'by_parent_or_guardian' => true, 'sent_at' => $message->created_at->toIso8601String()]);
});

it('stops the parent or guardian when the link stops counting, and keeps the mark on what they wrote', function () {
    [, $staff, $minor, $guardian, $link, $c] = grSetup();
    grSend($this, $guardian, $c)->assertSessionHasNoErrors();

    // On hold: the copy is hidden, writing refused (404: not part of it any more).
    $link->forceFill(['on_hold_at' => now()])->save();
    grSend($this, $guardian, $c)->assertNotFound();
    expect($c->fresh()->load('participants')->sendBlockReason($guardian))->toBe('unavailable');
    $link->forceFill(['on_hold_at' => null])->save();
    grSend($this, $guardian, $c)->assertSessionHasNoErrors();

    // The child turns 18: no longer the guardian's to answer.
    $this->travel(3)->years();
    grSend($this, $guardian, $c)->assertNotFound();
    $this->travelBack();

    // The guardian's account is suspended.
    $guardian->forceFill(['status' => 'suspended'])->save();
    grSend($this, $guardian->fresh(), $c)->assertNotFound();
    $guardian->forceFill(['status' => 'active'])->save();
    grSend($this, $guardian->fresh(), $c)->assertSessionHasNoErrors();

    // The link ends: the copy goes; the club still sees the messages marked.
    $link->end($minor);
    grSend($this, $guardian, $c)->assertNotFound();
    $club = collect(msgProps($this, $staff, ['c' => $c->id])['thread']['messages']);
    expect($club->where('guardian_of', 'Kofi Junior')->count())->toBe(3)
        ->and($club->where('author', 'Awa Mensah')->count())->toBe(3);
});

it('never lets other members write there, nor the guardian start a conversation for the child', function () {
    [$club, $staff, $minor, $guardian, , $c, $application] = grSetup();
    $stranger = PlayerProfile::factory()->aged(30)->create()->user;
    $otherParent = User::factory()->create(['role' => 'player']);
    Guardian::factory()->create(['guardian_user_id' => $otherParent->id, 'minor_user_id' => PlayerProfile::factory()->minor(14)->create()->user_id]);
    foreach ([$stranger, $otherParent, User::factory()->role('agent')->create()] as $other) {
        grSend($this, $other, $c)->assertNotFound();
    }

    // No new conversation for the child: not through the child's application (404), nor by writing to the child.
    $this->actingAs($guardian)->post(route('messages.application', $application), ['body' => 'Hi'])->assertNotFound();
    $this->actingAs($guardian)->post(route('messages.contact', $minor), ['body' => 'Hi'])->assertSessionHasErrors(['message' => 'messages.errors.protected']);
    expect(Conversation::count())->toBe(1);

    // A direct conversation of the child (made before these rules, e.g. without a date of birth then): read only.
    $agent = User::factory()->role('agent')->create();
    $direct = Conversation::openDirect($agent, $minor);
    expect($direct->participants()->where('user_id', $guardian->id)->value('role'))->toBe(ConversationParticipant::GUARDIAN);
    grSend($this, $guardian, $direct)->assertSessionHasErrors(['message' => 'messages.errors.read_only']);
    expect(msgProps($this, $guardian, ['c' => $direct->id])['thread']['block'])->toBe('read_only');
});

it('keeps the other writers\' safety: block, an unverified club, B117 holding the club side only, reports', function () {
    [$club, $staff, $minor, $guardian, $link, $c, $application] = grSetup();

    // Blocked by anyone: nobody writes.
    $this->actingAs($minor)->post(route('messages.block', $c));
    grSend($this, $guardian, $c)->assertSessionHasErrors(['message' => 'messages.errors.blocked']);
    $this->actingAs($minor)->delete(route('messages.unblock', $c));

    // The club loses its verification: the conversation with a child stops for everyone but the reading.
    $club->forceFill(['verification_status' => 'rejected'])->save();
    grSend($this, $guardian, $c)->assertSessionHasErrors(['message' => 'messages.errors.protected']);
    $club->forceFill(['verification_status' => 'verified'])->save();

    // B117: the offer is reported for asking money: the club is stopped, the guardian (the child's side) is not.
    Report::create(['reporter_id' => $minor->id, 'reportable_type' => $application->offer->getMorphClass(), 'reportable_id' => $application->offer_id, 'type' => 'asks_for_money']);
    expect(Conversation::contextHeldForMoney($application->fresh()))->toBeTrue();
    grSend($this, $staff, $c, 'Pay 50,000 F')->assertSessionHasErrors(['message' => 'messages.errors.under_review']);
    grSend($this, $guardian, $c)->assertSessionHasNoErrors();

    // B102: a safety report of the conversation by the club, after the guardian wrote there, puts the link on hold.
    $this->actingAs($staff)->post(route('messages.report', $c), ['type' => 'harassment'])->assertSessionHasNoErrors();
    expect($link->fresh()->on_hold_at)->not->toBeNull();
    grSend($this, $guardian, $c)->assertNotFound();
});

it('never holds the child\'s own parent when the child (or another parent) reports the club conversation the parent wrote in (B300)', function () {
    [, , $minor, $guardian, $link, $c] = grSetup();
    $second = User::factory()->create(['role' => 'player']);
    $secondLink = Guardian::factory()->create(['guardian_user_id' => $second->id, 'minor_user_id' => $minor->id]);
    grSend($this, $guardian, $c)->assertSessionHasNoErrors();
    grSend($this, $second, $c, 'The other parent here.')->assertSessionHasNoErrors();

    $this->actingAs($minor)->post(route('messages.report', $c), ['type' => 'minor_safety', 'description' => 'The club asked me for my home address.'])->assertSessionHasNoErrors();
    $this->actingAs($second)->post(route('messages.report', $c), ['type' => 'harassment'])->assertSessionHasNoErrors();
    expect($link->fresh()->on_hold_at)->toBeNull()->and($secondLink->fresh()->on_hold_at)->toBeNull()
        ->and(Report::where('reportable_id', $c->id)->count())->toBe(2);
    grSend($this, $guardian, $c, 'Following this up.')->assertSessionHasNoErrors();
});

it('shares the Messages limiter with every writer', function () {
    $route = collect(app('router')->getRoutes())->first(fn ($r) => $r->getName() === 'messages.send');
    expect($route->gatherMiddleware())->toContain('throttle:messages');
});

it('lays the author line out in the page\'s direction with the names isolated, so Arabic reads "{parent} · parent of {child}" (B302)', function () {
    $page = file_get_contents(resource_path('js/pages/messages/index.tsx'));
    expect($page)->toContain('<b className="block text-[13px]" dir={pageDir}>')
        ->and($page)->toContain("<bdi>{m.author ?? t('messages.deleted_user')}</bdi>")
        ->and($page)->toContain("t('messages.guardian_of', { name: `\\u2068\${m.guardian_of || t('messages.deleted_user')}\\u2069` })");
    // The message text itself keeps its own direction (the bubble's dir="auto").
    expect(substr_count($page, 'whitespace-pre-line'))->toBeGreaterThanOrEqual(1)->and($page)->toContain('const pageDir = useDir();');
});
