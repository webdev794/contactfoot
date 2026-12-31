<?php

namespace App\Http\Controllers;

use App\Exceptions\TrialActionRefused;
use App\Models\Club;
use App\Models\Media;
use App\Models\Report;
use App\Models\User;
use App\Models\VirtualTrial;
use App\Models\VirtualTrialSubmission;
use App\Models\VirtualTrialVideo;
use App\Services\Codes;
use App\Services\OfferBoard;
use App\Services\Video\VideoStorage;
use App\Services\Video\VideoUpload;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * My space › Virtual trials (myspace_virtualtrials.png).
 *
 * Players: see the open trials of verified clubs, answer each drill with one of their own videos
 * (picked from Video studio or uploaded here, which adds it to Video studio) and send the trial to the
 * club; then they follow its status. Same rules as applying (User::trialBlockReason).
 * Clubs and academies: post a trial (verified club, free, deadline: VirtualTrial rules), close it and
 * review the trials players sent (watch the videos, shortlist or decline).
 * Guests see the open trials and a sign-in prompt; other roles see them with a message.
 * AI scoring is not built: the page says "coming soon" and shows no score.
 * Follow-ups (decisions.md 2026-12-31): a parent or guardian whose link counts sees, read only, the trials their child sent
 * (club, trial, status, the club's decision; no videos); anyone signed in reports a club's trial ("asks for money" hides it
 * pending review), decided on Administration › Reports (AdminReports, filter "Virtual trials").
 * Errors are translation keys (virtual_trials.errors.*; scripts/i18n/specs/43-virtual-trials.json, 87-virtual-trials-reports.json).
 */
class VirtualTrialsController extends Controller
{
    public const MAX_TITLE = 120;

    public const REPORTS_PER_HOUR = 10;

    public function __construct(private VideoStorage $videos) {}

    public function show(Request $request): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        $mode = match (true) {
            ! $user => 'guest',
            $user->isPlayer() => 'player',
            $user->isClub() => 'club',
            default => 'other',
        };

        $trials = $mode === 'club' ? $this->clubTrials($user) : $this->visibleTrials($user);
        $selectedId = (int) $request->query('trial');
        $selected = $trials->firstWhere('id', $selectedId) ?? $trials->first();

        $submissions = $mode === 'player'
            ? VirtualTrialSubmission::with('videos.media')->where('user_id', $user->id)->whereIn('virtual_trial_id', $trials->pluck('id'))->get()->keyBy('virtual_trial_id')
            : collect();
        $limits = $this->videos->limits();
        // A parent or guardian sees the trials their children sent, read only (links that count now).
        $wards = $user ? $user->countingWards()->with('playerProfile')->orderBy('users.id')->get() : collect();

        return Inertia::render('virtual-trials/index', [
            'stats' => OfferBoard::heroStats(),
            'mode' => $mode,
            'role' => $user?->role,
            'trials' => $trials->map(fn (VirtualTrial $t) => $this->trialData($t, $user, $mode, $submissions->get($t->id)))->values(),
            'selectedId' => $selected?->id,
            'review' => $mode === 'club' && $selected ? $this->reviewData($selected, $user) : null,
            'wardTrials' => $wards->map(fn (User $ward) => [
                'ward' => ['id' => $ward->id, 'name' => $ward->playerProfile?->name ?: $ward->name],
                'trials' => $this->wardTrials($ward),
            ])->filter(fn (array $w) => $w['trials'] !== [])->values(),
            'myVideos' => $mode === 'player' ? $this->myVideos($user) : [],
            'upload' => $mode === 'player' ? [
                'available' => $this->videos->driver()->available(),
                'maxBytes' => $limits['effective'],
                'maxMb' => (int) floor($limits['effective'] / 1048576),
                'accept' => implode(',', array_keys($this->videos->mimes())),
                'full' => Media::where('user_id', $user->id)->where('kind', 'video')->count() >= (int) config('video.max_per_user'),
            ] : null,
            'clubs' => $mode === 'club' ? $user->clubs()->orderBy('name')->get()
                ->map(fn (Club $c) => ['id' => $c->id, 'name' => $c->name, 'country' => $c->country, 'verified' => $c->isVerified()])->values() : [],
            'options' => [
                'drills' => Codes::list('drills'),
                'positions' => Codes::positionsFor('player'),
                'minDrills' => VirtualTrial::MIN_DRILLS,
                'maxDrills' => VirtualTrial::MAX_DRILLS,
                'today' => today()->toDateString(),
                'maxDeadline' => today()->addYear()->toDateString(),
                'reportTypes' => Codes::list('report_types'),
            ],
        ]);
    }

    // ---- Players ---------------------------------------------------------

    /** Puts a video on a drill: one of the player's own videos (media_id) or a new upload (video file). */
    public function attach(Request $request, VirtualTrial $trial, string $drill, VideoUpload $upload): RedirectResponse
    {
        $user = $this->player($request);

        return $this->refusable(function () use ($request, $user, $trial, $drill, $upload) {
            if (! in_array($drill, (array) $trial->drills, true)) {
                throw new TrialActionRefused('not_a_drill');
            }
            if ($reason = $user->trialBlockReason($trial)) {
                throw new TrialActionRefused($reason);
            }
            $existing = VirtualTrialSubmission::where('virtual_trial_id', $trial->id)->where('user_id', $user->id)->first();
            if ($existing && $existing->status !== 'draft') {
                throw new TrialActionRefused('already_sent');
            }

            if ($request->hasFile('video')) {
                Gate::authorize('create', Media::class);
                $media = $upload->store($request, $user); // also listed in Video studio
            } else {
                $data = $request->validate(['media_id' => ['required', 'integer']], ['required' => 'virtual_trials.errors.choose_video', 'integer' => 'virtual_trials.errors.choose_video']);
                $media = Media::where('user_id', $user->id)->where('kind', 'video')->find($data['media_id']);
                if (! $media) {
                    throw new TrialActionRefused('media_not_owned');
                }
            }
            VirtualTrialSubmission::draftFor($user, $trial)->attach($drill, $media);
        });
    }

    public function detach(Request $request, VirtualTrial $trial, string $drill): RedirectResponse
    {
        $user = $this->player($request);

        return $this->refusable(function () use ($user, $trial, $drill) {
            VirtualTrialSubmission::where('virtual_trial_id', $trial->id)->where('user_id', $user->id)->first()?->detach($drill);
        });
    }

    public function send(Request $request, VirtualTrial $trial): RedirectResponse
    {
        $user = $this->player($request);

        return $this->refusable(function () use ($user, $trial) {
            $submission = VirtualTrialSubmission::where('virtual_trial_id', $trial->id)->where('user_id', $user->id)->first();
            if (! $submission) {
                throw new TrialActionRefused('videos_missing');
            }
            $submission->send();
        });
    }

    // ---- Clubs -----------------------------------------------------------

    public function store(Request $request): RedirectResponse
    {
        $user = $this->clubUser($request);
        $data = $request->validate([
            'club_id' => ['required', 'integer', Rule::in($user->clubs()->pluck('clubs.id')->all())],
            'title' => ['required', 'string', 'max:'.self::MAX_TITLE],
            'position' => ['nullable', 'string', Rule::in(Codes::positionsFor('player'))],
            'country' => ['required', 'string', Codes::rule('countries')],
            'age_min' => ['nullable', 'integer', 'between:14,45'],
            'age_max' => ['nullable', 'integer', 'between:14,45', 'gte:age_min'],
            'deadline' => ['required', 'date_format:Y-m-d', 'after_or_equal:today', 'before_or_equal:'.today()->addYear()->toDateString()],
            'drills' => ['required', 'array', 'min:'.VirtualTrial::MIN_DRILLS, 'max:'.VirtualTrial::MAX_DRILLS],
            'drills.*' => ['required', 'string', 'distinct', Codes::rule('drills')],
            'free_trial_declared' => ['accepted'],
        ], [
            'required' => 'virtual_trials.errors.required',
            'drills.required' => 'virtual_trials.errors.drills_count',
            'drills.min' => 'virtual_trials.errors.drills_count',
            'drills.max' => 'virtual_trials.errors.drills_count',
            'distinct' => 'virtual_trials.errors.drills_count',
            'title.max' => 'virtual_trials.errors.too_long',
            'age_max.gte' => 'virtual_trials.errors.age_range',
            'between' => 'virtual_trials.errors.age_range',
            'after_or_equal' => 'virtual_trials.errors.deadline',
            'before_or_equal' => 'virtual_trials.errors.deadline',
            'date_format' => 'virtual_trials.errors.deadline',
            'accepted' => 'virtual_trials.errors.free_trial',
            'string' => 'virtual_trials.errors.invalid',
            'integer' => 'virtual_trials.errors.invalid',
            'array' => 'virtual_trials.errors.invalid',
            'in' => 'virtual_trials.errors.invalid',
        ]);
        if (! Club::find($data['club_id'])?->isVerified()) {
            throw ValidationException::withMessages(['club_id' => 'virtual_trials.errors.club_not_verified']);
        }

        $trial = new VirtualTrial([...$data, 'title' => trim($data['title']), 'drills' => array_values($data['drills']), 'free_trial_declared' => true]);
        $trial->created_by = $user->id;

        return $this->refusable(fn () => $trial->save(), 'virtual_trials', ['trial' => fn () => $trial->id]);
    }

    public function close(Request $request, VirtualTrial $trial): RedirectResponse
    {
        $this->clubUser($request);
        Gate::authorize('manage', $trial);

        return $this->refusable(fn () => $trial->close());
    }

    public function review(Request $request, VirtualTrialSubmission $submission): RedirectResponse
    {
        $this->clubUser($request);
        Gate::authorize('review', $submission);
        $data = $request->validate(
            ['status' => ['required', 'string', Rule::in(VirtualTrialSubmission::CLUB_STATUSES)]],
            ['required' => 'virtual_trials.errors.invalid', 'string' => 'virtual_trials.errors.invalid', 'in' => 'virtual_trials.errors.invalid'],
        );
        $submission->review($data['status']);

        return back();
    }

    // ---- Reports ---------------------------------------------------------

    /**
     * Anyone signed in reports a club's trial on the list; a player who sent it, or the parent or guardian of a child who
     * sent it, also while the club has closed it. Same rules as Trial days: one open report per member, trial and reason
     * (no second auto-action); "asks for money" hides it pending review (Report::created).
     */
    public function report(Request $request, VirtualTrial $trial): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate([
            'type' => ['required', Codes::rule('report_types')],
            'anonymous' => ['boolean'],
            'description' => ['nullable', 'string', 'max:1000'],
        ], ['type.*' => 'messages.errors.report_type', 'description.*' => 'messages.errors.report_details']);

        $sent = in_array($trial->status, ['published', 'closed'], true)
            && VirtualTrialSubmission::where('virtual_trial_id', $trial->id)->where('status', '!=', 'draft')
                ->whereIn('user_id', [$user->id, ...$user->countingWards()->pluck('users.id')->all()])->exists();
        if (! $trial->isOpen() && ! $sent) {
            return back()->withErrors(['report' => 'not_available']);
        }

        $reportKey = ['reporter_id' => $user->id, 'reportable_type' => $trial->getMorphClass(), 'reportable_id' => $trial->id, 'type' => $data['type']];
        if (Report::unhandled()->where($reportKey)->exists()) {
            return back();
        }

        $key = 'virtual-trial-report:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, self::REPORTS_PER_HOUR)) {
            return back()->withErrors(['report' => 'rate_limited']);
        }
        RateLimiter::hit($key, 3600);

        Report::openOnce($reportKey, [
            'is_anonymous' => (bool) ($data['anonymous'] ?? false),
            'description' => $data['description'] ?? null,
        ]);

        return back();
    }

    // ---- Data ------------------------------------------------------------

    /** Open trials of verified clubs, plus (players) closed trials they already sent. @return Collection<int, VirtualTrial> */
    private function visibleTrials(?User $user): Collection
    {
        $query = VirtualTrial::query()->with('club')->where(function ($q) use ($user) {
            $q->whereIn('id', VirtualTrial::publiclyVisible()->select('id'));
            if ($user?->isPlayer()) {
                $q->orWhereIn('id', VirtualTrialSubmission::where('user_id', $user->id)->where('status', '!=', 'draft')->select('virtual_trial_id'));
            }
        });

        return $query->orderBy('deadline')->orderBy('id')->limit(60)->get();
    }

    /** @return Collection<int, VirtualTrial> */
    private function clubTrials(User $user): Collection
    {
        return VirtualTrial::with('club')
            ->withCount([
                'submissions as sent_count' => fn ($q) => $q->where('status', '!=', 'draft'),
                'submissions as new_count' => fn ($q) => $q->where('status', 'sent'),
            ])
            ->whereIn('club_id', OfferBoard::memberClubIds($user))
            ->orderByRaw("case when status = 'published' then 0 else 1 end")->orderByDesc('id')->get();
    }

    private function trialData(VirtualTrial $t, ?User $user, string $mode, ?VirtualTrialSubmission $submission): array
    {
        $data = [
            'id' => $t->id,
            'club' => $t->club?->name,
            'title' => $t->title,
            'position' => $t->position,
            'country' => $t->country,
            'age_min' => $t->age_min,
            'age_max' => $t->age_max,
            'deadline' => $t->deadline?->toDateString(),
            'drills' => array_values((array) $t->drills),
            'status' => $t->status,
            'open' => $t->isOpen(),
        ];
        if ($mode === 'player') {
            $data['block'] = $submission && $submission->status !== 'draft' ? null : $user->trialBlockReason($t);
            $data['submission'] = $submission ? [
                'id' => $submission->id,
                'status' => $submission->status,
                'sent_at' => $submission->sent_at?->toDateString(),
                'videos' => $submission->videos->mapWithKeys(fn (VirtualTrialVideo $v) => [$v->drill => $v->media ? [
                    'id' => $v->media->id,
                    'title' => $v->media->title,
                    ...$this->videos->playback($v->media, $user),
                ] : null])->all(),
            ] : null;
        }
        if ($mode === 'club') {
            $data['sent_count'] = (int) $t->sent_count;
            $data['new_count'] = (int) $t->new_count;
            $data['club_verified'] = (bool) $t->club?->isVerified();
            // B117: hidden after an "asks for money" report: no messages to the players through it.
            $data['messaging_blocked'] = $t->isHeldForMoneyReport();
        }

        return $data;
    }

    /**
     * The trials a child sent (never drafts), for their parent or guardian, read only: the trial, its status and the
     * club's decision, and which drills have a video. No video links, no other player. @return list<array<string, mixed>>
     */
    private function wardTrials(User $ward): array
    {
        return VirtualTrialSubmission::with(['trial.club', 'videos'])->where('user_id', $ward->id)->where('status', '!=', 'draft')
            ->orderByDesc('sent_at')->orderByDesc('id')->limit(60)->get()
            ->filter(fn (VirtualTrialSubmission $s) => $s->trial !== null)
            ->map(function (VirtualTrialSubmission $s) {
                $t = $s->trial;
                $byDrill = $s->videos->keyBy('drill');

                return [
                    'id' => $t->id,
                    'club' => $t->club?->name,
                    'title' => $t->title,
                    'position' => $t->position,
                    'country' => $t->country,
                    'age_min' => $t->age_min,
                    'age_max' => $t->age_max,
                    'deadline' => $t->deadline?->toDateString(),
                    'drills' => array_values((array) $t->drills),
                    'status' => $t->status,
                    'open' => $t->isOpen(),
                    'submission' => [
                        'status' => $s->status,
                        'sent_at' => $s->sent_at?->toDateString(),
                        'videos' => collect((array) $t->drills)->mapWithKeys(fn (string $d) => [$d => $byDrill->get($d)?->media_id !== null])->all(),
                    ],
                ];
            })->values()->all();
    }

    /** Trials sent to the club (drafts are never shown). Videos only through MediaPolicy. */
    private function reviewData(VirtualTrial $trial, User $user): array
    {
        $canReview = Gate::forUser($user)->allows('manage', $trial) && (bool) $trial->club?->isVerified();
        if (! $canReview) {
            return ['allowed' => false, 'submissions' => []];
        }
        $rows = $trial->submissions()->with(['user.playerProfile', 'videos.media.user'])->where('status', '!=', 'draft')
            ->orderByDesc('sent_at')->orderByDesc('id')->get()
            ->map(function (VirtualTrialSubmission $s) use ($trial, $user) {
                $profile = $s->user?->playerProfile;
                $byDrill = $s->videos->keyBy('drill');

                return [
                    'id' => $s->id,
                    'status' => $s->status,
                    'sent_at' => $s->sent_at?->toDateString(),
                    'player' => [
                        'name' => $profile?->name ?: $s->user?->name,
                        'age' => $s->user?->age(),
                        'position' => $profile?->position,
                        'country' => $profile?->residence_country ?? $profile?->origin_country,
                    ],
                    'videos' => collect((array) $trial->drills)->map(function (string $drill) use ($byDrill, $user) {
                        $media = $byDrill->get($drill)?->media;
                        $visible = $media && Gate::forUser($user)->allows('view', $media);

                        return [
                            'drill' => $drill,
                            'title' => $visible ? $media->title : null,
                            // url, low_url (data saver) and size: all null when the club may not see it
                            ...$this->videos->playback($visible ? $media : null, $user),
                            'missing' => $media === null,
                        ];
                    })->values()->all(),
                ];
            })->values()->all();

        return ['allowed' => true, 'submissions' => $rows];
    }

    private function myVideos(User $user): array
    {
        return Media::where('user_id', $user->id)->where('kind', 'video')->latest()->latest('id')->get()
            ->map(fn (Media $m) => ['id' => $m->id, 'title' => $m->title, 'seconds' => $m->duration_seconds, 'date' => $m->created_at?->toDateString()])
            ->all();
    }

    // ---- Helpers ---------------------------------------------------------

    private function player(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->isPlayer(), 403);
        abort_if($user->isSuspended(), 403);

        return $user;
    }

    private function clubUser(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->isClub(), 403);
        abort_if($user->isSuspended(), 403);

        return $user;
    }

    /**
     * Runs an action and turns a refused rule into a form error under "trial". With $route, success
     * redirects there (params may be closures run after the action), otherwise back.
     */
    private function refusable(callable $action, ?string $route = null, array $params = []): RedirectResponse
    {
        try {
            $action();
        } catch (TrialActionRefused $e) {
            return back()->withErrors(['trial' => 'virtual_trials.errors.'.$e->reason]);
        }

        return $route ? redirect()->route($route, array_map(fn ($p) => is_callable($p) ? $p() : $p, $params)) : back();
    }
}
