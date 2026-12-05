# AllStore — portable PHP image (backup host, not used by Vercel).
#
# Why this exists: a Vercel project can be paused by the platform
# (HTTP 402 · "This deployment is temporarily paused" · x-vercel-error:
# DEPLOYMENT_DISABLED) when the account hits a usage or billing limit.
# The shop itself is plain PHP + Postgres (Supabase) + Cloudinary, so the very
# same code runs on any Docker host (Render, Railway, Fly.io, a VPS) with the
# same environment variables. No database row and no image has to change.
#
# Deploy: point the host at this repository, set the environment variables
# listed in SITE_DOWN_FIX_BN.md, and the container starts on $PORT.

FROM php:8.4-cli

RUN apt-get update \
 && apt-get install -y --no-install-recommends libpq-dev libonig-dev libcurl4-openssl-dev \
 && docker-php-ext-install -j"$(nproc)" pdo_pgsql pgsql mbstring curl fileinfo opcache \
 && rm -rf /var/lib/apt/lists/* /tmp/pear

WORKDIR /app
COPY . /app

RUN mkdir -p /app/storage/logs /app/storage/uploads \
 && chmod -R 0775 /app/storage

ENV APP_ENV=production \
    APP_DEBUG=false \
    TZ=Asia/Dhaka \
    PHP_CLI_SERVER_WORKERS=4

EXPOSE 8080

# router.php is the same front controller used in development: it serves
# /assets and public uploads as static files and sends every other path through
# includes/bootstrap.php, so src/, storage/, database/ and .env are never
# exposed. Nothing here needs Apache or nginx.
CMD ["sh", "-c", "php -d display_errors=0 -d log_errors=1 -S 0.0.0.0:${PORT:-8080} router.php"]
