#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
real_home=$HOME
id=$(openssl rand -hex 16)
fixture=$(mktemp -d "$real_home/ospos-toolkit-fixture-XXXXXX")
app="ospos-fixture-app-$id"
db="ospos-fixture-db-$id"
project="ospos-fixture-$id"
tag="ospos-toolkit:candidate-$id"
base_tag="ospos-toolkit:fixture-base-$id"
compose_dir="$fixture/compose"
compose_file="$compose_dir/docker-compose.yml"
log="$fixture/test.log"
cleanup() {
  local result=$?
  if [[ -n "${test_app:-}" ]]; then docker rm -fv "$test_app" >> "$log" 2>&1 || true; fi
  if [[ -f "$compose_file" ]]; then docker compose -p "$project" -f "$compose_file" down --volumes --remove-orphans >> "$log" 2>&1 || result=1; fi
  if [[ "${rollback_id:-}" =~ ^[a-f0-9]{32}$ ]]; then docker image rm "ospos-toolkit:candidate-$rollback_id" >> "$log" 2>&1 || true; fi
  docker image rm "$tag" "$base_tag" >> "$log" 2>&1 || true
  if [[ "$fixture" == "$real_home"/ospos-toolkit-fixture-* && -d "$fixture" && ! -L "$fixture" ]]; then
    if (( result == 0 )); then rm -rf "$fixture"; else printf 'Fixture retained for diagnosis: %s\n' "$fixture" >&2; fi
  else
    printf 'Unexpected fixture path; manual cleanup required.\n' >&2
    result=1
  fi
  exit "$result"
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM
snapshot=${1:-}
helpers=${2:-}
mode=${3:-success}
[[ "$mode" =~ ^(success|before-backup|after-compose|failed-smoke|rollback|rollback-schema|store-backup|store-smoke|store-plan|store-promote|store-promote-different-base|store-promote-rollback|store-promote-before|store-promote-after|store-promote-smoke|store-promote-schema|store-promote-schema-race)$ ]] || { echo 'Invalid fixture mode.' >&2; exit 2; }
[[ "$snapshot" == "$real_home"/ospos-toolkit-backups/test-* && -d "$snapshot" && ! -L "$snapshot" && ! -e "$snapshot/INCOMPLETE" ]] || { echo 'Invalid test snapshot.' >&2; exit 1; }
[[ "$helpers" == "$real_home"/ospos-toolkit-incoming/* && -d "$helpers" && ! -L "$helpers" ]] || { echo 'Invalid helper directory.' >&2; exit 1; }
(cd "$snapshot" && sha256sum -c --quiet SHA256SUMS)
read -r _ base < "$snapshot/image.txt"
[[ "$base" =~ ^sha256:[a-f0-9]{64}$ ]] || exit 1
docker image inspect "$base" >/dev/null
db_image=$(docker inspect -f '{{.Image}}' stable-test-db)
db_name=$(docker inspect stable-test-db | python3 -c 'import json,re,sys; e=json.load(sys.stdin)[0]["Config"]["Env"]; v=[x.split("=",1)[1] for x in e if x.startswith("MARIADB_DATABASE=")]; assert len(v)==1 and re.fullmatch(r"[A-Za-z0-9_]+",v[0]); print(v[0])')
password=$(openssl rand -hex 24)
port=$(python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1]); s.close()')
mkdir -p "$compose_dir" "$fixture/uploads" "$fixture/logs" "$fixture/ospos-toolkit-backups" "$fixture/ospos-toolkit-releases" "$fixture/ospos-toolkit-incoming/$id"
cp "$snapshot/app.env" "$fixture/config.env"
chmod 644 "$fixture/config.env"
sudo -n chown 33:33 "$fixture/logs"
tar -xzf "$snapshot/uploads.tar.gz" -C "$fixture/uploads" --no-same-owner --no-same-permissions
cp "$helpers/compose-image.py" "$helpers/compose-check.py" "$fixture/ospos-toolkit-incoming/$id/"
printf 'MARIADB_ROOT_PASSWORD=%s\nMARIADB_DATABASE=%s\nMARIADB_USER=ospos_stage\nMARIADB_PASSWORD=%s\n' "$password" "$db_name" "$password" > "$fixture/db.env"
printf 'MYSQL_HOST_NAME=%s\nMYSQL_DB_NAME=%s\nMYSQL_USERNAME=ospos_stage\nMYSQL_PASSWORD=%s\n' "$db" "$db_name" "$password" > "$fixture/app.env"
unset password
docker tag "$base" "$base_tag"
printf 'FROM %s\nLABEL ospos.fixture=%s\n' "$base_tag" "$id" | docker build --quiet -t "$tag" - > "$log" 2>&1
image=$(docker image inspect -f '{{.Id}}' "$tag")
python3 - "$compose_file" "$app" "$db" "$base_tag" "$db_image" "$fixture" "$port" "$mode" <<'PY'
import sys,yaml
path,app,db,base,db_image,root,port,_mode=sys.argv[1:]
config={'services': {db: {'image':db_image,'container_name':db,'env_file':[root+'/db.env'],'networks':['internal']}, app: {'image':base,'container_name':app,'env_file':[root+'/app.env'],'volumes':[root+'/config.env:/app/.env:ro',root+'/uploads:/app/public/uploads:ro',root+'/logs:/app/writable/logs'],'networks':['internal']}}, 'networks': {'internal': {'internal':True}}}
with open(path,'w',encoding='utf-8') as f: yaml.safe_dump(config,f,sort_keys=False)
PY
docker compose -p "$project" -f "$compose_file" up -d "$db" >> "$log" 2>&1
ready=no
for _ in {1..60}; do if docker exec "$db" sh -c 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; mariadb --protocol=tcp -h 127.0.0.1 -uroot -N -e "SELECT 1"' >/dev/null 2>&1; then ready=yes; break; fi; sleep 1; done
[[ "$ready" == yes ]] || { echo 'Fixture database did not start.' >&2; exit 1; }
gzip -cd "$snapshot/database.sql.gz" | docker exec -i "$db" sh -c 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; mariadb -uroot' >> "$log" 2>&1
docker exec "$db" sh -c 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; mariadb -uroot "$MARIADB_DATABASE" -e "CREATE TABLE ospos_toolkit_probe (id INT PRIMARY KEY) ENGINE=InnoDB"' >> "$log" 2>&1
docker compose -p "$project" -f "$compose_file" up -d --no-deps "$app" >> "$log" 2>&1
ready=no
for _ in {1..30}; do if docker exec "$app" sh -c 'curl -fsS --max-time 5 http://127.0.0.1/login -o /tmp/fixture-login && grep -Eiq "<html" /tmp/fixture-login && grep -Eiq "login|sign.in" /tmp/fixture-login' >/dev/null 2>&1; then ready=yes; break; fi; sleep 1; done
[[ "$ready" == yes ]] || { echo 'Fixture application did not start.' >&2; exit 1; }
if [[ "$mode" == store-backup || "$mode" == store-smoke || "$mode" == store-plan || "$mode" == store-promote* ]]; then
  python3 - "$helpers/backup-store.sh" "$fixture/store-backup.sh" "$app" "$db" "$project" "$compose_file" "$fixture" <<'PY'
import pathlib,sys
source,out,app,db,project,compose,root=sys.argv[1:]
s=pathlib.Path(source).read_text(encoding='utf-8')
for old,new in [('/var/lib/docker/volumes/portainer_data/_data/compose/3/docker-compose.yml',compose),('/opt/docker/ospos/nandana-stores/.env',root+'/config.env'),('/var/lib/docker/volumes/nandana-stores-ospos_nandana_uploads/_data',root+'/uploads'),('/var/lib/docker/volumes/nandana-stores-ospos_nandana_logs/_data',root+'/logs'),('nandana-ospos',app),('nandana-db',db),('nandana-stores-ospos',project)]: s=s.replace(old,new)
for forbidden in ('nandana-ospos','nandana-db','nandana-stores-ospos','/var/lib/docker/volumes/portainer_data','/opt/docker/ospos/nandana-stores','/var/lib/docker/volumes/nandana-stores'):
    if forbidden in s: raise SystemExit('Unsafe store fixture transformation: '+forbidden)
pathlib.Path(out).write_text(s,encoding='utf-8')
PY
  output=$(HOME="$fixture" bash "$fixture/store-backup.sh" backup nandana-stores 2>> "$log")
  backup=$(printf '%s\n' "$output" | awk '/^Verified live store snapshot:/ {print $5}')
  [[ "$backup" == "$fixture"/ospos-toolkit-backups/nandana-stores-* ]] || { echo 'Store fixture backup missing.' >&2; exit 1; }
  HOME="$fixture" bash "$fixture/store-backup.sh" verify nandana-stores "$backup" >> "$log" 2>&1
  if [[ "$mode" == store-smoke || "$mode" == store-plan || "$mode" == store-promote* ]]; then
    test_app="ospos-fixture-tested-$id"
    network="${project}_internal"
    docker run -d --name "$test_app" --network "$network" --env-file "$fixture/app.env" --mount "type=bind,src=$fixture/config.env,dst=/app/.env,readonly" --mount "type=bind,src=$fixture/uploads,dst=/app/public/uploads,readonly" "$image" >> "$log" 2>&1
    printf 'image=%s\nbase_image=%s\ndeployed_image=%s\ntag=%s\n' "$image" "$base" "$image" "$tag" > "$fixture/ospos-toolkit-releases/$id.record"
    python3 - "$helpers/smoke-store.sh" "$fixture/store-smoke.sh" "$test_app" "$app" "$db" "$project" "$compose_file" "$fixture" <<'PY'
import pathlib,sys
source,out,test,app,db,project,compose,root=sys.argv[1:]
s=pathlib.Path(source).read_text(encoding='utf-8')
for old,new in [('/var/lib/docker/volumes/portainer_data/_data/compose/3/docker-compose.yml',compose),('/opt/docker/ospos/nandana-stores/.env',root+'/config.env'),('/var/lib/docker/volumes/nandana-stores-ospos_nandana_uploads/_data',root+'/uploads'),('/var/lib/docker/volumes/nandana-stores-ospos_nandana_logs/_data',root+'/logs'),('nandana-stores-ospos',project),('stable-test-ospos',test),('nandana-ospos',app),('nandana-db',db)]: s=s.replace(old,new)
for forbidden in ('stable-test-ospos','nandana-ospos','nandana-db','nandana-stores-ospos','/var/lib/docker/volumes/portainer_data','/opt/docker/ospos/nandana-stores','/var/lib/docker/volumes/nandana-stores'):
    if forbidden in s: raise SystemExit('Unsafe store smoke fixture transformation: '+forbidden)
pathlib.Path(out).write_text(s,encoding='utf-8')
PY
    if [[ "$mode" == store-promote-different-base ]]; then
      sed -i "s/^base_image=.*/base_image=$image/" "$fixture/ospos-toolkit-releases/$id.record"
      printf 'validation_profile=full\n' >> "$fixture/ospos-toolkit-releases/$id.record"
      if HOME="$fixture" bash "$fixture/store-smoke.sh" nandana-stores "$id" "$backup" >> "$log" 2>&1; then echo 'Different base without acknowledgement was accepted.' >&2; exit 1; fi
    fi
    HOME="$fixture" bash "$fixture/store-smoke.sh" nandana-stores "$id" "$backup" acknowledged >> "$log" 2>&1 || { echo 'Store smoke fixture failed.' >&2; exit 1; }
    grep -Fx "store_smoke_image=$image" "$fixture/ospos-toolkit-releases/$id.record" >/dev/null
    if [[ "$mode" == store-plan ]]; then
      python3 - "$helpers/promotion-plan.sh" "$fixture/store-plan.sh" "$test_app" "$app" "$db" "$project" "$compose_dir" "$fixture" <<'PY'
import pathlib,sys
source,out,test,app,db,project,compose,root=sys.argv[1:]
s=pathlib.Path(source).read_text(encoding='utf-8')
for old,new in [('/var/lib/docker/volumes/portainer_data/_data/compose/3',compose),('/opt/docker/ospos/nandana-stores/.env',root+'/config.env'),('/var/lib/docker/volumes/nandana-stores-ospos_nandana_uploads/_data',root+'/uploads'),('/var/lib/docker/volumes/nandana-stores-ospos_nandana_logs/_data',root+'/logs'),('nandana-stores-ospos',project),('stable-test-ospos',test),('nandana-ospos',app),('nandana-db',db)]: s=s.replace(old,new)
for forbidden in ('stable-test-ospos','nandana-ospos','nandana-db','nandana-stores-ospos','/var/lib/docker/volumes/portainer_data','/opt/docker/ospos/nandana-stores','/var/lib/docker/volumes/nandana-stores'):
    if forbidden in s: raise SystemExit('Unsafe promotion plan fixture transformation: '+forbidden)
pathlib.Path(out).write_text(s,encoding='utf-8')
PY
      before_id=$(docker inspect -f '{{.Id}}' "$app")
      before_hash=$(sha256sum "$compose_file" | awk '{print $1}')
      HOME="$fixture" bash "$fixture/store-plan.sh" "$id" "$fixture/ospos-toolkit-incoming/$id" >> "$log" 2>&1 || { echo 'Store promotion plan fixture failed.' >&2; exit 1; }
      [[ -f "$fixture/ospos-toolkit-releases/$id-nandana-stores.plan" && $(docker inspect -f '{{.Id}} {{.State.Running}}' "$app") == "$before_id true" && $(sha256sum "$compose_file" | awk '{print $1}') == "$before_hash" ]] || { echo 'Store promotion plan changed fixture state.' >&2; exit 1; }
      printf '%s\n' 'Read-only store promotion plan passed without changing the fixture.'
      exit 0
    fi
    if [[ "$mode" == store-promote* ]]; then
      printf 'base_commit=%040d\nsource_commit=%040d\nsmoke_image=%s\nvalidation_base=%040d\nvalidation_commit=%040d\nvalidation_profile=full\n' 1 2 "$image" 1 2 >> "$fixture/ospos-toolkit-releases/$id.record"
      fixture_helpers="$fixture/ospos-toolkit-incoming/$id"
      cp "$fixture/store-backup.sh" "$fixture_helpers/backup-store.sh"
      python3 - "$helpers/promote.sh" "$fixture/store-promote.sh" "$test_app" "$app" "$db" "$project" "$compose_dir" "$fixture" "$port" "$mode" <<'PY'
import pathlib,sys
source,out,test,app,db,project,compose,root,port,mode=sys.argv[1:]
s=pathlib.Path(source).read_text(encoding='utf-8')
for old,new in [('/var/lib/docker/volumes/portainer_data/_data/compose/3',compose),('/opt/docker/ospos/nandana-stores/.env',root+'/config.env'),('/var/lib/docker/volumes/nandana-stores-ospos_nandana_uploads/_data',root+'/uploads'),('/var/lib/docker/volumes/nandana-stores-ospos_nandana_logs/_data',root+'/logs'),('nandana-stores-ospos',project),('stable-test-ospos',test),('stable-test-db',db),('nandana-ospos',app),('nandana-db',db),('127.0.0.1:8082','127.0.0.1:'+port)]: s=s.replace(old,new)
old='code=$(curl --silent --show-error --max-time 5 --output "$scratch/login" --write-out \'%{http_code}\' http://127.0.0.1:'+port+'/login 2>/dev/null || true)'
new='code=$(docker exec '+app+' curl --silent --show-error --max-time 5 --output /tmp/fixture-login --write-out \'%{http_code}\' http://127.0.0.1/login 2>/dev/null || true)\n      docker exec '+app+' cat /tmp/fixture-login > "$scratch/login" 2>/dev/null || true'
if s.count(old) != 1: raise SystemExit('Store fixture login substitution failed')
s=s.replace(old,new)
hooks={
    'store-promote-before': 'docker stop "$old_id" > /dev/null || fail \'Could not stop the store application.\'',
    'store-promote-after': 'sudo -n mv -fT -- "$temp_compose" "$compose_file"',
    'store-promote-smoke': '[[ "$ok" == yes ]] || fail \'Candidate login smoke check failed.\'',
    'store-promote-schema': 'test_schema=$(schema_without_db_name '+db+')',
    'store-promote-schema-race': 'before_schema=$(schema_fingerprint "$db_id")',
}
if mode in hooks:
    hook=hooks[mode]
    if s.count(hook) != 1: raise SystemExit('Store fixture failure hook not found uniquely')
    action='\n    test_schema='+('0'*64) if mode in ('store-promote-schema','store-promote-schema-race') else '\n    false'
    s=s.replace(hook,hook+action,1)
for forbidden in ('stable-test-ospos','stable-test-db','nandana-ospos','nandana-db','nandana-stores-ospos','/var/lib/docker/volumes/portainer_data','/opt/docker/ospos/nandana-stores','/var/lib/docker/volumes/nandana-stores','127.0.0.1:8082'):
    if forbidden in s: raise SystemExit('Unsafe promotion fixture transformation: '+forbidden)
pathlib.Path(out).write_text(s,encoding='utf-8')
PY
      current_container=$(docker inspect -f '{{.Id}}' "$app")
      current_hash=$(sha256sum "$compose_file" | awk '{print $1}')
      test_base=$base
      if [[ "$mode" == store-promote-different-base ]]; then test_base=$image; fi
      printf 'image=%s\nbase_image=%s\nstore_base=%s\ncontainer=%s\ncompose_sha256=%s\n' "$image" "$test_base" "$base" "$current_container" "$current_hash" > "$fixture/ospos-toolkit-releases/$id-nandana-stores.plan"
      if [[ "$mode" == store-promote-rollback ]]; then
        docker exec "$db" sh -c 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; mariadb -uroot "$MARIADB_DATABASE" -e "INSERT INTO ospos_toolkit_probe VALUES (1)"' >> "$log" 2>&1
        printf 'rollback_of=%s\n' "$(printf '%032d' 9)" >> "$fixture/ospos-toolkit-releases/$id.record"
      fi
      script_hash=$(sha256sum "$fixture/store-promote.sh" | awk '{print $1}')
      printf '%s\n' "$script_hash" > "$fixture/ospos-toolkit-releases/.store-cutover-enabled"
      if HOME="$fixture" bash "$fixture/store-promote.sh" nandana-stores "$id" "$fixture_helpers" "$script_hash" not-approved >> "$log" 2>&1; then echo 'Promotion without explicit approval was accepted.' >&2; exit 1; fi
      [[ $(docker inspect -f '{{.Id}} {{.State.Running}}' "$app") == "$current_container true" ]] || { echo 'Unapproved promotion changed the store fixture.' >&2; exit 1; }
      if [[ "$mode" == store-promote-rollback || "$mode" == store-promote-different-base ]]; then
        if HOME="$fixture" bash "$fixture/store-promote.sh" nandana-stores "$id" "$fixture_helpers" "$script_hash" approved not-acknowledged >> "$log" 2>&1; then echo 'Store rollback without compatibility acknowledgement was accepted.' >&2; exit 1; fi
        [[ $(docker inspect -f '{{.Id}} {{.State.Running}}' "$app") == "$current_container true" ]] || { echo 'Unacknowledged rollback changed the store fixture.' >&2; exit 1; }
      fi
      if [[ "$mode" != store-promote && "$mode" != store-promote-rollback && "$mode" != store-promote-different-base ]]; then
        if HOME="$fixture" bash "$fixture/store-promote.sh" nandana-stores "$id" "$fixture_helpers" "$script_hash" approved >> "$log" 2>&1; then echo 'Injected store promotion failure unexpectedly succeeded.' >&2; exit 1; fi
        if [[ "$mode" == store-promote-before || "$mode" == store-promote-schema || "$mode" == store-promote-schema-race ]]; then
          [[ $(docker inspect -f '{{.Id}} {{.State.Running}} {{.Image}}' "$app") == "$current_container true $base" ]] || { echo 'Store fixture did not remain safely running.' >&2; exit 1; }
          [[ $(sha256sum "$compose_file" | awk '{print $1}') == "$current_hash" ]] || { echo 'Store fixture Compose changed before backup.' >&2; exit 1; }
          if [[ "$mode" == store-promote-schema-race ]]; then
            failure_backup=$(find "$fixture/ospos-toolkit-backups" -mindepth 1 -maxdepth 1 -type d -name 'nandana-stores-*' ! -path "$backup" | head -1)
            [[ -n "$failure_backup" && -f "$failure_backup/SHA256SUMS" && ! -e "$failure_backup/INCOMPLETE" ]] || { echo 'Schema-race backup missing.' >&2; exit 1; }
            (cd "$failure_backup" && sha256sum -c --quiet SHA256SUMS)
          fi
        else
          [[ $(docker inspect -f '{{.State.Running}}' "$app") == false ]] || { echo 'Store fixture should remain stopped after cutover failure.' >&2; exit 1; }
          failure_backup=$(find "$fixture/ospos-toolkit-backups" -mindepth 1 -maxdepth 1 -type d -name 'nandana-stores-*' ! -path "$backup" | head -1)
          [[ -n "$failure_backup" && -f "$failure_backup/SHA256SUMS" && ! -e "$failure_backup/INCOMPLETE" ]] || { echo 'Failure backup missing.' >&2; exit 1; }
          (cd "$failure_backup" && sha256sum -c --quiet SHA256SUMS)
        fi
        if [[ "$mode" != store-promote-schema ]]; then
          [[ -n $(find "$fixture/ospos-toolkit-releases" -maxdepth 1 -type f -name "$id-cutover-debug-*.log" -print -quit) ]] || { echo 'Store failure diagnostics missing.' >&2; exit 1; }
        fi
        printf 'Store promotion failure mode %s safely refused or stopped.\n' "$mode"
        exit 0
      fi
      HOME="$fixture" bash "$fixture/store-promote.sh" nandana-stores "$id" "$fixture_helpers" "$script_hash" approved acknowledged >> "$log" 2>&1 || { echo 'Isolated store promotion failed.' >&2; exit 1; }
      [[ $(docker inspect -f '{{.Image}}' "$app") == "$image" ]] || { echo 'Store fixture did not receive tested image.' >&2; exit 1; }
      cutover_backup=$(awk -F= '$1 == "promotion_backup" {print $2}' "$fixture/ospos-toolkit-releases/$id.record")
      [[ "$cutover_backup" == "$fixture"/ospos-toolkit-backups/nandana-stores-* && -f "$cutover_backup/SHA256SUMS" && ! -e "$cutover_backup/INCOMPLETE" ]] || { echo 'Store cutover backup missing.' >&2; exit 1; }
      (cd "$cutover_backup" && sha256sum -c --quiet SHA256SUMS)
      if [[ "$mode" == store-promote-rollback ]]; then
        rows=$(docker exec "$db" sh -c 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; mariadb -uroot -N "$MARIADB_DATABASE" -e "SELECT COUNT(*) FROM ospos_toolkit_probe WHERE id=1"')
        [[ "$rows" == 1 ]] || { echo 'Store image rollback lost later fixture data.' >&2; exit 1; }
        printf '%s\n' 'Isolated store image rollback preserved later database writes.'
      fi
      printf '%s\n' 'Isolated store promotion passed with explicit approval and a verified stopped-app backup.'
      exit 0
    fi
    printf '%s\n' 'Isolated store-snapshot candidate smoke passed.'
    exit 0
  fi
  printf 'corruption' >> "$backup/logs.tar.gz"
  if HOME="$fixture" bash "$fixture/store-backup.sh" verify nandana-stores "$backup" >> "$log" 2>&1; then echo 'Corrupt store backup was accepted.' >&2; exit 1; fi
  printf '%s\n' 'Store snapshot fixture passed and corruption was rejected.'
  exit 0
fi
container=$(docker inspect -f '{{.Id}}' "$app")
compose_hash=$(sha256sum "$compose_file" | awk '{print $1}')
record="$fixture/ospos-toolkit-releases/$id.record"
printf 'image=%s\nbase_image=%s\nbase_commit=%040d\nsource_commit=%040d\ntag=%s\nsmoke_image=%s\nvalidation_base=%040d\nvalidation_commit=%040d\nvalidation_profile=quick\n' "$image" "$base" 1 2 "$tag" "$image" 1 2 > "$record"
printf 'image=%s\nbase_image=%s\ncontainer=%s\ncompose_sha256=%s\n' "$image" "$base" "$container" "$compose_hash" > "$fixture/ospos-toolkit-releases/$id.plan"

python3 - "$helpers/server.sh" "$fixture/generated.sh" "$app" "$db" "$project" "$compose_dir" "$fixture" "$port" "$mode" <<'PY'
import pathlib,sys
source,out,app,db,project,compose,root,port,mode=sys.argv[1:]
s=pathlib.Path(source).read_text(encoding='utf-8')
function=s[s.index('container_config_fingerprint() {'):s.index('case "$command" in')]
case=s[s.index('  release|rollback)'):s.index('  promotion-check)')]+s[s.index('  prepare-rollback)'):s.index('  attest)')]
text='#!/usr/bin/env bash\nset -Eeuo pipefail\numask 077\nbackup_root="$HOME/ospos-toolkit-backups"\nfail() { printf "%s\\n" "$*" >&2; exit 1; }\n'+function+'\ncommand=${1:-release}\ntarget=test\ncase "$command" in\n'+case+'\n*) exit 2;;\nesac\n'
for old,new in [('stable-test-ospos',app),('stable-test-db',db),('ospos-stable-test',project),('/var/lib/docker/volumes/portainer_data/_data/compose/5',compose),('/opt/docker/stable-test/config/.env',root+'/config.env'),('/opt/docker/stable-test/uploads',root+'/uploads'),('127.0.0.1:8090','127.0.0.1:'+port)]: text=text.replace(old,new)
old='code=$(curl --silent --show-error --max-time 5 --output "$scratch/login" --write-out \'%{http_code}\' http://127.0.0.1:'+port+'/login 2>/dev/null || true)'
new='code=$(docker exec '+app+' curl --silent --show-error --max-time 5 --output /tmp/fixture-login --write-out \'%{http_code}\' http://127.0.0.1/login 2>/dev/null || true)\n      docker exec '+app+' cat /tmp/fixture-login > "$scratch/login" 2>/dev/null || true'
if text.count(old) != 1: raise SystemExit('Fixture login substitution failed')
text=text.replace(old,new)
hooks={
    'before-backup': 'docker stop "$old_id" > /dev/null || fail \'Could not stop the test application.\'',
    'after-compose': 'sudo -n mv -fT -- "$temp_compose" "$compose_file"',
    'failed-smoke': '[[ "$ok" == yes ]] || fail \'Candidate login smoke check failed.\'',
}
if mode in hooks:
    hook=hooks[mode]
    if text.count(hook) != 1: raise SystemExit('Fixture failure hook not found uniquely')
    text=text.replace(hook,hook+'\n    false',1)
for forbidden in ('stable-test-ospos','stable-test-db','ospos-stable-test','/var/lib/docker/volumes/portainer_data','/opt/docker/stable-test','127.0.0.1:8090'):
    if forbidden in text: raise SystemExit('Unsafe fixture transformation: '+forbidden)
pathlib.Path(out).write_text(text,encoding='utf-8')
PY
script_hash=$(sha256sum "$fixture/generated.sh" | awk '{print $1}')
printf '%s\n' "$script_hash" > "$fixture/ospos-toolkit-releases/.test-cutover-enabled"
set +e
HOME="$fixture" bash "$fixture/generated.sh" release test "$id" "$fixture/ospos-toolkit-incoming/$id" "$script_hash" >> "$log" 2>&1
result=$?
set -e
if [[ "$mode" == success || "$mode" == rollback || "$mode" == rollback-schema ]]; then
  [[ "$result" == 0 ]] || { echo 'Isolated cutover failed; fixture retained for diagnosis.' >&2; exit 1; }
  [[ $(docker inspect -f '{{.Image}}' "$app") == "$image" ]] || { echo 'Fixture candidate image mismatch.' >&2; exit 1; }
  backup=$(awk -F= '$1 == "cutover_backup" {print $2}' "$record")
else
  [[ "$result" != 0 ]] || { echo 'Injected failure unexpectedly succeeded.' >&2; exit 1; }
  [[ -n $(find "$fixture/ospos-toolkit-releases" -maxdepth 1 -type f -name "$id-cutover-debug-*.log" -print -quit) ]] || { echo 'Cutover failure diagnostics missing.' >&2; exit 1; }
  backup=$(find "$fixture/ospos-toolkit-backups" -mindepth 1 -maxdepth 1 -type d -name 'test-*' | head -1)
  if [[ "$mode" == before-backup ]]; then
    [[ $(docker inspect -f '{{.Id}} {{.State.Running}} {{.Image}}' "$app") == "$container true $base" ]] || { echo 'Original fixture app was not safely restarted.' >&2; exit 1; }
    [[ $(sha256sum "$compose_file" | awk '{print $1}') == "$compose_hash" ]] || { echo 'Fixture Compose changed before backup.' >&2; exit 1; }
    [[ -z "$backup" ]] || { echo 'Unexpected backup during early failure.' >&2; exit 1; }
    printf '%s\n' 'Early cutover failure safely restarted the unchanged fixture app.'
    exit 0
  fi
  [[ $(docker inspect -f '{{.State.Running}}' "$app") == false ]] || { echo 'Fixture app should remain stopped after cutover failure.' >&2; exit 1; }
fi
[[ "$backup" == "$fixture"/ospos-toolkit-backups/test-* && -f "$backup/SHA256SUMS" && ! -e "$backup/INCOMPLETE" ]] || { echo 'Fixture cutover backup missing.' >&2; exit 1; }
(cd "$backup" && sha256sum -c --quiet SHA256SUMS)
if [[ "$mode" != success && "$mode" != rollback && "$mode" != rollback-schema ]]; then
  printf 'Cutover failure mode %s left the fixture app stopped with a verified backup.\n' "$mode"
  exit 0
fi
if [[ "$mode" == rollback || "$mode" == rollback-schema ]]; then
  docker exec "$db" sh -c 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; mariadb -uroot "$MARIADB_DATABASE" -e "INSERT INTO ospos_toolkit_probe VALUES (1)"' >> "$log" 2>&1
  if [[ "$mode" == rollback-schema ]]; then
    docker exec "$db" sh -c 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; mariadb -uroot "$MARIADB_DATABASE" -e "ALTER TABLE ospos_toolkit_probe ADD COLUMN changed INT"' >> "$log" 2>&1
    if HOME="$fixture" bash "$fixture/generated.sh" prepare-rollback test "$id" >> "$log" 2>&1; then echo 'Changed schema was accepted for rollback.' >&2; exit 1; fi
    printf '%s\n' 'Rollback preparation rejected a changed schema.'
    exit 0
  fi
  output=$(HOME="$fixture" bash "$fixture/generated.sh" prepare-rollback test "$id" 2>> "$log")
  rollback_id=$(printf '%s\n' "$output" | awk '/^Rollback candidate:/ {print $3}')
  [[ "$rollback_id" =~ ^[a-f0-9]{32}$ ]] || { echo 'Rollback candidate was not prepared.' >&2; exit 1; }
  rollback_record="$fixture/ospos-toolkit-releases/$rollback_id.record"
  rollback_helpers="$fixture/ospos-toolkit-incoming/$rollback_id"
  mkdir "$rollback_helpers"
  cp "$helpers/compose-image.py" "$helpers/compose-check.py" "$rollback_helpers/"
  current_container=$(docker inspect -f '{{.Id}}' "$app")
  current_hash=$(sha256sum "$compose_file" | awk '{print $1}')
  printf 'image=%s\nbase_image=%s\ncontainer=%s\ncompose_sha256=%s\n' "$base" "$image" "$current_container" "$current_hash" > "$fixture/ospos-toolkit-releases/$rollback_id.plan"
  printf 'smoke_image=%s\nvalidation_base=%040d\nvalidation_commit=%040d\nvalidation_profile=quick\n' "$base" 2 1 >> "$rollback_record"
  HOME="$fixture" bash "$fixture/generated.sh" rollback test "$rollback_id" "$rollback_helpers" "$script_hash" acknowledged >> "$log" 2>&1 || { echo 'Isolated rollback failed.' >&2; exit 1; }
  [[ $(docker inspect -f '{{.Image}}' "$app") == "$base" ]] || { echo 'Rollback did not restore the previous fixture image.' >&2; exit 1; }
  rows=$(docker exec "$db" sh -c 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; mariadb -uroot -N "$MARIADB_DATABASE" -e "SELECT COUNT(*) FROM ospos_toolkit_probe WHERE id=1"')
  [[ "$rows" == 1 ]] || { echo 'Rollback lost fixture data written after release.' >&2; exit 1; }
  printf '%s\n' 'Isolated rollback restored the previous image and preserved later database writes.'
  exit 0
fi
printf '%s\n' 'Isolated cutover passed, including stopped-app backup, image change, migration comparison and login check.'





















