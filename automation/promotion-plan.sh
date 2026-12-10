#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
id=${1:-}
helpers=${2:-}
root="$HOME/ospos-toolkit-backups"
releases="$HOME/ospos-toolkit-releases"
compose_dir=/var/lib/docker/volumes/portainer_data/_data/compose/3
compose_file="$compose_dir/docker-compose.yml"
service=nandana-ospos
project=nandana-stores-ospos
fail() { printf '%s\n' "$*" >&2; exit 1; }
[[ "$id" =~ ^[a-f0-9]{32}$ && "$helpers" == "$HOME/ospos-toolkit-incoming/$id" && -d "$helpers" && ! -L "$helpers" ]] || fail 'Invalid release or helper directory.'
record="$releases/$id.record"
[[ -f "$record" && ! -L "$record" ]] || fail 'Release record not found.'
if grep -q '^status=validation-only-retired$' "$record"; then fail 'Release is retired.'; fi
image=$(awk -F= '$1 == "image" {print $2}' "$record")
base=$(awk -F= '$1 == "base_image" {print $2}' "$record")
tag=$(awk -F= '$1 == "tag" {print $2}' "$record")
[[ "$image" =~ ^sha256:[a-f0-9]{64}$ && "$base" =~ ^sha256:[a-f0-9]{64}$ && "$tag" == "ospos-toolkit:candidate-$id" ]] || fail 'Invalid release record.'
[[ $(awk -F= '$1 == "deployed_image" {value=$2} END {print value}' "$record") == "$image" && $(docker inspect -f '{{.Image}}' stable-test-ospos) == "$image" ]] || fail 'The exact image is not currently deployed to test.'
[[ $(awk -F= '$1 == "store_smoke_target" {value=$2} END {print value}' "$record") == nandana-stores && $(awk -F= '$1 == "store_smoke_image" {value=$2} END {print value}' "$record") == "$image" ]] || fail 'The exact candidate has not passed the isolated store snapshot rehearsal.'
store_base=$(awk -F= '$1 == "store_smoke_base" {value=$2} END {print value}' "$record")
[[ "$store_base" =~ ^sha256:[a-f0-9]{64}$ ]] || fail 'Store rehearsal image identity is missing.'
exec 9>"$root/.lock"
flock -n 9 || fail 'Another toolkit operation holds the lock.'
container=$(docker inspect -f '{{.Id}}' "$service")
[[ "$container" =~ ^[a-f0-9]{64}$ ]] || fail 'Store container not found.'
[[ $(docker inspect -f '{{.Image}}' "$container") == "$store_base" ]] || fail 'Store image differs from the rehearsed store image.'
[[ $(docker image inspect -f '{{.Id}}' "$tag") == "$image" ]] || fail 'Candidate tag no longer identifies the tested image.'
[[ $(docker inspect -f '{{index .Config.Labels "com.docker.compose.project"}}' "$container") == "$project" ]] || fail 'Unexpected store project.'
[[ $(docker inspect -f '{{index .Config.Labels "com.docker.compose.project.config_files"}}' "$container") == "$compose_file" ]] || fail 'Unexpected store Compose file.'
[[ $(docker inspect -f '{{range .Mounts}}{{if eq .Destination "/app/.env"}}{{.Source}}{{end}}{{end}}' "$container") == /opt/docker/ospos/nandana-stores/.env ]] || fail 'Store configuration mount changed.'
[[ $(docker inspect -f '{{range .Mounts}}{{if eq .Destination "/app/public/uploads"}}{{.Source}}{{end}}{{end}}' "$container") == /var/lib/docker/volumes/nandana-stores-ospos_nandana_uploads/_data ]] || fail 'Store uploads mount changed.'
[[ $(docker inspect -f '{{range .Mounts}}{{if eq .Destination "/app/writable/logs"}}{{.Source}}{{end}}{{end}}' "$container") == /var/lib/docker/volumes/nandana-stores-ospos_nandana_logs/_data ]] || fail 'Store logs mount changed.'
docker exec "$container" sh -c 'test "$MYSQL_HOST_NAME" = nandana-db' || fail 'Store database host is unexpected.'
docker diff "$container" | awk '$2 ~ /^\/app\// && $2 !~ /^\/app\/writable(\/|$)/ && $2 !~ /^\/app\/public\/uploads(\/|$)/ && $2 != "/app/.env" {found=1} END {exit found}' || fail 'Store has application changes outside its image.'
scratch=$(mktemp -d "$releases/plan-XXXXXX")
trap 'rm -rf "$scratch"' EXIT
sudo -n cat "$compose_file" > "$scratch/original.yml"
python3 "$helpers/compose-image.py" "$scratch/original.yml" "$scratch/candidate.yml" "$service" "$tag"
sudo -n docker compose -p "$project" --project-directory "$compose_dir" -f "$compose_file" config --format json > "$scratch/live.json" 2> "$scratch/error.log" || fail 'Could not render live Compose configuration.'
sudo -n docker compose -p "$project" --project-directory "$compose_dir" -f "$scratch/original.yml" config --format json > "$scratch/original.json" 2>> "$scratch/error.log" || fail 'Could not render copied Compose configuration.'
sudo -n docker compose -p "$project" --project-directory "$compose_dir" -f "$scratch/candidate.yml" config --format json > "$scratch/candidate.json" 2>> "$scratch/error.log" || fail 'Could not render candidate Compose configuration.'
python3 - "$scratch/live.json" "$scratch/original.json" <<'PY'
import json,sys
with open(sys.argv[1]) as first, open(sys.argv[2]) as second:
    if json.load(first) != json.load(second):
        raise SystemExit('Copied Compose file resolves differently from the live configuration')
PY
python3 "$helpers/compose-check.py" "$scratch/original.json" "$scratch/candidate.json" "$service" "$tag"
current_hash=$(sudo -n sha256sum "$compose_file" | awk '{print $1}')
[[ "$current_hash" == "$(sha256sum "$scratch/original.yml" | awk '{print $1}')" ]] || fail 'Compose file changed during planning.'
[[ $(docker inspect -f '{{.Id}}' "$service") == "$container" ]] || fail 'Store container changed during planning.'
plan="$releases/$id-nandana-stores.plan"
[[ ! -e "$plan" ]] || fail 'A plan already exists for this release; retain it and build a new candidate.'
{ printf 'image=%s\nbase_image=%s\nstore_base=%s\ncontainer=%s\ncompose_sha256=%s\nplanned_at=%s\n' "$image" "$base" "$store_base" "$container" "$current_hash" "$(date -u +%Y-%m-%dT%H:%M:%SZ)"; } > "$plan"
printf 'Nandana promotion plan verified: %s\n' "$plan"


