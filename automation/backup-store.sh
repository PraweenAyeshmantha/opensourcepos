#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
command=${1:-}
target=${2:-}
root="$HOME/ospos-toolkit-backups"
fail() { printf '%s\n' "$*" >&2; exit 1; }
backup_store() {
    local mode="$1"
    app=nandana-ospos
    db=nandana-db
    compose=/var/lib/docker/volumes/portainer_data/_data/compose/3/docker-compose.yml
    env_path=/opt/docker/ospos/nandana-stores/.env
    uploads=/var/lib/docker/volumes/nandana-stores-ospos_nandana_uploads/_data
    logs=/var/lib/docker/volumes/nandana-stores-ospos_nandana_logs/_data
    [[ $(docker inspect -f '{{.State.Running}}' "$db") == true ]] || fail 'Store database is not running.'
    if [[ "$mode" == cutover ]]; then
      [[ $(docker inspect -f '{{.State.Running}}' "$app") == false ]] || fail 'Store application must be stopped for cutover backup.'
    else
      [[ $(docker inspect -f '{{.State.Running}}' "$app") == true ]] || fail 'Store application is not running.'
    fi
    [[ $(docker inspect -f '{{index .Config.Labels "com.docker.compose.project"}}' "$app") == nandana-stores-ospos && $(docker inspect -f '{{index .Config.Labels "com.docker.compose.project.config_files"}}' "$app") == "$compose" ]] || fail 'Store Compose identity changed; reverify configuration.'
    [[ $(docker inspect -f '{{range .Mounts}}{{if eq .Destination "/app/.env"}}{{.Source}}{{end}}{{end}}' "$app") == "$env_path" ]] || fail 'Store configuration mount changed.'
    [[ $(docker inspect -f '{{range .Mounts}}{{if eq .Destination "/app/public/uploads"}}{{.Source}}{{end}}{{end}}' "$app") == "$uploads" ]] || fail 'Store uploads mount changed.'
    [[ $(docker inspect -f '{{range .Mounts}}{{if eq .Destination "/app/writable/logs"}}{{.Source}}{{end}}{{end}}' "$app") == "$logs" ]] || fail 'Store logs mount changed.'
    sudo -n test -r "$compose" && sudo -n test -r "$env_path" && sudo -n test -d "$uploads" && sudo -n test -d "$logs" || fail 'Store backup sources are inaccessible.'
    non_transactional=$(docker exec "$db" sh -ec 'test -n "$MARIADB_DATABASE"; test -n "$MARIADB_USER"; test -n "$MARIADB_PASSWORD"; export MYSQL_PWD="$MARIADB_PASSWORD"; mariadb -N --user="$MARIADB_USER" --database="$MARIADB_DATABASE" -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = '\''BASE TABLE'\'' AND engine <> '\''InnoDB'\''"')
    [[ "$non_transactional" == 0 ]] || fail 'Store database contains non-transactional tables; a live snapshot is unsafe.'
    dir=$(mktemp -d "$root/nandana-stores-$(date -u +%Y%m%dT%H%M%SZ)-XXXXXX")
    printf '%s\n' 'Backup did not complete verification.' > "$dir/INCOMPLETE"
    trap 'printf "Backup incomplete: %s\n" "$dir" >&2' ERR
    docker inspect -f '{{.Config.Image}} {{.Image}}' "$app" > "$dir/image.txt"
    read -r _ image_id < "$dir/image.txt"
    [[ "$image_id" =~ ^sha256:[a-f0-9]{64}$ ]] || fail 'Could not identify the store image.'
    docker image save "$image_id" | gzip > "$dir/application-image.tar.gz"
    sudo -n cat "$compose" > "$dir/compose.yml"
    sudo -n cat "$env_path" > "$dir/app.env"
    sudo -n tar -C "$uploads" -czf - . > "$dir/uploads.tar.gz"
    sudo -n tar -C "$logs" -czf - . > "$dir/logs.tar.gz"
    docker exec "$db" sh -ec 'export MYSQL_PWD="$MARIADB_PASSWORD"; exec mariadb-dump --single-transaction --quick --routines --triggers --user="$MARIADB_USER" --databases "$MARIADB_DATABASE"' | gzip > "$dir/database.sql.gz"
    gzip -t "$dir/database.sql.gz"
    gzip -cd "$dir/database.sql.gz" | awk '/CREATE TABLE/ {found=1} END {exit !found}' || fail 'Database dump contains no table definitions.'
    for archive in uploads.tar.gz logs.tar.gz application-image.tar.gz; do tar -tzf "$dir/$archive" >/dev/null; done
    tar -xOzf "$dir/application-image.tar.gz" index.json | python3 -c 'import json,sys; d=json.load(sys.stdin); assert any(x.get("digest")==sys.argv[1] for x in d.get("manifests",[]))' "$image_id"
    (cd "$dir" && sha256sum image.txt compose.yml app.env uploads.tar.gz logs.tar.gz database.sql.gz application-image.tar.gz > SHA256SUMS && sha256sum -c --quiet SHA256SUMS)
    if [[ "$mode" == cutover ]]; then
      printf '%s\n' 'Stopped-application cutover backup.' > "$dir/NOTICE"
    else
      printf '%s\n' 'Live snapshot: not a stopped-application cutover backup.' > "$dir/NOTICE"
    fi
    rm -f "$dir/INCOMPLETE"
    trap - ERR
    printf 'Verified live store snapshot: %s\n' "$dir"
    STORE_BACKUP_DIR="$dir"
}

if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
[[ "$target" == nandana-stores ]] || fail 'This store has no verified backup configuration.'
mkdir -p "$root"
chmod 700 "$root"
exec 9>"$root/.lock"
flock -n 9 || fail 'Another toolkit operation holds the lock.'
case "$command" in
  backup)
    backup_store live
    ;;
  verify)
    dir=${3:-}
    [[ "$dir" == "$root"/nandana-stores-* && -d "$dir" && ! -L "$dir" && ! -e "$dir/INCOMPLETE" ]] || fail 'Invalid or incomplete store snapshot.'
    (cd "$dir" && sha256sum -c --quiet SHA256SUMS)
    for file in image.txt compose.yml app.env uploads.tar.gz logs.tar.gz database.sql.gz application-image.tar.gz; do
      grep -Eq "^[a-f0-9]{64}  ${file//./\.}$" "$dir/SHA256SUMS" || fail 'Required backup checksum is missing.'
    done
    gzip -t "$dir/database.sql.gz"
    gzip -cd "$dir/database.sql.gz" | awk '/CREATE TABLE/ {found=1} END {exit !found}' || fail 'Database dump contains no table definitions.'
    for archive in uploads.tar.gz logs.tar.gz application-image.tar.gz; do tar -tzf "$dir/$archive" >/dev/null; done
    read -r _ image_id < "$dir/image.txt"
    [[ "$image_id" =~ ^sha256:[a-f0-9]{64}$ ]] || fail 'Invalid saved image ID.'
    tar -xOzf "$dir/application-image.tar.gz" index.json | python3 -c 'import json,sys; d=json.load(sys.stdin); assert any(x.get("digest")==sys.argv[1] for x in d.get("manifests",[]))' "$image_id"
    printf 'Verified live store snapshot: %s\n' "$dir"
    ;;
  *) fail 'Expected backup or verify.' ;;
esac
fi

