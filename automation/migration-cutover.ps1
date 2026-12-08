[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][ValidateSet('test', 'nandana-stores')][string]$Target,
    [Parameter(Mandatory = $true)][string]$ReleaseId,
    [switch]$AcknowledgeMigration,
    [switch]$AcknowledgeCompatibility,
    [switch]$ApproveProduction,
    [string]$SshSession = 'instance-20260828-2220'
)
$ErrorActionPreference = 'Stop'
$logDir = Join-Path $PSScriptRoot 'logs'
New-Item -ItemType Directory -Force $logDir | Out-Null
$log = Join-Path $logDir ("migration-cutover-$([guid]::NewGuid().ToString('N')).log")
[IO.File]::WriteAllText($log, [string]::Empty)
$remoteCreated = $false
$names = @('migration-cutover.sh', 'server.sh', 'backup-store.sh', 'compose-image.py', 'compose-check.py', 'migration_status.py', 'release_manifest.py', 'rehearse-migration.sh', 'uploads_fingerprint.py', 'schema-objects.sh', 'migration-plan.sh', 'candidate_build.py')
try {
    if (!$AcknowledgeMigration) { throw 'Migration cutover requires explicit acknowledgement of the migration and recovery plan.' }
    if ($Target -eq 'nandana-stores' -and !$ApproveProduction) { throw 'Nandana cutover requires explicit production approval.' }
    if ($ReleaseId -notmatch '^[a-f0-9]{32}$' -or $SshSession -notmatch '^[a-zA-Z0-9_.-]+$') { throw 'Invalid release ID or SSH session.' }
    $session = Get-ItemProperty -LiteralPath "HKCU:\Software\SimonTatham\PuTTY\Sessions\$SshSession"
    $hostName = [string]$session.HostName
    if ($hostName -notmatch '^[a-zA-Z0-9._@-]+$') { throw 'Unsupported transfer host.' }
    $bundle = ''
    foreach ($name in $names) { $bundle += $name + "`n" + (Get-Content -Raw (Join-Path $PSScriptRoot $name)).Replace("`r", '') + "`n" }
    $hash = [Convert]::ToHexString([Security.Cryptography.SHA256]::HashData([Text.Encoding]::UTF8.GetBytes($bundle))).ToLowerInvariant()
    & plink -batch -load $SshSession -ssh "umask 077; mkdir -p `$HOME/ospos-toolkit-incoming; mkdir `$HOME/ospos-toolkit-incoming/$ReleaseId" *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Cannot create private cutover staging directory.' }
    $remoteCreated = $true
    $paths = @($names | ForEach-Object { Join-Path $PSScriptRoot $_ })
    & pscp -q -batch -load $SshSession @paths "$($hostName):ospos-toolkit-incoming/$ReleaseId/" *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Cannot transfer cutover bundle.' }
    $verifyCode = @'
import hashlib,pathlib,sys
p=pathlib.Path(sys.argv[1])
names=['migration-cutover.sh','server.sh','backup-store.sh','compose-image.py','compose-check.py','migration_status.py','release_manifest.py','rehearse-migration.sh','uploads_fingerprint.py','schema-objects.sh','migration-plan.sh','candidate_build.py']
parts=[(p/n).read_bytes().replace(b'\r',b'') for n in names]
data=b''.join(n.encode()+b'\n'+part+b'\n' for n,part in zip(names,parts))
if hashlib.sha256(data).hexdigest()!=sys.argv[2]: raise SystemExit('Cutover bundle differs from local files')
for n,part in zip(names,parts): (p/n).write_bytes(part)
'@
    $encoded = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($verifyCode))
    $remote = "`$HOME/ospos-toolkit-incoming/$ReleaseId"
    $approval = if ($ApproveProduction) { 'approved' } else { 'not-approved' }
    $compatibility = if ($AcknowledgeCompatibility) { 'acknowledged' } else { 'not-acknowledged' }
    Write-Host "The $Target application may stop while its migration and backup are checked."
    & plink -batch -load $SshSession -ssh "python3 -c `"import base64;exec(base64.b64decode('$encoded'))`" $remote $hash && bash $remote/migration-cutover.sh $Target $ReleaseId $remote $hash $approval $compatibility acknowledged" *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Migration cutover failed; inspect the private log and recovery instructions.' }
    Get-Content $log | Select-String '^Migration cutover completed|^Cutover backup:' | ForEach-Object { $_.Line }
} catch {
    [Console]::Error.WriteLine("$($_.Exception.Message) See $log")
    exit 1
} finally {
    if ($remoteCreated) {
        $files = @($names | ForEach-Object { "`$HOME/ospos-toolkit-incoming/$ReleaseId/$_" }) -join ' '
        & plink -batch -load $SshSession -ssh "rm -f $files; rmdir `$HOME/ospos-toolkit-incoming/$ReleaseId" *>> $log
    }
}

