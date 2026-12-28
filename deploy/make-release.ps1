# Builds a tar.gz of the website (backend/) to upload and extract on the shared host,
# e.g. the test server https://testcaresortwork.co.in/ContactFoot/ (extract inside the ContactFoot folder).
#
# USAGE (from the contactfoot folder, PowerShell):
#
#   .\deploy\make-release.ps1            UPDATE tar: only the files changed since the last release made here
#                                        (recorded in releases/last-release.json). How to apply it and the
#                                        files to delete on the server are saved next to it, not inside it.
#                                        If no release is recorded yet it makes a FULL tar instead.
#   .\deploy\make-release.ps1 -Full      FULL tar: the whole site (code, built JS/CSS, no-dev vendor/).
#                                        Use it the first time, or whenever you are unsure what the server has.
#
#   Options:
#     -AssetUrl '/ContactFoot'   folder the site lives in on the host (default, the test server). Built JS/CSS
#                                load from <AssetUrl>/build/... and it must match ASSET_URL in the server's .env.
#                                Use -AssetUrl '' for a site at the domain root.
#     -Since <commit>            UPDATE tar against this commit instead of the last recorded release (e.g. when
#                                a tar was built but never uploaded: give the commit the server really has;
#                                see releases/history.json).
#
# BEFORE: commit your work. The script refuses to run while the repository has uncommitted or untracked
# (not git-ignored) files, because the tar must match one exact commit. Only the untracked
# "page screenshots/" folder is ignored.
#
# OUTPUT (releases/ is git-ignored, local only):
#   releases/contactfoot-<stamp>-full.tar.gz  or  -update.tar.gz
#   releases/contactfoot-<stamp>-README.txt   how to apply it (kept on this PC: the tar holds only site files)
#   releases/contactfoot-<stamp>-DELETE.txt   files to delete on the server (deleted in git), if any
#   releases/last-release.json                commit, time, mode, tar, ASSET_URL of the newest release
#   releases/history.json                     every release made
#
# An UPDATE tar contains only:
#   - backend files added/changed since the last release (and database/codes/*.json from packages/shared)
#   - public/build (rebuilt with ASSET_URL) only when the frontend changed (resources/js, resources/css,
#     resources/views (Tailwind reads them), packages/shared, vite/npm/ts config) or the AssetUrl differs from the last release
#   - vendor/ (no dev packages) + bootstrap/cache/packages.php, services.php only when composer.json/.lock changed
# Nothing else: no notes inside the tar, so the owner never has files to delete after extracting it
# (owner, 2026-12-28: "Do not give me useless tasks").
#
# The tar NEVER contains: .env* (the server keeps its own), *.sqlite (live data), storage/ files
# (uploads, logs, sessions), LOGINS.private.md, tests/, node_modules. The host needs neither Node nor Composer.
#
# ===================== FIRST DEPLOY to https://testcaresortwork.co.in/ContactFoot/ =====================
#  1. On your PC:  .\deploy\make-release.ps1 -Full       -> releases\contactfoot-<stamp>-full.tar.gz
#                  .\deploy\make-first-deploy-db.ps1     -> releases\contactfoot-first-db-<date>.tar.gz
#  2. In the hosting file manager, open the (empty) ContactFoot folder, upload the release tar and
#     "Extract" it there. You now see app, bootstrap, public, vendor, artisan, .htaccess... directly
#     inside ContactFoot (not inside a sub-folder of it). You can delete the uploaded tar.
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
#  7. Open https://testcaresortwork.co.in/ContactFoot/ and sign in.
#     Check https://testcaresortwork.co.in/ContactFoot/.env gives an error page (403/404), not the file.
#
# ===================== UPDATE (every later release) =====================
#  1. .\deploy\make-release.ps1   (NOT the first-db script). How to apply it is saved next to the tar as
#     releases\contactfoot-<stamp>-README.txt:
#  2. Upload the tar into ContactFoot and extract it over the existing files (overwrite). Your .env,
#     database and uploads stay as they are.
#  3. Only if the script lists files to delete: delete them on the server.
#  4. Open .../ContactFoot/_deploy, paste the token, press the button (or over SSH:
#     php artisan migrate --force; php artisan optimize:clear).
#  An update tar only works on top of the release it was made from: upload every update tar in order.

[CmdletBinding()]
param(
    [switch]$Full,
    [string]$AssetUrl = '/ContactFoot',
    [string]$Since
)

$ErrorActionPreference = 'Stop'
$root    = Split-Path $PSScriptRoot -Parent
$backend = Join-Path $root 'backend'
. (Join-Path $root 'dev-shell.ps1') | Out-Null

# Runs git and returns its stdout lines. Windows PowerShell 5.1 turns a native program's stderr into
# errors (fatal under 'Stop'), and git prints harmless CRLF warnings there, so stderr is collected apart.
# -AllowFail: return $null instead of throwing when git fails (e.g. a file that did not exist yet).
function Invoke-Git {
    $allowFail = $false
    $gitArgs = @($args | Where-Object { if ($_ -eq '-AllowFail') { $allowFail = $true; $false } else { $true } })
    $ErrorActionPreference = 'Continue'
    $all = & git -C $root -c core.quotepath=off @gitArgs 2>&1
    $code = $LASTEXITCODE
    $err = @($all | Where-Object { $_ -is [System.Management.Automation.ErrorRecord] } | ForEach-Object { "$_" })
    $out = @($all | Where-Object { $_ -isnot [System.Management.Automation.ErrorRecord] } | ForEach-Object { "$_" })
    if ($code -ne 0) {
        if ($allowFail) { return $null }
        throw "git $($gitArgs -join ' ') failed: $($err -join ' ')"
    }
    $out
}

# Is this backend-relative path allowed in a release? (same rules for full and update)
function Test-Shipped([string]$rel) {
    $name = Split-Path $rel -Leaf
    if ($rel -like 'tests/*' -or $rel -like 'node_modules/*' -or $rel -like 'vendor/*' -or $rel -like '.github/*') { return $false }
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

# Does a change to this repo path need a new JS/CSS build?
function Test-Frontend([string]$repoPath) {
    if ($repoPath -like 'packages/shared/*') { return $true }
    # resources/views: Tailwind also scans Blade files for class names, so they can change the CSS.
    foreach ($p in 'backend/resources/js/*', 'backend/resources/css/*', 'backend/resources/views/*', 'backend/vite.config.*', 'backend/package.json',
                   'backend/package-lock.json', 'backend/tsconfig.json', 'backend/components.json') {
        if ($repoPath -like $p) { return $true }
    }
    return $false
}

# Package names in a composer.lock text (production packages only)
function Get-LockPackages([string]$json) {
    if (-not $json) { return @() }
    $lock = $json | ConvertFrom-Json
    @($lock.packages | ForEach-Object { $_.name })
}

function Copy-Rel([string]$fromDir, [string]$toDir, [string]$rel) {
    $src = Join-Path $fromDir $rel
    $dst = Join-Path $toDir $rel
    New-Item -ItemType Directory -Force (Split-Path $dst -Parent) | Out-Null
    Copy-Item -LiteralPath $src $dst -Recurse -Force
}

# ---------------------------------------------------------------- 0. checks
$outDir   = Join-Path $root 'releases'
$lastFile = Join-Path $outDir 'last-release.json'
$histFile = Join-Path $outDir 'history.json'

$AssetUrl = $AssetUrl.Trim().TrimEnd('/')
if ($AssetUrl -and -not ($AssetUrl.StartsWith('/') -or $AssetUrl -match '^https?://')) {
    throw "-AssetUrl must start with / (e.g. '/ContactFoot') or http(s)://, or be '' for a root install; got '$AssetUrl'"
}

# The whole repo must be committed; only the untracked "page screenshots/" folder is allowed.
$dirty = @(Invoke-Git status --porcelain --untracked-files=all | Where-Object { $_ -notmatch '^\?\? "?page screenshots/' })
if ($dirty) {
    Write-Host 'Uncommitted or untracked files:' -ForegroundColor Red
    $dirty | ForEach-Object { Write-Host "  $_" }
    throw 'Commit first (or git-ignore them), then run the release again.'
}

$head = Invoke-Git rev-parse HEAD
$last = $null
if (Test-Path $lastFile) { $last = Get-Content $lastFile -Raw | ConvertFrom-Json }

$base = if ($Since) {
    $sinceCommit = Invoke-Git -AllowFail rev-parse --verify --quiet "$Since^{commit}"
    if (-not $sinceCommit) { throw "-Since '$Since' is not a commit in this repository. Give a commit id (see releases/history.json)." }
    $sinceCommit
} elseif ($last) { $last.commit } else { $null }
$baseKnown = $false
if ($base) {
    $baseKnown = ($null -ne (Invoke-Git -AllowFail rev-parse --verify --quiet "$base^{commit}"))
}
$lastAssetUrl = if ($last -and $null -ne $last.assetUrl) { $last.assetUrl } else { $null }

if (-not $Full) {
    if (-not $base) {
        Write-Host 'No previous release recorded (releases/last-release.json): making a FULL release instead.' -ForegroundColor Yellow
        $Full = $true
    } elseif (-not $baseKnown) {
        throw "Last released commit $base is not in this repository (history rewritten?). Use -Full, or -Since <commit>."
    } elseif ($base -eq $head -and $lastAssetUrl -eq $AssetUrl -and -not $Since) {
        Write-Host "Nothing changed since the last release ($($last.tar), commit $($head.Substring(0,7))). No tar made." -ForegroundColor Green
        return
    }
}
$mode = if ($Full) { 'full' } else { 'update' }

# ---------------------------------------------------------------- 1. what changed since $base
$changed = @(); $deleted = @(); $composerChanged = $false; $frontendChanged = $false; $removedPackages = @()
if ($base -and $baseKnown) {
    foreach ($line in (Invoke-Git diff --name-status --no-renames $base HEAD)) {
        $status, $path = $line -split "`t", 2
        if ($path -eq 'backend/composer.json' -or $path -eq 'backend/composer.lock') { $composerChanged = $true }
        if (Test-Frontend $path) { $frontendChanged = $true }
        $server = Get-ServerPath $path
        if (-not $server) { continue }
        if ($status -like 'D*') { $deleted += $server } else { $changed += $server }
    }
    if ($composerChanged) {
        $oldLock = (Invoke-Git -AllowFail show "${base}:backend/composer.lock") -join "`n"
        $newLock = Get-Content (Join-Path $backend 'composer.lock') -Raw
        $newPkgs = Get-LockPackages $newLock
        $removedPackages = @(Get-LockPackages $oldLock | Where-Object { $newPkgs -notcontains $_ } | ForEach-Object { "vendor/$_/" })
    }
}
if ($lastAssetUrl -ne $AssetUrl) { $frontendChanged = $true }
if ($Full) { $composerChanged = $true; $frontendChanged = $true }

Write-Host "`nRelease mode: $mode   commit $($head.Substring(0,7))   ASSET_URL '$AssetUrl'" -ForegroundColor Cyan
if (-not $Full) {
    Write-Host "Changes since $($base.Substring(0,7)): $($changed.Count) changed/added, $($deleted.Count) deleted, frontend: $frontendChanged, composer: $composerChanged"
}

# ---------------------------------------------------------------- 2. staging copy of the whole site
$stamp   = Get-Date -Format 'yyyy-MM-dd_HHmmss'
$tarName = "contactfoot-$stamp-$mode.tar.gz"
$tarFile = Join-Path $outDir $tarName
$delFile = Join-Path $outDir "contactfoot-$stamp-DELETE.txt"
$readmeFile = Join-Path $outDir "contactfoot-$stamp-README.txt"
if (Test-Path $tarFile) { throw "$tarFile already exists; run again." }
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
    # Shared code lists live outside backend/; config/codes.php reads them from database/codes on the server.
    New-Item -ItemType Directory -Force (Join-Path $stage 'database\codes') | Out-Null
    Copy-Item (Join-Path $root 'packages\shared\src\codes\*') (Join-Path $stage 'database\codes') -Recurse -Force

    # ------------------------------------------------------------ 3. build JS/CSS (only when needed)
    # Built straight into the staging public/build; the local public/build and dev setup are not touched.
    # laravel-vite-plugin reads ASSET_URL and sets Vite's base to <ASSET_URL>/build/.
    if ($frontendChanged) {
        $viteAssetUrl = if ($AssetUrl) { $AssetUrl } else { '/' }
        $expectedBase = "$AssetUrl/build/"
        $oldAssetEnv = $env:ASSET_URL
        Push-Location $backend
        try {
            $env:ASSET_URL = $viteAssetUrl
            npx vite build --outDir (Join-Path $stage 'public\build') --emptyOutDir
            if ($LASTEXITCODE -ne 0) { throw 'vite build failed' }
        } finally {
            if ($null -eq $oldAssetEnv) { Remove-Item Env:ASSET_URL -ErrorAction SilentlyContinue } else { $env:ASSET_URL = $oldAssetEnv }
            Pop-Location
        }
        $buildDir = Join-Path $stage 'public\build'
        if (-not (Test-Path (Join-Path $buildDir 'manifest.json'))) { throw 'Build produced no public/build/manifest.json' }
        $baseFound = Get-ChildItem (Join-Path $buildDir 'assets') -Include *.js, *.css -Recurse |
            Select-String -SimpleMatch $expectedBase -List | Select-Object -First 1
        if (-not $baseFound) { Write-Host "WARNING: '$expectedBase' not found in the built JS/CSS; check the asset URLs." -ForegroundColor Yellow }

        # The build regenerates routes/pages.json from packages/shared/src/nav.ts: ship the built one.
        Copy-Item (Join-Path $backend 'routes\pages.json') (Join-Path $stage 'routes\pages.json') -Force
        if (Invoke-Git status --porcelain -- backend/routes/pages.json) {
            Write-Host 'NOTE: the build changed routes/pages.json; it is shipped as built. Commit it.' -ForegroundColor Yellow
            $changed += 'routes/pages.json'
        }
    }

    # ------------------------------------------------------------ 4. production PHP packages (only when needed)
    # Needs the whole staged tree: package:discover boots the app.
    if ($composerChanged) {
        Push-Location $stage
        try {
            composer install --no-dev --optimize-autoloader --no-interaction --quiet
            if ($LASTEXITCODE -ne 0) { throw 'composer install failed' }
        } finally { Pop-Location }
    }

    # ------------------------------------------------------------ 5. what goes in the tar
    if ($Full) {
        $pack = $stage
    } else {
        $pack = Join-Path $work 'update'
        New-Item -ItemType Directory -Force $pack | Out-Null
        $parts = @($changed)
        if ($frontendChanged) { $parts += 'public/build' }
        if ($composerChanged) { $parts += @('vendor', 'bootstrap/cache/packages.php', 'bootstrap/cache/services.php') }
        foreach ($rel in ($parts | Sort-Object -Unique)) {
            if (Test-Path -LiteralPath (Join-Path $stage $rel)) { Copy-Rel $stage $pack $rel }
        }
    }

    # Never tell the server to delete a file this tar ships
    $deleteList = @(@($deleted) + @($removedPackages) | Where-Object { $_ } | Sort-Object -Unique |
        Where-Object { -not (Test-Path -LiteralPath (Join-Path $pack $_.TrimEnd('/'))) })

    # ------------------------------------------------------------ 6. safety check (both modes)
    $packFiles = @(Get-ChildItem $pack -Recurse -File -Force)
    $bad = $packFiles | Where-Object {
        $rel = $_.FullName.Substring($pack.Length + 1) -replace '\\', '/'
        $_.Name -like '*.sqlite*' -or $_.Name -eq 'LOGINS.private.md' -or $_.Name -eq 'hot' -or
        ($rel -notlike 'vendor/*' -and $_.Name -like '.env*') -or
        (($rel -like 'storage/*') -and $_.Name -ne '.gitignore')
    }
    if ($bad) { throw "Refusing to package: $($bad.FullName -join ', ')" }
    if ($Full -and -not (Test-Path (Join-Path $pack '.htaccess'))) { throw 'The root .htaccess (subfolder support) is missing' }

    # ------------------------------------------------------------ 7. README + DELETE list, kept NEXT TO the tar
    # Not inside it: the tar holds only site files, so the owner never has notes to delete after extracting
    # it (owner, 2026-12-28). Both are written to releases/ once the tar is made (step 9).
    $sinceText = if ($base -and $baseKnown) { $base.Substring(0,7) } else { '-' }
    $where = if ($AssetUrl) { "the $($AssetUrl.TrimStart('/').Split('/')[-1]) folder" } else { 'the site folder' }
    $delHeader = @(
        "# Contactfoot release $tarName (commit $($head.Substring(0,7)), since $sinceText)",
        "# Delete these paths on the server, inside $where. Lines ending in / are folders.",
        $(if ($deleteList) { $null } else { '# (nothing to delete)' })
    ) | Where-Object { $_ }
    $delText = (@($delHeader) + @($deleteList)) -join "`n"

    $readme = @(
        "Contactfoot $mode release $tarName",
        "Commit $($head.Substring(0,7)), built $(Get-Date -Format 'yyyy-MM-dd HH:mm'), ASSET_URL '$AssetUrl'.",
        $(if ($Full) { 'FULL release: the whole site (code, built JS/CSS, vendor/).' }
          else { "UPDATE release: only the files changed since commit $sinceText. It must be applied on top of that release." }),
        "Contains: $($packFiles.Count) files$(if ($frontendChanged) { ', public/build (new JS/CSS)' })$(if ($composerChanged) { ', vendor/' }).",
        'It never contains .env, the database (*.sqlite) or storage/ files: those on the server stay as they are.',
        '',
        'HOW TO APPLY',
        "1. Upload the tar into $where and extract it there; it overwrites the old files."
    )
    $step = 2
    if ($deleteList) {
        $readme += "$step. Delete these $($deleteList.Count) path(s) inside $where (lines ending in / are folders):"
        $readme += @($deleteList | ForEach-Object { "     $_" })
        $step++
    }
    $readme += @(
        "$step. Open <site>/_deploy, paste the DEPLOY_TOKEN and press ""Run update steps"" (every step should say OK).",
        '   Or over SSH, inside the site folder:  php artisan migrate --force  and  php artisan optimize:clear',
        "$($step + 1). Open the site and check it works."
    )
    if ($deleteList) {
        $files = @($deleteList | Where-Object { -not $_.EndsWith('/') })
        $dirs  = @($deleteList | Where-Object { $_.EndsWith('/') })
        $readme += @('', 'The delete step over SSH, inside the site folder:')
        if ($files) { $readme += '  rm -f -- ' + (($files | ForEach-Object { "'$_'" }) -join ' ') }
        if ($dirs)  { $readme += '  rm -rf -- ' + (($dirs | ForEach-Object { "'$_'" }) -join ' ') }
    }
    $utf8 = New-Object System.Text.UTF8Encoding($false)

    # ------------------------------------------------------------ 8. pack
    tar -czf $tarFile -C $pack .
    if ($LASTEXITCODE -ne 0) { throw 'tar failed' }
} finally {
    Remove-Item $work -Recurse -Force -ErrorAction SilentlyContinue
}

[IO.File]::WriteAllText($readmeFile, (($readme -join "`n") + "`n"), $utf8)
if ($deleteList) { [IO.File]::WriteAllText($delFile, $delText + "`n", $utf8) }

# ---------------------------------------------------------------- 9. record the release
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
    build      = [bool]$frontendChanged
    vendor     = [bool]$composerChanged
    deleteList = $(if ($deleteList) { Split-Path $delFile -Leaf } else { $null })
}
[IO.File]::WriteAllText($lastFile, (ConvertTo-Json -InputObject $record), $utf8)
$history = @()
# foreach: Windows PowerShell 5.1's ConvertFrom-Json returns a JSON array as ONE object
if (Test-Path $histFile) { foreach ($h in (Get-Content $histFile -Raw | ConvertFrom-Json)) { $history += $h } }
$history += [pscustomobject]$record
[IO.File]::WriteAllText($histFile, (ConvertTo-Json -InputObject @($history) -Depth 4), $utf8)

# ---------------------------------------------------------------- 10. tell the owner what to do
$size = if ($sizeBytes -ge 1MB) { "$([math]::Round($sizeBytes / 1MB, 1)) MB" } else { "$([math]::Round($sizeBytes / 1KB)) KB" }
Write-Host "`nRelease ready ($mode): $tarFile" -ForegroundColor Green
Write-Host "  $size, $($packFiles.Count) files$(if ($frontendChanged) { ', new JS/CSS build' } else { ', no JS/CSS build (frontend unchanged)' })$(if ($composerChanged) { ', includes vendor/' } else { ', no vendor/ (composer unchanged)' })"
if ($deleteList) {
    Write-Host "`nDELETE THESE ON THE SERVER (also in $delFile):" -ForegroundColor Yellow
    $deleteList | ForEach-Object { Write-Host "  $_" -ForegroundColor Yellow }
}
Write-Host "`nHow to apply it: $readmeFile (extract over $where$(if ($deleteList) { ', delete the listed files' }), run _deploy)."
if (-not $Full) {
    Write-Host "This update assumes the server has the release of commit $($base.Substring(0,7)). If an earlier tar was never uploaded, upload it first or use -Full." -ForegroundColor DarkGray
}
