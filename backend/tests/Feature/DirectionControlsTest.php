<?php

use App\Models\AgentProfile;
use App\Models\CoachProfile;
use App\Models\CommunityPost;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\PhotographerProfile;
use App\Models\PlayerProfile;
use App\Models\SponsorProfile;
use App\Models\User;
use App\Services\ScamSignals;
use App\Services\TypedText;
use Inertia\Testing\AssertableInertia as Assert;

// B154: texts typed by members are stored without the characters that change the order a line is shown in (bidi
// embeddings, overrides and isolates, direction marks: TypedText::DIRECTION). The checkers (ScamSignals, offerChecker.ts)
// drop them before reading, so a money request typed backwards after a right-to-left override passed them and read
// forwards on the page. Stored without them, the page shows the letters in the order the checker read them.

/** A sentence typed backwards after a right-to-left override: shown forwards by the browser, read backwards by the checker. */
function dcBackwards(string $sentence): string
{
    return "\u{202E}".strrev($sentence)."\u{202C}";
}

/** The Sponsors page's programmes as a guest sees them. */
function dcSponsors($test): array
{
    $out = null;
    $test->get(route('sponsors'))->assertOk()->assertInertia(function (Assert $p) use (&$out) {
        $out = $p->toArray()['props']['sponsors'];
    });

    return $out;
}

it('saves a sponsor programme without direction controls, so the checker and the page read the same order (B154)', function () {
    $sponsor = User::factory()->create(['role' => 'sponsor']);
    $money = 'To be selected, send 20000 F to the coordinator before the test.';
    $form = fn (array $over = []) => [
        'name' => 'Lagune Telecom', 'kind' => 'mobile_operator', 'country' => 'CI', 'offer' => 'Free data bundle.',
        'listed' => true, 'pack' => null, ...$over,
    ];

    // Typed forwards: refused. Typed backwards after a right-to-left override: the letters are kept in the order typed.
    $this->actingAs($sponsor)->put(route('sponsors.profile'), $form(['offer' => 'Free data bundle. '.$money]))
        ->assertSessionHasErrors(['offer' => 'sponsors.errors.money']);
    expect(SponsorProfile::count())->toBe(0);
    $this->actingAs($sponsor)->put(route('sponsors.profile'), $form([
        'name' => "Lagune\u{2067} Telecom\u{2069}\u{200F}", 'offer' => 'Free data bundle. '.dcBackwards($money),
    ]))->assertSessionHasNoErrors();
    $profile = SponsorProfile::sole();
    expect($profile->offer)->toBe('Free data bundle. '.strrev($money))
        ->and($profile->name)->toBe('Lagune Telecom')
        ->and(preg_match(TypedText::DIRECTION, $profile->offer.$profile->name))->toBe(0)
        ->and(ScamSignals::check($profile->offer)['flags'])->toBe(ScamSignals::check('Free data bundle. '.dcBackwards($money))['flags']);

    // The page shows the stored order (backwards: harmless), never the sentence forwards.
    $card = dcSponsors($this)[0];
    expect($card['offer'])->toBe('Free data bundle. '.strrev($money))
        ->and(json_encode($card))->not->toContain('coordinator');

    // A text stored before this fix, with the override, is shown cleaned too.
    $profile->forceFill(['offer' => 'Free kit. '.dcBackwards($money)])->save();
    expect(dcSponsors($this)[0]['offer'])->toBe('Free kit. '.strrev($money));
});

it('stores messages and community posts without direction controls, line breaks kept (B154)', function () {
    $agent = User::factory()->create(['role' => 'agent']);
    AgentProfile::create(['user_id' => $agent->id, 'country' => 'SN', 'work_countries' => ['FR'], 'languages' => ['fr'], 'licence_number' => 'L-1', 'listed' => true]);
    $player = PlayerProfile::factory()->aged(22)->create(['residence_country' => 'GH'])->user->fresh();

    $this->actingAs($player)->post(route('messages.contact', $agent), ['body' => "Hello\n".dcBackwards('Send 20000 F first.')])->assertRedirect();
    expect(Message::sole()->body)->toBe("Hello\n".strrev('Send 20000 F first.'));
    // A message made only of direction controls is an empty message.
    $this->actingAs($player)->post(route('messages.send', Conversation::sole()), ['body' => "\u{202E}\u{2066}\u{202C}"])
        ->assertSessionHasErrors(['body' => 'messages.errors.body_required']);
    expect(Message::count())->toBe(1);

    $this->actingAs($player)->post(route('community.store'), ['category' => 'tip', 'body' => "Train\n\n".dcBackwards('Send 20000 F first.')."\u{200E}!"])
        ->assertSessionHasNoErrors();
    expect(CommunityPost::sole()->body)->toBe("Train\n\n".strrev('Send 20000 F first.').'!');
    $this->actingAs($player)->post(route('community.store'), ['category' => 'tip', 'body' => "\u{202E}\u{202C}"])
        ->assertSessionHasErrors(['body' => 'community.errors.body_required']);
});

it('stores agent, photographer and coach profile texts without direction controls (B154)', function () {
    $agent = User::factory()->create(['role' => 'agent']);
    $agentForm = fn (array $over = []) => [
        'country' => 'MA', 'work_countries' => ['FR'], 'languages' => ['fr'], 'other_languages' => null,
        'licence_number' => "\u{202E}7540-213202", 'licence_body' => "FI\u{2066}FA", 'specialities' => "Ligue\u{200E} 1",
        'represents_minors' => false, 'listed' => true, ...$over,
    ];
    $this->actingAs($agent)->put(route('agents.profile'), $agentForm())->assertSessionHasNoErrors();
    expect(AgentProfile::sole()->only(['licence_number', 'licence_body', 'specialities']))
        ->toBe(['licence_number' => '7540-213202', 'licence_body' => 'FIFA', 'specialities' => 'Ligue 1']);
    // A licence number made only of direction controls is no licence number.
    $this->actingAs($agent)->put(route('agents.profile'), $agentForm(['licence_number' => "\u{202E}\u{202C}"]))->assertSessionHasErrors('licence_number');

    $photographer = User::factory()->create(['role' => 'photographer']);
    $this->actingAs($photographer)->put(route('photographers.profile'), [
        'name' => "Studio\u{202E} enugaL", 'city' => "Da\u{2067}kar", 'country' => 'SN', 'services' => ['full_match'], 'rate_from' => 25000,
        'rate_currency' => 'XOF', 'delivery_hours' => 48, 'listed' => true,
    ])->assertSessionHasNoErrors();
    expect(PhotographerProfile::sole()->only(['name', 'city']))->toBe(['name' => 'Studio enugaL', 'city' => 'Dakar']);

    $coach = CoachProfile::factory()->create(['name' => 'Moussa Traore'])->fresh();
    $this->actingAs($coach->user)->put(route('passport.update'), [
        'name' => "Moussa\u{200F} Traore", 'declared_licence' => "\u{202D}CAF B", 'current_club' => "AS\u{2068} Dakar",
        'availability' => "No\u{061C}w", 'bio' => "Line one\n\u{202E}owt eniL", 'date_of_birth' => $coach->date_of_birth->toDateString(),
    ])->assertSessionHasNoErrors();
    expect($coach->fresh()->only(['name', 'declared_licence', 'current_club', 'availability', 'bio']))->toBe([
        'name' => 'Moussa Traore', 'declared_licence' => 'CAF B', 'current_club' => 'AS Dakar', 'availability' => 'Now',
        'bio' => "Line one\nowt eniL",
    ]);
});
