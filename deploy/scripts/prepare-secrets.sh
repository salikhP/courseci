#!/usr/bin/env bash
# Generate once on a trusted machine. Does not contact Kubernetes or any server.
set -euo pipefail
cd "$(dirname "$0")/../.."
umask 077
out=${1:-deploy/.secrets}
if [ -e "$out" ]; then
  echo "Refusing to overwrite $out. Keep the existing APP_KEY and database passwords." >&2
  exit 1
fi
mkdir -m 700 -p "$out"
app_key="base64:$(openssl rand -base64 32)"
app_password=$(openssl rand -hex 32)
admin_password=$(openssl rand -hex 32)
printf 'APP_KEY=%s\nDB_PASSWORD=%s\n' "$app_key" "$app_password" > "$out/app.env"
printf 'password=%s\n' "$admin_password" > "$out/postgres-admin.env"
openssl req -new -x509 -newkey rsa:3072 -nodes -days 3650 \
  -config deploy/grading-host/postgres-ca.cnf -keyout "$out/ca.key" -out "$out/ca.crt"
openssl req -new -newkey rsa:3072 -nodes -subj /CN=courseci-postgres \
  -keyout "$out/server.key" -out "$out/server.csr"
openssl x509 -req -in "$out/server.csr" -CA "$out/ca.crt" -CAkey "$out/ca.key" \
  -CAcreateserial -days 365 -extfile deploy/grading-host/postgres-server.ext -out "$out/server.crt"
python3 - "$out" <<'PY'
import sys
from pathlib import Path
out = Path(sys.argv[1])
values = dict(line.split('=', 1) for line in (out / 'app.env').read_text().splitlines())
content = Path('deploy/grading-host/production.example.env').read_text()
content = content.replace('REPLACE_WITH_THE_SAME_PERSISTENT_KEY_AS_THE_API', values['APP_KEY'])
content = content.replace('REPLACE_WITH_THE_APPLICATION_DATABASE_PASSWORD', values['DB_PASSWORD'])
(out / '.env.production').write_text(content)
PY
printf 'Secrets generated in %s. Back them up securely; never commit this directory.\n' "$out"
