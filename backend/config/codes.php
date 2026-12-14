<?php

/*
| Fixed code lists (countries, positions, offer types, statuses...).
| Single source: packages/shared/src/codes/*.json, also used by the TypeScript apps.
| The release build (deploy/make-release.ps1) copies those files into backend/database/codes,
| because the live site only receives the backend folder.
| Use App\Services\Codes to read and validate them.
*/

$dir = null;
foreach ([env('CODES_PATH'), base_path('../packages/shared/src/codes'), database_path('codes')] as $candidate) {
    if ($candidate && is_file($candidate.'/roles.json')) {
        $dir = $candidate;
        break;
    }
}

if ($dir === null) {
    throw new RuntimeException('Code lists not found: expected packages/shared/src/codes or database/codes.');
}

$codes = [];
foreach (glob($dir.'/*.json') as $file) {
    $codes[basename($file, '.json')] = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
}

return $codes;
