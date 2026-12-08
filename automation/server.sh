#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
command=${1:-}
target=${2:-}
backup_root="$HOME/ospos-toolkit-backups"
fail() { printf '%s\n' "$*" >&2; exit 1; }
container_config_fingerprint() {
    docker inspect "$1" | python3 -c 'import hashlib,json,sys; d=json.load(sys.stdin)[0]; c=d["Config"]; h=d["HostConfig"]; mounts=sorted(({k:m.get(k) for k in ("Type","Name","Source","Destination","RW","Propagation")} for m in d.get("Mounts",[])),key=lambda m:m["Destination"]); v={"env":sorted(c.get("Env") or []),"entrypoint":c.get("Entrypoint"),"cmd":c.get("Cmd"),"user":c.get("User"),"workdir":c.get("WorkingDir"),"mounts":mounts,"ports":h.get("PortBindings"),"restart":h.get("RestartPolicy"),"networks":sorted((d.get("NetworkSettings",{}).get("Networks") or {}).keys())}; print(hashlib.sha256(json.dumps(v,sort_keys=True,separators=(",",":")).encode()).hexdigest())'
}
schema_fingerprint() {
    local database_container="$1"
    docker exec "$database_container" sh -ec 'test -n "$MARIADB_DATABASE"; test -n "$MARIADB_USER"; test -n "$MARIADB_PASSWORD"; export MYSQL_PWD="$MARIADB_PASSWORD"; exec mariadb-dump --single-transaction --no-data --skip-comments --skip-dump-date --routines --triggers --user="$MARIADB_USER" --databases "$MARIADB_DATABASE"' | sed -E 's/AUTO_INCREMENT=[0-9]+/AUTO_INCREMENT=0/g' | sha256sum | awk '{print $1}'
}
backup_test() {
    local mode="$1"
    if [[ "$mode" == cutover ]]; then
      [[ $(docker inspect -f '{{.State.Running}}' stable-test-ospos) == false ]] || fail 'Test application must be stopped for cutover backup.'
    else
      [[ $(docker inspect -f '{{.State.Running}}' stable-test-ospos) == true ]] || fail 'Test application is not running.'
    fi
    [[ $(docker inspect -f '{{.State.Running}}' stable-test-db) == true ]] || fail 'Test database is not running.'
    [[ $(docker inspect -f '{{index .Config.Labels "com.docker.compose.project"}}' stable-test-ospos) == ospos-stable-test ]] || fail 'Unexpected test project.'
    env_path=$(docker inspect -f '{{range .Mounts}}{{if eq .Destination "/app/.env"}}{{.Source}}{{end}}{{end}}' stable-test-ospos)
    uploads_path=$(docker inspect -f '{{range .Mounts}}{{if eq .Destination "/app/public/uploads"}}{{.Source}}{{end}}{{end}}' stable-test-ospos)
    compose_path=$(docker inspect -f '{{index .Config.Labels "com.docker.compose.project.config_files"}}' stable-test-ospos)
    [[ "$env_path" == /opt/docker/stable-test/config/.env && "$uploads_path" == /opt/docker/stable-test/uploads && "$compose_path" == /var/lib/docker/volumes/portainer_data/_data/compose/5/docker-compose.yml ]] || fail 'Test mounts or Compose path changed; reverify the target.'
    sudo -n test -r "$env_path" && sudo -n test -r "$compose_path" && sudo -n test -d "$uploads_path" || fail 'Test files are not accessible.'
    non_transactional=$(docker exec stable-test-db sh -ec 'test -n "$MARIADB_DATABASE"; test -n "$MARIADB_USER"; test -n "$MARIADB_PASSWORD"; export MYSQL_PWD="$MARIADB_PASSWORD"; mariadb -N --user="$MARIADB_USER" --database="$MARIADB_DATABASE" -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = '\''BASE TABLE'\'' AND engine <> '\''InnoDB'\''"')
    [[ "$non_transactional" == 0 ]] || fail 'Test database contains non-transactional tables; live snapshot is unsafe.'
    dir=$(mktemp -d "$backup_root/test-$(date -u +%Y%m%dT%H%M%SZ)-XXXXXX")
    printf '%s\n' 'Backup did not complete verification.' > "$dir/INCOMPLETE"
    trap 'printf "Backup incomplete: %s\n" "$dir" >&2' ERR
    docker inspect -f '{{.Config.Image}} {{.Image}}' stable-test-ospos > "$dir/image.txt"
    read -r _ image_id < "$dir/image.txt"
    [[ "$image_id" =~ ^sha256:[a-f0-9]{64}$ ]] || fail 'Could not identify the test application image.'
    docker image save "$image_id" | gzip > "$dir/application-image.tar.gz"
    sudo -n cat "$compose_path" > "$dir/compose.yml"
    sudo -n cat "$env_path" > "$dir/app.env"
    sudo -n tar -C "$uploads_path" -czf - . > "$dir/uploads.tar.gz"
    docker exec stable-test-db sh -ec 'test -n "$MARIADB_DATABASE"; test -n "$MARIADB_USER"; test -n "$MARIADB_PASSWORD"; export MYSQL_PWD="$MARIADB_PASSWORD"; exec mariadb-dump --single-transaction --quick --routines --triggers --user="$MARIADB_USER" --databases "$MARIADB_DATABASE"' | gzip > "$dir/database.sql.gz"
    gzip -t "$dir/database.sql.gz"
    gzip -cd "$dir/database.sql.gz" | awk '/CREATE TABLE/ {found=1} END {exit !found}' || fail 'Database dump contains no CREATE TABLE statement.'
    tar -tzf "$dir/uploads.tar.gz" >/dev/null
    tar -tzf "$dir/application-image.tar.gz" >/dev/null
    tar -xOzf "$dir/application-image.tar.gz" index.json | python3 -c 'import json,sys; data=json.load(sys.stdin); assert any(item.get("digest") == sys.argv[1] for item in data.get("manifests", []))' "$image_id"
    (cd "$dir" && sha256sum image.txt compose.yml app.env uploads.tar.gz database.sql.gz application-image.tar.gz > SHA256SUMS && sha256sum -c --quiet SHA256SUMS)
    if [[ "$mode" == cutover ]]; then
      printf '%s\n' 'Stopped-application cutover backup.' > "$dir/NOTICE"
    else
      printf '%s\n' 'Live snapshot: not a stopped-application cutover backup.' > "$dir/NOTICE"
    fi
    rm -f "$dir/INCOMPLETE"
    trap - ERR
    printf 'Verified test snapshot: %s\n' "$dir"
    BACKUP_DIR="$dir"
}
case "$command" in
  preflight)
    command -v docker >/dev/null
    docker info >/dev/null 2>&1
    docker compose version >/dev/null 2>&1
    df -Pk / | awk 'NR == 2 {if ($4 < 1048576) exit 1}'
    printf '%s\n' 'Docker and disk preflight passed; target-specific checks are still required.'
    ;;
  health)
    [[ "$target" == test ]] || fail 'Only the test target is configured.'
    [[ $(docker inspect -f '{{.State.Running}}' stable-test-ospos) == true ]] || fail 'Test application is not running.'
    page=$(mktemp)
    trap 'rm -f "$page"' EXIT
    code=$(curl --silent --show-error --max-time 15 --output "$page" --write-out '%{http_code}' http://127.0.0.1:8090/login) || fail 'Test login request failed.'
    [[ "$code" == 200 ]] || fail "Test login returned HTTP $code."
    grep -Eiq '<html' "$page" && grep -Eiq 'login|sign.in' "$page" || fail 'Test login HTML was not recognized.'
    if grep -Eiq 'fatal error|uncaught exception' "$page"; then fail 'Test login page contains an error marker.'; fi
    printf '%s\n' 'Test application login smoke check passed.'
    ;;
  backup)
    [[ "$target" == test ]] || fail 'Only the test target is configured. Production backup automation is not enabled.'
    command -v flock >/dev/null
    command -v gzip >/dev/null
    mkdir -p "$backup_root"
    chmod 700 "$backup_root"
    exec 9>"$backup_root/.lock"
    flock -n 9 || fail 'Another toolkit operation holds the backup lock.'
    backup_test live
    ;;
  build)
    [[ "$target" == test ]] || fail 'Only test candidates can be built.'
    token=${3:-}; base_commit=${4:-}; source_commit=${5:-}
    [[ "$token" =~ ^[a-f0-9]{32}$ && "$base_commit" =~ ^[a-f0-9]{40}$ && "$source_commit" =~ ^[a-f0-9]{40}$ ]] || fail 'Invalid build identifiers.'
    incoming="$HOME/ospos-toolkit-incoming/$token"
    archive="$incoming/$token.tar"
    manifest="$incoming/$token.manifest"
    [[ -f "$archive" && -f "$manifest" && ! -L "$archive" && ! -L "$manifest" ]] || fail 'Candidate staging files are missing.'
    mkdir -p "$backup_root" "$HOME/ospos-toolkit-releases"
    chmod 700 "$backup_root" "$HOME/ospos-toolkit-releases"
    exec 9>"$backup_root/.lock"
    flock -n 9 || fail 'Another toolkit operation holds the lock.'
    container_id=$(docker inspect -f '{{.Id}}' stable-test-ospos)
    [[ "$container_id" =~ ^[a-f0-9]{64}$ ]] || fail 'Could not identify the test container.'
    base_image=$(docker inspect -f '{{.Image}}' "$container_id")
    [[ "$base_image" =~ ^sha256:[a-f0-9]{64}$ ]] || fail 'Could not identify the running test image.'
    [[ $(docker image inspect -f '{{.Architecture}}' "$base_image") == arm64 ]] || fail 'Test base image is not ARM64.'
    while IFS= read -r destination; do
      case "$destination" in
        /app/.env|/app/public/uploads|'') ;;
        /app|/app/*) fail 'Unexpected application mount; inspect the test target before building.' ;;
      esac
    done < <(docker inspect -f '{{range .Mounts}}{{println .Destination}}{{end}}' "$container_id")
    docker diff "$container_id" | awk '$2 ~ /^\/app\// && $2 !~ /^\/app\/writable(\/|$)/ && $2 !~ /^\/app\/public\/uploads(\/|$)/ && $2 != "/app/.env" {found=1} END {exit found}' || fail 'Running test container has application changes outside the image.'
    tag="ospos-toolkit:candidate-$token"
    if docker image inspect "$tag" >/dev/null 2>&1; then fail 'Candidate tag already exists.'; fi
    scratch=$(mktemp -d "$HOME/ospos-toolkit-releases/build-XXXXXX")
    base_tag="ospos-toolkit:base-$token"
    if docker image inspect "$base_tag" >/dev/null 2>&1; then fail 'Temporary base tag already exists.'; fi
    docker tag "$base_image" "$base_tag"
    trap 'if [[ "${build_ok:-}" != yes ]]; then docker image rm "$tag" >/dev/null 2>&1 || true; fi; docker image rm "$base_tag" >/dev/null 2>&1 || true; rm -rf "$scratch"' EXIT
    while IFS= read -r entry; do
      [[ "$entry" =~ ^app/[a-zA-Z0-9_./-]*$ && "$entry" != *..* ]] || fail 'Invalid archive path.'
    done < <(tar -tf "$archive")
    tar -xf "$archive" -C "$scratch" --no-same-owner --no-same-permissions
    printf 'FROM %s\n' "$base_tag" > "$scratch/Dockerfile"
    count=0
    while read -r old_hash new_hash path extra; do
      [[ "$old_hash" =~ ^[a-f0-9]{40}$ && "$new_hash" =~ ^[a-f0-9]{40}$ && "$path" =~ ^app/[a-zA-Z0-9_./-]+\.php$ && "$path" != *..* && "$path" != app/Database/Migrations/* && -z "${extra:-}" ]] || fail 'Invalid build manifest.'
      [[ -f "$scratch/$path" && ! -L "$scratch/$path" ]] || fail 'Candidate file is missing or is a link.'
      [[ $(tr -d '\r' < "$scratch/$path" | git hash-object --stdin) == "$new_hash" ]] || fail "Candidate source mismatch: $path"
      actual=$(docker run --rm --network none --entrypoint cat "$base_image" "/app/$path" | tr -d '\r' | git hash-object --stdin) || fail "Cannot inspect base file: $path"
      [[ "$actual" == "$old_hash" ]] || fail "Test image differs from the declared base: $path"
      running=$(docker exec "$container_id" cat "/app/$path" | tr -d '\r' | git hash-object --stdin) || fail "Cannot inspect running file: $path"
      [[ "$running" == "$old_hash" ]] || fail "Running test file differs from the declared base: $path"
      chmod 644 "$scratch/$path"
      printf 'COPY --chown=root:www-data %s /app/%s\n' "$path" "$path" >> "$scratch/Dockerfile"
      count=$((count + 1))
    done < "$manifest"
    (( count > 0 )) || fail 'Build manifest is empty.'
    [[ $(find "$scratch/app" -type f | wc -l) -eq "$count" ]] || fail 'Archive and manifest file counts differ.'
    build_log="$HOME/ospos-toolkit-releases/$token-build.log"
    if ! docker build --quiet --tag "$tag" "$scratch" > "$build_log" 2>&1; then fail "Docker build failed; inspect private server log $build_log."; fi
    [[ $(docker image inspect -f '{{.Id}}' "$base_tag") == "$base_image" ]] || fail 'Temporary base tag changed during build.'
    [[ $(docker inspect -f '{{.Id}}' stable-test-ospos) == "$container_id" ]] || fail 'Running test container changed during build.'
    image=$(docker image inspect -f '{{.Id}}' "$tag")
    [[ "$image" =~ ^sha256:[a-f0-9]{64}$ && $(docker image inspect -f '{{.Architecture}}' "$image") == arm64 ]] || fail 'Candidate image verification failed.'
    while read -r old_hash new_hash path extra; do
      docker run --rm --network none --entrypoint php "$image" -l "/app/$path" >> "$build_log" 2>&1 || fail "Candidate PHP syntax failed: $path"
    done < "$manifest"
    record="$HOME/ospos-toolkit-releases/$token.record"
    { printf 'image=%s\nbase_image=%s\nbase_commit=%s\nsource_commit=%s\ntag=%s\n' "$image" "$base_image" "$base_commit" "$source_commit" "$tag"; cat "$manifest"; } > "$record"
    build_ok=yes
    printf 'Candidate image: %s\nRelease record: %s\n' "$image" "$record"
    ;;
  release|rollback)
    [[ "$target" == test ]] || fail 'Only the test target can be deployed by this command.'
    id=${3:-}; helpers=${4:-}; script_hash=${5:-}; compatibility_ack=${6:-}
    [[ "$id" =~ ^[a-f0-9]{32}$ && "$script_hash" =~ ^[a-f0-9]{64}$ && "$helpers" == "$HOME/ospos-toolkit-incoming/$id" && -d "$helpers" && ! -L "$helpers" ]] || fail 'Invalid release or helper directory.'
    releases="$HOME/ospos-toolkit-releases"
    record="$releases/$id.record"
    plan="$releases/$id.plan"
    [[ -f "$record" && ! -L "$record" && -f "$plan" && ! -L "$plan" ]] || fail 'Release record or reviewed Compose plan is missing.'
    [[ -f "$releases/.test-cutover-enabled" && ! -L "$releases/.test-cutover-enabled" && $(cat "$releases/.test-cutover-enabled") == "$script_hash" ]] || fail 'This test cutover script is not enabled by a matching end-to-end rehearsal.'
    exec 9>"$backup_root/.lock"
    flock -n 9 || fail 'Another toolkit operation holds the lock.'
    if grep -q '^status=validation-only-retired$' "$record"; then fail 'Release is retired.'; fi
    if grep -q '^migration_required=true$' "$record"; then fail 'Migration candidates require the migration-capable release workflow.'; fi
    rollback_of=$(awk -F= '$1 == "rollback_of" {print $2}' "$record")
    if [[ "$command" == rollback ]]; then
      [[ "$rollback_of" =~ ^[a-f0-9]{32}$ && "$compatibility_ack" == acknowledged ]] || fail 'Rollback requires a prepared rollback candidate and explicit compatibility acknowledgement.'
    elif [[ -n "$rollback_of" ]]; then
      fail 'A rollback candidate must be applied with the rollback command.'
    fi
    image=$(awk -F= '$1 == "image" {print $2}' "$record")
    base=$(awk -F= '$1 == "base_image" {print $2}' "$record")
    tag=$(awk -F= '$1 == "tag" {print $2}' "$record")
    source_commit=$(awk -F= '$1 == "source_commit" {print $2}' "$record")
    base_commit=$(awk -F= '$1 == "base_commit" {print $2}' "$record")
    [[ "$image" =~ ^sha256:[a-f0-9]{64}$ && "$base" =~ ^sha256:[a-f0-9]{64}$ && "$source_commit" =~ ^[a-f0-9]{40}$ && "$base_commit" =~ ^[a-f0-9]{40}$ && "$tag" == "ospos-toolkit:candidate-$id" ]] || fail 'Invalid release record.'
    [[ $(awk -F= '$1 == "smoke_image" {v=$2} END {print v}' "$record") == "$image" ]] || fail 'Candidate has not passed isolated smoke testing.'
    [[ $(awk -F= '$1 == "validation_commit" {v=$2} END {print v}' "$record") == "$source_commit" && $(awk -F= '$1 == "validation_base" {v=$2} END {print v}' "$record") == "$base_commit" ]] || fail 'Matching test validation evidence is missing.'
    profile=$(awk -F= '$1 == "validation_profile" {v=$2} END {print v}' "$record")
    [[ "$profile" =~ ^(quick|standard|full)$ ]] || fail 'Validation profile is missing.'
    [[ $(awk -F= '$1 == "image" {print $2}' "$plan") == "$image" && $(awk -F= '$1 == "base_image" {print $2}' "$plan") == "$base" ]] || fail 'Compose plan does not match the release.'
    old_id=$(docker inspect -f '{{.Id}}' stable-test-ospos)
    db_id=$(docker inspect -f '{{.Id}}' stable-test-db)
    [[ "$old_id" =~ ^[a-f0-9]{64}$ && "$db_id" =~ ^[a-f0-9]{64}$ ]] || fail 'Test containers could not be identified.'
    [[ $(awk -F= '$1 == "container" {print $2}' "$plan") == "$old_id" && $(docker inspect -f '{{.Image}}' "$old_id") == "$base" ]] || fail 'Test container changed since planning.'
    [[ $(docker image inspect -f '{{.Id}}' "$tag") == "$image" ]] || fail 'Candidate tag changed since testing.'
    compose_dir=/var/lib/docker/volumes/portainer_data/_data/compose/5
    compose_file="$compose_dir/docker-compose.yml"
    [[ $(docker inspect -f '{{index .Config.Labels "com.docker.compose.project"}}' "$old_id") == ospos-stable-test && $(docker inspect -f '{{index .Config.Labels "com.docker.compose.project.config_files"}}' "$old_id") == "$compose_file" ]] || fail 'Unexpected test Compose project.'
    sudo -n test -f "$compose_file" && ! sudo -n test -L "$compose_file" || fail 'Compose file is missing or is a symlink.'
    expected_hash=$(awk -F= '$1 == "compose_sha256" {print $2}' "$plan")
    [[ "$expected_hash" =~ ^[a-f0-9]{64}$ && $(sudo -n sha256sum "$compose_file" | awk '{print $1}') == "$expected_hash" ]] || fail 'Compose file changed since planning.'
    docker diff "$old_id" | awk '$2 ~ /^\/app\// && $2 !~ /^\/app\/writable(\/|$)/ && $2 !~ /^\/app\/public\/uploads(\/|$)/ && $2 != "/app/.env" {found=1} END {exit found}' || fail 'Test container has application changes outside its image.'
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
        if [[ $(docker inspect -f '{{.Id}}' stable-test-ospos 2>/dev/null || true) == "$old_id" && $(sudo -n sha256sum "$compose_file" 2>/dev/null | awk '{print $1}') == "$expected_hash" ]]; then
          docker start "$old_id" >/dev/null 2>&1 || printf 'Could not restart unchanged test application; inspect it manually.\n' >&2
        else
          printf 'Test application was not restarted because its container or Compose file changed.\n' >&2
        fi
      elif (( status != 0 )) && [[ "$phase" != preflight ]]; then
        current=$(docker inspect -f '{{.Image}}' stable-test-ospos 2>/dev/null || true)
        if [[ "$current" == "$image" ]]; then docker stop stable-test-ospos >/dev/null 2>&1 || true; fi
        printf 'Cutover did not complete. Test application is left stopped for recovery; do not restore the database without assessing new writes. Backup: %s\n' "${BACKUP_DIR:-not-created}" >&2
      fi
      rm -rf "$scratch" || status=1
      exit "$status"
    }
    trap cleanup_cutover EXIT
    trap 'exit 1' HUP INT TERM
    sudo -n cat "$compose_file" > "$scratch/original.yml"
    python3 "$helpers/compose-image.py" "$scratch/original.yml" "$scratch/candidate.yml" stable-test-ospos "$tag"
    sudo -n docker compose -p ospos-stable-test --project-directory "$compose_dir" -f "$compose_file" config --format json > "$scratch/live.json" 2> "$scratch/compose.log" || fail 'Could not render live Compose configuration.'
    sudo -n docker compose -p ospos-stable-test --project-directory "$compose_dir" -f "$scratch/original.yml" config --format json > "$scratch/original.json" 2>> "$scratch/compose.log" || fail 'Could not render copied Compose configuration.'
    sudo -n docker compose -p ospos-stable-test --project-directory "$compose_dir" -f "$scratch/candidate.yml" config --format json > "$scratch/candidate.json" 2>> "$scratch/compose.log" || fail 'Could not render candidate Compose configuration.'
    python3 - "$scratch/live.json" "$scratch/original.json" <<'PY'
import json,sys
with open(sys.argv[1]) as first, open(sys.argv[2]) as second:
    if json.load(first) != json.load(second):
        raise SystemExit('Copied Compose file resolves differently from the live configuration')
PY
    python3 "$helpers/compose-check.py" "$scratch/original.json" "$scratch/candidate.json" stable-test-ospos "$tag"
    docker exec "$old_id" php spark migrate:status --no-ansi > "$scratch/before-migrations" 2> "$scratch/migration.log" || fail 'Could not read current migration status.'
    if grep -Eiq 'exception|fatal error|critical' "$scratch/before-migrations"; then fail 'Current migration status contains an error.'; fi
    awk -F '|' 'NF >= 7 && $3 ~ /[0-9]/ {v=$3; d=$6; gsub(/^[[:space:]]+|[[:space:]]+$/, "", v); gsub(/^[[:space:]]+|[[:space:]]+$/, "", d); if (v ~ /^[0-9]+$/) {rows++; if (d !~ /^[0-9][0-9][0-9][0-9]-/) pending++}} END {if (!rows || pending) exit 1}' "$scratch/before-migrations" || fail 'Current migrations are pending or cannot be verified.'
    [[ $(docker inspect -f '{{.Id}}' stable-test-ospos) == "$old_id" && $(sudo -n sha256sum "$compose_file" | awk '{print $1}') == "$expected_hash" ]] || fail 'Test state changed before stopping.'
    phase=stopped
    docker stop "$old_id" > /dev/null || fail 'Could not stop the test application.'
    clients=$(docker exec "$db_id" sh -ec 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; mariadb -uroot -N -e "SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND USER NOT IN (0x73797374656d2075736572,0x6576656e745f7363686564756c6572)"')
    [[ "$clients" == 0 ]] || fail 'Other database clients are connected; cutover cannot proceed.'
    coproc LOCKER { docker exec -i "$db_id" sh -c 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; exec mariadb -uroot --batch --skip-column-names --unbuffered'; }
    locker_pid=$LOCKER_PID
    lock_active=yes
    printf 'FLUSH TABLES WITH READ LOCK; SELECT "LOCKED";\n' >&"${LOCKER[1]}"
    read -r -t 30 lock_message <&"${LOCKER[0]}" || fail 'Could not obtain the database write lock.'
    [[ "$lock_message" == LOCKED ]] || fail 'Unexpected database lock response.'
    backup_test cutover
    before_schema=$(schema_fingerprint "$db_id")
    [[ "$before_schema" =~ ^[a-f0-9]{64}$ ]] || fail 'Could not fingerprint the pre-cutover schema.'
    kill -0 "$locker_pid" 2>/dev/null || fail 'Database write lock was lost during backup.'
    [[ $(docker inspect -f '{{.Id}}' stable-test-ospos) == "$old_id" && $(docker inspect -f '{{.Id}}' stable-test-db) == "$db_id" && $(sudo -n sha256sum "$compose_file" | awk '{print $1}') == "$expected_hash" && $(docker image inspect -f '{{.Id}}' "$tag") == "$image" ]] || fail 'Test state changed during backup.'
    owner=$(sudo -n stat -c '%u' "$compose_file"); group=$(sudo -n stat -c '%g' "$compose_file"); mode=$(sudo -n stat -c '%a' "$compose_file")
    [[ "$owner" =~ ^[0-9]+$ && "$group" =~ ^[0-9]+$ && "$mode" =~ ^[0-7]+$ ]] || fail 'Could not preserve Compose permissions.'
    temp_compose=$(sudo -n mktemp "$compose_dir/.ospos-cutover-XXXXXX")
    sudo -n install -o "$owner" -g "$group" -m "$mode" "$scratch/candidate.yml" "$temp_compose"
    [[ $(sudo -n sha256sum "$compose_file" | awk '{print $1}') == "$expected_hash" ]] || fail 'Compose file changed immediately before cutover.'
    phase=changed
    sudo -n mv -fT -- "$temp_compose" "$compose_file"
    temp_compose=''
    sudo -n docker compose -p ospos-stable-test --project-directory "$compose_dir" -f "$compose_file" config --quiet || fail 'Updated Compose file is invalid.'
    kill -0 "$locker_pid" 2>/dev/null || fail 'Database write lock was lost before startup.'
    phase=started
    sudo -n docker compose -p ospos-stable-test --project-directory "$compose_dir" -f "$compose_file" up -d --no-deps stable-test-ospos > "$scratch/start.log" 2>&1 || fail 'Could not start the candidate test service.'
    printf 'UNLOCK TABLES; SELECT "UNLOCKED";\n' >&"${LOCKER[1]}"
    read -r -t 30 lock_message <&"${LOCKER[0]}" || fail 'Could not confirm release of the database write lock.'
    [[ "$lock_message" == UNLOCKED ]] || fail 'Unexpected database unlock response.'
    printf 'quit\n' >&"${LOCKER[1]}"
    wait "$locker_pid" || fail 'Database lock session failed.'
    lock_active=no
    [[ $(docker inspect -f '{{.Image}}' stable-test-ospos) == "$image" && $(docker inspect -f '{{.Id}}' stable-test-db) == "$db_id" ]] || fail 'Candidate image or database identity is unexpected.'
    [[ $(container_config_fingerprint stable-test-ospos) == "$old_config" ]] || fail 'Candidate runtime configuration differs from the original; inspect mounts, environment, ports and networks.'
    ok=no
    for _ in {1..30}; do
      code=$(curl --silent --show-error --max-time 5 --output "$scratch/login" --write-out '%{http_code}' http://127.0.0.1:8090/login 2>/dev/null || true)
      if [[ "$code" == 200 ]] && grep -Eiq '<html' "$scratch/login" && grep -Eiq 'login|sign.in' "$scratch/login" && ! grep -Eiq 'fatal error|uncaught exception' "$scratch/login"; then ok=yes; break; fi
      sleep 1
    done
    [[ "$ok" == yes ]] || fail 'Candidate login smoke check failed.'
    docker exec stable-test-ospos php spark migrate:status --no-ansi > "$scratch/after-migrations" 2>> "$scratch/migration.log" || fail 'Could not read candidate migration status.'
    grep '^|' "$scratch/before-migrations" > "$scratch/before-rows"
    grep '^|' "$scratch/after-migrations" > "$scratch/after-rows"
    cmp -s "$scratch/before-rows" "$scratch/after-rows" || fail 'Migration status changed during cutover; assess the database before recovery.'
    [[ $(schema_fingerprint "$db_id") == "$before_schema" ]] || fail 'Schema changed during cutover; assess the database before recovery.'
    migration_fingerprint=$(sha256sum "$scratch/before-rows" | awk '{print $1}')
    { printf 'deployed_at=%s\ndeployed_image=%s\ndeployed_db=%s\nmigration_fingerprint=%s\nschema_fingerprint=%s\ncutover_backup=%s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$image" "$db_id" "$migration_fingerprint" "$before_schema" "$BACKUP_DIR"; } >> "$record"
    phase=complete
    printf 'Test %s deployed: %s\nCutover backup: %s\n' "$command" "$image" "$BACKUP_DIR"
    ;;
  promotion-check)
    id=${3:-}
    [[ "$id" =~ ^[a-f0-9]{32}$ ]] || fail 'Supply a valid test release ID.'
    case "$target" in
      nandana-stores) app=nandana-ospos; db=nandana-db; project=nandana-stores-ospos ;;
      thimira) fail 'Thimira containers are unavailable; its configuration must be reverified.' ;;
      *) fail 'Unsupported production target.' ;;
    esac
    record="$HOME/ospos-toolkit-releases/$id.record"
    [[ -f "$record" && ! -L "$record" ]] || fail 'Test release record not found.'
    exec 9>"$backup_root/.lock"
    flock -n 9 || fail 'Another toolkit operation holds the lock.'
    image=$(awk -F= '$1 == "deployed_image" {v=$2} END {print v}' "$record")
    base=$(awk -F= '$1 == "base_image" {print $2}' "$record")
    tag=$(awk -F= '$1 == "tag" {print $2}' "$record")
    [[ "$image" =~ ^sha256:[a-f0-9]{64}$ && "$base" =~ ^sha256:[a-f0-9]{64}$ && "$tag" == "ospos-toolkit:candidate-$id" ]] || fail 'Release is not recorded as deployed to test.'
    [[ $(docker inspect -f '{{.Image}}' stable-test-ospos) == "$image" && $(docker image inspect -f '{{.Id}}' "$tag") == "$image" ]] || fail 'The exact recorded candidate is not currently running on test.'
    docker inspect "$app" "$db" >/dev/null 2>&1 || fail "Target containers for $target are unavailable; reverify the target."
    [[ $(docker inspect -f '{{.State.Running}}' "$app") == true && $(docker inspect -f '{{.State.Running}}' "$db") == true ]] || fail 'Target application or database is not running.'
    if [[ -n "$project" ]]; then [[ $(docker inspect -f '{{index .Config.Labels "com.docker.compose.project"}}' "$app") == "$project" ]] || fail 'Target Compose project differs from the verified configuration.'; fi
    [[ $(docker inspect -f '{{index .Config.Labels "com.docker.compose.project.config_files"}}' "$app") == /var/lib/docker/volumes/portainer_data/_data/compose/3/docker-compose.yml ]] || fail 'Target Compose file changed.'
    [[ $(docker inspect -f '{{range .Mounts}}{{if eq .Destination "/app/.env"}}{{.Source}}{{end}}{{end}}' "$app") == /opt/docker/ospos/nandana-stores/.env ]] || fail 'Target configuration mount changed.'
    [[ $(docker inspect -f '{{range .Mounts}}{{if eq .Destination "/app/public/uploads"}}{{.Source}}{{end}}{{end}}' "$app") == /var/lib/docker/volumes/nandana-stores-ospos_nandana_uploads/_data ]] || fail 'Target uploads mount changed.'
    [[ $(docker inspect -f '{{range .Mounts}}{{if eq .Destination "/app/writable/logs"}}{{.Source}}{{end}}{{end}}' "$app") == /var/lib/docker/volumes/nandana-stores-ospos_nandana_logs/_data ]] || fail 'Target logs mount changed.'
    docker exec "$app" sh -c 'test "$MYSQL_HOST_NAME" = nandana-db' || fail 'Target application database host is unexpected.'
    [[ $(docker inspect -f '{{.Image}}' "$app") == "$base" ]] || fail 'Target image differs from the candidate base; a target-specific upgrade and isolated migration rehearsal are required.'
    docker diff "$app" | awk '$2 ~ /^\/app\// && $2 !~ /^\/app\/writable(\/|$)/ && $2 !~ /^\/app\/public\/uploads(\/|$)/ && $2 != "/app/.env" {found=1} END {exit found}' || fail 'Target has application changes outside its image.'
    scratch=$(mktemp -d "$HOME/ospos-toolkit-releases/promotion-check-XXXXXX")
    trap 'rm -rf "$scratch"' EXIT
    for pair in "test:stable-test-ospos" "target:$app"; do
      name=${pair%%:*}; container=${pair#*:}
      docker exec "$container" php spark migrate:status --no-ansi > "$scratch/$name.status" 2> "$scratch/$name.error" || fail "Could not inspect $name migration status."
      if grep -Eiq 'exception|fatal error|critical' "$scratch/$name.status"; then fail "$name migration status contains an error."; fi
      awk -F '|' 'NF >= 7 && $3 ~ /[0-9]/ {n=$2; v=$3; f=$4; d=$6; for (i=1;i<=4;i++) {if(i==1) x=n; else if(i==2) x=v; else if(i==3) x=f; else x=d; gsub(/^[[:space:]]+|[[:space:]]+$/, "", x); if(i==1)n=x; else if(i==2)v=x; else if(i==3)f=x; else d=x} if(v ~ /^[0-9]+$/){rows++; if(d !~ /^[0-9][0-9][0-9][0-9]-/) pending++; print n "|" v "|" f}} END {if(!rows || pending) exit 1}' "$scratch/$name.status" | sort > "$scratch/$name.rows" || fail "$name has pending or unreadable migrations."
    done
    cmp -s "$scratch/test.rows" "$scratch/target.rows" || fail 'Target migration versions differ from test; a target-specific upgrade rehearsal is required.'
    schema_without_db_name() {
      docker exec "$1" sh -ec 'test -n "$MARIADB_DATABASE"; test -n "$MARIADB_USER"; test -n "$MARIADB_PASSWORD"; export MYSQL_PWD="$MARIADB_PASSWORD"; exec mariadb-dump --single-transaction --no-data --skip-comments --skip-dump-date --routines --triggers --user="$MARIADB_USER" "$MARIADB_DATABASE"' | sed -E 's/ AUTO_INCREMENT=[0-9]+//g' | sha256sum | awk '{print $1}'
    }
    test_schema=$(schema_without_db_name stable-test-db)
    target_schema=$(schema_without_db_name "$db")
    [[ "$test_schema" =~ ^[a-f0-9]{64}$ && "$test_schema" == "$target_schema" ]] || fail 'Target schema differs from test; a target-specific upgrade rehearsal is required.'
    printf 'Read-only promotion checks passed for %s and image %s. No production deployment was performed.\n' "$target" "$image"
    ;;
  prepare-rollback)
    [[ "$target" == test ]] || fail 'Only test rollbacks can be prepared.'
    previous_id=${3:-}
    [[ "$previous_id" =~ ^[a-f0-9]{32}$ ]] || fail 'Invalid deployed release ID.'
    releases="$HOME/ospos-toolkit-releases"
    previous="$releases/$previous_id.record"
    [[ -f "$previous" && ! -L "$previous" ]] || fail 'Deployed release record not found.'
    exec 9>"$backup_root/.lock"
    flock -n 9 || fail 'Another toolkit operation holds the lock.'
    current_image=$(awk -F= '$1 == "deployed_image" {v=$2} END {print v}' "$previous")
    old_image=$(awk -F= '$1 == "base_image" {print $2}' "$previous")
    current_commit=$(awk -F= '$1 == "source_commit" {print $2}' "$previous")
    old_commit=$(awk -F= '$1 == "base_commit" {print $2}' "$previous")
    expected_db=$(awk -F= '$1 == "deployed_db" {v=$2} END {print v}' "$previous")
    expected_migrations=$(awk -F= '$1 == "migration_fingerprint" {v=$2} END {print v}' "$previous")
    expected_schema=$(awk -F= '$1 == "schema_fingerprint" {v=$2} END {print v}' "$previous")
    [[ "$current_image" =~ ^sha256:[a-f0-9]{64}$ && "$old_image" =~ ^sha256:[a-f0-9]{64}$ && "$current_commit" =~ ^[a-f0-9]{40}$ && "$old_commit" =~ ^[a-f0-9]{40}$ && "$expected_db" =~ ^[a-f0-9]{64}$ && "$expected_migrations" =~ ^[a-f0-9]{64}$ && "$expected_schema" =~ ^[a-f0-9]{64}$ ]] || fail 'Deployed release lacks rollback metadata.'
    [[ $(docker inspect -f '{{.Image}}' stable-test-ospos) == "$current_image" && $(docker inspect -f '{{.Id}}' stable-test-db) == "$expected_db" ]] || fail 'Current test application or database differs from the deployed release.'
    [[ $(docker image inspect -f '{{.Architecture}}' "$old_image") == arm64 ]] || fail 'Previous ARM64 image is unavailable.'
    scratch=$(mktemp -d "$releases/rollback-XXXXXX")
    trap 'rm -rf "$scratch"' EXIT
    docker exec stable-test-ospos php spark migrate:status --no-ansi > "$scratch/migrations" 2> "$scratch/error.log" || fail 'Could not inspect current migration status.'
    if grep -Eiq 'exception|fatal error|critical' "$scratch/migrations"; then fail 'Current migration status contains an error.'; fi
    grep '^|' "$scratch/migrations" > "$scratch/rows" || fail 'Current migration status is missing.'
    [[ $(sha256sum "$scratch/rows" | awk '{print $1}') == "$expected_migrations" ]] || fail 'Migration status changed since deployment; manual recovery is required.'
    [[ $(schema_fingerprint "$expected_db") == "$expected_schema" ]] || fail 'Schema changed since deployment; manual recovery is required.'
    [[ $(docker inspect -f '{{.Image}}' stable-test-ospos) == "$current_image" && $(docker inspect -f '{{.Id}}' stable-test-db) == "$expected_db" ]] || fail 'Test state changed while preparing rollback.'
    new_id=$(openssl rand -hex 16)
    tag="ospos-toolkit:candidate-$new_id"
    if docker image inspect "$tag" >/dev/null 2>&1 || [[ -e "$releases/$new_id.record" ]]; then fail 'Rollback candidate ID collision.'; fi
    trap 'if [[ "${rollback_recorded:-}" != yes ]]; then docker image rm "$tag" >/dev/null 2>&1 || true; fi; rm -rf "$scratch"' EXIT
    docker tag "$old_image" "$tag"
    if [[ $(docker image inspect -f '{{.Id}}' "$tag") != "$old_image" ]]; then docker image rm "$tag" >/dev/null 2>&1 || true; fail 'Rollback candidate image verification failed.'; fi
    { printf 'image=%s\nbase_image=%s\nbase_commit=%s\nsource_commit=%s\ntag=%s\nrollback_of=%s\n' "$old_image" "$current_image" "$current_commit" "$old_commit" "$tag" "$previous_id"; } > "$releases/$new_id.record"
    rollback_recorded=yes
    printf 'Rollback candidate: %s\n' "$new_id"
    printf '%s\n' 'No database was restored and no service was changed. Validate, smoke-test and plan this candidate before rollback.'
    ;;
  attest)
    [[ "$target" == test ]] || fail 'Only test candidates can be attested.'
    id=${3:-}; base_commit=${4:-}; source_commit=${5:-}; profile=${6:-}
    [[ "$id" =~ ^[a-f0-9]{32}$ && "$base_commit" =~ ^[a-f0-9]{40}$ && "$source_commit" =~ ^[a-f0-9]{40}$ && "$profile" =~ ^(quick|standard|full)$ ]] || fail 'Invalid validation evidence.'
    record="$HOME/ospos-toolkit-releases/$id.record"
    [[ -f "$record" && ! -L "$record" ]] || fail 'Release record not found.'
    exec 9>"$backup_root/.lock"
    flock -n 9 || fail 'Another toolkit operation holds the lock.'
    if grep -q '^status=validation-only-retired$' "$record"; then fail 'Release is retired.'; fi
    [[ $(awk -F= '$1 == "base_commit" {print $2}' "$record") == "$base_commit" && $(awk -F= '$1 == "source_commit" {print $2}' "$record") == "$source_commit" ]] || fail 'Validation commits differ from the release record.'
    { printf 'validation_base=%s\nvalidation_commit=%s\nvalidation_profile=%s\nvalidation_at=%s\n' "$base_commit" "$source_commit" "$profile" "$(date -u +%Y-%m-%dT%H:%M:%SZ)"; } >> "$record"
    printf 'Validation evidence recorded for release %s.\n' "$id"
    ;;
  rehearse)
    [[ "$target" == test ]] || fail 'Only test snapshots can be rehearsed.'
    backup=${3:-}
    [[ "$backup" == "$backup_root"/test-* && -d "$backup" && ! -L "$backup" ]] || fail 'Supply a test backup directory under the toolkit backup root.'
    [[ ! -e "$backup/INCOMPLETE" ]] || fail 'Backup is marked incomplete.'
    command -v openssl >/dev/null
    exec 9>"$backup_root/.lock"
    flock -n 9 || fail 'Another toolkit operation holds the backup lock.'
    (cd "$backup" && sha256sum -c --quiet SHA256SUMS)
    gzip -t "$backup/database.sql.gz"
    expected_count=$(gzip -cd "$backup/database.sql.gz" | awk '/^CREATE TABLE / {count++} END {print count+0}')
    [[ "$expected_count" -gt 0 ]] || fail 'Database dump contains no application table definitions.'
    image=$(docker inspect -f '{{.Image}}' stable-test-db)
    [[ "$image" =~ ^sha256:[a-f0-9]{64}$ ]] || fail 'Could not identify the test database image.'
    scratch=$(mktemp -d "$backup_root/rehearsal-XXXXXX")
    name="ospos-restore-rehearsal-$(basename "$scratch" | cut -d- -f2)"
    cleanup() {
      local cleanup_failed=0
      if [[ "${created:-}" == yes ]] && ! docker rm -fv "$name" >/dev/null 2>&1; then
        printf 'Remove rehearsal container %s and its anonymous volumes manually.\n' "$name" >&2
        cleanup_failed=1
      fi
      rm -f "$scratch/env" "$scratch/server.log" || cleanup_failed=1
      if ! rmdir "$scratch" 2>/dev/null; then
        printf 'Inspect and remove rehearsal directory %s manually.\n' "$scratch" >&2
        cleanup_failed=1
      fi
      if (( cleanup_failed )); then exit 1; fi
    }
    trap cleanup EXIT
    password=$(openssl rand -hex 24)
    printf 'MARIADB_ROOT_PASSWORD=%s\n' "$password" > "$scratch/env"
    unset password
    if docker inspect "$name" >/dev/null 2>&1; then fail 'Rehearsal container name already exists.'; fi
    created=yes
    docker run -d --name "$name" --network none --env-file "$scratch/env" "$image" > /dev/null
    ready=no
    for _ in {1..90}; do
      if docker exec "$name" sh -c 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; mariadb --protocol=tcp -h 127.0.0.1 -uroot -N -e "SELECT 1"' > /dev/null 2>&1; then ready=yes; break; fi
      sleep 1
    done
    [[ "$ready" == yes ]] || fail 'Disposable database did not become ready.'
    gzip -cd "$backup/database.sql.gz" | docker exec -i "$name" sh -c 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; exec mariadb -uroot' > "$scratch/server.log" 2>&1 || { grep -oE 'ERROR [0-9]+ \([A-Z0-9]+\)' "$scratch/server.log" >&2 || true; fail 'Import into disposable database failed.'; }
    count=$(docker exec "$name" sh -c 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; mariadb -uroot -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema NOT IN (0x696e666f726d6174696f6e5f736368656d61,0x6d7973716c,0x706572666f726d616e63655f736368656d61,0x737973)"')
    [[ "$count" =~ ^[0-9]+$ && "$count" -gt 0 ]] || fail 'Restored database contains no application tables.'
    [[ "$count" == "$expected_count" ]] || fail "Restored table count differs from dump ($count versus $expected_count)."
    printf 'Isolated database import passed (%s tables, matching dump). Schema details and business data were not compared.\n' "$count"
    ;;
  verify)
    [[ "$target" == test ]] || fail 'Only test snapshots can be verified.'
    dir=${3:-}
    [[ "$dir" == "$backup_root"/test-* && -d "$dir" && ! -L "$dir" ]] || fail 'Supply a test backup directory under the toolkit backup root.'
    [[ ! -e "$dir/INCOMPLETE" ]] || fail 'Backup is marked incomplete.'
    [[ -f "$dir/SHA256SUMS" && ! -L "$dir/SHA256SUMS" ]] || fail 'Snapshot checksums are missing or are a link.'
    exec 9>"$backup_root/.lock"
    flock -n 9 || fail 'Another toolkit operation holds the backup lock.'
    for file in image.txt compose.yml app.env uploads.tar.gz database.sql.gz; do
      [[ -f "$dir/$file" && ! -L "$dir/$file" ]] || fail 'Required snapshot file is missing or is a link.'
      [[ $(grep -Ec "^[a-f0-9]{64}  ${file//./\.}$" "$dir/SHA256SUMS" || true) == 1 ]] || fail 'Required snapshot checksum is missing or duplicated.'
    done
    (cd "$dir" && sha256sum -c --quiet SHA256SUMS)
    gzip -t "$dir/database.sql.gz"
    gzip -cd "$dir/database.sql.gz" | awk '/CREATE TABLE/ {found=1} END {exit !found}'
    tar -tzf "$dir/uploads.tar.gz" >/dev/null
    if [[ -f "$dir/application-image.tar.gz" ]]; then
      [[ ! -L "$dir/application-image.tar.gz" && $(grep -Ec '^[a-f0-9]{64}  application-image\.tar\.gz$' "$dir/SHA256SUMS" || true) == 1 ]] || fail 'Image archive checksum is missing or duplicated.'
      read -r _ image_id < "$dir/image.txt"
      [[ "$image_id" =~ ^sha256:[a-f0-9]{64}$ ]] || fail 'Invalid saved image ID.'
      tar -tzf "$dir/application-image.tar.gz" >/dev/null
      tar -xOzf "$dir/application-image.tar.gz" index.json | python3 -c 'import json,sys; data=json.load(sys.stdin); assert any(item.get("digest") == sys.argv[1] for item in data.get("manifests", []))' "$image_id"
    else
      printf '%s\n' 'Legacy snapshot does not include an application image archive.'
    fi
    printf 'Verified test snapshot: %s\n' "$dir"
    ;;
  *) printf '%s\n' 'Usage: server.sh preflight | health test | backup test | verify test BACKUP_DIRECTORY | rehearse test BACKUP_DIRECTORY' >&2; exit 2 ;;
esac






































