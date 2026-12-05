<#
  Migration rehearsal (#20 and later, docs/database/MIGRATION_SAFETY.md section 4).

  Builds the oldest schema in a THROWAWAY database, loads RehearsalSeeder, then migrates,
  rolls back and migrates again, comparing record counts and totals at each step.
  The full output is saved as evidence in docs/database/rehearsals/.

  Run from the backend folder:
    powershell -ExecutionPolicy Bypass -File scripts\rehearse-migrations.ps1 -Database skilltech_migtest

  WARNING: the database named in -Database is wiped. Never point it at real data.
#>
param(
    [Parameter(Mandatory = $true)][string]$Database,
    [string]$DbHost = "127.0.0.1",
    [string]$Port = "3306",
    [string]$Username = "root",
    [string]$Password = "",
    [int]$Steps = 0,
    [string]$Label = "xampp"
)

# "Continue": in Windows PowerShell 5.1, "Stop" turns any stderr line from php into an error.
# Failures are detected from the exit code instead.
$ErrorActionPreference = "Continue"

# Steps = number of migrations dated 2026 or later (everything after the November 2025 schema).
if ($Steps -le 0) {
    $Steps = @(Get-ChildItem (Join-Path $PSScriptRoot "..\database\migrations\*.php") | Where-Object { $_.Name -ge "2026" }).Count
}

if ($Database -notmatch "test|rehears") {
    throw "Refusing to run: the database name must contain 'test' or 'rehears' (it is wiped)."
}

# Settings for this PowerShell process only; .env is not changed.
$env:DB_CONNECTION = "mysql"
$env:DB_HOST = $DbHost
$env:DB_PORT = $Port
$env:DB_DATABASE = $Database
$env:DB_USERNAME = $Username
if ($Password -ne "") { $env:DB_PASSWORD = $Password }

$date = Get-Date -Format "yyyy-MM-dd"
$evidenceDir = Join-Path $PSScriptRoot "..\..\docs\database\rehearsals"
New-Item -ItemType Directory -Force -Path $evidenceDir | Out-Null
$evidence = Join-Path $evidenceDir "$date-$Label.txt"

"Migration rehearsal evidence (#20)" | Set-Content $evidence
"Run: $(Get-Date -Format 'yyyy-MM-dd HH:mm K') on $env:COMPUTERNAME, database $Database, rollback steps $Steps" | Add-Content $evidence
(php -v | Select-Object -First 1) | Add-Content $evidence

function Step([string[]]$ArtisanArgs, [switch]$AllowFail) {
    $line = "> php artisan " + ($ArtisanArgs -join " ")
    Write-Host $line -ForegroundColor Cyan
    "" | Add-Content $evidence
    $line | Add-Content $evidence
    $output = & php artisan @ArtisanArgs 2>&1
    $code = $LASTEXITCODE
    $output | ForEach-Object { "$_" } | Where-Object { $_.Trim() -ne "" } | Tee-Object -FilePath $evidence -Append | Write-Host
    if ($code -ne 0 -and -not $AllowFail) {
        "STOPPED: the step above failed (exit code $code)." | Tee-Object -FilePath $evidence -Append | Write-Host -ForegroundColor Red
        exit 1
    }
}

Step @("config:clear")
Step @("db:show")
Step @("migrate:fresh", "--force")
Step @("migrate:rollback", "--step=$Steps", "--force")
Step @("db:seed", "--class=RehearsalSeeder", "--force")
Step @("db:snapshot", "r1-before-migrate")
Step @("migrate", "--force")
Step @("db:snapshot", "r2-after-migrate")
Step @("db:snapshot-compare", "r1-before-migrate", "r2-after-migrate")
Step @("migrate:rollback", "--step=$Steps", "--force")
Step @("db:snapshot", "r3-after-rollback")
Step @("db:snapshot-compare", "r1-before-migrate", "r3-after-rollback")
Step @("migrate", "--force")
Step @("db:snapshot", "r4-after-remigrate")
Step @("db:snapshot-compare", "r2-after-migrate", "r4-after-remigrate")

"" | Add-Content $evidence
"REHEARSAL PASSED" | Tee-Object -FilePath $evidence -Append | Write-Host -ForegroundColor Green
Write-Host "Evidence saved to $evidence"
