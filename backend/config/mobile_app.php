<?php

/*
 * The phone app's new-version notice (phone app part 6, decisions.md 2026-12-28). Until the app is on the Play Store
 * the APK is shared as a file: set the newest version and the address to download it, and the app's Home shows
 * "A new version of the app is available" to phones with an older version (GET /api/v1/home, `app`).
 * Empty (or not a version number / not an http(s) address) = no notice.
 */
return [
    // e.g. 1.1.0 (the "version" of mobile/app.json in the new APK)
    'latest_version' => env('APP_LATEST_VERSION', ''),
    // e.g. https://testcaresortwork.co.in/ContactFoot/downloads/contactfoot-1.1.0.apk
    'download_url' => env('APP_DOWNLOAD_URL', ''),
];
