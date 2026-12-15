<?php

namespace App\Services\Video;

use App\Models\Media;
use App\Models\User;

/**
 * Entry point for videos: the configured driver for new uploads, the right driver for an existing
 * Media row (a row keeps working when the driver changes), upload limits and short-lived watch links.
 */
class VideoStorage
{
    /** @var array<string, VideoDriver> */
    private array $drivers;

    public function __construct()
    {
        $this->drivers = ['local' => new LocalVideoDriver, 'cloudflare' => new CloudflareVideoDriver];
    }

    /** Driver for new uploads (config video.driver). */
    public function driver(): VideoDriver
    {
        return $this->drivers[(string) config('video.driver', 'local')] ?? $this->drivers['local'];
    }

    /** Driver that holds this media's file, if any. */
    public function driverFor(Media $media): ?VideoDriver
    {
        foreach ($this->drivers as $driver) {
            if ($driver->owns($media)) {
                return $driver;
            }
        }

        return null;
    }

    /** Accepted MIME type => extension. */
    public function mimes(): array
    {
        return (array) config('video.mimes');
    }

    /**
     * Upload limits in bytes: the driver's own, PHP's (smallest of upload_max_filesize and post_max_size,
     * null = unlimited) and the one that applies.
     *
     * @return array{driver: int, php: int|null, effective: int}
     */
    public function limits(): array
    {
        $driver = $this->driver()->maxBytes();
        $php = self::phpUploadLimit();

        return ['driver' => $driver, 'php' => $php, 'effective' => $php === null ? $driver : min($driver, $php)];
    }

    /** Room left in post_max_size for the form's other fields. */
    private const POST_FIELDS_BYTES = 65536;

    public static function phpUploadLimit(): ?int
    {
        // post_max_size counts the whole request (file + other fields + multipart boundaries): keep
        // 64 KB for those, or a file just under the limit makes PHP refuse the request with a raw 413 (B37).
        $post = self::iniBytes((string) ini_get('post_max_size'));
        $limits = array_filter([
            self::iniBytes((string) ini_get('upload_max_filesize')),
            $post > 0 ? max(1, $post - self::POST_FIELDS_BYTES) : 0,
        ], fn (int $b) => $b > 0);

        return $limits ? min($limits) : null;
    }

    /** "40M" -> bytes (0 = no limit). */
    public static function iniBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || ! preg_match('/^(\d+(?:\.\d+)?)\s*([kmgt]?)/i', $value, $m)) {
            return 0;
        }
        $power = ['' => 0, 'k' => 1, 'm' => 2, 'g' => 3, 't' => 4][strtolower($m[2])];

        return (int) ((float) $m[1] * (1024 ** $power));
    }

    // ---- Short-lived watch links ------------------------------------------------------------------
    // Own HMAC token instead of Laravel's signed URLs: those compare the full URL, which differs
    // between APP_URL and the request on a subfolder install. The link is bound to the viewer
    // (0 = guest) and MediaPolicy::view is checked again on every request.

    public function watchToken(Media $media, ?User $viewer, int $expires): string
    {
        return hash_hmac('sha256', 'media-watch|'.$media->id.'|'.($viewer?->id ?? 0).'|'.$expires, (string) config('app.key'));
    }

    public function watchUrl(Media $media, ?User $viewer): ?string
    {
        if ($media->kind !== 'video' || ! $this->driverFor($media) instanceof LocalVideoDriver) {
            return null;
        }
        $expires = now()->addMinutes(max(1, (int) config('video.link_minutes', 60)))->getTimestamp();

        return route('media.stream', ['media' => $media->id, 'expires' => $expires, 'token' => $this->watchToken($media, $viewer, $expires)]);
    }

    public function validWatchToken(Media $media, ?User $viewer, mixed $expires, mixed $token): bool
    {
        if (! is_string($token) || ! is_numeric($expires) || (int) $expires < now()->getTimestamp()) {
            return false;
        }

        return hash_equals($this->watchToken($media, $viewer, (int) $expires), $token);
    }
}
