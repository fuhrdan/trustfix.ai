# TrustFix M6 — deployment parity and CI

## Environment contract

| | Staging | Production |
|---|---|---|
| Web | https://trustfix.lakehousesoftware.com | https://trustfixhome.com |
| Backend target | https://trustfix-stage-api.lakehousesoftware.com | https://api.trustfixhome.com (planned; verify before switching) |
| DB | lakehous_trustfix_stage | trustfix_production |
| Release root | ~/trustfix-staging/current | /srv/trustfix/current |
| PHP | 8.2 | 8.3 |

Never copy staging .env, database, private storage, session state, Stripe keys,
OAuth credentials, or config.local.php to production. Existing .env and storage
links must be preserved. The canonical backend template is backend/.env.example;
backend/env.example is the synchronized legacy copy. These are templates for
new installs, not migrations of existing environments. Preserve actual APP_KEY
and JWT_SECRET when rolling a new release: rotation can invalidate sessions and
encrypted records. Use host-specific cache prefixes, DBs, and cookies. Set
environment-specific APP_URL, TRUSTFIX_FRONTEND_URL, mail, queue, cache, and
database explicitly. Frontend login proxy secret TRUSTFIX_PROXY_SECRET (or
local PHP variable $trustfixProxySecret) must match backend LOGIN_SECURITY_PROXY_SECRET
if the signed context feature is used. Never commit those values.

Frontend config is separate from Laravel .env. It uses PHP getenv() or
untracked frontend/config.local.php (local overrides take precedence for API,
timeout, TLS verification, OIDC). Example for staging only:

    <?php
    $apiBase = 'https://trustfix-stage-api.lakehousesoftware.com/api';
    $apiTimeout = 75;
    $verifyApiSsl = true;
    $oidcBackendBase = 'https://trustfix-stage-api.lakehousesoftware.com';

Preserve existing local values rather than replacing the file. Production
should receive its explicit settings from the Nginx/PHP-FPM-managed environment.
Target API base after verification is https://api.trustfixhome.com/api.
Do not replace a working override prematurely. Never disable SSL verification.
The runtime legacy fallback stays unchanged in M6; removing it requires both
web environments to explicitly supply verified API bases. CLI and web runtime
environments can differ; a healthy legacy hostname may not be the VPS.

The audited canonical trustfix.php lacks env mapping for optional estimator
provider settings, even though the manager reads trustfix.estimator keys.
Do not suggest that unused AI env variables activate a provider; the rules
fallback remains available. Review external AI config separately.

## Code parity

Create a manifest from an approved exact Git commit:

    python3 tools/release_audit.py snapshot --repo /path/to/repository --commit EXACT_COMMIT --output /private/path/release.json
    python3 tools/release_audit.py verify --root /path/to/current --manifest /private/path/release.json

Only scoped app code, tracked static assets and composer inputs are compared.
Secrets, local config, storage, vendor, build caches, backups, public job uploads
and hidden runtime files are excluded. Unexpected source files in selected code
directories are listed by name only, not opened. This is not a complete security
scan. Known production hotfix paths are marked REVIEW_OVERRIDE, not approved.
Exit 0 = scoped parity, 1 = differences require review, 2 = audit error.
Record commit and disposition of every override; do not copy a live tree into Git.

CLI configuration diagnostic:

    php tools/inspect_runtime.php --root /path/to/current --profile staging

Production uses the production profile. It loads Laravel config and resolves
trusted local frontend config in the CLI. Prints fixed labels and flag states
only. No DB queries, HTTP calls, or deployment writes. Only run on your trusted
own deployment as the normal deployment user, not root. Confirm actual connected
DB separately using the existing artisan tinker getDatabaseName check.
Do not dump .env, local config, config:show, or credential values in chat.

GET-only HTTP checks:

    python3 tools/http_smoke.py --profile staging
    python3 tools/http_smoke.py --profile production

Optional --auth is only for staging HTTP Basic Auth; never send credentials in
chat. Checks served login/registration CSRF field, homepage and SEO responses.
Does not prove actual POST login/authorization or API/DB target. Test login
privately. Production SEO can fail until M5 SEO deployment.

## GitHub Actions

Runs on PRs, main pushes, manual dispatch. GitHub-hosted runner PHP 8.2/8.3,
SQLite memory, no production secrets, read permissions, pinned action
revisions, Composer locked dependencies, PHP lint, full PHPUnit suite,
frontend repair continuation test, Composer audit and Python release tests.
Review and periodically update pinned actions. Failing dependency audits/tests
are actionable: don't mask them. No workflow deploys or connects by SSH.

After the first green PR, configure required checks on main: GitHub Settings
-> Rules -> Rulesets (or branch protection as available); select actual check
names Release tooling, PHP 8.2, PHP 8.3. No repository settings changed here.
Official references:
https://docs.github.com/en/actions/reference/security/secure-use
https://docs.github.com/en/repositories/configuring-branches-and-merges/managing-protected-branches/about-protected-branches

## Production API cutover — separate approval

1. Audit current web/API/DB targets and disposition known hotfixes. Keep current
   DNS, env, current symlink unchanged until checks pass.
2. Verify VPS Nginx API vhost, DNS record, HTTPS certificate and /up; if Cloudflare
   is used verify HTTPS to origin too. Confirm the API uses trustfix_production.
3. Verify actual PHP-FPM web config chooses the intended API. Inventory Stripe
   webhook URL and signing secret, email verification links, return URLs, OIDC
   and calendar registered callbacks, WordPress/partner URLs and cron targets.
   Do not change provider callback URLs before successful tests.
4. Build isolated candidate from exact green Git commit; preserve existing
   shared env/storage links. Take verified DB backup, inspect migrations,
   smoke-test, then switch current symlink.
5. Test sign-in, registration, read-only payment status, calendar and partner
   guards. No real charges or payouts. Confirm worker/schedule and observe.
   Keep prior release plus prior DNS/config for rollback. Do not restore a stale
   DB for a code-only rollback.

No API hostname migration, legal draft publication, automatic deployment, admin
MFA, CSP/HSTS change, monitoring alert configuration or payment mode change
is performed by M6. The Composer name remains Laravel to preserve the lock
content hash until a separately verified package/lock rename.
