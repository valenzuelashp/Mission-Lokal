# Storage layout

This directory contains Laravel runtime state and application uploads.

## Canonical application paths

- `app/private/government_ids/` - encrypted resident government-ID files
- `app/private/concerns/` - private concern media
- `app/private/proofs/` - private mission proof media
- `app/public/` - intentionally public assets such as announcement images and profile photos
- `framework/sessions/` - PHP session files
- `framework/views/` - compiled Blade templates
- `framework/cache/` - framework cache data
- `framework/testing/` - test-only fake disk files
- `logs/` - application logs

## Legacy compatibility

Existing uploads may remain in legacy locations. Do not move or delete them while records may reference them.

- Government IDs stored under `app/private/government_ids/` are canonical. Legacy public folders are not accepted as government-ID sources.
- Older private media may use `private/concerns/...` or `private/proofs/...` storage keys. The private-media controller accepts both legacy and canonical disk paths.
- The normalization migration copies legacy `private/concerns/...` and `private/proofs/...` files to `concerns/...` and `proofs/...`, updates matching database keys, and never deletes original legacy files.
- Public concern/proof folders may contain old public uploads. Sensitive media is served through authorization checks and the private-media routes.

Runtime files, test files, logs, sessions, and generated framework caches should not be committed.
