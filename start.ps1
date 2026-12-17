param([int]$ListenPort = 8010, [switch]$Build)
$ErrorActionPreference = 'Stop'
Set-Location -LiteralPath $PSScriptRoot
$localPhp = Join-Path $env:LOCALAPPDATA 'Almultaqa\php85\php.exe'
$phpBinary = if (Test-Path -LiteralPath $localPhp) { $localPhp } else { (Get-Command php -ErrorAction Stop).Source }
& $phpBinary -r 'exit(PHP_VERSION_ID >= 80401 && extension_loaded("pdo_pgsql") ? 0 : 1);'
if ($LASTEXITCODE -ne 0) { throw 'PHP 8.4.1+ with pdo_pgsql is required.' }
$env:Path = (Split-Path -Parent $phpBinary) + ';' + $env:Path
$env:APP_URL = 'http://127.0.0.1:' + $ListenPort
if ($Build -or !(Test-Path -LiteralPath 'public/build/manifest.json')) {
    & npm.cmd run build
    if ($LASTEXITCODE -ne 0) { throw 'Frontend build failed.' }
}
& $phpBinary artisan serve --host=127.0.0.1 --port=$ListenPort --tries=1 --no-reload
