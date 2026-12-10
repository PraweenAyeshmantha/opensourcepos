[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][ValidateSet('test', 'nandana-stores')][string]$Target,
    [Parameter(Mandatory = $true)][string]$ReleaseId,
    [string]$SshSession = 'instance-20260828-2220'
)
$ErrorActionPreference = 'Stop'
$logDir = Join-Path $PSScriptRoot 'logs'
New-Item -ItemType Directory -Force $logDir | Out-Null
$log = Join-Path $logDir ("migration-plan-$([guid]::NewGuid().ToString('N')).log")
[IO.File]::WriteAllText($log, [string]::Empty)
$remoteCreated = $false
try {
    if ($ReleaseId -notmatch '^[a-f0-9]{32}$' -or $SshSession -notmatch '^[a-zA-Z0-9_.-]+$') { throw 'Invalid release ID or SSH session.' }
    $session = Get-ItemProperty -LiteralPath "HKCU:\Software\SimonTatham\PuTTY\Sessions\$SshSession"
    $hostName = [string]$session.HostName
    if ($hostName -notmatch '^[a-zA-Z0-9._@-]+$') { throw 'Unsupported transfer host.' }
    & plink -batch -load $SshSession -ssh "umask 077; mkdir -p `$HOME/ospos-toolkit-incoming; mkdir `$HOME/ospos-toolkit-incoming/$ReleaseId" *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Cannot create private plan staging directory.' }
    $remoteCreated = $true
    & pscp -q -batch -load $SshSession (Join-Path $PSScriptRoot 'compose-image.py') (Join-Path $PSScriptRoot 'compose-check.py') "$($hostName):ospos-toolkit-incoming/$ReleaseId/" *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Cannot transfer Compose helpers.' }
    $script = Get-Content -Raw (Join-Path $PSScriptRoot 'migration-plan.sh')
    $script | & plink -batch -load $SshSession -ssh "tr -d '\r' | bash -s -- $Target $ReleaseId `$HOME/ospos-toolkit-incoming/$ReleaseId" *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Migration deployment plan failed.' }
    Get-Content $log | Select-String '^Migration plan verified' | ForEach-Object { $_.Line }
} catch {
    [Console]::Error.WriteLine("$($_.Exception.Message) See $log")
    exit 1
} finally {
    if ($remoteCreated) {
        & plink -batch -load $SshSession -ssh "rm -f `$HOME/ospos-toolkit-incoming/$ReleaseId/compose-image.py `$HOME/ospos-toolkit-incoming/$ReleaseId/compose-check.py; rmdir `$HOME/ospos-toolkit-incoming/$ReleaseId" *>> $log
    }
}
