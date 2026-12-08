#!/usr/bin/env bash

snapshot_schema_objects() {
  local database="$1" views="$2" output="$3" mode="$4"
  [[ "$mode" == capture || "$mode" == compare ]] || return 1
  if [[ "$mode" == capture ]]; then
    docker exec "$database" sh -ec 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; exec mariadb -uroot -N -B "$MARIADB_DATABASE" -e "SHOW FULL TABLES WHERE Table_type = 0x56494557"' | awk '{print $1}' | LC_ALL=C sort > "$views" || return 1
  fi
  [[ -f "$views" && ! -L "$views" ]] || return 1
  {
    printf '%s\n' '--- routines, events and triggers ---'
    docker exec "$database" sh -ec 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; exec mariadb-dump -uroot --single-transaction --skip-lock-tables --no-data --no-create-info --no-create-db --routines --events --triggers --skip-comments --skip-dump-date "$MARIADB_DATABASE"' || return 1
    printf '%s\n' '--- existing views ---'
    while IFS= read -r view; do
      [[ "$view" =~ ^[a-zA-Z0-9_]+$ ]] || return 1
      printf 'SHOW CREATE VIEW `%s`;\n' "$view"
    done < "$views" | docker exec -i "$database" sh -ec 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; exec mariadb -uroot -N -B "$MARIADB_DATABASE"' || return 1
  } > "$output"
}
