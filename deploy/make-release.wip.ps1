# Builds a tar.gz of the website (backend/) to upload and extract on the shared host,
# e.g. the test server https://testcaresortwork.co.in/ContactFoot/ (extract inside the ContactFoot folder).
#
# USAGE (from the contactfoot folder, PowerShell):
#
#   .\deploy\make-release.ps1 -Full      FULL tar: the whole site (code, built JS/CSS, no-dev vendor/).
#                                        Use it the first time, or whenever you are unsure what the server has.
#   .\deploy\make-release.ps1            UPDATE tar: only what changed since the last release made here
#                                        (recorded in releases/last-release.json). If no release is recorded
#                                        yet, it says so and makes a FULL tar instead.
#
#   Options:
#     -AssetUrl '/ContactFoot'   URL path the site lives under (default). Use -AssetUrl '' for a site at the
#                                domain root. Built JS/CSS then load from <AssetUrl>/build/...
#     -Since <commit>            UPDATE tar against this commit instead of the last recorded release
#                                (e.g. when a tar was built but never uploaded: use the commit the server has;
#                                see releases/history.json).
#
# BEFORE: commit your work. The script refuses to run while backend/ or packages/shared/ has uncommitted
# or untracked (not git-ignored) files, because the tar must match one exact commit.
#
# OUTPUT (releases/ is git-ignored, local only):
#   releases/contactfoot-<stamp>-full.tar.gz  or  -update.tar.gz
#   releases/contactfoot-<stamp>-DELETE.txt   files to delete on the server (deleted/renamed in git), if any
#   releases/last-release.json                commit, time, mode, tar, ASSET_URL of this release
#   releases/history.json                     every release made
#
# An UPDATE tar contains: changed/added backend files, the whole public/build (always rebuilt),
# routes/pages.json, database/codes/*.json, and vendor/ + bootstrap/cache/packages.php/services.php
# only when composer.json or composer.lock changed.
#
# The tar NEVER contains: .env* (the server keeps its own), *.sqlite (live data), storage/ files
# (uploads, logs, sessions), LOGINS.private.md, tests/, node_modules. The host needs neither Node nor Composer.
#
# ON THE SERVER: upload the tar, extract it inside the ContactFoot folder (overwrite), delete the files in
# the DELETE list if any, then run:  php artisan migrate --force  and  php artisan optimize:clear

[CmdletBinding()]
param(
    [switch]$Full,
    [string]$AssetUrl = '/ContactFoot',
    [string]$Since
)

$ErrorActionPreference = 'Stop'
[Console]::OutputEncoding = [System.Text.Encoding]::UTF8
$root    = Split-Path $PSScriptRoot -Parent
$backend = Join-Path $root 'backend'
. (Join-Path $root 'dev-shell.ps1') | Out-Null

function Invoke-Git {
    $out = & git -C $root -c core.quotepath=off @args
    if ($LASTEXITCODE -ne 0) { throw "git $($args -join ' ') failed" }
    $out
}

# Is this backend-relative path allowed in a release? (same rules for full and update)
function Test-Shipped([string]$rel) {
    $name = Split-Path $rel -Leaf
    if ($rel -like 'tests/*' -or $rel -like 'node_modules/*' -or $rel -like 'vendor/*') { return $false }
    if ($rel -like 'public/build/*' -or $rel -eq 'public/hot' -or $rel -like 'public/storage/*') { return $false }
    if ($name -like '.env*' -or $name -like '*.sqlite*' -or $name -eq 'LOGINS.private.md') { return $false }
    if (($rel -like 'storage/*' -or $rel -like 'bootstrap/cache/*') -and $name -ne '.gitignore') { return $false }
    return $true
}

# Repo path (backend/..., packages/shared/src/codes/...) -> path on the server, or $null if not shipped
function Get-ServerPath([string]$repoPath) {
    if ($repoPath -like 'backend/*') {
        $rel = $repoPath.Substring(8)
        if (Test-Shipped $rel) { return $rel }
        return $null
    }
    if ($repoPath -like 'packages/shared/src/codes/*') { return 'database/codes/' + $repoPath.Substring(26) }
    return $null
}

# Production (non-dev) package names in a composer.lock text
function Get-LockPackages([string]$json) {
    if (-not $json) { return @() }
    $lock = $json | ConvertFrom-Json
    @($lock.packages | ForEach-Object { $_.name })
}

function Copy-Rel([string]$fromDir, [string]$toDir, [string]$rel) {
    $src = Join-Path $fromDir $rel
    $dst = Join-Path $toDir $rel
    New-Item -ItemType Directory -Force (Split-Path $dst -Parent) | Out-Null
    Copy-Item $src $dst -Recurse -Force
}

# ---------------------------------------------------------------- 0. checks
$outDir   = Join-Path $root 'releases'
$lastFile = Join-Path $outDir 'last-release.json'
$histFile = Join-Path $outDir 'history.json'

$AssetUrl = $AssetUrl.TrimEnd('/')
if ($AssetUrl -and -not ($AssetUrl.StartsWith('/') -or $AssetUrl -match '^https?://')) {
    throw "-AssetUrl must start with / (e.g. '/ContactFoot') or http(s)://, or be '' for a root install"
}

$dirty = Invoke-Git status --porcelain --untracked-files=all -- backend packages/shared
if ($dirty) {
    Write-Host 'Uncommitted or untracked files in backend/ or packages/shared/:' -ForegroundColor Red
    $dirty | ForEach-Object { Write-Host "  $_" }
    throw 'Commit first (or git-ignore them), then run the release again.'
}

$head = Invoke-Git rev-parse HEAD
$last = $null
if (Test-Path $lastFile) { $last = Get-Content $lastFile -Raw | ConvertFrom-Json }

$base = if ($Since) { Invoke-Git rev-parse --verify "$Since^{commit}" } elseif ($last) { $last.commit } else { $null }
$baseKnown = $false
if ($base) {
    & git -C $root cat-file -e "$base^{commit}" 2>$null
    $baseKnown = ($LASTEXITCODE -eq 0)
}

if (-not $Full) {
    if (-not $base) {
        Write-Host 'No previous release recorded (releases/last-release.json): making a FULL release instead.' -ForegroundColor Yellow
        $Full = $true
    } elseif (-not $baseKnown) {
        throw "Last released commit $base is not in this repository (history rewritten?). Use -Full, or -Since <commit>."
    } elseif ($base -eq $head -and $last -and $last.assetUrl -eq $AssetUrl -and -not $Since) {
        Write-Host "Nothing changed since the last release ($($last.tar), commit $($head.Substring(0,7))). No tar made." -ForegroundColor Green
        return
    }
}
$mode = if ($Full) { 'full' } else { 'update' }

# ---------------------------------------------------------------- 1. what changed since $base
$changed = @(); $deleted = @(); $sharedOther = @(); $composerChanged = $false; $removedPackages = @()
if ($base -and $baseKnown) {
    foreach ($line in (Invoke-Git diff --name-status --no-renames $base HEAD -- backend packages/shared)) {
        $status, $path = $line -split "`t", 2
        if ($path -eq 'backend/composer.json' -or $path -eq 'backend/composer.lock') { $composerChanged = $true }
        $server = Get-ServerPath $path
        if (-not $server) {
            if ($path -like 'packages/shared/*') { $sharedOther += $path }
            continue
        }
        if ($status -like 'D*') { $deleted += $server } else { $changed += $server }
    }
    if ($composerChanged) {
        $oldLock = (& git -C $root show "${base}:backend/composer.lock" 2>$null) -join "`n"
        $newLock = Get-Content (Join-Path $backend 'composer.lock') -Raw
        $newPkgs = Get-LockPackages $newLock
        $removedPackages = @(Get-LockPackages $oldLock | Where-Object { $newPkgs -notcontains $_ } | ForEach-Object { "vendor/$_/" })
    }
}
if ($Full) { $composerChanged = $true }

Write-Host "`nRelease mode: $mode   commit $($head.Substring(0,7))   ASSET_URL '$AssetUrl'" -ForegroundColor Cyan
if (-not $Full) {
    Write-Host "Changes since $($base.Substring(0,7)): $($changed.Count) changed/added, $($deleted.Count) deleted, composer changed: $composerChanged"
    if ($sharedOther) { Write-Host "  packages/shared changes outside codes/ (bundled into public/build): $($sharedOther.Count) file(s)" }
}

# ---------------------------------------------------------------- 2. build JS/CSS for the URL path
# laravel-vite-plugin reads ASSET_URL (process env or backend/.env) at build time and sets Vite's
# base to <ASSET_URL>/build/, so chunk imports, preloads and CSS url()s point at <AssetUrl>/build/.
# '/' gives base '/build/' (root install).
$viteAssetUrl = if ($AssetUrl) { $AssetUrl } else { '/' }
$expectedBase = $(if ($AssetUrl) { $AssetUrl } else { '' }) + '/build/'
$oldAssetEnv = $env:ASSET_URL
Push-Location $backend
try {
    $env:ASSET_URL = $viteAssetUrl
    npm run build
    if ($LASTEXITCODE -ne 0) { throw 'npm run build failed' }
} finally {
    if ($null -eq $oldAssetEnv) { Remove-Item Env:ASSET_URL -ErrorAction SilentlyContinue } else { $env:ASSET_URL = $oldAssetEnv }
    Pop-Location
}
$buildDir = Join-Path $backend 'public\build'
if (-not (Test-Path (Join-Path $buildDir 'manifest.json'))) { throw 'Build has no public/build/manifest.json' }
$baseFound = Get-ChildItem (Join-Path $buildDir 'assets') -Include *.js, *.css -Recurse |
    Select-String -SimpleMatch "$expectedBase" -List | Select-Object -First 1
if (-not $baseFound) { Write-Host "WARNING: '$expectedBase' not found in the built JS/CSS; check the asset URLs." -ForegroundColor Yellow }

$pagesStatus = Invoke-Git status --porcelain -- backend/routes/pages.json
if ($pagesStatus) {
    Write-Host 'NOTE: the build regenerated routes/pages.json and it differs from the commit. It is shipped as built; commit it.' -ForegroundColor Yellow
}

# ---------------------------------------------------------------- 3. full staging copy of the site
$stamp   = Get-Date -Format 'yyyy-MM-dd_HHmm'
$tarName = "contactfoot-$stamp-$mode.tar.gz"
$tarFile = Join-Path $outDir $tarName
$delFile = Join-Path $outDir "contactfoot-$stamp-DELETE.txt"
if (Test-Path $tarFile) { throw "$tarFile already exists; wait a minute and run again." }
$work  = Join-Path $env:TEMP "contactfoot-release-$stamp"
$stage = Join-Path $work 'full'
if (Test-Path $work) { Remove-Item $work -Recurse -Force }
New-Item -ItemType Directory -Force $outDir, $stage | Out-Null

try {
    # Committed files only (the tree is clean, so working copy == HEAD)
    foreach ($f in (Invoke-Git ls-files -- backend)) {
        $rel = $f.Substring(8)
        if (-not (Test-Shipped $rel)) { continue }
        $src = Join-Path $backend $rel
        if (-not (Test-Path -LiteralPath $src -PathType Leaf)) { continue }
        $dst = Join-Path $stage $rel
        New-Item -ItemType Directory -Force (Split-Path $dst -Parent) | Out-Null
        Copy-Item -LiteralPath $src $dst
    }
    Copy-Item $buildDir (Join-Path $stage 'public\build') -Recurse
    Copy-Item (Join-Path $backend 'routes\pages.json') (Join-Path $stage 'routes\pages.json') -Force
    # Shared code lists live outside backend/; config/codes.php reads them from database/codes on the server.
    New-Item -ItemType Directory -Force (Join-Path $stage 'database\codes') | Out-Null
    Copy-Item (Join-Path $root 'packages\shared\src\codes\*') (Join-Path $stage 'database\codes') -Recurse -Force

    # Production PHP packages only (needs the whole tree: package:discover boots the app)
    if ($composerChanged) {
        Push-Location $stage
        try {
            composer install --no-dev --optimize-autoloader --no-interaction --quiet
            if ($LASTEXITCODE -ne 0) { throw 'composer install failed' }
        } finally { Pop-Location }
    }

    # ------------------------------------------------------------ 4. what goes in the tar
    if ($Full) {
        $pack = $stage
    } else {
        $pack = Join-Path $work 'update'
        New-Item -ItemType Directory -Force $pack | Out-Null
        $parts = @($changed) + @('public/build', 'routes/pages.json', 'database/codes')
        if ($composerChanged) { $parts += @('vendor', 'bootstrap/cache/packages.php', 'bootstrap/cache/services.php') }
        foreach ($rel in ($parts | Sort-Object -Unique)) {
            if (Test-Path -LiteralPath (Join-Path $stage $rel)) { Copy-Rel $stage $pack $rel }
        }
    }

    # Never tell the server to delete a file this tar ships
    $deleteList = @(@($deleted) + @($removedPackages) | Sort-Object -Unique |
        Where-Object { -not (Test-Path -LiteralPath (Join-Path $pack $_.TrimEnd('/'))) })

    # ------------------------------------------------------------ 5. safety check (both modes)
    $packFiles = @(Get-ChildItem $pack -Recurse -File -Force)
    $bad = $packFiles | Where-Object {
        $rel = $_.FullName.Substring($pack.Length + 1) -replace '\\', '/'
        $_.Name -like '*.sqlite*' -or $_.Name -eq 'LOGINS.private.md' -or
        ($rel -notlike 'vendor/*' -and $_.Name -like '.env*') -or
        (($rel -like 'storage/*') -and $_.Name -ne '.gitignore')
    }
    if ($bad) { throw "Refusing to package: $($bad.FullName -join ', ')" }

    # ------------------------------------------------------------ 6. pack
    tar -czf $tarFile -C $pack .
    if ($LASTEXITCODE -ne 0) { throw 'tar failed' }
} finally {
    Remove-Item $work -Recurse -Force -ErrorAction SilentlyContinue
}

if ($deleteList) {
    $header = @(
        "# Contactfoot release $tarName (commit $($head.Substring(0,7)), since $($base.Substring(0,7)))",
        '# Delete these paths on the server, relative to the site folder (ContactFoot/). Lines ending in / are folders.'
    )
    Set-Content -Path $delFile -Value (@($header) + @($deleteList)) -Encoding UTF8
}

# ---------------------------------------------------------------- 7. record the release
$sizeBytes = (Get-Item $tarFile).Length
$record = [ordered]@{
    commit     = $head
    time       = (Get-Date).ToString('yyyy-MM-ddTHH:mm:ssK')
    mode       = $mode
    tar        = $tarName
    assetUrl   = $AssetUrl
    since      = $(if ($Full) { $null } else { $base })
    files      = $packFiles.Count
    sizeBytes  = $sizeBytes
    vendor     = [bool]$composerChanged
    deleteList = $(if ($deleteList) { Split-Path $delFile -Leaf } else { $null })
}
ConvertTo-Json -InputObject $record | Set-Content $lastFile -Encoding UTF8
$history = @()
if (Test-Path $histFile) { $history = @(Get-Content $histFile -Raw | ConvertFrom-Json) }
$history += [pscustomobject]$record
ConvertTo-Json -InputObject @($history) -Depth 4 | Set-Content $histFile -Encoding UTF8

# ---------------------------------------------------------------- 8. tell the owner what to do
$size = if ($sizeBytes -ge 1MB) { "$([math]::Round($sizeBytes / 1MB, 1)) MB" } else { "$([math]::Round($sizeBytes / 1KB)) KB" }
Write-Host "`nRelease ready ($mode): $tarFile" -ForegroundColor Green
Write-Host "  $size, $($packFiles.Count) files$(if ($composerChanged) { ', includes vendor/' } else { ', no vendor/ (composer unchanged)' })"
if ($deleteList) {
    Write-Host "`nDELETE THESE ON THE SERVER (removed or renamed in git; also saved in $delFile):" -ForegroundColor Yellow
    $deleteList | ForEach-Object { Write-Host "  $_" -ForegroundColor Yellow }
}
$where = if ($AssetUrl) { "the $($AssetUrl.TrimStart('/')) folder" } else { 'the site folder' }
Write-Host "`nOn the server:"
Write-Host "  1. Upload $tarName and extract it inside $where, overwriting existing files."
if ($deleteList) {
    Write-Host "  2. Delete the files listed above. With SSH, inside $where :"
    $files = $deleteList | Where-Object { -not $_.EndsWith('/') }
    $dirs  = $deleteList | Where-Object { $_.EndsWith('/') }
    if ($files) { Write-Host ("       rm -f -- " + (($files | ForEach-Object { "'$_'" }) -join ' ')) }
    if ($dirs)  { Write-Host ("       rm -rf -- " + (($dirs | ForEach-Object { "'$_'" }) -join ' ')) }
} else {
    Write-Host '  2. Nothing to delete.'
}
Write-Host '  3. Run:  php artisan migrate --force'
Write-Host '           php artisan optimize:clear'
Write-Host '     (No SSH on the host? A later task adds another way to run these.)'
if (-not $Full) {
    Write-Host "`nThis update assumes the server has the release of commit $($base.Substring(0,7)) installed. If an earlier tar was never uploaded, upload it first or use -Full." -ForegroundColor DarkGray
}
