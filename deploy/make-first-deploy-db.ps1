# Builds a SEPARATE small tar with a ready database for the VERY FIRST upload to a demo/test server:
#   database/database.sqlite  - all tables migrated + the demo data (test logins, clubs, offers...),
# so the client sees a filled site straight away.
#
#   cd E:\Projects\contactfoot
#   .\deploy\make-first-deploy-db.ps1            -> releases\contactfoot-first-db-<date>.tar.gz
#
# Upload it into the site folder (e.g. ContactFoot) and extract it there ONCE, after the release tar.
# Never extract it again later: it would replace the live database and wipe everything people entered.
# Not for the client's real production site (demo accounts all use the password "password").
#
# Your local database (backend\database\database.sqlite) is not touched: a fresh file is built in a
# temp folder. The normal release tar (make-release.ps1) still never contains any *.sqlite file.

param(
    [string]$OutDir = ''
)

$ErrorActionPreference = 'Stop'
$root    = Split-Path $PSScriptRoot -Parent
$backend = Join-Path $root 'backend'
. (Join-Path $root 'dev-shell.ps1') | Out-Null
if (-not $OutDir) { $OutDir = Join-Path $root 'releases' }

if (Test-Path (Join-Path $backend 'bootstrap\cache\config.php')) {
    throw 'Laravel config is cached (bootstrap\cache\config.php): run "php artisan config:clear" first, or the temp database setting is ignored.'
}

$stamp   = Get-Date -Format 'yyyy-MM-dd_HHmm'
$tarFile = Join-Path $OutDir "contactfoot-first-db-$stamp.tar.gz"
$stage   = Join-Path $env:TEMP "contactfoot-first-db-$stamp"
$db      = Join-Path $stage 'database\database.sqlite'
New-Item -ItemType Directory -Force $OutDir, (Split-Path $db -Parent) | Out-Null
New-Item -ItemType File $db | Out-Null

# Real environment variables win over backend\.env, so artisan works on the temp file.
$saved = @{}
$vars = @{ DB_CONNECTION = 'sqlite'; DB_DATABASE = $db; APP_ENV = 'staging' }
foreach ($k in $vars.Keys) { $saved[$k] = [Environment]::GetEnvironmentVariable($k); [Environment]::SetEnvironmentVariable($k, $vars[$k]) }
Push-Location $backend
try {
    php artisan migrate --force --seed --no-interaction
    if ($LASTEXITCODE -ne 0) { throw 'migrate --seed failed' }
    # One self-contained file: fold the WAL journal in and switch the file to the classic journal
    # (Laravel turns WAL back on at the first connection on the server).
    $php = Join-Path $stage 'finish.php'
    Set-Content $php -Encoding ascii -Value @'
<?php
$p = new PDO('sqlite:' . getenv('DB_DATABASE'));
$p->exec('PRAGMA wal_checkpoint(TRUNCATE)');
$p->exec('PRAGMA journal_mode=DELETE');
$users = (int) $p->query('select count(*) from users')->fetchColumn();
echo "users in the new database: $users\n";
exit($users > 0 ? 0 : 1);
'@
    php $php
    $code = $LASTEXITCODE
    Remove-Item -LiteralPath $php
    if ($code -ne 0) { throw 'the new database has no users: seeding did not reach it' }
} finally {
    Pop-Location
    foreach ($k in $saved.Keys) { [Environment]::SetEnvironmentVariable($k, $saved[$k]) }
}

$extra = Get-ChildItem (Split-Path $db -Parent) -Force | Where-Object { $_.Name -ne 'database.sqlite' }
if ($extra) { throw "Unexpected files next to the database: $($extra.Name -join ', ')" }

tar -czf $tarFile -C $stage database/database.sqlite
Remove-Item $stage -Recurse -Force
$size = [math]::Round((Get-Item $tarFile).Length / 1KB)
Write-Host "`nFirst-deploy database ready: $tarFile ($size KB)" -ForegroundColor Green
Write-Host 'Extract it ONCE in the site folder (it creates database/database.sqlite). Never upload it again.'
