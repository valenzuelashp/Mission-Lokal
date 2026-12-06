# Mission-Lokal System Audit

**Audit date:** 2026-12-07  
**Scope:** Current repository working tree, including its pre-existing uncommitted changes.  
**Method:** Route and Inertia-target inventory, source/configuration review, targeted runtime check, unit/feature/frontend tests, TypeScript check, and production asset build.

**Finding baseline:** The evidence below describes the checkout before remediation began. See [Remediation follow-up](#remediation-follow-up) for the current worktree state and validation.

## Executive summary

The audit found a high-priority repository privacy risk, unsafe seeded credentials reachable through setup scripts, a production-default SMS stub that reports success, and several unbounded/N+1 query paths. One PHP feature test fails: Filipino mission-reminder SMS is still generated in English. A public appeal endpoint is CSRF-exempt and has no visible rate limit. There are also demo-data fallbacks in production pages, stale route/documentation references, and a deployment-dependent scheduler requirement.

**Highest priority:** immediately review the tracked files under `storage/app/private/` and `storage/framework/sessions/`. `git ls-files` reports 98 tracked private-storage files (88 under `government_ids`; 50 use ordinary image extensions rather than `.enc`) and five tracked session blobs. File contents were not opened, so whether any are real-person data is unverified; their locations and tracking status are confirmed. The current `.gitignore` does not exclude these directories.

The worktree was already substantially modified before this audit. At audit start, no application source changes had been made; subsequent remediation is recorded below.

## Findings

### A-01 — Tracked private media and session artifacts

**Severity: High — contents/real-person status unverified; tracking confirmed**

- [`../.gitignore`](../.gitignore) omits `storage/app/private/` and `storage/framework/sessions/`.
- The current Git index contains private media, including government-ID and concern/proof paths. It also contains five session files. The working tree additionally has untracked private uploads and session files.
- Because these paths are version-controlled, their contents are present in repository history and available to repository clones. Government-ID image paths and session blobs may contain highly sensitive identity data or session material. Their contents were deliberately not inspected.

**Remediation:** determine whether each tracked item is synthetic test material or real user data. Remove runtime uploads and sessions from version control, add narrowly scoped ignore rules, and keep only clearly synthetic fixtures in a dedicated test-fixture location. If any tracked contents are real or secrets, treat them as exposed: purge them from repository history and assess session/token revocation and credential rotation. Consider `APP_KEY` rotation only with a data-recovery/re-encryption plan.

### A-02 — Setup scripts force-seed known privileged/demo credentials

**Severity: High — exposure occurs if setup is run against a production database**

- [`../database/seeders/DatabaseSeeder.php`](../database/seeders/DatabaseSeeder.php#L14) runs `SuperAdminSeeder` and `ComprehensiveSystemSeeder`.
- [`../database/seeders/SuperAdminSeeder.php`](../database/seeders/SuperAdminSeeder.php#L14) uses `updateOrCreate` to provision an active super-admin with a source-controlled password and no forced password-change flag. Re-running the seeder resets that account to the known password.
- [`../database/seeders/ComprehensiveSystemSeeder.php`](../database/seeders/ComprehensiveSystemSeeder.php#L203) and its personnel/resident records also set shared, source-controlled passwords.
- Both setup scripts execute `php artisan db:seed --force` with no `APP_ENV` guard: [`../scripts/setup.ps1`](../scripts/setup.ps1#L57), [`../scripts/setup.sh`](../scripts/setup.sh#L48). They also copy `.env.example` when `.env` is absent.

The seeder uses mostly upsert-style operations, so idempotency is not the main concern; the unsafe credentials and unguarded force-seeding path are. Composer’s post-create script does not seed, but the setup scripts do.

**Remediation:** make demo seeding explicitly local/testing-only and fail closed in production; do not provision a production super-admin with a fixed password. Generate a one-time credential from a secure provisioning flow, require a password change, and make setup scripts refuse destructive/seed operations when `APP_ENV=production`.

### A-03 — SMS log driver silently reports successful delivery

**Severity: High — conditional on the production environment leaving the driver unset or at its sample default**

- [`../config/services.php`](../config/services.php#L18) defaults `SMS_DRIVER` to `log`; [`.env.example`](../.env.example#L33) explicitly selects it.
- [`../app/Services/Sms/LogSmsGateway.php`](../app/Services/Sms/LogSmsGateway.php#L9) writes the recipient and message to application logs, then returns `true`.
- [`../app/Jobs/SendMissionAssignmentSms.php`](../app/Jobs/SendMissionAssignmentSms.php#L103) records `sms_sent_at` after any `true` result. The application can therefore record a message as sent when no SMS provider delivered it. Logs may also retain contact details and incident text.
- No production SMS-driver instruction was found in the setup guides; the email log-driver warning does not cover SMS.

**Remediation:** reject the log driver in production or make it return an explicit simulated/not-delivered result. Do not set `sms_sent_at` for simulated sends. Require a real provider configuration and expose delivery status/errors to operators without logging full message bodies or recipient numbers.

### A-04 — Public suspension appeal is CSRF-exempt and unthrottled

**Severity: Medium**

- [`../bootstrap/app.php`](../bootstrap/app.php#L45) exempts `node-suspended/appeal` from CSRF validation.
- [`../routes/web.php`](../routes/web.php#L174) registers the public POST without a `throttle` middleware.
- [`../app/Http/Controllers/SuperAdmin/BarangayManagementController.php`](../app/Http/Controllers/SuperAdmin/BarangayManagementController.php#L139) validates the fields and inserts a new pending appeal on each request; no deduplication or abuse-control is visible in this handler.

This permits automated or cross-site submission attempts to create appeal records. The request validation is useful, but does not limit request volume.

**Remediation:** apply an IP-based rate limit, add duplicate/pending-appeal controls, and use an abuse-resistant verification measure appropriate for this public form. Keep CSRF disabled only if the endpoint’s intended public/session model requires it.

### A-05 — UI components can substitute demo records for missing server props

**Severity: Medium — fail-open fallback confirmed; normal controller responses generally supply the props**

Several production page components accept partial props and silently fall back to hard-coded arrays without an environment guard:

- [`../resources/js/Pages/Admin/Missions/Index.tsx`](../resources/js/Pages/Admin/Missions/Index.tsx#L39) and [`../resources/js/Pages/Admin/Map.tsx`](../resources/js/Pages/Admin/Map.tsx#L10) substitute demo missions, pins, and hotspots.
- [`../resources/js/Pages/Admin/Residents/Index.tsx`](../resources/js/Pages/Admin/Residents/Index.tsx#L23) and [`../resources/js/Pages/Admin/Residents/Show.tsx`](../resources/js/Pages/Admin/Residents/Show.tsx#L29) substitute demo resident records; the detail page falls back to the first demo resident even when the requested ID is not a demo ID.
- [`../resources/js/Pages/Personnel/Missions/Show.tsx`](../resources/js/Pages/Personnel/Missions/Show.tsx#L28) and [`../resources/js/Pages/Personnel/Missions/Proof.tsx`](../resources/js/Pages/Personnel/Missions/Proof.tsx#L29) substitute the first demo mission.
- [`../resources/js/Pages/Resident/Blotter/Form.tsx`](../resources/js/Pages/Resident/Blotter/Form.tsx#L30) displays a seeded demo name as the resident’s disabled profile name. The submit transform omits this field and the controller uses the authenticated user ID, so incorrect persistence was **not** confirmed.

If a controller response regresses or omits data, these pages can display fictional records as real and offer actions against synthetic IDs.

**Remediation:** require server props for production routes and render explicit empty/error states. If demos are still useful for design previews, gate them behind a test/development-only flag that cannot be enabled in production.

### A-06 — Mission ACK escalation has conflicting policies and an unbounded nested query

**Severity: Medium**

- [`../routes/console.php`](../routes/console.php#L16) schedules `missions:check-unacknowledged` every minute; the command uses each barangay’s configured timeout and active assignment timestamps ([`../app/Console/Commands/CheckUnacknowledgedMissions.php`](../app/Console/Commands/CheckUnacknowledgedMissions.php#L37)).
- The same schedule file adds a second hourly closure at [`../routes/console.php`](../routes/console.php#L21) that hard-codes four hours, compares against mission `created_at`, and loads all matching missions with `get()` ([lines 24–28]). It can escalate earlier than a configured longer timeout or immediately after a later reassignment.
- That closure queries admins separately for every escalated mission ([`../routes/console.php`](../routes/console.php#L37)), creating a per-mission query pattern. It also writes notifications independently of the lifecycle service used by the command.

**Remediation:** remove the duplicate closure and use one source of truth for timeout semantics, based on the active assignment and barangay setting. Process candidates in bounded chunks and batch admin notification recipients.

### A-07 — Admin map performs an N+1 query and loads every located concern

**Severity: Medium; performance impact grows with record volume**

[`../app/Http/Controllers/Admin/MapController.php`](../app/Http/Controllers/Admin/MapController.php#L19) fetches every located concern for the barangay, then performs an additional active-mission query inside the per-concern mapping callback ([line 33]). This is one mission query per map pin, in addition to the unbounded concern payload.

**Remediation:** replace the loop query with a relation existence/subquery or a single batched active-mission lookup. Bound the map response by viewport/date/filter and return only fields needed by the map.

### A-08 — Admin list pages load full datasets into memory and response payloads

**Severity: Medium; scaling risk**

- Admin mission queue loads concerns and related mission data with unbounded `get()` calls: [`../app/Http/Controllers/Admin/MissionController.php`](../app/Http/Controllers/Admin/MissionController.php#L40) and [line 51].
- Resident administration loads every matching resident with profile/count data: [`../app/Http/Controllers/Admin/ResidentController.php`](../app/Http/Controllers/Admin/ResidentController.php#L114) and [line 128].

This increases database work, PHP memory, response size, and client-side filtering/sorting as the barangay’s records grow.

**Remediation:** paginate or cursor-page list data, move search/filter/sort to SQL, and compute summary counts with aggregate queries. Preserve stable ordering and test page boundaries.

### A-09 — Filipino mission-reminder SMS localization is broken

**Severity: Medium — confirmed failing test**

`SendMissionAssignmentSms` constructs English-only strings at [`../app/Jobs/SendMissionAssignmentSms.php`](../app/Jobs/SendMissionAssignmentSms.php#L80) and [lines 84–91]. The feature test expects Filipino labels at [`../tests/Feature/MissionAcknowledgementSmsReminderTest.php`](../tests/Feature/MissionAcknowledgementSmsReminderTest.php#L178), but the generated message does not contain them.

**Remediation:** resolve SMS copy using the recipient’s saved locale and add assertions for the private-message branch and fallback locale.

### A-10 — Development defaults can become unsafe if copied into production

**Severity: Medium — deployment-dependent**

[`.env.example`](../.env.example#L2) sets `APP_ENV=local` and [`APP_DEBUG=true`](../.env.example#L4). Setup scripts copy this file without a production-mode guard. If a deployment copies the example and changes only database values, detailed exception output may be enabled. The same template selects the log SMS driver (A-03).

**Remediation:** add a production setup/deployment checklist that explicitly requires `APP_ENV=production`, `APP_DEBUG=false`, a unique secret key, real mail/SMS providers, and secure session/cache settings. A production deployment command should validate these values before serving traffic.

### A-11 — Scheduled jobs require an external scheduler not covered by setup instructions

**Severity: Medium — production runtime dependency not verified**

Recurring mission reminders, ACK escalation, overdue checks, and monthly XP reset are defined in [`../routes/console.php`](../routes/console.php#L16). The setup and team guides document a queue worker but no `schedule:run` cron entry or `schedule:work` process. No deployment manifest was found in this checkout to establish that a host supplies the scheduler.

**Remediation:** document/configure a production scheduler (for example, `php artisan schedule:run` every minute) and monitor scheduler/queue health. If the deployment platform already provides this, record that dependency explicitly.

### A-12 — Demo login instructions do not match seeded accounts or registered paths

**Severity: Low**

The quick-start table lists legacy demo IDs and `/personnel/login` ([`../README.md`](../README.md#L138)); the setup scripts repeat that path ([`../scripts/setup.ps1`](../scripts/setup.ps1#L75)). The actual personnel login route is `/admin-personnel/login` ([`../routes/web.php`](../routes/web.php#L204)), and the seeders provision differently named account IDs ([`../database/seeders/ComprehensiveSystemSeeder.php`](../database/seeders/ComprehensiveSystemSeeder.php#L203)). The documented personnel route is not registered, and the listed IDs do not match the visible seeded IDs.

**Remediation:** align the quick-start table, setup-script output, team guide, and seed records; smoke-test every documented demo login after a clean local seed.

### A-13 — Orphaned frontend demo/auth code contains a nonexistent named route

**Severity: Low — stale code; no active user-flow break confirmed**

- [`../resources/js/Pages/Auth/VerifyOtp.tsx`](../resources/js/Pages/Auth/VerifyOtp.tsx#L18) calls `password.otp.verify`, which is not registered. The page has no `Inertia::render` reference; the active forgot-password controller renders `Auth/ForgotPassword`.
- [`../app/Support/DemoConcerns.php`](../app/Support/DemoConcerns.php#L5) and [`../app/Support/DemoPersonnelMissions.php`](../app/Support/DemoPersonnelMissions.php#L7) have no references in application/tests; current frontend demo data is maintained separately.

**Remediation:** remove these unused artifacts or reconnect them to an explicitly supported route/test path. Do not add a route solely to preserve dead code without validating an intended flow.

### A-14 — Production frontend chunks are large

**Severity: Medium — performance risk; no production latency measurement**

The successful Vite build emitted 205 JS/CSS assets totaling about **2.67 MiB raw / 838 KiB gzip**. The app entry was **604 KiB raw / 196 KiB gzip**; the Analytics route chunk was **434 KiB / 124 KiB gzip**; the PDF download chunk was **358 KiB / 105 KiB gzip**. Page modules are dynamically split, so not every chunk loads on every navigation, but the entry and heavier routes still impose parse/transfer cost.

**Remediation:** profile real route waterfalls and interaction latency. Load PDF.js only when a PDF action is used, keep chart/map code out of the initial shell, and use route-level/lazy component boundaries where they reduce actual first-load payload. Re-measure compressed transfer and main-thread parse time after changes.

### A-15 — Test coverage is strong at PHP feature level but lacks browser end-to-end coverage

**Severity: Low to Medium**

The package exposes only two Node test scripts ([`../package.json`](../package.json#L5)); no browser automation/E2E runner is configured. PHP feature tests cover many isolated backend behaviors, but a browser-level path through registration/verification, concern submission → mission assignment → proof → admin verification, session security, and offline behavior was not verified. Also, README describes `npm run build` as type-checking, but its script invokes Vite only; TypeScript checking must be run separately.

**Remediation:** add a small, reliable E2E smoke suite for the critical cross-layer journeys and make the CI/build gate explicitly run `tsc --noEmit` plus frontend tests. Add an automated unknown-route and malformed-resource-parameter test.

## Remediation follow-up

The following changes were made after the baseline audit. Pre-existing unrelated edits in the worktree were preserved.

| Finding | Current status |
|---|---|
| A-01 | **Partially remediated.** Private uploads, session blobs, and generated testing-disk files were added to `.gitignore` and removed from the Git index. Local private media was preserved. Existing repository history was not rewritten, and file contents remain uninspected; any real user data already committed may still be recoverable from earlier commits. |
| A-02 | **Remediated for production paths.** `DatabaseSeeder`, `SuperAdminSeeder`, and `ComprehensiveSystemSeeder` now reject production. Both setup scripts refuse a production environment and no longer force the seed command. Fixed demo passwords remain intentionally available only to local sample seed data. |
| A-03 | **Remediated.** Production boot requires the configured IPROG driver and token; direct use of the log SMS gateway also fails in production. In development it logs only a generic simulation notice and returns `false`, so `sms_sent_at` is not set for a simulated delivery. |
| A-04 | **Partially remediated.** The public suspension appeal now has an IP-based `throttle:5,1` limit. CSRF remains exempt for the public form, and pending-appeal deduplication/anti-abuse verification remains unimplemented. |
| A-05 | **Remediated for identified paths.** Admin/personnel pages no longer render demo records when server props are missing; resident announcement demo behavior and the demo-data modules were removed. Lists use empty data when props are optional, while detail props are required and database lookups return 404 for missing records. |
| A-06 | **Partially remediated.** The conflicting hard-coded four-hour scheduler closure was removed. The remaining escalation command now processes 500 missions per chunk and loads settings per chunk. Admin-notification recipient work still occurs per escalated mission. |
| A-07 | **Partially remediated.** Active missions are joined through one grouped subquery instead of querying once per concern. The map still loads all located concerns for the barangay; viewport or paginated loading remains necessary at scale. |
| A-08 | **Open.** Admin mission and resident lists still return full data sets. Correct pagination needs coordinated changes to server-side filters, counts, and the current client-side table behavior. |
| A-09 | **Remediated.** SMS copy now uses the recipient’s saved English/Filipino locale, with English fallback. The focused feature test passes. |
| A-10 | **Partially remediated.** Production bootstrap rejects `APP_DEBUG=true` (disabling debug before the controlled failure) and the log SMS driver. Development setup scripts refuse production. Deployment secrets/session/cache configuration still requires environment-specific review. |
| A-11 | **Documented, deployment unverified.** Local setup now starts `schedule:work`; the team guide documents a production `schedule:run` cron entry and supervised queue worker. No live deployment was available to verify either service. |
| A-12 | **Remediated.** README, team guide, and setup output now use seeded account IDs and the registered `/admin-personnel/login` route. |
| A-13 | **Remediated.** The unused `VerifyOtp` page and unreferenced PHP demo support classes were removed. |
| A-14 | **Open.** Production build still warns about chunks over 500 KiB; the app, analytics, and PDF chunks remain large. |
| A-15 | **Partially remediated.** `npm test` now runs both existing frontend suites, and `npm run build` type-checks before bundling. Browser E2E coverage and exhaustive malformed-parameter tests remain absent. |

### Post-change validation

- **PHPUnit:** 371 tests passed, 2,061 assertions.
- **Frontend tests:** 20 passed through the new `npm test` aggregate.
- **TypeScript and production build:** `npm run build` passed; TypeScript is now part of that command. Vite still warns about chunks larger than 500 KiB (app: 618.50 KiB raw / 201.38 KiB gzip; Analytics: 443.85 KiB / 127.19 KiB; PDF download: 366.10 KiB / 108.45 KiB).
- **Scheduler inventory:** `schedule:list` shows the single configured ACK escalation command, assignment reminders, overdue checks, and monthly reset; the conflicting closure is gone.
- **Privacy tracking:** the Git index no longer contains files under `storage/app/private/` or `storage/framework/testing/`; only `.gitkeep` remains under the sessions path. A representative private file remained on disk after being untracked.
- **Diff hygiene:** `git diff --check` passed.

The history purge, real-user-data determination, host scheduler, SMS provider credentials/delivery, pagination design, browser-level journeys, and real-world performance remain environment-dependent and unverified.

## Verified behavior and validation

- **Unknown route:** with `APP_ENV=production` and `APP_DEBUG=false`, a request to an unmatched path returned a controlled JSON **404** (`{"message":"The route ... could not be found."}`). No explicit `Route::fallback()` exists; Laravel’s normal exception handling supplies this response. This confirms the tested unmatched API-style path, not every malformed parameter or route.
- **Inertia component inventory:** 90 literal `Inertia::render` targets were checked; no missing page component was found.
- **Frontend route-name scan:** 22 literal `route(...)` references were found; the single missing name is in the orphaned `VerifyOtp.tsx` component above.
- **Baseline PHPUnit:** 362 tests, 2,047 assertions; the Filipino localization failure was fixed and is included in the post-change run above.
- **Baseline frontend Node tests:** 20 passed across the two original suites; `npm test` now aggregates them.
- **TypeScript and production asset build:** passed in the baseline and post-change runs; post-change sizes are reported above.
- No production database, deployment environment, live provider, or shared browser session was available. Therefore real-world latency, scheduler uptime, provider delivery, and the contents of tracked private files remain unverified.
