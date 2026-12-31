# Data quality control register (M6.3.3)

The register formalizes 57 initial controls: 44 schema checks and 13 synthetic logical predicates. These are intentionally selective, not a complete database certification. Each rule has an ID, table, dictionary fields, check type, rationale and exact SHA-256-pinned application/migration evidence. All catalog data and examples are source-derived or synthetic. No customer data has been sampled. No production migrations or new runtime components are needed.

| Control family | Scope |
| --- | --- |
| APT | Scheduling ownership FKs, required start and revision |
| PAR | Tenant-scoped deduplication, operation receipts and intent fields |
| CAL | Connection and event-link uniqueness, referential integrity, provider codes and retries |
| PAY | Agreement and installment identity, cents, currency and gross fee bounds |
| STR | Stripe webhook and operation idempotency, journal references and attempts |

## Run from the private repository worktree

```bash
python3 -B tools/quality_audit.py check
python3 -B tools/quality_audit.py fixtures
python3 -B -m unittest discover -s tests/tooling -v

SNAP="$HOME/trustfix-staging/admin/m6.3-metadata-P5kIa4/staging-schema.json"
OUT="$(mktemp -d "$HOME/trustfix-staging/admin/m6.3.3-quality-XXXXXX")"
python3 -B tools/quality_audit.py audit --snapshot "$SNAP" --out "$OUT/report"
```

The audit uses the existing schema-only snapshot, requires no database credentials or real data, and never opens a network connection. Re-capture privately using the M6.3 capture procedure after any migration. Reports are private (directory 0700, files 0600) and must not be committed to the public repository. Use a new report path for each run.

- **PASS/FAIL (metadata)**: presence and shape of selected non-null columns, unsigned integer storage, exact ordered unique keys and foreign key target/delete policy. Nullable unique columns retain their database NULL behavior; a prefix or wider tuple is not accepted as an exact unique key. A failure is a review task, not permission to alter the database. Unclassified/unannotated columns fail the audit.
- **PASS/FAIL (fixtures)**: each built-in valid and invalid specimen independently exercises an in-memory SQLite predicate. Null-handling is explicit. Fixtures are not MySQL row queries or proof of actual production quality. SQLite is only a test vehicle.
- **NOT_EVALUATED (records)**: every logical rule in the schema report is intentionally marked this way. Row-level queries, joins, reconciliation, security controls, job overlap, time-zone behavior, status transitions, actual live Stripe flows and provider consistency remain separate acceptance gates. Current single-upfront-installment amount and USD checks must be reviewed if agreement models expand.

The catalog and test suite block unexpected source changes until a reviewer explicitly updates the rule/evidence. Schema controls are checked against observed metadata separately from code and can fail for real environmental drift. Proposed engineering rules require steward approval; no historical financial corrections are made automatically.

## CI runtime maintenance

Both checkout uses and the PHP setup action now use immutable full commit SHAs for Node 24-native releases. PHP 8.2 and 8.3, validation, security audit and read-only workflow permissions remain in place. PHP package update is explicitly disabled at the setup-action step to avoid an unnecessary change in runner behavior. A new Actions run on the actual runner is required to confirm compatibility and timing.

- [Checkout v7.0.1](https://github.com/actions/checkout/releases/tag/v7.0.1)
- [Setup PHP 2.41.0](https://github.com/shivammathur/setup-php/releases/tag/2.41.0)
- [Node 20 deprecation](https://github.blog/changelog/2025-09-19-deprecation-of-node-20-on-github-actions-runners/)

Before staging changes, inspect the pinned upstream manifests (see package deployment guide). Do not work around failed CI checks or roll back to Node 20 just to get a green status.

## M6.3.6: observed record assessment (opt-in staging only)

The previous offline audit still marks logical rules NOT_EVALUATED. The new,
separate [aggregate staging capture](RECORD_QUALITY.md) can evaluate those
13 logical predicates against actual staging records, using a pinned aggregate
query plan. This does not turn the synthetic tests or structural controls into
record-level checks, and does not establish live reconciliation or compliance.
