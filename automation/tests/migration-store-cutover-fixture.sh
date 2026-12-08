#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
real_home=$HOME
snapshot=${1:-}; helpers=${2:-}; mode=${3:-}
[[ "$snapshot" == "$real_home"/ospos-toolkit-backups/test-* && -d "$snapshot" && ! -L "$snapshot" && ! -e "$snapshot/INCOMPLETE" ]] || { echo 'Invalid test snapshot.' >&2; exit 1; }
[[ "$helpers" == "$real_home"/ospos-toolkit-incoming/* && -d "$helpers" && ! -L "$helpers" ]] || { echo 'Invalid fixture helpers.' >&2; exit 1; }
[[ "$mode" =~ ^(success|before-migration|after-isolation|after-migration|after-start)$ ]] || { echo 'Invalid fixture mode.' >&2; exit 1; }
id=$(openssl rand -hex 16)
fixture=$(mktemp -d "$real_home/ospos-migration-cutover-fixture-XXXXXX")
app="ospos-migration-fixture-app-$id"; test_app="ospos-migration-fixture-tested-$id"; db="ospos-migration-fixture-db-$id"; project="ospos-migration-fixture-$id"
network="${project}_internal"; stage="$fixture/ospos-toolkit-incoming/$id"
compose_dir="$fixture/compose"; compose="$compose_dir/docker-compose.yml"; log="$fixture/fixture.log"
cleanup() {
 result=$?
 docker rm -fv "$test_app" >> "$log" 2>&1 || true
 if [[ -f "$compose" ]]; then docker compose -p "$project" -f "$compose" down --volumes --remove-orphans >> "$log" 2>&1 || result=1; fi
 docker rm -fv "ospos-migration-cutover-$id" >> "$log" 2>&1 || true
 docker network rm "ospos-migration-cutover-net-$id" >> "$log" 2>&1 || true
 docker image rm "ospos-toolkit:candidate-$id" >> "$log" 2>&1 || true
 if (( result == 0 )); then rm -rf "$fixture"; else printf 'Fixture retained for diagnosis: %s\n' "$fixture" >&2; fi
 exit "$result"
}
trap cleanup EXIT
(cd "$snapshot" && sha256sum -c --quiet SHA256SUMS)
read -r _ base < "$snapshot/image.txt"
[[ "$base" =~ ^sha256:[a-f0-9]{64}$ ]] || exit 1
db_image=$(docker inspect -f '{{.Image}}' stable-test-db)
db_name=$(docker inspect stable-test-db | python3 -c 'import json,re,sys; e=json.load(sys.stdin)[0]["Config"]["Env"]; v=[x.split("=",1)[1] for x in e if x.startswith("MARIADB_DATABASE=")]; assert len(v)==1 and re.fullmatch(r"[A-Za-z0-9_]+",v[0]); print(v[0])')
password=$(openssl rand -hex 24)
mkdir -p "$stage" "$compose_dir" "$fixture/uploads" "$fixture/logs" "$fixture/ospos-toolkit-backups" "$fixture/ospos-toolkit-releases"
sudo -n chown 33:33 "$fixture/logs"
cp "$snapshot/app.env" "$fixture/config.env"; chmod 644 "$fixture/config.env"
tar -xzf "$snapshot/uploads.tar.gz" -C "$fixture/uploads" --no-same-owner --no-same-permissions
printf 'MARIADB_ROOT_PASSWORD=%s\nMARIADB_DATABASE=%s\nMARIADB_USER=ospos_stage\nMARIADB_PASSWORD=%s\n' "$password" "$db_name" "$password" > "$fixture/db.env"
printf 'MYSQL_HOST_NAME=%s\nMYSQL_DB_NAME=%s\nMYSQL_USERNAME=ospos_stage\nMYSQL_PASSWORD=%s\n' "$db" "$db_name" "$password" > "$fixture/app.env"
unset password
python3 - "$compose" "$app" "$db" "$base" "$db_image" "$fixture" <<'PY'
import sys,yaml
path,app,db,base,db_image,root=sys.argv[1:]
config={'services': {db: {'image':db_image,'container_name':db,'env_file':[root+'/db.env'],'networks':['internal']}, app: {'image':base,'container_name':app,'env_file':[root+'/app.env'],'volumes':[root+'/config.env:/app/.env:ro',root+'/uploads:/app/public/uploads',root+'/logs:/app/writable/logs'],'networks':['internal']}}, 'networks': {'internal': {'internal':True}}}
with open(path,'w',encoding='utf-8') as out: yaml.safe_dump(config,out,sort_keys=False)
PY
docker compose -p "$project" -f "$compose" up -d "$db" >> "$log" 2>&1
ready=no
for _ in {1..60}; do if docker exec "$db" sh -c 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; mariadb --protocol=tcp -h 127.0.0.1 -uroot -N -e "SELECT 1"' >/dev/null 2>&1; then ready=yes; break; fi; sleep 1; done
[[ "$ready" == yes ]] || { echo 'Fixture database did not start.' >&2; exit 1; }
gzip -cd "$snapshot/database.sql.gz" | docker exec -i "$db" sh -c 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; mariadb -uroot' >> "$log" 2>&1
docker compose -p "$project" -f "$compose" up -d --no-deps "$app" >> "$log" 2>&1
ready=no
for _ in {1..30}; do if docker exec "$app" sh -c 'curl -fsS --max-time 5 http://127.0.0.1/login -o /tmp/fixture-login && grep -Eiq "<html" /tmp/fixture-login && grep -Eiq "login|sign.in" /tmp/fixture-login' >/dev/null 2>&1; then ready=yes; break; fi; sleep 1; done
[[ "$ready" == yes ]] || { echo 'Fixture app did not start.' >&2; exit 1; }
for name in release_manifest.py migration_status.py uploads_fingerprint.py schema-objects.sh compose-image.py compose-check.py; do tr -d '\r' < "$helpers/$name" > "$stage/$name"; done
python3 - "$helpers" "$stage" "$app" "$test_app" "$db" "$project" "$compose_dir" "$fixture" "$network" "$mode" <<'PY'
import pathlib,sys
src,dst,app,test,db,project,compose,root,network,mode=sys.argv[1:]
source=pathlib.Path(src); dest=pathlib.Path(dst)
replacements=[('nandana-stores-ospos_nandana_internal',network),('/var/lib/docker/volumes/portainer_data/_data/compose/3',compose),('/opt/docker/ospos/nandana-stores/.env',root+'/config.env'),('/var/lib/docker/volumes/nandana-stores-ospos_nandana_uploads/_data',root+'/uploads'),('/var/lib/docker/volumes/nandana-stores-ospos_nandana_logs/_data',root+'/logs'),('nandana-stores-ospos',project),('nandana-ospos',app),('nandana-db',db)]
test_replacements=[('ospos-stable-test_stable_test_internal',network),('/var/lib/docker/volumes/portainer_data/_data/compose/5',compose),('/opt/docker/stable-test/config/.env',root+'/config.env'),('/opt/docker/stable-test/uploads',root+'/uploads'),('stable-test-ospos',test),('stable-test-db',db),('ospos-stable-test',project)]
for name in ['server.sh','backup-store.sh','candidate_build.py','rehearse-migration.sh','migration-plan.sh','migration-cutover.sh']:
    text=(source/name).read_text(encoding='utf-8')
    for old,new in replacements: text=text.replace(old,new)
    for old,new in test_replacements: text=text.replace(old,app if name == 'candidate_build.py' and old == 'stable-test-ospos' else new)
    if name == 'candidate_build.py':
        text=text.replace("('/app/.env', '/app/public/uploads')", "('/app/.env', '/app/public/uploads', '/app/writable/logs')")
    if name == 'rehearse-migration.sh':
        (dest/'rehearse-test.sh').write_text(text.replace(test,app),encoding='utf-8')
    if name == 'migration-cutover.sh':
        old='code=$(curl --silent --show-error --max-time 5 --output "$scratch/login" --write-out \'%{http_code}\' "http://127.0.0.1:$port/login" 2>/dev/null || true)'
        new='code=$(docker exec '+app+' curl --silent --show-error --max-time 5 --output /tmp/fixture-login --write-out \'%{http_code}\' http://127.0.0.1/login 2>/dev/null || true)\n docker exec '+app+' cat /tmp/fixture-login > "$scratch/login" 2>/dev/null || true'
        if text.count(old)!=1: raise SystemExit('Could not safely replace fixture login check')
        text=text.replace(old,new)
        hooks={'before-migration':'phase=stopped\ndocker stop "$old_id" >/dev/null || fail \'Could not stop the target application.\'',
               'after-isolation':'docker network disconnect "$network" "$db_id"; original_detached=yes',
               'after-migration':'docker exec "$migration_container" php spark migrate --all --no-ansi -n > "$scratch/migration.out" 2>> "$scratch/migration.log" || fail \'Migration command failed.\'',
               'after-start':'readonly_set=no\nok=no'}
        if mode in hooks:
            hook=hooks[mode]
            if text.count(hook)!=1: raise SystemExit('Fixture failure hook not found exactly once')
            text=text.replace(hook,hook+'\nfalse',1)
    for forbidden in ('stable-test-ospos','stable-test-db','ospos-stable-test','/opt/docker/stable-test','/var/lib/docker/volumes/portainer_data/_data/compose/5','nandana-ospos','nandana-db','nandana-stores-ospos','/opt/docker/ospos/nandana-stores','/var/lib/docker/volumes/portainer_data/_data/compose/3'):
        if forbidden in text: raise SystemExit('Unsafe fixture transform: '+forbidden)
    (dest/name).write_text(text,encoding='utf-8')
PY
PYTHONDONTWRITEBYTECODE=1 python3 - "$stage" <<'PY'
import hashlib,io,json,pathlib,sys,tarfile
p=pathlib.Path(sys.argv[1]); name='app/Database/Migrations/20991231000000_ToolkitFixture.php'
data=b'<?php\nnamespace App\\Database\\Migrations;\nuse CodeIgniter\\Database\\Migration;\nclass ToolkitFixture extends Migration { public function up(): void { $this->forge->addField(["id" => ["type" => "INT"]]); $this->forge->createTable("toolkit_fixture"); } public function down(): void { $this->forge->dropTable("toolkit_fixture"); } }\n'
with tarfile.open(p/'fixture.tar','w') as tar:
 info=tarfile.TarInfo(name); info.size=len(data); tar.addfile(info,io.BytesIO(data))
digest=hashlib.sha1(b'blob '+str(len(data)).encode()+b'\0'+data).hexdigest()
(p/'fixture.json').write_text(json.dumps({'base_commit':'a'*40,'source_commit':'b'*40,'changes':[{'path':name,'old':None,'new':digest,'kind':'migration'}]}))
PY
HOME="$fixture" PYTHONDONTWRITEBYTECODE=1 python3 "$stage/candidate_build.py" --manifest "$stage/fixture.json" --archive "$stage/fixture.tar" --releases "$fixture/ospos-toolkit-releases" --token "$id" >> "$log" 2>&1
image=$(awk -F= '$1=="image" {print $2}' "$fixture/ospos-toolkit-releases/$id.record")
printf 'validation_profile=full\nvalidation_base=%040d\nvalidation_commit=%040d\n' 0 0 >> "$fixture/ospos-toolkit-releases/$id.record"
sed -i "s/^validation_base=.*/validation_base=$(printf 'a%.0s' {1..40})/;s/^validation_commit=.*/validation_commit=$(printf 'b%.0s' {1..40})/" "$fixture/ospos-toolkit-releases/$id.record"
HOME="$fixture" bash "$stage/backup-store.sh" backup nandana-stores >> "$log" 2>&1
backup=$(find "$fixture/ospos-toolkit-backups" -maxdepth 1 -type d -name 'nandana-stores-*' -print -quit)
[[ -n "$backup" ]] || { echo 'Fixture snapshot missing.' >&2; exit 1; }
test_backup="$fixture/ospos-toolkit-backups/test-fixture"
cp -al "$backup" "$test_backup"
HOME="$fixture" bash "$stage/rehearse-test.sh" test "$id" "$test_backup" "$stage" >> "$log" 2>&1 || { echo 'Fixture test rehearsal failed.' >&2; exit 1; }
docker run -d --name "$test_app" --network "$network" --env-file "$fixture/app.env" --entrypoint sleep "$image" infinity >> "$log" 2>&1
printf 'deployed_image=%s\n' "$image" >> "$fixture/ospos-toolkit-releases/$id.record"
HOME="$fixture" bash "$stage/rehearse-migration.sh" nandana-stores "$id" "$backup" "$stage" >> "$log" 2>&1 || { echo 'Fixture store rehearsal failed.' >&2; exit 1; }
HOME="$fixture" bash "$stage/migration-plan.sh" nandana-stores "$id" "$stage" >> "$log" 2>&1 || { echo 'Fixture store plan failed.' >&2; exit 1; }
hash=$(sha256sum "$stage/migration-cutover.sh" | awk '{print $1}')
printf '%s\n' "$hash" > "$fixture/ospos-toolkit-releases/.migration-cutover-enabled"
if HOME="$fixture" bash "$stage/migration-cutover.sh" nandana-stores "$id" "$stage" "$hash" not-approved not-acknowledged acknowledged >> "$log" 2>&1; then echo 'Production cutover without approval was accepted.' >&2; exit 1; fi
if HOME="$fixture" bash "$stage/migration-cutover.sh" nandana-stores "$id" "$stage" "$hash" approved not-acknowledged not-acknowledged >> "$log" 2>&1; then echo 'Cutover without migration acknowledgement was accepted.' >&2; exit 1; fi
[[ $(docker inspect -f '{{.Image}} {{.State.Running}}' "$app") == "$base true" ]] || { echo 'Unacknowledged cutover changed the fixture.' >&2; exit 1; }
if [[ "$mode" == success ]]; then
 HOME="$fixture" bash "$stage/migration-cutover.sh" nandana-stores "$id" "$stage" "$hash" approved not-acknowledged acknowledged >> "$log" 2>&1 || { echo 'Fixture store cutover failed.' >&2; exit 1; }
 [[ $(docker inspect -f '{{.Image}} {{.State.Running}}' "$app") == "$image true" ]] || { echo 'Fixture image was not deployed.' >&2; exit 1; }
 [[ $(docker exec "$db" sh -c 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; mariadb -uroot -N -e "SELECT @@global.read_only"') == 0 ]] || { echo 'Fixture database remained read-only.' >&2; exit 1; }
 echo 'Isolated migration cutover succeeded.'
else
 if HOME="$fixture" bash "$stage/migration-cutover.sh" nandana-stores "$id" "$stage" "$hash" approved not-acknowledged acknowledged >> "$log" 2>&1; then echo 'Injected cutover failure was accepted.' >&2; exit 1; fi
 if [[ "$mode" == before-migration || "$mode" == after-isolation ]]; then
  [[ $(docker inspect -f '{{.Image}} {{.State.Running}}' "$app") == "$base true" ]] || { echo 'Old fixture app was not safely restarted.' >&2; exit 1; }
  [[ $(docker exec "$db" sh -c 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; mariadb -uroot -N -e "SELECT @@global.read_only"') == 0 ]] || { echo 'Fixture database remained read-only.' >&2; exit 1; }
  [[ $(docker inspect -f '{{range $name, $_ := .NetworkSettings.Networks}}{{println $name}}{{end}}' "$db") == "$network" ]] || { echo 'Original database network was not restored.' >&2; exit 1; }
 else
  [[ $(docker inspect -f '{{.State.Running}}' "$app") == false ]] || { echo 'Fixture app should remain stopped.' >&2; exit 1; }
  [[ $(docker exec "$db" sh -c 'export MYSQL_PWD="$MARIADB_ROOT_PASSWORD"; mariadb -uroot -N -e "SELECT @@global.read_only"') == 1 ]] || { echo 'Fixture database is not protected.' >&2; exit 1; }
  failure_backup=$(find "$fixture/ospos-toolkit-backups" -maxdepth 1 -type d -name 'nandana-stores-*' ! -path "$backup" -print -quit)
  [[ -n "$failure_backup" && -f "$failure_backup/SHA256SUMS" && ! -e "$failure_backup/INCOMPLETE" ]] || { echo 'Verified failure backup is missing.' >&2; exit 1; }
  (cd "$failure_backup" && sha256sum -c --quiet SHA256SUMS)
  if [[ "$mode" == after-migration ]]; then
   [[ $(docker inspect -f '{{range $name, $_ := .NetworkSettings.Networks}}{{println $name}}{{end}}' "$db") == "ospos-migration-cutover-net-$id" ]] || { echo 'Failed migration database is not isolated.' >&2; exit 1; }
  fi
 fi
 echo "Isolated migration cutover failure $mode handled safely."
fi

