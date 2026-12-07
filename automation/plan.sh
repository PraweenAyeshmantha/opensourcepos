#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
id=${1:-}
helpers=${2:-}
root="$HOME/ospos-toolkit-backups"
releases="$HOME/ospos-toolkit-releases"
compose_dir=/var/lib/docker/volumes/portainer_data/_data/compose/5
compose_file="$compose_dir/docker-compose.yml"
service=stable-test-ospos
project=ospos-stable-test
fail() { printf '%s\n' "$*" >&2; exit 1; }
[[ "$id" =~ ^[a-f0-9]{32}$ && "$helpers" == "$HOME/ospos-toolkit-incoming/$id" && -d "$helpers" && ! -L "$helpers" ]] || fail 'Invalid release or helper directory.'
record="$releases/$id.record"
[[ -f "$record" && ! -L "$record" ]] || fail 'Release record not found.'
if grep -q '^status=validation-only-retired$' "$record"; then fail 'Release is retired.'; fi
image=$(awk -F= '$1 == "image" {print $2}' "$record")
base=$(awk -F= '$1 == "base_image" {print $2}' "$record")
tag=$(awk -F= '$1 == "tag" {print $2}' "$record")
[[ "$image" =~ ^sha256:[a-f0-9]{64}$ && "$base" =~ ^sha256:[a-f0-9]{64}$ && "$tag" == "ospos-toolkit:candidate-$id" ]] || fail 'Invalid release record.'
[[ $(awk -F= '$1 == "smoke_image" {value=$2} END {print value}' "$record") == "$image" ]] || fail 'The exact candidate image has not passed isolated smoke testing.'
exec 9>"$root/.lock"
flock -n 9 || fail 'Another toolkit operation holds the lock.'
container=$(docker inspect -f '{{.Id}}' "$service")
[[ "$container" =~ ^[a-f0-9]{64}$ ]] || fail 'Test container not found.'
[[ $(docker inspect -f '{{.Image}}' "$container") == "$base" ]] || fail 'Running test image differs from the candidate base.'
[[ $(docker image inspect -f '{{.Id}}' "$tag") == "$image" ]] || fail 'Candidate tag no longer identifies the tested image.'
[[ $(docker inspect -f '{{index .Config.Labels "com.docker.compose.project"}}' "$container") == "$project" ]] || fail 'Unexpected test project.'
[[ $(docker inspect -f '{{index .Config.Labels "com.docker.compose.project.config_files"}}' "$container") == "$compose_file" ]] || fail 'Unexpected Compose file.'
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
[[ $(docker inspect -f '{{.Id}}' "$service") == "$container" ]] || fail 'Test container changed during planning.'
plan="$releases/$id.plan"
[[ ! -e "$plan" ]] || fail 'A plan already exists for this release; retain it and build a new candidate.'
{ printf 'image=%s\nbase_image=%s\ncontainer=%s\ncompose_sha256=%s\nplanned_at=%s\n' "$image" "$base" "$container" "$current_hash" "$(date -u +%Y-%m-%dT%H:%M:%SZ)"; } > "$plan"
printf 'Test cutover plan verified: %s\n' "$plan"
