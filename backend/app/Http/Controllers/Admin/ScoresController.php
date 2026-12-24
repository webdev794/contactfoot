<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FootballMatch;
use App\Services\AdminConsole;
use App\Services\Codes;
use App\Services\TypedText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Administration › Scores (/admin/scores; admin accounts only: routes/web.php): the matches of Football › News and scores
 * entered by the Contactfoot team until a scores data provider is chosen (part 2b, decisions.md 2026-12-24). The matches,
 * latest kick-off first (filter by status); enter, edit and remove only through FootballMatch::enter / edit / remove
 * (audit_log; team and competition names cleaned there with TypedText). Checked: two different teams, a kick-off time
 * within a year of today (when it is entered or changed), a status from match_statuses, both scores (0 to 99) only for a
 * live or finished match, the minute (0 to 130) only while live. Each change sends the version of the match the page
 * showed (admin.errors.changed when another admin changed it meanwhile). Errors are translation keys (admin.scores.errors.*).
 */
class ScoresController extends Controller
{
    /** Matches listed at most (latest kick-off first; the page says when there are more). */
    public const MAX_LIST = 100;

    /** A kick-off entered or changed must be within this many days of today (a typing mistake in the year is refused). */
    public const KICKOFF_RANGE_DAYS = 366;

    public const MAX_NAME = 120;

    public function show(Request $request): Response
    {
        $status = $request->query('status');
        $status = is_string($status) && in_array($status, Codes::list('match_statuses'), true) ? $status : null;
        $query = FootballMatch::query()->when($status, fn ($q) => $q->where('status', $status));

        return Inertia::render('admin/scores', [
            ...AdminConsole::frame(),
            'matches' => (clone $query)->orderByDesc('kickoff_at')->orderByDesc('id')->limit(self::MAX_LIST)->get()
                ->map(fn (FootballMatch $m) => self::item($m))->values()->all(),
            'total' => $query->count(),
            'filters' => ['status' => $status],
            'options' => [
                'statuses' => Codes::list('match_statuses'),
                'maxMinute' => FootballMatch::MAX_MINUTE,
                'maxName' => self::MAX_NAME,
                'maxList' => self::MAX_LIST,
                'rangeDays' => self::KICKOFF_RANGE_DAYS,
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->input($request, null);
        self::mapErrors(fn () => FootballMatch::enter($request->user(), $data));

        return back();
    }

    public function update(Request $request, FootballMatch $match): RedirectResponse
    {
        DB::transaction(function () use ($request, $match) {
            $current = self::current($match, (string) $request->input('version'));
            $data = $this->input($request, $current);
            self::mapErrors(fn () => $current->edit($request->user(), $data));
        });

        return back();
    }

    /** Removes a match entered by mistake (the audit row keeps the teams and the date). */
    public function remove(Request $request, FootballMatch $match): RedirectResponse
    {
        DB::transaction(function () use ($request, $match) {
            self::current($match, (string) $request->input('version'))->remove($request->user());
        });

        return back();
    }

    /** The match read again, locked, if the page showed it as it is now (else admin.errors.changed). */
    private static function current(FootballMatch $match, string $shownVersion): FootballMatch
    {
        $current = FootballMatch::lockForUpdate()->find($match->id);
        if ($current === null || self::version($current) !== $shownVersion) {
            throw ValidationException::withMessages(['match' => 'admin.errors.changed']);
        }

        return $current;
    }

    private static function version(FootballMatch $m): string
    {
        return substr(sha1((string) json_encode([
            $m->only(['competition', 'home_team', 'away_team', 'home_score', 'away_score', 'status', 'minute']),
            $m->kickoff_at?->getTimestamp(),
        ])), 0, 16);
    }

    /**
     * The form's fields (the model cleans and checks them). The kick-off comes as an ISO time with its offset (the
     * admin's browser converts the local time); entered or changed, it must be within KICKOFF_RANGE_DAYS of today.
     *
     * @return array<string, mixed>
     */
    private function input(Request $request, ?FootballMatch $current): array
    {
        $data = $request->validate([
            'competition' => ['nullable', 'string', 'max:500'],
            'home_team' => ['nullable', 'string', 'max:500'],
            'away_team' => ['nullable', 'string', 'max:500'],
            'status' => ['nullable', 'string'],
            'home_score' => ['nullable', 'integer'],
            'away_score' => ['nullable', 'integer'],
            'minute' => ['nullable', 'integer'],
            'kickoff_at' => ['nullable', 'string', 'max:40'],
        ], [
            'competition.*' => 'admin.scores.errors.competition',
            'home_team.*' => 'admin.scores.errors.teams',
            'away_team.*' => 'admin.scores.errors.teams',
            'status.*' => 'admin.scores.errors.status',
            'home_score.*' => 'admin.scores.errors.score',
            'away_score.*' => 'admin.scores.errors.score',
            'minute.*' => 'admin.scores.errors.minute',
            'kickoff_at.*' => 'admin.scores.errors.kickoff',
        ]);
        $data = [...array_fill_keys(['competition', 'home_team', 'away_team', 'status', 'home_score', 'away_score', 'minute', 'kickoff_at'], null), ...$data];

        try {
            $kickoff = filled($data['kickoff_at']) ? Carbon::parse($data['kickoff_at']) : null;
        } catch (Throwable) {
            $kickoff = null;
        }
        if ($kickoff === null) {
            throw ValidationException::withMessages(['kickoff_at' => 'admin.scores.errors.kickoff']);
        }
        $changed = $current === null || $current->kickoff_at === null || $current->kickoff_at->getTimestamp() !== $kickoff->getTimestamp();
        if ($changed && abs(now()->diffInDays($kickoff, false)) > self::KICKOFF_RANGE_DAYS) {
            throw ValidationException::withMessages(['kickoff_at' => 'admin.scores.errors.kickoff']);
        }
        $data['kickoff_at'] = $kickoff->toIso8601String();
        $data['status'] = $data['status'] ?? 'upcoming';

        return $data;
    }

    /** Runs a model action; its validation errors become the form's translation keys, field by field. */
    private static function mapErrors(callable $action): void
    {
        try {
            $action();
        } catch (ValidationException $e) {
            $keys = [
                'competition' => 'admin.scores.errors.competition',
                'home_team' => 'admin.scores.errors.teams',
                'away_team' => 'admin.scores.errors.teams',
                'status' => 'admin.scores.errors.status',
                'home_score' => 'admin.scores.errors.score',
                'away_score' => 'admin.scores.errors.score',
                'minute' => 'admin.scores.errors.minute',
                'kickoff_at' => 'admin.scores.errors.kickoff',
            ];
            $messages = [];
            foreach (array_keys($e->errors()) as $field) {
                $messages[$field] = $keys[$field] ?? 'admin.errors.invalid';
            }
            throw ValidationException::withMessages($messages);
        }
    }

    /** @return array<string, mixed> */
    private static function item(FootballMatch $m): array
    {
        return [
            'id' => $m->id,
            'version' => self::version($m),
            'competition' => TypedText::clean($m->competition) ?: null,
            'home_team' => TypedText::clean($m->home_team),
            'away_team' => TypedText::clean($m->away_team),
            'status' => $m->status,
            'minute' => $m->minute,
            'home_score' => $m->home_score,
            'away_score' => $m->away_score,
            'kickoff_at' => $m->kickoff_at?->toIso8601String(),
            'is_example' => $m->is_example,
            'source' => $m->source,
        ];
    }
}
