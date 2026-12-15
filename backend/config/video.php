<?php

/*
| Video storage (App\Services\Video\VideoStorage).
| - "local": files on the PRIVATE disk (storage/app/private/videos/...), never in public/. They are
|   watched through /video-studio/media/{id}/stream with a short-lived signed link, and every request
|   re-checks MediaPolicy::view (so a visibility change applies at once).
| - "cloudflare": Cloudflare Stream (direct upload from the phone). Not built yet: the client's account
|   is not available (task in notes/work_done.md). While selected, uploads are refused with a message.
*/
return [
    'driver' => env('VIDEO_DRIVER', 'local'),

    // Accepted real MIME types (read from the file's content, not its name) => stored extension.
    'mimes' => [
        'video/mp4' => 'mp4',
        'video/quicktime' => 'mov',
        'video/webm' => 'webm',
    ],

    // Videos per account (keeps disk use on shared hosting in check).
    'max_per_user' => (int) env('VIDEO_MAX_PER_USER', 20),

    // Lifetime of a watch link, in minutes.
    'link_minutes' => (int) env('VIDEO_LINK_MINUTES', 60),

    'local' => [
        'disk' => env('VIDEO_LOCAL_DISK', 'local'),
        'folder' => 'videos',
        // Upload limit of the local driver. The page also shows PHP's upload_max_filesize /
        // post_max_size when they are lower (the host's php.ini or .user.ini must be raised then).
        'max_mb' => (int) env('VIDEO_MAX_MB', 100),
    ],

    'cloudflare' => [
        'account_id' => env('CLOUDFLARE_ACCOUNT_ID'),
        'api_token' => env('CLOUDFLARE_STREAM_TOKEN'),
        'max_mb' => (int) env('CLOUDFLARE_VIDEO_MAX_MB', 500),
    ],
];
