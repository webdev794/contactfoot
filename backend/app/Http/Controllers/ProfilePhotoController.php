<?php

namespace App\Http\Controllers;

use App\Models\Media;
use App\Models\User;
use App\Services\ProfilePhoto;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * My passport › Profile photo (decisions.md 2026-12-29 "Profile photo"): players and coaches upload ONE photo (a new one
 * replaces the old); its visibility and removal go through the media routes (media.update, media.destroy) as videos.
 * The photo itself is served only through short-lived links bound to the viewer, with MediaPolicy::view checked on every
 * request (the public player card has its own route, /card/{token}/photo, for a photo public by the Media rules).
 */
class ProfilePhotoController extends Controller
{
    public function __construct(private ProfilePhoto $photos) {}

    public function store(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->isPlayer() || $user->isCoach(), 403);
        abort_if($user->isSuspended(), 403);
        Gate::authorize('create', Media::class);
        $request->validate([
            // "uploaded" fails when PHP itself refused the file (bigger than upload_max_filesize).
            'photo' => ['required', 'file', 'mimetypes:'.implode(',', (array) config('photos.mimes')), 'max:'.intdiv(ProfilePhoto::maxBytes(), 1024)],
        ], ProfilePhoto::messages());
        $this->photos->store($request->file('photo'), $user);

        return back();
    }

    /** The photo through a short-lived link; never cached by shared caches, never indexed. */
    public function show(Request $request, Media $media): Response
    {
        $viewer = $request->user();
        abort_unless($media->kind === 'photo' && $media->file_path, 404);
        abort_unless(ProfilePhoto::validToken($media, $viewer, $request->query('expires'), $request->query('token')), 403);
        abort_unless(Gate::forUser($viewer)->allows('view', $media), 403);
        abort_unless(Storage::disk('local')->exists($media->file_path), 404);
        // ?size=small: the small copy for lists (made now for older photos; the stored one when it can't be made).
        $size = $request->query('size');
        abort_unless($size === null || $size === ProfilePhoto::SMALL, 404);
        $path = $size === ProfilePhoto::SMALL ? ProfilePhoto::smallPathFor($media) : $media->file_path;
        $seconds = max(0, (int) $request->query('expires') - now()->getTimestamp());

        return Storage::disk('local')->response($path, null, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age='.min($seconds, 3600),
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }
}
