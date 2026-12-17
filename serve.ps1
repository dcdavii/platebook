$php = Join-Path $env:LOCALAPPDATA "Microsoft\WinGet\Packages\PHP.PHP.8.3_Microsoft.Winget.Source_8wekyb3d8bbwe\php.exe"
if (-not (Test-Path $php)) { $php = "php" }
$ext = Join-Path (Split-Path $php -Parent) "ext"
Set-Location $PSScriptRoot
& $php -d "extension_dir=$ext" -d extension=php_pdo_sqlite.dll -S localhost:8080 -t public
