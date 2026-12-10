#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
command=promote
target_arg=${1:-}
id_arg=${2:-}
helpers_arg=${3:-}
hash_arg=${4:-}
approval_arg=${5:-}
compatibility_arg=${6:-}
[[ "$target_arg" == nandana-stores && "$id_arg" =~ ^[a-f0-9]{32}$ && "$hash_arg" =~ ^[a-f0-9]{64}$ && "$helpers_arg" == "$HOME/ospos-toolkit-incoming/$id_arg" && -d "$helpers_arg" && ! -L "$helpers_arg" ]] || { printf '%s\n' 'Invalid promotion target or staging directory.' >&2; exit 1; }
[[ "$approval_arg" == approved ]] || { printf '%s\n' 'Explicit production approval is required.' >&2; exit 1; }
marker="$HOME/ospos-toolkit-releases/.store-cutover-enabled"
[[ -f "$marker" && ! -L "$marker" && $(cat "$marker") == "$hash_arg" ]] || { printf '%s\n' 'This store promotion bundle is not enabled by a matching rehearsal.' >&2; exit 1; }
source "$helpers_arg/backup-store.sh"
command=promote
target="$target_arg"
set -- promote "$target" "$id_arg" "$helpers_arg" "$hash_arg" "$approval_arg" "$compatibility_arg"
backup_root="$HOME/ospos-toolkit-backups"
container_config_fingerprint() {
    docker inspect "$1" | python3 -c 'import hashlib,json,sys; d=json.load(sys.stdin)[0]; c=d["Config"]; h=d["HostConfig"]; mounts=sorted(({k:m.get(k) for k in ("Type","Name","Source","Destination","RW","Propagation")} for m in d.get("Mounts",[])),key=lambda m:m["Destination"]); v={"env":sorted(c.get("Env") or []),"entrypoint":c.get("Entrypoint"),"cmd":c.get("Cmd"),"user":c.get("User"),"workdir":c.get("WorkingDir"),"mounts":mounts,"ports":h.get("PortBindings"),"restart":h.get("RestartPolicy"),"networks":sorted((d.get("NetworkSettings",{}).get("Networks") or {}).keys())}; print(hashlib.sha256(json.dumps(v,sort_keys=True,separators=(",",":")).encode()).hexdigest())'
}
schema_fingerprint() {
    local database_container="$1"
    docker exec "$database_container" sh -ec 'test -n "$MARIADB_DATABASE"; test -n "$MARIADB_USER"; test -n "$MARIADB_PASSWORD"; export MYSQL_PWD="$MARIADB_PASSWORD"; exec mariadb-dump --single-transaction --no-data --skip-comments --skip-dump-date --routines --triggers --user="$MARIADB_USER" --databases "$MARIADB_DATABASE"' | sed -E 's/AUTO_INCREMENT=[0-9]+/AUTO_INCREMENT=0/g' | sha256sum | awk '{print $1}'
}

case "$command" in
  promote)
    [[ "$target" == nandana-stores ]] || fail 'Only the verified Nandana target is supported.'
    id=${3:-}; helpers=${4:-}; script_hash=${5:-}; approval=${6:-}
    [[ "$id" =~ ^[a-f0-9]{32}$ && "$script_hash" =~ ^[a-f0-9]{64}$ && "$helpers" == "$HOME/ospos-toolkit-incoming/$id" && -d "$helpers" && ! -L "$helpers" ]] || fail 'Invalid release or helper directory.'
    releases="$HOME/ospos-toolkit-releases"
    record="$releases/$id.record"
    plan="$releases/$id-nandana-stores.plan"
    [[ -f "$record" && ! -L "$record" && -f "$plan" && ! -L "$plan" ]] || fail 'Release record or reviewed Compose plan is missing.'
    [[ "$approval" == approved ]] || fail 'Explicit production approval is required.'
    [[ -f "$releases/.store-cutover-enabled" && ! -L "$releases/.store-cutover-enabled" && $(cat "$releases/.store-cutover-enabled") == "$script_hash" ]] || fail 'This store promotion script is not enabled by a matching end-to-end rehearsal.'
    exec 9>"$backup_root/.lock"
    flock -n 9 || fail 'Another toolkit operation holds the lock.'
    if grep -q '^status=validation-only-retired$' "$record"; then fail 'Release is retired.'; fi
    if grep -q '^migration_required=true$' "$record"; then fail 'Migration candidates require the migration-capable promotion workflow.'; fi
    rollback_of=$(awk -F= '$1 == "rollback_of" {print $2}' "$record")
    if [[ -n "$rollback_of" ]]; then
      [[ "$rollback_of" =~ ^[a-f0-9]{32}$ && "${7:-}" == acknowledged ]] || fail 'Promoting a rollback candidate requires explicit data compatibility acknowledgement.'
    fi
    image=$(awk -F= '$1 == "image" {print $2}' "$record")
    base=$(awk -F= '$1 == "base_image" {print $2}' "$record")
    tag=$(awk -F= '$1 == "tag" {print $2}' "$record")
    source_commit=$(awk -F= '$1 == "source_commit" {print $2}' "$record")
    base_commit=$(awk -F= '$1 == "base_commit" {print $2}' "$record")
    [[ "$image" =~ ^sha256:[a-f0-9]{64}$ && "$base" =~ ^sha256:[a-f0-9]{64}$ && "$source_commit" =~ ^[a-f0-9]{40}$ && "$base_commit" =~ ^[a-f0-9]{40}$ && "$tag" == "ospos-toolkit:candidate-$id" ]] || fail 'Invalid release record.'
    [[ $(awk -F= '$1 == "smoke_image" {v=$2} END {print v}' "$record") == "$image" ]] || fail 'Candidate has not passed isolated smoke testing.'
    [[ $(awk -F= '$1 == "deployed_image" {v=$2} END {print v}' "$record") == "$image" && $(docker inspect -f '{{.Image}}' stable-test-ospos) == "$image" ]] || fail 'The exact candidate is not deployed and running on test.'
    [[ $(awk -F= '$1 == "store_smoke_target" {v=$2} END {print v}' "$record") == nandana-stores && $(awk -F= '$1 == "store_smoke_image" {v=$2} END {print v}' "$record") == "$image" ]] || fail 'The exact candidate has not passed the store snapshot rehearsal.'
    store_base=$(awk -F= '$1 == "store_smoke_base" {v=$2} END {print v}' "$record")
    [[ "$store_base" =~ ^sha256:[a-f0-9]{64}$ ]] || fail 'Store rehearsal image identity is missing.'
    if [[ "$store_base" != "$base" ]]; then
      [[ "${7:-}" == acknowledged ]] || fail 'Different store base requires explicit compatibility acknowledgement.'
      [[ $(awk -F= '$1 == "validation_profile" {v=$2} END {print v}' "$record") == full ]] || fail 'A different store base requires full validation.'
    fi
    store_snapshot=$(awk -F= '$1 == "store_smoke_backup" {v=$2} END {print v}' "$record")
    [[ "$store_snapshot" == "$backup_root"/nandana-stores-* && -d "$store_snapshot" && ! -L "$store_snapshot" && ! -e "$store_snapshot/INCOMPLETE" ]] || fail 'Store rehearsal snapshot is unavailable.'
    (cd "$store_snapshot" && sha256sum -c --quiet SHA256SUMS) || fail 'Store rehearsal snapshot verification failed.'
    [[ $(awk -F= '$1 == "validation_commit" {v=$2} END {print v}' "$record") == "$source_commit" && $(awk -F= '$1 == "validation_base" {v=$2} END {print v}' "$record") == "$base_commit" ]] || fail 'Matching test validation evidence is missing.'
    profile=$(awk -F= '$1 == "validation_profile" {v=$2} END {print v}' "$record")
    [[ "$profile" =~ ^(quick|standard|full)$ ]] || fail 'Validation profile is missing.'
    [[ $(awk -F= '$1 == "image" {print $2}' "$plan") == "$image" && $(awk -F= '$1 == "base_image" {print $2}' "$plan") == "$base" && $(awk -F= '$1 == "store_base" {print $2}' "$plan") == "$store_base" ]] || fail 'Compose plan does not match the release.'
    old_id=$(docker inspect -f '{{.Id}}' nandana-ospos)
    db_id=$(docker inspect -f '{{.Id}}' nandana-db)
    [[ "$old_id" =~ ^[a-f0-9]{64}$ && "$db_id" =~ ^[a-f0-9]{64}$ ]] || fail 'Store containers could not be identified.'
    [[ $(awk -F= '$1 == "container" {print $2}' "$plan") == "$old_id" && $(docker inspect -f '{{.Image}}' "$old_id") == "$store_base" ]] || fail 'Store container changed since planning.'
    [[ $(docker image inspect -f '{{.Id}}' "$tag") == "$image" ]] || fail 'Candidate tag changed since testing.'
    compose_dir=/var/lib/docker/volumes/portainer_data/_data/compose/3
    compose_file="$compose_dir/docker-compose.yml"
    [[ $(docker inspect -f '{{index .Config.Labels "com.docker.compose.project"}}' "$old_id") == nandana-stores-ospos && $(docker inspect -f '{{index .Config.Labels "com.docker.compose.project.config_files"}}' "$old_id") == "$compose_file" ]] || fail 'Unexpected store Compose project.'
    [[ $(docker inspect -f '{{range .Mounts}}{{if eq .Destination "/app/.env"}}{{.Source}}{{end}}{{end}}' "$old_id") == /opt/docker/ospos/nandana-stores/.env ]] || fail 'Store configuration mount changed.'
    [[ $(docker inspect -f '{{range .Mounts}}{{if eq .Destination "/app/public/uploads"}}{{.Source}}{{end}}{{end}}' "$old_id") == /var/lib/docker/volumes/nandana-stores-ospos_nandana_uploads/_data ]] || fail 'Store uploads mount changed.'
    [[ $(docker inspect -f '{{range .Mounts}}{{if eq .Destination "/app/writable/logs"}}{{.Source}}{{end}}{{end}}' "$old_id") == /var/lib/docker/volumes/nandana-stores-ospos_nandana_logs/_data ]] || fail 'Store logs mount changed.'
    docker exec "$old_id" sh -c 'test "$MYSQL_HOST_NAME" = nandana-db' || fail 'Store database host is unexpected.'
    app_db=$(docker exec "$old_id" sh -c 'printf "%s" "$MYSQL_DB_NAME"')
    server_db=$(docker exec "$db_id" sh -c 'printf "%s" "$MARIADB_DATABASE"')
    [[ "$app_db" =~ ^[A-Za-z0-9_]+$ && "$app_db" == "$server_db" ]] || fail 'Store application and database names do not match.'
    sudo -n test -f "$compose_file" && ! sudo -n test -L "$compose_file" || fail 'Compose file is missing or is a symlink.'
    expected_hash=$(awk -F= '$1 == "compose_sha256" {print $2}' "$plan")
    [[ "$expected_hash" =~ ^[a-f0-9]{64}$ && $(sudo -n sha256sum "$compose_file" | awk '{print $1}') == "$expected_hash" ]] || fail 'Compose file changed since planning.'
    docker diff "$old_id" | awk '$2 ~ /^\/app\// && $2 !~ /^\/app\/writable(\/|$)/ && $2 !~ /^\/app\/public\/uploads(\/|$)/ && $2 != "/app/.env" {found=1} END {exit found}' || fail 'Store container has application changes outside its image.'
    schema_without_db_name() {
      docker exec "$1" sh -ec 'test -n "$MARIADB_DATABASE"; test -n "$MARIADB_USER"; test -n "$MARIADB_PASSWORD"; export MYSQL_PWD="$MARIADB_PASSWORD"; exec mariadb-dump --single-transaction --no-data --skip-comments --skip-dump-date --routines --triggers --user="$MARIADB_USER" "$MARIADB_DATABASE"' | sed -E 's/ AUTO_INCREMENT=[0-9]+//g' | sha256sum | awk '{print $1}'
    }
    test_schema=$(schema_without_db_name stable-test-db)
    store_schema=$(schema_without_db_name "$db_id")
    [[ "$test_schema" =~ ^[a-f0-9]{64}$ && "$test_schema" == "$store_schema" ]] || fail 'Store schema differs from test; a separate upgrade rehearsal is required.'
    old_config=$(container_config_fingerprint "$old_id")
    [[ "$old_config" =~ ^[a-f0-9]{64}$ ]] || fail 'Could not fingerprint the running test configuration.'
    scratch=$(mktemp -d "$releases/cutover-XXXXXX")
    phase=preflight
    lock_active=no
    temp_compose=''
    cleanup_cutover() {
      local status=$?
      if [[ "$lock_active" == yes ]]; then
        printf 'UNLOCK TABLES;\nquit\n' >&"${LOCKER[1]}" 2>/dev/null || true
        exec {LOCKER[1]}>&- 2>/dev/null || true
        wait "${locker_pid:-0}" 2>/dev/null || true
        lock_active=no
      fi
      if [[ -n "$temp_compose" ]]; then sudo -n rm -f -- "$temp_compose" || status=1; fi
      if (( status != 0 )); then
        debug_log="$releases/$id-cutover-debug-$(date -u +%Y%m%dT%H%M%SZ)-$$.log"
        {
          printf 'phase=%s\n' "$phase"
          for file in compose.log migration.log start.log; do
            if [[ -f "$scratch/$file" ]]; then printf '\n--- %s ---\n' "$file"; cat "$scratch/$file"; fi
          done
        } > "$debug_log" || printf 'Could not preserve private cutover diagnostics.\n' >&2
        printf 'Private cutover diagnostics: %s\n' "$debug_log" >&2
      fi
      if (( status != 0 )) && [[ "$phase" == stopped ]]; then
        if [[ $(docker inspect -f '{{.Id}}' nandana-ospos 2>/dev/null || true) == "$old_id" && $(sudo -n sha256sum "$compose_file" 2>/dev/null | awk '{print $1}') == "$expected_hash" ]]; then
          docker start "$old_id" >/dev/null 2>&1 || printf 'Could not restart unchanged store application; inspect it manually.\n' >&2
        else
          printf 'Store application was not restarted because its container or Compose file changed.\n' >&2
        fi
      elif (( status != 0 )) && [[ "$phase" != preflight ]]; then
        current=$(docker inspect -f '{{.Image}}' nandana-ospos 2>/dev/null || true)
        if [[ "$current" == "$image" ]]; then docker stop nandana-ospos >/dev/null 2>&1 || true; fi
        printf 'Cutover did not complete. Store application is left stopped for recovery; do not restore the database without assessing new writes. Backup: %s\n' "${STORE_BACKUP_DIR:-not-created}" >&2
      fi
      rm -rf "$scratch" || status=1
      exit "$status"
    }
    trap cleanup_cutover EXIT
    trap 'exit 1' HUP INT TERM
    sudo -n cat "$compose_file" > "$scratch/original.yml"
    python3 "$helpers/compose-image.py" "$scratch/original.yml" "$scratch/candidate.yml" nandana-ospos "$tag"
    sudo -n docker compose -p nandana-stores-ospos --project-directory "$compose_dir" -f "$compose_file" config --format json > "$scratch/live.json" 2> "$scratch/compose.log" || fail 'Could not render live Compose configuration.'
    sudo -n docker compose -p nandana-stores-ospos --project-directory "$compose_dir" -f "$scratch/original.yml" config --format json > "$scratch/original.json" 2>> "$scratch/compose.log" || fail 'Could not render copied Compose configuration.'
    sudo -n docker compose -p nandana-stores-ospos --project-directory "$compose_dir" -f "$scratch/candidate.yml" config --format json > "$scratch/candidate.json" 2>> "$scratch/compose.log" || fail 'Could not render candidate Compose configuration.'
    python3 - "$scratch/live.json" "$scratch/original.json" <<'PY'
import json,sys
with open(sys.argv[1]) as first, open(sys.argv[2]) as second:
    if json.load(first) != json.load(second):
        raise SystemExit('Copied Compose file resolves differently from the live configuration')
PY
    python3 "$helpers/compose-check.py" "$scratch/original.json" "$scratch/candidate.json" nandana-ospos "$tag"
    docker exec "$old_id" php spark migrate:status --no-ansi > "$scratch/before-migrations" 2> "$scratch/migration.log" || fail 'Could not read current migration status.'
    if grep -Eiq 'exception|fatal error|critical' "$scratch/before-migrations"; then fail 'Current migration status contains an error.'; fi
    awk -F '|' 'NF >= 7 && $3 ~ /[0-9]/ {v=$3; d=$6; gsub(/^[[:space:]]+|[[:space:]]+$/, "", v); gsub(/^[[:space:]]+|[[:space:]]+$/, "", d); if (v ~ /^[0-9]+$/) {rows++; if (d !~ /^[0-9][0-9][0-9][0-9]-/) pending++}} END {if (!rows || pending) exit 1}' "$scratch/before-migrations" || fail 'Current migrations are pending or cannot be verified.'
    [[ $(docker inspect -f '{{.Id}}' nandana-ospos) == "$old_id" && $(sudo -n sha256sum "$compose_file" | awk '{print $1}') == "$expected_hash" ]] || fail 'Store state changed before stopping.'
    phase=stopped
    docker stop "$old_id" > /dev/null || fail 'Could not stop the store application.'
    clients=$(docker exec "$db_id" sh -ec 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; mariadb -uroot -N -e "SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND USER NOT IN (0x73797374656d2075736572,0x6576656e745f7363686564756c6572)"')
    [[ "$clients" == 0 ]] || fail 'Other database clients are connected; cutover cannot proceed.'
    coproc LOCKER { docker exec -i "$db_id" sh -c 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; exec mariadb -uroot --batch --skip-column-names --unbuffered'; }
    locker_pid=$LOCKER_PID
    lock_active=yes
    printf 'FLUSH TABLES WITH READ LOCK; SELECT "LOCKED";\n' >&"${LOCKER[1]}"
    read -r -t 30 lock_message <&"${LOCKER[0]}" || fail 'Could not obtain the database write lock.'
    [[ "$lock_message" == LOCKED ]] || fail 'Unexpected database lock response.'
    backup_store cutover
    before_schema=$(schema_fingerprint "$db_id")
    [[ "$before_schema" =~ ^[a-f0-9]{64}$ ]] || fail 'Could not fingerprint the pre-cutover schema.'
    [[ $(schema_without_db_name "$db_id") == "$test_schema" && $(schema_without_db_name stable-test-db) == "$test_schema" ]] || fail 'Test or store schema changed during cutover preparation.'
    kill -0 "$locker_pid" 2>/dev/null || fail 'Database write lock was lost during backup.'
    [[ $(docker inspect -f '{{.Id}}' nandana-ospos) == "$old_id" && $(docker inspect -f '{{.Id}}' nandana-db) == "$db_id" && $(docker inspect -f '{{.Image}}' stable-test-ospos) == "$image" && $(sudo -n sha256sum "$compose_file" | awk '{print $1}') == "$expected_hash" && $(docker image inspect -f '{{.Id}}' "$tag") == "$image" ]] || fail 'Store or test state changed during backup.'
    owner=$(sudo -n stat -c '%u' "$compose_file"); group=$(sudo -n stat -c '%g' "$compose_file"); mode=$(sudo -n stat -c '%a' "$compose_file")
    [[ "$owner" =~ ^[0-9]+$ && "$group" =~ ^[0-9]+$ && "$mode" =~ ^[0-7]+$ ]] || fail 'Could not preserve Compose permissions.'
    temp_compose=$(sudo -n mktemp "$compose_dir/.ospos-cutover-XXXXXX")
    sudo -n install -o "$owner" -g "$group" -m "$mode" "$scratch/candidate.yml" "$temp_compose"
    [[ $(sudo -n sha256sum "$compose_file" | awk '{print $1}') == "$expected_hash" ]] || fail 'Compose file changed immediately before cutover.'
    phase=changed
    sudo -n mv -fT -- "$temp_compose" "$compose_file"
    temp_compose=''
    sudo -n docker compose -p nandana-stores-ospos --project-directory "$compose_dir" -f "$compose_file" config --quiet || fail 'Updated Compose file is invalid.'
    kill -0 "$locker_pid" 2>/dev/null || fail 'Database write lock was lost before startup.'
    phase=started
    sudo -n docker compose -p nandana-stores-ospos --project-directory "$compose_dir" -f "$compose_file" up -d --no-deps nandana-ospos > "$scratch/start.log" 2>&1 || fail 'Could not start the candidate store service.'
    printf 'UNLOCK TABLES; SELECT "UNLOCKED";\n' >&"${LOCKER[1]}"
    read -r -t 30 lock_message <&"${LOCKER[0]}" || fail 'Could not confirm release of the database write lock.'
    [[ "$lock_message" == UNLOCKED ]] || fail 'Unexpected database unlock response.'
    printf 'quit\n' >&"${LOCKER[1]}"
    wait "$locker_pid" || fail 'Database lock session failed.'
    lock_active=no
    [[ $(docker inspect -f '{{.Image}}' nandana-ospos) == "$image" && $(docker inspect -f '{{.Id}}' nandana-db) == "$db_id" ]] || fail 'Candidate image or database identity is unexpected.'
    [[ $(container_config_fingerprint nandana-ospos) == "$old_config" ]] || fail 'Candidate runtime configuration differs from the original; inspect mounts, environment, ports and networks.'
    ok=no
    for _ in {1..30}; do
      code=$(curl --silent --show-error --max-time 5 --output "$scratch/login" --write-out '%{http_code}' http://127.0.0.1:8082/login 2>/dev/null || true)
      if [[ "$code" == 200 ]] && grep -Eiq '<html' "$scratch/login" && grep -Eiq 'login|sign.in' "$scratch/login" && ! grep -Eiq 'fatal error|uncaught exception' "$scratch/login"; then ok=yes; break; fi
      sleep 1
    done
    [[ "$ok" == yes ]] || fail 'Candidate login smoke check failed.'
    docker exec nandana-ospos php spark migrate:status --no-ansi > "$scratch/after-migrations" 2>> "$scratch/migration.log" || fail 'Could not read candidate migration status.'
    grep '^|' "$scratch/before-migrations" > "$scratch/before-rows"
    grep '^|' "$scratch/after-migrations" > "$scratch/after-rows"
    cmp -s "$scratch/before-rows" "$scratch/after-rows" || fail 'Migration status changed during cutover; assess the database before recovery.'
    [[ $(schema_fingerprint "$db_id") == "$before_schema" ]] || fail 'Schema changed during cutover; assess the database before recovery.'
    migration_fingerprint=$(sha256sum "$scratch/before-rows" | awk '{print $1}')
    { printf 'promoted_at=%s\npromoted_image=%s\npromoted_db=%s\npromotion_migration_fingerprint=%s\npromotion_schema_fingerprint=%s\npromotion_backup=%s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$image" "$db_id" "$migration_fingerprint" "$before_schema" "$STORE_BACKUP_DIR"; } >> "$record"
    phase=complete
    printf 'Store %s deployed: %s\nCutover backup: %s\n' "$command" "$image" "$STORE_BACKUP_DIR"
    ;;
  *) exit 2 ;;
esac







