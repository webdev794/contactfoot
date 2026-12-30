<?php

namespace App\Services\Video;

use App\Models\Media;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/** One place where videos are kept (see config/video.php). */
interface VideoDriver
{
    /** Driver name, as in config('video.driver'). */
    public function name(): string;

    /** False while the driver cannot take uploads (e.g. Cloudflare without an account). */
    public function available(): bool;

    /** Largest upload this driver accepts, in bytes (before PHP's own limits). */
    public function maxBytes(): int;

    /**
     * Keeps the file and returns the Media columns that point at it (video_uid or file_path).
     *
     * @return array{video_uid?: string|null, file_path?: string|null}
     */
    public function store(UploadedFile $file, string $extension, User $owner): array;

    /** True when this driver holds the media's file. */
    public function owns(Media $media): bool;

    /** The video itself (Range requests supported), after the caller checked access. */
    public function stream(Media $media): Response;

    public function delete(Media $media): void;

    /** Size of the file played, in bytes, when known (shown on the data saver's Play button). */
    public function sizeBytes(Media $media): ?int;

    /**
     * Data saver (decisions.md 2026-12-30): a link to the video's lowest quality, or null when the driver keeps one
     * quality only (the local driver). The page plays it instead of the normal link while the data saver is on.
     */
    public function lowQualityUrl(Media $media, ?User $viewer): ?string;
}
