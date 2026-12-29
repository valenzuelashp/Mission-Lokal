# Mission-Lokal Production Deployment Checklist

Run each item before initial deployment and for significant environment changes.

Status snapshot (2026-12-29): items checked below have repository or CI
implementation; environment-specific items remain unchecked until the deployment
host is configured and the checks are executed. The current workspace environment
is local, with debug mode enabled.

## Application environment

- [ ] Set `APP_ENV=production`.
- [ ] Set `APP_DEBUG=false`.
- [ ] Set `APP_URL` to the public HTTPS URL.
- [ ] Generate and securely store a unique `APP_KEY`.
- [ ] Back up the key securely; changing it later can affect encrypted data and sessions.

## Proxies, sessions, and cache

- [ ] Set `TRUSTED_PROXIES` only to actual trusted reverse-proxy IP addresses/CIDRs.
- [ ] Verify direct-to-app and reverse-proxy IP logging behavior.
- [ ] Choose and configure persistent session storage appropriate for the deployment.
- [ ] Configure and test the selected cache store.
- [ ] Configure queue storage and workers.

## Mail and SMS

- [ ] Replace `MAIL_MAILER=log` with a real mail provider.
- [ ] Test password, verification, and login-approval mail delivery.
- [ ] Ensure resident contact emails are valid and monitored; existing residents will need email OTP verification after the email-verification migration, and accounts without email cannot sign in until staff adds one.
- [ ] Set `SMS_DRIVER=iprog`.
- [ ] Configure `IPROG_API_TOKEN`.
- [ ] Test SMS delivery and failure reporting.

## Preflight

- [ ] Run `php artisan app:production-preflight`.
- [ ] Run migrations.
- [x] Confirm demo/sample seeders are not used in production. (Production and direct seeder guards block sample seeders.)
- [ ] Confirm queue workers are supervised.
- [ ] Confirm `php artisan schedule:run` is invoked at least every minute.
- [ ] Verify storage permissions and private-file paths.
- [ ] Set the web-server document root to the application `public/` directory; ensure no Nginx `alias`, symlink, or other mapping exposes `storage/app/private/`.
- [ ] Probe direct HTTP access to private government-ID, concern, and proof file paths; each must return 403/404. Access should use only the authorized application routes.
- [ ] Run application smoke tests and role-route authorization checks. (CI runs PHPUnit, frontend tests, and type/build checks; browser E2E tests are not currently automated.)

## Monitoring and rollback

- [ ] Configure application error monitoring/log retention.
- [ ] Monitor queue and scheduler health.
- [ ] Monitor failed jobs and SMS delivery failures.
- [x] Run `php artisan app:operations-status` and review the JSON/terminal health report. (The CLI health command is implemented.)
- [x] Monitor protected `/admin/operations-status` during deployment; `503` indicates failed jobs or degraded queue state. (The protected route returns `503` when failed jobs are present.)
- [ ] Document rollback and database backup procedures.
- [ ] Record the release commit/tag, database migration rollback plan, previous app artifact, and rollback owner.
- [ ] Execute `/up` and `/admin/operations-status` smoke probes after deployment.
- [ ] If rollback is needed: restore the previous app artifact, run the documented migration rollback or restore backup, rerun smoke tests, and verify private-media storage.
- [ ] Do not deploy until preflight and smoke tests pass.
