#!/bin/sh
set -eu
psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname postgres --set=app_password="$COURSECI_PASSWORD" <<'SQL'
CREATE ROLE courseci LOGIN PASSWORD :'app_password';
CREATE DATABASE courseci OWNER courseci;
REVOKE ALL ON DATABASE courseci FROM PUBLIC;
SQL
