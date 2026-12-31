<?php

use App\Models\AuditLog;
use App\Models\Club;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Guardian;
use App\Models\Message;
use App\Models\PhotoBooking;
use App\Models\PhotographerProfile;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Notifications\NewMessage;
use Database\Seeders\DemoSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Inertia\Testing\AssertableInertia as Assert;

// Network › Photographers: public directory of listed photographer profiles (declared, never "verified"), booking
// requests through Messages' safety rules (B50), photographers fill in their own profile (Photographer Pro is only a
// request: no payment system).

function phProps($test, ?User $user, array $query = []): array
{
    $out = null;
    ($user ? $test->actingAs($user) : $test)->get(route('photographers', $query))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $p->component('photographers/index');
            $out = $p->toArray()['props'];
        });

    return $out;
}

function phPhotographer(string $studio = 'Studio Lagune Sport', array $profile = []): User
{
    $user = User::factory()->create(['role' => 'photographer', 'name' => 'Kwame '.$studio, 'phone' => '+225 07'.random_int(10000000, 99999999)]);
    PhotographerProfile::create([
        'user_id' => $user->id, 'name' => $studio, 'city' => 'Abidjan', 'country' => 'CI',
        'services' => ['full_match', 'highlights'], 'rate_from' => 25000, 'rate_currency' => 'XOF', 'delivery_hours' => 48,
        'listed' => true, ...$profile,
    ]);

    return $user->fresh();
}

function phPlayer(int $age = 21): User
{
    return PlayerProfile::factory()->aged($age)->create(['position' => 'striker'])->user->fresh();
}

function phBooking(array $over = []): array
{
    return ['service' => 'full_match', 'match_date' => now()->addDays(10)->toDateString(), 'venue' => ' Stade  Robert Champroux ',
        'message' => "  Hello,\r\n please film our match.  ", ...$over];
}

function phForm(array $over = []): array
{
    return ['name' => '  Moussa   Films ', 'city' => 'Dakar', 'country' => 'SN', 'services' => ['drone', 'full_match', 'drone'],
        'rate_from' => 30000, 'rate_currency' => 'XOF', 'delivery_hours' => 72, 'listed' => true, 'pro_requested' => false, ...$over];
}

it('shows listed photographer profiles to guests, without private data, never as checked, and is a built page', function () {
    $shown = phPhotographer('Studio Lagune Sport');
    phPhotographer('Hidden Studio', ['listed' => false]);
    phPhotographer('Suspended Studio')->forceFill(['status' => 'suspended'])->save();
    // A profile left on an account that is no longer a photographer is not shown.
    phPhotographer('Now A Player')->forceFill(['role' => 'player'])->save();
    User::factory()->create(['role' => 'photographer', 'name' => 'No Profile Yet']);

    $props = phProps($this, null);
    expect(collect($props['photographers'])->pluck('name')->all())->toBe(['Studio Lagune Sport'])
        ->and($props['photographers'][0])->toMatchArray([
            'id' => $shown->id, 'city' => 'Abidjan', 'country' => 'CI', 'services' => ['full_match', 'highlights'],
            'rate_from' => 25000, 'rate_currency' => 'XOF', 'delivery_hours' => 48, 'checked' => false,
        ])
        ->and($props['viewer'])->toBe(['id' => null, 'isPhotographer' => false, 'bookBlock' => null, 'club' => null, 'isTeam' => false])
        ->and($props['myProfile'])->toBeNull();
    $json = json_encode($props['photographers']);
    expect($json)->not->toContain($shown->email)->not->toContain(substr($shown->phone, 5))->not->toContain('Kwame');

    // No longer a "Coming soon" page.
    expect(collect(json_decode(file_get_contents(base_path('routes/pages.json')), true))->firstWhere('id', 'photographers')['built'])->toBeTrue();
});

it('says "checked" only after an admin checked the profile, and a new name, city or country clears it', function () {
    $user = phPhotographer();
    $profile = $user->photographerProfile;
    expect(fn () => $profile->markChecked(phPlayer()))->toThrow(AuthorizationException::class);

    $admin = User::factory()->create(['role' => 'admin']);
    $profile->markChecked($admin);
    expect(phProps($this, null)['photographers'][0]['checked'])->toBeTrue()
        ->and(AuditLog::where('action', 'photographer.checked')->count())->toBe(1);

    // Services, rates and delivery are the photographer's own offer; the studio's name and place are what the team
    // checked (B149).
    $profile->update(['services' => ['highlights'], 'rate_from' => 40000, 'delivery_hours' => 24]);
    expect($profile->fresh()->checked_at)->not->toBeNull();
    $profile->update(['city' => 'Bouaké']);
    expect($profile->fresh()->checked_at)->toBeNull();
    $profile->markChecked($admin);
    $profile->update(['name' => 'Another Studio']);
    expect($profile->fresh()->checked_at)->toBeNull();
});

it('lets a photographer fill in and edit their own profile, and ask for Photographer Pro without paying', function () {
    $user = User::factory()->create(['role' => 'photographer']);
    expect(phProps($this, $user)['myProfile'])->toBeNull();

    $this->actingAs($user)->put(route('photographers.profile'), phForm())->assertRedirect(route('photographers'))->assertSessionHasNoErrors();
    $profile = $user->photographerProfile()->first();
    expect($profile)->toMatchArray(['name' => 'Moussa Films', 'city' => 'Dakar', 'country' => 'SN', 'rate_from' => 30000,
        'rate_currency' => 'XOF', 'delivery_hours' => 72, 'listed' => true])
        // In the list's order, without repeats.
        ->and($profile->services)->toBe(['full_match', 'drone'])
        ->and($profile->pro_requested_at)->toBeNull();

    // Photographer Pro: a request only, the first date is kept; no rate → no currency; hidden.
    $this->actingAs($user)->put(route('photographers.profile'), phForm(['pro_requested' => true]))->assertSessionHasNoErrors();
    $requested = $profile->fresh()->pro_requested_at;
    expect($requested)->not->toBeNull();
    $this->travel(2)->days();
    $this->actingAs($user)->put(route('photographers.profile'), phForm(['pro_requested' => true, 'rate_from' => null, 'listed' => false]))
        ->assertSessionHasNoErrors();
    $profile->refresh();
    expect($profile->pro_requested_at->equalTo($requested))->toBeTrue()
        ->and($profile->rate_from)->toBeNull()->and($profile->rate_currency)->toBeNull()
        ->and($profile->listed)->toBeFalse()
        ->and(PhotographerProfile::count())->toBe(1);

    $props = phProps($this, $user);
    expect($props['photographers'])->toBe([])
        ->and($props['myProfile'])->toMatchArray(['name' => 'Moussa Films', 'listed' => false])
        ->and($props['myProfile']['pro_requested_at'])->not->toBeNull()
        ->and($props['viewer']['isPhotographer'])->toBeTrue();
});

it('validates the photographer profile with translation keys', function () {
    $user = User::factory()->create(['role' => 'photographer']);
    $save = fn (array $over) => $this->actingAs($user)->put(route('photographers.profile'), phForm($over));
    $save(['name' => '   '])->assertSessionHasErrors(['name' => 'photographers.errors.name']);
    $save(['name' => str_repeat('a', 81)])->assertSessionHasErrors(['name' => 'photographers.errors.name']);
    $save(['city' => ''])->assertSessionHasErrors(['city' => 'photographers.errors.city']);
    $save(['country' => 'XX'])->assertSessionHasErrors(['country' => 'photographers.errors.country']);
    $save(['services' => []])->assertSessionHasErrors(['services' => 'photographers.errors.services']);
    $save(['services' => ['wedding']])->assertSessionHasErrors(['services.0' => 'photographers.errors.services']);
    $save(['rate_from' => -5])->assertSessionHasErrors(['rate_from' => 'photographers.errors.rate']);
    $save(['rate_from' => 'cheap'])->assertSessionHasErrors(['rate_from' => 'photographers.errors.rate']);
    $save(['rate_currency' => 'BTC'])->assertSessionHasErrors(['rate_currency' => 'photographers.errors.currency']);
    $save(['rate_currency' => null])->assertSessionHasErrors(['rate_currency' => 'photographers.errors.currency']);
    $save(['delivery_hours' => 7])->assertSessionHasErrors(['delivery_hours' => 'photographers.errors.delivery']);
    expect(PhotographerProfile::count())->toBe(0);
});

it('keeps other accounts, suspended photographers and guests from editing a profile', function () {
    $this->put(route('photographers.profile'), phForm())->assertRedirect();
    $this->actingAs(phPlayer())->put(route('photographers.profile'), phForm())->assertForbidden();
    $this->actingAs(User::factory()->create(['role' => 'agent']))->put(route('photographers.profile'), phForm())->assertForbidden();
    $suspended = User::factory()->create(['role' => 'photographer', 'status' => 'suspended']);
    $this->actingAs($suspended)->put(route('photographers.profile'), phForm())->assertForbidden();
    expect(PhotographerProfile::count())->toBe(0);
});

it('sends a booking request as a message in Messages, with its details on the message and in the header', function () {
    $photographer = phPhotographer();
    $player = phPlayer();

    $this->actingAs($player)->post(route('photographers.book', $photographer), phBooking())
        ->assertRedirect(route('messages', ['c' => Conversation::sole()->id]))->assertSessionHasNoErrors();
    $booking = PhotoBooking::sole();
    $conversation = Conversation::sole();
    expect($booking)->toMatchArray(['photographer_user_id' => $photographer->id, 'requester_user_id' => $player->id, 'club_id' => null,
        'service' => 'full_match', 'venue' => 'Stade Robert Champroux', 'conversation_id' => $conversation->id])
        ->and($conversation->club_id)->toBeNull()
        ->and(Message::sole()->body)->toBe("Hello,\n please film our match.")
        ->and($booking->message_id)->toBe(Message::sole()->id)
        ->and($photographer->unreadNotifications()->where('type', NewMessage::TYPE)->count())->toBe(1);

    // Both sides see the request's service and date on the message and in the header.
    $date = $booking->match_date->toDateString();
    $thread = $this->actingAs($photographer)->get(route('messages', ['c' => $conversation->id]))->inertiaProps('thread');
    expect($thread['context'])->toBe(['type' => 'booking', 'service' => 'full_match', 'date' => $date])
        ->and($thread['messages'][0]['booking'])->toBe(['service' => 'full_match', 'date' => $date, 'venue' => 'Stade Robert Champroux'])
        ->and($thread['kind'])->toBe('player');
    $thread = $this->actingAs($player)->get(route('messages', ['c' => $conversation->id]))->inertiaProps('thread');
    expect($thread['title'])->toBe($photographer->name)->and($thread['kind'])->toBe('photographer')->and($thread['country'])->toBe('CI');

    // Same request twice: refused; another service the same day: a new message in the same conversation, shown last.
    $this->actingAs($player)->post(route('photographers.book', $photographer), phBooking())
        ->assertSessionHasErrors(['book' => 'photographers.errors.already_requested']);
    $this->actingAs($player)->post(route('photographers.book', $photographer), phBooking(['service' => 'highlights', 'match_date' => now()->addDays(5)->toDateString()]))
        ->assertSessionHasNoErrors();
    expect(PhotoBooking::count())->toBe(2)->and(Conversation::count())->toBe(1)->and(Message::count())->toBe(2);
    $header = collect($this->actingAs($player)->get(route('messages'))->inertiaProps('conversations'))->firstWhere('id', $conversation->id);
    expect($header['context'])->toBe(['type' => 'booking', 'service' => 'highlights', 'date' => now()->addDays(5)->toDateString()]);
});

it('shows the booked studio name next to the photographer\'s account name in Messages (B77)', function () {
    $photographer = phPhotographer('Moussa Films');
    $player = phPlayer();
    $this->actingAs($player)->post(route('photographers.book', $photographer), phBooking())->assertSessionHasNoErrors();
    $conversation = Conversation::sole();

    $thread = $this->actingAs($player)->get(route('messages', ['c' => $conversation->id]))->inertiaProps('thread');
    $item = collect($this->actingAs($player)->get(route('messages'))->inertiaProps('conversations'))->firstWhere('id', $conversation->id);
    expect($thread)->toMatchArray(['title' => $photographer->name, 'studio' => 'Moussa Films', 'kind' => 'photographer'])
        ->and($item['studio'])->toBe('Moussa Films')
        // No private data added: no email or phone of the photographer.
        ->and(json_encode($thread))->not->toContain($photographer->email)->not->toContain(substr($photographer->phone, 5));
    // The photographer's own side shows the booker, without a studio.
    expect($this->actingAs($photographer)->get(route('messages', ['c' => $conversation->id]))->inertiaProps('thread.studio'))->toBeNull();
    // Booked once: still shown after the photographer hides the profile from the directory.
    $photographer->photographerProfile->update(['listed' => false]);
    expect($this->actingAs($player)->get(route('messages', ['c' => $conversation->id]))->inertiaProps('thread.studio'))->toBe('Moussa Films');

    // A hidden profile is not named in a conversation without a booking request (e.g. Coaches/Agents-style contact).
    $other = phPhotographer('Hidden Studio', ['listed' => false]);
    $coach = User::factory()->create(['role' => 'coach']);
    $direct = Conversation::openDirect($coach, $other);
    expect($this->actingAs($coach)->get(route('messages', ['c' => $direct->id]))->inertiaProps('thread.studio'))->toBeNull();
    $other->photographerProfile->update(['listed' => true]);
    expect($this->actingAs($coach)->get(route('messages', ['c' => $direct->id]))->inertiaProps('thread.studio'))->toBe('Hidden Studio');
});

it('validates the booking request with translation keys', function () {
    $photographer = phPhotographer();
    $player = phPlayer();
    $book = fn (array $over) => $this->actingAs($player)->post(route('photographers.book', $photographer), phBooking($over));
    $book(['service' => 'drone'])->assertSessionHasErrors(['service' => 'photographers.errors.service']); // not offered
    $book(['match_date' => ''])->assertSessionHasErrors(['match_date' => 'photographers.errors.date_required']);
    $book(['match_date' => today()->toDateString()])->assertSessionHasErrors(['match_date' => 'photographers.errors.date_invalid']);
    $book(['match_date' => today()->addDays(400)->toDateString()])->assertSessionHasErrors(['match_date' => 'photographers.errors.date_invalid']);
    $book(['venue' => '  '])->assertSessionHasErrors(['venue' => 'photographers.errors.venue']);
    $book(['venue' => str_repeat('a', 121)])->assertSessionHasErrors(['venue' => 'photographers.errors.venue']);
    $book(['message' => '   '])->assertSessionHasErrors(['message' => 'photographers.errors.message_required']);
    $book(['message' => str_repeat('a', Message::MAX_LENGTH + 1)])->assertSessionHasErrors(['message' => 'photographers.errors.message_invalid']);
    expect(PhotoBooking::count())->toBe(0)->and(Conversation::count())->toBe(0);
});

it('only books listed photographers, and refuses guests, oneself and suspended accounts', function () {
    $photographer = phPhotographer();
    $hidden = phPhotographer('Hidden Studio', ['listed' => false]);
    $suspended = phPhotographer('Suspended Studio');
    $suspended->forceFill(['status' => 'suspended'])->save();
    $player = phPlayer();

    $this->post(route('photographers.book', $photographer), phBooking())->assertRedirect();
    $this->actingAs($player)->post(route('photographers.book', $hidden), phBooking())->assertNotFound();
    $this->actingAs($player)->post(route('photographers.book', $suspended), phBooking())->assertNotFound();
    $this->actingAs($player)->post(route('photographers.book', $player), phBooking())->assertNotFound();
    $this->actingAs($photographer)->post(route('photographers.book', $photographer), phBooking())
        ->assertSessionHasErrors(['book' => 'photographers.errors.own']);
    $player->forceFill(['status' => 'suspended'])->save();
    $this->actingAs($player)->post(route('photographers.book', $photographer), phBooking())
        ->assertSessionHasErrors(['book' => 'messages.errors.suspended']);
    expect(PhotoBooking::count())->toBe(0)->and(Conversation::count())->toBe(0);
});

it('keeps under-18s (even with a guardian) and players without a date of birth from booking; the guardian books from their own account (B50, Q19)', function () {
    $photographer = phPhotographer();
    $minor = phPlayer(15);
    // Guardians are player accounts with no date of birth (Q10): a consented guardian counts as an adult (Q19, B76).
    $guardian = User::factory()->create(['role' => 'player']);
    $link = Guardian::create(['guardian_user_id' => $guardian->id, 'minor_user_id' => $minor->id, 'relationship' => 'parent', 'consent_at' => now()]);
    $noBirthDate = PlayerProfile::factory()->create(['date_of_birth' => null])->user->fresh();

    expect(phProps($this, $minor)['viewer']['bookBlock'])->toBe('minor')
        ->and(phProps($this, $noBirthDate)['viewer']['bookBlock'])->toBe('clubs_only');
    $this->actingAs($minor)->post(route('photographers.book', $photographer), phBooking())
        ->assertSessionHasErrors(['book' => 'photographers.errors.minor']);
    $this->actingAs($noBirthDate)->post(route('photographers.book', $photographer), phBooking())
        ->assertSessionHasErrors(['book' => 'messages.errors.clubs_only']);
    expect(PhotoBooking::count())->toBe(0)->and(Conversation::count())->toBe(0);

    // The guardian (an adult) books in their own name: the minor is not in the conversation.
    expect(phProps($this, $guardian)['viewer']['bookBlock'])->toBeNull();
    $this->actingAs($guardian)->post(route('photographers.book', $photographer), phBooking())->assertSessionHasNoErrors();
    expect(Conversation::sole()->participants()->pluck('user_id')->sort()->values()->all())
        ->toBe(collect([$guardian->id, $photographer->id])->sort()->values()->all());
    // And the photographer still can't write first to the minor (Messages rules unchanged).
    $this->actingAs($photographer)->post(route('messages.contact', $minor), ['body' => 'Hello'])
        ->assertSessionHasErrors(['message' => 'messages.errors.protected']);
    // The photographer answers the guardian.
    $this->actingAs($photographer)->post(route('messages.send', Conversation::sole()), ['body' => 'Available'])->assertSessionHasNoErrors();

    // Consent withdrawn: the guardian is of unknown age again and can't book.
    $link->update(['consent_at' => null]);
    expect(phProps($this, $guardian)['viewer']['bookBlock'])->toBe('clubs_only');
    $this->actingAs($guardian)->post(route('photographers.book', $photographer), phBooking(['service' => 'highlights']))
        ->assertSessionHasErrors(['book' => 'messages.errors.clubs_only']);
    expect(PhotoBooking::count())->toBe(1);
});

it('lets club staff book for their club, in the club\'s conversation with the photographer', function () {
    $photographer = phPhotographer();
    $club = Club::factory()->verified()->create(['name' => 'FC Test']);
    $staff = User::factory()->create(['role' => 'club']);
    $colleague = User::factory()->create(['role' => 'club']);
    $club->members()->attach([$staff->id => ['member_role' => 'owner'], $colleague->id => ['member_role' => 'staff']]);

    expect(phProps($this, $staff)['viewer']['club'])->toBe('FC Test');
    $this->actingAs($staff)->post(route('photographers.book', $photographer), phBooking())->assertSessionHasNoErrors();
    $conversation = Conversation::sole();
    expect(PhotoBooking::sole()->club_id)->toBe($club->id)
        ->and($conversation->club_id)->toBe($club->id)
        ->and($conversation->participants()->where('role', ConversationParticipant::CLUB)->pluck('user_id')->sort()->values()->all())
        ->toBe(collect([$staff->id, $colleague->id])->sort()->values()->all());
    // The same request by a colleague counts as the club's: refused.
    $this->actingAs($colleague)->post(route('photographers.book', $photographer), phBooking())
        ->assertSessionHasErrors(['book' => 'photographers.errors.already_requested']);
    $thread = $this->actingAs($photographer)->get(route('messages', ['c' => $conversation->id]))->inertiaProps('thread');
    expect($thread['title'])->toBe('FC Test')->and($thread['context']['type'])->toBe('booking');
});

it('refuses a booking request in a blocked conversation', function () {
    $photographer = phPhotographer();
    $player = phPlayer();
    $this->actingAs($player)->post(route('photographers.book', $photographer), phBooking())->assertSessionHasNoErrors();
    $this->actingAs($photographer)->post(route('messages.block', Conversation::sole()))->assertRedirect();

    $this->actingAs($player)->post(route('photographers.book', $photographer), phBooking(['service' => 'highlights']))
        ->assertSessionHasErrors(['book' => 'messages.errors.blocked']);
    expect(PhotoBooking::count())->toBe(1);
});

it('opens "Report this profile" from a photographer card; Protect\'s report form still takes a prefilled name', function () {
    // "Report this profile" (decisions.md 2026-12-31) replaced the card's link to Protect: ProfileReportsTest.
    $page = file_get_contents(resource_path('js/pages/photographers/index.tsx'));
    expect($page)->toContain("route('profiles.report', { directory: 'photographer', user: p.id })")->toContain('<ReportProfileButton')
        ->not->toContain('?report=');
    $this->get(route('protect', ['report' => 'Studio Lagune Sport', 'type' => 'fake_profile']))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('prefill', 'Studio Lagune Sport')->where('prefillType', 'fake_profile'));
});

it('seeds the demo photographers once and keeps the photographers\' own changes', function () {
    $this->seed(DemoSeeder::class);
    $main = User::where('email', 'photographer@example.com')->first();
    expect($main->photographerProfile->name)->toBe('Studio Lagune Sport')
        ->and(PhotographerProfile::inDirectory()->count())->toBe(6)
        ->and(PhotographerProfile::whereNotNull('checked_at')->count())->toBe(0)
        ->and(AuditLog::where('action', DemoSeeder::PHOTOGRAPHERS_SEEDED_ACTION)->count())->toBe(1);
    // Yaya's demo conversation with the photographer starts with a booking request.
    $booking = PhotoBooking::sole();
    expect($booking->requester->email)->toBe('test@example.com')->and($booking->message_id)->not->toBeNull();

    $main->photographerProfile->update(['listed' => false, 'city' => 'Bouaké']);
    User::where('email', 'kofi.lens@example.com')->first()->delete();
    $this->seed(DemoSeeder::class);
    expect($main->photographerProfile()->first())->toMatchArray(['listed' => false, 'city' => 'Bouaké'])
        ->and(User::where('email', 'kofi.lens@example.com')->exists())->toBeFalse()
        ->and(PhotographerProfile::count())->toBe(5)
        ->and(PhotoBooking::count())->toBe(1);
});

it('exports the photographer profile and booking requests with the account data, and erases them with the account', function () {
    $photographer = phPhotographer();
    $player = phPlayer();
    $this->actingAs($player)->post(route('photographers.book', $photographer), phBooking())->assertSessionHasNoErrors();
    $this->actingAs($photographer)->getJson(route('account.export'))->assertOk()
        ->assertJsonPath('photographerProfile.name', 'Studio Lagune Sport')
        ->assertJsonPath('photoBookingsReceived.0.service', 'full_match');
    $this->actingAs($player)->getJson(route('account.export'))->assertOk()
        ->assertJsonPath('photoBookingsMade.0.venue', 'Stade Robert Champroux');

    $photographer->delete();
    expect(PhotographerProfile::count())->toBe(0)->and(PhotoBooking::count())->toBe(0)
        // The player keeps the conversation, with the other side shown as "Deleted user".
        ->and(Conversation::count())->toBe(1);
});

it('has every photographers text in all 8 languages, read from the page', function () {
    $dir = base_path('../packages/shared/src/i18n/locales');
    $source = file_get_contents(resource_path('js/pages/photographers/index.tsx')).file_get_contents(app_path('Http/Controllers/PhotographersController.php'))
        .file_get_contents(app_path('Models/PhotoBooking.php'));
    preg_match_all("/'((?:photographers|agents|passport|opportunities|home|nav|messages)(?:\\.[a-z_]+)+)'/", $source, $m);
    // Route names and the plural key (photographers.count.one/other...) are not texts.
    $texts = array_diff($m[1], ['photographers.book', 'photographers.profile', 'photographers.more', 'photographers.count']);
    $keys = array_unique([...$texts, 'photographers.count.other', 'messages.context.booking', 'photo_services.full_match',
        'photo_services.highlights', 'photo_services.photo_shoot', 'photo_services.drone', 'messages.errors.suspended', 'messages.errors.clubs_only']);
    expect(count($keys))->toBeGreaterThan(50);
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $messages = json_decode(file_get_contents("$dir/$lang.json"), true);
        expect(array_values(array_filter($keys, fn ($k) => ! isset($messages[$k]))))->toBe([], "$lang is missing keys");
        expect($messages['photographers.card.delivery'])->toContain('{hours}');
    }
    // Never "verified" on the page: the hero subtitle is the prototype's without that word.
    expect(json_decode(file_get_contents("$dir/en.json"), true)['photographers.hero.subtitle'])->not->toContain('verified');
});
