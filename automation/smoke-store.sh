#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
target=${1:-}
id=${2:-}
backup=${3:-}
compatibility=${4:-not-acknowledged}
[[ "$target" == nandana-stores ]] || { printf '%s\n' 'Store rehearsal target is not verified.' >&2; exit 1; }
root="$HOME/ospos-toolkit-backups"
releases="$HOME/ospos-toolkit-releases"
fail() { printf '%s\n' "$*" >&2; exit 1; }
[[ "$id" =~ ^[a-f0-9]{32}$ ]] || fail 'Invalid release ID.'
[[ "$backup" == "$root"/nandana-stores-* && -d "$backup" && ! -L "$backup" ]] || fail 'Invalid store snapshot path.'
[[ ! -e "$backup/INCOMPLETE" ]] || fail 'Backup is marked incomplete.'
record="$releases/$id.record"
[[ -f "$record" && ! -L "$record" ]] || fail 'Release record not found.'
if grep -q '^status=validation-only-retired$' "$record"; then fail 'Release is retired.'; fi
image=$(awk -F= '$1 == "image" {print $2}' "$record")
base=$(awk -F= '$1 == "base_image" {print $2}' "$record")
[[ "$image" =~ ^sha256:[a-f0-9]{64}$ && "$base" =~ ^sha256:[a-f0-9]{64}$ ]] || fail 'Invalid release image IDs.'
[[ $(awk -F= '$1 == "deployed_image" {v=$2} END {print v}' "$record") == "$image" ]] || fail 'Candidate has not been deployed to test.'
[[ $(docker inspect -f '{{.Image}}' stable-test-ospos) == "$image" ]] || fail 'The tested candidate is no longer running on test.'
store_base=$(docker inspect -f '{{.Image}}' nandana-ospos)
[[ "$store_base" =~ ^sha256:[a-f0-9]{64}$ ]] || fail 'Invalid store image ID.'
if [[ "$store_base" != "$base" ]]; then
  [[ "$compatibility" == acknowledged ]] || fail 'Different store base requires explicit compatibility acknowledgement.'
  [[ $(awk -F= '$1 == "validation_profile" {v=$2} END {print v}' "$record") == full ]] || fail 'A different store base requires full test validation.'
fi
[[ $(docker inspect -f '{{index .Config.Labels "com.docker.compose.project"}}' nandana-ospos) == nandana-stores-ospos && $(docker inspect -f '{{index .Config.Labels "com.docker.compose.project.config_files"}}' nandana-ospos) == /var/lib/docker/volumes/portainer_data/_data/compose/3/docker-compose.yml ]] || fail 'Store Compose identity changed.'
[[ $(docker inspect -f '{{range .Mounts}}{{if eq .Destination "/app/.env"}}{{.Source}}{{end}}{{end}}' nandana-ospos) == /opt/docker/ospos/nandana-stores/.env ]] || fail 'Store configuration mount changed.'
[[ $(docker inspect -f '{{range .Mounts}}{{if eq .Destination "/app/public/uploads"}}{{.Source}}{{end}}{{end}}' nandana-ospos) == /var/lib/docker/volumes/nandana-stores-ospos_nandana_uploads/_data ]] || fail 'Store uploads mount changed.'
[[ $(docker inspect -f '{{range .Mounts}}{{if eq .Destination "/app/writable/logs"}}{{.Source}}{{end}}{{end}}' nandana-ospos) == /var/lib/docker/volumes/nandana-stores-ospos_nandana_logs/_data ]] || fail 'Store logs mount changed.'
docker exec nandana-ospos sh -c 'test "$MYSQL_HOST_NAME" = nandana-db' || fail 'Store database host is unexpected.'
read -r _ backup_image < "$backup/image.txt"
[[ "$backup_image" == "$store_base" ]] || fail 'Snapshot and current store image differ.'
exec 9>"$root/.lock"
flock -n 9 || fail 'Another toolkit operation holds the lock.'
(cd "$backup" && sha256sum -c --quiet SHA256SUMS)
gzip -t "$backup/database.sql.gz"
docker image inspect "$image" >/dev/null
[[ $(docker image inspect -f '{{.Architecture}}' "$image") == arm64 ]] || fail 'Candidate is not ARM64.'
db_image=$(docker inspect -f '{{.Image}}' nandana-db)
[[ "$db_image" =~ ^sha256:[a-f0-9]{64}$ ]] || fail 'Could not identify the test database image.'
db_name=$(docker inspect nandana-db | python3 -c 'import json,re,sys; env=json.load(sys.stdin)[0]["Config"]["Env"]; values=[x.split("=",1)[1] for x in env if x.startswith("MARIADB_DATABASE=")]; assert len(values)==1 and re.fullmatch(r"[A-Za-z0-9_]+",values[0]); print(values[0])')
password=$(openssl rand -hex 24)
scratch=$(mktemp -d "$root/smoke-XXXXXX")
network="ospos-store-smoke-$id"
db="ospos-store-smoke-db-$id"
app="ospos-store-smoke-app-$id"
log="$releases/$id-store-smoke.log"
cleanup() {
  local failed=0
  if [[ "${app_created:-}" == yes ]] && docker inspect "$app" >/dev/null 2>&1; then docker rm -fv "$app" >/dev/null 2>&1 || failed=1; fi
  if [[ "${db_created:-}" == yes ]] && docker inspect "$db" >/dev/null 2>&1; then docker rm -fv "$db" >/dev/null 2>&1 || failed=1; fi
  if [[ "${network_created:-}" == yes ]] && docker network inspect "$network" >/dev/null 2>&1; then docker network rm "$network" >/dev/null 2>&1 || failed=1; fi
  if ! rm -rf "$scratch"; then failed=1; fi
  if (( failed )); then printf 'Smoke cleanup failed; inspect %s, %s, %s and %s.\n' "$app" "$db" "$network" "$scratch" >&2; exit 1; fi
}
trap cleanup EXIT
for name in "$app" "$db"; do if docker inspect "$name" >/dev/null 2>&1; then fail 'Smoke container name already exists.'; fi; done
if docker network inspect "$network" >/dev/null 2>&1; then fail 'Smoke network name already exists.'; fi
printf 'MARIADB_ROOT_PASSWORD=%s\nMARIADB_DATABASE=%s\nMARIADB_USER=ospos_stage\nMARIADB_PASSWORD=%s\n' "$password" "$db_name" "$password" > "$scratch/db.env"
printf 'MYSQL_HOST_NAME=ospos-stage-db\nMYSQL_DB_NAME=%s\nMYSQL_USERNAME=ospos_stage\nMYSQL_PASSWORD=%s\n' "$db_name" "$password" > "$scratch/app.env"
unset password
cp "$backup/app.env" "$scratch/config.env"
chmod 644 "$scratch/config.env"
mkdir "$scratch/uploads"
tar -xzf "$backup/uploads.tar.gz" -C "$scratch/uploads" --no-same-owner --no-same-permissions
network_created=yes
docker network create --internal "$network" > /dev/null
[[ $(docker network inspect -f '{{.Internal}}' "$network") == true ]] || fail 'Smoke network is not internal.'
db_created=yes
docker run -d --name "$db" --network "$network" --network-alias ospos-stage-db --env-file "$scratch/db.env" "$db_image" > /dev/null
ready=no
for _ in {1..90}; do
  if docker exec "$db" sh -c 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; mariadb --protocol=tcp -h 127.0.0.1 -uroot -N -e "SELECT 1"' > /dev/null 2>&1; then ready=yes; break; fi
  sleep 1
done
[[ "$ready" == yes ]] || fail 'Isolated database did not become ready.'
gzip -cd "$backup/database.sql.gz" | docker exec -i "$db" sh -c 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; exec mariadb -uroot' > "$log" 2>&1 || fail "Isolated database import failed; inspect private log $log."
app_created=yes
docker run -d --name "$app" --network "$network" --env-file "$scratch/app.env" --mount "type=bind,src=$scratch/config.env,dst=/app/.env,readonly" --mount "type=bind,src=$scratch/uploads,dst=/app/public/uploads,readonly" "$image" > /dev/null
ready=no
for _ in {1..30}; do
  if docker exec "$app" sh -c 'test "$MYSQL_HOST_NAME" = ospos-stage-db && test "$(curl -sS --max-time 5 -w "%{http_code}" http://127.0.0.1/login -o /tmp/ospos-smoke-page)" = 200 && grep -Eiq "<html" /tmp/ospos-smoke-page && grep -Eiq "login|sign.in" /tmp/ospos-smoke-page && ! grep -Eiq "fatal error|uncaught exception" /tmp/ospos-smoke-page' >> "$log" 2>&1; then ready=yes; break; fi
  sleep 1
done
if [[ "$ready" != yes ]]; then docker logs "$app" >> "$log" 2>&1 || true; docker exec "$app" cat /tmp/ospos-smoke-page >> "$log" 2>&1 || true; docker exec "$app" sh -c 'tail -n 80 /app/writable/logs/log-*.log' >> "$log" 2>&1 || true; fail "Isolated candidate login smoke failed; inspect private log $log."; fi
docker exec "$app" php spark migrate:status --no-ansi > "$scratch/migration-status" 2>> "$log" || fail 'Could not inspect isolated migration status.'
if grep -Eiq 'exception|fatal error|critical' "$scratch/migration-status"; then fail 'Isolated migration status reported an error.'; fi
awk -F '|' '
  NF >= 7 && $3 ~ /[0-9]/ {
    version=$3; date=$6
    gsub(/^[[:space:]]+|[[:space:]]+$/, "", version)
    gsub(/^[[:space:]]+|[[:space:]]+$/, "", date)
    if (version ~ /^[0-9]+$/) {
      rows++
      if (date !~ /^[0-9][0-9][0-9][0-9]-/) pending++
    }
  }
  END { if (rows == 0 || pending > 0) exit 1 }
' "$scratch/migration-status" || fail 'Migration status is missing, unreadable or has pending entries; a manual migration plan is required.'
cleanup
trap - EXIT
[[ $(docker inspect -f '{{.Image}}' nandana-ospos) == "$store_base" && $(docker inspect -f '{{.Image}}' stable-test-ospos) == "$image" ]] || fail 'Store or test image changed during the rehearsal.'
{ printf 'store_smoke_target=%s\nstore_smoke_image=%s\nstore_smoke_base=%s\nstore_smoke_backup=%s\nstore_smoke_at=%s\n' "$target" "$image" "$store_base" "$backup" "$(date -u +%Y-%m-%dT%H:%M:%SZ)"; } >> "$record"
printf 'Isolated store candidate smoke passed for %s; release %s.\n' "$target" "$id"








