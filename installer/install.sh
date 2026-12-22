#!/usr/bin/env bash
set -euo pipefail

# Aazovo HRMS - Client Production Installer (Non-Destructive)
# Safe for fresh installs and updates. Never runs migrate:fresh or db:wipe.

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"
ENV_FILE="${APP_DIR}/.env"
ENV_EXAMPLE="${APP_DIR}/.env.example"

YES_MIGRATE=false
WITH_SEED=false
CHECK_ONLY=false

for arg in "$@"; do
  case "$arg" in
    --migrate) YES_MIGRATE=true ;;
    --seed) WITH_SEED=true ;;
    --check-only) CHECK_ONLY=true ;;
    -h|--help)
      echo "Usage: bash installer/install.sh [--migrate] [--seed] [--check-only]"
      exit 0
      ;;
    *)
      echo "Unknown option: $arg" >&2
      exit 1
      ;;
  esac
done

echo "=== Aazovo HRMS Client Installer ==="
echo "Application directory: ${APP_DIR}"

# 1. Validate PHP version & extensions using install.php CLI preflight
php "${SCRIPT_DIR}/install.php" --preflight

if [ "$CHECK_ONLY" = true ]; then
  echo "Preflight check passed (--check-only)."
  exit 0
fi

cd "${APP_DIR}"

# 2. Ensure storage & cache directories exist and are writable
mkdir -p storage/app/public storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache
chmod -R 775 storage bootstrap/cache

# 3. Create .env safely if missing (never overwrite existing client .env)
if [ ! -f "${ENV_FILE}" ]; then
  if [ ! -f "${ENV_EXAMPLE}" ]; then
    echo "ERROR: .env.example not found at ${ENV_EXAMPLE}" >&2
    exit 1
  fi
  cp "${ENV_EXAMPLE}" "${ENV_FILE}"
  echo "Created .env from .env.example."
else
  echo "Preserving existing .env configuration."
fi

# 4. Verify or install Composer runtime dependencies cleanly
if [ ! -f "${APP_DIR}/vendor/autoload.php" ]; then
  if ! command -v composer >/dev/null 2>&1; then
    echo "ERROR: vendor/ is missing and composer CLI is not installed." >&2
    exit 1
  fi
  echo "Installing production PHP dependencies (no-dev)..."
  composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
fi

# 5. Generate APP_KEY only if currently blank
CURRENT_KEY="$(grep -E '^APP_KEY=' "${ENV_FILE}" | head -n 1 | cut -d'=' -f2- || true)"
if [ -z "${CURRENT_KEY}" ]; then
  php artisan key:generate --force
  echo "Generated new APP_KEY."
else
  echo "Existing APP_KEY preserved."
fi

# 6. Validate DB connectivity before running migrations
php "${SCRIPT_DIR}/install.php" --check-db

# 7. Run safe additive migrations (never migrate:fresh / db:wipe)
if [ "$YES_MIGRATE" = false ]; then
  read -r -p "Run safe database migrations now (php artisan migrate --force)? [y/N]: " REPLY
  if [[ "${REPLY}" =~ ^[Yy]$ ]]; then
    YES_MIGRATE=true
  fi
fi

if [ "$YES_MIGRATE" = true ]; then
  if [ "$WITH_SEED" = true ]; then
    php artisan migrate --force --seed
  else
    php artisan migrate --force
  fi
fi

# 8. Storage symlink & Laravel production caches
php artisan storage:link || true
php artisan optimize:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan license:verify || true

echo ""
echo "Installation completed successfully."
echo "Ensure your web server document root points to: ${APP_DIR}/public"
