#!/bin/sh
# Railway entrypoint compatible with existing SolidInvoice 3.1.4 wrapper deployments.
#
# Preserves:
# - Railway $PORT binding onto FrankenPHP / Caddyfile
# - Existing PostgreSQL companion env vars (PG_HOST / PG_PASSWORD -> SOLIDINVOICE_DATABASE_URL)
# - Persistent configuration volume at /etc/solidinvoice and .railway-installed marker
# - Additive Doctrine migrations (never resets data)
# - Unauthenticated /health endpoint returning 200 OK

set -u

export SOLIDINVOICE_ENV="${SOLIDINVOICE_ENV:-prod}"
export SOLIDINVOICE_DEBUG="${SOLIDINVOICE_DEBUG:-0}"
export SOLIDINVOICE_CONFIG_DIR="${SOLIDINVOICE_CONFIG_DIR:-/etc/solidinvoice}"
export SOLIDINVOICE_LOCALE="${SOLIDINVOICE_LOCALE:-fr}"
export SOLIDINVOICE_DEFAULT_TIMEZONE="${SOLIDINVOICE_DEFAULT_TIMEZONE:-America/Toronto}"
export SOLIDINVOICE_ALLOW_REGISTRATION="${SOLIDINVOICE_ALLOW_REGISTRATION:-false}"
export SOLIDINVOICE_COMMERCIAL_ACCESS_ENFORCEMENT="${SOLIDINVOICE_COMMERCIAL_ACCESS_ENFORCEMENT:-1}"
export SOLIDINVOICE_PORT="${PORT:-8765}"
export APP_PATH="/app"
export SERVER_NAME=":${SOLIDINVOICE_PORT}"
export AUTO_HTTPS="off"

# Preserve Railway Postgres companion wiring unless SOLIDINVOICE_DATABASE_URL is explicitly set
if [ -z "${SOLIDINVOICE_DATABASE_URL:-}" ] && [ -n "${PG_PASSWORD:-}" ]; then
    export SOLIDINVOICE_DATABASE_URL="pgsql://solidinvoice:${PG_PASSWORD}@${PG_HOST:-postgres}:5432/solidinvoice"
fi

mkdir -p "${SOLIDINVOICE_CONFIG_DIR}" "${SOLIDINVOICE_CONFIG_DIR}/exports" /app/var/cache /app/var/log

# Keep generated data export archives persistent on the Railway volume
if [ ! -L /app/var/exports ]; then
    rm -rf /app/var/exports
    ln -s "${SOLIDINVOICE_CONFIG_DIR}/exports" /app/var/exports
fi

MARKER="${SOLIDINVOICE_CONFIG_DIR}/.railway-installed"

wait_for_postgres() {
    if [ -n "${PG_HOST:-}" ]; then
        echo "Waiting for Postgres at ${PG_HOST}:5432..."
        attempt=1
        while [ "$attempt" -le 60 ]; do
            if nc -z -w 2 "${PG_HOST}" 5432 2>/dev/null; then
                echo "Postgres is accepting connections."
                return 0
            fi
            attempt=$((attempt + 1))
            sleep 2
        done
        echo "WARNING: Postgres did not become reachable in time."
    fi
}

if [ -f "$MARKER" ]; then
    echo "SolidInvoice already installed; preserving existing state and applying additive migrations..."
    export SOLIDINVOICE_INSTALLED=1
    wait_for_postgres
    php /app/bin/console doctrine:migrations:migrate \
        --no-interaction --allow-no-migration --no-ansi || \
        echo "WARNING: database migrations did not complete."
else
    wait_for_postgres

    echo "Running SolidInvoice CLI installer (French default)..."
    APP_URL_ARG=""
    if [ -n "${SOLIDINVOICE_APPLICATION_URL:-}" ]; then
        APP_URL_ARG="--application-url=${SOLIDINVOICE_APPLICATION_URL}"
    elif [ -n "${RAILWAY_PUBLIC_DOMAIN:-}" ]; then
        APP_URL_ARG="--application-url=https://${RAILWAY_PUBLIC_DOMAIN}"
    fi

    attempt=1
    while [ "$attempt" -le 15 ]; do
        # shellcheck disable=SC2086
        if php /app/bin/console solidinvoice:install \
            --database-driver=pdo_pgsql \
            --database-host="${PG_HOST:-postgres}" \
            --database-port="${PG_PORT:-5432}" \
            --database-name="${PG_DATABASE:-solidinvoice}" \
            --database-user="${PG_USER:-solidinvoice}" \
            --database-password="${PG_PASSWORD:-}" \
            --locale="${SOLIDINVOICE_LOCALE}" \
            --admin-email="${ADMIN_EMAIL:-admin@solidinvoice.local}" \
            --admin-password="${ADMIN_PASSWORD:-}" \
            --disable-telemetry \
            $APP_URL_ARG \
            --no-interaction --no-ansi && \
        php /app/bin/console solidinvoice:is-installed \
            --no-ansi --no-interaction >/dev/null 2>&1; then
            echo "SolidInvoice CLI installer succeeded."
            touch "$MARKER"
            export SOLIDINVOICE_INSTALLED=1
            php /app/bin/console doctrine:migrations:migrate \
                --no-interaction --allow-no-migration --no-ansi || true
            break
        fi
        echo "Installer attempt $attempt failed; retrying in 5s..."
        attempt=$((attempt + 1))
        sleep 5
    done
    if [ ! -f "$MARKER" ]; then
        echo "WARNING: CLI installer did not succeed; starting server so setup can be completed."
    fi
fi

exec frankenphp run --config /app/Caddyfile
