param (
    [string]$From,                                  # the commit the server ran before this deploy
    [string]$To = "main",
    [string]$Repo = $PSScriptRoot,
    [switch]$DryRun                                 # print the report instead of sending it
)
# Tells the owner's business site what this deploy put live, so the client's project page follows every deploy:
# one plain line for the client, the commit titles for the owner, and a stage that had not started becomes active.
# deploy.ps1 calls it after a successful deploy. Nothing here can fail the deploy.
# deploy-report.json, next to this file, says where to report and which paths belong to which part of the project.
# shortcut: reports over SSH with the owner's own key; give the site an HTTP hook if deploys ever run from a CI machine.

[Console]::OutputEncoding = [System.Text.Encoding]::UTF8
$cfg = Get-Content -Raw -Encoding UTF8 -ErrorAction Stop (Join-Path $PSScriptRoot "deploy-report.json") | ConvertFrom-Json

if ($From -notmatch '^[0-9a-f]{7,40}$') {
    Write-Host "Project page: the commit the server ran before this deploy is unknown, nothing reported." -ForegroundColor Yellow
    return
}
git -C $Repo cat-file -e "$From^{commit}" 2>$null
if ($LASTEXITCODE -ne 0) {
    Write-Host "Project page: the server's previous commit '$From' is not in this repository, nothing reported." -ForegroundColor Yellow
    return
}
$changes = @(git -C $Repo log --no-merges --format=%s "$From..$To")
if ($changes.Count -eq 0) {
    Write-Host "Project page: nothing new went live."
    return
}
# The files that differ between what the server ran and what it runs now: what a merge alone changed counts too.
$files = @(git -C $Repo -c core.quotepath=off diff --name-only $From $To)
# In the order of the file, each name once.
$areas = @()
$stages = @()
foreach ($area in $cfg.areas) {
    $hit = $files | Where-Object { $file = $_; $area.paths | Where-Object { $file.StartsWith($_, [StringComparison]::Ordinal) } }
    if (-not $hit) { continue }
    if ($areas -notcontains $area.name) { $areas += $area.name }
    $stage = if ($area.stage) { $area.stage } else { $area.name }
    if ($stages -notcontains $stage) { $stages += $stage }
}

$report = '{"to":' + (ConvertTo-Json ([string](git -C $Repo rev-parse $To))) +
    ',"changes":' + (ConvertTo-Json -Compress @($changes)) +
    ',"areas":' + (ConvertTo-Json -Compress @($areas)) +
    ',"stages":' + (ConvertTo-Json -Compress @($stages)) + '}'

if ($DryRun) {
    Write-Host $report
    return
}
$encoded = [Convert]::ToBase64String([System.Text.Encoding]::UTF8.GetBytes($report))
# Through stdin as base64, as deploy.ps1 does: -i skips the BOM and CR that PowerShell adds.
$encoded | ssh -o BatchMode=yes -o ConnectTimeout=20 @($cfg.ssh) "base64 -di | $($cfg.command)"
if ($LASTEXITCODE -ne 0) {
    Write-Host "Project page was NOT updated (the deploy itself is fine). Run again: .\deploy-report.ps1 -From $From" -ForegroundColor Yellow
}
