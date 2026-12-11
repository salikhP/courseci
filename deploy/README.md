# CourseCI deployment on the existing homelab

Use the existing Kubernetes cluster, HTTP tunnel and VPS NGINX. Run the grading
worker and scheduler with the **Docker daemon already on the physical homelab
host**. This replaces the earlier extra-VM proposal. No VM resize, node drain or
changes to the existing Redis deployment are part of this deployment.

## Selected architecture

```text
Browser / future mobile app
        | HTTPS courseci.pernebek.com
        v
VPS NGINX :443 → 127.0.0.1:18080 → existing reverse SSH tunnel
        v
Existing Kubernetes Gateway / NodePort 30081
        ├── /                 → Vue static frontend (NGINX)
        └── /api, /sanctum     → Laravel API (Apache/PHP)
                                      |
                             PostgreSQL + 10-GiB Local PVC
                             k8s-worker2 / 10.210.79.98
                                      ^
                                      | verified TLS / private NodePort 30432
                              homelab host Docker
                              worker + scheduler
                                      |
                              temporary student containers
```

The public mobile base URL is `https://courseci.pernebek.com/api/v1`. Native
clients obtain bearer tokens from `POST /auth/tokens`; browser sessions use the
same-origin `/api` and `/sanctum` routes with Secure, host-only cookies.

One worker executes one grading attempt at a time. The student check container
keeps its 1-CPU/512-MiB limit, non-root user, read-only root filesystem, dropped
capabilities, no execution network and cleanup. PHP worker/scheduler limits are
256 MiB and 128 MiB respectively. Limits are caps, not permanently allocated RAM;
measure host memory during a representative build before adding concurrency.

**Isolation decision:** the trusted worker can control the physical host's Docker
daemon; the API and student containers receive no Docker socket. This choice
avoids an extra VM but shares the host kernel/daemon with existing Docker
workloads. A dedicated grading machine remains an option if stronger isolation
becomes necessary.

Existing Flannel v0.28.2 has no visible policy controller. Do not claim the supplied
NetworkPolicies are enforced. This rollout instead relies on private routing,
mandatory PostgreSQL TLS, a restricted PostgreSQL client allowlist and strong
application credentials. Adding a policy controller is a separate infrastructure
improvement, not a prerequisite for the application to start. PostgreSQL accepts
the app role only from the pod CIDR, localhost for health checks and the confirmed
homelab host IP. Other TCP clients and unencrypted connections are rejected.

The database is single-instance and node-local, not HA. Its files survive pod
restarts on worker 2; backups must also leave the physical homelab.

## Files

- `.github/workflows/images.yaml`: tests, then publishes four AMD64 images to GHCR.
- `docker/production/`: production API/worker images; dev Composer packages removed.
- `frontend/Dockerfile`, target `production`: compiled Vue served by NGINX.
- `deploy/templates/`: templates; do not point Flux directly at them.
- `deploy/scripts/render-release.py`: validates values and renders release files.
- `deploy/kubernetes/production/`: generated config/database/migrations/runtime.
- `deploy/homelab/`: generated Flux/storage files and prepared VPS configs to copy
  into the homelab repository. Host configuration is installed manually, not by Flux.
- `deploy/grading-host/`: host Compose project and optional boot-time systemd unit.
- `deploy/scripts/prepare-secrets.sh`: generates persistent keys/credentials once.
- `deploy/scripts/backup-postgres.sh`: database dump helper.

No live infrastructure or homelab repository was modified during preparation.
The former Redis maintenance helpers were removed from this deployment package.

## Step 1 — Publish the images

On the **homelab host**, collect these read-only checks while CI runs:

```bash
ip route get 10.210.79.98
sudo docker version
sudo docker compose version
```

Use the `src` address from the first command for `GRADING_HOST_IP`. Do not use the
public VPS IP or a Docker bridge container address. The worker image includes
Docker CLI 29.8.2; confirm it can negotiate with the installed server before any
engine upgrade. An engine upgrade is not part of this procedure.

On the **Mac**, in the application repository:

```bash
cd /Users/salikh/Documents/Projects/courseci
git status --short
git add .dockerignore .gitignore README.md .github ci deploy docker/production \
  frontend/Dockerfile frontend/nginx.conf backend/.env.example \
  backend/bootstrap/app.php backend/config/database.php backend/config/trustedproxy.php \
  backend/routes/web.php backend/tests/Feature/DeploymentHealthTest.php
git diff --cached --stat
git commit -m "feat: add production homelab deployment with host-based grading"
git push origin main
```

Exclude the unrelated `android/gradlew.bat` line-ending change. Wait for **Test and
publish CourseCI images** in GitHub Actions. It runs backend/frontend checks and
real isolated Go tests, then publishes:

```text
ghcr.io/salikhp/courseci-api@sha256:...
ghcr.io/salikhp/courseci-frontend@sha256:...
ghcr.io/salikhp/courseci-worker@sha256:...
ghcr.io/salikhp/courseci-runner@sha256:...
```

The publish matrix job summaries contain the full digest references. Make all
four GHCR packages **public**. This matches the classifier deployment; private
images would need additional pull credentials. No production secrets go into CI.

**Checkpoint:** all CI jobs pass, four public digest references are recorded,
and host Docker/source-IP checks have been reviewed. Stop here for confirmation
before proceeding to the remaining steps.

## Step 2 — Render a pinned release

On the **Mac**:

```bash
test -f deploy/.env.release || cp deploy/release.example.env deploy/.env.release
docker buildx imagetools inspect postgres:17-bookworm --format '{{.Manifest.Digest}}'
```

If an older release file exists, replace `GRADING_VM_IP` with `GRADING_HOST_IP`
and add `POD_CIDR`, preserving any digests already recorded.
Edit `deploy/.env.release` with the four published digests, the PostgreSQL
17/bookworm digest and the confirmed `GRADING_HOST_IP`. Set `RELEASE_ID` to the
first 12 characters of the code commit used to build the images. Confirmed values:

```dotenv
DB_NODE=k8s-worker2
DB_NODE_IP=10.210.79.98
POD_CIDR=10.244.0.0/16
TRUSTED_PROXIES=10.244.0.0/16,10.210.79.0/24
POSTGRES_STORAGE=10Gi
```

Then render, review and commit:

```bash
python3 deploy/scripts/render-release.py
for stage in config database migrations runtime; do
  kubectl kustomize "deploy/kubernetes/production/$stage" > "/tmp/courseci-$stage.yaml"
done
kubectl kustomize deploy/homelab/storage > /tmp/courseci-storage.yaml
git add deploy/kubernetes deploy/homelab/storage deploy/grading-host/release.env
git commit -m "deploy: pin CourseCI production release"
git push origin main
git rev-parse HEAD
```

Record that full commit as `APP_RELEASE_COMMIT`. It contains the rendered app
manifests and can differ from the image build commit. CI may publish another set
of images for the manifest commit; keep the digests you explicitly selected.
Generate the infra registration referencing the manifest commit:

```bash
python3 deploy/scripts/render-release.py --app-commit YOUR_FULL_APP_RELEASE_COMMIT
```

## Step 3 — Storage, secrets and Flux

On the **homelab host**, prepare only the new database directory:

```bash
multipass exec k8s-worker2 -- sudo install -d -o 999 -g 999 -m 0700 /var/lib/courseci/postgres
multipass exec k8s-worker2 -- df -h /var/lib/courseci/postgres
```

Worker 2 has a roughly 20-GB filesystem with 15 GB free at preflight. The Local
PV's 10-GiB declaration is not a filesystem quota or reserved capacity. Monitor
both VM and host disk space; do not reuse a directory holding another database.

Get a CourseCI checkout at `/home/ubuntu/courseci` on **k8s-master**, using normal
read-only Git access or a transferred release archive. Check out
`APP_RELEASE_COMMIT`, enter the repo root, then generate secrets **once**:

```bash
bash deploy/scripts/prepare-secrets.sh
kubectl create namespace courseci --dry-run=client -o yaml | kubectl apply -f -
kubectl -n courseci create secret generic courseci-app --from-env-file=deploy/.secrets/app.env
kubectl -n courseci create secret generic courseci-postgres-admin --from-env-file=deploy/.secrets/postgres-admin.env
kubectl -n courseci create secret tls courseci-postgres-tls --cert=deploy/.secrets/server.crt --key=deploy/.secrets/server.key
kubectl -n courseci create secret generic courseci-db-ca --from-file=ca.crt=deploy/.secrets/ca.crt
```

The generator refuses to overwrite an existing secret directory. Preserve APP_KEY
and the DB passwords across releases. Back up `.secrets` securely off-host. Only
the server certificate/key and public CA enter Kubernetes; keep the CA private
key protected outside the cluster. The server certificate expires after one year;
renew it with the same CA rather than regenerating application credentials.
The DB init script creates a non-superuser `courseci` role only on empty PGDATA;
changing a Secret later does not change the existing role's password.

The CourseCI repository is public. Its Flux source uses anonymous HTTPS, so no
GitHub deploy key or Git authentication Secret is needed for this application.
The existing homelab repository source is unchanged.

On the **Mac**, copy the non-secret files into the homelab repository:

```bash
cd /Users/salikh/Documents/Projects/homelab
git pull --ff-only
git status
mkdir -p infrastructure/courseci-storage
cp /Users/salikh/Documents/Projects/courseci/deploy/homelab/storage/*.yaml infrastructure/courseci-storage/
cp /Users/salikh/Documents/Projects/courseci/deploy/homelab/clusters/home/courseci*.yaml clusters/home/
cp /Users/salikh/Documents/Projects/courseci/deploy/homelab/hosts/vps/courseci* hosts/vps/
```

Add `courseci-storage.yaml` and `courseci.yaml` to the existing `resources:` list
in `clusters/home/kustomization.yaml`, preserving all current resources. Then:

```bash
kubectl kustomize clusters/home > /tmp/courseci-flux-review.yaml
git add infrastructure/courseci-storage clusters/home hosts/vps/courseci*
git commit -m "feat: register CourseCI production release"
git push origin main
```

On **k8s-master**:

```bash
flux reconcile kustomization flux-system --with-source
flux get sources git -A
flux get kustomizations -A
kubectl -n courseci get pvc,pods,jobs,svc
kubectl -n courseci logs job/courseci-migrate-YOUR_RELEASE_ID
kubectl -n courseci rollout status statefulset/courseci-postgres --timeout=5m
kubectl -n courseci rollout status deployment/courseci-api --timeout=5m
kubectl -n courseci rollout status deployment/courseci-frontend --timeout=5m
kubectl -n courseci get httproute courseci -o yaml
```

Expected: storage/config → DB Ready → migration Complete → API/frontend Ready.
Flux’s built-in dependency checks require readiness and the **same app revision**
for stages sharing the CourseCI source, so an old migration’s success cannot admit
a new runtime. No custom `readyExpr` is needed. The release-specific migration Job has no TTL, which
avoids Flux continually recreating TTL-deleted Jobs. HTTPRoute must report
`Accepted=True` and `ResolvedRefs=True`. Database/PVC retention is separate from
disposable runtime pruning.

Create the real teacher account, entering the password interactively:

```bash
kubectl -n courseci exec -it deployment/courseci-api -- php artisan courseci:create-teacher your-email@example.com --name='Your Name'
```

Do not run local demo seeders in production.

## Step 4 — Start grading on the existing homelab host

No Docker reinstall, Kubernetes runtime change, VM resize or Redis maintenance.
On the **homelab host**, copy the service files and only the required credentials
from the master checkout. The target directory is new and owned by your account:

```bash
# Stage under $HOME so the Multipass snap can access the destination.
# Stop immediately if any transfer fails.
(
set -e
umask 077
courseci_stage=$(mktemp -d "$HOME/courseci-grading-transfer.XXXXXX")
chmod 700 "$courseci_stage"
for file in compose.yaml release.env courseci-grading.service; do
  multipass transfer "k8s-master:/home/ubuntu/courseci/deploy/grading-host/$file" "$courseci_stage/"
done
for file in .env.production ca.crt; do
  multipass transfer "k8s-master:/home/ubuntu/courseci/deploy/.secrets/$file" "$courseci_stage/"
done
sudo install -d -o "$(id -un)" -g "$(id -gn)" -m 0750 /opt/courseci-grading
for file in compose.yaml release.env courseci-grading.service .env.production ca.crt; do
  install -m 0600 "$courseci_stage/$file" "/opt/courseci-grading/$file"
done
# Remove staged credentials only after every install succeeds.
rm -- "$courseci_stage/.env.production"
rmdir --ignore-fail-on-non-empty "$courseci_stage"
)
cd /opt/courseci-grading
chmod 600 .env.production
chmod 644 ca.crt
printf 'DOCKER_GID=%s\n' "$(stat -c '%g' /var/run/docker.sock)" > host.env
sudo docker compose --env-file host.env --env-file release.env --profile prepare pull
sudo docker compose --env-file host.env --env-file release.env --profile prepare run --rm runner-image
sudo docker compose --env-file host.env --env-file release.env run --rm --no-deps worker php artisan migrate:status
```

The last command checks host → DB connectivity, the HBA allowlist, verified TLS,
app credentials and schema before any queue work starts. `externalTrafficPolicy:
Local` means DB_NODE_IP must remain worker 2's IP, not an arbitrary node. If access
fails, inspect PostgreSQL logs for the observed source IP rather than widening
the allowlist to all clients. No PostgreSQL port is exposed on the VPS.

Install the boot-time unit (assumes Docker's CLI is `/usr/bin/docker`; verify with
`command -v docker` first):

```bash
sudo install -m 0644 courseci-grading.service /etc/systemd/system/courseci-grading.service
sudo systemctl daemon-reload
sudo systemctl enable --now courseci-grading.service
sudo docker compose --env-file host.env --env-file release.env ps
sudo docker compose --env-file host.env --env-file release.env logs --tail=30 worker scheduler
```

The unit/Compose project touches only `courseci-grading` services. Worker logs are
rotated; student containers retain bounded output. The app uses PostgreSQL queue,
sessions and cache, so it needs no Redis service. Keep existing Redis unchanged.
Never mount the Docker socket into the API or student containers, and do not
expose the host daemon over TCP.

## Step 5 — DNS and VPS HTTPS

Set DNS A record `courseci.pernebek.com → 194.32.142.6`. Add no AAAA record unless
IPv6 routing is configured. From the **Mac**, in the homelab checkout:

```bash
scp hosts/vps/courseci-proxy.conf hosts/vps/courseci.pernebek.com.http.conf hosts/vps/courseci.pernebek.com.conf vps:/tmp/
```

On the **VPS**, verify the existing tunnel reaches both services, then enable HTTP:

```bash
curl --fail --show-error --max-time 10 -H 'Host: courseci.pernebek.com' http://127.0.0.1:18080/health
curl --fail --show-error --max-time 10 -H 'Host: courseci.pernebek.com' http://127.0.0.1:18080/health/ready
sudo install -m 0644 /tmp/courseci-proxy.conf /etc/nginx/snippets/courseci-proxy.conf
sudo install -m 0644 /tmp/courseci.pernebek.com.http.conf /etc/nginx/sites-available/courseci.pernebek.com
sudo ln -s /etc/nginx/sites-available/courseci.pernebek.com /etc/nginx/sites-enabled/courseci.pernebek.com
sudo nginx -t
sudo systemctl reload nginx
```

Inspect an existing symlink instead of replacing it blindly. Confirm public HTTP
`/health` works, then obtain the certificate and enable the final configuration:

```bash
sudo install -d -m 0755 /var/www/letsencrypt/.well-known/acme-challenge
sudo certbot certonly --webroot -w /var/www/letsencrypt --cert-name courseci.pernebek.com -d courseci.pernebek.com
sudo install -m 0644 /tmp/courseci.pernebek.com.conf /etc/nginx/sites-available/courseci.pernebek.com
sudo nginx -t
sudo systemctl reload nginx
sudo certbot renew --dry-run
sudo systemctl list-timers --all certbot.timer
```

Retain/verify the existing NGINX reload renewal hook. Authentication is intended
for HTTPS; Secure cookies do not work through the bootstrap HTTP site. Gateway
filters preserve the external HTTPS scheme/port after the private HTTP hop.
The CourseCI-specific VPS snippet leaves the classifier's proxy configuration alone.

## Acceptance, backups and subsequent releases

From the **Mac**:

```bash
curl --fail --show-error https://courseci.pernebek.com/health
curl --fail --show-error https://courseci.pernebek.com/health/ready
curl --show-error -I http://courseci.pernebek.com/
curl --show-error -I https://courseci.pernebek.com/sanctum/csrf-cookie
```

Expected: frontend `ok`, API `{"status":"ready"}`, HTTP→HTTPS redirect and a
204 CSRF response with Secure cookies. Test teacher login, student registration,
enrollment, a real Go submission, feedback/grades and a refreshed SPA deep link.
Check the existing classifier still works. During the Go build, inspect on the
**homelab host**:

```bash
free -h
sudo docker stats --no-stream
```

Do not raise concurrency until a representative build fits the host budget.
A memory limit is not proof that the whole host cannot run out of memory.

Back up on **k8s-master**, from the app checkout:

```bash
bash deploy/scripts/backup-postgres.sh "$HOME/courseci-backups"
```

Schedule this and copy dumps off the physical homelab, with encrypted backups of
APP_KEY, passwords and CA material. Prove recovery in a separate database:

```bash
kubectl -n courseci exec statefulset/courseci-postgres -- createdb -U postgres -O courseci courseci_restore_check
kubectl -n courseci exec -i statefulset/courseci-postgres -- pg_restore -U postgres --exit-on-error --dbname=courseci_restore_check < /absolute/path/to/courseci-TIMESTAMP.dump
kubectl -n courseci exec statefulset/courseci-postgres -- psql -U postgres -d courseci_restore_check -c 'SELECT count(*) FROM users;'
```

Inspect expected courses/grades too. Afterwards, remove only that temporary
restore-check database. Retain policy does not protect against deleting a VM or
losing the physical disk; local PV files do not follow pods onto other nodes.

For an update: back up, publish/select new digests and a new release ID, repeat
Step 2's manifest commit and homelab registration, wait for migration/runtime
readiness, then copy the matching `release.env` to `/opt/courseci-grading`.
Preserve `host.env`, `.env.production` and `ca.crt`. On the host:

```bash
sudo docker compose --env-file host.env --env-file release.env --profile prepare pull
sudo docker compose --env-file host.env --env-file release.env up -d --force-recreate worker scheduler
```

Coordinate incompatible schema changes with a maintenance window; don't leave an
old worker processing jobs against an incompatible new schema. Roll back by
restoring the previous app release in homelab Git and its matching host
`release.env`. Flux does not reverse database migrations or data changes. Do not
use `migrate:rollback`, delete the namespace or delete production volumes as a
routine application rollback.

## Local preparation checks

```bash
docker build -f docker/production/api.Dockerfile --target api -t courseci-production-api:local .
docker build -f docker/production/api.Dockerfile --target worker -t courseci-production-worker:local .
docker build -f frontend/Dockerfile --target production -t courseci-production-frontend:local frontend
bash ci/smoke-image.sh api courseci-production-api:local
bash ci/smoke-image.sh frontend courseci-production-frontend:local
bash ci/smoke-image.sh worker courseci-production-worker:local
bash deploy/tests/production-smoke.sh
```

The final test uses a disposable local Docker project, its own secrets, the same
HBA template rendered for the test network, and verified TLS. It checks migration,
non-superuser connectivity and DB-outage readiness/liveness, then removes only
its own volumes. It does not contact homelab or the VPS.

References: [Docker memory limits](https://docs.docker.com/engine/containers/resource_constraints/#memory),
[Docker daemon authority](https://docs.docker.com/engine/security/#docker-daemon-attack-surface),
[PostgreSQL access rules](https://www.postgresql.org/docs/17/auth-pg-hba-conf.html),
[Flux dependencies](https://fluxcd.io/flux/components/kustomize/kustomizations/#dependencies),
[Flannel policy support](https://github.com/flannel-io/flannel#network-policy).
