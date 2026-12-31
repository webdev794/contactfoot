<?php

/*
| Messages: attachments (App\Services\MessageFiles; decisions.md 2026-12-31 "Messages: attachments").
| One file per message: a photo (JPEG, PNG or WebP, type read from the bytes) re-saved by the server as a new JPEG
| without hidden data (the profile photo's checks: App\Services\ProfilePhoto::reencode), with a small preview shown
| first; or a PDF kept as sent, never opened or previewed by the server, served only as a download. Files live on the
| PRIVATE disk (storage/app/private/attachments/{conversation}/...), never in public/.
| PHP's upload_max_filesize / post_max_size win when they are lower than the limits below.
*/
return [
    // Upload limits in megabytes (the texts say 10 MB and 5 MB).
    'photo_max_mb' => (int) env('MESSAGE_PHOTO_MAX_MB', 10),
    'pdf_max_mb' => (int) env('MESSAGE_PDF_MAX_MB', 5),

    // The stored photo: longest side in pixels (never enlarged), JPEG quality from config('photos.quality').
    'max_side' => 1600,

    // The preview shown in the conversation first: longest side in pixels and JPEG quality.
    'preview_side' => 360,
    'preview_quality' => 72,

    // How long a browser may keep a file it was allowed to open (private cache only).
    'cache_seconds' => 300,
];
