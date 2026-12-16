<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * "My data" in the account dialog: JSON export of the signed-in user's own data.
 * (Erasing uses the starter kit's DELETE settings/profile, which checks the password.)
 */
class AccountController extends Controller
{
    /** Relations exported when the User model has them: relation => nested relations to load. */
    private const RELATIONS = [
        'playerProfile' => ['careerEntries'],
        'coachProfile' => [],
        'media' => [],
        'applications' => [],
        'virtualTrialSubmissions' => ['videos'],
        'savedOffers' => [],
        'trainingCompletions' => [],
        'scholarshipApplications' => [],
        'clubs' => [],
        'guardians' => [],
        'wards' => [],
    ];

    public function export(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = [
            'exported_at' => now()->toIso8601String(),
            'user' => $user->attributesToArray(),
        ];

        // Loaded one by one and defensively: the data model is still growing.
        foreach (self::RELATIONS as $relation => $nested) {
            if (! method_exists($user, $relation)) {
                continue;
            }
            try {
                $value = $user->{$relation}()->get();
                foreach ($nested as $child) {
                    $value->each(function ($model) use ($child) {
                        if (method_exists($model, $child)) {
                            $model->load($child);
                        }
                    });
                }
                $data[$relation] = $user->{$relation}() instanceof \Illuminate\Database\Eloquent\Relations\HasOne
                    ? $value->first()?->toArray()
                    : $value->toArray();
            } catch (Throwable $e) {
                report($e);
            }
        }

        $data['notifications'] = $user->notifications()->latest()->get()
            ->map(fn ($n) => ['type' => $n->type, 'data' => $n->data, 'read_at' => $n->read_at, 'created_at' => $n->created_at])
            ->all();

        return response()->json($data, 200, [
            'Content-Disposition' => 'attachment; filename="contactfoot-my-data.json"',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
