#!/usr/bin/env bash
# Disposable local test only. No homelab/VPS access. Deletes its own Compose volumes.
set -euo pipefail
cd "$(dirname "$0")/../.."
SMOKE_SECRETS=$(mktemp -d /tmp/courseci-production-check.XXXXXX)
# The generator refuses an existing directory; create a child directory instead.
SMOKE_SECRETS="$SMOKE_SECRETS/secrets"
export SMOKE_SECRETS
bash deploy/scripts/prepare-secrets.sh "$SMOKE_SECRETS" >/dev/null 2>&1
DB_PASSWORD=$(sed -n 's/^DB_PASSWORD=//p' "$SMOKE_SECRETS/app.env")
export DB_PASSWORD
compose=(docker compose -f deploy/tests/compose.yaml)
cleanup() { "${compose[@]}" logs --tail=10; "${compose[@]}" down --volumes --remove-orphans; }
trap cleanup EXIT
# Create only the test network first, then render the production access rules for
# its actual subnet. This never broadens the production CIDR configuration.
"${compose[@]}" run --rm --no-deps -T --entrypoint true api
network_config=$(docker network inspect courseci-production-check_default --format '{{json .IPAM.Config}}')
python3 - "$SMOKE_SECRETS" "$network_config" <<'PY_HBA'
import ipaddress
import json
import sys
from pathlib import Path
settings = next(value for value in json.loads(sys.argv[2]) if ipaddress.ip_network(value["Subnet"]).version == 4)
content = Path('deploy/templates/kubernetes/production/database/pg_hba.conf').read_text()
content = content.replace('__POD_CIDR__', settings['Subnet']).replace('__GRADING_HOST_IP__', settings['Gateway'])
(Path(sys.argv[1]) / 'pg_hba.conf').write_text(content)
PY_HBA
"${compose[@]}" up -d --wait api
"${compose[@]}" exec -T api php artisan migrate --force --no-interaction
address=$("${compose[@]}" port api 8080)
curl --fail --silent --show-error "http://${address}/health/ready" | grep -q 'ready'
# Successful TLS hostname verification and migration prove the app role works.
"${compose[@]}" exec -T api php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$result = Illuminate\Support\Facades\DB::selectOne("SELECT current_user AS role, ssl FROM pg_stat_ssl WHERE pid = pg_backend_pid()");
if ($result->role !== "courseci" || ! $result->ssl) { exit(1); }
echo "PASS: non-superuser database connection with verified TLS\n";
'
"${compose[@]}" stop postgres
code=$(curl --silent --show-error -o /dev/null -w '%{http_code}' "http://${address}/health/ready")
test "$code" = 503
curl --fail --silent --show-error "http://${address}/up" >/dev/null
echo 'PASS: database outage fails readiness and preserves liveness'
# Remove only the disposable secrets from this test; never production credentials.
