<?php

use App\Models\CoachProfile;
use App\Models\Conversation;
use App\Models\Guardian;
use App\Models\Message;
use App\Models\PhotographerProfile;
use App\Models\PlanGift;
use App\Models\PlanRequest;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Services\Codes;
use App\Services\OfferBoard;
use Illuminate\Database\QueryException;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;

// Plans: the five plans of the design with indicative prices (packages/shared/src/plans.ts, unit tests in plans.test.ts).
// There is no payment on Contactfoot for now: "Choose" stores a request for the plan of the member's account type
// (PlanRequest), "Gift Player Pro" a gift request (PlanGift) for the giver's own child through a parent or guardian link
// that counts, or for another player the giver declares 18 or over (free text, never matched to an account). Nothing is
// paid, nothing is sent to anyone, no payment detail is asked or stored.

function plansProps($test, ?User $user): array
{
    $out = null;
    ($user ? $test->actingAs($user) : $test)->get(route('plans'))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $p->component('plans/index');
            $out = $p->toArray()['props'];
        });

    return $out;
}

function plansPlayer(int $age = 21, array $profile = []): User
{
    return PlayerProfile::factory()->aged($age)->create($profile)->user->fresh();
}

function plansCoach(?int $age = 35): User
{
    $date = $age === null ? null : now()->subYears($age)->subDay()->format('Y-m-d');

    return CoachProfile::factory()->create(['date_of_birth' => $date])->user->fresh();
}

/** A parent (adult player without a date of birth) linked to a 15-year-old player, Kofi Mensah; consent given unless $consent is false. */
function plansGuardian(bool $consent = true): array
{
    $guardian = User::factory()->create(['role' => 'player', 'name' => 'Akosua Mensah']);
    $child = PlayerProfile::factory()->aged(15)->create(['name' => 'Kofi Mensah'])->user;
    $child->forceFill(['name' => 'Kofi Mensah'])->save();
    Guardian::create(['guardian_user_id' => $guardian->id, 'minor_user_id' => $child->id, 'relationship' => 'parent', 'consent_at' => $consent ? now() : null]);

    return [$guardian->fresh(), $child->fresh()];
}

function plansGiftForOther(array $over = []): array
{
    return ['for' => 'other', 'recipient' => '  Yaya   Kouamé ', 'adult' => true, 'months' => 12, ...$over];
}

it('is public for guests and every role, with the menu link built', function (?string $role, ?string $plan, ?string $current, ?string $block, ?string $giftBlock) {
    $user = $role ? User::factory()->role($role)->create() : null;
    $props = plansProps($this, $user);

    expect($props['stats'])->toBe(OfferBoard::heroStats())
        ->and($props['options'])->toBe(['periods' => ['monthly', 'yearly'], 'giftMonths' => [3, 6, 12], 'maxRecipient' => 80]);
    if (! $user) {
        expect($props['viewer'])->toBeNull();
    } else {
        expect($props['viewer'])->toBe([
            'plan' => $plan,
            'currentPlan' => $current,
            'isSponsor' => $role === 'sponsor',
            'requestBlock' => $block,
            'request' => null,
            'photographer' => $role === 'photographer' ? ['hasProfile' => false, 'requested_at' => null, 'status' => null, 'status_at' => null] : null,
            'giftBlock' => $giftBlock,
            'children' => [],
            'gifts' => [],
        ]);
    }
    // Plans is no longer a "Coming soon" page.
    expect(Route::has('pages.plans'))->toBeFalse();
    $pages = collect(json_decode(file_get_contents(base_path('routes/pages.json')), true));
    expect($pages->firstWhere('id', 'plans'))->toMatchArray(['path' => '/plans', 'built' => true]);
})->with([
    'guest' => [null, null, null, null, null],
    // A new player has no date of birth yet: they add it first (it could be a child, B50).
    'player' => ['player', 'player_pro', 'free', 'date_of_birth_required', 'date_of_birth_required'],
    // Q17: a coach without a date of birth counts as an adult.
    'coach' => ['coach', 'coach_pro', 'free', null, null],
    'club' => ['club', 'club_agent', null, null, null],
    'academy' => ['academy', 'club_agent', null, null, null],
    'agent' => ['agent', 'club_agent', null, null, null],
    'scout' => ['scout', 'club_agent', null, null, null],
    'photographer' => ['photographer', 'photographer_pro', null, 'photographer', null],
    'sponsor' => ['sponsor', null, null, 'wrong_role', null],
    'admin' => ['admin', null, null, 'wrong_role', null],
]);

it('lets each account type ask for its own plan, change the period (same date) and cancel: no payment', function () {
    $player = plansPlayer();
    $this->actingAs($player)->post(route('plans.request'), ['plan' => 'player_pro', 'period' => 'monthly'])
        ->assertSessionHasNoErrors()->assertRedirect(route('plans'));
    $asked = PlanRequest::sole();
    expect($asked->only('user_id', 'plan', 'period'))->toBe(['user_id' => $player->id, 'plan' => 'player_pro', 'period' => 'monthly'])
        ->and(plansProps($this, $player)['viewer']['request'])
        ->toBe(['plan' => 'player_pro', 'period' => 'monthly', 'requested_at' => $asked->requested_at->toIso8601String(), 'status' => 'waiting', 'status_at' => null]);
    // The member's plan does not change (nothing is paid).
    expect($player->playerProfile->fresh()->plan)->toBe('free');

    // Yearly instead: the same request, asked on the same day.
    $this->travel(3)->days();
    $this->actingAs($player)->post(route('plans.request'), ['plan' => 'player_pro', 'period' => 'yearly'])->assertSessionHasNoErrors();
    expect(PlanRequest::sole()->period)->toBe('yearly')
        ->and(PlanRequest::sole()->requested_at->toIso8601String())->toBe($asked->requested_at->toIso8601String());

    $this->actingAs($player)->delete(route('plans.cancel'))->assertRedirect(route('plans'));
    expect(PlanRequest::count())->toBe(0)->and(plansProps($this, $player)['viewer']['request'])->toBeNull();
    // Cancelling with no request changes nothing.
    $this->actingAs($player)->delete(route('plans.cancel'))->assertRedirect(route('plans'));

    $asks = [
        'coach_pro' => [plansCoach(), plansCoach(null)],
        'club_agent' => [User::factory()->role('club')->create(), User::factory()->role('academy')->create(),
            User::factory()->role('agent')->create(), User::factory()->role('scout')->create()],
    ];
    foreach ($asks as $plan => $users) {
        foreach ($users as $user) {
            $this->actingAs($user)->post(route('plans.request'), ['plan' => $plan, 'period' => 'monthly'])->assertSessionHasNoErrors();
            expect($user->planRequest()->value('plan'))->toBe($plan);
        }
    }
    expect(PlanRequest::count())->toBe(6)->and(DatabaseNotification::count())->toBe(0);
});

it('refuses other account types\' plans, photographers, minors, players without a date of birth and suspended accounts', function () {
    $this->post(route('plans.request'), ['plan' => 'player_pro', 'period' => 'monthly'])->assertRedirect(route('login'));
    $this->delete(route('plans.cancel'))->assertRedirect(route('login'));

    $refused = [
        ['wrong_role', plansPlayer(), 'coach_pro'],
        ['wrong_role', plansPlayer(), 'free'],
        ['wrong_role', plansCoach(), 'club_agent'],
        ['wrong_role', User::factory()->role('club')->create(), 'player_pro'],
        ['wrong_role', User::factory()->role('sponsor')->create(), 'player_pro'],
        ['wrong_role', User::factory()->role('admin')->create(), 'club_agent'],
        ['wrong_role', User::factory()->role('photographer')->create(), 'club_agent'],
        // Photographer Pro is asked for in the photographer's profile (Network › Photographers).
        ['photographer', User::factory()->role('photographer')->create(), 'photographer_pro'],
        ['minor', plansPlayer(16), 'player_pro'],
        // B222: a coach under 18 gets no gift hint (gifts are Player Pro, for player accounts only).
        ['minor_coach', plansCoach(17), 'coach_pro'],
        ['date_of_birth_required', User::factory()->role('player')->create(), 'player_pro'],
        ['suspended', tap(plansPlayer(), fn (User $u) => $u->forceFill(['status' => 'suspended'])->save()), 'player_pro'],
        // The demo player Yaya Kouamé shows Player Pro on his passport, as in the design.
        ['current_plan', plansPlayer(23, ['plan' => 'player_pro']), 'player_pro'],
    ];
    foreach ($refused as [$reason, $user, $plan]) {
        $this->actingAs($user)->post(route('plans.request'), ['plan' => $plan, 'period' => 'monthly'])
            ->assertSessionHasErrors(['plan' => 'pricing.errors.'.$reason]);
    }
    // A parent or guardian of a linked child still needs a date of birth to ask for themselves (for the child: a gift).
    [$guardian] = plansGuardian();
    $this->actingAs($guardian)->post(route('plans.request'), ['plan' => 'player_pro', 'period' => 'monthly'])
        ->assertSessionHasErrors(['plan' => 'pricing.errors.date_of_birth_required']);

    $player = plansPlayer();
    $this->actingAs($player)->post(route('plans.request'), ['plan' => 'gold', 'period' => 'monthly'])->assertSessionHasErrors(['plan' => 'pricing.errors.invalid']);
    $this->actingAs($player)->post(route('plans.request'), ['plan' => 'player_pro', 'period' => 'weekly'])->assertSessionHasErrors(['period' => 'pricing.errors.invalid']);
    $this->actingAs($player)->post(route('plans.request'), [])->assertSessionHasErrors(['plan', 'period']);
    expect(PlanRequest::count())->toBe(0);

    // The page tells each one why before they send anything.
    expect(plansProps($this, plansPlayer(16))['viewer']['requestBlock'])->toBe('minor')
        ->and(plansProps($this, plansCoach(16))['viewer']['requestBlock'])->toBe('minor_coach')
        ->and(plansProps($this, plansPlayer(23, ['plan' => 'player_pro']))['viewer'])->toMatchArray(['currentPlan' => 'player_pro', 'requestBlock' => 'current_plan']);
});

it('tells a coach under 18 only that plans are not for them: no Player Pro gift from a guardian (B222)', function () {
    // A coach under 18 whose parent link counts (Guardian::scopeCounting reads a coach's date of birth too).
    $coach = plansCoach(16);
    $parent = plansPlayer(44);
    Guardian::create(['guardian_user_id' => $parent->id, 'minor_user_id' => $coach->id, 'relationship' => 'parent', 'consent_at' => now()]);
    expect($parent->isGuardianOf($coach))->toBeTrue()
        ->and(plansProps($this, $coach)['viewer'])->toMatchArray(['plan' => 'coach_pro', 'requestBlock' => 'minor_coach', 'giftBlock' => 'gift_minor'])
        // The parent can't gift anything to a coach account: their gift popup lists no child.
        ->and(plansProps($this, $parent)['viewer']['children'])->toBe([]);
    $this->actingAs($coach)->post(route('plans.request'), ['plan' => 'coach_pro', 'period' => 'yearly'])
        ->assertSessionHasErrors(['plan' => 'pricing.errors.minor_coach']);
    expect(PlanRequest::count())->toBe(0);

    // The coach's text never mentions a gift; the player's keeps the guardian's Player Pro gift.
    $dir = base_path('../packages/shared/src/i18n/locales');
    foreach (['fr' => 'Joueur Pro', 'en' => 'Player Pro', 'es' => 'Jugador Pro', 'pt' => 'Jogador Pro', 'de' => 'Spieler Pro',
        'ru' => 'Игрок Про', 'zh' => '球员专业版', 'ar' => 'لاعب برو'] as $lang => $playerPro) {
        $texts = json_decode(file_get_contents("$dir/$lang.json"), true);
        expect($texts['pricing.errors.minor_coach'])->not->toContain($playerPro)->toContain('18')
            ->and($texts['pricing.errors.minor'])->toContain($playerPro);
    }
    expect(json_decode(file_get_contents("$dir/en.json"), true)['pricing.errors.minor_coach'])->toBe("Under 18, you can't ask for a plan.");
});

it('shows a photographer\'s Photographer Pro request from their profile, without a second copy', function () {
    $photographer = User::factory()->role('photographer')->create();
    PhotographerProfile::create([
        'user_id' => $photographer->id, 'name' => 'Studio Lagune Sport', 'city' => 'Abidjan', 'country' => 'CI',
        'services' => ['full_match'], 'listed' => true,
    ])->forceFill(['pro_requested_at' => now()])->save();
    $viewer = plansProps($this, $photographer)['viewer'];

    expect($viewer['plan'])->toBe('photographer_pro')
        ->and($viewer['photographer'])->toBe(['hasProfile' => true, 'requested_at' => $photographer->photographerProfile->pro_requested_at->toIso8601String(), 'status' => 'waiting', 'status_at' => null])
        ->and(PlanRequest::count())->toBe(0);
});

it('lets a parent whose link counts ask to gift Player Pro to their child: nothing sent, the child\'s first name only', function () {
    [$guardian, $child] = plansGuardian();
    $viewer = plansProps($this, $guardian)['viewer'];
    // Q19: a parent of a linked child (consent given) counts as an adult without a date of birth.
    expect($viewer['giftBlock'])->toBeNull()->and($viewer['children'])->toBe([['id' => $child->id, 'name' => 'Kofi']]);

    $this->actingAs($guardian)->post(route('plans.gift'), ['for' => 'child', 'child_id' => $child->id, 'months' => 6])
        ->assertSessionHasNoErrors()->assertRedirect(route('plans'));
    $gift = PlanGift::sole();
    expect($gift->only('user_id', 'for_user_id', 'recipient', 'plan', 'months'))
        ->toBe(['user_id' => $guardian->id, 'for_user_id' => $child->id, 'recipient' => null, 'plan' => 'player_pro', 'months' => 6]);
    expect(plansProps($this, $guardian)['viewer']['gifts'])->toBe([[
        'id' => $gift->id, 'for_child' => true, 'name' => 'Kofi', 'months' => 6,
        'requested_at' => $gift->created_at->toIso8601String(), 'link_counts' => true, 'status' => 'waiting', 'status_at' => null,
    ]]);

    // Nothing is sent to anyone: no bell, no conversation, no message. The child's page data shows nothing either.
    expect(DatabaseNotification::count())->toBe(0)->and(Conversation::count())->toBe(0)->and(Message::count())->toBe(0)
        ->and(plansProps($this, $child)['viewer'])->toMatchArray(['requestBlock' => 'minor', 'giftBlock' => 'gift_minor', 'children' => [], 'gifts' => []]);

    // Once per child.
    $this->actingAs($guardian)->post(route('plans.gift'), ['for' => 'child', 'child_id' => $child->id, 'months' => 3])
        ->assertSessionHasErrors(['gift' => 'pricing.errors.already_asked']);

    // When the link no longer counts, the request says so and no new one is taken. B223: the adult then gets nothing
    // new about the child, not even the first name (on hold after a report, ended, child turned 18 or renamed).
    Guardian::where('guardian_user_id', $guardian->id)->update(['on_hold_at' => now()]);
    $child->forceFill(['name' => 'Kwame Mensah'])->save();
    $held = plansProps($this, $guardian)['viewer'];
    expect($held['gifts'])->toBe([[
        'id' => $gift->id, 'for_child' => true, 'name' => null, 'months' => 6,
        'requested_at' => $gift->created_at->toIso8601String(), 'link_counts' => false, 'status' => 'waiting', 'status_at' => null,
    ]])->and($held['children'])->toBe([])->and(json_encode($held))->not->toContain('Kofi')->not->toContain('Kwame');
    // The link counts again (the admin released the hold): the parent sees the child's first name again.
    Guardian::where('guardian_user_id', $guardian->id)->update(['on_hold_at' => null]);
    expect(plansProps($this, $guardian)['viewer']['gifts'][0])->toMatchArray(['name' => 'Kwame', 'link_counts' => true]);
    Guardian::where('guardian_user_id', $guardian->id)->update(['on_hold_at' => now()]);
    PlanGift::query()->delete();
    // Without a link that counts, this parent (no date of birth) no longer counts as an adult either (Q19).
    $this->actingAs($guardian)->post(route('plans.gift'), ['for' => 'child', 'child_id' => $child->id, 'months' => 3])
        ->assertSessionHasErrors(['gift' => 'pricing.errors.date_of_birth_required']);
    expect(PlanGift::count())->toBe(0);
});

it('takes a gift for a child only through a parent or guardian link that counts, for player accounts', function () {
    $refusals = [];
    // No consent yet: the parent counts neither as a guardian nor as an adult (no date of birth).
    [$pending, $pendingChild] = plansGuardian(false);
    $this->actingAs($pending)->post(route('plans.gift'), ['for' => 'child', 'child_id' => $pendingChild->id, 'months' => 3])
        ->assertSessionHasErrors(['gift' => 'pricing.errors.date_of_birth_required']);

    $parent = plansPlayer(40);
    $links = [
        'no consent' => [PlayerProfile::factory()->aged(15)->create()->user, ['consent_at' => null]],
        'on hold' => [PlayerProfile::factory()->aged(14)->create()->user, ['on_hold_at' => now()]],
        'grown up' => [PlayerProfile::factory()->aged(19)->create()->user, []],
        'coach account' => [plansCoach(16), []],
        'suspended child' => [tap(PlayerProfile::factory()->aged(15)->create()->user, fn (User $u) => $u->forceFill(['status' => 'suspended'])->save()), []],
    ];
    foreach ($links as $name => [$child, $state]) {
        Guardian::create(['guardian_user_id' => $parent->id, 'minor_user_id' => $child->id, 'relationship' => 'parent', 'consent_at' => now()])
            ->forceFill($state)->save();
        $this->actingAs($parent)->post(route('plans.gift'), ['for' => 'child', 'child_id' => $child->id, 'months' => 3])
            ->assertSessionHasErrors(['gift' => 'pricing.errors.not_guardian']);
        $refusals[] = $name;
    }
    // Someone else's child, and no child at all.
    [, $otherChild] = plansGuardian();
    $this->actingAs($parent)->post(route('plans.gift'), ['for' => 'child', 'child_id' => $otherChild->id, 'months' => 3])
        ->assertSessionHasErrors(['gift' => 'pricing.errors.not_guardian']);
    $this->actingAs($parent)->post(route('plans.gift'), ['for' => 'child', 'months' => 3])
        ->assertSessionHasErrors(['gift' => 'pricing.errors.not_guardian']);
    $this->actingAs($parent)->post(route('plans.gift'), ['for' => 'child', 'child_id' => 'Kofi', 'months' => 3])
        ->assertSessionHasErrors(['child_id' => 'pricing.errors.invalid']);

    expect($refusals)->toHaveCount(5)->and(PlanGift::count())->toBe(0)
        ->and(plansProps($this, $parent)['viewer']['children'])->toBe([]);
});

it('lets an adult ask to gift Player Pro to another player aged 18 or over, named in free text and never looked up', function () {
    $giver = plansPlayer(45);
    // An account with the same name exists: it is never matched, nothing is sent to it.
    $namesake = plansPlayer(16);
    $namesake->forceFill(['name' => 'Yaya Kouamé'])->save();

    $this->actingAs($giver)->post(route('plans.gift'), plansGiftForOther(['recipient' => "\u{200B}  Yaya\u{202E}\n  Kouamé "]))
        ->assertSessionHasNoErrors()->assertRedirect(route('plans'));
    $gift = PlanGift::sole();
    expect($gift->only('user_id', 'for_user_id', 'recipient', 'plan', 'months'))
        ->toBe(['user_id' => $giver->id, 'for_user_id' => null, 'recipient' => 'Yaya Kouamé', 'plan' => 'player_pro', 'months' => 12])
        ->and(plansProps($this, $giver)['viewer']['gifts'][0])->toMatchArray(['for_child' => false, 'name' => 'Yaya Kouamé', 'link_counts' => true])
        ->and(DatabaseNotification::count())->toBe(0)->and(Conversation::count())->toBe(0)->and(Message::count())->toBe(0)
        ->and(plansProps($this, $namesake)['viewer']['gifts'])->toBe([]);

    // The same player again (case and spaces aside), and a number instead of a name.
    $this->actingAs($giver)->post(route('plans.gift'), plansGiftForOther(['recipient' => 'YAYA  kouamé']))
        ->assertSessionHasErrors(['gift' => 'pricing.errors.already_asked']);
    $this->actingAs($giver)->post(route('plans.gift'), plansGiftForOther(['recipient' => '+225 07 00 00 00 01', 'months' => 3]))->assertSessionHasNoErrors();

    // A player under 18 gets a gift only from their own parent or guardian: the giver must say the player is 18 or over.
    foreach ([['adult' => false], ['adult' => null], ['adult' => 'yes']] as $over) {
        $this->actingAs($giver)->post(route('plans.gift'), plansGiftForOther(['recipient' => 'Ama Owusu', ...$over]))
            ->assertSessionHasErrors(['adult' => 'pricing.errors.adult']);
    }
    $this->actingAs($giver)->post(route('plans.gift'), array_diff_key(plansGiftForOther(['recipient' => 'Ama Owusu']), ['adult' => 1]))
        ->assertSessionHasErrors(['adult' => 'pricing.errors.adult']);
    foreach (['', '   ', "\u{200B}\u{202E}", '-- !! --', str_repeat('a', 81)] as $recipient) {
        $this->actingAs($giver)->post(route('plans.gift'), plansGiftForOther(['recipient' => $recipient]))
            ->assertSessionHasErrors(['recipient' => 'pricing.errors.recipient']);
    }
    $this->actingAs($giver)->post(route('plans.gift'), plansGiftForOther(['recipient' => 'Ama Owusu', 'months' => 5]))
        ->assertSessionHasErrors(['months' => 'pricing.errors.months']);
    $this->actingAs($giver)->post(route('plans.gift'), plansGiftForOther(['for' => 'friend']))
        ->assertSessionHasErrors(['for' => 'pricing.errors.invalid']);
    expect(PlanGift::count())->toBe(2);
});

it('keeps at most ten gift requests waiting per giver', function () {
    $sponsor = User::factory()->role('sponsor')->create();
    for ($i = 1; $i <= PlanGift::MAX_WAITING; $i++) {
        PlanGift::create(['user_id' => $sponsor->id, 'recipient' => "Player $i", 'months' => 3]);
    }
    $this->actingAs($sponsor)->post(route('plans.gift'), plansGiftForOther())->assertSessionHasErrors(['gift' => 'pricing.errors.too_many']);
    expect(PlanGift::count())->toBe(10);

    // B224: the gift popup says so before anything is typed; cancelling one opens it again.
    expect(plansProps($this, $sponsor)['viewer']['giftBlock'])->toBe('too_many');
    $this->actingAs($sponsor)->delete(route('plans.gift.cancel', PlanGift::first()))->assertRedirect(route('plans'));
    expect(plansProps($this, $sponsor)['viewer']['giftBlock'])->toBeNull();
    $this->actingAs($sponsor)->post(route('plans.gift'), plansGiftForOther())->assertSessionHasNoErrors();
    expect(PlanGift::count())->toBe(10);
});

it('answers "already asked" only for a clash on the one-gift-per-child index, never for another database error (B226)', function () {
    [$guardian, $child] = plansGuardian();
    $form = ['for' => 'child', 'child_id' => $child->id, 'months' => 3];

    // Any other database error while the request is saved is a real error, not "already asked": another constraint
    // (SQLSTATE 23000 / SQLite code 19 too), an I/O error, or "database is locked" (B106; inside the test's own
    // transaction Laravel turns that one into a DeadlockException, so it is not simulated here).
    $failures = [
        'not null' => fn (PlanGift $gift) => DB::table('plan_gifts')->insert(['user_id' => $gift->user_id, 'plan' => 'player_pro', 'months' => null]),
        'disk' => fn () => throw new QueryException('sqlite', 'insert into "plan_gifts" ("user_id") values (?)', [1],
            new PDOException('SQLSTATE[HY000]: General error: 10 disk I/O error')),
    ];
    foreach ($failures as $failure) {
        PlanGift::creating($failure);
        $this->actingAs($guardian)->post(route('plans.gift'), $form)->assertServerError()->assertSessionHasNoErrors();
        PlanGift::flushEventListeners();
    }
    expect(PlanGift::count())->toBe(0);

    // The same child asked for twice at the same moment: the second insert hits the unique index → "already asked".
    PlanGift::creating(function (PlanGift $gift) {
        DB::table('plan_gifts')->insert(['user_id' => $gift->user_id, 'for_user_id' => $gift->for_user_id, 'plan' => 'player_pro', 'months' => 6]);
    });
    $this->actingAs($guardian)->post(route('plans.gift'), $form)->assertSessionHasErrors(['gift' => 'pricing.errors.already_asked']);
    PlanGift::flushEventListeners();
    expect(PlanGift::count())->toBe(0);

    $this->actingAs($guardian)->post(route('plans.gift'), $form)->assertSessionHasNoErrors();
    expect(PlanGift::count())->toBe(1);
});

it('refuses gifts from minors, players without a date of birth and suspended accounts; other adults may give', function () {
    $this->post(route('plans.gift'), plansGiftForOther())->assertRedirect(route('login'));

    $refused = [
        'gift_minor' => [plansPlayer(17), plansCoach(16)],
        'date_of_birth_required' => [User::factory()->role('player')->create()],
        'suspended' => [User::factory()->role('sponsor')->suspended()->create(), tap(plansPlayer(), fn (User $u) => $u->forceFill(['status' => 'suspended'])->save())],
    ];
    foreach ($refused as $reason => $users) {
        foreach ($users as $user) {
            $this->actingAs($user)->post(route('plans.gift'), plansGiftForOther())->assertSessionHasErrors(['gift' => 'pricing.errors.'.$reason]);
            expect(plansProps($this, $user)['viewer']['giftBlock'])->toBe($reason);
        }
    }
    expect(PlanGift::count())->toBe(0);

    foreach (['sponsor', 'club', 'agent', 'coach', 'photographer', 'admin'] as $role) {
        $this->actingAs(User::factory()->role($role)->create())->post(route('plans.gift'), plansGiftForOther())->assertSessionHasNoErrors();
    }
    expect(PlanGift::count())->toBe(6);
});

it('cancels only the viewer\'s own gift requests', function () {
    $giver = plansPlayer(30);
    $other = plansPlayer(31);
    $gift = PlanGift::create(['user_id' => $giver->id, 'recipient' => 'Yaya Kouamé', 'months' => 3]);

    $this->delete(route('plans.gift.cancel', $gift))->assertRedirect(route('login'));
    $this->actingAs($other)->delete(route('plans.gift.cancel', $gift))->assertNotFound();
    $this->actingAs($giver)->delete(route('plans.gift.cancel', 999999))->assertNotFound();
    expect(PlanGift::count())->toBe(1);

    $this->actingAs($giver)->delete(route('plans.gift.cancel', $gift))->assertRedirect(route('plans'));
    expect(PlanGift::count())->toBe(0);
});

it('never asks for or stores a payment detail', function () {
    foreach (['plan_requests', 'plan_gifts'] as $table) {
        $columns = Schema::getColumnListing($table);
        foreach ($columns as $column) {
            expect($column)->not->toMatch('/price|amount|pay|card|iban|phone|momo|wallet|currency|transaction|email/');
        }
    }
    $player = plansPlayer();
    $extra = ['payment_method' => 'orange_money', 'card_number' => '4111111111111111', 'phone' => '+225 0700000001', 'price' => 1, 'amount' => 1];
    $this->actingAs($player)->post(route('plans.request'), ['plan' => 'player_pro', 'period' => 'monthly', ...$extra])->assertSessionHasNoErrors();
    $this->actingAs($player)->post(route('plans.gift'), plansGiftForOther($extra))->assertSessionHasNoErrors();
    expect(json_encode([PlanRequest::sole()->getAttributes(), PlanGift::sole()->getAttributes()]))
        ->not->toContain('4111')->not->toContain('orange')->not->toContain('0700000001');

    // The page has no payment field and names no payment service (the provider is still a client question).
    $page = file_get_contents(resource_path('js/pages/plans/index.tsx'));
    foreach (['Orange', 'Momo', 'MoMo', 'Wave', 'PayPal', 'Paypal', 'card_number', 'cvv', 'iban', 'type="tel"', 'checkout', 'mobile money'] as $word) {
        expect($page)->not->toContain($word);
    }
});

it('gives each viewer only their own requests: no other account, email or date of birth', function () {
    [$guardian, $child] = plansGuardian();
    $this->actingAs($guardian)->post(route('plans.gift'), ['for' => 'child', 'child_id' => $child->id, 'months' => 3])->assertSessionHasNoErrors();
    $stranger = plansPlayer(28);
    $this->actingAs($stranger)->post(route('plans.request'), ['plan' => 'player_pro', 'period' => 'yearly'])->assertSessionHasNoErrors();

    $mine = json_encode(plansProps($this, $guardian)['viewer']);
    expect($mine)->not->toContain($child->email)->not->toContain('Mensah')->not->toContain($guardian->email)
        ->not->toContain($child->playerProfile->date_of_birth->format('Y-m-d'));
    expect(plansProps($this, $guardian)['viewer']['request'])->toBeNull();
    $theirs = plansProps($this, $stranger)['viewer'];
    expect($theirs['gifts'])->toBe([])->and($theirs['children'])->toBe([])->and($theirs['request']['period'])->toBe('yearly');
});

it('exports the requests with the account data, and erases them with the account (giver or child)', function () {
    [$guardian, $child] = plansGuardian();
    $this->actingAs($guardian)->post(route('plans.gift'), ['for' => 'child', 'child_id' => $child->id, 'months' => 3])->assertSessionHasNoErrors();
    $this->actingAs($guardian)->post(route('plans.gift'), plansGiftForOther())->assertSessionHasNoErrors();
    $player = plansPlayer();
    $this->actingAs($player)->post(route('plans.request'), ['plan' => 'player_pro', 'period' => 'yearly'])->assertSessionHasNoErrors();

    $this->actingAs($player)->getJson(route('account.export'))->assertOk()
        ->assertJsonPath('planRequest.plan', 'player_pro')->assertJsonPath('planRequest.period', 'yearly')
        ->assertJsonPath('planGifts', []);
    $export = $this->actingAs($guardian)->getJson(route('account.export'))->assertOk()
        ->assertJsonPath('planRequest', null)->assertJsonCount(2, 'planGifts')->json('planGifts');
    expect(collect($export)->sortBy('id')->map(fn ($g) => [$g['for_user_id'], $g['recipient'], $g['months']])->values()->all())
        ->toBe([[$child->id, null, 3], [null, 'Yaya Kouamé', 12]]);

    $player->delete();
    expect(PlanRequest::count())->toBe(0);
    $child->delete();
    expect(PlanGift::count())->toBe(1);
    $guardian->delete();
    expect(PlanGift::count())->toBe(0);
});

it('limits requests and gifts with its own named limiter', function () {
    $player = plansPlayer();
    for ($i = 0; $i < 10; $i++) {
        $this->actingAs($player)->post(route('plans.request'), ['plan' => 'player_pro', 'period' => 'monthly'])->assertRedirect();
        $this->actingAs($player)->delete(route('plans.cancel'))->assertRedirect();
    }
    // An Inertia request gets the translation key (B38, B39); the page itself is not limited.
    $this->actingAs($player)->post(route('plans.gift'), plansGiftForOther(), ['X-Inertia' => 'true'])
        ->assertStatus(429)->assertSeeText('errors.too_many_requests', false);
    $this->actingAs($player)->get(route('plans'))->assertOk();
    expect(PlanGift::count())->toBe(0)->and(PlanRequest::count())->toBe(0);
});

it('keeps the code lists, the TypeScript types and the shared plans file in step', function () {
    expect(Codes::list('plans'))->toBe(['free', 'player_pro', 'coach_pro', 'club_agent', 'photographer_pro'])
        ->and(Codes::list('plan_periods'))->toBe(['monthly', 'yearly'])
        ->and(array_diff(PlanRequest::PLANS, Codes::list('plans')))->toBe([]);

    $ts = file_get_contents(base_path('../packages/shared/src/index.ts'));
    expect(preg_match('/export type PlanPeriod =([^;]+);/', $ts, $m))->toBe(1);
    preg_match_all("/'([a-z_]+)'/", $m[1], $values);
    expect($values[1])->toBe(Codes::list('plan_periods'));

    $shared = file_get_contents(base_path('../packages/shared/src/plans.ts'));
    expect(preg_match('/GIFT_MONTHS: readonly number\[\] = \[([^\]]+)\]/', $shared, $months))->toBe(1)
        ->and(array_map('intval', explode(',', $months[1])))->toBe(PlanGift::MONTHS)
        ->and($shared)->toContain('GIFT_PLAN: PaidPlan = "'.PlanGift::PLAN.'"');
    foreach (['player' => 'player_pro', 'coach' => 'coach_pro', 'club' => 'club_agent', 'academy' => 'club_agent', 'agent' => 'club_agent',
        'scout' => 'club_agent', 'photographer' => 'photographer_pro', 'sponsor' => null, 'admin' => null] as $role => $plan) {
        expect(PlanRequest::planFor(new User(['role' => $role])))->toBe($plan);
    }
});

it('has every plans text in all 8 languages, read from the page', function () {
    $dir = base_path('../packages/shared/src/i18n/locales');
    $source = file_get_contents(resource_path('js/pages/plans/index.tsx')).file_get_contents(app_path('Http/Controllers/PlansController.php'));
    preg_match_all("/'((?:pricing|plans|plan_periods|coming_soon|photographers|passport|agents|opportunities|home|nav)(?:\\.[a-z_]+)+)'/", $source, $m);
    // Route names and the plural key are not texts.
    $texts = array_diff($m[1], ['plans.request', 'plans.cancel', 'plans.gift', 'plans.gift.cancel', 'pricing.gift.length']);
    $reasons = ['suspended', 'wrong_role', 'photographer', 'minor', 'minor_coach', 'gift_minor', 'date_of_birth_required', 'current_plan', 'invalid',
        'recipient', 'adult', 'not_guardian', 'months', 'already_asked', 'too_many'];
    $keys = array_unique([...$texts, 'pricing.gift.length.other', 'pages.plans.title',
        ...array_map(fn ($r) => "pricing.errors.$r", $reasons),
        ...array_map(fn ($c) => "plans.$c", Codes::list('plans')),
        ...array_map(fn ($c) => "plan_periods.$c", Codes::list('plan_periods')),
        ...array_map(fn ($c) => "pricing.cta.$c", Codes::list('plans')),
        ...array_map(fn ($c) => "pricing.wrong_role.$c", PlanRequest::PLANS), 'pricing.wrong_role.photographer_pro', 'pricing.wrong_role.sponsor',
        ...array_map(fn ($k) => "pricing.safe.$k.title", ['fee', 'minors', 'verified']),
        ...array_map(fn ($k) => "pricing.safe.$k.text", ['fee', 'minors', 'verified'])]);
    expect(count($keys))->toBeGreaterThan(60);
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $messages = json_decode(file_get_contents("$dir/$lang.json"), true);
        expect(array_values(array_filter($keys, fn ($k) => ! isset($messages[$k]))))->toBe([], "$lang is missing keys");
        expect($messages['pricing.requested'])->toContain('{date}')->toContain('{period}')
            ->and($messages['pricing.request.text'])->toContain('{plan}')
            ->and($messages['pricing.gift.for_child'])->toContain('{name}')
            ->and($messages['pricing.gift.asked_on'])->toContain('{date}');
    }
    // No payment wording: the design's "Pay with Orange Money…" and "Pay by mobile money or card" are not used.
    $en = json_decode(file_get_contents("$dir/en.json"), true);
    expect($en['pricing.note'])->toContain('No payment')->and($en['pricing.subtitle'])->not->toContain('mobile money')
        ->and($en['services.plans'])->toBe('Indicative prices, no payment yet');
});

it('names the Monthly / Yearly choice with a neutral word, not a billing or payment period (B220)', function () {
    // Legend of the "Choose" popup (right above "Send request") and label of the toggle: nothing is billed.
    $dir = base_path('../packages/shared/src/i18n/locales');
    $labels = ['fr' => 'Période', 'en' => 'Period', 'es' => 'Periodo', 'pt' => 'Período', 'de' => 'Zeitraum', 'ru' => 'Период', 'zh' => '周期', 'ar' => 'المدة'];
    foreach ($labels as $lang => $label) {
        expect(json_decode(file_get_contents("$dir/$lang.json"), true)['pricing.period_label'])->toBe($label, $lang);
    }
});

it('says on the Club / Agent card which features are for verified clubs and academies only (B221)', function () {
    // Agents and scouts may ask for Club / Agent, but offers, the talent search, shortlists and invitations, trial days
    // and the verified badge stay with verified clubs and academies (Q18, trial days, /agents never "verified").
    $dir = base_path('../packages/shared/src/i18n/locales');
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        expect(json_decode(file_get_contents("$dir/$lang.json"), true)['pricing.verified_clubs_note'] ?? '')->not->toBe('', $lang);
    }
    // Which features: plans.ts (`verifiedClubs`, node test "B221").
    expect(file_get_contents(resource_path('js/pages/plans/index.tsx')))->toContain("t('pricing.verified_clubs_note')");
    // The request itself is still taken (the plan is "Club / Agent"); nothing is paid.
    foreach (['agent', 'scout'] as $role) {
        $user = User::factory()->role($role)->create();
        expect(plansProps($this, $user)['viewer'])->toMatchArray(['plan' => 'club_agent', 'requestBlock' => null]);
    }
});
