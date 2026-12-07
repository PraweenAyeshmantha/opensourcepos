# OSPOS DevOps toolkit

The toolkit supports snapshots, limited ARM64 overlay builds, isolated testing, guarded test cutover and image rollback, and explicitly approved Nandana promotion. Thimira has been removed and is outside the toolkit scope. Use the existing runbook for store deployment and recovery.

## Setup

Use PowerShell 7, Git, PuTTY (`plink` and `pscp`) and the existing saved session `instance-20260828-2220`; `-SshSession` selects another verified session. Server commands require Docker, Docker Compose, Python 3 with PyYAML, `flock`, gzip, and the existing non-interactive sudo access. Validation requires locked Composer dependencies and PHP/Composer, or `-DockerTests` with locally available PHP runtime and MariaDB images; override these with `-RuntimeImage` and `-DatabaseImage`. No credentials are stored in this repository.

Run commands from the relevant source worktree using `automation/ospos.ps1`. The toolkit worktree starts at `origin/master`, which is substantially different from the customized deployment branch. Do not deploy it as an application release. Check `docs/customization-index.md` for branch-specific paths.

## Development and validation

- `status` shows Git status. `prepare -BaseRef <base> -SourceRef <candidate>` checks a clean worktree, records changed paths and suggests standard or full validation; review the risk yourself.
- `validate -Profile quick -DockerTests -TestFile tests/Controllers/ItemKitsControllerTest.php -Target test` runs changed-PHP syntax checks, selected tests and the test login smoke check. Standard requires relevant functional tests selected by the operator. Full runs the suite. With `-DockerTests`, each test file runs in a separate process against a disposable database on an internal network; cross-file interactions are not covered by that mode. Add UI, security and migration tests appropriate to the change.
- `metrics -Since 2026-12-01` summarizes command counts, failures, elapsed time and log bytes. Compare equivalent workflows manually. Earlier build trials may have duplicate wrapper records. Log bytes are not terminal bytes or AI token counts.
- `compare -Target test -SourceRef <commit> -File app/Controllers/Example.php` compares selected application files against the test container after normalizing carriage returns. It does not establish whole-image provenance.

## Test release workflow

1. `build -Target test -BaseRef <base> -SourceRef <candidate>` builds one ARM64 candidate over the exact running test image. All runtime changes between commits must be supported existing PHP files and match the declared baseline in the image and running container. Migrations, additions, deletions and non-PHP runtime assets are refused. The recorded image ID is authoritative; a tag alone is mutable.
2. `backup -Target test` creates a private, verified live snapshot. `smoke -Target test -ReleaseId <id> -BackupPath <snapshot>` restores its database into a disposable internal network, checks candidate login and verifies no pending migration is reported. This is not authenticated sales or report testing.
3. From a clean worktree at the candidate commit, run `validate -Target test -DockerTests -Profile <profile> -ReleaseId <id> -BaseRef <base> -SourceRef <candidate>` with relevant `-TestFile` arguments for quick or standard. Successful validation records evidence for the exact commits. Sensitive changes require full validation.
4. `plan -Target test -ReleaseId <id>` compares the rendered Compose configuration, records the container and Compose hashes, and changes no service.
5. `release -Target test -ReleaseId <id>` is permitted only when the server has an enablement marker matching the rehearsed server script and Compose helpers, the exact image, isolated smoke, validation and plan still match, and no other database client is connected. It stops only the test app, holds a database write lock, takes and verifies a fresh stopped-app backup, updates the Compose image atomically, restarts the app, and checks the image, runtime configuration, schema, migrations and login. It does not apply migrations. A failure after the Compose change leaves the affected app stopped for assessment; never automatically restore a database over possible new writes.

Only the toolkit's own operations share its lock. Portainer or another operator can still change the environment; hash and identity checks detect many such changes but cannot lock out external tools. Coordinate a maintenance window before cutover.

## Backup and rollback

- `backup -Target test` and `backup -Target nandana-stores` create restricted **live snapshots**, including database, uploads, configuration, Compose and application image; the Nandana snapshot includes its logs volume. `verify -Target <target> -BackupPath <path>` checks integrity. Live snapshots are not stopped-app cutover backups. The store backup implementation has been exercised only against a disposable fixture, not the live store. Thimira has been removed and is not a target.
- `rehearse -Target test -BackupPath <path>` imports the test database into a disposable container and compares the table count with the dump. It does not compare business records or prove full recovery.
- After a recorded test release, `prepare-rollback -Target test -ReleaseId <deployed-id>` checks the current image, database identity, migration status and schema fingerprint, then creates a candidate referencing the previous image. It does not change the service or restore data. Take a fresh test snapshot, run `smoke`, validate the previous source commit, and `plan` that rollback candidate. After reviewing backward compatibility, `rollback -Target test -ReleaseId <rollback-id> -AcknowledgeCompatibility` applies it through the same guarded cutover. It switches images only; it never restores an old database dump. The operator must assess whether the older application can safely handle later data even when schema and migration checks match.
- `smoke -Target nandana-stores -ReleaseId <deployed-test-id> -BackupPath <store-snapshot>` rehearses the exact test-deployed image against a disposable, internal-network copy of a store snapshot. If the store image differs from the candidate base, a full validation profile and `-AcknowledgeCompatibility` are required. Review all image differences and perform suitable authenticated business-flow checks separately; the smoke check covers login and migration status only.
- `promotion-check -Target nandana-stores -ReleaseId <deployed-test-id>` performs read-only image, migration and schema checks for matching-base releases. It refuses a different base and does not authorize or perform a store deployment. Thimira has been removed and is not a target.

## Nandana promotion

Production promotion requires a separate explicit instruction and a maintenance window. The operator must review store-specific data, settings, affected workflows, other database clients and recovery risks. The automated path applies no migrations and requires the store schema to match test. A different store base requires full validation, a review of all image differences, an isolated rehearsal, and explicit compatibility acknowledgement; the rehearsed store image must remain unchanged through cutover.

1. Deploy and verify the exact candidate on test. Run `promotion-check -Target nandana-stores -ReleaseId <id>`; if it reports a different base, carry out the different-base review and rehearsal described above.
2. Create `backup -Target nandana-stores`, then run `smoke -Target nandana-stores -ReleaseId <id> -BackupPath <snapshot>` on the isolated store copy. Add `-AcknowledgeCompatibility` for a reviewed different-base upgrade. Add authenticated and business-flow checks appropriate to the release.
3. Run `promotion-plan -Target nandana-stores -ReleaseId <id>` and review the plan. The target Compose file and runtime identities must remain unchanged.
4. Only after explicit production approval, run `promote -Target nandana-stores -ReleaseId <id> -ApproveProduction`. Add `-AcknowledgeCompatibility` for a reviewed different-base upgrade. It verifies the rehearsed script bundle, tested image, validation, store rehearsal, plan, target configuration and schema. It stops only the store app, obtains a database write lock, creates a fresh verified stopped-app backup including uploads and logs, updates Compose, starts the exact image and verifies configuration, schema, migration status and login. It never applies migrations. After a failure following the Compose change, the app remains stopped for manual recovery; the script never restores a database automatically.
5. To roll back a store image without restoring data, first prepare, smoke-test, validate, plan and apply the previous image on test as described above. Rehearse that rollback candidate against a fresh store snapshot, plan its Nandana promotion, and—only after reviewing backward compatibility and obtaining explicit production approval—run `promote -Target nandana-stores -ReleaseId <rollback-id> -ApproveProduction -AcknowledgeCompatibility`. The previous application must be able to read all data written since the original release. A different-base promotion can have a previous store image that was not the prior test image; the automatic test rollback candidate does not establish a rollback for that store image. If the old store image has not been separately tested, or schema or migration history changed, use the runbook and a separately reviewed recovery plan.

The store promotion workflow has been rehearsed with disposable fixtures, including approval rejection and failure handling, and used for a Nandana cutover on 7 December 2026. A bundle marker prevents a changed, unrehearsed cutover script or helper from executing. External Portainer changes are not locked out; coordinate with other operators.

## Logs and troubleshooting

Detailed logs and `metrics.jsonl` are ignored under `automation/logs/`; protect them because diagnostics can contain sensitive information. Server backups and logs are private. Errors identify the failed step and log; inspect details only when needed. An interrupted cutover may require the recovery procedure in the existing runbook.

The complete PHPUnit suite has also been run in a single process against a disposable database with `automation/test-docker.ps1 -Profile full -SingleProcess`. Toolkit fixture checks are in `automation/tests/`; `server-test.sh` substitutes a lock stub when `flock` is absent and therefore does not test locking on such systems.



