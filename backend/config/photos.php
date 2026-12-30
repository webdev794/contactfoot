<?php

/*
| Profile photos (My passport, App\Services\ProfilePhoto; decisions.md 2026-12-29 "Profile photo").
| One photo per player or coach, a Media row of kind "photo" (category "portrait"). The uploaded file is never kept:
| it is decoded, turned upright, resized and saved again as a new JPEG (no EXIF, GPS or camera data) on the PRIVATE
| disk (storage/app/private/photos/...), never in public/. It is shown through short-lived links bound to the viewer
| (/media/{id}/photo?expires&token) that re-check MediaPolicy::view on every request; the public player card serves
| only a photo that is public by the Media rules (adults, sharing on).
*/
return [
    // Accepted real MIME types (read from the file's content, not its name).
    'mimes' => ['image/jpeg', 'image/png', 'image/webp'],

    // Upload limit (the prototype's "photo 15 MB max"); PHP's upload_max_filesize / post_max_size win when lower.
    'max_mb' => (int) env('PHOTO_MAX_MB', 15),

    // Refused above this many pixels before decoding (GD needs about 4.3 bytes a pixel: shared hosting memory).
    'max_pixels' => (int) env('PHOTO_MAX_PIXELS', 25_000_000),

    // The saved copy: longest side in pixels and JPEG quality.
    'max_side' => 1024,
    'quality' => 82,

    // Small copy for lists (Coaches cards, applicants...; decisions.md 2026-12-30 "Small profile photo copies"): made
    // from the stored JPEG, shorter side small_side px (never enlarged), served with ?size=small on the same link.
    'small_side' => 160,
    'small_quality' => 80,

    // Lifetime of a photo link, in minutes.
    'link_minutes' => (int) env('PHOTO_LINK_MINUTES', 60),

    // Shared hosting safety (B279–B282, decisions.md "Profile photo"). A JPEG with more scans than this is refused before
    // decoding as "unreadable" (a progressive photo from a phone, libjpeg or mozjpeg has about 10; each scan costs a full
    // pass over the picture, so thousands of tiny ones keep a CPU busy for minutes).
    'max_scans' => 64,

    // Most memory one photo may take while it is decoded (PHP's part + what libjpeg / libwebp take outside memory_limit).
    // PHP's memory_limit is raised only as far as the photo needs, never above this; a photo that would need more is
    // refused with a clear message instead of a fatal error. A 24-megapixel phone photo needs about 140 MB.
    'max_memory_mb' => (int) env('PHOTO_MAX_MEMORY_MB', 320),

    // Photos decoded at the same time on the whole site (others wait up to wait_seconds, then "try again in a moment");
    // each account sends one photo at a time. Locks expire after lock_seconds if a worker is killed.
    'parallel' => (int) env('PHOTO_PARALLEL', 2),
    'wait_seconds' => 8,
    'lock_seconds' => 90,
];
