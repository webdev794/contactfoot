<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Codes;
use App\Services\OfferBoard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * My space › Training (myspace_training.png): six short lessons with a quiz each; all six = "Contactfoot Ready"
 * badge on the passport. Public page (guests read the lessons); answering a quiz needs an account, because the
 * progress is stored per user (training_lesson_completions). The right answer stays on the server
 * (config/training.php, B46: never in packages/shared, whose files are bundled into the JavaScript); the page
 * only gets the lesson codes (packages/shared/src/codes/training_lessons.json).
 */
class TrainingController extends Controller
{
    public function show(Request $request): Response
    {
        /** @var User|null $user */
        $user = $request->user();

        return Inertia::render('training/index', [
            'stats' => OfferBoard::heroStats(),
            'signedIn' => $user !== null,
            'lessons' => Codes::list('training_lessons'),
            'done' => $user ? $this->done($user) : [],
        ]);
    }

    /** Checks a quiz answer; a right answer finishes the lesson (once). A wrong one is an error on "answer". */
    public function answer(Request $request, string $lesson): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_if($user->isSuspended(), 403);
        abort_unless(Codes::has('training_lessons', $lesson), 404);
        $right = config("training.answers.$lesson");
        abort_if($right === null, 500, 'Training answer missing in config/training.php.');

        $data = $request->validate(['answer' => ['required', 'integer', 'min:0', 'max:2']], [
            'answer.*' => 'training.errors.answer',
        ]);
        if ((int) $data['answer'] !== (int) $right) {
            throw ValidationException::withMessages(['answer' => 'training.wrong']);
        }

        $user->trainingCompletions()->firstOrCreate(['lesson' => $lesson]);

        return back();
    }

    /** @return list<string> lesson codes the user finished, in lesson order */
    private function done(User $user): array
    {
        $done = $user->trainingCompletions()->pluck('lesson')->all();

        return array_values(array_filter(Codes::list('training_lessons'), fn ($code) => in_array($code, $done, true)));
    }
}
