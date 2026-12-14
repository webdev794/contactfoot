# Builds a tar.gz of the website (backend/) to upload and extract on the shared host.
#
#   cd E:\Projects\contactfoot
#   .\deploy\make-release.ps1
#
# The tar contains CODE ONLY. It never contains:
#   .env                      -> the live server keeps its own
#   database/*.sqlite         -> the live database with real users' data
#   storage/ files            -> uploads, logs, sessions on the live server
#   node_modules, tests       -> not needed live
# It does contain: built JS/CSS (public/build) and vendor/ without dev packages,
# so the host needs neither Node nor Composer.

$ErrorActionPreference = 'Stop'
$root    = Split-Path $PSScriptRoot -Parent
$backend = Join-Path $root 'backend'
. (Join-Path $root 'dev-shell.ps1') | Out-Null

$stamp   = Get-Date -Format 'yyyy-MM-dd_HHmm'
$outDir  = Join-Path $root 'releases'
$tarFile = Join-Path $outDir "contactfoot-$stamp.tar.gz"
$stage   = Join-Path $env:TEMP "contactfoot-release-$stamp"
New-Item -ItemType Directory -Force $outDir, $stage | Out-Null

# 1. Build the React pages into public/build
Push-Location $backend
npm run build
if ($LASTEXITCODE -ne 0) { Pop-Location; throw 'npm run build failed' }

# 2. Copy every file git would keep (committed or not), which already leaves out
#    .env, *.sqlite, vendor, node_modules and storage contents.
$files = git ls-files --cached --others --exclude-standard
Pop-Location
foreach ($f in $files) {
    if ($f -like 'tests/*') { continue }
    $src = Join-Path $backend $f
    if (-not (Test-Path $src -PathType Leaf)) { continue }   # deleted but not yet committed
    $dst = Join-Path $stage $f
    New-Item -ItemType Directory -Force (Split-Path $dst -Parent) | Out-Null
    Copy-Item $src $dst
}
Copy-Item (Join-Path $backend 'public\build') (Join-Path $stage 'public\build') -Recurse
# Shared code lists live outside backend/; config/codes.php reads them from database/codes on the server.
Copy-Item (Join-Path $root 'packages\shared\src\codes') (Join-Path $stage 'database\codes') -Recurse

# 3. Production PHP packages only
Push-Location $stage
composer install --no-dev --optimize-autoloader --no-interaction --quiet
if ($LASTEXITCODE -ne 0) { Pop-Location; throw 'composer install failed' }
Pop-Location

# 4. Safety check: refuse to ship anything that would overwrite live data or secrets
$bad = Get-ChildItem $stage -Recurse -File | Where-Object { $_.Name -eq '.env' -or $_.Name -like '*.sqlite*' }
if ($bad) { throw "Refusing to package: $($bad.FullName -join ', ')" }

# 5. Pack
tar -czf $tarFile -C $stage .
Remove-Item $stage -Recurse -Force
$size = [math]::Round((Get-Item $tarFile).Length / 1MB, 1)
Write-Host "`nRelease ready: $tarFile ($size MB)" -ForegroundColor Green
Write-Host 'On the server, after extracting in the project folder, run:'
Write-Host '  php artisan migrate --force'
Write-Host '  php artisan optimize:clear'

