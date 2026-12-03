# Runs syntax checks + tests/run.php against a temporary local server.
# Usage: powershell -ExecutionPolicy Bypass -File tests\run-tests.ps1 [-Php C:\path\to\php.exe]
param([string]$Php = "php")
$ProgressPreference = 'SilentlyContinue'
$root = Split-Path $PSScriptRoot -Parent

"== 0. Syntax =="
foreach ($f in "public\api.php", "src\bootstrap.php", "hash-password.php", "tests\run.php") {
    & $Php -l "$root\$f"
}

# Temporary random password for the test server only; .env is not changed.
$pw = "test-" + [guid]::NewGuid().ToString("N").Substring(0, 12)
$env:APP_PASSWORD_HASH = (& $Php -r "echo password_hash('$pw', PASSWORD_DEFAULT);")
$log = Join-Path $env:TEMP "wc-test-server.log"
$srv = Start-Process $Php -ArgumentList "-S", "127.0.0.1:8099", "-t", "$root\public" -PassThru -WindowStyle Hidden -RedirectStandardError $log
Start-Sleep 2
try {
    & $Php "$root\tests\run.php" "http://127.0.0.1:8099" $pw
    $code = $LASTEXITCODE
} finally {
    Stop-Process $srv -Force
    Remove-Item Env:APP_PASSWORD_HASH
}
"`n== Server errors =="
Get-Content $log | Select-String -Pattern "error|warning|fatal|deprecated"
exit $code
