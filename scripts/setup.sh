#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

echo ""
echo "=== Mission-Lokal Setup ==="

require() {
  if ! command -v "$1" >/dev/null 2>&1; then
    echo "Missing required command: $1. See docs/TEAM_GUIDE.md" >&2
    exit 1
  fi
}

require php
require composer
require node
require npm

echo "PHP:  $(php -r 'echo PHP_VERSION;')"
echo "Node: $(node -v)"
echo ""

if [ ! -d vendor ]; then
  echo "Installing PHP dependencies..."
  composer install --no-interaction
fi

if [ ! -d node_modules ]; then
  echo "Installing Node dependencies..."
  npm install
fi

if [ ! -f .env ]; then
  echo "Creating .env from .env.example..."
  cp .env.example .env
fi

if [ "${APP_ENV:-}" = "production" ] || grep -Eq '^[[:space:]]*APP_ENV[[:space:]]*=[[:space:]]*"?production"?[[:space:]]*$' .env; then
  echo "This development setup script must not be used in production." >&2
  exit 1
fi

if ! grep -q '^APP_KEY=base64:' .env 2>/dev/null; then
  echo "Generating application key..."
  php artisan key:generate
fi

echo "Running migrations and seeders..."
php artisan migrate --force
php artisan db:seed

if [ ! -L public/storage ]; then
  php artisan storage:link
fi

echo ""
echo "=== Setup complete ==="
echo ""
echo "Start the app (four terminals):"
echo "  php artisan serve"
echo "  npm run dev"
echo "  php artisan queue:work database"
echo "  php artisan schedule:work"
echo ""
echo "Open http://localhost:8000"
echo ""
echo "Local development demo logins only (password: password):"
echo "  Admin     TAMBO_ADM_0001  -> /admin-personnel/login"
echo "  Personnel TAMBO_PER_0001  -> /admin-personnel/login"
echo "  Resident  TAMBO_RES_0001  -> /login"
echo "  Resident first sign-in requires email OTP verification and a password change."
echo "  With MAIL_MAILER=log, check storage/logs/laravel.log for the verification code."
echo ""
echo "Full guide: docs/TEAM_GUIDE.md"
