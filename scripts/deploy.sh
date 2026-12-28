#!/usr/bin/env bash
# Production deploy.
#
#   scripts/deploy.sh                  pull the image GitHub Actions built for HEAD of main
#   scripts/deploy.sh --build          build the image on this server (fallback when GHCR is unavailable)
#   IMAGE_TAG=<sha> scripts/deploy.sh  roll back to the image of an earlier commit
set -euo pipefail

PROJECT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
COMPOSE_FILE="docker-compose.prod.yml"
APP_CONTAINER="entropiq-prod-app"
IMAGE="ghcr.io/rbaklanov/entropiq"

MODE="pull"
case "${1:-}" in
    "") ;;
    --build) MODE="build" ;;
    *) echo "Usage: $0 [--build]" >&2; exit 2 ;;
esac

cd "$PROJECT_DIR"
compose() { docker compose -f "$COMPOSE_FILE" "$@"; }

echo "=== Deploying Entropiq (production, mode: $MODE) ==="

echo "[1/6] Pulling latest code..."
git pull origin main

if [ "$MODE" = "build" ]; then
    export IMAGE_TAG="$(git rev-parse HEAD)"
    echo "[2/6] Building image $IMAGE:$IMAGE_TAG on this server..."
    compose build app
else
    export IMAGE_TAG="${IMAGE_TAG:-$(git rev-parse HEAD)}"
    echo "[2/6] Pulling image $IMAGE:$IMAGE_TAG..."
    if ! compose pull app; then
        echo "ERROR: image $IMAGE:$IMAGE_TAG is not available." >&2
        echo "Wait for the 'Production Image' workflow on GitHub to finish, or run: $0 --build" >&2
        echo "Nothing was restarted, the current version keeps running." >&2
        exit 1
    fi
fi
docker tag "$IMAGE:$IMAGE_TAG" "$IMAGE:deployed"

echo "[3/6] Restarting the app container (database and Redis keep running)..."
compose up -d pgsql redis
compose up -d --no-deps app

echo "[4/6] Waiting for the container..."
sleep 5

echo "[5/6] Running post-deploy tasks..."
# Files left by commands run as root would block www-data from writing logs and caches.
docker exec "$APP_CONTAINER" chown -R www-data:www-data storage bootstrap/cache
docker exec -u www-data "$APP_CONTAINER" php artisan migrate --force
docker exec -u www-data "$APP_CONTAINER" php artisan config:cache
docker exec -u www-data "$APP_CONTAINER" php artisan route:cache
docker exec -u www-data "$APP_CONTAINER" php artisan view:cache
docker exec -u www-data "$APP_CONTAINER" php artisan event:cache
docker exec -u www-data "$APP_CONTAINER" php artisan horizon:terminate
docker exec -u www-data "$APP_CONTAINER" php artisan pulse:restart

echo "[6/6] Health check..."
for i in $(seq 1 10); do
    if docker exec "$APP_CONTAINER" curl -sf http://localhost/up > /dev/null 2>&1; then
        echo "Application is healthy!"
        break
    fi
    if [ "$i" -eq 10 ]; then
        echo "WARNING: Health check failed after 10 attempts"
        compose logs app --tail=50
        exit 1
    fi
    echo "  waiting... ($i/10)"
    sleep 3
done

echo "=== Deploy complete: $IMAGE:$IMAGE_TAG ==="
compose ps
