#!/usr/bin/env bash
set -euo pipefail
component=${1:?Usage: smoke-image.sh api|worker|frontend|runner IMAGE}
image=${2:?Supply image}
name="courseci-smoke-${component}-$$"
cleanup() { docker logs "$name" 2>/dev/null || true; docker rm -f "$name" >/dev/null 2>&1 || true; }
trap cleanup EXIT
key="base64:$(openssl rand -base64 32)"
case "$component" in
  runner) docker run --rm --network none "$image" go version; exit ;;
  worker) docker run --rm --network none -e "APP_KEY=$key" "$image" sh -ec 'php artisan --version; docker --version'; exit ;;
  api)
    docker run -d --name "$name" --read-only --cap-drop ALL --security-opt no-new-privileges \
      -e "APP_KEY=$key" -p 127.0.0.1::8080 \
      --tmpfs /var/www/html/storage:uid=33,gid=33,mode=0770 \
      --tmpfs /var/www/html/bootstrap/cache:uid=33,gid=33,mode=0770 \
      --tmpfs /var/run/apache2:uid=33,gid=33,mode=0770 \
      --tmpfs /var/lock/apache2:uid=33,gid=33,mode=0770 \
      --tmpfs /tmp:mode=1777 "$image" >/dev/null
    health=/up ;;
  frontend)
    docker run -d --name "$name" --read-only --cap-drop ALL --security-opt no-new-privileges \
      --tmpfs /tmp:uid=101,gid=101,mode=1777 -p 127.0.0.1::8080 "$image" >/dev/null
    health=/health ;;
  *) echo "Unknown component: $component" >&2; exit 1 ;;
esac
address=$(docker port "$name" 8080/tcp)
for attempt in $(seq 1 30); do
  if curl --fail --silent --show-error --output /dev/null --max-time 2 "http://${address}${health}"; then
    if [ "$component" = frontend ]; then
      curl --fail --silent --show-error "http://${address}/courses/1" | grep -q '<title>CourseCI</title>'
    fi
    exit 0
  fi
  sleep 1
done
exit 1
