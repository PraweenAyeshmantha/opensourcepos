[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][string]$BaseRef,
    [Parameter(Mandatory = $true)][string]$SourceRef,
    [string]$SshSession = 'instance-20260828-2220'
)
$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
Set-Location $root
$logDir = Join-Path $PSScriptRoot 'logs'
New-Item -ItemType Directory -Force $logDir | Out-Null
$id = [guid]::NewGuid().ToString('N')
$archive = Join-Path $logDir "$id.tar"
$manifestFile = Join-Path $logDir "$id.json"
$log = Join-Path $logDir "$id-migration-build.log"
[IO.File]::WriteAllText($log, [string]::Empty)
$remoteCreated = $false
try {
    if ($SshSession -notmatch '^[a-zA-Z0-9_.-]+$') { throw 'Invalid SSH session.' }
    foreach ($ref in @($BaseRef, $SourceRef)) {
        if ($ref -notmatch '^[a-zA-Z0-9][a-zA-Z0-9._/-]*$' -or $ref.Contains('..')) { throw 'Invalid Git reference.' }
    }
    $base = @(& git rev-parse --verify "$BaseRef^{commit}" 2>> $log)
    if ($LASTEXITCODE -ne 0 -or $base.Count -ne 1 -or $base[0] -notmatch '^[a-f0-9]{40}$') { throw 'Cannot resolve base commit.' }
    $source = @(& git rev-parse --verify "$SourceRef^{commit}" 2>> $log)
    if ($LASTEXITCODE -ne 0 -or $source.Count -ne 1 -or $source[0] -notmatch '^[a-f0-9]{40}$') { throw 'Cannot resolve candidate commit.' }
    $head = @(& git rev-parse --verify 'HEAD^{commit}' 2>> $log)
    $dirty = @(& git status --porcelain --untracked-files=all 2>> $log)
    if ($LASTEXITCODE -ne 0 -or $head.Count -ne 1 -or $head[0] -ne $source[0] -or $dirty.Count -ne 0) { throw 'Candidate worktree must be clean and checked out at the source commit.' }
    $paths = @(& git diff --name-only --no-renames $base[0] $source[0] -- 2>> $log)
    if ($LASTEXITCODE -ne 0) { throw 'Cannot inspect changed paths.' }
    $changes = @()
    foreach ($path in $paths) {
        if ($path -notmatch '^[a-zA-Z0-9_./-]+$' -or $path.Contains('..') -or $path -match '(^|/)\.' -or $path.Contains('//')) { throw "Unsupported path: $path" }
        if ($path -match '^(tests/|docs/|automation/)' -or $path.EndsWith('.md')) { continue }
        $kind = if ($path -match '^app/Database/Migrations/.+\.php$') { 'migration' } elseif ($path -match '^app/.+\.php$') { 'application' } elseif ($path -match '^public/(js/.+\.js|css/.+\.css)$') { 'asset' } else { throw "Unsupported runtime path: $path" }
        $hashes = @()
        foreach ($commit in @($base[0], $source[0])) {
            $tree = @(& git ls-tree $commit -- $path 2>> $log)
            if ($LASTEXITCODE -ne 0 -or $tree.Count -gt 1) { throw "Cannot inspect Git tree: $path" }
            if ($tree.Count -eq 0) { $hashes += $null; continue }
            if ($tree[0] -notmatch '^100644 blob ([a-f0-9]{40})\t') { throw "Only regular files are supported: $path" }
            $hashes += $Matches[1]
        }
        if ($hashes[0] -eq $hashes[1]) { throw "No content change: $path" }
        if ($kind -eq 'migration' -and ($null -ne $hashes[0] -or $null -eq $hashes[1])) { throw 'Only new migrations are supported.' }
        $changes += [ordered]@{ path = $path; old = $hashes[0]; new = $hashes[1]; kind = $kind }
    }
    if ($changes.Count -eq 0) { throw 'No supported runtime changes.' }
    $manifest = [ordered]@{ base_commit = $base[0]; source_commit = $source[0]; changes = $changes }
    [IO.File]::WriteAllText($manifestFile, ($manifest | ConvertTo-Json -Depth 5 -Compress), [Text.UTF8Encoding]::new($false))
    $archivePaths = @($changes | Where-Object { $null -ne $_.new } | ForEach-Object { $_.path })
    if ($archivePaths.Count -eq 0) { throw 'A deletion-only release requires a separate review.' }
    # Archive raw blobs: Windows autocrlf would otherwise convert line endings and break the blob hash checks.
    & git -c core.autocrlf=false -c core.eol=lf archive --format=tar "--output=$archive" $source[0] -- @archivePaths 2>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Cannot create candidate archive.' }
    $session = Get-ItemProperty -LiteralPath "HKCU:\Software\SimonTatham\PuTTY\Sessions\$SshSession"
    $hostName = [string]$session.HostName
    if ($hostName -notmatch '^[a-zA-Z0-9._@-]+$') { throw 'Unsupported transfer host.' }
    & plink -batch -load $SshSession -ssh "umask 077; mkdir -p `$HOME/ospos-toolkit-incoming; mkdir `$HOME/ospos-toolkit-incoming/$id" *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Cannot create private staging directory.' }
    $remoteCreated = $true
    & pscp -q -batch -load $SshSession $archive $manifestFile (Join-Path $PSScriptRoot 'candidate_build.py') (Join-Path $PSScriptRoot 'release_manifest.py') "$($hostName):ospos-toolkit-incoming/$id/" *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Cannot transfer candidate files.' }
    $remote = "`$HOME/ospos-toolkit-incoming/$id"
    & plink -batch -load $SshSession -ssh "umask 077; mkdir -p `$HOME/ospos-toolkit-backups; PYTHONDONTWRITEBYTECODE=1 flock -n -E 75 `$HOME/ospos-toolkit-backups/.lock python3 $remote/candidate_build.py --manifest $remote/$id.json --archive $remote/$id.tar --releases `$HOME/ospos-toolkit-releases --token $id" *>> $log
    if ($LASTEXITCODE -eq 75) { throw 'Another toolkit operation (for example a backup) holds the server lock. Run toolkit commands one at a time and retry when it finishes.' }
    if ($LASTEXITCODE -ne 0) {
        $reason = @(Get-Content $log | Select-String '^Candidate build refused:' | ForEach-Object { $_.Line }) | Select-Object -Last 1
        throw "Candidate build failed. $reason".TrimEnd()
    }
    Get-Content $log | Select-String '^Candidate image:' | ForEach-Object { $_.Line }
    Write-Host "Release ID: $id. Candidate requires migration rehearsal and validation."
} catch {
    [Console]::Error.WriteLine("$($_.Exception.Message) See $log")
    exit 1
} finally {
    if ($remoteCreated) {
        & plink -batch -load $SshSession -ssh "rm -f `$HOME/ospos-toolkit-incoming/$id/$id.tar `$HOME/ospos-toolkit-incoming/$id/$id.json `$HOME/ospos-toolkit-incoming/$id/candidate_build.py `$HOME/ospos-toolkit-incoming/$id/release_manifest.py; rmdir `$HOME/ospos-toolkit-incoming/$id" *>> $log
    }
    Remove-Item -LiteralPath $archive, $manifestFile -Force -ErrorAction SilentlyContinue
}
