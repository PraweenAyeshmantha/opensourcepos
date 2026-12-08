[CmdletBinding()]
param(
    [Parameter(Position = 0, Mandatory = $true)]
    [ValidateSet('status', 'metrics', 'prepare', 'prepare-rollback', 'promotion-check', 'promotion-plan', 'validate', 'health', 'compare', 'build', 'build-migration', 'smoke', 'plan', 'migration-plan', 'migration-cutover', 'enable-migration', 'enable-release', 'preflight', 'backup', 'verify', 'rehearse', 'rehearse-migration', 'release', 'promote', 'rollback')]
    [string]$Command,
    [ValidateSet('quick', 'standard', 'full')]
    [string]$Profile = 'standard',
    [string[]]$TestFile = @(),
    [switch]$DockerTests,
    [switch]$SingleProcess,
    [switch]$AcknowledgeCompatibility,
    [switch]$AcknowledgeMigration,
    [switch]$ApproveProduction,
    [string]$RuntimeImage = 'ospos-separate-lines-test-runtime-gd:latest',
    [string]$DatabaseImage = 'mariadb:11.8',
    [string]$Base = 'origin/master',
    [string]$Target,
    [string]$HealthUrl,
    [string]$BackupPath,
    [string]$ReleaseId,
    [string]$SourceRef,
    [string]$BaseRef,
    [string[]]$File = @(),
    [datetime]$Since = [datetime]'1970-01-01',
    [string]$SshSession = 'instance-20260828-2220'
)
$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
Set-Location $root
$logDir = Join-Path $PSScriptRoot 'logs'
New-Item -ItemType Directory -Force $logDir | Out-Null
$log = Join-Path $logDir (('{0}-{1}.log' -f (Get-Date -Format 'yyyyMMdd-HHmmss-fff'), [guid]::NewGuid().ToString('N')))
[IO.File]::WriteAllText($log, [string]::Empty)
$timer = [System.Diagnostics.Stopwatch]::StartNew()
$exitCode = 0
function Invoke-Logged([string]$Executable, [string[]]$Arguments) {
    & $Executable @Arguments *>> $log
    if ($LASTEXITCODE -ne 0) { throw "$Executable failed (exit $LASTEXITCODE); see $log" }
}
try {
    switch ($Command) {
        'status' {
            Invoke-Logged 'git' @('status', '--short', '--branch')
            Get-Content $log
        }
        'prepare' {
            if (!$BaseRef -or !$SourceRef) { throw 'Supply -BaseRef and -SourceRef for the proposed release.' }
            foreach ($ref in @($BaseRef, $SourceRef)) {
                if ($ref -notmatch '^[a-zA-Z0-9][a-zA-Z0-9._/-]*$' -or $ref.Contains('..')) { throw 'Invalid Git ref.' }
            }
            $worktree = @(& git status --porcelain 2>> $log)
            if ($LASTEXITCODE -ne 0) { throw 'Could not check worktree status.' }
            if ($worktree.Count -gt 0) { throw 'Worktree has uncommitted or untracked changes; preserve and resolve them before release preparation.' }
            $baseCommit = @(& git rev-parse --verify "$BaseRef^{commit}" 2>> $log)
            if ($LASTEXITCODE -ne 0 -or $baseCommit.Count -ne 1) { throw 'Could not resolve base commit.' }
            $sourceCommit = @(& git rev-parse --verify "$SourceRef^{commit}" 2>> $log)
            if ($LASTEXITCODE -ne 0 -or $sourceCommit.Count -ne 1) { throw 'Could not resolve source commit.' }
            $files = @(& git diff --name-only $baseCommit[0] $sourceCommit[0] 2>> $log)
            if ($LASTEXITCODE -ne 0) { throw 'Could not inspect the commit difference.' }
            if ($files.Count -eq 0) { throw 'There are no changes between the selected commits.' }
            $files | Add-Content -LiteralPath $log
            $migrations = @($files | Where-Object { $_ -like 'app/Database/Migrations/*' })
            $sensitive = @($files | Where-Object { $_ -match '^app/(Controllers/(Sales|Items|Employees|Login)|Models/(Sale|Item|Employee)|Libraries/(Sale_lib|Tax_lib)|Config/(Database|Filters|Routes))' })
            $profile = if ($migrations.Count -gt 0 -or $sensitive.Count -gt 0) { 'full' } else { 'standard' }
            Write-Host "Release comparison: $($files.Count) changed file(s); suggested profile: $profile. See $log for paths."
            if ($migrations.Count -gt 0) { Write-Host 'Migration changes detected: isolated rehearsal and a reviewed recovery plan are required.' }
            Write-Host 'This check does not establish deployment readiness or production authorization.'
        }
        'metrics' {
            $metricsPath = Join-Path $logDir 'metrics.jsonl'
            if (!(Test-Path -LiteralPath $metricsPath)) { throw 'No toolkit metrics are available yet.' }
            $records = @(Get-Content -LiteralPath $metricsPath | ForEach-Object {
                try { $_ | ConvertFrom-Json -ErrorAction Stop } catch { throw 'Metrics file contains an invalid record.' }
            } | Where-Object { [datetime]$_.timestamp -ge $Since })
            if ($records.Count -eq 0) { throw 'No toolkit metrics exist for that period.' }
            $summary = @($records | Group-Object command | Sort-Object Name | ForEach-Object {
                [pscustomobject]@{
                    Command = $_.Name
                    Runs = $_.Count
                    Failed = @($_.Group | Where-Object { $_.exitCode -ne 0 }).Count
                    Seconds = [math]::Round(($_.Group | Measure-Object -Property seconds -Sum).Sum, 2)
                    LogBytes = ($_.Group | Measure-Object -Property logBytes -Sum).Sum
                }
            })
            $summary | Format-Table -AutoSize | Out-String | Tee-Object -FilePath $log | Write-Host
        }
        'health' {
            if (!$HealthUrl -and $Target -eq 'test') {
                if ($SshSession -notmatch '^[a-zA-Z0-9_.-]+$') { throw 'Invalid PuTTY session name.' }
                $serverScript = Get-Content -Raw (Join-Path $PSScriptRoot 'server.sh')
                $serverScript | & plink -batch -load $SshSession -ssh "tr -d '\r' | bash -s -- health test" *>> $log
                if ($LASTEXITCODE -ne 0) { throw "Test health check failed (exit $LASTEXITCODE); see $log" }
                Get-Content $log
                break
            }
            if (!$HealthUrl) { throw 'Supply -HealthUrl for the verified target login page.' }
            $uri = [uri]$HealthUrl
            if ($uri.Scheme -notin @('http', 'https') -or $uri.UserInfo -or $uri.Query -or $uri.Fragment) { throw 'Health URL must be an HTTP(S) URL without credentials, query, or fragment.' }
            $response = Invoke-WebRequest -Uri $uri -MaximumRedirection 3 -TimeoutSec 15 -UseBasicParsing
            if ($response.StatusCode -ne 200 -or $response.Content -notmatch '(?i)<html' -or $response.Content -notmatch '(?i)(login|sign.in)' -or $response.Content -match '(?i)(fatal error|uncaught exception)') { throw 'Login page smoke check failed.' }
        }
        { $_ -in @('preflight', 'backup', 'verify', 'rehearse') } {
            if ($SshSession -notmatch '^[a-zA-Z0-9_.-]+$') { throw 'Invalid PuTTY session name.' }
            $storeBackup = $Command -in @('backup', 'verify') -and $Target -eq 'nandana-stores'
            if ($Command -ne 'preflight' -and $Target -ne 'test' -and !$storeBackup) { throw 'This target has no verified backup configuration.' }
            $serverFile = if ($storeBackup) { 'backup-store.sh' } else { 'server.sh' }
            $remoteCommand = if ($storeBackup) { "tr -d '\r' | bash /dev/stdin $Command" } else { "tr -d '\r' | bash -s -- $Command" }
            if ($Command -ne 'preflight') { $remoteCommand += " $Target" }
            if ($Command -in @('verify', 'rehearse')) {
                $pathPattern = if ($storeBackup) { '^/home/ubuntu/ospos-toolkit-backups/nandana-stores-[A-Za-z0-9-]+$' } else { '^/home/ubuntu/ospos-toolkit-backups/test-[A-Za-z0-9-]+$' }
                if ($BackupPath -notmatch $pathPattern) { throw 'Supply a valid -BackupPath returned by the selected target backup command.' }
                $remoteCommand += " $BackupPath"
            }
            $serverScript = Get-Content -Raw (Join-Path $PSScriptRoot $serverFile)
            $serverScript | & plink -batch -load $SshSession -ssh $remoteCommand *>> $log
            if ($LASTEXITCODE -ne 0) { throw "Server $Command failed (exit $LASTEXITCODE); see $log" }
            Get-Content $log
        }
        'promotion-plan' {
            if ($Target -ne 'nandana-stores' -or $ReleaseId -notmatch '^[a-f0-9]{32}$') { throw 'Supply -Target nandana-stores and a valid -ReleaseId.' }
            $promotionPlanWasInvoked = $true
            & (Join-Path $PSScriptRoot 'plan.ps1') -Action promotion-plan -ReleaseId $ReleaseId -SshSession $SshSession
            if ($LASTEXITCODE -ne 0) { throw 'Production promotion planning failed; inspect the plan log.' }
        }
        'promote' {
            if ($Target -ne 'nandana-stores' -or $ReleaseId -notmatch '^[a-f0-9]{32}$' -or !$ApproveProduction) { throw 'Production promotion requires -Target nandana-stores, a valid -ReleaseId and -ApproveProduction.' }
            Write-Host 'The Nandana store application may stop after all promotion, validation and backup checks pass.'
            $promoteWasInvoked = $true
            & (Join-Path $PSScriptRoot 'plan.ps1') -Action promote -ReleaseId $ReleaseId -SshSession $SshSession -ApproveProduction -AcknowledgeCompatibility:$AcknowledgeCompatibility
            if ($LASTEXITCODE -ne 0) { throw 'Production promotion failed; inspect the promotion log before recovery.' }
        }
        'promotion-check' {
            if ($Target -ne 'nandana-stores' -or $ReleaseId -notmatch '^[a-f0-9]{32}$' -or $SshSession -notmatch '^[a-zA-Z0-9_.-]+$') { throw 'Supply a supported production -Target and a valid test -ReleaseId.' }
            $serverScript = Get-Content -Raw (Join-Path $PSScriptRoot 'server.sh')
            $serverScript | & plink -batch -load $SshSession -ssh "tr -d '\r' | bash -s -- promotion-check $Target $ReleaseId" *>> $log
            if ($LASTEXITCODE -ne 0) { throw "Promotion readiness check failed (exit $LASTEXITCODE); see $log" }
            Get-Content $log
        }
        'prepare-rollback' {
            if ($Target -ne 'test' -or $ReleaseId -notmatch '^[a-f0-9]{32}$' -or $SshSession -notmatch '^[a-zA-Z0-9_.-]+$') { throw 'Supply -Target test and a valid deployed -ReleaseId.' }
            $serverScript = Get-Content -Raw (Join-Path $PSScriptRoot 'server.sh')
            $serverScript | & plink -batch -load $SshSession -ssh "tr -d '\r' | bash -s -- prepare-rollback test $ReleaseId" *>> $log
            if ($LASTEXITCODE -ne 0) { throw "Rollback preparation failed (exit $LASTEXITCODE); see $log" }
            Get-Content $log
        }
        'rollback' {
            if ($Target -ne 'test' -or $ReleaseId -notmatch '^[a-f0-9]{32}$' -or !$AcknowledgeCompatibility) { throw 'Rollback requires -Target test, a prepared rollback -ReleaseId and -AcknowledgeCompatibility.' }
            Write-Host 'The test app may stop. This switches the image without restoring the database; compatibility must be reviewed.'
            $rollbackWasInvoked = $true
            & (Join-Path $PSScriptRoot 'plan.ps1') -Action rollback -ReleaseId $ReleaseId -SshSession $SshSession -AcknowledgeCompatibility
            if ($LASTEXITCODE -ne 0) { throw 'Test rollback failed; inspect the rollback log before recovery.' }
        }
        'release' {
            if ($Target -ne 'test' -or $ReleaseId -notmatch '^[a-f0-9]{32}$') { throw 'Only -Target test with a valid -ReleaseId is supported.' }
            Write-Host 'The test application may briefly stop after release, validation and backup checks pass.'
            $releaseWasInvoked = $true
            & (Join-Path $PSScriptRoot 'plan.ps1') -Action release -ReleaseId $ReleaseId -SshSession $SshSession
            if ($LASTEXITCODE -ne 0) { throw 'Test release failed; inspect the release log before recovery.' }
        }
        'plan' {
            if ($Target -ne 'test' -or $ReleaseId -notmatch '^[a-f0-9]{32}$') { throw 'Supply -Target test and a valid -ReleaseId.' }
            $planWasInvoked = $true
            & (Join-Path $PSScriptRoot 'plan.ps1') -ReleaseId $ReleaseId -SshSession $SshSession
            if ($LASTEXITCODE -ne 0) { throw 'Cutover planning failed; inspect the plan log.' }
        }
        'smoke' {
            if ($SshSession -notmatch '^[a-zA-Z0-9_.-]+$' -or $ReleaseId -notmatch '^[a-f0-9]{32}$') { throw 'Supply a valid session and -ReleaseId.' }
            if ($Target -eq 'test') {
                if ($BackupPath -notmatch '^/home/ubuntu/ospos-toolkit-backups/test-[A-Za-z0-9-]+$') { throw 'Supply a valid test -BackupPath.' }
                $scriptFile = 'smoke.sh'
                $remoteArguments = "$ReleaseId $BackupPath"
            } elseif ($Target -eq 'nandana-stores') {
                if ($BackupPath -notmatch '^/home/ubuntu/ospos-toolkit-backups/nandana-stores-[A-Za-z0-9-]+$') { throw 'Supply a valid Nandana -BackupPath.' }
                $scriptFile = 'smoke-store.sh'
                $remoteArguments = "$Target $ReleaseId $BackupPath"
                if ($AcknowledgeCompatibility) { $remoteArguments += ' acknowledged' }
            } else { throw 'This target has no verified smoke configuration.' }
            $serverScript = Get-Content -Raw (Join-Path $PSScriptRoot $scriptFile)
            $serverScript | & plink -batch -load $SshSession -ssh "tr -d '\r' | bash -s -- $remoteArguments" *>> $log
            if ($LASTEXITCODE -ne 0) { throw "Isolated smoke failed (exit $LASTEXITCODE); see $log" }
            Get-Content $log
        }
        'enable-migration' {
            if (!$BackupPath) { throw 'Supply a verified test snapshot with -BackupPath.' }
            & (Join-Path $PSScriptRoot 'enable-migration.ps1') -TestSnapshot $BackupPath -SshSession $SshSession
            if ($LASTEXITCODE -ne 0) { throw 'Migration bundle rehearsal failed; inspect the fixture log.' }
        }
        'enable-release' {
            if (!$BackupPath) { throw 'Supply a verified test snapshot with -BackupPath.' }
            & (Join-Path $PSScriptRoot 'enable-release.ps1') -TestSnapshot $BackupPath -SshSession $SshSession
            if ($LASTEXITCODE -ne 0) { throw 'Release script rehearsal failed; inspect the fixture log.' }
        }
        'migration-cutover' {
            if ($Target -notin @('test', 'nandana-stores') -or !$ReleaseId -or !$AcknowledgeMigration) { throw 'Supply the target, release ID and explicit migration acknowledgement.' }
            if ($Target -eq 'nandana-stores' -and !$ApproveProduction) { throw 'Nandana migration requires explicit production approval.' }
            & (Join-Path $PSScriptRoot 'migration-cutover.ps1') -Target $Target -ReleaseId $ReleaseId -SshSession $SshSession -AcknowledgeMigration -AcknowledgeCompatibility:$AcknowledgeCompatibility -ApproveProduction:$ApproveProduction
            if ($LASTEXITCODE -ne 0) { throw 'Migration cutover failed; inspect the private log and recovery instructions.' }
        }
        'migration-plan' {
            if ($Target -notin @('test', 'nandana-stores') -or !$ReleaseId) { throw 'Supply the target and release ID.' }
            & (Join-Path $PSScriptRoot 'migration-plan.ps1') -Target $Target -ReleaseId $ReleaseId -SshSession $SshSession
            if ($LASTEXITCODE -ne 0) { throw 'Migration plan failed; inspect the plan log.' }
        }
        'rehearse-migration' {
            if ($Target -notin @('test', 'nandana-stores') -or !$ReleaseId -or !$BackupPath) { throw 'Supply the target, release ID and snapshot path.' }
            & (Join-Path $PSScriptRoot 'rehearse-migration.ps1') -Target $Target -ReleaseId $ReleaseId -BackupPath $BackupPath -SshSession $SshSession -AcknowledgeCompatibility:$AcknowledgeCompatibility
            if ($LASTEXITCODE -ne 0) { throw 'Migration rehearsal failed; inspect the rehearsal log.' }
        }
        'build-migration' {
            if ($Target -ne 'test' -or !$BaseRef -or !$SourceRef) { throw 'Supply -Target test, -BaseRef and -SourceRef.' }
            & (Join-Path $PSScriptRoot 'build-migration.ps1') -BaseRef $BaseRef -SourceRef $SourceRef -SshSession $SshSession
            if ($LASTEXITCODE -ne 0) { throw 'Migration candidate build failed; inspect the build log.' }
        }
        'build' {
            if ($Target -ne 'test') { throw 'Only the test target is supported.' }
            if (!$BaseRef -or !$SourceRef) { throw 'Supply -BaseRef and -SourceRef.' }
            $buildWasInvoked = $true
            & (Join-Path $PSScriptRoot 'build.ps1') -BaseRef $BaseRef -SourceRef $SourceRef -File $File -SshSession $SshSession
            if ($LASTEXITCODE -ne 0) { throw 'Candidate build failed; inspect the build log.' }
        }
        'compare' {
            if ($Target -ne 'test') { throw 'Only the test target is supported.' }
            if ($SshSession -notmatch '^[a-zA-Z0-9_.-]+$') { throw 'Invalid PuTTY session name.' }
            if ($SourceRef -notmatch '^[a-zA-Z0-9][a-zA-Z0-9._/-]*$' -or $SourceRef.Contains('..')) { throw 'Supply a valid -SourceRef.' }
            if ($File.Count -eq 0) { throw 'Supply one or more explicit -File paths under app/, public/js/ or public/css/.' }
            foreach ($path in $File) {
                if ($path -notmatch '^(app/[a-zA-Z0-9_./-]+|public/js/[a-zA-Z0-9_./-]+\.js|public/css/[a-zA-Z0-9_./-]+\.css)$' -or $path.Contains('..') -or $path.EndsWith('/')) { throw "Invalid application path: $path" }
                $expected = @(& git rev-parse --verify "$($SourceRef):$path" 2>> $log)
                if ($LASTEXITCODE -ne 0 -or $expected.Count -ne 1 -or $expected[0] -notmatch '^[a-f0-9]{40}$') { throw "Could not resolve source file $path; see $log" }
                $remote = "set -o pipefail; docker exec stable-test-ospos cat /app/$path | tr -d '\r' | git hash-object --stdin"
                $actual = @(& plink -batch -load $SshSession -ssh "bash -c `"$remote`"" 2>> $log)
                if ($LASTEXITCODE -ne 0 -or $actual.Count -ne 1 -or $actual[0] -notmatch '^[a-f0-9]{40}$') { throw "Could not read test image file $path; see $log" }
                if ($expected[0] -ne $actual[0]) { throw "Source differs from test container: $path" }
                Add-Content -LiteralPath $log -Value "Matched $path"
            }
            Write-Host "Matched $($File.Count) selected file(s); this does not establish whole-image provenance."
        }
        'validate' {
            if ($ReleaseId) {
                if ($Target -ne 'test' -or !$DockerTests -or $ReleaseId -notmatch '^[a-f0-9]{32}$' -or !$BaseRef -or !$SourceRef) { throw 'Release validation requires -Target test, -DockerTests, -ReleaseId, -BaseRef and -SourceRef.' }
                foreach ($ref in @($BaseRef, $SourceRef)) {
                    if ($ref -notmatch '^[a-zA-Z0-9][a-zA-Z0-9._/-]*$' -or $ref.Contains('..')) { throw 'Invalid Git ref.' }
                }
                $validationBase = @(& git rev-parse --verify "$BaseRef^{commit}" 2>> $log)
                if ($LASTEXITCODE -ne 0 -or $validationBase.Count -ne 1 -or $validationBase[0] -notmatch '^[a-f0-9]{40}$') { throw 'Could not resolve validation base.' }
                $validationSource = @(& git rev-parse --verify "$SourceRef^{commit}" 2>> $log)
                if ($LASTEXITCODE -ne 0 -or $validationSource.Count -ne 1 -or $validationSource[0] -notmatch '^[a-f0-9]{40}$') { throw 'Could not resolve validation source.' }
                $head = @(& git rev-parse --verify 'HEAD^{commit}' 2>> $log)
                if ($LASTEXITCODE -ne 0 -or $head.Count -ne 1 -or $head[0] -ne $validationSource[0]) { throw 'The worktree HEAD must equal the candidate source commit.' }
                $dirty = @(& git status --porcelain 2>> $log)
                if ($LASTEXITCODE -ne 0 -or $dirty.Count -ne 0) { throw 'Release validation requires a clean worktree.' }
                $riskFiles = @(& git diff --name-only $validationBase[0] $validationSource[0] -- 2>> $log)
                if ($LASTEXITCODE -ne 0) { throw 'Could not assess release risk.' }
                if ($Profile -ne 'full' -and @($riskFiles | Where-Object { $_ -match '^app/(Database/Migrations/|Controllers/(Sales|Items|Employees|Login)|Models/(Sale|Item|Employee)|Libraries/(Sale_lib|Tax_lib)|Config/(Database|Filters|Routes))' }).Count -gt 0) { throw 'Sensitive changes require the full validation profile.' }
                $Base = $validationBase[0]
            }
            if ($DockerTests) {
                & docker version --format '{{.Server.Version}}' *>> $log
                if ($LASTEXITCODE -ne 0) { throw 'The local Docker engine is not reachable. Start Docker Desktop and retry.' }
            }
            Invoke-Logged 'git' @('diff', '--check', $Base)
            $changed = @(& git diff --name-only --diff-filter=ACMR $Base -- '*.php')
            if ($LASTEXITCODE -ne 0) { throw 'Could not enumerate changed PHP files.' }
            $untracked = @(& git ls-files --others --exclude-standard -- '*.php')
            if ($LASTEXITCODE -ne 0) { throw 'Could not enumerate untracked PHP files.' }
            foreach ($file in @($changed + $untracked | Sort-Object -Unique)) {
                if (Test-Path -LiteralPath $file -PathType Leaf) {
                    if ($DockerTests) { Invoke-Logged 'docker' @('run', '--rm', '--network', 'none', '-v', "${root}:/app:ro", '-w', '/app', $RuntimeImage, 'php', '-l', $file) }
                    else { Invoke-Logged 'php' @('-l', $file) }
                }
            }
            $changedJavaScript = @(& git diff --name-only --diff-filter=ACMR $Base -- 'public/js/*.js')
            if ($LASTEXITCODE -ne 0) { throw 'Could not enumerate changed JavaScript files.' }
            foreach ($file in $changedJavaScript) {
                if (Test-Path -LiteralPath $file -PathType Leaf) { Invoke-Logged 'node' @('--check', $file) }
            }
            if ($changedJavaScript.Count -gt 0 -and (Test-Path -LiteralPath 'tests/JavaScript' -PathType Container)) {
                $jsTests = @(Get-ChildItem -Path 'tests/JavaScript' -Recurse -File | Where-Object { $_.Name -match '\.test\.(cjs|js|mjs)$' } | ForEach-Object { [IO.Path]::GetRelativePath($root, $_.FullName) })
                if ($jsTests.Count -gt 0) { Invoke-Logged 'node' (@('--test') + $jsTests) }
            }
            if ($DockerTests) {
                & (Join-Path $PSScriptRoot 'test-docker.ps1') -Profile $Profile -TestFile $TestFile -RuntimeImage $RuntimeImage -DatabaseImage $DatabaseImage -SingleProcess:$SingleProcess
                if ($LASTEXITCODE -ne 0) { throw 'Isolated Docker tests failed; inspect their log.' }
            } elseif ($Profile -eq 'full') {
                Invoke-Logged 'composer' @('test')
            } else {
                if ($TestFile.Count -eq 0) { throw 'Quick and standard profiles require explicit relevant -TestFile paths; use full when scope is uncertain.' }
                foreach ($file in $TestFile) {
                    if (!(Test-Path -LiteralPath $file -PathType Leaf) -or $file -notmatch '^tests[/\\].*Test\.php$') { throw "Invalid test file: $file" }
                    Invoke-Logged 'php' @('vendor/bin/phpunit', $file)
                }
            }
            if (!$HealthUrl -and $Target -ne 'test') { throw 'Mandatory smoke check requires -Target test or -HealthUrl for an appropriate isolated test instance.' }
            & $PSCommandPath health -Target $Target -HealthUrl $HealthUrl -SshSession $SshSession
            if ($LASTEXITCODE -ne 0) { throw 'Mandatory smoke check failed.' }
            if ($ReleaseId) {
                $head = @(& git rev-parse --verify 'HEAD^{commit}' 2>> $log)
                if ($LASTEXITCODE -ne 0 -or $head.Count -ne 1 -or $head[0] -ne $validationSource[0]) { throw 'Worktree HEAD changed during validation.' }
                $dirty = @(& git status --porcelain 2>> $log)
                if ($LASTEXITCODE -ne 0 -or $dirty.Count -ne 0) { throw 'Worktree changed during validation; no evidence was recorded.' }
                if ($SshSession -notmatch '^[a-zA-Z0-9_.-]+$') { throw 'Invalid PuTTY session name.' }
                $serverScript = Get-Content -Raw (Join-Path $PSScriptRoot 'server.sh')
                $serverScript | & plink -batch -load $SshSession -ssh "tr -d '\r' | bash -s -- attest test $ReleaseId $($validationBase[0]) $($validationSource[0]) $Profile" *>> $log
                if ($LASTEXITCODE -ne 0) { throw "Could not record release validation evidence; see $log" }
            }
        }
        default { throw "$Command is unavailable: target-specific deployment and recovery have not been verified. Follow the existing runbook." }
    }
} catch {
    $exitCode = 1
    [Console]::Error.WriteLine($_.Exception.Message)
    Add-Content -LiteralPath $log -Value $_.Exception.Message
} finally {
    $timer.Stop()
    $bytes = (Get-Item -LiteralPath $log).Length
    $record = [pscustomobject]@{ timestamp = (Get-Date).ToUniversalTime().ToString('o'); command = $Command; profile = $Profile; target = $Target; seconds = [math]::Round($timer.Elapsed.TotalSeconds, 3); logBytes = $bytes; exitCode = $exitCode }
    if (!(($Command -eq 'build' -and $buildWasInvoked) -or ($Command -eq 'plan' -and $planWasInvoked) -or ($Command -eq 'release' -and $releaseWasInvoked) -or ($Command -eq 'rollback' -and $rollbackWasInvoked) -or ($Command -eq 'promotion-plan' -and $promotionPlanWasInvoked) -or ($Command -eq 'promote' -and $promoteWasInvoked))) {
        $record | ConvertTo-Json -Compress | Add-Content -LiteralPath (Join-Path $logDir 'metrics.jsonl')
    }
    if ($exitCode -eq 0) { Write-Host "$Command completed in $($record.seconds)s. Log: $log" }
}
exit $exitCode
























