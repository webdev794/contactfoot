<?php

namespace App\Services\Video;

use App\Models\Media;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cloudflare Stream (Media.video_uid = Stream video id). STUB: the client's account is not available
 * yet (pending task in notes/work_done.md). To build: direct creator upload URLs (tus, resumable, up to
 * 500 MB from the phone), signed playback tokens, delete through the API, then set VIDEO_DRIVER=cloudflare.
 * Until then available() is false and the site refuses uploads with a message.
 */
class CloudflareVideoDriver implements VideoDriver
{
    public function name(): string
    {
        return 'cloudflare';
    }

    public function available(): bool
    {
        return false;
    }

    public function maxBytes(): int
    {
        return max(1, (int) config('video.cloudflare.max_mb', 500)) * 1024 * 1024;
    }

    public function store(UploadedFile $file, string $extension, User $owner): array
    {
        throw new \LogicException('Cloudflare Stream is not set up yet.');
    }

    public function owns(Media $media): bool
    {
        return $media->kind === 'video' && filled($media->video_uid);
    }

    public function stream(Media $media): Response
    {
        abort(404); // playback comes from Cloudflare's player with a signed token once built
    }

    public function delete(Media $media): void
    {
        // TODO with the account: DELETE accounts/{account_id}/stream/{video_uid}
    }

    public function sizeBytes(Media $media): ?int
    {
        return null; // TODO with the account: the lowest rendition's size, if Cloudflare gives it (else null: no size shown)
    }

    /**
     * Data saver (decisions.md 2026-12-30; spec: "plays back in a low-bitrate version by default when data saver is on").
     * TODO with the account: a signed playback link limited to the lowest rendition (e.g. the HLS manifest with the
     * smallest height only, or a downloadable low-quality MP4). VideoStorage::playback() sends it as `low_url`, and the
     * pages' shared player (resources/js/components/media/saver-video.tsx) plays it while the data saver is on.
     */
    public function lowQualityUrl(Media $media, ?User $viewer): ?string
    {
        return null;
    }
}
