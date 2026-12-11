# Opens a PowerShell session that uses only the E: drive tools for this project.
# Usage (from the contactfoot folder):  . .\dev-shell.ps1
# The old PHP/Node on C:/D: stay installed; this just puts the E: copies first on PATH.

$env:Path = "E:\xampp\php;E:\tools\composer;E:\tools\node24;E:\tools\npm-global;E:\xampp\mysql\bin;$env:Path"
$env:COMPOSER_HOME = 'E:\tools\composer-home'
$env:npm_config_cache = 'E:\tools\npm-cache'

Write-Host "Contactfoot dev shell" -ForegroundColor Green
Write-Host ("  php      " + (& php -r 'echo PHP_VERSION;'))
Write-Host ("  node     " + (& node -v))
Write-Host ("  composer " + ((cmd /c "composer --version 2>nul") -split ' ')[2])
