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

    // Refused above this many pixels before decoding (GD needs about 5 bytes a pixel: shared hosting memory).
    'max_pixels' => (int) env('PHOTO_MAX_PIXELS', 25_000_000),

    // The saved copy: longest side in pixels and JPEG quality.
    'max_side' => 1024,
    'quality' => 82,

    // Lifetime of a photo link, in minutes.
    'link_minutes' => (int) env('PHOTO_LINK_MINUTES', 60),
];
