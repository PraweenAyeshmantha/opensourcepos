#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
target=${1:-}; id=${2:-}; helpers=${3:-}; bundle_hash=${4:-}; approval=${5:-}; compatibility=${6:-}; migration_ack=${7:-}
root="$HOME/ospos-toolkit-backups"; releases="$HOME/ospos-toolkit-releases"
fail() { printf '%s\n' "$*" >&2; exit 1; }
[[ "$id" =~ ^[a-f0-9]{32}$ && "$bundle_hash" =~ ^[a-f0-9]{64}$ && "$helpers" == "$HOME/ospos-toolkit-incoming/$id" && -d "$helpers" && ! -L "$helpers" ]] || fail 'Invalid migration release or helper directory.'
[[ "$migration_ack" == acknowledged ]] || fail 'Explicit migration and recovery acknowledgement is required.'
marker="$releases/.migration-cutover-enabled"
[[ -f "$marker" && ! -L "$marker" && $(cat "$marker") == "$bundle_hash" ]] || fail 'Migration cutover bundle has not passed the required rehearsal.'
[[ -f "$helpers/schema-objects.sh" && ! -L "$helpers/schema-objects.sh" ]] || fail 'Schema-object helper is missing.'
source "$helpers/schema-objects.sh"
case "$target" in
 test) app=stable-test-ospos; db=stable-test-db; project=ospos-stable-test; compose_dir=/var/lib/docker/volumes/portainer_data/_data/compose/5; env_path=/opt/docker/stable-test/config/.env; uploads=/opt/docker/stable-test/uploads; network=ospos-stable-test_stable_test_internal; port=8090; prefix=test ;;
 nandana-stores) [[ "$approval" == approved ]] || fail 'Explicit production approval is required.'; app=nandana-ospos; db=nandana-db; project=nandana-stores-ospos; compose_dir=/var/lib/docker/volumes/portainer_data/_data/compose/3; env_path=/opt/docker/ospos/nandana-stores/.env; uploads=/var/lib/docker/volumes/nandana-stores-ospos_nandana_uploads/_data; network=nandana-stores-ospos_nandana_internal; port=8082; prefix=nandana-stores ;;
 *) fail 'Unsupported migration target.' ;;
esac
record="$releases/$id.record"; manifest="$releases/$id.manifest.json"; evidence="$releases/$id-$prefix-migration.evidence"; plan="$releases/$id-$prefix-migration.plan"; compose_file="$compose_dir/docker-compose.yml"
for file in "$record" "$manifest" "$evidence" "$plan"; do [[ -f "$file" && ! -L "$file" ]] || fail 'Migration release evidence is missing.'; done
field() { awk -F= -v key="$2" '$1 == key {v=$2} END {print v}' "$1"; }
image=$(field "$record" image); tag=$(field "$record" tag); base=$(field "$evidence" base); manifest_hash=$(field "$record" manifest_sha256)
[[ $(field "$record" migration_required) == true && $(field "$record" validation_profile) == full ]] || fail 'Full validation and a migration candidate are required.'
[[ "$image" =~ ^sha256:[a-f0-9]{64}$ && "$base" =~ ^sha256:[a-f0-9]{64}$ && "$tag" == "ospos-toolkit:candidate-$id" && "$manifest_hash" =~ ^[a-f0-9]{64}$ ]] || fail 'Invalid migration candidate.'
[[ $(field "$record" base_commit) =~ ^[a-f0-9]{40}$ && $(field "$record" source_commit) =~ ^[a-f0-9]{40}$ ]] || fail 'Candidate commit identities are missing.'
[[ $(field "$record" validation_base) == "$(field "$record" base_commit)" && $(field "$record" validation_commit) == "$(field "$record" source_commit)" ]] || fail 'Validation commits do not match the release.'
[[ $(sha256sum "$manifest" | awk '{print $1}') == "$manifest_hash" && $(field "$evidence" manifest_sha256) == "$manifest_hash" ]] || fail 'Migration manifest changed.'
[[ $(field "$evidence" target) == "$target" && $(field "$evidence" image) == "$image" && $(field "$plan" target) == "$target" && $(field "$plan" image) == "$image" && $(field "$plan" base) == "$base" ]] || fail 'Plan or rehearsal does not match the release.'
[[ $(sha256sum "$evidence" | awk '{print $1}') == "$(field "$plan" evidence_sha256)" ]] || fail 'Migration rehearsal changed since planning.'
snapshot=$(field "$evidence" backup); snapshot_hash=$(field "$evidence" backup_sha256)
[[ "$snapshot" == "$root/$prefix-"* && -d "$snapshot" && ! -L "$snapshot" && ! -e "$snapshot/INCOMPLETE" && "$snapshot_hash" =~ ^[a-f0-9]{64}$ ]] || fail 'Migration rehearsal snapshot is missing.'
[[ $(sha256sum "$snapshot/SHA256SUMS" | awk '{print $1}') == "$snapshot_hash" ]] || fail 'Migration rehearsal snapshot changed.'
(cd "$snapshot" && sha256sum -c --quiet SHA256SUMS) || fail 'Migration snapshot integrity check failed.'
if [[ "$target" == nandana-stores ]]; then
 [[ $(field "$record" deployed_image) == "$image" && $(docker inspect -f '{{.Image}}' stable-test-ospos) == "$image" ]] || fail 'Exact candidate is not deployed on test.'
 if [[ "$base" != "$(field "$record" base_image)" ]]; then [[ "$compatibility" == acknowledged ]] || fail 'Different store base requires compatibility acknowledgement.'; fi
fi
exec 9>"$root/.lock"; flock -n 9 || fail 'Another toolkit operation holds the lock.'
old_id=$(docker inspect -f '{{.Id}}' "$app"); db_id=$(docker inspect -f '{{.Id}}' "$db")
[[ "$old_id" =~ ^[a-f0-9]{64}$ && "$db_id" =~ ^[a-f0-9]{64}$ && "$old_id" == "$(field "$plan" container)" && $(docker inspect -f '{{.Image}}' "$old_id") == "$base" ]] || fail 'Target changed since planning.'
[[ $(docker image inspect -f '{{.Id}}' "$tag") == "$image" ]] || fail 'Candidate image tag changed.'
[[ $(docker inspect -f '{{index .Config.Labels "com.docker.compose.project"}}' "$old_id") == "$project" && $(docker inspect -f '{{index .Config.Labels "com.docker.compose.project.config_files"}}' "$old_id") == "$compose_file" ]] || fail 'Target Compose identity changed.'
[[ $(docker inspect -f '{{range .Mounts}}{{if eq .Destination "/app/.env"}}{{.Source}}{{end}}{{end}}' "$old_id") == "$env_path" && $(docker inspect -f '{{range .Mounts}}{{if eq .Destination "/app/public/uploads"}}{{.Source}}{{end}}{{end}}' "$old_id") == "$uploads" ]] || fail 'Target mounts changed.'
docker exec "$old_id" sh -c 'test "$MYSQL_HOST_NAME" = "$1"' sh "$db" || fail 'Target database host changed.'
sudo -n test -f "$compose_file" && ! sudo -n test -L "$compose_file" || fail 'Compose file is missing or is a link.'
compose_hash=$(field "$plan" compose_sha256)
[[ "$compose_hash" =~ ^[a-f0-9]{64}$ && $(sudo -n sha256sum "$compose_file" | awk '{print $1}') == "$compose_hash" ]] || fail 'Compose file changed since planning.'
docker diff "$old_id" | awk '$2 ~ /^\/app\// && $2 !~ /^\/app\/writable(\/|$)/ && $2 !~ /^\/app\/public\/uploads(\/|$)/ && $2 != "/app/.env" {found=1} END {exit found}' || fail 'Target contains application changes outside its image.'
docker inspect "$db_id" | python3 -c 'import json,sys; d=json.load(sys.stdin)[0]; nets=d["NetworkSettings"]["Networks"]; valid=not d["HostConfig"].get("PortBindings") and list(nets)==[sys.argv[1]] and set(nets[sys.argv[1]].get("Aliases") or [])=={sys.argv[2]}; sys.exit(0 if valid else 1)' "$network" "$db" || fail 'Database networking is not as expected.'
db_ip=$(docker inspect "$db_id" | python3 -c 'import ipaddress,json,sys; d=json.load(sys.stdin)[0]; print(ipaddress.IPv4Address(d["NetworkSettings"]["Networks"][sys.argv[1]]["IPAddress"]))' "$network")
db_name=$(docker inspect "$db_id" | python3 -c 'import json,re,sys; e=json.load(sys.stdin)[0]["Config"]["Env"]; v=[x.split("=",1)[1] for x in e if x.startswith("MARIADB_DATABASE=")]; sys.exit("Invalid database name") if len(v)!=1 or not re.fullmatch(r"[A-Za-z0-9_]+",v[0]) else print(v[0])')
[[ $(docker exec "$old_id" sh -c 'printf "%s" "$MYSQL_DB_NAME"') == "$db_name" ]] || fail 'Application and database names differ.'
[[ $(docker exec "$db_id" sh -ec 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; mariadb -uroot -N -e "SELECT @@global.read_only"') == 0 ]] || fail 'Database is already read-only or could not be inspected.'
config_fingerprint() {
 docker inspect "$1" | python3 -c 'import hashlib,json,sys; d=json.load(sys.stdin)[0]; c=d["Config"]; h=d["HostConfig"]; m=sorted(({k:x.get(k) for k in ("Type","Name","Source","Destination","RW","Propagation")} for x in d.get("Mounts",[])),key=lambda x:x["Destination"]); v={"env":sorted(c.get("Env") or []),"entrypoint":c.get("Entrypoint"),"cmd":c.get("Cmd"),"user":c.get("User"),"workdir":c.get("WorkingDir"),"mounts":m,"ports":h.get("PortBindings"),"restart":h.get("RestartPolicy"),"networks":sorted((d.get("NetworkSettings",{}).get("Networks") or {}).keys())}; print(hashlib.sha256(json.dumps(v,sort_keys=True,separators=(",",":")).encode()).hexdigest())'
}
old_config=$(config_fingerprint "$old_id")
[[ "$old_config" =~ ^[a-f0-9]{64}$ ]] || fail 'Could not fingerprint target configuration.'
scratch=$(mktemp -d "$releases/migration-cutover-XXXXXX")
phase=preflight; readonly_set=no; lock_active=no; migration_created=no; migration_container="ospos-migration-cutover-$id"; isolation_network="ospos-migration-cutover-net-$id"; network_created=no; temp_attached=no; original_detached=no; temp_compose=''
cleanup() {
 local status=$?
 if [[ "$lock_active" == yes ]]; then printf 'UNLOCK TABLES;\nquit\n' >&"${LOCKER[1]}" 2>/dev/null || true; exec {LOCKER[1]}>&- 2>/dev/null || true; wait "${locker_pid:-0}" 2>/dev/null || true; fi
 if [[ "$migration_created" == yes ]] && docker inspect "$migration_container" >/dev/null 2>&1; then docker rm -fv "$migration_container" >/dev/null 2>&1 || { echo 'Could not remove migration container.' >&2; status=1; }; fi
 if [[ -n "$temp_compose" ]]; then sudo -n rm -f -- "$temp_compose" || status=1; fi
 if (( status != 0 )); then
   debug_log="$releases/$id-$prefix-migration-failure-$(date -u +%Y%m%dT%H%M%SZ)-$$.log"
   { printf 'phase=%s\n' "$phase"; for f in migration.log compose.log start.log; do if [[ -f "$scratch/$f" ]]; then printf '\n--- %s ---\n' "$f"; cat "$scratch/$f"; fi; done; } > "$debug_log" || true
   if [[ "$phase" == stopped ]]; then
     if [[ "$original_detached" == yes ]]; then
       if docker network connect --ip "$db_ip" --alias "$db" "$network" "$db_id" >/dev/null 2>&1; then original_detached=no; else echo 'Could not restore the original database network; app remains stopped.' >&2; status=1; fi
     fi
     if [[ "$temp_attached" == yes && "$original_detached" == no ]]; then docker network disconnect "$isolation_network" "$db_id" >/dev/null 2>&1 && temp_attached=no || { echo 'Could not detach the temporary network.' >&2; status=1; }; fi
     if [[ "$network_created" == yes && "$temp_attached" == no ]]; then docker network rm "$isolation_network" >/dev/null 2>&1 && network_created=no || { echo 'Could not remove the temporary network.' >&2; status=1; }; fi
     if [[ "$readonly_set" == yes ]]; then
       if [[ "$original_detached" == no ]] && docker exec "$db_id" sh -ec 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; mariadb -uroot -e "SET GLOBAL read_only=OFF"' >/dev/null 2>&1; then readonly_set=no; else echo 'Could not safely restore database write access; app remains stopped.' >&2; status=1; fi
     fi
     if [[ "$readonly_set" == no && "$original_detached" == no && "$temp_attached" == no && $(docker inspect -f '{{.Id}}' "$app" 2>/dev/null || true) == "$old_id" && $(sudo -n sha256sum "$compose_file" 2>/dev/null | awk '{print $1}') == "$compose_hash" ]]; then docker start "$old_id" >/dev/null 2>&1 || echo 'Could not restart unchanged app.' >&2; fi
   elif [[ "$phase" != preflight && "$phase" != complete ]]; then
     docker stop "$app" >/dev/null 2>&1 || true
     if [[ "$readonly_set" == no ]]; then
       timeout 15 docker exec "$db_id" sh -ec 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; mariadb -uroot -e "SET GLOBAL read_only=ON"' >/dev/null 2>&1 || echo 'Could not re-enable database write protection; inspect immediately.' >&2
     fi
     echo "Migration cutover failed after database work; application remains stopped. Check database read-only and network isolation state, and recovery backup: ${BACKUP_DIR:-${STORE_BACKUP_DIR:-unavailable}}. Do not restore automatically." >&2
   fi
   printf 'Private diagnostics: %s\n' "$debug_log" >&2
 fi
 rm -rf "$scratch" || status=1
 exit "$status"
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM
if docker inspect "$migration_container" >/dev/null 2>&1; then fail 'Migration container name already exists.'; fi
if docker network inspect "$isolation_network" >/dev/null 2>&1; then fail 'Migration isolation network already exists.'; fi
sudo -n cat "$compose_file" > "$scratch/original.yml"
python3 "$helpers/compose-image.py" "$scratch/original.yml" "$scratch/candidate.yml" "$app" "$tag"
sudo -n docker compose -p "$project" --project-directory "$compose_dir" -f "$compose_file" config --format json > "$scratch/live.json" 2> "$scratch/compose.log" || fail 'Could not render live Compose.'
sudo -n docker compose -p "$project" --project-directory "$compose_dir" -f "$scratch/original.yml" config --format json > "$scratch/original.json" 2>> "$scratch/compose.log" || fail 'Could not render copied Compose.'
sudo -n docker compose -p "$project" --project-directory "$compose_dir" -f "$scratch/candidate.yml" config --format json > "$scratch/candidate.json" 2>> "$scratch/compose.log" || fail 'Could not render candidate Compose.'
python3 - "$scratch/live.json" "$scratch/original.json" <<'PY'
import json,sys
with open(sys.argv[1]) as a, open(sys.argv[2]) as b:
    if json.load(a) != json.load(b): raise SystemExit('Copied Compose differs from live configuration')
PY
python3 "$helpers/compose-check.py" "$scratch/original.json" "$scratch/candidate.json" "$app" "$tag"
[[ $(docker inspect -f '{{.Id}}' "$app") == "$old_id" && $(sudo -n sha256sum "$compose_file" | awk '{print $1}') == "$compose_hash" ]] || fail 'Target changed before stopping.'
phase=stopped
docker stop "$old_id" >/dev/null || fail 'Could not stop the target application.'
clients=$(docker exec "$db_id" sh -ec 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; mariadb -uroot -N -e "SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND USER NOT IN (0x73797374656d2075736572,0x6576656e745f7363686564756c6572)"')
[[ "$clients" == 0 ]] || fail 'Other database clients are connected.'
coproc LOCKER { docker exec -i "$db_id" sh -c 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; exec mariadb -uroot --batch --skip-column-names --unbuffered'; }
locker_pid=$LOCKER_PID; lock_active=yes
readonly_set=yes
printf 'FLUSH TABLES WITH READ LOCK; SET GLOBAL read_only=ON; SELECT "LOCKED";\n' >&"${LOCKER[1]}"
read -r -t 30 lock_message <&"${LOCKER[0]}" || fail 'Could not obtain the database lock.'
[[ "$lock_message" == LOCKED ]] || fail 'Unexpected database lock response.'
if [[ "$target" == test ]]; then
 source <(sed -n '/^backup_test() {/,/^}/p' "$helpers/server.sh")
 backup_root="$root"; backup_test cutover
else
 saved_target=$target
 source "$helpers/backup-store.sh"
 target=$saved_target
 backup_root="$root"; backup_store cutover
fi
cutover_backup=${BACKUP_DIR:-${STORE_BACKUP_DIR:-}}
[[ "$cutover_backup" == "$root/$prefix-"* && -d "$cutover_backup" && ! -L "$cutover_backup" && ! -e "$cutover_backup/INCOMPLETE" ]] || fail 'Fresh cutover backup is missing.'
mkdir "$scratch/backup-uploads"
tar -xzf "$cutover_backup/uploads.tar.gz" -C "$scratch/backup-uploads" --no-same-owner --same-permissions
backup_uploads=$(PYTHONDONTWRITEBYTECODE=1 python3 "$helpers/uploads_fingerprint.py" "$scratch/backup-uploads") || fail 'Could not fingerprint backup uploads.'
live_uploads_hash() {
  local copy="$1"
  mkdir "$copy"
  sudo -n tar -C "$uploads" -cf - . | tar -C "$copy" -xf - --no-same-owner --same-permissions
  PYTHONDONTWRITEBYTECODE=1 python3 "$helpers/uploads_fingerprint.py" "$copy"
}
live_uploads=$(live_uploads_hash "$scratch/live-uploads-before") || fail 'Could not fingerprint live uploads.'
[[ "$backup_uploads" == "$live_uploads" ]] || fail 'Live uploads differ from the fresh backup.'
kill -0 "$locker_pid" 2>/dev/null || fail 'Database lock was lost during backup.'
printf 'UNLOCK TABLES; SELECT "UNLOCKED";\n' >&"${LOCKER[1]}"
read -r -t 30 lock_message <&"${LOCKER[0]}" || fail 'Could not release database lock.'
[[ "$lock_message" == UNLOCKED ]] || fail 'Unexpected database unlock response.'
printf 'quit\n' >&"${LOCKER[1]}"; wait "$locker_pid" || fail 'Database lock session failed.'; lock_active=no
[[ $(docker exec "$db_id" sh -ec 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; mariadb -uroot -N -e "SELECT @@global.read_only"') == 1 ]] || fail 'Database write protection is not active.'
docker network create --internal "$isolation_network" >/dev/null; network_created=yes
[[ $(docker network inspect -f '{{.Internal}}' "$isolation_network") == true ]] || fail 'Migration network is not internal.'
docker network connect --alias "$db" "$isolation_network" "$db_id"; temp_attached=yes
docker network disconnect "$network" "$db_id"; original_detached=yes
docker inspect "$db_id" | python3 -c 'import json,sys; d=json.load(sys.stdin)[0]; sys.exit(0 if list(d["NetworkSettings"]["Networks"])==[sys.argv[1]] else 1)' "$isolation_network" || fail 'Database was not isolated.'
sudo -n cat "$env_path" > "$scratch/config.env"; chmod 644 "$scratch/config.env"
docker exec "$db_id" sh -ec 'case "$MARIADB_ROOT_PASSWORD" in ""|*[!A-Za-z0-9_+-]*) exit 1;; esac; printf "MYSQL_USERNAME=root\nMYSQL_PASSWORD=%s\n" "$MARIADB_ROOT_PASSWORD"' > "$scratch/root.env"
printf 'MYSQL_HOST_NAME=%s\nMYSQL_DB_NAME=%s\n' "$db" "$db_name" >> "$scratch/root.env"
migration_created=yes
docker run -d --name "$migration_container" --network "$isolation_network" --env-file "$scratch/root.env" --mount "type=bind,src=$scratch/config.env,dst=/app/.env,readonly" --mount "type=bind,src=$uploads,dst=/app/public/uploads,readonly" --entrypoint sleep "$image" infinity > /dev/null
docker exec "$migration_container" sh -c 'test "$MYSQL_HOST_NAME" = "$1" && test "$MYSQL_USERNAME" = root' sh "$db" || fail 'Migration container database settings are incorrect.'
docker exec "$migration_container" php spark migrate:status --no-ansi > "$scratch/before.status" 2> "$scratch/migration.log" || fail 'Could not read candidate migration status.'
before_status=$(PYTHONDONTWRITEBYTECODE=1 python3 "$helpers/migration_status.py" --manifest "$manifest" --before "$scratch/before.status" --fingerprint before)
[[ "$before_status" == "$(field "$evidence" before_status)" ]] || fail 'Live migration history differs from rehearsal.'
docker exec "$db_id" sh -ec 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; mariadb -uroot -N "$MARIADB_DATABASE" -e "SHOW FULL TABLES WHERE Table_type = 0x42415345205441424C45"' | awk '{print $1}' | sort > "$scratch/before.tables"
mapfile -t migration_tables < <(grep -E '(^|_)migrations$' "$scratch/before.tables" || true)
[[ ${#migration_tables[@]} == 1 ]] || fail 'Could not uniquely identify migration table.'
migration_table=${migration_tables[0]}
table_checksums() {
 while IFS= read -r table; do
  [[ "$table" =~ ^[a-zA-Z0-9_]+$ ]] || fail 'Unsupported table name.'
  [[ "$table" == "$migration_table" ]] && continue
  printf 'CHECKSUM TABLE `%s`;\n' "$table"
 done < "$scratch/before.tables" | docker exec -i "$db_id" sh -ec 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; exec mariadb -uroot -N -B "$MARIADB_DATABASE"' | sort
}
table_schema() {
 while IFS= read -r table; do
  [[ "$table" =~ ^[a-zA-Z0-9_]+$ ]] || fail 'Unsupported table name.'
  printf 'SHOW CREATE TABLE `%s`;\n' "$table"
 done < "$1" | docker exec -i "$db_id" sh -ec 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; exec mariadb -uroot -N -B "$MARIADB_DATABASE"' | sed -E 's/ AUTO_INCREMENT=[0-9]+//g' | sort
}
table_checksums > "$scratch/before.checksums"
awk 'NF != 2 || $2 !~ /^[0-9]+$/ {exit 1} END {if (NR == 0) exit 1}' "$scratch/before.checksums" || fail 'Existing table checksums unavailable.'
table_schema "$scratch/before.tables" > "$scratch/before.schema"
[[ $(wc -l < "$scratch/before.schema") == $(wc -l < "$scratch/before.tables") ]] || fail 'Existing table schema output is incomplete.'
snapshot_schema_objects "$db_id" "$scratch/before.views" "$scratch/before.objects" capture || fail 'Could not inspect existing database objects.'
[[ $(field "$evidence" before_objects) =~ ^[a-f0-9]{64}$ && $(sha256sum "$scratch/before.objects" | awk '{print $1}') == "$(field "$evidence" before_objects)" ]] || fail 'Live database objects differ from rehearsal.'
[[ $(sha256sum "$scratch/before.schema" | awk '{print $1}') == "$(field "$evidence" before_schema)" ]] || fail 'Live schema differs from rehearsal.'
[[ $(docker inspect -f '{{.Id}}' "$app") == "$old_id" && $(docker inspect -f '{{.Id}}' "$db") == "$db_id" && $(sudo -n sha256sum "$compose_file" | awk '{print $1}') == "$compose_hash" ]] || fail 'Target changed before migration.'
phase=migration
docker exec "$migration_container" php spark migrate --all --no-ansi -n > "$scratch/migration.out" 2>> "$scratch/migration.log" || fail 'Migration command failed.'
if grep -Eiq 'exception|fatal error|critical|error:' "$scratch/migration.out"; then fail 'Migration reported an error.'; fi
docker exec "$migration_container" php spark migrate:status --no-ansi > "$scratch/after.status" 2>> "$scratch/migration.log" || fail 'Could not read migration status after migration.'
after_status=$(PYTHONDONTWRITEBYTECODE=1 python3 "$helpers/migration_status.py" --manifest "$manifest" --before "$scratch/before.status" --after "$scratch/after.status" --fingerprint after)
[[ "$after_status" == "$(field "$evidence" after_status)" ]] || fail 'Migration result differs from rehearsal.'
table_checksums > "$scratch/after.checksums"
cmp -s "$scratch/before.checksums" "$scratch/after.checksums" || fail 'Existing table data changed.'
table_schema "$scratch/before.tables" > "$scratch/after.schema"
cmp -s "$scratch/before.schema" "$scratch/after.schema" || fail 'Existing table schema changed.'
snapshot_schema_objects "$db_id" "$scratch/before.views" "$scratch/after.objects" compare || fail 'Existing database objects changed or could not be inspected.'
cmp -s "$scratch/before.objects" "$scratch/after.objects" || fail 'Existing database objects changed during migration.'
[[ $(field "$evidence" after_objects) =~ ^[a-f0-9]{64}$ && $(sha256sum "$scratch/after.objects" | awk '{print $1}') == "$(field "$evidence" after_objects)" ]] || fail 'Post-migration database objects differ from rehearsal.'
docker exec "$db_id" sh -ec 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; mariadb -uroot -N "$MARIADB_DATABASE" -e "SHOW FULL TABLES WHERE Table_type = 0x42415345205441424C45"' | awk '{print $1}' | sort > "$scratch/all-after.tables"
table_schema "$scratch/all-after.tables" > "$scratch/all-after.schema"
[[ $(wc -l < "$scratch/all-after.schema") == $(wc -l < "$scratch/all-after.tables") ]] || fail 'Post-migration schema output is incomplete.'
[[ $(sha256sum "$scratch/all-after.schema" | awk '{print $1}') == "$(field "$evidence" after_schema)" ]] || fail 'Post-migration schema differs from rehearsal.'
[[ $(live_uploads_hash "$scratch/live-uploads-after") == "$backup_uploads" ]] || fail 'Live uploads changed during migration.'
docker rm -fv "$migration_container" >/dev/null; migration_created=no
docker network connect --ip "$db_ip" --alias "$db" "$network" "$db_id"; original_detached=no
docker network disconnect "$isolation_network" "$db_id"; temp_attached=no
docker network rm "$isolation_network" >/dev/null; network_created=no
docker inspect "$db_id" | python3 -c 'import json,sys; d=json.load(sys.stdin)[0]; nets=d["NetworkSettings"]["Networks"]; valid=list(nets)==[sys.argv[1]] and nets[sys.argv[1]]["IPAddress"]==sys.argv[2] and set(nets[sys.argv[1]].get("Aliases") or [])=={sys.argv[3]}; sys.exit(0 if valid else 1)' "$network" "$db_ip" "$db" || fail 'Original database networking was not restored.'
owner=$(sudo -n stat -c '%u' "$compose_file"); group=$(sudo -n stat -c '%g' "$compose_file"); mode=$(sudo -n stat -c '%a' "$compose_file")
[[ "$owner" =~ ^[0-9]+$ && "$group" =~ ^[0-9]+$ && "$mode" =~ ^[0-7]+$ ]] || fail 'Could not preserve Compose permissions.'
temp_compose=$(sudo -n mktemp "$compose_dir/.ospos-migration-XXXXXX")
sudo -n install -o "$owner" -g "$group" -m "$mode" "$scratch/candidate.yml" "$temp_compose"
[[ $(sudo -n sha256sum "$compose_file" | awk '{print $1}') == "$compose_hash" ]] || fail 'Compose changed during migration.'
phase=changed
sudo -n mv -fT -- "$temp_compose" "$compose_file"; temp_compose=''
sudo -n docker compose -p "$project" --project-directory "$compose_dir" -f "$compose_file" config --quiet || fail 'Updated Compose is invalid.'
sudo -n docker compose -p "$project" --project-directory "$compose_dir" -f "$compose_file" up -d --no-deps "$app" > "$scratch/start.log" 2>&1 || fail 'Could not start candidate service.'
[[ $(docker inspect -f '{{.Image}}' "$app") == "$image" && $(docker inspect -f '{{.Id}}' "$db") == "$db_id" && $(config_fingerprint "$app") == "$old_config" ]] || fail 'Candidate runtime configuration or database changed.'
docker exec "$db_id" sh -ec 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; mariadb -uroot -e "SET GLOBAL read_only=OFF"' || fail 'Could not restore database writes.'
readonly_set=no
ok=no
for _ in {1..30}; do
 code=$(curl --silent --show-error --max-time 5 --output "$scratch/login" --write-out '%{http_code}' "http://127.0.0.1:$port/login" 2>/dev/null || true)
 if [[ "$code" == 200 ]] && grep -Eiq '<html' "$scratch/login" && grep -Eiq 'login|sign.in' "$scratch/login" && ! grep -Eiq 'fatal error|uncaught exception' "$scratch/login"; then ok=yes; break; fi
 sleep 1
done
[[ "$ok" == yes ]] || fail 'Candidate login check failed.'
if [[ "$target" == test ]]; then
 { printf 'deployed_at=%s\ndeployed_image=%s\ndeployed_db=%s\nmigration_cutover_backup=%s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$image" "$db_id" "$BACKUP_DIR"; } >> "$record"
else
 { printf 'promoted_at=%s\npromoted_image=%s\npromoted_db=%s\nmigration_cutover_backup=%s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$image" "$db_id" "$STORE_BACKUP_DIR"; } >> "$record"
fi
phase=complete
printf 'Migration cutover completed for %s: %s\nCutover backup: %s\n' "$target" "$image" "${BACKUP_DIR:-${STORE_BACKUP_DIR:-unavailable}}"

