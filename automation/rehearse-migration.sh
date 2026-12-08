#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
target=${1:-}; id=${2:-}; backup=${3:-}; helpers=${4:-}; compatibility=${5:-}
root="$HOME/ospos-toolkit-backups"
releases="$HOME/ospos-toolkit-releases"
fail() { printf '%s\n' "$*" >&2; exit 1; }
[[ "$id" =~ ^[a-f0-9]{32}$ && "$helpers" == "$HOME/ospos-toolkit-incoming/$id" && -d "$helpers" && ! -L "$helpers" ]] || fail 'Invalid rehearsal identifier or helper directory.'
[[ -f "$helpers/schema-objects.sh" && ! -L "$helpers/schema-objects.sh" ]] || fail 'Schema-object helper is missing.'
source "$helpers/schema-objects.sh"
case "$target" in
  test) live_app=stable-test-ospos; live_db=stable-test-db; prefix=test ;;
  nandana-stores) live_app=nandana-ospos; live_db=nandana-db; prefix=nandana-stores ;;
  *) fail 'Unsupported rehearsal target.' ;;
esac
[[ "$backup" == "$root/$prefix-"* && -d "$backup" && ! -L "$backup" && ! -e "$backup/INCOMPLETE" ]] || fail 'Invalid or incomplete target snapshot.'
record="$releases/$id.record"
manifest="$releases/$id.manifest.json"
[[ -f "$record" && ! -L "$record" && -f "$manifest" && ! -L "$manifest" ]] || fail 'Candidate record or manifest missing.'
[[ $(awk -F= '$1 == "migration_required" {v=$2} END {print v}' "$record") == true ]] || fail 'Candidate does not require a migration.'
image=$(awk -F= '$1 == "image" {v=$2} END {print v}' "$record")
base=$(awk -F= '$1 == "base_image" {v=$2} END {print v}' "$record")
manifest_hash=$(awk -F= '$1 == "manifest_sha256" {v=$2} END {print v}' "$record")
[[ "$image" =~ ^sha256:[a-f0-9]{64}$ && "$base" =~ ^sha256:[a-f0-9]{64}$ && "$manifest_hash" =~ ^[a-f0-9]{64}$ ]] || fail 'Invalid candidate record.'
[[ $(sha256sum "$manifest" | awk '{print $1}') == "$manifest_hash" ]] || fail 'Candidate manifest changed.'
[[ $(docker image inspect -f '{{.Id}}' "$image") == "$image" && $(docker image inspect -f '{{.Architecture}}' "$image") == arm64 ]] || fail 'Candidate image is unavailable or not ARM64.'
live_image=$(docker inspect -f '{{.Image}}' "$live_app")
[[ "$live_image" =~ ^sha256:[a-f0-9]{64}$ ]] || fail 'Target image could not be identified.'
read -r _ backup_image < "$backup/image.txt"
[[ "$backup_image" == "$live_image" ]] || fail 'Snapshot image differs from the current target.'
if [[ "$target" == test ]]; then
  [[ "$live_image" == "$base" ]] || fail 'Test image differs from candidate base.'
else
  [[ $(awk -F= '$1 == "deployed_image" {v=$2} END {print v}' "$record") == "$image" && $(docker inspect -f '{{.Image}}' stable-test-ospos) == "$image" ]] || fail 'The exact candidate is not deployed on test.'
  if [[ "$live_image" != "$base" ]]; then [[ "$compatibility" == acknowledged ]] || fail 'Different store base requires explicit compatibility acknowledgement.'; fi
fi
[[ $(awk -F= '$1 == "validation_profile" {v=$2} END {print v}' "$record") == full ]] || fail 'Full validation is required.'
exec 9>"$root/.lock"
flock -n 9 || fail 'Another toolkit operation holds the lock.'
(cd "$backup" && sha256sum -c --quiet SHA256SUMS) || fail 'Snapshot checksum verification failed.'
for file in image.txt app.env uploads.tar.gz database.sql.gz; do
  grep -Eq "^[a-f0-9]{64}  ${file//./\.}$" "$backup/SHA256SUMS" || fail 'Required snapshot checksum is missing.'
done
gzip -t "$backup/database.sql.gz"
db_image=$(docker inspect -f '{{.Image}}' "$live_db")
[[ "$db_image" =~ ^sha256:[a-f0-9]{64}$ ]] || fail 'Database image could not be identified.'
db_name=$(docker inspect "$live_db" | python3 -c 'import json,re,sys; e=json.load(sys.stdin)[0]["Config"]["Env"]; v=[x.split("=",1)[1] for x in e if x.startswith("MARIADB_DATABASE=")]; sys.exit("Invalid database name") if len(v)!=1 or not re.fullmatch(r"[A-Za-z0-9_]+",v[0]) else print(v[0])')
password=$(openssl rand -hex 24)
scratch=$(mktemp -d "$root/migration-rehearsal-XXXXXX")
network="ospos-migration-net-$id"; db="ospos-migration-db-$id"; app="ospos-migration-app-$id"
log="$releases/$id-$prefix-migration-rehearsal.log"
cleanup() {
  local failed=0
  if [[ "${app_created:-}" == yes ]] && docker inspect "$app" >/dev/null 2>&1; then docker rm -fv "$app" >/dev/null 2>&1 || failed=1; fi
  if [[ "${db_created:-}" == yes ]] && docker inspect "$db" >/dev/null 2>&1; then docker rm -fv "$db" >/dev/null 2>&1 || failed=1; fi
  if [[ "${network_created:-}" == yes ]] && docker network inspect "$network" >/dev/null 2>&1; then docker network rm "$network" >/dev/null 2>&1 || failed=1; fi
  rm -rf "$scratch" || failed=1
  if (( failed )); then printf 'Rehearsal cleanup failed; inspect %s, %s, %s and %s.\n' "$app" "$db" "$network" "$scratch" >&2; exit 1; fi
}
trap cleanup EXIT
for name in "$app" "$db"; do if docker inspect "$name" >/dev/null 2>&1; then fail 'Rehearsal container name already exists.'; fi; done
if docker network inspect "$network" >/dev/null 2>&1; then fail 'Rehearsal network already exists.'; fi
printf 'MARIADB_ROOT_PASSWORD=%s\nMARIADB_DATABASE=%s\nMARIADB_USER=ospos_stage\nMARIADB_PASSWORD=%s\n' "$password" "$db_name" "$password" > "$scratch/db.env"
printf 'MYSQL_HOST_NAME=ospos-stage-db\nMYSQL_DB_NAME=%s\nMYSQL_USERNAME=ospos_stage\nMYSQL_PASSWORD=%s\n' "$db_name" "$password" > "$scratch/app.env"
unset password
cp "$backup/app.env" "$scratch/config.env"; chmod 644 "$scratch/config.env"
mkdir "$scratch/uploads"
tar -xzf "$backup/uploads.tar.gz" -C "$scratch/uploads" --no-same-owner --no-same-permissions
before_uploads=$(PYTHONDONTWRITEBYTECODE=1 python3 "$helpers/uploads_fingerprint.py" "$scratch/uploads") || fail 'Could not fingerprint copied uploads.'
network_created=yes; docker network create --internal "$network" >/dev/null
[[ $(docker network inspect -f '{{.Internal}}' "$network") == true ]] || fail 'Rehearsal network is not internal.'
db_created=yes; docker run -d --name "$db" --network "$network" --network-alias ospos-stage-db --env-file "$scratch/db.env" "$db_image" >/dev/null
ready=no
for _ in {1..90}; do if docker exec "$db" sh -c 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; mariadb --protocol=tcp -h 127.0.0.1 -uroot -N -e "SELECT 1"' >/dev/null 2>&1; then ready=yes; break; fi; sleep 1; done
[[ "$ready" == yes ]] || fail 'Isolated database did not become ready.'
gzip -cd "$backup/database.sql.gz" | docker exec -i "$db" sh -c 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; exec mariadb -uroot' > "$log" 2>&1 || fail "Snapshot import failed; inspect $log."
app_created=yes; docker run -d --name "$app" --network "$network" --env-file "$scratch/app.env" --mount "type=bind,src=$scratch/config.env,dst=/app/.env,readonly" --mount "type=bind,src=$scratch/uploads,dst=/app/public/uploads" "$image" >/dev/null
docker exec "$app" sh -c 'test "$MYSQL_HOST_NAME" = ospos-stage-db' || fail 'Isolated app database host is unexpected.'
docker exec "$app" php spark migrate:status --no-ansi > "$scratch/before.status" 2>> "$log" || fail 'Could not read migration status on the copy.'
PYTHONDONTWRITEBYTECODE=1 python3 "$helpers/migration_status.py" --manifest "$manifest" --before "$scratch/before.status" >> "$log" || fail 'Pending migrations do not match the committed manifest.'
docker exec "$db" sh -ec 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; mariadb -uroot -N "$MARIADB_DATABASE" -e "SHOW FULL TABLES WHERE Table_type = 0x42415345205441424C45"' | awk '{print $1}' | sort > "$scratch/before.tables"
mapfile -t migration_tables < <(grep -E '(^|_)migrations$' "$scratch/before.tables" || true)
[[ ${#migration_tables[@]} == 1 ]] || fail 'Could not uniquely identify the migration history table.'
migration_table=${migration_tables[0]}
table_checksums() {
  while IFS= read -r table; do
    [[ "$table" =~ ^[a-zA-Z0-9_]+$ ]] || fail 'Unsupported table name in snapshot.'
    [[ "$table" == "$migration_table" ]] && continue
    printf 'CHECKSUM TABLE `%s`;\n' "$table"
  done < "$scratch/before.tables" | docker exec -i "$db" sh -ec 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; exec mariadb -uroot -N -B "$MARIADB_DATABASE"' | sort
}
table_schema() {
  while IFS= read -r table; do
    [[ "$table" =~ ^[a-zA-Z0-9_]+$ ]] || fail 'Unsupported table name in snapshot.'
    printf 'SHOW CREATE TABLE `%s`;\n' "$table"
  done < "$1" | docker exec -i "$db" sh -ec 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; exec mariadb -uroot -N -B "$MARIADB_DATABASE"' | sed -E 's/ AUTO_INCREMENT=[0-9]+//g' | sort
}
table_checksums > "$scratch/before.checksums"
awk 'NF != 2 || $2 !~ /^[0-9]+$/ {exit 1} END {if (NR == 0) exit 1}' "$scratch/before.checksums" || fail 'Existing table checksums are unavailable.'
table_schema "$scratch/before.tables" > "$scratch/before.schema"
[[ $(wc -l < "$scratch/before.schema") == $(wc -l < "$scratch/before.tables") ]] || fail 'Existing table schema output is incomplete.'
snapshot_schema_objects "$db" "$scratch/before.views" "$scratch/before.objects" capture || fail 'Could not inspect existing database objects.'
docker exec "$app" php spark migrate --all --no-ansi -n > "$scratch/migration.out" 2>> "$log" || fail 'Migration command failed on the isolated copy.'
if grep -Eiq 'exception|fatal error|critical|error:' "$scratch/migration.out"; then fail 'Migration command reported an error on the isolated copy.'; fi
docker exec "$app" php spark migrate:status --no-ansi > "$scratch/after.status" 2>> "$log" || fail 'Could not read migration status after rehearsal.'
PYTHONDONTWRITEBYTECODE=1 python3 "$helpers/migration_status.py" --manifest "$manifest" --before "$scratch/before.status" --after "$scratch/after.status" >> "$log" || fail 'Migration history verification failed.'
table_checksums > "$scratch/after.checksums"
awk 'NF != 2 || $2 !~ /^[0-9]+$/ {exit 1} END {if (NR == 0) exit 1}' "$scratch/after.checksums" || fail 'Post-migration table checksums are unavailable.'
cmp -s "$scratch/before.checksums" "$scratch/after.checksums" || fail 'Existing table data changed during migration; manual review is required.'
table_schema "$scratch/before.tables" > "$scratch/after.schema"
cmp -s "$scratch/before.schema" "$scratch/after.schema" || fail 'Existing table schema changed during migration; manual review is required.'
snapshot_schema_objects "$db" "$scratch/before.views" "$scratch/after.objects" compare || fail 'Existing database objects changed or could not be inspected.'
cmp -s "$scratch/before.objects" "$scratch/after.objects" || fail 'Existing database objects changed during migration; manual review is required.'
docker exec "$db" sh -ec 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; mariadb -uroot -N "$MARIADB_DATABASE" -e "SHOW FULL TABLES WHERE Table_type = 0x42415345205441424C45"' | awk '{print $1}' | sort > "$scratch/all-after.tables"
table_schema "$scratch/all-after.tables" > "$scratch/all-after.schema"
[[ $(wc -l < "$scratch/all-after.schema") == $(wc -l < "$scratch/all-after.tables") ]] || fail 'Post-migration schema output is incomplete.'
after_uploads=$(PYTHONDONTWRITEBYTECODE=1 python3 "$helpers/uploads_fingerprint.py" "$scratch/uploads") || fail 'Could not fingerprint uploads after migration.'
[[ "$before_uploads" == "$after_uploads" ]] || fail 'Uploads changed during migration; manual review is required.'
ready=no
for _ in {1..30}; do
  if docker exec "$app" sh -c 'test "$(curl -sS --max-time 5 -w "%{http_code}" http://127.0.0.1/login -o /tmp/ospos-migration-login)" = 200 && grep -Eiq "<html" /tmp/ospos-migration-login && grep -Eiq "login|sign.in" /tmp/ospos-migration-login && ! grep -Eiq "fatal error|uncaught exception" /tmp/ospos-migration-login' >> "$log" 2>&1; then ready=yes; break; fi
  sleep 1
done
[[ "$ready" == yes ]] || fail 'Candidate login failed after isolated migration.'
before_hash=$(PYTHONDONTWRITEBYTECODE=1 python3 "$helpers/migration_status.py" --manifest "$manifest" --before "$scratch/before.status" --fingerprint before)
after_hash=$(PYTHONDONTWRITEBYTECODE=1 python3 "$helpers/migration_status.py" --manifest "$manifest" --before "$scratch/before.status" --after "$scratch/after.status" --fingerprint after)
before_schema=$(sha256sum "$scratch/before.schema" | awk '{print $1}')
after_schema=$(sha256sum "$scratch/all-after.schema" | awk '{print $1}')
before_objects=$(sha256sum "$scratch/before.objects" | awk '{print $1}')
after_objects=$(sha256sum "$scratch/after.objects" | awk '{print $1}')
snapshot_hash=$(sha256sum "$backup/SHA256SUMS" | awk '{print $1}')
[[ "$before_hash" =~ ^[a-f0-9]{64}$ && "$after_hash" =~ ^[a-f0-9]{64}$ ]] || fail 'Could not fingerprint migration status.'
if [[ "$target" == nandana-stores ]]; then
  test_evidence="$releases/$id-test-migration.evidence"
  [[ -f "$test_evidence" && ! -L "$test_evidence" ]] || fail 'Test migration rehearsal evidence is missing.'
  [[ $(awk -F= '$1 == "image" {v=$2} END {print v}' "$test_evidence") == "$image" && $(awk -F= '$1 == "manifest_sha256" {v=$2} END {print v}' "$test_evidence") == "$manifest_hash" && $(awk -F= '$1 == "after_schema" {v=$2} END {print v}' "$test_evidence") == "$after_schema" ]] || fail 'Store post-migration schema differs from the tested release.'
fi
cleanup; trap - EXIT
[[ $(docker inspect -f '{{.Image}}' "$live_app") == "$live_image" ]] || fail 'Target image changed during rehearsal.'
evidence="$releases/$id-$prefix-migration.evidence"
temporary=$(mktemp "$releases/.$id-$prefix-evidence-XXXXXX")
{ printf 'target=%s\nimage=%s\nbase=%s\nbackup=%s\nbackup_sha256=%s\nmanifest_sha256=%s\nbefore_status=%s\nafter_status=%s\nbefore_schema=%s\nafter_schema=%s\nbefore_objects=%s\nafter_objects=%s\nrehearsed_at=%s\n' "$target" "$image" "$live_image" "$backup" "$snapshot_hash" "$manifest_hash" "$before_hash" "$after_hash" "$before_schema" "$after_schema" "$before_objects" "$after_objects" "$(date -u +%Y-%m-%dT%H:%M:%SZ)"; } > "$temporary"
mv -fT -- "$temporary" "$evidence"
printf 'Isolated migration rehearsal passed for %s; release %s.\n' "$target" "$id"

