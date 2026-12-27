# Playwright E2E Smoke Tests

Install dependencies and Chromium:

```powershell
npm install
npx playwright install chromium
```

Run public smoke tests:

```powershell
npm run test:e2e
```

Authenticated tests require a running local seeded environment and credentials:

```text
E2E_RESIDENT_ACCOUNT_ID
E2E_RESIDENT_PASSWORD
E2E_ADMIN_ACCOUNT_ID
E2E_ADMIN_PASSWORD
E2E_PERSONNEL_ACCOUNT_ID
E2E_PERSONNEL_PASSWORD
```

Set `E2E_BASE_URL` when testing an already-running server instead of the Playwright-managed local Laravel/Vite servers.

Credential-dependent tests are skipped when credentials are absent. Seeded fixed passwords may trigger password-change/session-security flows; use dedicated test accounts that can complete those flows or update the smoke suite for the expected password prompt.
