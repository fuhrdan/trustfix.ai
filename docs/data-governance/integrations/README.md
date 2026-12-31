# Integration register and field-level lineage

**M6.3.2 — source-reviewed contract baseline, not live provider certification.**
The catalog records the current TrustFix implementation as reviewed against
the M6.3.1 merge. All entries are documentation of implementation behavior,
not a new runtime data pipeline, feature activation, or vendor contract guarantee.

## Inventory and authority

| Integration | Direction | System of record | Identity and reconciliation |
|---|---|---|---|
| Partner v2 service request | Inbound and outbound | Partner supplies request; TrustFix owns jobs and receipt | Tenant + external request ID + normalized payload fingerprint |
| Partner v2 schedule intent | Inbound and outbound | TrustFix appointments are canonical; intent is a request only | Request + external intent ID, target revision, normalized fingerprint |
| Partner v2 appointments and events | Outbound | TrustFix appointment/activity state | Appointment ID/revision, allowlisted activity event ID, bounded pagination |
| Stripe reservation and intent | Internal and outbound/inbound | TrustFix approved terms; Stripe provider intent | Immutable installment, operation and idempotency keys; bound pi_ ID |
| Stripe signed inbox and funding | Inbound | Stripe event; TrustFix journal and payment state | Event ID, preserved receipt, immutable journal entry key |
| Stripe manual transfer/refund/reversal | Outbound and inbound | TrustFix approval and recorded terms; Stripe actual financial outcomes | Operation key, provider object ID, signed receipt, unique journal |
| Google Calendar and Microsoft Calendar | OAuth and outbound event projection | TrustFix appointment; provider event and consent | Connection + appointment, marker and event key, desired hash |

The catalog covers 18 flows, with field mappings across these paths. It does
not map every HTTP endpoint: partner capabilities/services and authentication
are contextual, not complete API inventory; legacy v1, OIDC, WordPress UI,
email, estimating, Stripe Connect account onboarding and bank payout
reconciliation are follow-up domains. No cross-provider end-to-end acceptance
test has been implied. Coverage of a schema's property names does not prove
types, conditional rules, response delivery or provider-side conformance.

## Field contract format

- `db:table.column`: physical-column candidate linked to the M6.3 dictionary.
- `api:system.operation.field`: interface field reference (dot notation identifies nested properties; for arrays, the logical element field).
- `runtime:name`: derived or authenticated application context, not a physical column.
- `constant:name`: descriptive label for a server-owned constant; the transform describes its meaning.
- Each row has one target, one or more sources, transformation, validation rule,
  requirement and proposed handling classification. Requirements reflect
  mapping applicability, not necessarily HTTP required-property semantics.
- Classifications are at least as protective as all referenced source/target
  DB column classifications. They do not grant access or alter enforcement.
- `authority`, `identity`, `failure`, `reconciliation`, and `boundary` explain
  operational meaning. `evidence` is code evidence, not an execution trace.
- `source_evidence.json` pins implementation bytes. Intentional source edits
  require review and explicit digest updates; no automatic acceptance of drift.

## Metadata ETL

```mermaid
flowchart LR
  S[Reviewed source and OpenAPI] --> C[Contract catalog]
  A[Business field annotations] --> V[Validate references and classifications]
  C --> V
  E[Pinned evidence hashes] --> V
  O[Optional private metadata snapshot] --> V
  V --> X[Private CSV and JSON]
  V --> M[Human-readable mapping and field edges]
```

From the repository root, with Python 3.6+:

```bash
python3 -B tools/integration_contracts.py check
python3 -B -m unittest discover -s tests/tooling -v
```

For a physical metadata cross-check, use the already captured private M6.3.1
snapshot (or a fresh metadata-only capture after schema changes):

```bash
python3 -B tools/integration_contracts.py check --snapshot "$SNAP"
OUT="$(mktemp -d "$HOME/trustfix-staging/admin/m6.3.2-lineage-XXXXXX")"
python3 -B tools/integration_contracts.py export --snapshot "$SNAP" --out "$OUT/contracts"
```

The export writes five files: `INTEGRATION_MAPPINGS.md`,
`integration_mappings.csv`, `integration_contracts.json`,
`field_lineage.json`, `validation_summary.json`. The output directory must not
already exist and must be outside the repository. Files are private (0600).
No connection to a database or external system is made. The optional snapshot
is validated with the M6.3 schema-only validator; only column presence is
checked by integration tooling, not every type/constraint or live access rule.

## Operational reconciliation

| Condition | Review and action | Do not |
|---|---|---|
| Partner request replay | Compare tenant, receipt and fingerprint; use original request for identical payload | Create another request to work around a conflict |
| Stale appointment intent | Read canonical appointment and revision; use hosted workflow | Treat an intent as a confirmed booking |
| Uncertain Stripe request | Inspect authorized installment, operation lease/status, bound ID and journal; reconcile provider state using approved runbook | Change idempotency key or issue a duplicate charge/transfer/refund |
| Stripe event delayed or conflicting | Inspect immutable event receipt and processing state; check version/mode and bound provider terms | Mark paid/refunded from browser or mutable metadata |
| Calendar authorization lost | Have owner reconnect same provider identity; verify grant and connection state | Log tokens or bypass state/PKCE/marker checks |
| Calendar create uncertain | Reuse existing event generation key; inspect marked event during reconciliation | Blindly create another event or delete unmarked events |

## Review and CI lifecycle

The existing tooling job discovers the contract tests automatically. On each
relevant integration change, inspect the code diff and change impacted rows,
add appropriate functional tests, update reviewed SHA-256 evidence, and rerun
checks. For a deliberate digest refresh use `sha256sum <reviewed path>` and
update only that evidence entry after reviewing the contract. Never refresh
hashes simply to make red CI pass. Structural validation cannot prove the
application faithfully implements every prose mapping: reviewers must still
compare the specific service/controller logic and run functional and mocked
provider tests. Keep live Stripe/payment flags and calendar/partner feature
flags unchanged until separate acceptance. Retention, owner approval, SLAs,
privacy/legal review, live webhook/worker readiness and provider consent
remain governance/operational gates.

**Public repository boundary:** commit only reviewed metadata and code. Never
commit snapshots from environments, actual record values, photos, raw webhook
payloads, tokens, signing secrets, OAuth verifiers, provider credentials or
backup files. Internal operational exports remain private even when structural.
