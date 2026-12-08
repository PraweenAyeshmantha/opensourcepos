#!/usr/bin/env bash
set -Eeuo pipefail
root=$(cd "$(dirname "$0")/.." && pwd)
helper=${SCHEMA_OBJECTS_HELPER:-$root/schema-objects.sh}
db_image=${TEST_DB_IMAGE:-mariadb:11.8}
scratch=$(mktemp -d)
id=$(date +%s)-$$
database="ospos-schema-objects-test-$id"
database_copy="ospos-schema-objects-copy-$id"
cleanup() {
  local result=$?
  docker rm -fv "$database" >/dev/null 2>&1 || true
  docker rm -fv "$database_copy" >/dev/null 2>&1 || true
  rm -rf "$scratch"
  exit "$result"
}
trap cleanup EXIT
tr -d '\r' < "$helper" > "$scratch/schema-objects.sh"
source "$scratch/schema-objects.sh"
docker run -d --name "$database" --network none --tmpfs /var/lib/mysql:rw,size=268435456 -e MARIADB_ROOT_PASSWORD=fixture -e MARIADB_DATABASE=fixture "$db_image" >/dev/null
ready=no
for _ in {1..60}; do
  if docker exec "$database" sh -c 'MYSQL_PWD=fixture mariadb --protocol=tcp -h 127.0.0.1 -uroot -N -e "SELECT 1"' >/dev/null 2>&1; then ready=yes; break; fi
  sleep 1
done
[[ "$ready" == yes ]] || { echo 'Fixture database failed to start.' >&2; exit 1; }
sql() { docker exec "$database" sh -ec 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; mariadb -uroot "$MARIADB_DATABASE" -e "$1"' sh "$1" >/dev/null; }
sql 'CREATE TABLE item (id INT PRIMARY KEY)'
snapshot_schema_objects "$database" "$scratch/no-views" "$scratch/no-views-before" capture
snapshot_schema_objects "$database" "$scratch/no-views" "$scratch/no-views-after" compare
cmp -s "$scratch/no-views-before" "$scratch/no-views-after" || { echo 'Empty object state was not stable.' >&2; exit 1; }
sql 'CREATE VIEW item_view AS SELECT id FROM item; CREATE TRIGGER item_trigger BEFORE INSERT ON item FOR EACH ROW SET NEW.id = NEW.id; CREATE PROCEDURE item_proc() SELECT 1; CREATE EVENT item_event ON SCHEDULE AT CURRENT_TIMESTAMP + INTERVAL 1 DAY DO SET @fixture = 1'
snapshot_schema_objects "$database" "$scratch/views" "$scratch/before" capture
docker run -d --name "$database_copy" --network none --tmpfs /var/lib/mysql:rw,size=268435456 -e MARIADB_ROOT_PASSWORD=fixture -e MARIADB_DATABASE=fixture "$db_image" >/dev/null
ready=no
for _ in {1..60}; do
  if docker exec "$database_copy" sh -c 'MYSQL_PWD=fixture mariadb --protocol=tcp -h 127.0.0.1 -uroot -N -e "SELECT 1"' >/dev/null 2>&1; then ready=yes; break; fi
  sleep 1
done
[[ "$ready" == yes ]] || { echo 'Copied fixture database failed to start.' >&2; exit 1; }
docker exec "$database" sh -ec 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; exec mariadb-dump -uroot --single-transaction --routines --events --triggers --databases "$MARIADB_DATABASE"' | docker exec -i "$database_copy" sh -ec 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; exec mariadb -uroot'
snapshot_schema_objects "$database_copy" "$scratch/copy.views" "$scratch/copied" capture
cmp -s "$scratch/before" "$scratch/copied" || { echo 'Restored snapshot changed the object fingerprint.' >&2; exit 1; }
sql 'CREATE TABLE added_item (id INT)'
snapshot_schema_objects "$database" "$scratch/views" "$scratch/additive" compare
cmp -s "$scratch/before" "$scratch/additive" || { echo 'Additive table changed the object fingerprint.' >&2; exit 1; }
sql 'DROP VIEW item_view'
if snapshot_schema_objects "$database" "$scratch/views" "$scratch/after-view" compare 2> "$scratch/expected-error"; then
  cmp -s "$scratch/before" "$scratch/after-view" && { echo 'Dropped view was not detected.' >&2; exit 1; }
fi
sql 'CREATE VIEW item_view AS SELECT id FROM item'
for name in trigger routine event; do
  case "$name" in
    trigger) drop='DROP TRIGGER item_trigger'; restore='CREATE TRIGGER item_trigger BEFORE INSERT ON item FOR EACH ROW SET NEW.id = NEW.id' ;;
    routine) drop='DROP PROCEDURE item_proc'; restore='CREATE PROCEDURE item_proc() SELECT 1' ;;
    event) drop='DROP EVENT item_event'; restore='CREATE EVENT item_event ON SCHEDULE AT CURRENT_TIMESTAMP + INTERVAL 1 DAY DO SET @fixture = 1' ;;
  esac
  snapshot_schema_objects "$database" "$scratch/views" "$scratch/current" compare
  sql "$drop"
  if snapshot_schema_objects "$database" "$scratch/views" "$scratch/after" compare && cmp -s "$scratch/current" "$scratch/after"; then
    echo "Dropped $name was not detected." >&2; exit 1
  fi
  sql "$restore"
done
echo 'Database object guard fixtures passed.'
