[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][string]$TestSnapshot,
    [string]$SshSession = 'instance-20260828-2220'
)
$ErrorActionPreference = 'Stop'
$logDir = Join-Path $PSScriptRoot 'logs'
New-Item -ItemType Directory -Force $logDir | Out-Null
$log = Join-Path $logDir ("migration-enable-$([guid]::NewGuid().ToString('N')).log")
[IO.File]::WriteAllText($log, [string]::Empty)
$stageId = 'migration-enable-' + [guid]::NewGuid().ToString('N')
$remoteCreated = $false
$bundleNames = @('migration-cutover.sh', 'server.sh', 'backup-store.sh', 'compose-image.py', 'compose-check.py', 'migration_status.py', 'release_manifest.py', 'rehearse-migration.sh', 'uploads_fingerprint.py', 'schema-objects.sh', 'migration-plan.sh', 'candidate_build.py')
$fixtureNames = @('migration-fixture.sh', 'migration-cutover-fixture.sh', 'migration-store-cutover-fixture.sh', 'schema-objects-test.sh')
try {
    if ($TestSnapshot -notmatch '^/home/ubuntu/ospos-toolkit-backups/test-[A-Za-z0-9-]+$' -or $SshSession -notmatch '^[a-zA-Z0-9_.-]+$') { throw 'Invalid test snapshot or SSH session.' }
    $session = Get-ItemProperty -LiteralPath "HKCU:\Software\SimonTatham\PuTTY\Sessions\$SshSession"
    $hostName = [string]$session.HostName
    if ($hostName -notmatch '^[a-zA-Z0-9._@-]+$') { throw 'Unsupported transfer host.' }
    $bundle = ''
    foreach ($name in $bundleNames) { $bundle += $name + "`n" + (Get-Content -Raw (Join-Path $PSScriptRoot $name)).Replace("`r", '') + "`n" }
    $hash = [Convert]::ToHexString([Security.Cryptography.SHA256]::HashData([Text.Encoding]::UTF8.GetBytes($bundle))).ToLowerInvariant()
    $fixtureBundle = ''
    foreach ($name in $fixtureNames) { $fixtureBundle += $name + "`n" + (Get-Content -Raw (Join-Path (Join-Path $PSScriptRoot 'tests') $name)).Replace("`r", '') + "`n" }
    $fixtureHash = [Convert]::ToHexString([Security.Cryptography.SHA256]::HashData([Text.Encoding]::UTF8.GetBytes($fixtureBundle))).ToLowerInvariant()
    & plink -batch -load $SshSession -ssh "umask 077; mkdir -p `$HOME/ospos-toolkit-incoming; mkdir `$HOME/ospos-toolkit-incoming/$stageId" *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Cannot create private fixture staging directory.' }
    $remoteCreated = $true
    $paths = @($bundleNames | ForEach-Object { Join-Path $PSScriptRoot $_ })
    $paths += @($fixtureNames | ForEach-Object { Join-Path (Join-Path $PSScriptRoot 'tests') $_ })
    & pscp -q -batch -load $SshSession @paths "$($hostName):ospos-toolkit-incoming/$stageId/" *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Cannot transfer fixture bundle.' }
    $remote = "`$HOME/ospos-toolkit-incoming/$stageId"
    $verifyCode = @'
import hashlib,pathlib,sys
p=pathlib.Path(sys.argv[1])
names=['migration-cutover.sh','server.sh','backup-store.sh','compose-image.py','compose-check.py','migration_status.py','release_manifest.py','rehearse-migration.sh','uploads_fingerprint.py','schema-objects.sh','migration-plan.sh','candidate_build.py']
parts=[(p/n).read_bytes().replace(b'\r',b'') for n in names]
data=b''.join(n.encode()+b'\n'+part+b'\n' for n,part in zip(names,parts))
if hashlib.sha256(data).hexdigest()!=sys.argv[2]: raise SystemExit('Fixture bundle differs from local files')
fixtures=['migration-fixture.sh','migration-cutover-fixture.sh','migration-store-cutover-fixture.sh','schema-objects-test.sh']
fixture_parts=[(p/n).read_bytes().replace(b'\r',b'') for n in fixtures]
fixture_data=b''.join(n.encode()+b'\n'+part+b'\n' for n,part in zip(fixtures,fixture_parts))
if hashlib.sha256(fixture_data).hexdigest()!=sys.argv[3]: raise SystemExit('Fixture tests differ from local files')
for n,part in zip(names,parts): (p/n).write_bytes(part)
'@
    $encoded = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($verifyCode))
    & plink -batch -load $SshSession -ssh "python3 -c `"import base64;exec(base64.b64decode('$encoded'))`" $remote $hash $fixtureHash" *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Transferred bundle verification failed.' }
    Write-Host 'Running isolated database object guards...'
    & plink -batch -load $SshSession -ssh "db_image=`$(docker inspect -f '{{.Image}}' stable-test-db) && tr -d '\r' < $remote/schema-objects-test.sh | SCHEMA_OBJECTS_HELPER=$remote/schema-objects.sh TEST_DB_IMAGE=`$db_image bash -s" *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Isolated database object guard fixture failed.' }
    $runs = @(
        @('migration-fixture.sh','success'), @('migration-fixture.sh','mutate'), @('migration-fixture.sh','schema'),
        @('migration-cutover-fixture.sh','success'), @('migration-cutover-fixture.sh','before-migration'),
        @('migration-cutover-fixture.sh','after-isolation'), @('migration-cutover-fixture.sh','after-migration'), @('migration-cutover-fixture.sh','after-start'),
        @('migration-store-cutover-fixture.sh','success'), @('migration-store-cutover-fixture.sh','after-isolation'), @('migration-store-cutover-fixture.sh','after-migration')
    )
    foreach ($run in $runs) {
        Write-Host "Running isolated $($run[0]) $($run[1])..."
        & plink -batch -load $SshSession -ssh "tr -d '\r' < $remote/$($run[0]) | bash -s -- $TestSnapshot $remote $($run[1])" *>> $log
        if ($LASTEXITCODE -ne 0) { throw "Isolated fixture failed: $($run[0]) $($run[1])." }
    }
    $enableCode = @'
import hashlib,os,pathlib,sys
p=pathlib.Path(sys.argv[1])
names=['migration-cutover.sh','server.sh','backup-store.sh','compose-image.py','compose-check.py','migration_status.py','release_manifest.py','rehearse-migration.sh','uploads_fingerprint.py','schema-objects.sh','migration-plan.sh','candidate_build.py']
parts=[(p/n).read_bytes().replace(b'\r',b'') for n in names]
data=b''.join(n.encode()+b'\n'+part+b'\n' for n,part in zip(names,parts))
actual=hashlib.sha256(data).hexdigest()
if actual!=sys.argv[2]: raise SystemExit('Rehearsed bundle changed')
target=pathlib.Path.home()/'ospos-toolkit-releases/.migration-cutover-enabled'
temporary=target.with_name('.migration-cutover-enabled-new')
temporary.write_text(actual+'\n'); os.chmod(temporary,0o600); os.replace(temporary,target)
print('Migration cutover bundle enabled:',actual)
'@
    $encodedEnable = [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($enableCode))
    & plink -batch -load $SshSession -ssh "python3 -c `"import base64;exec(base64.b64decode('$encodedEnable'))`" $remote $hash" *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Could not enable rehearsed bundle.' }
    Get-Content $log | Select-String '^Migration cutover bundle enabled:' | ForEach-Object { $_.Line }
} catch {
    [Console]::Error.WriteLine("$($_.Exception.Message) See $log")
    exit 1
} finally {
    if ($remoteCreated) {
        $files = @(($bundleNames + $fixtureNames) | ForEach-Object { "`$HOME/ospos-toolkit-incoming/$stageId/$_" }) -join ' '
        & plink -batch -load $SshSession -ssh "rm -f $files; rmdir `$HOME/ospos-toolkit-incoming/$stageId" *>> $log
    }
}

