[CmdletBinding()]
param(
    [ValidateSet('quick', 'standard', 'full')][string]$Profile = 'standard',
    [string[]]$TestFile = @(),
    [switch]$SingleProcess,
    [string]$RuntimeImage = 'ospos-separate-lines-test-runtime-gd:latest',
    [string]$DatabaseImage = 'mariadb:11.8'
)
$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
Set-Location $root
$logDir = Join-Path $PSScriptRoot 'logs'
New-Item -ItemType Directory -Force $logDir | Out-Null
$id = [guid]::NewGuid().ToString('N').Substring(0, 12)
$name = "ospos-toolkit-tests-$id"
$envFile = Join-Path $logDir "$name.env"
$log = Join-Path $logDir "$name.log"
[IO.File]::WriteAllText($log, [string]::Empty)
$timer = [Diagnostics.Stopwatch]::StartNew()
$exitCode = 1
$networkCreated = $false
$volumeCreated = $false
$dbCreated = $false
try {
    if ($SingleProcess -and $Profile -ne 'full') { throw '-SingleProcess is supported only for the full profile.' }
    if (!(Test-Path -LiteralPath 'vendor/autoload.php')) { throw 'Install locked Composer dependencies before running Docker tests.' }
    & docker version --format '{{.Server.Version}}' *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'The local Docker engine is not reachable. Start Docker Desktop and retry.' }
    foreach ($image in @($RuntimeImage, $DatabaseImage)) {
        & docker image inspect $image *> $null
        if ($LASTEXITCODE -ne 0) { throw "Required local image is unavailable: $image" }
    }
    if ($Profile -eq 'full') {
        $tests = @(Get-ChildItem -Path tests -Recurse -File | Where-Object { $_.Name -match '(Test|_test)\.php$' } | ForEach-Object { [IO.Path]::GetRelativePath($root, $_.FullName).Replace('\', '/') } | Sort-Object)
    } else {
        if ($TestFile.Count -eq 0) { throw 'Quick and standard profiles require explicit -TestFile paths.' }
        $tests = @($TestFile | Sort-Object -Unique)
    }
    if ($tests.Count -eq 0) { throw 'No test files selected.' }
    foreach ($test in $tests) {
        if ($test -notmatch '^tests/[a-zA-Z0-9_./-]+(Test|_test)\.php$' -or $test.Contains('..') -or !(Test-Path -LiteralPath $test -PathType Leaf)) { throw "Invalid test file: $test" }
    }
    $fixtureKey = [guid]::NewGuid().ToString('N') + [guid]::NewGuid().ToString('N')
    $envContent = (Get-Content -Raw .env.example).Replace('CI_ENVIRONMENT=production', 'CI_ENVIRONMENT=testing').Replace("throttle.key=''", "throttle.key='$fixtureKey'")
    [IO.File]::WriteAllText($envFile, $envContent, [Text.UTF8Encoding]::new($false))
    & docker network create --internal $name *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Could not create isolated test network.' }
    $networkCreated = $true
    & docker volume create "$name-work" *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Could not create disposable test volume.' }
    $volumeCreated = $true
    & docker run -d --name "$name-db" --network $name --tmpfs '/var/lib/mysql:rw,size=1073741824' -e MARIADB_ROOT_PASSWORD=fixture-root -e MARIADB_DATABASE=ospos_test -e MARIADB_USER=admin -e MARIADB_PASSWORD=pointofsale $DatabaseImage --innodb-flush-log-at-trx-commit=2 --innodb-doublewrite=0 --skip-log-bin *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Could not start disposable database.' }
    $dbCreated = $true
    & docker run --rm --network none -v "${root}:/src:ro" -v "${name}-work:/work" $RuntimeImage bash -c 'set -Eeuo pipefail; tar -C /src --exclude=./.git --exclude=./automation/logs --exclude=./.env -cf - . | tar -C /work -xf -' *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Could not prepare isolated test source.' }
    $ready = $false
    for ($i = 0; $i -lt 60; $i++) {
        & docker exec "$name-db" mariadb -uroot -pfixture-root -N -e 'SELECT 1' *> $null
        if ($LASTEXITCODE -eq 0) { $ready = $true; break }
        Start-Sleep -Seconds 1
    }
    if (!$ready) { throw 'Disposable database did not become ready.' }
    & docker exec "$name-db" mariadb -uroot -pfixture-root -e "GRANT CREATE, DROP ON ospos_test.* TO 'admin'@'%'; FLUSH PRIVILEGES;" *>> $log
    if ($LASTEXITCODE -ne 0) { throw 'Could not grant isolated test-schema permissions.' }
    $runs = if ($SingleProcess) { @('full suite') } else { $tests }
    foreach ($test in $runs) {
        $testArguments = @(if (!$SingleProcess) { $test })
        Add-Content -LiteralPath $log -Value "Running $test"
        & docker run --rm --network $name -v "${name}-work:/app" -v "${envFile}:/app/.env:ro" -w /app -e CI_ENVIRONMENT=testing -e "MYSQL_HOST_NAME=$name-db" -e MYSQL_DB_NAME=ospos_test -e MYSQL_USERNAME=admin -e MYSQL_PASSWORD=pointofsale -e "ENCRYPTION_KEY=$fixtureKey" -e COMPOSER_PROCESS_TIMEOUT=0 $RuntimeImage composer test -- --no-coverage @testArguments *>> $log
        if ($LASTEXITCODE -ne 0) { throw "Tests failed in $test (exit $LASTEXITCODE)." }
    }
    $exitCode = 0
} catch {
    [Console]::Error.WriteLine("$($_.Exception.Message) See $log")
} finally {
    if ($dbCreated) { & docker rm -fv "$name-db" *>> $log; if ($LASTEXITCODE -ne 0) { $exitCode = 1; [Console]::Error.WriteLine("Remove disposable database $name-db manually.") } }
    if ($networkCreated) { & docker network rm $name *>> $log; if ($LASTEXITCODE -ne 0) { $exitCode = 1; [Console]::Error.WriteLine("Remove disposable network $name manually.") } }
    if ($volumeCreated) { & docker volume rm "$name-work" *>> $log; if ($LASTEXITCODE -ne 0) { $exitCode = 1; [Console]::Error.WriteLine("Remove disposable volume $name-work manually.") } }
    Remove-Item -LiteralPath $envFile -Force -ErrorAction SilentlyContinue
    $timer.Stop()
    $record = [pscustomobject]@{ timestamp = (Get-Date).ToUniversalTime().ToString('o'); command = 'docker-tests'; profile = $Profile; seconds = [math]::Round($timer.Elapsed.TotalSeconds, 3); logBytes = (Get-Item $log).Length; exitCode = $exitCode }
    $record | ConvertTo-Json -Compress | Add-Content -LiteralPath (Join-Path $logDir 'metrics.jsonl')
    if ($exitCode -eq 0) { Write-Host "Docker tests passed ($($runs.Count) run(s)) in $($record.seconds)s. Log: $log" }
}
exit $exitCode



