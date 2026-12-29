# M5.2 — Public policies and search indexing

Publication scope (version 2026-12-29): TrustFix Technology Corp., brand TrustFix.ai,
privacy/support email t.tyler@trustfixai.com. The owner confirmed the entity and
authorized publication. The initial public policies retain the confirmed no-sale,
no advertising sharing, no customer job information/photo AI-training statements
and case-by-case cancellation/refund policy. They do not create a fixed cancellation fee,
refund window, blanket waiver, liability cap, or automatic payment authorization.

The registration and payment screens link to the actual published documents; this
release makes no changes to POST processing, authentication, payment agreements,
Stripe, job scheduling, database, or existing users. It does not implement or
assert legally binding clickwrap acceptance. In particular, the prior staging
`draft_review` rows are not legal acceptance and must never be promoted as such.
The staging M5.1 draft bundle and records are left intact. Reconcile that experimental
feature separately before replacing those staging files, and design versioned acceptance
across all sign-up paths only after legal review.

## Deployment profiles

The Git checkout defaults to crawl-denied `frontend/robots.txt` and an empty
`frontend/sitemap.xml`, preserving staging safety. The three policy PHP pages send
an indexing exclusion when the request host is not trustfixhome.com or its www alias.
This is search-engine guidance, not access control. Keep the staging access password
under the operator's control.

For the production candidate only, install the two files in
`deploy/production-seo/` to the frontend document root with the same filenames.
This makes the public homepage and three policy pages discoverable and keeps the
authenticated account, job and API areas out of the sitemap.
Do not copy this production SEO profile onto staging. Robots directives are not
a privacy or authorization mechanism.

The production deployment should preserve the currently active M6.1 dependency
lock and vendor tree, existing environment/storage symlinks, and deployment-specific
code. Use a cloned release, hash-gated application of the ten frontend files,
PHP lint, web-user read tests, and the existing atomic current symlink procedure.
No new Composer install or database migration is needed. If the server or CDN
still delivers homepage HTML for robots/sitemap, inspect the existing public and
frontend Nginx vhosts; add exact static file routes only where required after
configuration review (never overwrite the vhost). Verify real HTTP response
bodies/content types and purge only the affected public CDN URLs if necessary.

## Owner follow-up (not a compliance certification)

- Confirm the legal business contact/address for publication (no physical
  address supplied), support coverage and geographic scope; conduct legal review
  of contracting roles, warranties, cancellation laws and consumer remedies.
- Verify actual data retention/deletion periods and the request and appeal workflow.
  Assign a monitored owner to the published privacy/support email; handle rights
  requests under applicable law. Review actual cookies, hosting, communications,
  and enabled AI/identity/calendar/partner providers and their processing terms.
  Confirm that provider contracts/settings support the no-training commitment.
  The existing administrator estimate-training-data endpoint returns estimate and job
  records for analysis; that code does not itself train a model. Keep those records
  out of model-training pipelines and review whether the export is needed at all.
- Review Stripe's fulfillment/disclosure requirements for the actual payment model,
  including currency, cancellation eligibility, refund processing capabilities and
  contact options. This release does not assert that live-mode payments, third-party
  integrations or regulatory compliance have been certified.
- Review the text with counsel before relying on it as a complete legal policy;
  implement a distinct versioned explicit acceptance mechanism if needed. Do not
  grandfather or convert existing staging review records into legal acceptance.

References:
- https://docs.stripe.com/get-started/checklist/website
- https://coag.gov/resources/colorado-privacy-act/
- https://developers.google.com/search/docs/crawling-indexing/robots/intro
