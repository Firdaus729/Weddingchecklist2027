# Runs syntax checks + tests/run.php against a temporary local server.
# Usage: powershell -ExecutionPolicy Bypass -File tests\run-tests.ps1 [-Php C:\path\to\php.exe]
param([string]$Php = "php")
$ProgressPreference = 'SilentlyContinue'
$root = Split-Path $PSScriptRoot -Parent

"== 0. Syntax =="
foreach ($f in "src\app.php", "dev-router.php", "api\index.php", "src\bootstrap.php", "hash-password.php", "tests\run.php", "tests\preservation.php", "tests\unit.php", "tests\integration.php", "tests\lib.php") {
    if (Test-Path "$root\$f") { & $Php -l "$root\$f" }
}

# Temporary random password for the test server only; .env is not changed.
$pw = "test-" + [guid]::NewGuid().ToString("N").Substring(0, 12)
$env:APP_PASSWORD_HASH = (& $Php -r "echo password_hash('$pw', PASSWORD_DEFAULT);")
$env:APP_SESSION_SECRET = -join ((1..64) | ForEach-Object { '{0:x}' -f (Get-Random -Maximum 16) })
$log = Join-Path $env:TEMP "wc-test-server.log"
$srv = Start-Process $Php -ArgumentList "-S", "127.0.0.1:8099", "-t", "$root\public", "$root\dev-router.php" -PassThru -WindowStyle Hidden -RedirectStandardError $log
Start-Sleep 2
try {
    # Unit + property tests (no server needed).
    & $Php "$root\tests\unit.php"
    $code = $LASTEXITCODE
    & $Php "$root\tests\run.php" "http://127.0.0.1:8099" $pw
    if ($LASTEXITCODE -ne 0) { $code = $LASTEXITCODE }
    # Integration tests (cookie, lockout, 503, config errors, password change); extra throw-away servers.
    & $Php "$root\tests\integration.php" "http://127.0.0.1:8099" $pw
    if ($LASTEXITCODE -ne 0) { $code = $LASTEXITCODE }
    # Preservation property tests (own cookie jars). Set $env:PRES_COOKIE after the fix (wc_auth).
    $env:PRES_COOKIE = "wc_auth"
    & $Php "$root\tests\preservation.php" "http://127.0.0.1:8099" $pw
    if ($LASTEXITCODE -ne 0) { $code = $LASTEXITCODE }
} finally {
    Stop-Process $srv -Force
    Remove-Item Env:APP_PASSWORD_HASH
    Remove-Item Env:APP_SESSION_SECRET -ErrorAction SilentlyContinue
    Remove-Item Env:PRES_COOKIE -ErrorAction SilentlyContinue
}
"`n== Server errors =="
Get-Content $log | Select-String -Pattern "error|warning|fatal|deprecated"
exit $code
