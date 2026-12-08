[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][string]$TestSnapshot,
    [string]$SshSession = 'instance-20260828-2220'
)
$ErrorActionPreference = 'Stop'
$logDir = Join-Path $PSScriptRoot 'logs'
New-Item -ItemType Directory -Force $logDir | Out-Null
$log = Join-Path $logDir ("release-enable-$([guid]::NewGuid().ToString('N')).log")
[IO.File]::WriteAllText($log, [string]::Empty)
$stageId = 'release-enable-' + [guid]::NewGuid().ToString('N')
$remoteCreated = $false
# Same files and separators as plan.ps1 uses for the release script hash.
$bundleNames = @('server.sh', 'compose-image.py', 'compose-check.py')
$fixtureName = 'cutover-fixture.sh'
try {
    if ($TestSnapshot -notmatch '^/home/ubuntu/ospos-toolkit-backups/test-[A-Za-z0-9-]+$' -or $SshSession -notmatch '^[a-zA-Z0-9_.-]+$') { throw 'Invalid test snapshot or SSH session.' }
    $session = Get-ItemProperty -LiteralPath "HKCU:\Software\SimonTatham\PuTTY\Sessions\$SshSession"
    $hostName = [string]$session.HostName
    if ($hostName -notmatch '^[a-zA-Z0-9._@-]+$') { throw 'Unsupported transfer host.' }
    $parts = @($bundleNames | ForEach-Object { (Get-Content -Raw (Join-Path $PSScriptRoot $_)).Replace("`r", '') })
    $normalized = $parts[0] + "`n--compose-image--`n" + $parts[1] + "`n--compose-check--`n" + $parts[2]
    $hash = [Convert]::ToHexString([Security.Cryptography.SHA256]::HashData([Text.Encoding]::UTF8.GetBytes($normalized))).ToLowerInvariant()
    $fixturePath = Join-Path (Join-Path $PSScriptRoot 'tests') $fixtureName
    $fixtureHash = [Convert]::ToHexString([Security.Cryptography.SHA256]::HashData([Text.Encoding]::UTF8.GetBytes((Get-Content -Raw $fixturePath).Replace("`r", '')))).ToLowerInvariant()
    & plink -batch -load $SshSession -ssh "umask 077; mkdir -p `$HOME/ospos-toolkit-incoming; mkdir `$HOME/ospos-toolkit-incoming/$stageId" *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Cannot create private fixture staging directory.' }
    $remoteCreated = $true
    $paths = @($bundleNames | ForEach-Object { Join-Path $PSScriptRoot $_ }) + @($fixturePath)
    & pscp -q -batch -load $SshSession @paths "$($hostName):ospos-toolkit-incoming/$stageId/" *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Cannot transfer release bundle.' }
    $remote = "`$HOME/ospos-toolkit-incoming/$stageId"
    $hashCode = @'
import hashlib,pathlib,sys
p=pathlib.Path(sys.argv[1])
parts=[(p/n).read_bytes().replace(b'\r',b'') for n in ['server.sh','compose-image.py','compose-check.py']]
def bundle_hash(): return hashlib.sha256(parts[0]+b'\n--compose-image--\n'+parts[1]+b'\n--compose-check--\n'+parts[2]).hexdigest()
'@
    $verifyCode = $hashCode + "`n" + @'
if bundle_hash()!=sys.argv[2]: raise SystemExit('Release bundle differs from local files')
fixture=(p/'cutover-fixture.sh').read_bytes().replace(b'\r',b'')
if hashlib.sha256(fixture).hexdigest()!=sys.argv[3]: raise SystemExit('Cutover fixture differs from local file')
for n,part in zip(['server.sh','compose-image.py','compose-check.py'],parts): (p/n).write_bytes(part)
(p/'cutover-fixture.sh').write_bytes(fixture)
'@
    $encoded = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($verifyCode))
    & plink -batch -load $SshSession -ssh "python3 -c `"import base64;exec(base64.b64decode('$encoded'))`" $remote $hash $fixtureHash" *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Transferred bundle verification failed.' }
    foreach ($mode in @('success', 'before-backup', 'after-compose', 'failed-smoke', 'rollback', 'rollback-schema')) {
        Write-Host "Running isolated $fixtureName $mode..."
        & plink -batch -load $SshSession -ssh "bash $remote/$fixtureName $TestSnapshot $remote $mode" *>> $log
        if ($LASTEXITCODE -ne 0) { throw "Isolated cutover fixture failed: $mode." }
    }
    $enableCode = $hashCode + "`n" + @'
import os
actual=bundle_hash()
if actual!=sys.argv[2]: raise SystemExit('Rehearsed bundle changed')
target=pathlib.Path.home()/'ospos-toolkit-releases/.test-cutover-enabled'
temporary=target.with_name('.test-cutover-enabled-new')
temporary.write_text(actual+'\n'); os.chmod(temporary,0o600); os.replace(temporary,target)
print('Test release script enabled:',actual)
'@
    $encodedEnable = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($enableCode))
    & plink -batch -load $SshSession -ssh "python3 -c `"import base64;exec(base64.b64decode('$encodedEnable'))`" $remote $hash" *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Could not enable the rehearsed release script.' }
    Get-Content $log | Select-String '^Test release script enabled:' | ForEach-Object { $_.Line }
} catch {
    [Console]::Error.WriteLine("$($_.Exception.Message) See $log")
    exit 1
} finally {
    if ($remoteCreated) {
        $files = @(($bundleNames + @($fixtureName)) | ForEach-Object { "`$HOME/ospos-toolkit-incoming/$stageId/$_" }) -join ' '
        & plink -batch -load $SshSession -ssh "rm -f $files; rmdir `$HOME/ospos-toolkit-incoming/$stageId" *>> $log
    }
}
