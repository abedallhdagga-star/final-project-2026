#!/bin/sh
# Applies pending migrations, seeds roles/permissions/payment methods (idempotent),
# creates the first Super Admin when no user exists, then starts the API.
set -e
npx prisma migrate deploy
if [ "${RUN_SEED:-true}" = "true" ]; then
  node dist-seed/prisma/seed.js
fi
exec node dist/main.js
