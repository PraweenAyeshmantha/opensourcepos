#!/usr/bin/env bash
set -Eeuo pipefail
script=$(cd "$(dirname "$0")/.." && pwd)/server.sh
fixture=$(mktemp -d)
trap 'rm -rf "$fixture"' EXIT
export HOME="$fixture"
if ! command -v flock >/dev/null; then
  mkdir -p "$fixture/bin"
  printf '#!/usr/bin/env bash\nexit 0\n' > "$fixture/bin/flock"
  chmod +x "$fixture/bin/flock"
  export PATH="$fixture/bin:$PATH"
fi
backup="$HOME/ospos-toolkit-backups/test-fixture"
mkdir -p "$backup" "$fixture/uploads"
printf 'CREATE TABLE `example` (`id` int);\n' | gzip > "$backup/database.sql.gz"
tar -C "$fixture/uploads" -czf "$backup/uploads.tar.gz" .
printf 'image\n' > "$backup/image.txt"
printf 'compose\n' > "$backup/compose.yml"
printf 'config\n' > "$backup/app.env"
(cd "$backup" && sha256sum image.txt compose.yml app.env uploads.tar.gz database.sql.gz > SHA256SUMS)
bash "$script" verify test "$backup" >/dev/null
cp "$backup/SHA256SUMS" "$fixture/original-checksums"
grep -v '  app.env$' "$fixture/original-checksums" > "$backup/SHA256SUMS"
printf 'changed\n' > "$backup/app.env"
if bash "$script" verify test "$backup" >/dev/null 2>&1; then
  printf '%s\n' 'Backup with a missing configuration checksum was accepted.' >&2
  exit 1
fi
printf 'config\n' > "$backup/app.env"
cp "$fixture/original-checksums" "$backup/SHA256SUMS"
cat "$fixture/original-checksums" >> "$backup/SHA256SUMS"
if bash "$script" verify test "$backup" >/dev/null 2>&1; then
  printf '%s\n' 'Backup with duplicate required checksums was accepted.' >&2
  exit 1
fi
cp "$fixture/original-checksums" "$backup/SHA256SUMS"
printf 'corruption' >> "$backup/database.sql.gz"
if bash "$script" verify test "$backup" >/dev/null 2>&1; then
  printf '%s\n' 'Corrupt backup was accepted.' >&2
  exit 1
fi
if bash "$script" backup nandana-stores >/dev/null 2>&1; then
  printf '%s\n' 'Production target was accepted.' >&2
  exit 1
fi
if bash "$script" rehearse test "$fixture" >/dev/null 2>&1; then
  printf '%s\n' 'Backup outside the allowed root was accepted.' >&2
  exit 1
fi
if bash "$(dirname "$script")/smoke.sh" invalid "$backup" >/dev/null 2>&1; then
  printf '%s\n' 'Invalid release ID was accepted.' >&2
  exit 1
fi
printf '%s\n' 'Server toolkit fixture checks passed.'


