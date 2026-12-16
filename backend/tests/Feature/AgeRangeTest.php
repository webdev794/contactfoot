<?php

use App\Exceptions\CannotApply;
use App\Exceptions\TrialActionRefused;
use App\Models\Application;
use App\Models\Club;
use App\Models\CoachProfile;
use App\Models\Guardian;
use App\Models\Media;
use App\Models\Offer;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Models\VirtualTrial;
use App\Models\VirtualTrialSubmission;
use App\Services\OfferBoard;
use Database\Seeders\DemoSeeder;
use Inertia\Testing\AssertableInertia as Assert;

// Q16: offers and virtual trials keep showing to everyone, but only players (and coaches, when a coach
// offer sets a range) inside the age range can apply / send.

/** A player whose birthday was exactly $years years ago today (so age() === $years). */
function arPlayer(int $years, string $position = 'striker'): User
{
    return PlayerProfile::factory()->create([
        'position' => $position, 'date_of_birth' => now()->subYears($years)->toDateString(),
    ])->user->fresh();
}

function arTrial(array $over = []): VirtualTrial
{
    $club = Club::factory()->verified()->create(['country' => 'BE']);
    $staff = User::factory()->club()->create();
    $club->members()->attach($staff->id, ['member_role' => 'owner']);

    return VirtualTrial::create(array_merge([
        'club_id' => $club->id, 'title' => 'Strikers aged 18 to 23', 'position' => 'striker', 'country' => 'BE',
        'age_min' => 18, 'age_max' => 23, 'drills' => ['sprint', 'shots'], 'deadline' => now()->addDays(10)->toDateString(),
        'free_trial_declared' => true,
    ], $over));
}

it('blocks applying outside the offer age range, bounds included, on every path', function () {
    $offer = Offer::factory()->published()->create(['age_min' => 18, 'age_max' => 23]);

    expect(arPlayer(18)->applyBlockReason($offer))->toBeNull()
        ->and(arPlayer(23)->applyBlockReason($offer))->toBeNull()
        ->and(arPlayer(24)->applyBlockReason($offer))->toBe('age_out_of_range');

    $old = arPlayer(30);
    // Still listed on the board, with the reason for the Apply popup.
    $this->actingAs($old)->get(route('opportunities'))
        ->assertInertia(fn (Assert $p) => $p->where('offers.0.id', $offer->id)->where('offers.0.apply_block', 'age_out_of_range'));
    // Direct request, model method and raw insert are all refused.
    $this->actingAs($old)->post(route('offers.apply', $offer))->assertSessionHasErrors(['apply' => 'age_out_of_range']);
    expect(fn () => Application::submit($old, $offer))->toThrow(CannotApply::class)
        ->and(fn () => Application::create(['user_id' => $old->id, 'offer_id' => $offer->id]))->toThrow(CannotApply::class)
        ->and(Application::count())->toBe(0);

    $this->actingAs(arPlayer(21))->post(route('offers.apply', $offer))->assertSessionHasNoErrors();
    expect(Application::count())->toBe(1);
});

it('handles offers with only a minimum or only a maximum age', function () {
    $from = Offer::factory()->published()->create(['age_min' => 20, 'age_max' => null]);
    $to = Offer::factory()->published()->create(['age_min' => null, 'age_max' => 19]);
    $open = Offer::factory()->published()->create(['age_min' => null, 'age_max' => null]);
    $p19 = arPlayer(19);
    $p35 = arPlayer(35);

    expect($p19->applyBlockReason($from))->toBe('age_out_of_range')
        ->and($p35->applyBlockReason($from))->toBeNull()
        ->and($p19->applyBlockReason($to))->toBeNull()
        ->and($p35->applyBlockReason($to))->toBe('age_out_of_range')
        ->and($p35->applyBlockReason($open))->toBeNull();
});

it('asks for the date of birth first, and gives the age reason before the guardian one', function () {
    $offer = Offer::factory()->published()->create(['age_min' => 18, 'age_max' => 23]);
    $noDob = PlayerProfile::factory()->create(['date_of_birth' => null])->user->fresh();
    expect($noDob->applyBlockReason($offer))->toBe('date_of_birth_required');

    // A 15-year-old without a guardian: the offer is not for them at all, so age comes first.
    $minor = arPlayer(15);
    expect($minor->applyBlockReason($offer))->toBe('age_out_of_range');
    Guardian::factory()->create(['minor_user_id' => $minor->id]);
    expect($minor->fresh()->applyBlockReason($offer))->toBe('age_out_of_range');
});

it('applies the range to coaches only when the coach offer sets one', function () {
    $coach = CoachProfile::factory()->create(['date_of_birth' => now()->subYears(45)->toDateString()])->user->fresh();
    $noRange = Offer::factory()->forCoaches()->published()->create();
    $ranged = Offer::factory()->forCoaches()->published()->create(['age_min' => 25, 'age_max' => 40]);

    expect($coach->applyBlockReason($noRange))->toBeNull()
        ->and($coach->applyBlockReason($ranged))->toBe('age_out_of_range');

    // A coach without a date of birth may apply to coach offers without a range, not to ranged ones.
    $noDob = CoachProfile::factory()->create(['date_of_birth' => null])->user->fresh();
    expect($noDob->applyBlockReason($noRange))->toBeNull()
        ->and($noDob->applyBlockReason($ranged))->toBe('date_of_birth_required');
});

it('does not recommend offers the player is too old or too young for, but keeps them on the board', function () {
    $player = arPlayer(30, 'attacking_midfielder');
    $tooYoungFor = Offer::factory()->published()->create(['position' => 'attacking_midfielder', 'age_min' => 18, 'age_max' => 23]);
    $fits = Offer::factory()->published()->create(['position' => 'centre_back', 'age_min' => 25, 'age_max' => 32]);

    expect(OfferBoard::recommended($player)->pluck('id')->all())->toBe([$fits->id]);
    $this->actingAs($player)->get(route('home'))
        ->assertInertia(fn (Assert $p) => $p->where('recommended.0.id', $fits->id)->has('recommended', 1));
    $this->actingAs($player)->get(route('opportunities'))
        ->assertInertia(fn (Assert $p) => $p->has('offers', 2));
    expect($tooYoungFor->fresh()->isPubliclyVisible())->toBeTrue();
});

it('blocks attaching videos and sending a virtual trial outside its age range', function () {
    $trial = arTrial();
    $old = arPlayer(25);
    $video = Media::factory()->verifiedClubsOnly()->create(['user_id' => $old->id]);

    // Still listed, with the reason shown instead of the drills form.
    $this->actingAs($old)->get(route('virtual_trials'))->assertInertia(function (Assert $p) use ($trial) {
        $row = collect($p->toArray()['props']['trials'])->firstWhere('id', $trial->id);
        expect($row)->not->toBeNull()->and($row['block'])->toBe('age_out_of_range');
    });
    $this->actingAs($old)->post(route('virtual_trials.attach', [$trial, 'sprint']), ['media_id' => $video->id])
        ->assertSessionHasErrors(['trial' => 'virtual_trials.errors.age_out_of_range']);
    expect(fn () => VirtualTrialSubmission::draftFor($old, $trial))->toThrow(TrialActionRefused::class)
        ->and(VirtualTrialSubmission::count())->toBe(0);

    // A draft started while inside the range can't be sent once the range no longer fits (checked on send).
    $player = arPlayer(21);
    foreach ($trial->drills as $drill) {
        $this->actingAs($player)->post(route('virtual_trials.attach', [$trial, $drill]), [
            'media_id' => Media::factory()->verifiedClubsOnly()->create(['user_id' => $player->id])->id,
        ])->assertSessionHasNoErrors();
    }
    $trial->update(['age_min' => 22]);
    $this->actingAs($player)->post(route('virtual_trials.send', $trial))
        ->assertSessionHasErrors(['trial' => 'virtual_trials.errors.age_out_of_range']);
    expect(VirtualTrialSubmission::sole()->status)->toBe('draft');

    $trial->update(['age_min' => 18]);
    $this->actingAs($player)->post(route('virtual_trials.send', $trial))->assertSessionHasNoErrors();
    expect(VirtualTrialSubmission::sole()->status)->toBe('sent');
});

it('has the age range texts in all 8 languages', function () {
    $dir = base_path('../packages/shared/src/i18n/locales');
    $keys = ['opportunities.block.title_age', 'opportunities.block.age_out_of_range', 'virtual_trials.errors.age_out_of_range'];
    foreach (['between', 'from', 'to'] as $v) {
        array_push($keys, "opportunities.block.age_players_$v", "opportunities.block.age_coaches_$v", "virtual_trials.errors.age_$v");
    }
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $messages = json_decode(file_get_contents("$dir/$lang.json"), true);
        expect(array_values(array_filter($keys, fn ($k) => ! isset($messages[$k]))))->toBe([], "$lang is missing keys");
    }
    $en = json_decode(file_get_contents("$dir/en.json"), true);
    expect($en['opportunities.block.age_players_between'])->toBe('This offer is for players aged {min}–{max}.')
        ->and($en['virtual_trials.errors.age_between'])->toBe('This trial is for players aged {min}–{max}.');
});

it('keeps the demo data usable: test@ can apply and send a trial, ward@ (15) can send the Académie Horizon trial', function () {
    $this->seed(DemoSeeder::class);
    $yaya = User::firstWhere('email', 'test@example.com');
    $applicable = Offer::publiclyVisible()->get()->filter(fn (Offer $o) => $yaya->applyBlockReason($o) === null);
    $sendable = VirtualTrial::all()->filter(fn (VirtualTrial $t) => $yaya->trialBlockReason($t) === null);
    expect($applicable->count())->toBeGreaterThanOrEqual(3)
        ->and($sendable->count())->toBeGreaterThanOrEqual(1);

    $ward = User::firstWhere('email', 'ward@example.com');
    $horizon = VirtualTrial::whereHas('club', fn ($q) => $q->where('name', 'Académie Horizon'))->sole();
    // Demo offers start at 16, so ward@ tries the guardian flow on the Horizon trial (15–19).
    expect($ward->trialBlockReason($horizon))->toBeNull()
        ->and(Offer::publiclyVisible()->get()->every(fn (Offer $o) => $ward->applyBlockReason($o) !== null))->toBeTrue();
});
