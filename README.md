# Mission-Lokal

Barangay concern and response management platform for residents, field personnel, and administrators. Residents report local issues, personnel carry out response missions, and admins oversee reports, verifications, and operations from a map-backed dashboard.

## Features

### Residents
- Public feed of barangay activity
- Submit and track concerns (with AI-assisted processing workflow)
- Take concern photos with a laptop webcam or the native camera on supported phones, or upload existing JPG/PNG/WebP images; preview, retake, and remove selections before submitting (up to four photos, 4 MB each). Live webcam access requires camera permission and HTTPS (localhost also works); the camera stops after capture, when closed, when leaving the tab, or when the session locks.
- File blotter reports
- Browse announcements and a document library
- Ask the Barangay Knowledge Assistant in English, Filipino, or Taglish, with published sources and clearly labeled general guidance
- Profile management, security settings, and ID verification onboarding

### Personnel
- Work from a department-wide mission queue, including missions assigned to teammates
- Acknowledge, update, and submit proof for missions assigned directly to the member
- Optionally record external-agency referrals with a required reason checklist and follow-up history
- Use department-specific portal branding for Traffic Management / Clearing, Environmental, Peace & Order, Utility & Infrastructure, Tambo Animal Response, or Maintenance
- Keep VAWC case details restricted to authorized Peace & Order VAW Desk and Lupon personnel and barangay admins
- In-app notifications

### Administrators
- Dashboard and live map of concerns
- Review reports, assign missions, and verify completions
- Manage resident verifications and profile edit requests
- Blotter, announcement, and library management
- Audit log and system settings

## Tech Stack

| Layer | Technologies |
|-------|--------------|
| Backend | PHP 8.2+, Laravel 11, Sanctum |
| Frontend | React 18, TypeScript, Inertia.js |
| Styling | Tailwind CSS, shadcn/ui conventions |
| Maps | Leaflet, react-leaflet, OpenStreetMap tiles |
| Build | Vite, laravel-vite-plugin |
| PWA | vite-plugin-pwa (offline-capable, installable) |

## User Roles

| Role | Access |
|------|--------|
| `resident` | Feed, concerns, blotter, library, announcements, profile |
| `personnel` | Department mission queue, read-only teammate mission detail, assigned mission actions, proof upload, notifications |
| `admin` | Full admin panel — reports, missions, residents, audit, settings |
| `super_admin` | Reserved for elevated system access |

Route access is enforced by the `role` middleware (`EnsureUserHasRole`).

Personnel accounts have a department and a role within that department. Admin dispatch assigns each mission to the department and eligible roles determined by its final category. Eligible department members can review the shared queue, while only directly assigned members can change status, checklist, or proof. VAWC cases remain private and are visible only to their reporter, barangay admins, and authorized Peace & Order VAW Desk or Lupon personnel.

After a private or sensitive concern is resolved and its mission is verified, the original reporter can see the personnel completion notes and verification date on the concern detail page. This private resolution update is not published to the resident community feed; authorized barangay staff retain access for case handling.

Mission checklists keep the saved AI/playbook-generated procedure and can also include additional actions entered by assigned personnel or an authorized administrator when barangay policy requires them. Added actions are labeled separately, may cite a policy or memo, and remain part of the checklist that must be completed before proof submission. They cannot be added while a mission is on review hold or after proof is submitted. The app records the author but does not validate the policy text; users should enter only approved, safe actions.

External-agency referrals are optional and are not triggered by a concern category alone. Recording one requires an authorized user to select at least one reason: the work is outside the assigned personnel's approved scope, agency authority or specialist equipment is required, or a safety escalation is needed. If none apply, the local mission continues without an agency referral. This checklist records a human decision; it does not verify individual certifications, make agency calls, or authorize specialized work. When capability or safety is uncertain, seek supervisor or qualified-responder guidance.

## Session security and concern triage

Apply migrations with `php artisan migrate` before serving the updated application. The November 28 security migration invalidates existing sessions and remember-me cookies; users sign in again and enroll a separate six-digit PIN using their current password. PINs are hashed, hidden from page props, and verified on the server with account-based attempt limits. A tab or window can be left for up to **two minutes** before a PIN is required; quick switches preserve the current form without locking. Returning within the grace period cancels the timer, including when another portal tab is active. Longer absences are checked on the server and on return even if the browser suspended background timers. The default is configured with `SESSION_PIN_LOCK_GRACE_SECONDS=120`. Manual locking remains immediate. Refresh open portal tabs after changing the lock behavior. A forgotten PIN can be reset using the account password from the lock screen.

Normal page navigation preserves the security boundary and checks session status in the background without displaying a checking screen. The mobile unlock screen provides six PIN slots, a numeric keypad, a show/hide control, and a delete key; keyboard entry and paste also work. Unlocking submits once when all six digits are entered; an incorrect PIN clears and masks the slots and restores input focus for the next attempt. Connection failures and rate limits never trigger automatic retries. PIN enrollment and password-based reset keep their standard input fields and explicit save action.

Only the latest successful login remains active. The server checks session ownership on every protected request. Connected browsers receive revocation through server-sent events; PHP's single-worker development server uses a three-second status heartbeat instead. Focus, reconnection, and page restoration also recheck the session. Production servers should permit streaming responses and disable proxy buffering for `/session/events` (the endpoint sends `X-Accel-Buffering: no`).

When a valid password is entered while an account already has an active login, the existing session is kept until the new sign-in is approved. A paired phone receives an operating-system Web Push notification; tapping it opens a page to approve or deny the browser and device. If push is not configured or cannot be delivered, the new browser receives a one-time email code instead. Approval completes the new login and revokes the previous browser; denial or timeout leaves the previous session intact. Users can pair and remove phones from **Profile → Security Settings → Trusted phone notifications**. Pairing requires the current six-digit PIN and uses a one-time QR code.

When Web Push is configured, a newly approved browser offers to become an additional trusted device after its PIN is unlocked. This is optional; declining does not change or remove any existing trusted devices.

To enable real phone notifications in deployment:

1. Serve the site over HTTPS and configure Web Push keys with `php artisan webpush:keys`. Keep the private key secret and stable; set `WEBPUSH_SUBJECT`, `WEBPUSH_PUBLIC_KEY`, and `WEBPUSH_PRIVATE_KEY` in the server environment.
2. Configure a real email delivery provider for fallback codes; the example `MAIL_MAILER=log` setting does not deliver email.
3. Run `php artisan migrate`, deploy the updated `public/sw.js` and frontend build, then pair the phone from the signed-in account. On iPhone, install the site to the Home Screen and enable notifications; push support depends on the iOS version.

Admins can review successful admin and department staff sign-ins within their barangay under **System → Login Activity**, filtered by account, role, and date. Residents can review only their own sign-ins under **Profile → Login Activity**, also linked from Security Settings. Resident records are excluded from the admin view. The database queue worker resolves public IPs through the HTTPS `ipwho.is` service, with caching and a short timeout, and discards provider responses that do not match the recorded IP. Locations are approximate, never GPS-derived; VPNs, mobile carrier gateways, and ISP routing can place an IP in a different area or country. Private IPs and lookup failures display **Unknown**. Login activity remains recorded even when location lookup is unavailable.

If the site is behind a reverse proxy or load balancer, set `TRUSTED_PROXIES` to its actual IP addresses or CIDR ranges so login logs use the client IP from `X-Forwarded-For`. Do not trust arbitrary proxies or use `*`; configure the proxy and origin firewall so only the known proxy can reach the app. Leave it blank for direct-to-app traffic. IP geolocation cannot guarantee a person's precise physical location.

The category catalog in [ConcernCategoryCode](app/Enums/ConcernCategoryCode.php) defines the nine accepted categories, descriptions, departments, and roles. Migrations preserve old category references while mapping existing concerns to the standardized catalog. Active missions move into the corresponding department queue without deleting assignment or proof history; changed routes carry an admin review note for existing assignees. Category realignment stores the resident's original choice and a short explanation. VAWC confidentiality is retained through later edits and reanalysis. Resident edits are allowed only before staff dispatch and increment the report revision so older queued analyses cannot overwrite the update.

Every submitted concern, including reports flagged as possible spam or an emergency, is recorded for admin review. AI provides analysis and recommendations only; it does not reject, dismiss, merge, or dispatch a concern. For an active emergency, residents are advised to contact **911, BFP, or PNP** immediately; this website is not an emergency-response service. Keep `php artisan queue:work database` running for AI analysis and login-location enrichment.

Mission proof requires photos and execution notes; work-site GPS is optional and the assigned mission location is used otherwise. Personnel can mention delayed work details in their notes. Uploads check the server directly, even if the browser reports limited connectivity. Unreachable uploads are saved on the device and retried while the proof page is open, on reconnection or return to the tab, and every 30 seconds. Photo validation and HTTP errors show the actual rejection reason instead of being treated as offline. Each mission accepts one completion proof: another device sees the existing completion, and its unsent draft is retained rather than uploaded again. Draft photos remain in that browser until its upload succeeds or the personnel deletes the draft.

The personnel member who submitted completion proof may correct its notes and textual work-location details while the mission is completed but not yet admin-verified. Submitted photos and GPS evidence stay unchanged. Every correction stores the previous and new text values, editor, and timestamp for administrator review. Verified reports are locked; personnel cannot alter checklist steps or mission status through report editing.

Mission assignments, concern submissions/edits, and other record changes require a live connection to the server; they are not queued or replayed offline. If connectivity drops or the server fails during a change, the app warns that the outcome may be unknown. Reconnect and check the current record before retrying, to avoid duplicate or stale actions. Personnel proof is the exception: its device draft is retained and can be retried from the proof page.

## Project Structure

```
app/
  Enums/              # UserRole, ConcernStatus, MissionStatus
  Http/
    Controllers/      # API and page controllers
    Middleware/       # Role-based access control
resources/
  js/
    Components/       # Shared UI (maps, etc.)
    Layouts/          # Resident, Personnel, Admin shells
    Pages/            # Inertia page components
    Types/            # Shared TypeScript types
  css/                # Tailwind entry
routes/
  web.php             # Resident and shared routes
  personnel.php       # Personnel portal
  admin.php           # Admin portal
```

## Prerequisites

- PHP 8.2 or higher with common extensions (`mbstring`, `openssl`, `pdo`, `tokenizer`, `xml`, `ctype`, `json`, `bcmath`)
- Composer
- Node.js 18+ and npm
- MySQL 8.0+ (PostgreSQL and other database engines are not currently supported)

## Quick start (new teammates)

**Prerequisites:** PHP 8.2+, Composer, Node 18+, MySQL 8.0+ with the `mission_lokal` database created. The setup scripts run migrations and local sample seeders but do not create the database. See [docs/TEAM_GUIDE.md](docs/TEAM_GUIDE.md) for full details.

```powershell
# Windows
.\scripts\setup.ps1
```

```bash
# macOS / Linux
chmod +x scripts/setup.sh && ./scripts/setup.sh
```

Then run four terminals: `php artisan serve`, `npm run dev`, `php artisan queue:work database`, and `php artisan schedule:work` → [http://localhost:8000](http://localhost:8000)

**Local development demo logins only** (password: `password`; sample seeders are blocked in production):

| Role | Account ID | URL |
|------|------------|-----|
| Admin | `TAMBO_ADM_0001` | `/admin-personnel/login` |
| Personnel | `TAMBO_PER_0001` | `/admin-personnel/login` |
| Resident | `TAMBO_RES_0001` | `/login` |

The seeded resident must verify an email OTP and change the initial password before using the portal. With the example `MAIL_MAILER=log` configuration, inspect `storage/logs/laravel.log` for the code; if you configure a real mail provider, use only a demo account whose inbox you control.

Department portal demos (all use password `password`):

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

## Getting Started (manual)

1. **Clone the repository**

   ```bash
   git clone <repository-url>
   cd mission-lokal
   ```

2. **Install dependencies**

   ```bash
   composer install
   npm install
   ```

3. **Configure the environment**

   ```bash
   cp .env.example .env
   php artisan key:generate
   ```

   Update `.env` with your database credentials:

   ```
   DB_DATABASE=mission_lokal
   DB_USERNAME=root
   DB_PASSWORD=
   ```

   Create the `mission_lokal` database in MySQL before running migrations; the setup scripts do not create it.

4. **Set up the database**

   ```bash
   php artisan migrate
   php artisan db:seed   # local development sample data only
   ```

5. **Run the development servers**

   In one terminal:

   ```bash
   php artisan serve
   ```

   In another:

   ```bash
   npm run dev
   ```

   In a third terminal, start the background queue worker:

   ```bash
   php artisan queue:work database
   ```

   Open [http://localhost:8000](http://localhost:8000).

## Scripts

| Command | Description |
|---------|-------------|
| `npm run dev` | Start Vite dev server with HMR |
| `npm run build` | Type-check and build production assets |
| `npm run preview` | Preview the production build |
| `php artisan serve` | Start the Laravel development server |
| `php artisan queue:work database` | Process queued AI triage and address geocoding jobs |

## Barangay Knowledge Assistant

The assistant prioritizes active Tambo Library entries and enabled document forms for the signed-in resident's barangay. Official facts appear as source excerpts; general guidance is labeled separately. Questions without matching records can still receive useful guidance or a clarification question.

Manage public knowledge through the existing admin library and document tools. Publish actual office schedules, service requirements, and current contact details there; the assistant does not invent missing local information. Document form fields are distinguished from supporting-document requirements.

Configure Gemini on the server:

```dotenv
GEMINI_API_KEY=your-server-side-key
GEMINI_CHAT_MODEL=gemini-3.1-pro-preview
GEMINI_CHAT_MAX_OUTPUT_TOKENS=4096
GEMINI_CHAT_TIMEOUT=20
```

Chat settings do not change the AI concern-analysis model. After changing cached deployment configuration, refresh Laravel's configuration cache through the normal deployment process.

Conversations use the existing server session, retain up to six exchanges, and expire after 30 minutes of inactivity. Residents can clear their conversation. Private records are not retrieved, and questions, provider response bodies, and credentials are excluded from chatbot diagnostic logs.

Published contact answers and limited general fallbacks remain available during AI failures. Empty retrieval is distinguished from database failure, quota limits, blocked output, incomplete generation, and invalid evidence. Check sanitized application logs when a service notice appears. For local development, ensure XAMPP MySQL is running on the configured database port.

Focused checks:

```shell
php vendor/bin/phpunit --filter "BarangayHelp|DocumentCatalogTest"
npm test
npm run typecheck
npm run build
```

## Domain Model (overview)

**Concern lifecycle:** `submitted` → `ai_processed` → `under_review` → `active` → `resolved` / `closed` (or `rejected` / `spam`)

**Mission lifecycle:** `assigned` → `acknowledged` → `in_progress` → `completed` → `verified` (or `cancelled`)

## PWA

The app is configured as a Progressive Web App with standalone display, auto-updating service worker, and cached library routes for offline access. Icons live under `public/icons/pwa/`.

## Documentation

| Document | Description |
| --- | --- |
| [docs/TEAM_GUIDE.md](docs/TEAM_GUIDE.md) | **Start here** — install, run, conventions, troubleshooting |
| [docs/TASKS.md](docs/TASKS.md) | Project task backlog and sprint plan |
| [docs/BLUEPRINT.md](docs/BLUEPRINT.md) | Full system blueprint — requirements, flows, API, MVP scope |
| [docs/DATABASE.md](docs/DATABASE.md) | Normalized MySQL schema — tables, keys, indexes |

## License

Research project — see repository owner for licensing terms.
