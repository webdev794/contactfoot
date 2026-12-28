<?php

use App\Models\CareerEntry;
use App\Models\Media;
use App\Models\Offer;
use App\Models\PlayerProfile;
use App\Models\TrainingLessonCompletion;
use App\Models\User;
use App\Services\Codes;
use Inertia\Testing\AssertableInertia as Assert;

// My space › Training (lessons + quiz, progress per user, badge on the passport) and B45 (Home "Recommended" empty text).

function trPlayer(int $age = 21): User
{
    return PlayerProfile::factory()->aged($age)->create(['position' => 'striker'])->user->fresh();
}

/** Right answer of a lesson (server-only config, B46). */
function trRight(string $lesson): int
{
    return (int) config("training.answers.$lesson");
}

function trProps($test, ?User $user, string $route = 'training'): array
{
    $out = null;
    ($user ? $test->actingAs($user) : $test)->get(route($route))->assertOk()
        ->assertInertia(function (Assert $p) use (&$out) {
            $out = $p->toArray()['props'];
        });

    return $out;
}

it('opens Training for guests with the six lessons, without answers', function () {
    $this->get(route('training'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->component('training/index')
        ->where('signedIn', false)
        ->where('lessons', ['football_cv', 'scouting_video', 'spot_a_scam', 'succeed_at_trial', 'understand_contract', 'recover_like_a_pro'])
        ->where('done', [])
        ->missing('answers'));
    expect(json_encode(trProps($this, null)))->not->toContain('"answer"');
});

it('asks guests to sign in before answering', function () {
    $this->post(route('training.answer', 'football_cv'), ['answer' => 0])->assertRedirect(route('login'));
    expect(TrainingLessonCompletion::count())->toBe(0);
});

it('stores a right answer once and refuses a wrong one', function () {
    $user = trPlayer();
    $wrong = (trRight('spot_a_scam') + 1) % 3;

    $this->actingAs($user)->from(route('training'))->post(route('training.answer', 'spot_a_scam'), ['answer' => $wrong])
        ->assertRedirect(route('training'))->assertSessionHasErrors(['answer' => 'training.wrong']);
    expect($user->trainingCompletions()->count())->toBe(0);

    foreach ([1, 2] as $_) {
        $this->actingAs($user)->post(route('training.answer', 'spot_a_scam'), ['answer' => trRight('spot_a_scam')])->assertSessionHasNoErrors();
    }
    expect($user->trainingCompletions()->pluck('lesson')->all())->toBe(['spot_a_scam'])
        ->and(trProps($this, $user)['done'])->toBe(['spot_a_scam']);

    // Another user's progress is their own.
    expect(trProps($this, trPlayer())['done'])->toBe([]);
});

it('validates the lesson and the answer', function () {
    $user = trPlayer();
    $this->actingAs($user)->post(route('training.answer', 'no_such_lesson'), ['answer' => 0])->assertNotFound();
    foreach ([[], ['answer' => 3], ['answer' => -1], ['answer' => 'x']] as $data) {
        $this->actingAs($user)->post(route('training.answer', 'football_cv'), $data)->assertSessionHasErrors(['answer' => 'training.errors.answer']);
    }
    expect(TrainingLessonCompletion::count())->toBe(0);
});

it('refuses suspended accounts', function () {
    $user = trPlayer();
    $user->forceFill(['status' => 'suspended'])->save();
    $this->actingAs($user)->post(route('training.answer', 'football_cv'), ['answer' => trRight('football_cv')])->assertForbidden();
});

it('gives the Contactfoot Ready badge on the passport after all six lessons, and a Home step until then', function () {
    $user = trPlayer();
    $lessons = Codes::list('training_lessons');
    $step = fn () => collect(trProps($this, $user, 'home')['nextSteps'])->firstWhere('key', 'home.steps.training_count');

    expect($step())->toMatchArray(['page' => 'training', 'params' => ['done' => 0, 'count' => 6]])
        ->and(trProps($this, $user, 'passport')['trainingBadge'])->toBeFalse();

    foreach (array_slice($lessons, 0, 5) as $lesson) {
        $this->actingAs($user)->post(route('training.answer', $lesson), ['answer' => trRight($lesson)]);
    }
    expect($step()['params'])->toBe(['done' => 5, 'count' => 6])
        ->and(trProps($this, $user, 'passport')['trainingBadge'])->toBeFalse();

    $this->actingAs($user)->post(route('training.answer', $lessons[5]), ['answer' => trRight($lessons[5])]);
    expect($step())->toBeNull()
        ->and($user->fresh()->hasTrainingBadge())->toBeTrue()
        ->and(trProps($this, $user, 'passport')['trainingBadge'])->toBeTrue();
});

it('exports and erases the training progress with the account', function () {
    $user = trPlayer();
    $this->actingAs($user)->post(route('training.answer', 'football_cv'), ['answer' => trRight('football_cv')]);

    $export = $this->actingAs($user)->get(route('account.export'))->assertOk()->json();
    expect($export['trainingCompletions'][0]['lesson'])->toBe('football_cv');

    $user->delete();
    expect(TrainingLessonCompletion::count())->toBe(0);
});

// ---- B45: Home "Recommended" empty text --------------------------------------------------------------

/** A player with a 100 % passport. */
function trCompletePlayer(int $age): User
{
    $profile = PlayerProfile::factory()->aged($age)->create(['position' => 'striker', 'bio' => 'Fast striker.', 'current_club' => 'ASEC Mimosas']);
    CareerEntry::factory()->create(['player_profile_id' => $profile->id]);
    Media::factory()->create(['user_id' => $profile->user_id]);
    Media::factory()->photo()->create(['user_id' => $profile->user_id]);

    return $profile->user->fresh();
}

it('tells a player with a complete passport that no offer fits their age, not to complete the passport (B45)', function () {
    Offer::factory()->published()->create(['position' => 'striker', 'age_min' => 16, 'age_max' => 18]);
    $young = trCompletePlayer(15);

    $props = trProps($this, $young, 'home');
    expect($props['recommended'])->toBe([])
        ->and($props['recommendedEmpty'])->toBe('no_match');
    expect(collect($props['counters'])->firstWhere('key', 'home.counters.passport_complete')['value'])->toBe(100);
    // No open offer accepts their age: no "Send your first application" step either.
    expect(collect($props['nextSteps'])->pluck('key'))->not->toContain('home.steps.first_application');

    // An offer that accepts 15 brings the step back.
    Offer::factory()->published()->create(['position' => 'striker', 'age_min' => 14, 'age_max' => 16]);
    expect(collect(trProps($this, $young, 'home')['nextSteps'])->pluck('key'))->toContain('home.steps.first_application');
});

it('keeps the passport hint while the passport is incomplete (B45)', function () {
    Offer::factory()->published()->create(['position' => 'striker', 'age_min' => 16, 'age_max' => 18]);
    $props = trProps($this, trPlayer(15), 'home');
    expect($props['recommended'])->toBe([])->and($props['recommendedEmpty'])->toBe('passport');

    // No passport at all: passport hint too. Guests and clubs: no reason.
    $noPassport = User::factory()->create(['role' => 'player']);
    expect(trProps($this, $noPassport, 'home')['recommendedEmpty'])->toBe('passport');
    $this->app['auth']->forgetGuards();
    expect(trProps($this, null, 'home')['recommendedEmpty'])->toBeNull();
});

it('has every training and B45 text in all 8 languages', function () {
    $dir = base_path('../packages/shared/src/i18n/locales');
    $keys = ['pages.training.title', 'pages.training.subtitle', 'nav.training', 'home.steps.training_count.other', 'home.recommended_no_match',
        'training.correct', 'training.wrong', 'training.badge', 'training.badge_earned', 'training.progress_count',
        'training.quiz_question', 'training.done', 'training.guest', 'training.errors.answer'];
    foreach (Codes::list('training_lessons') as $l) {
        foreach (['title', 'p1', 'p2', 'p3', 'question', 'o1', 'o2', 'o3'] as $part) {
            $keys[] = "training.lessons.$l.$part";
        }
    }
    foreach (['fr', 'en', 'es', 'pt', 'de', 'ru', 'zh', 'ar'] as $lang) {
        $messages = json_decode(file_get_contents("$dir/$lang.json"), true);
        expect(array_values(array_filter($keys, fn ($k) => ! isset($messages[$k]))))->toBe([], "$lang is missing keys");
    }
});

it('keeps the quiz answers out of the shared code list bundled into the JavaScript (B46)', function () {
    $json = file_get_contents(base_path('../packages/shared/src/codes/training_lessons.json'));
    expect($json)->not->toContain('answer');
    expect(json_decode($json, true))->toBe(Codes::list('training_lessons'));
    // Every lesson has a valid right answer on the server, and no answer is left for a removed lesson.
    expect(array_keys(config('training.answers')))->toEqualCanonicalizing(Codes::list('training_lessons'));
    foreach (config('training.answers') as $answer) {
        expect($answer)->toBeInt()->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual(2);
    }
});
