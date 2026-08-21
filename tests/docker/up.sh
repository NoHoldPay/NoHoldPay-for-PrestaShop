#!/usr/bin/env bash
# Bring up one PrestaShop cell, end to end, from nothing.
#
# Two things the flashlight image does not do for you, both of which present as
# an opaque HTTP 500:
#
#   1. The target database must already exist. The image restores its dump into
#      MYSQL_DATABASE but never creates it, so a fresh MariaDB volume gives
#      "Unknown database" on loop until you create it by hand.
#   2. The application config is baked at image build time with database_user
#      'prestashop'. Passing MYSQL_USER=root only changes the credentials the
#      RESTORE uses, not the ones the app then connects with, so the app fails
#      with "Access denied for user 'prestashop'" against a fully populated
#      database. The user has to exist with the password you passed as
#      MYSQL_PASSWORD.
#
# Usage: ./up.sh [ps91|ps82|ps80]
set -euo pipefail

CELL="${1:-ps91}"
cd "$(dirname "${BASH_SOURCE[0]}")"

case "$CELL" in
  ps91) PORT=8091 ;;
  ps82) PORT=8082 ;;
  ps80) PORT=8080 ;;
  *) echo "unknown cell: $CELL (expected ps91, ps82 or ps80)" >&2; exit 2 ;;
esac

echo "* starting db"
docker compose up -d db
docker compose exec -T db sh -c 'until healthcheck.sh --connect --innodb_initialized; do sleep 2; done'

echo "* creating database and application user"
docker compose exec -T db mariadb -uroot -pnhproot -e "
  CREATE DATABASE IF NOT EXISTS ${CELL};
  CREATE USER IF NOT EXISTS 'prestashop'@'%' IDENTIFIED BY 'nhproot';
  GRANT ALL PRIVILEGES ON ${CELL}.* TO 'prestashop'@'%';
  FLUSH PRIVILEGES;" 2>/dev/null

echo "* starting ${CELL}"
docker compose up -d "$CELL"

echo -n "* waiting for http"
for _ in $(seq 1 60); do
  code="$(curl -s -o /dev/null -w '%{http_code}' -m 5 "http://localhost:${PORT}/" 2>/dev/null || echo 000)"
  case "$code" in
    200|301|302) echo " ready (HTTP ${code}) at http://localhost:${PORT}/"; exit 0 ;;
  esac
  echo -n "."
  sleep 5
done

echo " FAILED"
docker compose logs --tail 30 "$CELL"
exit 1
