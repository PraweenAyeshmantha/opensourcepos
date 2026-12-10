[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][string]$ReleaseId,
    [ValidateSet('plan', 'release', 'rollback', 'promotion-plan', 'promote')][string]$Action = 'plan',
    [switch]$AcknowledgeCompatibility,
    [switch]$ApproveProduction,
    [string]$SshSession = 'instance-20260828-2220'
)
$ErrorActionPreference = 'Stop'
$logDir = Join-Path $PSScriptRoot 'logs'
New-Item -ItemType Directory -Force $logDir | Out-Null
$log = Join-Path $logDir ("plan-$([guid]::NewGuid().ToString('N')).log")
[IO.File]::WriteAllText($log, [string]::Empty)
$timer = [Diagnostics.Stopwatch]::StartNew()
$exitCode = 1
$remoteCreated = $false
try {
    if ($Action -eq 'rollback' -and !$AcknowledgeCompatibility) { throw 'Rollback requires explicit compatibility acknowledgement.' }
    if ($Action -eq 'promote' -and !$ApproveProduction) { throw 'Production promotion requires explicit approval.' }
    if ($ReleaseId -notmatch '^[a-f0-9]{32}$' -or $SshSession -notmatch '^[a-zA-Z0-9_.-]+$') { throw 'Invalid release ID or PuTTY session.' }
    $session = Get-ItemProperty -LiteralPath "HKCU:\Software\SimonTatham\PuTTY\Sessions\$SshSession"
    $transferHost = [string]$session.HostName
    if ($transferHost -notmatch '^[a-zA-Z0-9._@-]+$') { throw 'Saved PuTTY session has an unsupported transfer host.' }
    & plink -batch -load $SshSession -ssh "umask 077; mkdir -p `$HOME/ospos-toolkit-incoming; mkdir `$HOME/ospos-toolkit-incoming/$ReleaseId" *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Could not create private plan staging directory.' }
    $remoteCreated = $true
    & pscp -batch -load $SshSession (Join-Path $PSScriptRoot 'compose-image.py') (Join-Path $PSScriptRoot 'compose-check.py') "$($transferHost):ospos-toolkit-incoming/$ReleaseId/" *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Could not transfer plan helpers.' }
    if ($Action -eq 'promote') {
        & pscp -q -batch -load $SshSession (Join-Path $PSScriptRoot 'backup-store.sh') (Join-Path $PSScriptRoot 'promote.sh') (Join-Path $PSScriptRoot 'promotion-plan.sh') (Join-Path $PSScriptRoot 'smoke-store.sh') "$($transferHost):ospos-toolkit-incoming/$ReleaseId/" *>> $log
        if ($LASTEXITCODE -ne 0) { throw 'Could not transfer the store backup helper.' }
        $script = Get-Content -Raw (Join-Path $PSScriptRoot 'promote.sh')
        $backupHelper = Get-Content -Raw (Join-Path $PSScriptRoot 'backup-store.sh')
        $imageHelper = Get-Content -Raw (Join-Path $PSScriptRoot 'compose-image.py')
        $checkHelper = Get-Content -Raw (Join-Path $PSScriptRoot 'compose-check.py')
        $planHelper = Get-Content -Raw (Join-Path $PSScriptRoot 'promotion-plan.sh')
        $smokeHelper = Get-Content -Raw (Join-Path $PSScriptRoot 'smoke-store.sh')
        $normalized = $script.Replace("`r", "") + "`n--backup--`n" + $backupHelper.Replace("`r", "") + "`n--compose-image--`n" + $imageHelper.Replace("`r", "") + "`n--compose-check--`n" + $checkHelper.Replace("`r", "") + "`n--plan--`n" + $planHelper.Replace("`r", "") + "`n--smoke--`n" + $smokeHelper.Replace("`r", "")
        $scriptHash = [Convert]::ToHexString([Security.Cryptography.SHA256]::HashData([Text.Encoding]::UTF8.GetBytes($normalized))).ToLowerInvariant()
        $verifyCode = 'import hashlib,pathlib,sys; p=pathlib.Path(sys.argv[1]); names=["promote.sh","backup-store.sh","compose-image.py","compose-check.py","promotion-plan.sh","smoke-store.sh"]; separators=[b"\n--backup--\n",b"\n--compose-image--\n",b"\n--compose-check--\n",b"\n--plan--\n",b"\n--smoke--\n"]; parts=[(p/n).read_bytes().replace(b"\r",b"") for n in names]; data=parts[0]; exec("for sep,part in zip(separators,parts[1:]):\n data+=sep+part"); ok=hashlib.sha256(data).hexdigest()==sys.argv[2]; (p/"promote-run.sh").write_bytes(parts[0]) if ok else None; (p/"backup-store.sh").write_bytes(parts[1]) if ok else None; sys.exit(0 if ok else 1)'
        $encodedVerify = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($verifyCode))
        $compatibility = if ($AcknowledgeCompatibility) { 'acknowledged' } else { 'not-acknowledged' }
        $remoteCommand = "python3 -c `"import base64;exec(base64.b64decode('$encodedVerify'))`" `$HOME/ospos-toolkit-incoming/$ReleaseId $scriptHash && bash `$HOME/ospos-toolkit-incoming/$ReleaseId/promote-run.sh nandana-stores $ReleaseId `$HOME/ospos-toolkit-incoming/$ReleaseId $scriptHash approved $compatibility"
    } elseif ($Action -eq 'promotion-plan') {
        $script = Get-Content -Raw (Join-Path $PSScriptRoot 'promotion-plan.sh')
        $remoteCommand = "tr -d '\r' | bash -s -- $ReleaseId `$HOME/ospos-toolkit-incoming/$ReleaseId"
    } elseif ($Action -in @('release', 'rollback')) {
        & pscp -q -batch -load $SshSession (Join-Path $PSScriptRoot 'server.sh') "$($transferHost):ospos-toolkit-incoming/$ReleaseId/" *>> $log
        if ($LASTEXITCODE -ne 0) { throw 'Could not transfer the test cutover script.' }
        $script = Get-Content -Raw (Join-Path $PSScriptRoot 'server.sh')
        $imageHelper = Get-Content -Raw (Join-Path $PSScriptRoot 'compose-image.py')
        $checkHelper = Get-Content -Raw (Join-Path $PSScriptRoot 'compose-check.py')
        $normalized = $script.Replace("`r", "") + "`n--compose-image--`n" + $imageHelper.Replace("`r", "") + "`n--compose-check--`n" + $checkHelper.Replace("`r", "")
        $scriptHash = [Convert]::ToHexString([Security.Cryptography.SHA256]::HashData([Text.Encoding]::UTF8.GetBytes($normalized))).ToLowerInvariant()
        $verifyTestCode = 'import hashlib,pathlib,sys; p=pathlib.Path(sys.argv[1]); names=["server.sh","compose-image.py","compose-check.py"]; separators=[b"\n--compose-image--\n",b"\n--compose-check--\n"]; parts=[(p/n).read_bytes().replace(b"\r",b"") for n in names]; data=parts[0]; exec("for sep,part in zip(separators,parts[1:]):\n data+=sep+part"); ok=hashlib.sha256(data).hexdigest()==sys.argv[2]; (p/"server-run.sh").write_bytes(parts[0]) if ok else None; sys.exit(0 if ok else 1)'
        $encodedTestVerify = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($verifyTestCode))
        $remoteCommand = "python3 -c `"import base64;exec(base64.b64decode('$encodedTestVerify'))`" `$HOME/ospos-toolkit-incoming/$ReleaseId $scriptHash && bash `$HOME/ospos-toolkit-incoming/$ReleaseId/server-run.sh $Action test $ReleaseId `$HOME/ospos-toolkit-incoming/$ReleaseId $scriptHash"
        if ($Action -eq 'rollback') { $remoteCommand += ' acknowledged' }
    } else {
        $script = Get-Content -Raw (Join-Path $PSScriptRoot 'plan.sh')
        $remoteCommand = "tr -d '\r' | bash -s -- $ReleaseId `$HOME/ospos-toolkit-incoming/$ReleaseId"
    }
    if ($Action -in @('release', 'rollback', 'promote')) {
        & plink -batch -load $SshSession -ssh $remoteCommand *>> $log
    } else {
        $script | & plink -batch -load $SshSession -ssh $remoteCommand *>> $log
    }
    if ($LASTEXITCODE -ne 0) { throw "$Action failed; inspect the detailed log for recovery instructions." }
    Get-Content $log | Select-String -Pattern '^Test cutover plan verified:|^Nandana promotion plan verified:|^Test (release|rollback) deployed:|^Store promote deployed:|^Cutover backup:' | ForEach-Object { $_.Line }
    $exitCode = 0
} catch {
    [Console]::Error.WriteLine("$($_.Exception.Message) See $log")
} finally {
    if ($remoteCreated) {
        & plink -batch -load $SshSession -ssh "rm -f `$HOME/ospos-toolkit-incoming/$ReleaseId/compose-image.py `$HOME/ospos-toolkit-incoming/$ReleaseId/compose-check.py `$HOME/ospos-toolkit-incoming/$ReleaseId/backup-store.sh `$HOME/ospos-toolkit-incoming/$ReleaseId/promote.sh `$HOME/ospos-toolkit-incoming/$ReleaseId/promote-run.sh `$HOME/ospos-toolkit-incoming/$ReleaseId/promotion-plan.sh `$HOME/ospos-toolkit-incoming/$ReleaseId/smoke-store.sh `$HOME/ospos-toolkit-incoming/$ReleaseId/server.sh `$HOME/ospos-toolkit-incoming/$ReleaseId/server-run.sh; rmdir `$HOME/ospos-toolkit-incoming/$ReleaseId" *>> $log
        if ($LASTEXITCODE -ne 0) { $exitCode = 1; [Console]::Error.WriteLine("Remove plan staging directory ospos-toolkit-incoming/$ReleaseId manually.") }
    }
    $timer.Stop()
    $record = [pscustomobject]@{ timestamp = (Get-Date).ToUniversalTime().ToString('o'); command = $Action; seconds = [math]::Round($timer.Elapsed.TotalSeconds, 3); logBytes = (Get-Item $log).Length; exitCode = $exitCode }
    $record | ConvertTo-Json -Compress | Add-Content -LiteralPath (Join-Path $logDir 'metrics.jsonl')
    if ($exitCode -eq 0) { Write-Host "$Action completed in $($record.seconds)s. Log: $log" }
}
exit $exitCode












