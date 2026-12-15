<?php

namespace App\Http\Controllers;

use App\Models\Media;
use App\Models\User;
use App\Services\Codes;
use App\Services\OfferBoard;
use App\Services\Video\VideoStorage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * My space › Video studio (myspace_visualstudio.png). Players and coaches upload their match videos,
 * watch them, rename them, choose who sees them and delete them. Storage goes through VideoStorage
 * (config/video.php): private server disk now, Cloudflare Stream later.
 *
 * The media routes (update, destroy) also serve the media list on My passport (videos and photos).
 * Visibility rules: a minor's media is never public; with no date of birth the media is not public
 * either (Media::isPublic needs a known adult age), so "public" is refused for both.
 * Tagging, clips and the AI edit are not built: the page says "coming soon".
 * Validation errors are translation keys (video_studio.errors.*; scripts/i18n/specs/42-video-studio.json).
 */
class VideoStudioController extends Controller
{
    public const VIDEO_CATEGORIES = ['highlights', 'full_match', 'training', 'skills'];

    public function __construct(private VideoStorage $videos) {}

    public function show(Request $request): Response
    {
        /** @var User|null $user */
        $user = $request->user();
        $mode = match (true) {
            ! $user => 'guest',
            $user->isPlayer(), $user->isCoach() => 'owner',
            default => 'other',
        };
        $limits = $this->videos->limits();
        $mb = fn (?int $bytes) => $bytes === null ? null : (int) floor($bytes / 1048576);

        return Inertia::render('video-studio/index', [
            'stats' => OfferBoard::heroStats(),
            'mode' => $mode,
            'role' => $user?->role,
            'videos' => $mode === 'owner' ? $this->ownVideos($user) : [],
            'publicBlock' => $mode === 'owner' ? $this->publicBlock($user) : null,
            'upload' => [
                'available' => $this->videos->driver()->available(),
                'maxBytes' => $limits['effective'],
                'maxMb' => $mb($limits['effective']),
                'driverMb' => $mb($limits['driver']),
                // PHP (php.ini / .user.ini) allows less than the site's own limit: shown on the page.
                'phpLower' => $limits['php'] !== null && $limits['php'] < $limits['driver'],
                'accept' => implode(',', array_keys($this->videos->mimes())),
                'maxVideos' => (int) config('video.max_per_user'),
            ],
            'options' => [
                'categories' => self::VIDEO_CATEGORIES,
                'visibilities' => Codes::list('media_visibility'),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $this->owner($request);
        Gate::authorize('create', Media::class);
        $driver = $this->videos->driver();
        if (! $driver->available()) {
            throw ValidationException::withMessages(['video' => 'video_studio.errors.unavailable']);
        }
        if (Media::where('user_id', $user->id)->where('kind', 'video')->count() >= (int) config('video.max_per_user')) {
            throw ValidationException::withMessages(['video' => 'video_studio.errors.too_many']);
        }

        $mimes = $this->videos->mimes();
        $data = $request->validate([
            // "uploaded" fails when PHP itself refused the file (bigger than upload_max_filesize).
            'video' => ['required', 'file', 'mimetypes:'.implode(',', array_keys($mimes)), 'max:'.intdiv($this->videos->limits()['effective'], 1024)],
            'title' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'string', Rule::in(self::VIDEO_CATEGORIES)],
            'visibility' => ['required', 'string', Codes::rule('media_visibility')],
            'seconds' => ['nullable', 'integer', 'between:0,36000'],
        ], $this->messages());
        $this->checkPublic($user, $data['visibility']);

        $file = $request->file('video');
        $extension = $mimes[$file->getMimeType()] ?? null; // real type from the content, not the name
        if ($extension === null) {
            throw ValidationException::withMessages(['video' => 'video_studio.errors.format']);
        }

        $media = new Media([
            'kind' => 'video',
            'title' => filled($data['title'] ?? null) ? trim($data['title']) : null,
            'category' => $data['category'] ?? null,
            'visibility' => $data['visibility'],
            'duration_seconds' => $data['seconds'] ?? null,
        ]);
        $media->forceFill($driver->store($file, $extension, $user));
        $media->user_id = $user->id;
        try {
            $media->save();
        } catch (\Throwable $e) {
            $driver->delete($media); // no orphan file when the row cannot be saved

            throw $e;
        }

        return back();
    }

    /** Title, category and visibility of one's own video or photo (studio and My passport). */
    public function update(Request $request, Media $media): RedirectResponse
    {
        $user = $this->owner($request);
        Gate::authorize('update', $media);
        $rules = [
            'visibility' => ['sometimes', 'required', 'string', Codes::rule('media_visibility')],
            'title' => ['sometimes', 'nullable', 'string', 'max:100'],
        ];
        if ($media->kind === 'video') {
            $rules['category'] = ['sometimes', 'nullable', 'string', Rule::in(self::VIDEO_CATEGORIES)];
        }
        $data = $request->validate($rules, $this->messages());
        if (isset($data['visibility'])) {
            $this->checkPublic($user, $data['visibility']);
        }
        if (array_key_exists('title', $data)) {
            $data['title'] = filled($data['title']) ? trim($data['title']) : null;
        }
        $media->fill($data)->save();

        return back();
    }

    public function destroy(Request $request, Media $media): RedirectResponse
    {
        $this->owner($request);
        Gate::authorize('delete', $media);
        $media->delete(); // Media::deleted removes the file; applications keep media_id = null

        return back();
    }

    /** The video itself, through a short-lived link; MediaPolicy::view is checked on every request. */
    public function stream(Request $request, Media $media): HttpResponse
    {
        $viewer = $request->user();
        abort_unless($media->kind === 'video', 404);
        abort_unless($this->videos->validWatchToken($media, $viewer, $request->query('expires'), $request->query('token')), 403);
        abort_unless(Gate::forUser($viewer)->allows('view', $media), 403);
        $driver = $this->videos->driverFor($media);
        abort_unless($driver !== null, 404);

        return $driver->stream($media);
    }

    private function owner(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->isPlayer() || $user->isCoach(), 403);
        abort_if($user->isSuspended(), 403);

        return $user;
    }

    /** Why "public" cannot be chosen: minor (never), no date of birth (not until it is added), or null. */
    private function publicBlock(User $user): ?string
    {
        return match (true) {
            $user->age() === null => 'no_dob',
            $user->isMinor() => 'minor',
            default => null,
        };
    }

    private function checkPublic(User $user, string $visibility): void
    {
        if ($visibility === 'public' && ($block = $this->publicBlock($user))) {
            throw ValidationException::withMessages(['visibility' => 'video_studio.errors.public_'.$block]);
        }
    }

    private function ownVideos(User $user): array
    {
        return Media::where('user_id', $user->id)->where('kind', 'video')->latest()->latest('id')->get()
            ->map(fn (Media $m) => [
                'id' => $m->id,
                'title' => $m->title,
                'category' => $m->category,
                'visibility' => $m->visibility,
                'public' => $m->isPublic(),
                'seconds' => $m->duration_seconds,
                'date' => $m->created_at?->toDateString(),
                'url' => $this->videos->watchUrl($m, $user),
            ])->all();
    }

    private function messages(): array
    {
        return [
            'video.required' => 'video_studio.errors.no_file',
            'video.file' => 'video_studio.errors.no_file',
            'video.uploaded' => 'video_studio.errors.too_big',
            'video.mimetypes' => 'video_studio.errors.format',
            'video.max' => 'video_studio.errors.too_big',
            'required' => 'video_studio.errors.required',
            'string' => 'video_studio.errors.invalid',
            'max' => 'video_studio.errors.too_long',
            'in' => 'video_studio.errors.invalid_choice',
            'integer' => 'video_studio.errors.invalid',
            'between' => 'video_studio.errors.invalid',
        ];
    }
}
