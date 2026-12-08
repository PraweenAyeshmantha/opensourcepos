#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
snapshot=${1:-}
helpers=${2:-}
mode=${3:-}
[[ "$snapshot" == "$HOME"/ospos-toolkit-backups/test-* && -d "$snapshot" && ! -L "$snapshot" ]] || { echo 'Invalid test snapshot.' >&2; exit 1; }
[[ "$helpers" == "$HOME"/ospos-toolkit-incoming/* && -d "$helpers" && ! -L "$helpers" ]] || { echo 'Invalid fixture helper path.' >&2; exit 1; }
[[ "$mode" == success || "$mode" == mutate || "$mode" == schema ]] || { echo 'Invalid fixture mode.' >&2; exit 1; }
id=$(openssl rand -hex 16)
stage="$HOME/ospos-toolkit-incoming/$id"
mkdir "$stage"
cleanup() {
  docker image rm "ospos-toolkit:candidate-$id" >/dev/null 2>&1 || true
  rm -f "$HOME/ospos-toolkit-releases/$id.record" "$HOME/ospos-toolkit-releases/$id.manifest.json" "$HOME/ospos-toolkit-releases/$id-test-migration.evidence" "$stage/fixture.tar" "$stage/fixture.json" "$stage/output" "$stage/release_manifest.py" "$stage/migration_status.py" "$stage/candidate_build.py" "$stage/rehearse-migration.sh" "$stage/uploads_fingerprint.py" "$stage/schema-objects.sh"
  rmdir "$stage" || true
}
trap cleanup EXIT
for file in release_manifest.py migration_status.py candidate_build.py rehearse-migration.sh uploads_fingerprint.py schema-objects.sh; do tr -d '\r' < "$helpers/$file" > "$stage/$file"; done
PYTHONDONTWRITEBYTECODE=1 python3 - "$stage" "$mode" <<'PY'
import hashlib,io,json,pathlib,sys,tarfile
p=pathlib.Path(sys.argv[1]); mode=sys.argv[2]
name='app/Database/Migrations/20991231000000_ToolkitFixture.php'
mutation = {'mutate': '$this->db->query("UPDATE ospos_app_config SET value = CONCAT(value, \'x\') LIMIT 1");',
            'schema': '$this->db->query("CREATE INDEX toolkit_fixture_idx ON ospos_app_config (value(1))");'}.get(mode, '')
source=('<?php\nnamespace App\\Database\\Migrations;\nuse CodeIgniter\\Database\\Migration;\n'
        'class ToolkitFixture extends Migration { public function up(): void { '+mutation+
        '$this->forge->addField(["id" => ["type" => "INT"]]); $this->forge->createTable("toolkit_fixture"); } '
        'public function down(): void { $this->forge->dropTable("toolkit_fixture"); } }\n').encode()
with tarfile.open(p/'fixture.tar','w') as tar:
    info=tarfile.TarInfo(name); info.size=len(source); tar.addfile(info,io.BytesIO(source))
digest=hashlib.sha1(b'blob '+str(len(source)).encode()+b'\0'+source).hexdigest()
manifest={'base_commit':'a'*40,'source_commit':'b'*40,'changes':[{'path':name,'old':None,'new':digest,'kind':'migration'}]}
(p/'fixture.json').write_text(json.dumps(manifest))
PY
PYTHONDONTWRITEBYTECODE=1 flock -n "$HOME/ospos-toolkit-backups/.lock" python3 "$stage/candidate_build.py" --manifest "$stage/fixture.json" --archive "$stage/fixture.tar" --releases "$HOME/ospos-toolkit-releases" --token "$id" >/dev/null
printf 'validation_profile=full\n' >> "$HOME/ospos-toolkit-releases/$id.record"
if [[ "$mode" == success ]]; then
  bash "$stage/rehearse-migration.sh" test "$id" "$snapshot" "$stage" >/dev/null
  grep -qx 'target=test' "$HOME/ospos-toolkit-releases/$id-test-migration.evidence"
  echo 'Isolated migration rehearsal fixture passed.'
else
  if bash "$stage/rehearse-migration.sh" test "$id" "$snapshot" "$stage" > "$stage/output" 2>&1; then
    echo 'Migration that changed existing data was accepted.' >&2; exit 1
  fi
  expected='Existing table data changed'
  if [[ "$mode" == schema ]]; then expected='Existing table schema changed'; fi
  grep -q "$expected" "$stage/output" || { echo 'Migration failed for a reason other than the intended guard.' >&2; cat "$stage/output" >&2; exit 1; }
  if [[ -e "$HOME/ospos-toolkit-releases/$id-test-migration.evidence" ]]; then echo 'Failed rehearsal recorded evidence.' >&2; exit 1; fi
  rm -f "$stage/output"
  printf 'Migration that altered existing %s was rejected.\n' "$mode"
fi

