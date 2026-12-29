# Mission-Lokal — Team Guide

Guide for developers joining the project. Read this before your first commit.

---

## What this project is

Mission-Lokal is a barangay concern and response management PWA. Three portals share one Laravel + Inertia + React codebase:

| Portal | URL prefix | Role |
|--------|------------|------|
| Resident | `/feed`, `/concerns`, … | `resident` |
| Personnel | `/personnel/*` | `personnel` |
| Admin | `/admin/*` | `admin` |

**Architecture:** Laravel 11 monolith with React pages via Inertia.js (not a separate frontend repo). See [BLUEPRINT.md](./BLUEPRINT.md) for requirements and [TASKS.md](./TASKS.md) for the backlog.

---

## Prerequisites

Install these **before** cloning:

| Tool | Version | Notes |
|------|---------|-------|
| **PHP** | 8.2+ | XAMPP, Laragon, or standalone. Enable extensions: `pdo_mysql`, `mbstring`, `openssl`, `tokenizer`, `xml`, `ctype`, `json`, `bcmath`, **`zip`** |
| **Composer** | 2.x | [getcomposer.org](https://getcomposer.org/) |
| **Node.js** | 18+ | [nodejs.org](https://nodejs.org/) |
| **npm** | 9+ | Bundled with Node |
| **MySQL** | 8.0+ | XAMPP MySQL or standalone |
| **Git** | any recent | |

### Windows (XAMPP) tip

If `composer install` is very slow or fails, enable the PHP **zip** extension in `C:\xampp\php\php.ini`:

```ini
extension=zip
```

Restart your terminal after changing `php.ini`.

---

## First-time setup (automated)

From the project root:

**Windows (PowerShell):**

```powershell
.\scripts\setup.ps1
```

**macOS / Linux:**

```bash
chmod +x scripts/setup.sh
./scripts/setup.sh
```

The script will:

1. Check PHP, Composer, Node, npm
2. Run `composer install`
3. Run `npm install`
4. Copy `.env.example` → `.env` (if missing)
5. Generate `APP_KEY`
6. Confirm MySQL 8.0+ is running and create the configured database (the script does not create databases)
7. Run migrations + local development sample data
8. Create the storage symlink

### Manual setup (if the script fails)

```bash
composer install
npm install
cp .env.example .env          # Windows: copy .env.example .env
php artisan key:generate
```

Create the `mission_lokal` database in MySQL before running migrations:

```sql
CREATE DATABASE mission_lokal CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Update `.env` with your MySQL credentials, then:

```bash
php artisan migrate
php artisan db:seed
php artisan storage:link
```

---

## Running the app

For local development, open **four terminals** from the project root:

**Terminal 1 — Laravel:**

```bash
php artisan serve
```

**Terminal 2 — Vite (frontend hot reload):**

```bash
npm run dev
```

**Terminal 3 — Background queue worker:**

```bash
php artisan queue:work database
```

**Terminal 4 — Scheduled jobs:**

```bash
php artisan schedule:work
```

Open [http://localhost:8000](http://localhost:8000).

### Production scheduler

Configure the host scheduler to run Laravel's scheduler every minute:

```cron
* * * * * cd /path/to/mission-lokal && php artisan schedule:run >> /dev/null 2>&1
```

Run the queue worker as a supervised long-lived process. The local `schedule:work` command is for development only.

---

## Local development demo accounts

After seeding, use these credentials (password for all: **`password`**). These accounts and sample records are for local development only; sample seeders are blocked in production.

| Role | Account ID | Login URL |
|------|------------|-----------|
| Admin | `TAMBO_ADM_0001` | [/admin-personnel/login](http://localhost:8000/admin-personnel/login) |
| Personnel | `TAMBO_PER_0001` | [/admin-personnel/login](http://localhost:8000/admin-personnel/login) |
| Resident | `TAMBO_RES_0001` | [/login](http://localhost:8000/login) |

The seeded resident must verify an email OTP and change the initial password before using the portal. With the example `MAIL_MAILER=log` configuration, inspect `storage/logs/laravel.log` for the code; if you configure a real mail provider, use only a demo account whose inbox you control.

Department portal demo logins (password for all: **`password`**):

| Department | Account ID |
|------------|------------|
| Peace & Order | `TAMBO_PER_0001` |
| Public Works | `TAMBO_PER_0999` |
| Lupon | `TAMBO_PER_1001` |
| VAW Desk | `TAMBO_PER_1002` |
| Environmental | `TAMBO_PER_1003` |
| Traffic Management / Clearing | `TAMBO_PER_1004` |
| Tambo Animal Response Team | `TAMBO_PER_1005` |
| Maintenance | `TAMBO_PER_1006` |

---

## Project structure

```
app/
  Enums/           PHP enums (roles, statuses)
  Http/
    Controllers/   Backend logic (grouped by portal)
    Middleware/    Role checks, Inertia
  Models/          Eloquent models
  Services/        Business logic (AI, missions, etc.)
database/
  migrations/      Schema changes
  seeders/         Demo + reference data
resources/
  js/
    Components/    Reusable UI
    Layouts/       Portal shells
    Pages/         Inertia pages (one per screen)
    Types/         Shared TypeScript types
routes/
  web.php          Resident + shared
  personnel.php    Personnel portal
  admin.php        Admin portal
docs/
  BLUEPRINT.md     System design
  DATABASE.md      Schema reference
  TASKS.md         Task backlog
  TEAM_GUIDE.md    This file
```

---

## Daily workflow

### Pull latest changes

```bash
git pull origin main
composer install        # if composer.lock changed
npm install             # if package-lock.json changed
php artisan migrate       # if new migrations exist
```

### Create a feature branch

```bash
git checkout -b feature/short-description
```

### While developing

- Backend changes: controllers, models, migrations in `app/` and `database/`
- Frontend changes: React pages in `resources/js/Pages/`
- New screen: add route in `routes/*.php` + create page component
- Shared UI: `resources/js/Components/`

### Before pushing

```bash
npm run build           # TypeScript check + production build
php artisan test        # PHPUnit (when tests exist)
```

### Commit style

Use clear messages focused on **why**:

```
Add concern submission form with map pin picker
Fix personnel login rejecting valid accounts
```

---

## Conventions

| Area | Convention |
|------|------------|
| PHP | PSR-4, Laravel naming, enums in `app/Enums/` |
| React | Functional components, hooks over inline logic |
| Pages | Match route path: `Resident/Concerns/New.tsx` → `/concerns/new` |
| Types | Shared types in `resources/js/Types/` |
| Roles | Enforced by `role` middleware — never trust client-side checks alone |
| Docs | Update `TASKS.md` checkboxes when completing backlog items |

---

## Classmate quick start (copy this checklist)

Share this section with teammates. Follow the steps **in order**.

### Every time you work on the project

- [ ] **1. Open XAMPP Control Panel** (Run as Administrator if MySQL won't start)
- [ ] **2. Start Apache** (optional — only needed for phpMyAdmin)
- [ ] **3. Start MySQL** — wait until the row turns **green**
- [ ] **4. Open four terminals** in the project folder (`mission-lokal`)

**Terminal 1:**
```bash
php artisan serve
```

**Terminal 2:**
```bash
npm run dev
```

**Terminal 3:**
```bash
php artisan queue:work database
```

**Terminal 4:**
```bash
php artisan schedule:work
```

- [ ] **5. Open the app:** [http://localhost:8000/login](http://localhost:8000/login)

> Keep all four terminals open while coding. Closing the queue worker pauses background jobs, closing `schedule:work` pauses scheduled tasks, and closing `npm run dev` breaks frontend styles/JS.

---

### First time only (after `git clone`)

Run from the project folder:

```powershell
.\scripts\setup.ps1
```

Or manually:

```bash
composer install
npm install
copy .env.example .env
php artisan key:generate
php artisan migrate
php artisan db:seed
```

When `php artisan migrate` asks **"Would you like to create it?"** → type **`yes`**.

---

### `.env` database settings (XAMPP on this machine)

Our XAMPP MySQL uses **port 3307** (not the default 3306). In `.env`:

```env
DB_HOST=127.0.0.1
DB_PORT=3307
DB_DATABASE=mission_lokal
DB_USERNAME=root
DB_PASSWORD=
```

Leave `DB_PASSWORD` empty unless you set a MySQL root password.

After editing `.env`, always run:

```bash
php artisan config:clear
```

---

### Local development demo logins

| Role | Account ID | Password | URL |
|------|------------|----------|-----|
| Resident | `TAMBO_RES_0001` | `password` | `/login` → `/feed` |
| Admin | `TAMBO_ADM_0001` | `password` | `/admin-personnel/login` → `/admin` |
| Personnel | `TAMBO_PER_0001` | `password` | `/admin-personnel/login` |

Resident first sign-in requires email OTP verification and a password change. The example mailer logs the verification message to `storage/logs/laravel.log`; a configured external mailer sends it to the seeded resident email.

---

## PHP / Artisan command cheat sheet

Run all commands from the project root: `S:\college\RESEARCH\mission-lokal`

| Command | When to use |
|---------|-------------|
| `php artisan serve` | Start the backend — required every session |
| `php artisan queue:work database` | Process queued AI triage and address geocoding |
| `php artisan migrate` | Apply new database tables after `git pull` |
| `php artisan db:seed` | Insert local sample users/data (first setup; never run in production) |
| `php artisan migrate:fresh --seed` | **Reset entire database** + local sample data (wipes all data; never run in production) |
| `php artisan key:generate` | First setup only, if `.env` has no `APP_KEY` |
| `php artisan config:clear` | After changing `.env` |
| `php artisan cache:clear` | App acting weird / stale config |
| `php artisan route:list` | See all URLs in the app |

### Frontend commands

| Command | When to use |
|---------|-------------|
| `npm run dev` | Start frontend hot reload — required every session |
| `npm install` | After `git pull` if `package-lock.json` changed |
| `npm run build` | Check for TypeScript errors before pushing |

---

## XAMPP & MySQL troubleshooting

### phpMyAdmin: "connection refused" or "MySQL server has gone away"

**Cause:** XAMPP MySQL is not running, or a second MySQL (Windows service **MySQL80**) is conflicting.

**Fix:**

1. Press `Win + R` → type `services.msc` → Enter
2. Find **MySQL80** → right-click → **Stop**
3. In **XAMPP Control Panel** → click **Start** on **MySQL**
4. Open [http://localhost/phpmyadmin](http://localhost/phpmyadmin) — should load if MySQL is green

### `Access denied for user 'root'@'localhost'`

**Cause:** Wrong `DB_PASSWORD` or wrong `DB_PORT` in `.env`.

**Fix:**

1. Confirm XAMPP MySQL is running (green in XAMPP)
2. Set `.env` to port **3307** and empty password (see above)
3. Run `php artisan config:clear`
4. Try `php artisan migrate` again

### `The database 'mission_lokal' does not exist`

**Fix:** When migrate asks **"Would you like to create it?"** → type **`yes`**.

Or create manually in phpMyAdmin → SQL tab:

```sql
CREATE DATABASE mission_lokal CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

### `Nothing to migrate`

**This is OK** — tables already exist. Run:

```bash
php artisan db:seed
```

### `Vite manifest not found` / blank page / no styles

**Cause:** `npm run dev` is not running.

**Fix:** Open a second terminal and run `npm run dev`.

### `403 Forbidden` after login

**Cause:** Logged-in user hit a route for another role (e.g. admin on `/feed`).

**Fix:** Log out and sign in again. Admins and personnel should use `/admin-personnel/login`.

| Role | Login | Home |
|------|-------|------|
| Admin | `/admin-personnel/login` | `/admin` |
| Resident | `/login` | `/feed` |
| Personnel | `/admin-personnel/login` | `/personnel/missions` |

### `419 Page Expired` on login

**Fix:**

```bash
php artisan config:clear
```

Clear browser cookies, then try again. Make sure `APP_URL=http://localhost:8000` in `.env`.

### `composer install` is very slow

**Fix:** Enable PHP zip in `C:\xampp\php\php.ini`:

```ini
extension=zip
```

Restart terminal, then run `composer install` again.

### Port 8000 already in use

```bash
php artisan serve --port=8001
```

Then open `http://localhost:8001` instead.

---

## Common issues

### `Vite manifest not found`

Run `npm run dev` or `npm run build` in a second terminal.

### MySQL password (XAMPP)

If migration fails with `Access denied for user 'root'@'localhost'`, check `DB_PORT` and `DB_PASSWORD` in `.env`. **This project's XAMPP uses port `3307`.** See [Classmate quick start](#classmate-quick-start-copy-this-checklist) above.

Create the database manually if needed:

```sql
CREATE DATABASE mission_lokal CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Then run `php artisan migrate` and `php artisan db:seed`.

### `419 Page Expired` on login

Clear browser cookies, run `php artisan config:clear`, ensure `APP_URL` matches how you access the site.

### `npm run build` TypeScript errors

Fix types in `resources/js/` before pushing. Do not skip the build.

### Port 8000 already in use

```bash
php artisan serve --port=8001
```

Update `APP_URL` in `.env` if needed.

---

## Who to ask

| Topic | Reference |
|-------|-----------|
| Requirements & flows | [BLUEPRINT.md](./BLUEPRINT.md) |
| Database tables | [DATABASE.md](./DATABASE.md) |
| What to build next | [TASKS.md](./TASKS.md) |
| Tech stack overview | [README.md](../README.md) |

---

## Security reminders

- Never commit `.env` or real credentials
- Never commit government ID images or real resident PII
- Use demo data from seeders for local development
- Private concerns (VAWC, domestic) must never appear on the public feed

---

*Last updated: project bootstrap — foundation, auth, seed data, stub pages.*
