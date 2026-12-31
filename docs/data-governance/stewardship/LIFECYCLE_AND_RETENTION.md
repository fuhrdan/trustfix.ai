# Data lifecycle and retention review

**Proposed internal governance design only.** No retention schedules are approved in this release. No jobs, database migrations, cron tasks, feature flag changes, provider actions or automatic deletion have been introduced. This document does not determine legal or contractual retention periods; qualified privacy/legal/accounting review and business approval are required for applicable obligations.

## Lifecycle

| Stage | Review requirement |
|---|---|
| Collection | Record purpose, source, minimum necessary fields, classification, required transparency/consent and authorization. |
| Processing | Maintain validation, lineage, scoped access and idempotency. Keep secrets/private data out of diagnostics and analytics exports. |
| Active storage | Assign system of record, accountable owner, steward, custodian, data quality controls, backups and access review. |
| Archival | Review continued purpose, preservation obligations, evidence integrity, format, retrieval, permissions and downstream copies. |
| Disposition | Use a separately approved change, reconcile dependencies and copies, clear holds, document completion and restore behavior. |

## Proposed retention profiles

The catalog assigns every source-candidate table exactly one primary retention review profile. Field overrides and copy surfaces add requirements, not lesser permissions. A candidate window is **not** a deletion deadline, a production TTL setting, a legal minimum or an approved retention maximum. `null` means the duration is undecided. Two initial operational proposals are included for discussion only:

- Expired temporary state: review/minimize after confirmed expiry/invalidation and dependency checks; candidate **7 days** after the trigger. This is not an extension of existing authentication/session expiry or permission to retain usable secrets.
- Routine operational telemetry: review after the recorded health check or appropriate later incident review; candidate **90 days** after the trigger. Security/audit evidence and open incident data are excluded from that routine profile.

All other duration values remain TBD. Financial agreements, journals, Stripe evidence, consent records, security evidence and support/dispute history have preservation-first profiles; no generic time-to-live applies. Credential invalidation and rotation are separate from evidence/row disposition and must follow the existing authorized lifecycle. Do not change existing session, token, cache, backup or provider settings based on these proposals.

## Copy and recipient review

The registry identifies eleven candidate copy surfaces: MySQL, private file storage, backup/archive and restore copies, runtime stores/logs, metadata exports, Stripe, partner clients, calendars, identity-provider flows, mail and optional estimating AI inference. Its three contract-linked surfaces cover all 18 M6.3.2 flows. Optional estimating inference is listed separately because the public privacy notice describes OpenAI/Anthropic support; its contract-level lineage and live provider settings remain a separate review. This is a review inventory based on repository sources, not a verified inventory of every deployed, hosted or external copy. Inactive provider flows remain inactive.

- Confirm actual enabled systems, storage and recipient boundaries privately.
- Review replicas, encrypted backups, restored environments, caches, queues, logs, attachments, derivative files, email, external calendars and partner-side copies.
- For an external recipient, document responsibility, approved purpose/scope, applicable contractual terms, disposition request/acknowledgment when appropriate, and limits of control. Do not assume local deletion removes a remote copy.
- A restored backup must be isolated and checked for already-approved dispositions before production use. Keep required evidence and a minimal restricted reconciliation record; do not restore stale permissions or revoked tokens.
- No raw backup, payload or customer record belongs in this public Git repository.

## Hold and disposition decision gate

1. Verify requester/authority and specific scope privately. Confirm data identity without exposing unrelated parties.
2. Identify owner, steward, custodian and applicable decision version. Check authority, purpose and applicable business, legal, accounting, security, contractual and privacy obligations with qualified reviewers.
3. Check for open disputes, incidents, financial reconciliation, legal/preservation holds, active user/service workflows, backups and provider retries. Unknown hold state means **stop**. Preservation takes priority over a proposed schedule.
4. Review field-level credential/integrity rules, FK relationships (including non-FK logical references), private files, downstream copies, idempotency and immutable journal dependencies. A cascade is not approval.
5. Prepare a minimal disposition plan (retain, minimize, de-identify where demonstrably safe, revoke, archive or remove) with affected scope and allowed exceptions. No automatic action is authorized by this catalog.
6. Obtain recorded authorization: accountable owner, privacy/security review, corporate approval of the applicable policy and a separately approved technical change. Confirm backups/recovery approach and provider-specific responsibilities.
7. Only in a later separately approved implementation, verify with synthetic tests and safe preflight/reconciliation, execute authorized actions with controlled logging and inspect completion. Reconcile external copies and holds; retain minimal completion evidence, not raw deleted material.

Record exceptions/holds and review dates in an access-controlled register outside the public repository. Document why retention is extended, ownership, affected scope, review date, release authorization and eventual disposition; never place sensitive case details in CI or logs. Release of a hold triggers a fresh review, not automatic deletion.

## Acceptance

M6.3.4 checks completeness of the proposed profiles, candidate fields, responsibilities, access review routes, sensitive handling and linked copy surfaces. Actual legal compliance, runtime access enforcement, actual record quality, enacted retention periods and every real external copy remain **NOT_EVALUATED**. This milestone requires no production deployment.
