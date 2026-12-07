#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
target=${1:-}; id=${2:-}; helpers=${3:-}
root="$HOME/ospos-toolkit-backups"; releases="$HOME/ospos-toolkit-releases"
fail() { printf '%s\n' "$*" >&2; exit 1; }
[[ "$id" =~ ^[a-f0-9]{32}$ && "$helpers" == "$HOME/ospos-toolkit-incoming/$id" && -d "$helpers" && ! -L "$helpers" ]] || fail 'Invalid release or helpers.'
case "$target" in
 test) service=stable-test-ospos; project=ospos-stable-test; compose_dir=/var/lib/docker/volumes/portainer_data/_data/compose/5; prefix=test ;;
 nandana-stores) service=nandana-ospos; project=nandana-stores-ospos; compose_dir=/var/lib/docker/volumes/portainer_data/_data/compose/3; prefix=nandana-stores ;;
 *) fail 'Unsupported migration target.' ;;
esac
record="$releases/$id.record"; evidence="$releases/$id-$prefix-migration.evidence"; compose_file="$compose_dir/docker-compose.yml"
[[ -f "$record" && ! -L "$record" && -f "$evidence" && ! -L "$evidence" ]] || fail 'Candidate record or migration evidence is missing.'
field() { awk -F= -v key="$2" '$1 == key {v=$2} END {print v}' "$1"; }
image=$(field "$record" image); tag=$(field "$record" tag); manifest_hash=$(field "$record" manifest_sha256)
[[ $(field "$record" migration_required) == true && $(field "$record" validation_profile) == full ]] || fail 'Migration and full validation evidence are required.'
[[ "$image" =~ ^sha256:[a-f0-9]{64}$ && "$tag" == "ospos-toolkit:candidate-$id" && "$manifest_hash" =~ ^[a-f0-9]{64}$ ]] || fail 'Invalid candidate record.'
manifest="$releases/$id.manifest.json"
[[ -f "$manifest" && ! -L "$manifest" && $(sha256sum "$manifest" | awk '{print $1}') == "$manifest_hash" ]] || fail 'Candidate manifest changed.'
[[ $(field "$record" validation_base) == "$(field "$record" base_commit)" && $(field "$record" validation_commit) == "$(field "$record" source_commit)" ]] || fail 'Validation commits do not match the candidate.'
[[ $(field "$evidence" target) == "$target" && $(field "$evidence" image) == "$image" && $(field "$evidence" manifest_sha256) == "$manifest_hash" ]] || fail 'Migration rehearsal does not match the candidate.'
snapshot=$(field "$evidence" backup); snapshot_hash=$(field "$evidence" backup_sha256)
[[ "$snapshot" == "$root/$prefix-"* && -d "$snapshot" && ! -L "$snapshot" && ! -e "$snapshot/INCOMPLETE" && "$snapshot_hash" =~ ^[a-f0-9]{64}$ ]] || fail 'Rehearsal snapshot is unavailable.'
[[ $(sha256sum "$snapshot/SHA256SUMS" | awk '{print $1}') == "$snapshot_hash" ]] || fail 'Rehearsal snapshot checksums changed.'
(cd "$snapshot" && sha256sum -c --quiet SHA256SUMS) || fail 'Rehearsal snapshot integrity failed.'
if [[ "$target" == nandana-stores ]]; then
 [[ $(field "$record" deployed_image) == "$image" && $(docker inspect -f '{{.Image}}' stable-test-ospos) == "$image" ]] || fail 'The exact candidate must be deployed to test first.'
fi
exec 9>"$root/.lock"; flock -n 9 || fail 'Another toolkit operation holds the lock.'
container=$(docker inspect -f '{{.Id}}' "$service")
[[ "$container" =~ ^[a-f0-9]{64}$ && $(docker inspect -f '{{.Image}}' "$container") == "$(field "$evidence" base)" ]] || fail 'Target image changed since rehearsal.'
[[ $(docker image inspect -f '{{.Id}}' "$tag") == "$image" ]] || fail 'Candidate tag changed.'
[[ $(docker inspect -f '{{index .Config.Labels "com.docker.compose.project"}}' "$container") == "$project" && $(docker inspect -f '{{index .Config.Labels "com.docker.compose.project.config_files"}}' "$container") == "$compose_file" ]] || fail 'Target Compose identity changed.'
docker diff "$container" | awk '$2 ~ /^\/app\// && $2 !~ /^\/app\/writable(\/|$)/ && $2 !~ /^\/app\/public\/uploads(\/|$)/ && $2 != "/app/.env" {found=1} END {exit found}' || fail 'Target has application changes outside its image.'
scratch=$(mktemp -d "$releases/migration-plan-XXXXXX")
trap 'rm -rf "$scratch"' EXIT
sudo -n cat "$compose_file" > "$scratch/original.yml"
python3 "$helpers/compose-image.py" "$scratch/original.yml" "$scratch/candidate.yml" "$service" "$tag"
sudo -n docker compose -p "$project" --project-directory "$compose_dir" -f "$compose_file" config --format json > "$scratch/live.json" 2> "$scratch/error.log" || fail 'Could not render live Compose configuration.'
sudo -n docker compose -p "$project" --project-directory "$compose_dir" -f "$scratch/original.yml" config --format json > "$scratch/original.json" 2>> "$scratch/error.log" || fail 'Could not render copied Compose configuration.'
sudo -n docker compose -p "$project" --project-directory "$compose_dir" -f "$scratch/candidate.yml" config --format json > "$scratch/candidate.json" 2>> "$scratch/error.log" || fail 'Could not render candidate Compose configuration.'
python3 - "$scratch/live.json" "$scratch/original.json" <<'PY'
import json,sys
with open(sys.argv[1]) as first, open(sys.argv[2]) as second:
    if json.load(first) != json.load(second): raise SystemExit('Copied Compose does not match live configuration')
PY
python3 "$helpers/compose-check.py" "$scratch/original.json" "$scratch/candidate.json" "$service" "$tag"
compose_hash=$(sudo -n sha256sum "$compose_file" | awk '{print $1}')
[[ "$compose_hash" == "$(sha256sum "$scratch/original.yml" | awk '{print $1}')" && $(docker inspect -f '{{.Id}}' "$service") == "$container" ]] || fail 'Target changed during planning.'
evidence_hash=$(sha256sum "$evidence" | awk '{print $1}')
plan="$releases/$id-$prefix-migration.plan"
(set -o noclobber; printf 'target=%s\nimage=%s\nbase=%s\ncontainer=%s\ncompose_sha256=%s\nevidence_sha256=%s\nplanned_at=%s\n' "$target" "$image" "$(field "$evidence" base)" "$container" "$compose_hash" "$evidence_hash" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" > "$plan") || fail 'Migration plan already exists.'
printf 'Migration plan verified for %s: %s\n' "$target" "$plan"

