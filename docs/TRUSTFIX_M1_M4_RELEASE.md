# TrustFix M1–M4 integration release candidate

Aggregates the staging-installed M1 0.1.1, M2 0.2.0 + 0.2.1,
M3 0.3.0 and M4 0.4.0 overlays. Not a production rollout.

## Scope
- M1: integrated native landing page, repair intent through login/registration,
  mobile styles and guarded job/estimate entry.
- M2: native appointment model, proposal/confirmation/revision, conflict
  protection, immediate-work records, calendar and manual ICS downloads;
  UI uses four main US zones.
- M3: independent feature-gated scoped partner API v2, idempotent requests,
  tenant-mapped appointment intents, pull events, WordPress reference plugin.
- M4: opt-in Google and Microsoft outbound calendar sync, encrypted OAuth
  credentials, private event mapping, bounded reconciliation and retry.
  No external authority to modify TrustFix appointments, no free/busy or
  bidirectional calendar edits. Existing exported events remain on disconnect.

## Verification and limitations
Staging installation, PHP lint, hash checks, additive migration SQL, route
registration and M4 disabled-worker/unauthenticated smoke check succeeded.
User reported new frontend, login, time zone patch, and admin integration UI
working. This is not evidence that all paths or all automated tests passed.
M3 WordPress end-to-end and M4 provider registrations, consent, token refresh,
real event mutations, retries/revocation, and cron are still acceptance gates.
Feature flags are off by default for new installs. Keep provider flags off
until their sandbox tests pass. Never enable Stripe/payment or existing
legacy partner settings as a side effect.

Staging cPanel-generated PHP handler is excluded from the repository; the
portable .htaccess preserves the M1 public-root routing/protection changes.
The November mobile stylesheet already existed in the audited Git baseline.
The optional M1 password-reset backend overlay was NOT deployed on staging
and is intentionally excluded.

## Developer setup
See [appointment API](api/appointments.md),
[v2 API](api/partner-v2.md), [OpenAPI](api/partner-v2.openapi.json),
[WordPress](integrations/wordpress.md), and
[calendar providers](calendar-providers.md).
Use only your deployment-specific secrets in the private environment.
New configuration switches: PARTNER_API_V2_ENABLED, CALENDAR_SYNC_ENABLED,
CALENDAR_GOOGLE_ENABLED, CALENDAR_MICROSOFT_ENABLED (all false by default).
OAuth callback must equal the configured HTTPS frontend origin plus
/calendar_connections.php. Do not publish credentials or set flags in Git.

Migrations (additive, execute in order only after database backup and
environment validation):
- 2026_12_19_120000_create_job_appointments_table.php
- 2026_12_19_130000_create_partner_v2_operations_table.php
- 2026_12_19_140000_create_calendar_connections_table.php
- 2026_12_19_140100_create_calendar_event_links_table.php

Verify pending/existing tables first; never rerun applied migrations or
drop existing scheduling/partner data. Preserve APP_KEY and private storage.
For M4 recurring sync configure a dedicated non-overlapping command:
`php artisan trustfix:calendar-sync --limit=1`, initially manual/sandbox only.
Do not enable a new global scheduler or execute unrelated maintenance tasks.

## Tests
PHP syntax lint on changed sources; standalone
`php tests/frontend/repair_intent_test.php`.
Run backend PHPUnit only against a separate disposable SQLite :memory:
test environment, with test APP_KEY/JWT_SECRET, isolated storage and no real
secrets or cached config. Never run RefreshDatabase against staging or production.
- CalendarSyncTest
- IntegratedSchedulingTest
- PartnerV2IntegrationTest
- Full regression suite

Review auth, booking concurrency, payment state guards, external calendar
privacy, disabled-feature behavior, WordPress member ownership and mobile UI.
Publish through a reviewed branch/PR; no automatic main merge or production
deployment from this release candidate.
