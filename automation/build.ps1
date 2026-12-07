[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][string]$BaseRef,
    [Parameter(Mandatory = $true)][string]$SourceRef,
    [string[]]$File = @(),
    [string]$SshSession = 'instance-20260828-2220'
)
$ErrorActionPreference = 'Stop'
Set-Location (Split-Path -Parent $PSScriptRoot)
$logDir = Join-Path $PSScriptRoot 'logs'
New-Item -ItemType Directory -Force $logDir | Out-Null
$token = [guid]::NewGuid().ToString('N')
$archive = Join-Path $logDir "$token.tar"
$manifest = Join-Path $logDir "$token.manifest"
$log = Join-Path $logDir "$token-build.log"
$timer = [Diagnostics.Stopwatch]::StartNew()
$exitCode = 1
$remoteCreated = $false
try {
    if ($SshSession -notmatch '^[a-zA-Z0-9_.-]+$') { throw 'Invalid PuTTY session name.' }
    foreach ($ref in @($BaseRef, $SourceRef)) {
        if ($ref -notmatch '^[a-zA-Z0-9][a-zA-Z0-9._/-]*$' -or $ref.Contains('..')) { throw 'Invalid Git ref.' }
    }
    $baseCommit = @(& git rev-parse --verify "$BaseRef^{commit}" 2>> $log)
    if ($LASTEXITCODE -ne 0 -or $baseCommit.Count -ne 1 -or $baseCommit[0] -notmatch '^[a-f0-9]{40}$') { throw 'Cannot resolve base commit.' }
    $sourceCommit = @(& git rev-parse --verify "$SourceRef^{commit}" 2>> $log)
    if ($LASTEXITCODE -ne 0 -or $sourceCommit.Count -ne 1 -or $sourceCommit[0] -notmatch '^[a-f0-9]{40}$') { throw 'Cannot resolve source commit.' }
    $changed = @(& git diff --name-only --no-renames $baseCommit[0] $sourceCommit[0] -- 2>> $log)
    if ($LASTEXITCODE -ne 0) { throw 'Cannot inspect the complete source change set.' }
    $runtimePaths = [Collections.Generic.HashSet[string]]::new([StringComparer]::Ordinal)
    foreach ($changedPath in $changed) {
        if ($changedPath -match '^(tests/|docs/|\.github/|automation/)' -or $changedPath -match '(^|/)AGENTS\.md$|(^|/)CLAUDE\.md$|\.md$') { continue }
        if ($changedPath -notmatch '^app/[a-zA-Z0-9_./-]+\.php$' -or $changedPath.Contains('..') -or $changedPath.StartsWith('app/Database/Migrations/')) {
            throw "Unsupported runtime change: $changedPath. A reviewed full build and migration plan are required."
        }
        [void]$runtimePaths.Add($changedPath)
    }
    $paths = if ($File.Count -eq 0) { @($runtimePaths | Sort-Object) } else { @($File | Sort-Object -Unique) }
    if (!$paths.Count) { throw 'Select at least one application file.' }
    $selectedPaths = [Collections.Generic.HashSet[string]]::new([StringComparer]::Ordinal)
    foreach ($selectedPath in $paths) { [void]$selectedPaths.Add($selectedPath) }
    if (!$selectedPaths.SetEquals($runtimePaths)) { throw 'Selected files must include every supported runtime change between the two commits.' }
    $lines = @()
    foreach ($path in $paths) {
        if ($path -notmatch '^app/[a-zA-Z0-9_./-]+$' -or $path.Contains('..') -or $path.StartsWith('app/Database/Migrations/') -or !$path.EndsWith('.php')) { throw "Unsupported path: $path" }
        foreach ($commit in @($baseCommit[0], $sourceCommit[0])) {
            $entry = @(& git ls-tree $commit -- $path 2>> $log)
            if ($LASTEXITCODE -ne 0 -or $entry.Count -ne 1 -or $entry[0] -notmatch '^100644 blob [a-f0-9]{40}\t') { throw "Both commits must contain a regular file at $path." }
        }
        $oldHash = @(& git rev-parse --verify "$($baseCommit[0]):$path" 2>> $log)
        $newHash = @(& git rev-parse --verify "$($sourceCommit[0]):$path" 2>> $log)
        if ($oldHash[0] -eq $newHash[0]) { throw "Selected file has no change: $path" }
        $lines += "$($oldHash[0]) $($newHash[0]) $path"
    }
    [IO.File]::WriteAllText($manifest, (($lines -join "`n") + "`n"), [Text.UTF8Encoding]::new($false))
    & git archive --format=tar "--output=$archive" $sourceCommit[0] -- @paths 2>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Could not create source archive.' }
    $remote = "`$HOME/ospos-toolkit-incoming/$token"
    & plink -batch -load $SshSession -ssh "umask 077; mkdir -p `$HOME/ospos-toolkit-incoming; mkdir $remote" *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Could not create private server staging directory.' }
    $remoteCreated = $true
    $sessionConfig = Get-ItemProperty -LiteralPath "HKCU:\Software\SimonTatham\PuTTY\Sessions\$SshSession"
    $transferHost = [string]$sessionConfig.HostName
    if ($transferHost -notmatch '^[a-zA-Z0-9._@-]+$') { throw 'Saved PuTTY session has an unsupported transfer host.' }
    & pscp -batch -load $SshSession $archive $manifest "$($transferHost):ospos-toolkit-incoming/$token/" *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Could not transfer candidate files.' }
    $serverScript = Get-Content -Raw (Join-Path $PSScriptRoot 'server.sh')
    $serverScript | & plink -batch -load $SshSession -ssh "tr -d '\r' | bash -s -- build test $token $($baseCommit[0]) $($sourceCommit[0])" *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Candidate build failed.' }
    Get-Content $log | Select-String -Pattern '^Candidate image:|^Release record:' | ForEach-Object { $_.Line }
    $exitCode = 0
} catch {
    [Console]::Error.WriteLine("$($_.Exception.Message) See $log")
} finally {
    if ($remoteCreated) {
        & plink -batch -load $SshSession -ssh "rm -f `$HOME/ospos-toolkit-incoming/$token/$token.tar `$HOME/ospos-toolkit-incoming/$token/$token.manifest; rmdir `$HOME/ospos-toolkit-incoming/$token" *>> $log
        if ($LASTEXITCODE -ne 0) { [Console]::Error.WriteLine("Remove server staging directory ospos-toolkit-incoming/$token manually."); $exitCode = 1 }
    }
    Remove-Item -LiteralPath $archive, $manifest -Force -ErrorAction SilentlyContinue
    $timer.Stop()
    $record = [pscustomobject]@{ timestamp = (Get-Date).ToUniversalTime().ToString('o'); command = 'build'; seconds = [math]::Round($timer.Elapsed.TotalSeconds, 3); logBytes = if (Test-Path $log) { (Get-Item $log).Length } else { 0 }; exitCode = $exitCode }
    $record | ConvertTo-Json -Compress | Add-Content -LiteralPath (Join-Path $logDir 'metrics.jsonl')
    if ($exitCode -eq 0) { Write-Host "Candidate built in $($record.seconds)s. It is not smoke-tested or approved for deployment. Log: $log" }
}
exit $exitCode





