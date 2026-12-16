<?php

namespace App\Services\Video;

use App\Http\Controllers\VideoStudioController;
use App\Models\Media;
use App\Models\User;
use App\Services\Codes;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Stores an uploaded video for its owner: driver available, max videos per account, real MIME type,
 * size limit, public refused for minors and unknown ages. Used by Video studio and Virtual trials
 * (a drill video is an ordinary Video studio video). Errors are video_studio.errors.* keys.
 */
class VideoUpload
{
    public function __construct(private VideoStorage $videos) {}

    /** @throws ValidationException */
    public function store(Request $request, User $user): Media
    {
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
            'category' => ['nullable', 'string', Rule::in(VideoStudioController::VIDEO_CATEGORIES)],
            'visibility' => ['required', 'string', Codes::rule('media_visibility')],
            'seconds' => ['nullable', 'integer', 'between:0,36000'],
        ], self::messages());
        self::checkPublic($user, $data['visibility']);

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

        return $media;
    }

    /** Why "public" cannot be chosen: minor (never), no date of birth (not until it is added), or null. */
    public static function publicBlock(User $user): ?string
    {
        return match (true) {
            $user->age() === null => 'no_dob',
            $user->isMinor() => 'minor',
            default => null,
        };
    }

    /** @throws ValidationException */
    public static function checkPublic(User $user, string $visibility): void
    {
        if ($visibility === 'public' && ($block = self::publicBlock($user))) {
            throw ValidationException::withMessages(['visibility' => 'video_studio.errors.public_'.$block]);
        }
    }

    /** @return array<string, string> */
    public static function messages(): array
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
