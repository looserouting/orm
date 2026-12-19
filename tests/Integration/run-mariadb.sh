#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
IMAGE="${ORM_MARIADB_IMAGE:-mariadb:10.11}"
NAME="${ORM_MARIADB_CONTAINER:-orm-mariadb-integration-$$}"
DATABASE="${ORM_MARIADB_DATABASE:-orm_test}"
USERNAME="${ORM_MARIADB_USER:-orm}"
PASSWORD="${ORM_MARIADB_PASSWORD:-orm}"
ROOT_PASSWORD="${ORM_MARIADB_ROOT_PASSWORD:-orm_root}"

if ! command -v podman >/dev/null 2>&1; then
  echo "podman is required to run the MariaDB integration tests." >&2
  exit 1
fi

cleanup() {
  if [[ "${ORM_KEEP_MARIADB:-0}" == "1" ]]; then
    echo "Keeping MariaDB container: $NAME"
  else
    podman rm -f "$NAME" >/dev/null 2>&1 || true
  fi
}
trap cleanup EXIT

podman rm -f "$NAME" >/dev/null 2>&1 || true

echo "Starting MariaDB container $NAME ($IMAGE)..."
podman run -d --name "$NAME" \
  -e "MARIADB_ROOT_PASSWORD=$ROOT_PASSWORD" \
  -e "MARIADB_DATABASE=$DATABASE" \
  -e "MARIADB_USER=$USERNAME" \
  -e "MARIADB_PASSWORD=$PASSWORD" \
  -p 127.0.0.1::3306 \
  "$IMAGE" >/dev/null

echo "Waiting for MariaDB to become ready..."
ready=0
for _ in $(seq 1 90); do
  if podman exec "$NAME" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1; then
    ready=1
    break
  fi
  if podman exec "$NAME" mariadb -uroot -p"$ROOT_PASSWORD" -e "SELECT 1" "$DATABASE" >/dev/null 2>&1; then
    ready=1
    break
  fi
  sleep 1
done

if [[ "$ready" != "1" ]]; then
  echo "MariaDB did not become ready in time." >&2
  podman logs "$NAME" >&2 || true
  exit 1
fi

MAPPED="$(podman port "$NAME" 3306/tcp | head -n 1)"
PORT="${MAPPED##*:}"

export ORM_TEST_MYSQL_DSN="mysql:host=127.0.0.1;port=${PORT};dbname=${DATABASE};charset=utf8mb4"
export ORM_TEST_MYSQL_USER="$USERNAME"
export ORM_TEST_MYSQL_PASSWORD="$PASSWORD"

cd "$ROOT_DIR"
vendor/bin/phpunit -c phpunit.integration.xml.dist "$@"
