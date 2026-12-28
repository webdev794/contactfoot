<?php

// Builds backend/lang/{l}/{validation,auth,passwords,pagination}.php and backend/lang/{l}.json from the MIT-licensed
// Laravel-Lang/lang 20.x files downloaded in ./src (php.json = flattened PHP keys, json.json = JSON strings), with the
// framework's English files as the list of keys, plus our own attribute names (attributes.php in this folder).
// Usage (from the repo root, PHP 8.4):
//   1. Download the sources into scripts/server-lang/src (not committed), for l in fr es pt de ru zh_CN ar:
//      https://raw.githubusercontent.com/Laravel-Lang/lang/20.x/locales/<l>/php.json  -> src/<l>.php.json
//      https://raw.githubusercontent.com/Laravel-Lang/lang/20.x/locales/<l>/json.json -> src/<l>.json.json
//   2. php scripts/server-lang/build.php backend
// Our wording goes in overrides.php, our field names in attributes.php (then run it again).
$backend = rtrim($argv[1] ?? '', '/\\');
if (! is_dir("$backend/lang") || ! is_file("$backend/artisan")) {
    fwrite(STDERR, "backend dir?\n");
    exit(1);
}
$src = __DIR__.'/src';
$fw = "$backend/vendor/laravel/framework/src/Illuminate/Translation/lang/en";
$attributes = require __DIR__.'/attributes.php';
$overrides = require __DIR__.'/overrides.php';
$files = ['validation', 'auth', 'passwords', 'pagination'];
$langs = ['en' => null, 'fr' => 'fr', 'es' => 'es', 'pt' => 'pt', 'de' => 'de', 'ru' => 'ru', 'zh' => 'zh_CN', 'ar' => 'ar'];
$jsonKeys = [
    'All rights reserved.', 'Forbidden', 'Go to page :page', 'Hello!',
    'If you did not create an account, no further action is required.',
    'If you did not request a password reset, no further action is required.',
    "If you're having trouble clicking the \":actionText\" button, copy and paste the URL below\ninto your web browser:",
    'Not Found', 'Page Expired', 'Pagination Navigation', 'Payment Required',
    'Please click the button below to verify your email address.', 'Regards,', 'Reset Password',
    'Reset Password Notification', 'Server Error', 'Service Unavailable', 'Showing',
    'This password reset link will expire in :count minutes.', 'Too Many Requests', 'Unauthorized',
    'Verify Email Address', 'Whoops!',
    'You are receiving this email because we received a password reset request for your account.',
    'of', 'results', 'to', 'Content Too Large', 'Previous', 'Next',
];

function flatten(array $a, string $prefix = ''): array
{
    $out = [];
    foreach ($a as $k => $v) {
        $key = $prefix === '' ? (string) $k : "$prefix.$k";
        if (is_array($v)) {
            $out += flatten($v, $key);
        } else {
            $out[$key] = $v;
        }
    }

    return $out;
}

function export(array $a, int $depth = 1): string
{
    $pad = str_repeat('    ', $depth);
    $lines = [];
    foreach ($a as $k => $v) {
        $key = var_export((string) $k, true);
        $lines[] = $pad.$key.' => '.(is_array($v) ? ($v === [] ? '[]' : export($v, $depth + 1)) : var_export($v, true)).',';
    }

    return "[\n".implode("\n", $lines)."\n".str_repeat('    ', $depth - 1).']';
}

foreach ($langs as $lang => $code) {
    $php = $code ? json_decode(file_get_contents("$src/$code.php.json"), true, flags: JSON_THROW_ON_ERROR) : [];
    $json = $code ? json_decode(file_get_contents("$src/$code.json.json"), true, flags: JSON_THROW_ON_ERROR) : [];
    @mkdir("$backend/lang/$lang");
    $missing = [];
    foreach ($files as $file) {
        $en = require "$fw/$file.php";
        $out = $en;
        if ($code) {
            foreach (flatten($en) as $key => $text) {
                if (in_array($key, ['custom.attribute-name.rule-name'], true)) {
                    continue;
                }
                $t = $php[$key] ?? null;
                if ($t === null || $t === '') {
                    $missing[] = "$file.$key";

                    continue;
                }
                data_set_dot($out, $key, $t);
            }
        }
        foreach ($overrides[$lang][$file] ?? [] as $key => $t) {
            data_set_dot($out, $key, $t);
        }
        if ($file === 'validation') {
            $out['custom'] = [];
            $out['attributes'] = $attributes[$lang];
        }
        $head = "<?php\n\n// Laravel's own server messages in this language (decisions.md 2026-12-28, \"Server messages in the 8 languages\").\n"
            .($code ? "// Source: Laravel-Lang/lang 20.x (MIT, see lang/LICENSE-laravel-lang.md), checked and adapted to Contactfoot's wording.\n"
                : "// The framework's English texts, kept here so every language has the same keys.\n")
            .($file === 'validation' ? "// 'attributes': our forms' field names (the :attribute of a message).\n" : '');
        file_put_contents("$backend/lang/$lang/$file.php", $head."\nreturn ".export($out).";\n");
    }
    if ($code) {
        $o = [];
        foreach ($jsonKeys as $k) {
            $t = $overrides[$lang]['json'][$k] ?? $json[$k] ?? null;
            if ($t === null) {
                $missing[] = "json: $k";

                continue;
            }
            $o[$k] = $t;
        }
        file_put_contents("$backend/lang/$lang.json", json_encode($o, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
    }
    echo "$lang: missing ".count($missing).($missing ? ' ('.implode(', ', $missing).')' : '')."\n";
}

function data_set_dot(array &$a, string $key, $value): void
{
    $parts = explode('.', $key);
    $ref = &$a;
    foreach ($parts as $p) {
        if (! is_array($ref)) {
            return;
        }
        $ref = &$ref[$p];
    }
    $ref = $value;
}
