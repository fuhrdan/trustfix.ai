# TrustFix data governance and stewardship (M6.3.4)

**Status: PROPOSED — not appointed, approved or enforced.** This register extends the metadata ETL, dictionary, integration contracts and quality controls. It is a governance design and coverage gate, not a new application authorization policy or a claim of compliance.

The 60 source-derived tables map to nine business domains. The register includes 709 candidate field classifications (M6.3.1 observed 701 of them); capture is separate from source. All role names are responsibilities, not named employees or existing Laravel roles. A company decision is needed to appoint individuals and record effective approvals.

| Domain | Accountable owner role | Responsible steward role | Custodian |
|---|---|---|---|
| Identity and access | Account administration | Identity steward | Technical custodian |
| Contractor and service catalog | Contractor operations | Contractor catalog steward | Technical custodian |
| Estimating | Service operations | Estimating steward | Technical custodian |
| Property and repair | Service operations | Repair and property steward | Technical custodian |
| Scheduling and calendar | Service operations | Scheduling steward | Technical custodian |
| Partner integrations | Integration operations | Partner integration steward | Technical custodian |
| Payments | Payment operations | Payment data steward | Technical custodian |
| Platform operations | Platform operations | Platform data steward | Technical custodian |
| Privacy and consent | Privacy administration | Consent and privacy steward | Technical custodian |

The privacy and security reviewers are separate functions in every domain. Roles may be held by the same person in a small business, but an independently authorized reviewer is required where duties conflict; do not assume a role assignment already exists.

## Responsibility matrix

R = performs/co-ordinates the work; A = accountable for the decision; C = consulted; I = informed. The catalog has exactly one R and one A per activity (resolved per domain), with distinct roles. This is a proposed RACI, not a grant of permission.

| Activity | Responsible | Accountable | Consulted | Informed |
|---|---|---|---|---|
| Business definition | Steward | Owner | Custodian, privacy | Security |
| Quality exceptions | Steward | Owner | Custodian, security | Privacy |
| Access review | Steward | Owner | Security, privacy | Custodian |
| Retention policy | Owner | Corporate policy approver | Privacy, security, custodian | Steward |
| Disposition execution | Custodian | Owner | Privacy, security | Steward, corporate approver |
| Schema/contract change | Custodian | Owner | Steward, security, privacy | Corporate approver |
| Privacy request review | Privacy reviewer | Owner | Steward, security, custodian | Corporate approver |
| Incident response | Security reviewer | Owner | Custodian, privacy | Steward, corporate approver |

Disposition execution also requires previously approved policy, hold clearance and a separate authorized change. The RACI alone is insufficient.

## Access review matrix

The machine-readable register proposes scoped workflow routes, not direct SQL access or a permission migration. A route describes purpose, actor, scope, and type of action to review. It is not a field allowlist, OAuth scope, or a conformance assertion about existing code. All routes remain subject to actual authentication, object ownership, role checks, consent, feature flags, provider gates, minimized projections and case approvals. A role absent from a route has no proposed grant. Service operator/custodian routes are metadata-only unless separately authorized outside this register.

- Customer: own account and authorized property/job only; explicitly published contractor view.
- Contractor: own account/profile and assigned job only.
- Support: assigned case only through approved views.
- Partner: versioned tenant-scoped contract and mapped request/member boundaries only.
- Payment operator: explicitly approved payment case; existing payout/refund approval gates preserved.
- Provider service: consented calendar connection, approved payment case or separately approved requested estimate inference; minimal service-only credentials/fields. Estimating inference is distinct from training, consistent with the public privacy policy. No provider activation is implied.
- Owner/steward: policy metadata and aggregate review, not implicit access to customer records.
- Custodian: approved technical change and metadata review, not direct database entitlement.

No raw restricted exports, no permission grants from the catalog, no sale of personal data or sharing of customer data for advertising, and no training AI models on customer job information/photos. Sensitive field overrides identify 38 high-risk candidates for credential, payload, private-file or evidence handling. Those are additional controls; other fields remain governed by the dictionary and the stricter of table and field classification. A field marked Internal inside a Restricted table does not become freely exportable. Unclassified metadata must be treated as Restricted pending review.

## Governance change and review workflow

1. Raise a schema, contract, access, retention or quality change with domain owner/steward.
2. Identify affected tables/fields, sources, recipients, authorized purpose, classifications, data quality rules, copy surfaces and retention implications.
3. Update dictionary, governance registry, integration contracts, pinned evidence and quality rules as applicable. Review exceptions without sending customer records to GitHub.
4. Security/privacy review and owner approval are recorded privately; corporate policy approval is required before retention policy takes effect.
5. Validate in staging with synthetic data or existing metadata only. If actual row reconciliation is needed, obtain separate authorization and use minimal access.
6. CI runs deterministic catalog/coverage tests. Merge only after successful checks; CI does not appoint role holders or enable permissions.
7. Record effective date, change evidence, rollback path and next review date in restricted approval records. Re-review after material changes or at an agreed regular cadence (proposed quarterly).

Suggested private decision record: decision ID, policy version, domain/scope, accountable owner and appointed steward, purpose, proposed change, classification, affected systems, privacy/security review, approval date, effective date, expiration/review date, exception/hold references, implementation evidence and status. Do not commit names, case evidence, customer details or confidential approvals to the public repository.

## Offline verification

```bash
python3 -B tools/governance_audit.py check
python3 -B -m unittest discover -s tests/tooling -v

SNAP="$HOME/trustfix-staging/admin/m6.3-metadata-P5kIa4/staging-schema.json"
OUT="$(mktemp -d "$HOME/trustfix-staging/admin/m6.3.4-governance-XXXXXX")"
python3 -B tools/governance_audit.py audit --snapshot "$SNAP" --out "$OUT/report"
```

The report covers observed tables/columns, not customer values. The 8 source candidates absent from the prior staging capture are not errors by themselves. New observed tables/fields with no governance coverage fail the audit; new dictionary fields or changed classifications require a reviewed registry update, even if not yet deployed. The staging-only draft `legal_document_reviews` entry does not imply a production migration exists.

Four private outputs: governance coverage JSON, human-readable Markdown, retention register CSV for observed tables and proposed domain/role access matrix CSV. The tool creates an exclusive directory and restrictive files; it makes no database or provider calls and writes nothing to the repository. The CSVs are metadata planning artifacts, not authorized schedules or permissions.

See [lifecycle and retention](LIFECYCLE_AND_RETENTION.md) for copy surfaces, review gates and hold handling.
