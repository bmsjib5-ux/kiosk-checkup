# Kiosk-CheckUP: create the Windows Task Scheduler job that opens checkup visits at appointment time.
# Runs "php tools\open_visits.php" every 5 minutes from the project folder. ASCII only (PowerShell 5.1 reads .ps1 without BOM as ANSI).
# Usage:   powershell -ExecutionPolicy Bypass -File tools\open_visits_task.ps1            (create / replace)
#          powershell -ExecutionPolicy Bypass -File tools\open_visits_task.ps1 -Remove    (delete the job)
# The job does nothing until open_visit.enabled = true in api\config.php. Writes only to hosxp_direct.write_test_databases.
param(
    [switch]$Remove,
    [string]$Php = ''
)
$ErrorActionPreference = 'Stop'
$name = 'Kiosk-CheckUP open visits'
$project = Split-Path -Parent $PSScriptRoot

if ($Remove) {
    if (Get-ScheduledTask -TaskName $name -ErrorAction SilentlyContinue) {
        Unregister-ScheduledTask -TaskName $name -Confirm:$false
        Write-Output "Removed task: $name"
    } else {
        Write-Output "Task not found: $name"
    }
    exit 0
}

if ($Php -eq '' -and (Test-Path (Join-Path $project 'php\php.exe'))) { $Php = Join-Path $project 'php\php.exe' }  # installed copy
if ($Php -eq '') {
    $cmd = Get-Command php -ErrorAction SilentlyContinue
    if ($cmd) { $Php = $cmd.Source } elseif (Test-Path 'C:\xampp\php\php.exe') { $Php = 'C:\xampp\php\php.exe' }
}
if ($Php -eq '' -or -not (Test-Path $Php)) {
    Write-Error 'php.exe not found. Pass -Php "C:\path\to\php.exe"'
}

$log = Join-Path $project 'api\logs\open_visits.log'
New-Item -ItemType Directory -Force (Split-Path -Parent $log) | Out-Null
$action = New-ScheduledTaskAction -Execute 'cmd.exe' `
    -Argument ('/c ""' + $Php + '" tools\open_visits.php >> "' + $log + '" 2>&1"') `
    -WorkingDirectory $project
$trigger = New-ScheduledTaskTrigger -Once -At (Get-Date).Date -RepetitionInterval (New-TimeSpan -Minutes 5) -RepetitionDuration (New-TimeSpan -Days 3650)
$settings = New-ScheduledTaskSettingsSet -ExecutionTimeLimit ([TimeSpan]::Zero) -MultipleInstances IgnoreNew -StartWhenAvailable
Register-ScheduledTask -TaskName $name -Action $action -Trigger $trigger -Settings $settings -Description 'Kiosk-CheckUP: open checkup visits at appointment time (stage 1)' -Force | Out-Null
Write-Output "Created task: $name (every 5 minutes) -> $Php tools\open_visits.php"
Write-Output "Log: $log"
