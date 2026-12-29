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
| A-01 | **Local history remediated; external exposure response remains open.** Private uploads and sessions are ignored and absent from all rewritten local refs; unreachable Git objects were pruned. Their contents remain uninspected and must be treated as potentially sensitive. The GitHub remote and other clones were not rewritten; coordinate repository-wide history cleanup before treating this as push-ready. Assess session/token revocation if the historical blobs may have been real. |
| A-02 | **Remediated for production paths.** `DatabaseSeeder`, `SuperAdminSeeder`, and `ComprehensiveSystemSeeder` now reject production. Both setup scripts refuse a production environment and no longer force the seed command. Fixed demo passwords remain intentionally available only to local sample seed data. |
| A-03 | **Remediated.** Production boot requires the configured IPROG driver and token; direct use of the log SMS gateway also fails in production. In development it logs only a generic simulation notice and returns `false`, so `sms_sent_at` is not set for a simulated delivery. |
| A-04 | **Partially remediated.** The public suspension appeal now has an IP-based `throttle:5,1` limit. CSRF remains exempt for the public form, and pending-appeal deduplication/anti-abuse verification remains unimplemented. |
| A-05 | **Remediated for identified paths.** Admin/personnel pages no longer render demo records when server props are missing; resident announcement demo behavior and the demo-data modules were removed. Lists use empty data when props are optional, while detail props are required and database lookups return 404 for missing records. |
| A-06 | **Remediated.** The conflicting hard-coded four-hour scheduler closure was removed. Escalations process in 500-record chunks, and notification recipients are grouped into one bounded admin notification payload per barangay chunk instead of repeated recipient work per mission. |
| A-07 | **Remediated for bounded loading.** Active missions use one grouped subquery. The map now accepts date/severity/status limits and caps concern and hotspot payloads at 500/250 records, with stable query ordering. Viewport-based spatial bounding remains optional for very large barangays. |
| A-08 | **Remediated.** Admin mission, resident, report, personnel, attendance, and notification lists now paginate or cap server-side; search/filter/sort/counts use database queries where present, and stable tie-break ordering is enforced with record IDs. |
| A-09 | **Remediated.** SMS copy now uses the recipient’s saved English/Filipino locale, with English fallback. The focused feature test passes. |
| A-10 | **Partially remediated.** Production bootstrap rejects `APP_DEBUG=true` (disabling debug before the controlled failure) and the log SMS driver. Development setup scripts refuse production. Deployment secrets/session/cache configuration still requires environment-specific review. |
| A-11 | **Partially remediated.** Local setup starts `schedule:work`; production docs require `schedule:run` and a supervised queue worker. `app:operations-status`, `/admin/operations-status`, and production preflight now expose database/queue/failed-job/SMS/storage checks. Live host process health remains deployment-unverified. |
| A-12 | **Remediated.** README, team guide, and setup output now use seeded account IDs and the registered `/admin-personnel/login` route. |
| A-13 | **Remediated.** The unused `VerifyOtp` page and unreferenced PHP demo support classes were removed. |
| A-14 | **Partially remediated.** PDF tooling is dynamically imported only for PNG export and route chunks remain split. The explicit React/chart/map/UI chunk rules were removed; the latest build emits an app entry of about 625 KiB raw / 203 KiB gzip and reports a chunk-over-500-KiB warning. Real route-loading latency remains deployment-unverified. |
| A-15 | **Partially remediated.** PHP, frontend, type-check, and build checks run in `.github/workflows/ci.yml`. Playwright and the browser smoke job were removed, so browser-level flows are not currently automated. Seeded live cross-role credentials remain environment-provided. |

### Re-verification status summary

- **Remediated:** A-02, A-03, A-05, A-06, A-07, A-08, A-09, A-12, and A-13.
- **Partially remediated:** A-01, A-04, A-10, A-11, A-14, and A-15.
- **Accepted or deployment-only work:** private-file history removal and real-data classification, public appeal anti-bot verification, live scheduler/queue/SMS monitoring, secret/session/cache deployment review, real route latency, and live rollback evidence.

### 2026-12-27 scaling re-verification

- **Remediation date:** 2026-12-27.
- **Re-verification date:** 2026-12-27.
- **Pagination:** resident and mission queues now use 10–100 result page sizes, database search/filter/sort, aggregate counts, and stable `id` tie-breaks.
- **Map bounds:** concern responses are capped and support date/severity/status filters; active-mission lookup remains batched through one grouped subquery.
- **Unbounded-list audit:** notification, report, personnel, and attendance pages use pagination or bounded records; resident CSV imports are streamed and capped at 1,000 records.
- **Monitoring:** production preflight validates database/queue/failed-job/SMS settings; operations status reports queued/failed jobs, SMS-sent assignments, and private storage availability.
- **Browser coverage:** Playwright smoke tests were previously added but are no longer part of the current repository or CI; browser-level flows require manual verification.
- **Production bundle:** The latest local build succeeds, but its app entry is about 625 KiB raw / 203 KiB gzip and Vite reports a chunk-over-500-KiB warning after explicit dependency chunking was removed.
- **CI:** The current `.github/workflows/ci.yml` runs PHP tests, frontend Node tests, TypeScript checking, and the production build. It does not run database migrations or browser E2E tests.
- **Adversarial re-verification:** public registration has rate limiting; government-ID responses have no-store, no-cache, no-sniff, frame, and referrer protections; private-media streaming retains authorization checks and legacy-path compatibility; JPEG/PNG metadata and WebP EXIF stripping are implemented, but WebP XMP metadata is not removed; 0,0 coordinates are rejected; public appeal submissions include honeypot and submission-timing controls; unsafe pagination HTML interpolation was removed.
- **Legacy private-media normalization:** migration `2026_12_27_000002_normalize_private_media_paths` ran locally and copied legacy `private/concerns/...` and `private/proofs/...` files into canonical `concerns/...` and `proofs/...` locations. Original legacy files were preserved. Database keys for matching concern/proof media records are updated only when a canonical copy exists.
- **Public-storage audit:** live announcement references use `announcements/`; live concern and proof media references use private canonical keys; no live profile-photo database key was found. However, 95 tracked files under `storage/app/public/` were removed from the repository. Verify production backups and database references before deploying; deletion from Git does not establish that these files are unused or remove them from Git history. Missing announcement cover files now resolve to `null` instead of a broken `/storage` URL.
- **Operations status:** `app:operations-status` reports healthy database, zero queued jobs, zero failed jobs, and private storage availability in the local environment.
- **Verification:** the resident pagination/search feature test and personnel map feature tests passed; the frontend type-check passed and the Vite production build completed.
- **Test-fixture correction:** the unsupported-location registration feature test was corrected to apply location overrides last and now passes. The controller also rejects an inactive/unavailable barangay when JSON submission is used.
- **Remaining risk acceptance:** host/SMS/queue/scheduler monitoring and live browser payload measurements require deployment-owner acceptance and are not claimed remediated from a local test run.

### Post-change validation

- **PHPUnit:** full fresh run passed: 408 tests, 2,375 assertions.
- **Frontend tests:** all 61 tests across eight frontend test files passed with Node's test discovery.
- **TypeScript and production build:** `npm run build` passed. The app entry is about 625 KiB raw / 203 KiB gzip, and Vite reports a chunk-over-500-KiB warning after explicit dependency chunking was removed.
- **Route inventory:** `php artisan route:list --json` registered 231 application routes.
- **Scheduler inventory:** the conflicting hard-coded closure is gone.
- **Privacy tracking:** the Git index no longer contains files under `storage/app/private/` or `storage/framework/testing/`; only `.gitkeep` remains under the sessions path. A representative private file remained on disk after being untracked.
- **Storage structure:** canonical government-ID writes use `government_ids/`; private-media reads support both canonical and legacy `private/concerns|private/proofs` paths. Existing files are preserved; public upload runtime files are no longer tracked.
- **Diff hygiene:** `git diff --check` passed.

The history purge, real-user-data determination, host scheduler, SMS provider credentials/delivery, live browser cross-role journeys, and real-world performance remain environment-dependent and unverified. CI workflow execution itself is now configured but will remain GitHub-host execution evidence, not local-only evidence.

### 2026-12-29 resident credential hardening

- New and existing resident accounts with email must verify the address by OTP before a portal session is granted. Accounts without a real email remain inactive until staff adds one.
- Newly issued temporary passwords, detected legacy account-ID/surname passwords, and the literal default password `password` require a server-enforced password change. Dismissing the optional password prompt cannot bypass this requirement.
- The approved `ID!Surname` temporary-password format remains in use as requested; the forced password change and email OTP are required safeguards, not a claim that the temporary password itself is unpredictable.
- Resident CSV imports no longer create synthetic `@system.local` login addresses or overwrite existing account credentials/access state.
- Deployment consideration: apply the new email-verification migration and confirm mail delivery/contact data before rollout. Existing residents will need to verify their email on next sign-in.
- **Validation:** all 412 PHP tests (2,425 assertions), all 61 frontend tests, the TypeScript/production build, Pint, and `git diff --check` passed. No production migration, deployment, commit, or push was performed.

### 2026-12-29 storage and private-media hardening

- Encrypted government-ID writes now fail explicitly instead of returning a database path when storage rejects the write. Public barangay-signature uploads now pass through image metadata sanitization, check the storage result, and retain the previous signature if the new write fails.
- WebP XMP and EXIF chunks are removed; the sanitizer test verifies both metadata removal and the corrected RIFF size.
- The admin resident-document uploader was removed after confirming it wrote arbitrary files to public storage but had no model/table to persist or display the records.
- Private media remains served through authenticated, authorized application routes. The private local disk no longer enables Laravel's optional temporary-file serving. No Nginx/web-server configuration is present in the repository, so document-root and direct-URL blocking remain deployment checks in the production checklist.
- The owner confirmed the 95 removed public-storage files were synthetic/test-only and that production database references and backups were checked. The private-storage and session history was later purged from this local repository with `git-filter-repo`; its contents were not inspected, so it remains unclassified and is treated as potentially sensitive.
- **Validation:** all 414 PHP tests (2,434 assertions), all 61 frontend tests, TypeScript/production build, Pint, and `git diff --check` passed. No production migration, deployment, commit, or push was performed.

## Verified behavior and validation

- **Unknown route:** with `APP_ENV=production` and `APP_DEBUG=false`, a request to an unmatched path returned a controlled JSON **404** (`{"message":"The route ... could not be found."}`). No explicit `Route::fallback()` exists; Laravel’s normal exception handling supplies this response. This confirms the tested unmatched API-style path, not every malformed parameter or route.
- **Route inventory:** 233 registered routes were found in the latest local re-verification.
- **Page inventory:** 86 frontend page modules were found under `resources/js/Pages`.
- **Inertia component inventory:** no orphaned demo/auth component was found in the fresh file scan.
- **Frontend route-name scan:** no current orphaned named-route reference was found in active application files.
- **Earlier PHPUnit re-verification:** 408 tests / 2,375 assertions; the later Batch 4 run is recorded above.
- **Baseline frontend Node tests:** 20 passed across the two original suites; `npm test` now aggregates them.
- **TypeScript and production asset build:** passed in the baseline and post-change runs; post-change sizes are reported above.
- No production database, deployment environment, live provider, or shared browser session was available. Therefore real-world latency, scheduler uptime, provider delivery, and the contents of historical private files remain unverified.

### 2026-12-29 data correctness and configuration consistency

- Map totals and filter counts are computed over all matching located reports, independently of the bounded pin payload. The UI shows the total and warns when only the newest capped pins are displayed.
- Mission priority scores (severity, upvotes, and merged-report count) and report priority scores are applied in SQL before pagination. Report community-support sorting is server-side. Personnel active counts now include all matching filtered records, not only the current page.
- The privacy page now describes the actual Laravel AES-256-CBC application encryption before private-disk storage, and the English/Filipino copy and TypeScript contract match the configured cipher. This is not a claim of host-level disk encryption.
- Runtime database support is documented as MySQL 8.0; PostgreSQL/PostGIS references are explicitly identified as future blueprint design, not current runtime support. Setup docs now state that the local scripts do not create the configured database. The Windows script no longer disables Composer security blocking.
- Removed destructive `dropIfExists` calls from the `audit_logs` and `profile_edit_requests` create migrations. Focused regression tests verify that an existing table is not dropped. CI now has an isolated MySQL 8 service that runs the complete migration chain; that GitHub-hosted job has not yet run from this local session. The local MySQL listener was not used because its database ownership and contents are unknown.
- Follow-up to the post-rewrite test run: restored the expected first-time-jobseeker, barangay-ID, and working-permit catalog templates and request fields; expanded barangay-clearance fields; and made certificate rendering prefer submitted name/address details while falling back to profile values. A legacy clearance upgrades only when both its prior default wording and prior default field list are unchanged; customized wording or field lists remain intact. The tagged `ComprehensiveSystemSeeder` does not seed document templates; no template-related seeder changes were needed.
- The seeder review found one sample resident profile pointing to a nonexistent, unencrypted government-ID path; it now seeds that optional key as `null` rather than producing a broken private-media link. The seeder has seven email literals using public mail-provider domains plus phone/contact data for sample identities. Their synthetic status is unconfirmed; seeded residents also start without `email_verified_at`, so a non-log local mail configuration could send OTPs to those inboxes. Confirm they are controlled test identities or replace them with reserved test addresses and sandbox numbers before sharing or seeding with a real mail provider. No contact data was changed pending that confirmation. The seeder no longer sets the sample admin's `last_login_at` to `now()` on every run; any prior value already stored in a local database was not inspected or cleared.
- README, team-guide, and both setup-script outputs now explain resident first-login email OTP and forced password change, including where to find the code when using the example log mailer. The new request-form fields are still uniformly required text inputs; birthday, age, and phone values have no field-specific semantic validation, so staff review remains important before releasing certificates.
- The latest PWA build precaches 207 files totaling about 2.73 MiB. This may be intentional offline behavior, but should be measured on low-bandwidth/mobile deployments alongside the 625 KiB app-entry chunk.
- Before rewriting, all local refs contained 122 unique historical paths under `storage/app/private/` across 83 commits, and 153 unique paths under `storage/framework/sessions/` across 162 commits. No file contents were inspected. With the owner's approval, `git-filter-repo` removed both paths from all local refs and pruned unreachable objects; follow-up checks found zero matching commits or reachable path objects. Nine local branches were retained as rewritten branches. The `origin` remote configuration was restored, but the remote itself was not changed; coordinate a force-push/repository cleanup and notify collaborators before any push or fetch that could reintroduce the old history. No session/token revocation or credential rotation was performed.
- **Validation:** 422 PHP tests (2,467 assertions), 61 frontend tests, TypeScript/production build, targeted Pint checks, and `git diff --check` passed after the document catalog and seeder updates. The initial rerun's two document-catalog failures are resolved. Pint's check of the entire 1,074-line seeder reports line-ending/operator-spacing fixes; no broad reformat was applied. The build still reports the existing large-chunk warning (app entry about 625 KiB raw / 203 KiB gzip), and the PWA precaches about 2.73 MiB.
- No production migration, deployment, commit, push, mail-provider delivery test, or web-server private-path probe was performed.
