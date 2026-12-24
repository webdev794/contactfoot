<?php

use App\Models\AgentProfile;
use App\Models\Club;
use App\Models\CommunityPost;
use App\Models\Offer;
use App\Models\PlayerProfile;
use App\Models\SponsorProfile;
use App\Models\TrialDay;
use App\Models\User;
use App\Services\ScamSignals;
use App\Services\TypedText;
use Inertia\Testing\AssertableInertia as Assert;

// B155: offers, trial days and account names are saved without the characters that change the order a line is shown in
// (as B154 for the other typed texts): the checkers drop them before reading, so a sentence typed backwards after a
// right-to-left override passed them and read forwards on the page. One-line texts are cleaned like names
// (TypedText::clean), free texts lose only the direction characters (line breaks kept).
// B156: every Unicode Default_Ignorable_Code_Point is left out by both checker copies (ScamSignals::normalizeText,
// offerChecker.ts) and by TypedText::INVISIBLE: one of them inside "send" hid a money request from the checker while the
// browser showed the word whole.

/** A sentence typed backwards after a right-to-left override: shown forwards by the browser, read backwards by the checker. */
function icBackwards(string $sentence): string
{
    return "\u{202E}".strrev($sentence)."\u{202C}";
}

/** A verified club with one staff member. */
function icClub(): array
{
    $club = Club::factory()->verified()->create(['country' => 'BE']);
    $staff = User::factory()->club()->create();
    $club->members()->attach($staff->id, ['member_role' => 'owner']);

    return [$club, $staff];
}

/** The ranges of Default_Ignorable_Code_Point (Unicode DerivedCoreProperties.txt), first and last code point. */
function icDefaultIgnorableRanges(): array
{
    return [
        [0x00AD, 0x00AD], [0x034F, 0x034F], [0x061C, 0x061C], [0x115F, 0x1160], [0x17B4, 0x17B5], [0x180B, 0x180F],
        [0x200B, 0x200F], [0x202A, 0x202E], [0x2060, 0x206F], [0x3164, 0x3164], [0xFE00, 0xFE0F], [0xFEFF, 0xFEFF],
        [0xFFA0, 0xFFA0], [0xFFF0, 0xFFF8], [0x1BCA0, 0x1BCA3], [0x1D173, 0x1D17A], [0xE0000, 0xE0FFF],
    ];
}

it('saves offer texts without direction controls, the description with its line breaks (B155)', function () {
    [$club, $staff] = icClub();
    $money = 'To be selected, send 20000 F to the coordinator before the test.';
    $form = fn (array $over = []) => [
        'club_id' => $club->id, 'role' => 'player', 'type' => 'trial', 'position' => 'striker', 'country' => 'BE',
        'city' => "Li\u{200F}ège\u{2066}", 'level' => 'second_tier', 'league' => "\u{202D}Challenger Pro League", 'age_min' => 18,
        'age_max' => 23, 'requirement' => "Fast\u{200B} strikers\u{E0100}", 'description' => "Open trial.\n".icBackwards($money),
        'deadline' => now()->addDays(20)->toDateString(), 'free_trial_declared' => true, 'is_womens' => false, 'publish' => true,
        ...$over,
    ];

    $this->actingAs($staff)->post(route('club_offers.store'), $form())->assertSessionHasNoErrors()->assertRedirect();
    $offer = Offer::sole();
    expect($offer->only(['city', 'league', 'requirement', 'description', 'status']))->toBe([
        'city' => 'Liège', 'league' => 'Challenger Pro League', 'requirement' => 'Fast strikers',
        'description' => "Open trial.\n".strrev($money), 'status' => 'published',
    ])->and(ScamSignals::check($offer->description)['flags'])->toBe(ScamSignals::check("Open trial.\n".icBackwards($money))['flags']);

    // Editing cleans too; a description made only of direction controls is no description (publishing needs one).
    $this->actingAs($staff)->put(route('club_offers.update', $offer), $form(['description' => "Two days\u{2067} in March.\u{2069}", 'publish' => false]))
        ->assertSessionHasNoErrors();
    expect($offer->fresh()->description)->toBe('Two days in March.');
    $this->actingAs($staff)->put(route('club_offers.update', $offer), $form(['description' => "\u{202E}\u{2066}\u{202C}", 'publish' => false]))
        ->assertSessionHasErrors(['description' => 'club_offers.errors.description_required']);
    $this->actingAs($staff)->post(route('club_offers.store'), $form(['description' => "\u{202E}\u{202C}"]))
        ->assertSessionHasErrors(['description' => 'club_offers.errors.description_required']);
    expect(Offer::count())->toBe(1)->and($offer->fresh()->description)->toBe('Two days in March.');
    // A draft may still be saved without a description.
    $this->actingAs($staff)->post(route('club_offers.store'), $form(['description' => "\u{200F}", 'city' => "\u{202E}", 'publish' => false]))
        ->assertSessionHasNoErrors();
    expect(Offer::latest('id')->first()->only(['description', 'city', 'status']))->toBe(['description' => null, 'city' => null, 'status' => 'draft']);
});

it('saves trial day texts without direction controls and refuses money hidden by invisible characters (B155, B156)', function () {
    [$club, $staff] = icClub();
    $form = fn (array $over = []) => [
        'club_id' => $club->id, 'title' => "Trial\u{202E} day", 'city' => "Da\u{2067}kar", 'country' => 'SN',
        'venue' => "Stade\u{200E} Iba Mar Diop\u{1D173}", 'event_date' => now()->addDays(14)->toDateString(), 'start_time' => '09:00',
        'position' => null, 'age_min' => 16, 'age_max' => 20, 'capacity' => 40,
        'description' => "Warm-up.\n".icBackwards('Bring your boots.'), 'free_trial_declared' => true, ...$over,
    ];

    $this->actingAs($staff)->post(route('trial_days.store'), $form())->assertSessionHasNoErrors()->assertRedirect();
    expect(TrialDay::sole()->only(['title', 'city', 'venue', 'description']))->toBe([
        'title' => 'Trial day', 'city' => 'Dakar', 'venue' => 'Stade Iba Mar Diop', 'description' => "Warm-up.\n".strrev('Bring your boots.'),
    ]);

    // A title or city made only of invisible characters is no title or city.
    $this->actingAs($staff)->post(route('trial_days.store'), $form(['title' => "\u{202E}\u{202C}", 'city' => "\u{E0100}"]))
        ->assertSessionHasErrors(['title' => 'trial_days.errors.required', 'city' => 'trial_days.errors.required']);
    // B156: a variation selector, a tag character or a shorthand format control inside "send" no longer hides the request.
    foreach (["\u{E0100}", "\u{E0020}", "\u{1BCA0}", "\u{E0080}", "\u{FFF0}"] as $hidden) {
        $this->actingAs($staff)->post(route('trial_days.store'), $form(['description' => "Small-sided games. To be selected, se{$hidden}nd 20000 F to the coordinator before the test."]))
            ->assertSessionHasErrors(['description' => 'trial_days.errors.asks_for_money']);
    }
    expect(TrialDay::count())->toBe(1);
});

it('saves account names without invisible or direction characters at sign-up and in Settings › Profile (B155)', function () {
    $this->post(route('register'), [
        'name' => "  Jean\u{202E}  Mukendi\u{200F}\u{E0001} ", 'email' => 'jean@example.com', 'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertSessionHasNoErrors();
    expect(User::where('email', 'jean@example.com')->sole()->name)->toBe('Jean Mukendi');
    auth()->logout();
    $this->post(route('register'), [
        'name' => "\u{202E}\u{2066}\u{E0100}", 'email' => 'nobody@example.com', 'password' => 'password', 'password_confirmation' => 'password',
    ])->assertSessionHasErrors(['name' => 'auth_pages.errors.name']);
    expect(User::where('email', 'nobody@example.com')->exists())->toBeFalse();

    $agent = User::factory()->create(['role' => 'agent', 'name' => 'Karim Benali']);
    $profile = AgentProfile::create(['user_id' => $agent->id, 'country' => 'MA', 'work_countries' => ['FR'], 'languages' => ['fr'], 'licence_number' => 'L-1', 'listed' => true]);
    $profile->forceFill(['licence_checked_at' => now(), 'licence_checked_by' => User::factory()->create(['role' => 'admin'])->id])->save();

    // Only direction or invisible characters added: the name doesn't change, so the licence stays checked (B148 hook).
    $this->actingAs($agent)->patch(route('profile.update'), ['name' => "Karim\u{2067} Benali\u{200F}\u{FE0F}", 'email' => $agent->email])
        ->assertSessionHasNoErrors();
    expect($agent->fresh()->name)->toBe('Karim Benali')->and($profile->fresh()->licence_checked_at)->not->toBeNull();
    $this->actingAs($agent)->patch(route('profile.update'), ['name' => "\u{202E}\u{202C}", 'email' => $agent->email])
        ->assertSessionHasErrors(['name' => 'auth_pages.errors.name']);
    expect($agent->fresh()->name)->toBe('Karim Benali');
});

it('leaves out every default-ignorable character in TypedText and both checker copies (B156)', function (int $first, int $last) {
    foreach (array_unique([$first, intdiv($first + $last, 2), $last]) as $cp) {
        $char = mb_chr($cp, 'UTF-8');
        expect(TypedText::clean("se{$char}nd"))->toBe('send', sprintf('U+%04X', $cp))
            ->and(ScamSignals::normalizeText("se{$char}nd"))->toBe('send', sprintf('U+%04X', $cp));
    }
})->with(fn () => collect(icDefaultIgnorableRanges())->mapWithKeys(fn ($r) => [sprintf('U+%04X–U+%04X', ...$r) => $r])->all());

it('matches the Unicode Default_Ignorable_Code_Point property exactly (B156)', function () {
    if (! class_exists(IntlChar::class)) {
        $this->markTestSkipped('intl extension missing');
    }
    $listed = [];
    foreach (icDefaultIgnorableRanges() as [$first, $last]) {
        $listed += array_fill_keys(range($first, $last), true);
    }
    // Default-ignorable code points are only in planes 0, 1 and 14.
    $differ = [];
    foreach ([[0, 0x1FFFF], [0xE0000, 0xEFFFF]] as [$from, $to]) {
        for ($cp = $from; $cp <= $to; $cp++) {
            if (IntlChar::hasBinaryProperty($cp, IntlChar::PROPERTY_DEFAULT_IGNORABLE_CODE_POINT) !== isset($listed[$cp])) {
                $differ[] = sprintf('U+%04X', $cp);
            }
        }
    }
    expect($differ)->toBe([]);
});

it('refuses a sponsor text and flags a Community post that hide "send" with an invisible character (B156)', function () {
    $sponsor = User::factory()->create(['role' => 'sponsor']);
    foreach (["\u{E0100}", "\u{E01EF}", "\u{1BCA0}", "\u{1D173}", "\u{E0080}", "\u{E0020}", "\u{2065}"] as $hidden) {
        $this->actingAs($sponsor)->put(route('sponsors.profile'), [
            'name' => 'Lagune Telecom', 'kind' => 'mobile_operator', 'country' => 'CI', 'listed' => true, 'pack' => null,
            'offer' => "Free data bundle. To be selected, se{$hidden}nd 20000 F to the coordinator before the test.",
        ])->assertSessionHasErrors(['offer' => 'sponsors.errors.money']);
    }
    expect(SponsorProfile::count())->toBe(0);

    $player = PlayerProfile::factory()->aged(22)->create(['residence_country' => 'GH'])->user->fresh();
    $this->actingAs($player)->post(route('community.store'), [
        'category' => 'tip', 'body' => "Tip: to be selected, se\u{E0020}nd 20000 F to the coordinator before the test.",
    ])->assertSessionHasNoErrors();
    expect(CommunityPost::sole()->flags)->toBe(['asks_for_money'])->and(CommunityPost::sole()->flagged_at)->not->toBeNull();
});

it('counts an offer or trial day description with nothing visible as no description (B237)', function () {
    [$club, $staff] = icClub();
    $form = fn (array $over = []) => [
        'club_id' => $club->id, 'role' => 'player', 'type' => 'trial', 'position' => 'striker', 'country' => 'BE',
        'city' => 'Liège', 'level' => 'second_tier', 'league' => 'Challenger Pro League', 'age_min' => 18, 'age_max' => 23,
        'requirement' => null, 'description' => 'Open trial for strikers.', 'deadline' => now()->addDays(20)->toDateString(),
        'free_trial_declared' => true, 'is_womens' => false, 'publish' => true, ...$over,
    ];
    // Variation selectors, tag characters, shorthand format controls, Mongolian selectors, a language tag, controls.
    $invisible = ["\u{FE0F}", "\u{E0100}\u{E0041}", "\u{1BCA0}\u{FFF0}", "\u{180B}\u{180F}", "\u{E0001}", " \u{FE0F}\n\u{0}\u{2066} "];
    foreach ($invisible as $text) {
        $this->actingAs($staff)->post(route('club_offers.store'), $form(['description' => $text]))
            ->assertSessionHasErrors(['description' => 'club_offers.errors.description_required']);
    }
    expect(Offer::count())->toBe(0);

    // A draft keeps no description, and its Publish button refuses.
    $this->actingAs($staff)->post(route('club_offers.store'), $form(['description' => "\u{FE0F}", 'publish' => false]))->assertSessionHasNoErrors();
    $draft = Offer::sole();
    expect($draft->only(['description', 'status']))->toBe(['description' => null, 'status' => 'draft']);
    $this->actingAs($staff)->post(route('club_offers.publish', $draft))->assertSessionHasErrors(['offer' => 'club_offers.errors.description_required']);
    expect($draft->fresh()->status)->toBe('draft');

    // A draft saved before the fix with such a description: "My posted offers" says why it can't be published, Publish refuses.
    $draft->forceFill(['description' => "\u{E0100}\u{E0041}"])->save();
    $this->actingAs($staff)->get(route('club_offers'))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->component('club-offers/index')->where('offers.0.publish_block', 'description_required'));
    $this->actingAs($staff)->post(route('club_offers.publish', $draft))->assertSessionHasErrors(['offer' => 'club_offers.errors.description_required']);
    expect($draft->fresh()->status)->toBe('draft');

    // A visible text keeps its emoji presentation selector; an online offer can't lose its description that way.
    $this->actingAs($staff)->put(route('club_offers.update', $draft), $form(['description' => "Open trial ⚽\u{FE0F}"]))->assertSessionHasNoErrors();
    expect($draft->fresh()->only(['description', 'status']))->toBe(['description' => "Open trial ⚽\u{FE0F}", 'status' => 'published']);
    $this->actingAs($staff)->put(route('club_offers.update', $draft), $form(['description' => "\u{180B}\u{180F}"]))
        ->assertSessionHasErrors(['description' => 'club_offers.errors.description_required']);
    expect($draft->fresh()->description)->toBe("Open trial ⚽\u{FE0F}");

    // Trial days: saved with no description.
    $this->actingAs($staff)->post(route('trial_days.store'), [
        'club_id' => $club->id, 'title' => 'Trial day', 'city' => 'Dakar', 'country' => 'SN', 'venue' => 'Stade Iba Mar Diop',
        'event_date' => now()->addDays(14)->toDateString(), 'start_time' => '09:00', 'position' => null, 'age_min' => 16,
        'age_max' => 20, 'capacity' => 40, 'description' => "\u{E0100}\u{E0041}\u{FE0F}", 'free_trial_declared' => true,
    ])->assertSessionHasNoErrors();
    expect(TrialDay::sole()->description)->toBeNull();
});

it('drops control characters from free texts and both checkers, keeping tabs and line breaks (B238)', function () {
    foreach ([0x00, 0x01, 0x08, 0x0E, 0x1B, 0x1F, 0x7F, 0x80, 0x9F] as $cp) {
        $char = mb_chr($cp, 'UTF-8');
        expect(TypedText::withoutDirectionControls("se{$char}nd"))->toBe('send', sprintf('U+%04X', $cp))
            ->and(ScamSignals::normalizeText("se{$char}nd"))->toBe('send', sprintf('U+%04X', $cp))
            // One-line texts: U+001C–U+001F end a segment, so they keep the words apart there (B143).
            ->and(TypedText::clean("se{$char}nd"))->toBe($cp >= 0x1C && $cp <= 0x1F ? 'se nd' : 'send', sprintf('U+%04X', $cp));
    }
    $lines = "Line one\tA\r\nLine two\u{85}three\u{0B}four\u{0C}five\nsix";
    expect(TypedText::withoutDirectionControls($lines))->toBe($lines);

    // A Community post (free text): saved without U+0000, and flagged.
    $player = PlayerProfile::factory()->aged(22)->create(['residence_country' => 'GH'])->user->fresh();
    $this->actingAs($player)->post(route('community.store'), [
        'category' => 'tip', 'body' => "Tip: To be selected, se\u{0}nd 20000 F to the coordinator before the test.",
    ])->assertSessionHasNoErrors();
    expect(CommunityPost::sole()->only(['body', 'flags']))
        ->toBe(['body' => 'Tip: To be selected, send 20000 F to the coordinator before the test.', 'flags' => ['asks_for_money']]);

    // An offer description: saved without the control character, its line break kept.
    [$club, $staff] = icClub();
    $this->actingAs($staff)->post(route('club_offers.store'), [
        'club_id' => $club->id, 'role' => 'player', 'type' => 'trial', 'position' => 'striker', 'country' => 'BE',
        'city' => 'Liège', 'level' => 'second_tier', 'league' => null, 'age_min' => 18, 'age_max' => 23, 'requirement' => null,
        'description' => "Open trial.\nTwo days\u{0} in\u{1B} March.", 'deadline' => now()->addDays(20)->toDateString(),
        'free_trial_declared' => true, 'is_womens' => false, 'publish' => true,
    ])->assertSessionHasNoErrors();
    expect(Offer::sole()->description)->toBe("Open trial.\nTwo days in March.");
});
