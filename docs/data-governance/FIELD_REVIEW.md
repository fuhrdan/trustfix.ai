# M6.3.1 — Field definition and classification refinement

## Baseline and scope

M6.3 captured staging metadata: 60 tables/views, 701 columns, 460 provisionally annotated and 241 requiring field review. M6.3.1 supplies engineering-proposed descriptions, explicit classification, source-code provenance and quality rules for 248 source candidates. This includes 220 formerly Unclassified candidate annotations and 28 previously absent candidate annotations for login_attempts, blocked_ips and user_roles. Seven of the candidate definitions are expected to be historical/nonpresent based on the reported staging counts; the existing metadata snapshot is the authoritative way to confirm coverage. The staging-only legal_document_reviews table remains explicitly identified as M5.1 draft review, not final policy acceptance or proof of production deployment.

The [field review manifest](field_review_manifest.json) lists the candidates changed in this review, not a physical schema export. [Annotations](annotations.json) contain the proposed definitions. The 460 previously covered physical fields do not become formally approved through this milestone.

## Review priorities

| Area | Refinements |
|---|---|
| Estimating | Distinguish modeled estimates, contractor quotes, customer acceptance, actual hours and invoices; distinguish decimal monetary units from payment journal minor units; document pricing model and source. |
| Contractor and identity | Separate profile visibility, verified credentials, licensing, declared availability and account authorization; handle personal and credential-related details conservatively. |
| Login security | Record authentication outcome, risk window, heuristic score, IP and block lifecycle; do not confuse one network address with one person. |
| Payments | Scope payment terms, immutable version/digest, consent, currency, idempotency and retry metadata without implying collection or settlement. |
| Integration | Preserve partner namespace, appointment revision, OIDC issuer/subject and calendar retry semantics. |
| Operations | Document framework cache/queue/session fields, alert counts, support-case metadata and artifact integrity metadata. |

Classifications are proposed handling decisions, not release permissions. No new field is classified Public. Rules drawn from current validators and services describe implemented behavior when supported; other rules are recommended quality checks and have not been tested on actual data values. Historical migration candidates do not assert physical presence or active application use. Retention, ownership, legal compliance, external disclosure and data-level quality testing remain separate decisions.

## Acceptance gate

Use the private M6.3 staging snapshot, not a database dump, in a private worktree:

```bash
python3 -B tools/data_dictionary.py validate --strict --snapshot /private/path/staging-schema.json
```

Expect all 701 captured fields to have a proposed definition/classification and zero pending field annotations if the physical schema matches the reviewed candidates. If any are missing, stop and review those identifiers; do not lower the classification to force a pass. A strict pass only establishes annotation coverage, **not owner approval, live-data validation, privacy compliance, or production parity**. Regenerate into a new private output directory and preserve the original snapshot and outputs as evidence. Never commit the operational captures into the public repository.

CI verifies the refinement candidates and runs the existing source inventory and metadata tests. Future migration changes still require a deliberate inventory review and metadata reconciliation. No migration, application rollout, credentials, config, production deployment, or provider/payment activation is part of this release.
