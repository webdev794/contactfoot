<?php

use App\Exceptions\OfferNotPublishable;
use App\Models\Club;
use App\Models\Offer;
use App\Models\TrialDay;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

// Offer checker follow-ups (decisions.md 2026-12-29): the server reads a club's offer texts with the rule-based checker
// (ScamSignals) when the offer goes or stays online, with the trial days' rule: money, a "guaranteed" contract or visa, an
// outside contact are refused with the reason under the field; drafts are kept; urgency and ID papers stay warnings.

/** A verified club with one staff member. */
function ocClub(): array
{
    $club = Club::factory()->verified()->create(['country' => 'BE']);
    $staff = User::factory()->club()->create();
    $club->members()->attach($staff->id, ['member_role' => 'owner']);

    return [$club, $staff];
}

function ocData(Club $club, array $over = []): array
{
    return array_merge([
        'club_id' => $club->id, 'role' => 'player', 'type' => 'trial', 'position' => 'striker', 'country' => 'BE',
        'city' => 'Liège', 'level' => 'second_tier', 'league' => 'Challenger Pro League', 'age_min' => 18, 'age_max' => 23,
        'requirement' => null, 'description' => 'Open trial for strikers at our training centre, two days in March.',
        'deadline' => now()->addDays(20)->toDateString(), 'free_trial_declared' => true, 'is_womens' => false, 'publish' => true,
    ], $over);
}

function ocPublished(Club $club, array $over = []): Offer
{
    $offer = Offer::factory()->create(['club_id' => $club->id, 'description' => 'Open trial for strikers.', ...$over]);
    $offer->publish();

    return $offer->fresh();
}

it('refuses to publish an offer that asks for money, promises a contract or gives a contact, in any language', function (string $field, string $text, string $reason) {
    [$club, $staff] = ocClub();

    $this->actingAs($staff)->post(route('club_offers.store'), ocData($club, [$field => $text]))
        ->assertSessionHasErrors([$field => 'club_offers.errors.'.$reason]);

    expect(Offer::where('club_id', $club->id)->count())->toBe(0);
})->with([
    'fr money' => ['description', 'Essai gratuit. Envoyez 25 000 F de frais de dossier par Orange Money avant vendredi.', 'asks_for_money'],
    'en guarantee' => ['description', 'Guaranteed pro contract for the best player of the trial.', 'guarantee'],
    'en contact in the city' => ['city', 'Dakar, call 77 123 45 67', 'outside_contact'],
    'en contact in the requirement' => ['requirement', 'WhatsApp me first', 'outside_contact'],
    'ru contract 100%' => ['description', 'Просмотр для нападающих. Контракт 100% будет.', 'guarantee'],
    'de visa costs' => ['description', 'Probetraining für Stürmer. Kosten für das Visum: 300 Euro.', 'asks_for_money'],
    'zh traditional visa fee' => ['description', '前鋒試訓。簽證費500元，先交錢。', 'asks_for_money'],
    'ar contract guarantee' => ['description', 'اختبار للمهاجمين مع ضمان عقد احترافي.', 'guarantee'],
]);

it('publishes a clean offer, and one with only urgency or ID-paper warnings', function (string $text) {
    [$club, $staff] = ocClub();

    $this->actingAs($staff)->post(route('club_offers.store'), ocData($club, ['description' => $text]))
        ->assertSessionHasNoErrors()->assertRedirect();

    expect(Offer::where('club_id', $club->id)->sole()->status)->toBe('published');
})->with([
    'clean' => ['Open trial for strikers at our training centre, two days in March. The club pays travel and housing.'],
    'club-paid visa costs (de)' => ['Probetraining für Stürmer. Die Kosten für das Visum übernimmt der Verein.'],
    'denied signing (zh)' => ['前锋试训。不保证签约，要看试训表现。'],
    'denied guarantee (ar)' => ['اختبار للمهاجمين. لا يوجد ضمان عقد، فقط اختبار عادل.'],
    'ID papers' => ['Open trial for strikers. Bring your passport.'],
    'urgency' => ['Open trial for strikers. Limited places.'],
]);

it('keeps a draft with a scam sign as typed, and shows why it cannot be published', function () {
    [$club, $staff] = ocClub();

    $this->actingAs($staff)->post(route('club_offers.store'), ocData($club, ['publish' => false, 'description' => 'Trial fee 20 000 F.']))
        ->assertSessionHasNoErrors();
    $draft = Offer::where('club_id', $club->id)->sole();
    expect($draft->status)->toBe('draft')->and($draft->description)->toBe('Trial fee 20 000 F.');

    $this->actingAs($staff)->get(route('club_offers', ['offer' => $draft->id]))->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('offers.0.publish_block', 'asks_for_money'));

    $this->actingAs($staff)->post(route('club_offers.publish', $draft))
        ->assertSessionHasErrors(['offer' => 'club_offers.errors.asks_for_money']);
    expect($draft->fresh()->status)->toBe('draft');
});

it('refuses an edit that adds a scam sign to a published offer, and keeps the offer as it was', function () {
    [$club, $staff] = ocClub();
    $offer = ocPublished($club, ['role' => 'player', 'type' => 'trial', 'position' => 'striker', 'country' => 'BE']);

    $this->actingAs($staff)->put(route('club_offers.update', $offer), ocData($club, [
        'club_id' => null, 'publish' => false, 'description' => 'Open trial for strikers. Send the 50 000 F registration by Wave.',
    ]))->assertSessionHasErrors(['description' => 'club_offers.errors.asks_for_money']);

    expect($offer->fresh()->description)->toBe('Open trial for strikers.')
        ->and($offer->fresh()->status)->toBe('published');

    // A clean edit still saves.
    $this->actingAs($staff)->put(route('club_offers.update', $offer), ocData($club, ['club_id' => null, 'publish' => false]))
        ->assertSessionHasNoErrors();
    expect($offer->fresh()->description)->toBe('Open trial for strikers at our training centre, two days in March.');
});

it('checks the texts in the model too: the club publishing, saving a published offer, reopening and putting back', function () {
    [$club, $staff] = ocClub();

    $draft = Offer::factory()->create(['club_id' => $club->id, 'description' => 'Visa guaranteed for every player.']);
    expect(fn () => $draft->publishByClub($staff))->toThrow(OfferNotPublishable::class, 'guarantee');
    expect($draft->fresh()->status)->toBe('draft');

    $published = ocPublished($club);
    $published->description = 'Contact me on Telegram: sahel_tel';
    expect(fn () => $published->save())->toThrow(OfferNotPublishable::class, 'outside_contact');
    expect($published->fresh()->description)->toBe('Open trial for strikers.');

    // An offer that went online before the server checked its texts can still be closed; reopening it reads them.
    $old = ocPublished($club);
    Offer::whereKey($old->id)->update(['description' => 'Registration fee 20 000 F']); // as saved before the check
    $old = $old->fresh();
    $old->closeByClub($staff);
    expect($old->fresh()->status)->toBe('closed');
    expect(fn () => $old->fresh()->publishByClub($staff))->toThrow(OfferNotPublishable::class, 'asks_for_money');

    // The team puts an offer back only when its texts pass (Administration › Reports maps this to admin.reports.errors.texts).
    $admin = User::factory()->admin()->create();
    $hidden = $old->fresh();
    $hidden->hide($admin);
    expect(fn () => $hidden->putBack($admin))->toThrow(OfferNotPublishable::class, 'asks_for_money');
    expect($hidden->fresh()->status)->toBe('hidden');
});

// B271, B272: the server rule of trial days and offers (TrialDay::textBlockReason) reads Latin look-alikes in Russian words
// and no longer refuses an honest "no guaranteed contract".
it('refuses look-alike Russian scam texts and accepts denied contracts (B271, B272)', function () {
    expect(TrialDay::textBlockReason(['Trial in Dakar. Мы гapaнтиpуeм визу']))->toBe('guarantee')
        ->and(Offer::textBlockReason(['Oплaтa чepeз CБП']))->toBe('asks_for_money')
        ->and(TrialDay::textBlockReason(['Prueba gratuita para delanteros sub-19. No hay contrato garantizado: el club decide tras la prueba.']))->toBeNull()
        ->and(TrialDay::textBlockReason(['免费试训，我们不保证签约，表现好才有机会。']))->toBeNull()
        ->and(Offer::textBlockReason(['لا يوجد عقد مضمون', 'Não há contrato garantido']))->toBeNull();

    [$club, $staff] = ocClub();
    $this->actingAs($staff)->post(route('club_offers.store'), ocData($club, ['description' => 'Prueba gratuita para delanteros. No hay contrato garantizado: el club decide tras la prueba.']))
        ->assertSessionHasNoErrors();
    expect(Offer::where('club_id', $club->id)->sole()->status)->toBe('published');
});
