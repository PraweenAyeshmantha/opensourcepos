[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][ValidateSet('test', 'nandana-stores')][string]$Target,
    [Parameter(Mandatory = $true)][string]$ReleaseId,
    [Parameter(Mandatory = $true)][string]$BackupPath,
    [switch]$AcknowledgeCompatibility,
    [string]$SshSession = 'instance-20260828-2220'
)
$ErrorActionPreference = 'Stop'
$logDir = Join-Path $PSScriptRoot 'logs'
New-Item -ItemType Directory -Force $logDir | Out-Null
$log = Join-Path $logDir ("migration-rehearsal-$([guid]::NewGuid().ToString('N')).log")
[IO.File]::WriteAllText($log, [string]::Empty)
$remoteCreated = $false
try {
    if ($ReleaseId -notmatch '^[a-f0-9]{32}$' -or $SshSession -notmatch '^[a-zA-Z0-9_.-]+$') { throw 'Invalid release ID or SSH session.' }
    $prefix = if ($Target -eq 'test') { 'test' } else { 'nandana-stores' }
    if ($BackupPath -notmatch "^/home/ubuntu/ospos-toolkit-backups/$prefix-[A-Za-z0-9-]+$") { throw 'Invalid snapshot path for the selected target.' }
    $session = Get-ItemProperty -LiteralPath "HKCU:\Software\SimonTatham\PuTTY\Sessions\$SshSession"
    $hostName = [string]$session.HostName
    if ($hostName -notmatch '^[a-zA-Z0-9._@-]+$') { throw 'Unsupported transfer host.' }
    & plink -batch -load $SshSession -ssh "umask 077; mkdir -p `$HOME/ospos-toolkit-incoming; mkdir `$HOME/ospos-toolkit-incoming/$ReleaseId" *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Cannot create private rehearsal staging directory.' }
    $remoteCreated = $true
    & pscp -q -batch -load $SshSession (Join-Path $PSScriptRoot 'rehearse-migration.sh') (Join-Path $PSScriptRoot 'migration_status.py') (Join-Path $PSScriptRoot 'release_manifest.py') (Join-Path $PSScriptRoot 'uploads_fingerprint.py') (Join-Path $PSScriptRoot 'schema-objects.sh') "$($hostName):ospos-toolkit-incoming/$ReleaseId/" *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Cannot transfer rehearsal helpers.' }
    $remote = "`$HOME/ospos-toolkit-incoming/$ReleaseId"
    $ack = if ($AcknowledgeCompatibility) { 'acknowledged' } else { 'not-acknowledged' }
    & plink -batch -load $SshSession -ssh "tr -d '\r' < $remote/rehearse-migration.sh > $remote/rehearse-run.sh && tr -d '\r' < $remote/schema-objects.sh > $remote/schema-objects-run.sh && mv $remote/schema-objects-run.sh $remote/schema-objects.sh && bash $remote/rehearse-run.sh $Target $ReleaseId $BackupPath $remote $ack" *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Isolated migration rehearsal failed.' }
    Get-Content $log | Select-String '^Isolated migration rehearsal passed' | ForEach-Object { $_.Line }
} catch {
    [Console]::Error.WriteLine("$($_.Exception.Message) See $log")
    exit 1
} finally {
    if ($remoteCreated) {
        & plink -batch -load $SshSession -ssh "rm -f `$HOME/ospos-toolkit-incoming/$ReleaseId/rehearse-migration.sh `$HOME/ospos-toolkit-incoming/$ReleaseId/rehearse-run.sh `$HOME/ospos-toolkit-incoming/$ReleaseId/migration_status.py `$HOME/ospos-toolkit-incoming/$ReleaseId/release_manifest.py `$HOME/ospos-toolkit-incoming/$ReleaseId/uploads_fingerprint.py `$HOME/ospos-toolkit-incoming/$ReleaseId/schema-objects.sh `$HOME/ospos-toolkit-incoming/$ReleaseId/schema-objects-run.sh; rmdir `$HOME/ospos-toolkit-incoming/$ReleaseId" *>> $log
    }
}
