<?php

namespace App\Services\Video;

use App\Models\Media;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Videos on the private local disk (storage/app/private/videos/{user}/{uuid}.{ext}); never under
 * public/. Media.file_path holds the path on the disk; video_uid stays empty.
 */
class LocalVideoDriver implements VideoDriver
{
    private const TYPES = ['mp4' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm'];

    public function name(): string
    {
        return 'local';
    }

    public function available(): bool
    {
        return true;
    }

    public function maxBytes(): int
    {
        return max(1, (int) config('video.local.max_mb', 100)) * 1024 * 1024;
    }

    public function store(UploadedFile $file, string $extension, User $owner): array
    {
        $folder = trim((string) config('video.local.folder', 'videos'), '/').'/'.$owner->id;
        $path = $file->storeAs($folder, Str::uuid().'.'.$extension, ['disk' => $this->disk()]);
        if ($path === false) {
            throw new \RuntimeException('Video could not be saved.');
        }

        return ['file_path' => $path, 'video_uid' => null];
    }

    public function owns(Media $media): bool
    {
        return $media->kind === 'video' && $media->video_uid === null && filled($media->file_path);
    }

    public function stream(Media $media): BinaryFileResponse
    {
        $disk = Storage::disk($this->disk());
        abort_unless($media->file_path && $disk->exists($media->file_path), 404);
        $ext = strtolower(pathinfo($media->file_path, PATHINFO_EXTENSION));

        // BinaryFileResponse answers Range requests (seeking, Safari/iPhone playback).
        $response = new BinaryFileResponse($disk->path($media->file_path), 200, [
            'Content-Type' => self::TYPES[$ext] ?? 'application/octet-stream',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ], false);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, 'video.'.$ext);

        return $response;
    }

    public function delete(Media $media): void
    {
        if ($media->file_path) {
            Storage::disk($this->disk())->delete($media->file_path);
        }
    }

    public function sizeBytes(Media $media): ?int
    {
        $disk = Storage::disk($this->disk());
        if (! $media->file_path || ! $disk->exists($media->file_path)) {
            return null;
        }

        return (int) $disk->size($media->file_path);
    }

    /** One file per video on our server: the data saver's saving is "load on tap" only. */
    public function lowQualityUrl(Media $media, ?User $viewer): ?string
    {
        return null;
    }

    private function disk(): string
    {
        return (string) config('video.local.disk', 'local');
    }
}
