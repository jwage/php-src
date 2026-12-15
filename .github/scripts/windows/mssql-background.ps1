# Installs SQL Server (setup-mssql.ps1) while the build runs: "start" returns
# immediately, "wait" blocks until the installation finished and fails the job
# if it did not succeed. The installation does not depend on the build and the
# tests are the first to use it.
param(
    [Parameter(Mandatory)]
    [ValidateSet('start', 'wait')]
    [string] $Action
)

$ErrorActionPreference = 'Stop'
$log = Join-Path $env:RUNNER_TEMP 'setup-mssql.log'
$status = Join-Path $env:RUNNER_TEMP 'setup-mssql.exit'

if ($Action -eq 'start') {
    Remove-Item $log, $status -ErrorAction SilentlyContinue
    $script = Join-Path $PSScriptRoot 'setup-mssql.ps1'
    $command = "`$code = 1; try { & '$script' *> '$log'; `$code = `$LASTEXITCODE } catch { `$_ | Out-String | Add-Content '$log' }; Set-Content -Path '$status' -Value `$code"
    Start-Process pwsh -ArgumentList '-NoProfile', '-Command', $command -WindowStyle Hidden
    Write-Host 'SQL Server setup started in the background'
    exit 0
}

$deadline = (Get-Date).AddMinutes(30)
while (!(Test-Path $status)) {
    if ((Get-Date) -gt $deadline) {
        Get-Content $log -ErrorAction SilentlyContinue
        throw 'Timed out waiting for the SQL Server setup'
    }
    Start-Sleep -Seconds 5
}
Get-Content $log -ErrorAction SilentlyContinue
$code = [int] (Get-Content $status)
if ($code -ne 0) {
    throw "SQL Server setup failed with exit code $code"
}
Write-Host 'SQL Server is ready'
