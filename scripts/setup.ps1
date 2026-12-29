# Mission-Lokal setup (Windows)
$ErrorActionPreference = "Stop"
$Root = Split-Path -Parent $PSScriptRoot
Set-Location $Root

Write-Host "`n=== Mission-Lokal Setup ===" -ForegroundColor Cyan

function Require-Command($name) {
    if (-not (Get-Command $name -ErrorAction SilentlyContinue)) {
        Write-Error "Missing required command: $name. See docs/TEAM_GUIDE.md"
    }
}

Require-Command php
Require-Command composer
Require-Command node
Require-Command npm

Write-Host "PHP:    $(php -r 'echo PHP_VERSION;')"
Write-Host "Node:   $(node -v)"
Write-Host ""

if (-not (Test-Path "vendor")) {
    Write-Host "Installing PHP dependencies..." -ForegroundColor Yellow
    composer install --no-interaction
}

if (-not (Test-Path "node_modules")) {
    Write-Host "Installing Node dependencies..." -ForegroundColor Yellow
    npm install
}

if (-not (Test-Path ".env")) {
    Write-Host "Creating .env from .env.example..." -ForegroundColor Yellow
    Copy-Item ".env.example" ".env"
}

if ($env:APP_ENV -eq "production" -or (Select-String -Path ".env" -Pattern '^\s*APP_ENV\s*=\s*"?production"?\s*$' -Quiet)) {
    throw "This development setup script must not be used in production."
}

if (-not (Select-String -Path ".env" -Pattern "^APP_KEY=base64:" -Quiet)) {
    Write-Host "Generating application key..." -ForegroundColor Yellow
    php artisan key:generate
}

Write-Host "Running migrations and seeders..." -ForegroundColor Yellow
php artisan migrate --force
php artisan db:seed

if (-not (Test-Path "public\storage")) {
    php artisan storage:link
}

Write-Host ""
Write-Host "=== Setup complete ===" -ForegroundColor Green
Write-Host ""
Write-Host "Start the app (four terminals):" -ForegroundColor Cyan
Write-Host "  php artisan serve"
Write-Host "  npm run dev"
Write-Host "  php artisan queue:work database"
Write-Host "  php artisan schedule:work"
Write-Host ""
Write-Host "Open http://localhost:8000" -ForegroundColor Cyan
Write-Host ""
Write-Host "Local development demo logins only (password: password):" -ForegroundColor Cyan
Write-Host "  Admin     TAMBO_ADM_0001  -> /admin-personnel/login"
Write-Host "  Personnel TAMBO_PER_0001  -> /admin-personnel/login"
Write-Host "  Resident  TAMBO_RES_0001  -> /login"
Write-Host "  Resident first sign-in requires email OTP verification and a password change."
Write-Host "  With MAIL_MAILER=log, check storage\logs\laravel.log for the verification code."
Write-Host ""
Write-Host "Full guide: docs/TEAM_GUIDE.md" -ForegroundColor Gray
