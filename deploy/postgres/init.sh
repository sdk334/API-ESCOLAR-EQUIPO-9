#!/bin/sh
set -eu

psql --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" \
  -v identidad="$IDENTIDAD_PASSWORD" -v catalogo="$CATALOGO_PASSWORD" \
  -v expedientes="$EXPEDIENTES_PASSWORD" -v operaciones="$OPERACIONES_PASSWORD" \
  -f /etc/schoolhub/schema.sql

