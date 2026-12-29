<?php

namespace App\Services;

use App\Models\Media;
use App\Models\User;
use App\Services\Video\VideoStorage;
use App\Services\Video\VideoUpload;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Profile photo of a player or coach (My passport; decisions.md 2026-12-29 "Profile photo"): ONE Media row of kind
 * "photo", category "portrait". The upload is decoded with GD, turned upright (EXIF orientation), resized and saved again
 * as a new JPEG, so no EXIF / GPS / camera data and never the original file is kept or served. Files live on the private
 * disk; links are short-lived, bound to the viewer and checked against MediaPolicy::view on every request (as videos).
 * A new photo replaces the old one (its row and file are deleted) and keeps its visibility when still allowed.
 * Errors are passport.photo.errors.* keys (scripts/i18n/specs/69l-profile-photo.json).
 */
class ProfilePhoto
{
    /** Smallest side accepted, in pixels (link previews need 200 × 200; the texts say so). */
    public const MIN_SIDE = 200;

    public const FOLDER = 'photos';

    /** The member's profile photo (the latest, there is at most one). */
    public static function of(User|int $user): ?Media
    {
        return Media::where('user_id', $user instanceof User ? $user->id : $user)->where('kind', 'photo')
            ->whereNotNull('file_path')->latest()->latest('id')->first();
    }

    /** Upload limit in bytes: the site's own and PHP's, whichever is lower. */
    public static function maxBytes(): int
    {
        $own = max(1, (int) config('photos.max_mb', 15)) * 1048576;
        $php = VideoStorage::phpUploadLimit();

        return $php === null ? $own : min($own, $php);
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'photo.required' => 'passport.photo.errors.required',
            'photo.file' => 'passport.photo.errors.required',
            'photo.uploaded' => 'passport.photo.errors.too_big',
            'photo.mimetypes' => 'passport.photo.errors.format',
            'photo.max' => 'passport.photo.errors.too_big',
        ];
    }

    /**
     * Stores a new profile photo for the member, replacing the old one.
     *
     * @throws ValidationException
     */
    public function store(UploadedFile $file, User $user): Media
    {
        $jpeg = $this->reencode($file);
        $old = Media::where('user_id', $user->id)->where('kind', 'photo')->get();
        $visibility = $old->sortByDesc('id')->first()?->visibility ?? 'verified_clubs';
        if ($visibility === 'public' && VideoUpload::publicBlock($user) !== null) {
            $visibility = 'verified_clubs';
        }

        $path = self::FOLDER.'/'.$user->id.'/'.Str::random(40).'.jpg';
        Storage::disk('local')->put($path, $jpeg);
        $media = new Media(['kind' => 'photo', 'category' => 'portrait', 'visibility' => $visibility]);
        $media->file_path = $path;
        $media->user_id = $user->id;
        try {
            $media->save();
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path); // no orphan file when the row cannot be saved

            throw $e;
        }
        // One photo: the old rows go one by one through the model (Media::deleted removes their files).
        $old->each->delete();

        return $media;
    }

    /**
     * A new JPEG made from the upload's pixels only.
     *
     * @throws ValidationException
     */
    public function reencode(UploadedFile $file): string
    {
        $fail = fn (string $key) => ValidationException::withMessages(['photo' => "passport.photo.errors.$key"]);
        $path = $file->getRealPath();
        $mime = $path ? (new \finfo(FILEINFO_MIME_TYPE))->file($path) : false; // real type from the content, not the name
        if (! $path || ! in_array($mime, (array) config('photos.mimes'), true)) {
            throw $fail('format');
        }
        $info = @getimagesize($path);
        $types = ['image/jpeg' => IMAGETYPE_JPEG, 'image/png' => IMAGETYPE_PNG, 'image/webp' => IMAGETYPE_WEBP];
        if ($info === false || ($info[2] ?? null) !== $types[$mime]) {
            throw $fail('unreadable');
        }
        [$width, $height] = $info;
        if ($width < self::MIN_SIDE || $height < self::MIN_SIDE) {
            throw $fail('too_small');
        }
        if ($width * $height > (int) config('photos.max_pixels', 25_000_000)) {
            throw $fail('too_many_pixels');
        }

        self::raiseMemoryLimit($width * $height);
        $image = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($path),
            'image/png' => @imagecreatefrompng($path),
            'image/webp' => @imagecreatefromwebp($path), // animated WebP: false
        };
        if (! $image instanceof \GdImage) {
            throw $fail('unreadable');
        }
        $image = $this->upright($image, $mime === 'image/jpeg' ? $path : null);

        // Resize (never enlarge) and flatten transparency onto white (JPEG has none).
        $w = imagesx($image);
        $h = imagesy($image);
        $scale = min(1, (int) config('photos.max_side', 1024) / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $out = imagecreatetruecolor($nw, $nh);
        imagefill($out, 0, 0, (int) imagecolorallocate($out, 255, 255, 255));
        imagecopyresampled($out, $image, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($image);

        ob_start();
        imagejpeg($out, null, (int) config('photos.quality', 82));
        $jpeg = (string) ob_get_clean();
        imagedestroy($out);
        if ($jpeg === '') {
            throw $fail('unreadable');
        }

        return $jpeg;
    }

    /** Turns a phone photo upright from its EXIF orientation (the saved copy has no EXIF to say it). */
    private function upright(\GdImage $image, ?string $jpegPath): \GdImage
    {
        if ($jpegPath === null || ! function_exists('exif_read_data')) {
            return $image;
        }
        $exif = @exif_read_data($jpegPath);
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
            $orientation = [2 => 1, 4 => 3, 5 => 6, 7 => 8][$orientation];
        }
        $angle = [3 => 180, 6 => 270, 8 => 90][$orientation] ?? 0; // imagerotate turns anticlockwise

        if ($angle === 0) {
            return $image;
        }
        $rotated = imagerotate($image, $angle, 0);
        if ($rotated instanceof \GdImage) {
            imagedestroy($image);

            return $rotated;
        }

        return $image;
    }

    /** GD keeps about 5 bytes a pixel (plus the resized copy): give the request room on small shared-hosting limits. */
    private static function raiseMemoryLimit(int $pixels): void
    {
        $limit = VideoStorage::iniBytes((string) ini_get('memory_limit'));
        $needed = $pixels * 6 + 64 * 1048576;
        if ($limit > 0 && $limit < $needed) {
            @ini_set('memory_limit', (string) (int) ceil($needed / 1048576).'M');
        }
    }

    // ---- Short-lived links ----------------------------------------------------------------------------------------
    // As video watch links (VideoStorage): own HMAC token, bound to the viewer (0 = guest), MediaPolicy::view re-checked.

    public static function token(Media $media, ?User $viewer, int $expires): string
    {
        return hash_hmac('sha256', 'media-photo|'.$media->id.'|'.($viewer?->id ?? 0).'|'.$expires, (string) config('app.key'));
    }

    /** A link to the photo for this viewer, or null when they may not see it (or there is no file). */
    public static function url(?Media $media, ?User $viewer): ?string
    {
        if ($media === null || $media->kind !== 'photo' || ! $media->file_path || ! Gate::forUser($viewer)->allows('view', $media)) {
            return null;
        }
        // Rounded to the minute: the same link for a minute, so the browser's cache can serve repeated page loads.
        $expires = now()->addMinutes(max(1, (int) config('photos.link_minutes', 60)))->startOfMinute()->getTimestamp();

        return route('media.photo', ['media' => $media->id, 'expires' => $expires, 'token' => self::token($media, $viewer, $expires)]);
    }

    /** Link to a member's profile photo for this viewer (for pages that show the member's profile). */
    public static function urlFor(User|int $owner, ?User $viewer): ?string
    {
        return self::url(self::of($owner), $viewer);
    }

    public static function validToken(Media $media, ?User $viewer, mixed $expires, mixed $token): bool
    {
        if (! is_string($token) || ! is_numeric($expires) || (int) $expires < now()->getTimestamp()) {
            return false;
        }

        return hash_equals(self::token($media, $viewer, (int) $expires), $token);
    }
}
