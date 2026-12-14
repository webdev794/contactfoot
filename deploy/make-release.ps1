# Builds a tar.gz of the website (backend/) to upload and extract on the shared host.
#
#   cd E:\Projects\contactfoot
#   .\deploy\make-release.ps1                      # for the test server (site in the /ContactFoot folder)
#   .\deploy\make-release.ps1 -AssetUrl ''         # for a site at the domain root
#
# -AssetUrl: the folder the site lives in on the host. The JS/CSS are built to load from
#   <AssetUrl>/build/... (it must match ASSET_URL in the server's .env). Default '/ContactFoot'.
#   Your local public/build and local dev are not touched: the build goes straight into the release.
#
# The tar contains CODE ONLY. It never contains:
#   .env                      -> the live server keeps its own
#   database/*.sqlite         -> the live database with real users' data
#   storage/ files            -> uploads, logs, sessions on the live server
#   node_modules, tests       -> not needed live
# It does contain: built JS/CSS (public/build), vendor/ without dev packages (so the host needs
# neither Node nor Composer) and the .htaccess that makes the site work inside a subfolder.
#
# ===================== FIRST DEPLOY to https://testcaresortwork.co.in/ContactFoot/ =====================
#  1. On your PC:  .\deploy\make-release.ps1             -> releases\contactfoot-<date>.tar.gz
#                  .\deploy\make-first-deploy-db.ps1     -> releases\contactfoot-first-db-<date>.tar.gz
#  2. In the hosting file manager, open the (empty) ContactFoot folder, upload the release tar and
#     "Extract" it there. You now see app, bootstrap, public, vendor, artisan, .htaccess... directly
#     inside ContactFoot (not inside a sub-folder of it). Delete the uploaded tar.
#  3. Upload the first-db tar into the same ContactFoot folder and extract it: it adds
#     database/database.sqlite with the demo data. Delete that tar. (Only this once: later uploads
#     must never replace the database.)
#  4. Make the .env: copy deploy\env.testserver.example, fill APP_KEY and DEPLOY_TOKEN as its top
#     comment explains, name it ".env" and upload it into ContactFoot (next to "artisan").
#  5. Folder rights (file manager "Permissions"): storage/ and bootstrap/cache/ and database/
#     (folder and database.sqlite) must be writable by the website: 755 for folders, 644 for files
#     is usual on LiteSpeed/cPanel; use 775/664 only if the site says it cannot write.
#  6. Open https://testcaresortwork.co.in/ContactFoot/_deploy, paste the DEPLOY_TOKEN, press
#     "Run update steps". Every step should say OK.  (With SSH instead:  cd ContactFoot;
#     php artisan migrate --force; php artisan storage:link; php artisan optimize:clear)
#  7. Open https://testcaresortwork.co.in/ContactFoot/ and sign in (test@example.com / password).
#     Check https://testcaresortwork.co.in/ContactFoot/.env gives an error page (403/404), not the file.
#
# ===================== UPDATE (every later release) =====================
#  1. .\deploy\make-release.ps1   (NOT the first-db script)
#  2. Upload the tar into ContactFoot and extract it over the existing files (overwrite). Your .env,
#     database and uploads stay as they are. Delete the tar.
#  3. Open .../ContactFoot/_deploy, paste the token, press the button (or over SSH:
#     php artisan migrate --force; php artisan optimize:clear).

param(
    [string]$AssetUrl = '/ContactFoot'
)

$ErrorActionPreference = 'Stop'
$root    = Split-Path $PSScriptRoot -Parent
$backend = Join-Path $root 'backend'
. (Join-Path $root 'dev-shell.ps1') | Out-Null

$AssetUrl = $AssetUrl.Trim().TrimEnd('/')
if ($AssetUrl -ne '' -and -not $AssetUrl.StartsWith('/') -and $AssetUrl -notmatch '^https?://') {
    throw "-AssetUrl must start with / (e.g. '/ContactFoot') or be a full https:// address; got '$AssetUrl'"
}

$stamp   = Get-Date -Format 'yyyy-MM-dd_HHmm'
$outDir  = Join-Path $root 'releases'
$tarFile = Join-Path $outDir "contactfoot-$stamp.tar.gz"
$stage   = Join-Path $env:TEMP "contactfoot-release-$stamp"
New-Item -ItemType Directory -Force $outDir, $stage | Out-Null

# 1. Copy every file git would keep (committed or not), which already leaves out
#    .env, *.sqlite, vendor, node_modules, public/build, public/hot and storage contents.
Push-Location $backend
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
# Shared code lists live outside backend/; config/codes.php reads them from database/codes on the server.
Copy-Item (Join-Path $root 'packages\shared\src\codes') (Join-Path $stage 'database\codes') -Recurse

# 2. Build the React pages straight into the release's public/build, with chunk URLs under
#    <AssetUrl>/build/ (laravel-vite-plugin reads ASSET_URL). The local public/build is left alone.
$oldAssetUrl = $env:ASSET_URL
$env:ASSET_URL = $AssetUrl
Push-Location $backend
try {
    npx vite build --outDir (Join-Path $stage 'public\build') --emptyOutDir
    if ($LASTEXITCODE -ne 0) { throw 'vite build failed' }
} finally {
    Pop-Location
    if ($null -eq $oldAssetUrl) { Remove-Item Env:ASSET_URL -ErrorAction SilentlyContinue } else { $env:ASSET_URL = $oldAssetUrl }
}
if (-not (Test-Path (Join-Path $stage 'public\build\manifest.json'))) { throw 'Build produced no manifest.json' }

# 3. Production PHP packages only
Push-Location $stage
composer install --no-dev --optimize-autoloader --no-interaction --quiet
if ($LASTEXITCODE -ne 0) { Pop-Location; throw 'composer install failed' }
Pop-Location

# 4. Safety checks: refuse to ship anything that would overwrite live data or secrets
$bad = Get-ChildItem $stage -Recurse -File -Force | Where-Object { $_.Name -eq '.env' -or $_.Name -like '*.sqlite*' -or $_.Name -eq 'hot' }
if ($bad) { throw "Refusing to package: $($bad.FullName -join ', ')" }
if (-not (Test-Path (Join-Path $stage '.htaccess'))) { throw 'The root .htaccess (subfolder support) is missing' }

# 5. Pack
tar -czf $tarFile -C $stage .
Remove-Item $stage -Recurse -Force
$size = [math]::Round((Get-Item $tarFile).Length / 1MB, 1)
Write-Host "`nRelease ready: $tarFile ($size MB), assets under '$AssetUrl/build'" -ForegroundColor Green
Write-Host 'On the server, after extracting in the project folder, open <site>/_deploy and run the steps, or over SSH:'
Write-Host '  php artisan migrate --force'
Write-Host '  php artisan optimize:clear'
