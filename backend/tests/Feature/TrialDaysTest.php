<?php

use App\Exceptions\TrialDayRefused;
use App\Models\AuditLog;
use App\Models\Club;
use App\Models\Conversation;
use App\Models\Guardian;
use App\Models\PlayerProfile;
use App\Models\Report;
use App\Models\TrialDay;
use App\Models\TrialDayRegistration;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Inertia\Testing\AssertableInertia as Assert;

// Football › Trial days: verified clubs/academies post free in-person events (texts checked: no fees, no "guaranteed"
// contract or visa, no outside contact); players register (date of birth, age range Q16, consented guardian for
// under-18s who get a copy, one per event, capacity), withdraw; clubs see registrations, cancel, write in Messages;
// a report for money hides the event pending review.

function tdClub(bool $verified = true, string $role = 'club'): array
{
    $club = ($verified ? Club::factory()->verified() : Club::factory())->create(['country' => 'BE']);
    $staff = User::factory()->role($role)->create();
    $club->members()->attach($staff->id, ['member_role' => 'owner']);

    return [$club, $staff];
}

function tdDay(?Club $club = null, array $over = []): TrialDay
{
    $club ??= tdClub()[0];
    $day = new TrialDay(array_merge([
        'club_id' => $club->id, 'title' => 'Pro player trial day', 'city' => 'Abidjan', 'country' => 'CI',
        'event_date' => now()->addDays(10)->toDateString(), 'start_time' => '09:00', 'age_min' => 18, 'age_max' => 24,
        'capacity' => 20, 'description' => 'Two sessions and a match. Bring boots.', 'free_trial_declared' => true,
    ], $over));
    $day->save();

    return $day;
}

function tdPlayer(int $age = 21): User
{
    return PlayerProfile::factory()->aged($age)->create(['position' => 'striker', 'residence_country' => 'CI'])->user->fresh();
}

function tdProps($test, ?User $user, array $query = []): array
{
    $out = null;
    ($user ? $test->actingAs($user) : $test)->get(route('trial_days', $query))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $p->component('trial-days/index');
            $out = $p->toArray()['props'];
        });

    return $out;
}

function tdPost(array $over = []): array
{
    return array_merge([
        'title' => 'U17–U21 trial day', 'city' => 'Dakar', 'country' => 'SN', 'venue' => 'Stade Iba Mar Diop',
        'event_date' => now()->addDays(14)->toDateString(), 'start_time' => '09:00', 'position' => null,
        'age_min' => 16, 'age_max' => 20, 'capacity' => 40, 'description' => 'Warm-up, small-sided games, then a match.',
        'free_trial_declared' => true,
    ], $over);
}

it('shows open events of verified clubs to everyone, per role, never other ones', function (?string $role, string $mode) {
    $open = tdDay();
    [$lost] = tdClub();
    $unverified = tdDay($lost);
    $lost->forceFill(['verification_status' => 'pending'])->save(); // the club lost its verification
    $past = tdDay(null, ['event_date' => now()->addDay()->toDateString()]);
    $past->forceFill(['event_date' => now()->subDay()->toDateString()])->saveQuietly();
    $cancelled = tdDay();
    $cancelled->forceFill(['status' => 'cancelled'])->save();
    $hidden = tdDay();
    $hidden->hideBySystem('test');
    // A builder update that skips the model rules still never shows (scopePubliclyVisible re-checks).
    $sneaky = tdDay();
    TrialDay::whereKey($sneaky->id)->toBase()->update(['free_trial_declared' => false]);

    $user = match ($role) {
        null => null,
        'player' => tdPlayer(),
        default => User::factory()->role($role)->create(),
    };
    $props = tdProps($this, $user);
    expect($props['mode'])->toBe($mode)
        ->and(collect($props['events'])->pluck('id')->all())->toBe([$open->id])
        ->and($props['events'][0])->toMatchArray(['city' => 'Abidjan', 'time' => '09:00', 'spots_left' => 20, 'status' => 'published', 'open' => true])
        ->and($props['events'][0]['club'])->toMatchArray(['country' => 'BE']);
})->with([
    'guest' => [null, 'guest'],
    'player' => ['player', 'player'],
    'club' => ['club', 'club'],
    'academy' => ['academy', 'club'],
    'coach' => ['coach', 'other'],
    'agent' => ['agent', 'other'],
]);

it('lets a member of a verified club post a free trial day (audit log), with every rule checked', function () {
    [$club, $staff] = tdClub();
    $this->actingAs($staff)->post(route('trial_days.store'), tdPost(['club_id' => $club->id]))
        ->assertSessionHasNoErrors()->assertRedirect();
    $day = TrialDay::sole();
    expect($day)->toMatchArray(['status' => 'published', 'created_by' => $staff->id, 'city' => 'Dakar', 'capacity' => 40, 'free_trial_declared' => true])
        ->and($day->published_at)->not->toBeNull()
        ->and(AuditLog::where('action', 'trial_day.published')->where('actor_id', $staff->id)->exists())->toBeTrue();

    // Free declaration, dates, ages, capacity.
    $this->actingAs($staff)->post(route('trial_days.store'), tdPost(['club_id' => $club->id, 'free_trial_declared' => false]))
        ->assertSessionHasErrors(['free_trial_declared' => 'trial_days.errors.free_trial']);
    $this->actingAs($staff)->post(route('trial_days.store'), tdPost(['club_id' => $club->id, 'event_date' => now()->subDay()->toDateString()]))
        ->assertSessionHasErrors(['event_date' => 'trial_days.errors.date']);
    $this->actingAs($staff)->post(route('trial_days.store'), tdPost(['club_id' => $club->id, 'age_min' => 20, 'age_max' => 16]))
        ->assertSessionHasErrors(['age_max' => 'trial_days.errors.age_range']);
    $this->actingAs($staff)->post(route('trial_days.store'), tdPost(['club_id' => $club->id, 'capacity' => 0]))
        ->assertSessionHasErrors(['capacity' => 'trial_days.errors.capacity']);
    $this->actingAs($staff)->post(route('trial_days.store'), tdPost(['club_id' => $club->id, 'start_time' => '25:00']))
        ->assertSessionHasErrors(['start_time' => 'trial_days.errors.time']);
    expect(TrialDay::count())->toBe(1);
});

it('refuses texts asking for money, promising a guaranteed contract or visa, or giving an outside contact', function (string $field, string $text, string $reason) {
    [$club, $staff] = tdClub();
    $this->actingAs($staff)->post(route('trial_days.store'), tdPost(['club_id' => $club->id, $field => $text]))
        ->assertSessionHasErrors([$field => 'trial_days.errors.'.$reason]);
    expect(TrialDay::count())->toBe(0);
})->with([
    'fee' => ['description', 'Registration fee: 25 000 F to pay on arrival.', 'asks_for_money'],
    'french fee' => ['description', 'Frais de participation : 10 000 FCFA à payer avant le test.', 'asks_for_money'],
    'guaranteed contract' => ['title', 'Guaranteed contract in Europe', 'guarantee'],
    'guaranteed visa' => ['description', 'Visa guaranteed for the best players.', 'guarantee'],
    'whatsapp' => ['description', 'Questions? WhatsApp +221 77 123 45 67', 'outside_contact'],
    'venue link' => ['venue', 'See www.example-academy.com/trial', 'outside_contact'],
    // B114: the city is free text too.
    'city phone' => ['city', 'Dakar WhatsApp +221 77 123 45 67', 'outside_contact'],
    'city fee' => ['city', 'Dakar, fee 5000 F', 'asks_for_money'],
    // B227: requests the B90 exemptions let through; B229: Orange Money written "OM".
    'momo as a verb' => ['description', 'Momo me 20k before the trial.', 'asks_for_money'],
    'deposit deadline and an amount' => ['description', 'Délai de dépôt : 25 000 F avant vendredi', 'asks_for_money'],
    'never pay late' => ['description', 'Never pay late: 25 000 F before Friday', 'asks_for_money'],
    'OM' => ['description', "Fais un OM de 25 000 au coach avant l'essai", 'asks_for_money'],
    // B227 (re-opened): an amount in words after "momo me"; B234: "OM me", words between a guarantee and the contract.
    'momo me, amount in words' => ['description', 'Momo me fifty dollars to confirm your place.', 'asks_for_money'],
    'OM me' => ['description', 'OM me 20 000 F before the trial.', 'asks_for_money'],
    'guarantee with a word between' => ['title', 'Guaranteed pro contract after one season', 'guarantee'],
    'guarantee after the noun' => ['description', 'Contrat professionnel garanti pour les meilleurs.', 'guarantee'],
    // B236: a registration amount in other words and languages; look-alike digits after more phone words.
    'registration amount in French' => ['description', "Salaire versé seulement après l'inscription de 50 000 F", 'asks_for_money'],
    'registration, 50k' => ['description', 'Salary paid only after the 50k registration.', 'asks_for_money'],
    'look-alike digits after Appelle le' => ['description', 'Appelle le 77 l23 4S 67', 'outside_contact'],
    'look-alike digits after Llama al' => ['description', 'Llama al 77 l23 4S 67 para la prueba.', 'outside_contact'],
    // B235: a condition is still a request.
    'registration asked in a condition' => ['description', "You can't play if you don't pay the 50 000 F registration.", 'asks_for_money'],
    // B238: a control character inside a word or a number no longer hides them.
    'NUL inside send' => ['description', "To be selected, se\u{0}nd 20000 F to the coordinator before the test.", 'asks_for_money'],
    'control character inside a phone number' => ['description', "For the details call 77 123\u{1F}45 67 tonight.", 'outside_contact'],
]);

it('accepts women\'s categories, advice not to pay and a club that pays the registration (B235)', function (string $text) {
    [$club, $staff] = tdClub();
    $this->actingAs($staff)->post(route('trial_days.store'), tdPost(['club_id' => $club->id, 'description' => $text]))
        ->assertSessionHasNoErrors()->assertRedirect();
    expect(TrialDay::sole()->description)->toBe($text);
})->with([
    'U17 F' => ["Girls' trial day. U17 F registration on site from 8:00, bring your boots."],
    'advice' => ['Free trial day. We never ask for a 50 000 F registration: report anyone who does.'],
    'French advice' => ['Ne paie jamais une inscription de 50 000 F.'],
    'the federation pays' => ['The federation pays the $50 registration for every player.'],
    'paid by the club' => ['The 50 000 F registration is paid by the club.'],
    'ordinals after Llama' => ['Llama: 1a, 2a, 3a y 4a.'],
    'decades after Call' => ['Call: 10s, 20s, 30s and 40s veterans.'],
]);

it('re-checks the rules in the model: unverified club, no free declaration, past date, unsafe text', function () {
    [$club] = tdClub(false);
    expect(fn () => tdDay($club))->toThrow(TrialDayRefused::class, 'club_not_verified');
    expect(fn () => tdDay(null, ['free_trial_declared' => false]))->toThrow(TrialDayRefused::class, 'free_trial_not_declared');
    expect(fn () => tdDay(null, ['event_date' => now()->subDay()->toDateString()]))->toThrow(TrialDayRefused::class, 'date_passed');
    expect(fn () => tdDay(null, ['description' => 'Pay 50 euros by Western Union to take part.']))->toThrow(TrialDayRefused::class, 'asks_for_money');
    expect(fn () => tdDay(null, ['city' => 'Abidjan, call +225 07 00 00 00 00']))->toThrow(TrialDayRefused::class, 'outside_contact'); // B114
    $edited = tdDay();
    $edited->city = 'Abidjan recruit@example-club.com';
    expect(fn () => $edited->save())->toThrow(TrialDayRefused::class, 'outside_contact');

    // Other roles and unverified clubs cannot post.
    [$unverified, $staff] = tdClub(false);
    $this->actingAs($staff)->post(route('trial_days.store'), tdPost(['club_id' => $unverified->id]))
        ->assertSessionHasErrors(['club_id' => 'trial_days.errors.club_not_verified']);
    [$other] = tdClub();
    $this->actingAs($staff)->post(route('trial_days.store'), tdPost(['club_id' => $other->id]))->assertSessionHasErrors('club_id');
    $this->actingAs(tdPlayer())->post(route('trial_days.store'), tdPost(['club_id' => $other->id]))->assertForbidden();
    $this->actingAs(User::factory()->role('agent')->create())->post(route('trial_days.store'), tdPost(['club_id' => $other->id]))->assertForbidden();
    Auth::forgetGuards();
    $this->post(route('trial_days.store'), tdPost(['club_id' => $other->id]))->assertRedirect(route('login'));
    expect(fn () => TrialDay::post(tdPlayer(), ['club_id' => $other->id]))->toThrow(TrialDayRefused::class, 'not_a_member');
});

it('registers an adult player once, rings the club, and lets them withdraw and register again', function () {
    [$club, $staff] = tdClub();
    $day = tdDay($club);
    $player = tdPlayer(21);

    $this->actingAs($player)->post(route('trial_days.register', $day))->assertSessionHasNoErrors();
    $registration = TrialDayRegistration::sole();
    expect($registration)->toMatchArray(['status' => 'registered', 'user_id' => $player->id])
        ->and($staff->notifications()->sole()->data)->toMatchArray(['key' => 'notifications.trial_day_registered', 'trial_day_id' => $day->id])
        ->and($staff->notifications()->sole()->data)->not->toHaveKey('ward_id');

    // One per event.
    $this->actingAs($player)->post(route('trial_days.register', $day))->assertSessionHasErrors(['register' => 'trial_days.errors.already_registered']);
    expect(TrialDayRegistration::count())->toBe(1);

    $props = tdProps($this, $player);
    expect($props['events'][0])->toMatchArray(['spots_left' => 19, 'registration' => ['id' => $registration->id, 'status' => 'registered'], 'block' => null])
        ->and(collect($props['registrations'])->pluck('id')->all())->toBe([$day->id]);

    $this->actingAs($player)->delete(route('trial_days.withdraw', $day))->assertSessionHasNoErrors();
    expect($registration->fresh())->toMatchArray(['status' => 'withdrawn'])->and($registration->fresh()->withdrawn_at)->not->toBeNull()
        ->and(tdProps($this, $player)['registrations'])->toBe([]);
    $this->actingAs($player)->delete(route('trial_days.withdraw', $day))->assertSessionHasErrors(['register' => 'trial_days.errors.not_registered']);

    $this->actingAs($player)->post(route('trial_days.register', $day))->assertSessionHasNoErrors();
    expect(TrialDayRegistration::sole()->status)->toBe('registered');
});

it('applies the age range (Q16), date of birth, role and capacity rules with clear reasons', function () {
    $day = tdDay(null, ['age_min' => 18, 'age_max' => 20, 'capacity' => 1]);

    $old = tdPlayer(25);
    $this->actingAs($old)->post(route('trial_days.register', $day))->assertSessionHasErrors(['register' => 'trial_days.errors.age_out_of_range']);
    expect(collect(tdProps($this, $old)['events'])->firstWhere('id', $day->id)['block'])->toBe('age_out_of_range');

    $noBirth = User::factory()->create(['role' => 'player']);
    $this->actingAs($noBirth)->post(route('trial_days.register', $day))->assertSessionHasErrors(['register' => 'trial_days.errors.date_of_birth_required']);

    $coach = User::factory()->role('coach')->create();
    $this->actingAs($coach)->post(route('trial_days.register', $day))->assertForbidden();

    $suspended = tdPlayer(19);
    $suspended->forceFill(['status' => 'suspended'])->save();
    $this->actingAs($suspended)->post(route('trial_days.register', $day))->assertForbidden();

    $this->actingAs(tdPlayer(19))->post(route('trial_days.register', $day))->assertSessionHasNoErrors();
    $late = tdPlayer(20);
    $this->actingAs($late)->post(route('trial_days.register', $day))->assertSessionHasErrors(['register' => 'trial_days.errors.full']);
    expect(collect(tdProps($this, $late)['events'])->firstWhere('id', $day->id))->toMatchArray(['spots_left' => 0, 'block' => 'full'])
        ->and(TrialDayRegistration::count())->toBe(1);

    // The model refuses an insert that skips register().
    expect(fn () => TrialDayRegistration::create(['trial_day_id' => $day->id, 'user_id' => $late->id]))->toThrow(TrialDayRefused::class, 'full');
});

it('registers an under-18 only with a counting guardian link, and the guardian gets a copy', function () {
    $day = tdDay(null, ['age_min' => 15, 'age_max' => 20]);
    $minor = PlayerProfile::factory()->minor(16)->create()->user->fresh();

    $this->actingAs($minor)->post(route('trial_days.register', $day))->assertSessionHasErrors(['register' => 'trial_days.errors.guardian_required']);

    // A link without consent, or on hold, does not count.
    $guardian = User::factory()->create(['role' => 'player']);
    $link = Guardian::factory()->pending()->create(['guardian_user_id' => $guardian->id, 'minor_user_id' => $minor->id]);
    $this->actingAs($minor)->post(route('trial_days.register', $day))->assertSessionHasErrors(['register' => 'trial_days.errors.guardian_required']);
    $link->forceFill(['consent_at' => now(), 'on_hold_at' => now()])->save();
    $this->actingAs($minor)->post(route('trial_days.register', $day))->assertSessionHasErrors(['register' => 'trial_days.errors.guardian_required']);

    $link->forceFill(['on_hold_at' => null])->save();
    $this->actingAs($minor)->post(route('trial_days.register', $day))->assertSessionHasNoErrors();
    $bell = $guardian->notifications()->sole();
    expect($bell->type)->toBe('notifications.trial_day_ward_registered')
        ->and($bell->data)->toMatchArray(['trial_day_id' => $day->id, 'ward_id' => $minor->id])
        ->and($bell->data['params'])->toMatchArray(['title' => 'Pro player trial day', 'date' => $day->event_date->toDateString()]);

    // B116: the link ends: the guardian's bells naming the child go (as the Messages copy); the registration stays.
    $other = User::factory()->create(['role' => 'player']);
    $otherLink = Guardian::factory()->create(['guardian_user_id' => $other->id, 'minor_user_id' => $minor->id, 'consent_at' => now()]);
    $day2 = tdDay(null, ['age_min' => 15, 'age_max' => 20]);
    $this->actingAs($minor)->post(route('trial_days.register', $day2))->assertSessionHasNoErrors();
    expect($other->notifications()->count())->toBe(1);
    $otherLink->end($minor);
    expect($other->notifications()->where('type', 'like', 'notifications.trial_day%')->count())->toBe(0)
        ->and($guardian->notifications()->where('type', 'like', 'notifications.trial_day%')->count())->toBe(2)
        ->and(TrialDayRegistration::where('user_id', $minor->id)->where('status', 'registered')->count())->toBe(2);

    // The child's account is erased: the guardian's bells naming the child go.
    $minor->delete();
    expect($guardian->notifications()->where('type', 'like', 'notifications.trial_day%')->count())->toBe(0)->and(TrialDayRegistration::count())->toBe(0);
});

it('shows the club its registrations (no private data) and lets it write through Messages', function () {
    [$club, $staff] = tdClub();
    $day = tdDay($club);
    $player = tdPlayer(21);
    TrialDayRegistration::register($player, $day);
    $withdrawn = tdPlayer(22);
    TrialDayRegistration::register($withdrawn, $day)->withdraw();

    $props = tdProps($this, $staff, ['event' => $day->id]);
    $event = collect($props['clubEvents'])->sole();
    expect($props['selectedId'])->toBe($day->id)
        ->and($event['registered'])->toHaveCount(1)
        ->and($event['registered'][0]['player'])->toBe(['name' => $player->playerProfile->name, 'age' => 21, 'position' => 'striker', 'country' => 'CI'])
        ->and(json_encode($event))->not->toContain($player->email)
        ->and($event['spots_left'])->toBe(19);

    // Another club sees nothing of it.
    [, $otherStaff] = tdClub();
    expect(tdProps($this, $otherStaff)['clubEvents'])->toBe([]);

    // Messages: the club opens a conversation about the registration (context shown in the header).
    $registration = TrialDayRegistration::where('user_id', $player->id)->sole();
    $this->actingAs($staff)->post(route('messages.trial_day', $registration), ['body' => 'See you on the day.'])->assertRedirect();
    $conversation = Conversation::sole();
    expect($conversation->club_id)->toBe($club->id)->and($conversation->context_id)->toBe($registration->id)
        ->and($conversation->messages()->sole()->body)->toBe('See you on the day.');
    $this->actingAs($player)->get(route('messages', ['c' => $conversation->id]))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('thread.context', ['type' => 'trial_day', 'title' => 'Pro player trial day', 'date' => $day->event_date->toDateString()]));

    // A withdrawn registration, or someone else: 404.
    $this->actingAs($staff)->post(route('messages.trial_day', TrialDayRegistration::where('user_id', $withdrawn->id)->sole()))->assertNotFound();
    $this->actingAs($otherStaff)->post(route('messages.trial_day', $registration))->assertNotFound();

    // Club no longer verified: registrations hidden, event off the list.
    $club->forceFill(['verification_status' => 'pending'])->save();
    expect(collect(tdProps($this, $staff)['clubEvents'])->sole())->toMatchArray(['club_verified' => false, 'registered' => []])
        ->and(tdProps($this, null)['events'])->toBe([]);
});

it('lets the club cancel: registered players and their guardians get a bell, the event leaves the list', function () {
    [$club, $staff] = tdClub();
    $day = tdDay($club, ['age_min' => 15]);
    $adult = tdPlayer(21);
    TrialDayRegistration::register($adult, $day);
    $minor = PlayerProfile::factory()->minor(16)->create()->user->fresh();
    $guardian = User::factory()->create(['role' => 'player']);
    Guardian::factory()->create(['guardian_user_id' => $guardian->id, 'minor_user_id' => $minor->id]);
    TrialDayRegistration::register($minor, $day);

    [, $otherStaff] = tdClub();
    $this->actingAs($otherStaff)->post(route('trial_days.cancel', $day))->assertForbidden();
    $this->actingAs($adult)->post(route('trial_days.cancel', $day))->assertForbidden();

    $this->actingAs($staff)->post(route('trial_days.cancel', $day))->assertSessionHasNoErrors();
    expect($day->fresh()->status)->toBe('cancelled')
        ->and(AuditLog::where('action', 'trial_day.cancelled')->where('actor_id', $staff->id)->exists())->toBeTrue()
        ->and($adult->notifications()->sole()->type)->toBe('notifications.trial_day_cancelled')
        ->and($minor->notifications()->sole()->type)->toBe('notifications.trial_day_cancelled')
        ->and($guardian->notifications()->where('type', 'notifications.trial_day_ward_cancelled')->sole()->data['ward_id'])->toBe($minor->id)
        ->and(tdProps($this, null)['events'])->toBe([]);

    // The player still sees it, as cancelled, with registration blocked.
    $mine = tdProps($this, $adult)['registrations'];
    expect($mine)->toHaveCount(1)->and($mine[0])->toMatchArray(['status' => 'cancelled', 'open' => false]);
    $this->actingAs($adult)->post(route('trial_days.register', $day))->assertSessionHasErrors(['register' => 'trial_days.errors.trial_day_closed']);
    $this->actingAs($staff)->post(route('trial_days.cancel', $day))->assertSessionHasErrors(['trial_day' => 'trial_days.errors.not_published']);

    // The bell links to the page (base-aware route).
    $this->actingAs($adult)->getJson(route('notifications.index'))->assertOk()
        ->assertJsonPath('items.0.href', route('trial_days', ['event' => $day->id]));
});

it('hides a trial day reported for asking money pending review (one report per reason, rate limited)', function () {
    $day = tdDay();
    $reporter = tdPlayer();
    $this->post(route('trial_days.report', $day), ['type' => 'asks_for_money'])->assertRedirect(route('login'));

    $this->actingAs($reporter)->post(route('trial_days.report', $day), ['type' => 'spam'])->assertSessionHasNoErrors();
    expect($day->fresh()->status)->toBe('published');

    $this->actingAs($reporter)->post(route('trial_days.report', $day), ['type' => 'asks_for_money', 'anonymous' => true, 'description' => 'They want 20 000 F.'])
        ->assertSessionHasNoErrors();
    expect($day->fresh()->status)->toBe('hidden')
        ->and(Report::where('reportable_type', $day->getMorphClass())->count())->toBe(2)
        ->and(AuditLog::where('action', 'trial_day.hidden')->whereNull('actor_id')->sole()->meta)->toMatchArray(['reason' => 'reported_asks_for_money', 'by' => 'system'])
        ->and(tdProps($this, null)['events'])->toBe([]);

    // Not available any more: refused, nothing stored.
    $this->actingAs(tdPlayer())->post(route('trial_days.report', $day), ['type' => 'fake_club'])->assertSessionHasErrors(['report' => 'not_available']);
    $this->actingAs($reporter)->post(route('trial_days.report', $day), ['type' => 'nonsense'])->assertSessionHasErrors('type');

    // Admin actions are audited; others refused.
    $admin = User::factory()->admin()->create();
    $other = tdDay();
    $other->hide($admin, 'checking');
    $other->remove($admin);
    expect(AuditLog::where('action', 'trial_day.removed')->where('actor_id', $admin->id)->exists())->toBeTrue();
    expect(fn () => $other->hide(tdPlayer()))->toThrow(AuthorizationException::class);
});

it('exports the player\'s registrations with their data', function () {
    $day = tdDay();
    $player = tdPlayer();
    TrialDayRegistration::register($player, $day);

    $export = $this->actingAs($player)->get(route('account.export'))->assertOk()->json();
    expect($export['trialDayRegistrations'])->toHaveCount(1)
        ->and($export['trialDayRegistrations'][0]['trial_day']['title'])->toBe('Pro player trial day');
});

it('seeds the example trial days once (test site), keeps them in the future and leaves the clubs\' changes', function () {
    $this->seed(DemoSeeder::class);
    // Not the past example of Trial days: attendance (DemoSeeder::trialDayAttendance(), TrialDayAttendanceTest).
    $days = TrialDay::where('is_example', true)->where('title', '!=', DemoSeeder::ATTENDANCE_TRIAL_DAY)->orderBy('event_date')->get();
    $attendanceDemo = TrialDay::where('title', DemoSeeder::ATTENDANCE_TRIAL_DAY)->value('id');
    // Accra: the women's football example (DemoSeeder::womensFootball()).
    expect($days->pluck('city')->all())->toBe(['Dakar', 'Abidjan', 'Accra', 'Lagos'])
        ->and($days->pluck('is_womens')->all())->toBe([false, false, true, false])
        ->and(TrialDayRegistration::where('trial_day_id', '!=', $attendanceDemo)->count())->toBe(3)
        ->and(User::firstWhere('email', 'guardian@example.com')->notifications()->where('type', 'notifications.trial_day_ward_registered')->count())->toBe(1);
    // test@ (21) is outside the Dakar range (15–20) and free to register elsewhere.
    $yaya = User::firstWhere('email', 'test@example.com');
    expect($yaya->trialDayBlockReason($days[0]))->toBe('age_out_of_range')->and($yaya->trialDayBlockReason($days[1]))->toBeNull();

    // The club cancels one; a second db:seed brings nothing back.
    $abidjan = $days[1];
    $abidjan->cancelByClub(User::firstWhere('email', 'club@example.com'));
    $this->seed(DemoSeeder::class);
    expect(TrialDay::count())->toBe(5)->and($abidjan->fresh()->status)->toBe('cancelled');

    Artisan::call('demo:refresh-dates');
    expect(Artisan::output())->toContain('Example trial days: 0 moved, 3 already fine, 1 left as they are');

    $this->travel(20)->days();
    Artisan::call('demo:refresh-dates');
    expect(Artisan::output())->toContain('Example trial days: 3 moved, 0 already fine, 1 left as they are');
    expect($days[0]->fresh()->event_date->gte(today()))->toBeTrue()
        ->and($abidjan->fresh()->event_date->lt(today()))->toBeTrue();
});
