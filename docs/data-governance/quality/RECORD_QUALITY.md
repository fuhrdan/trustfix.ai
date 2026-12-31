# M6.3.6 — Observed aggregate record quality

**Manual, staging only.** The 13 existing logical predicates (APT-06, PAR-09,
PAR-10, CAL-09/10, PAY-12 through PAY-17, STR-13/14) are now executable against
actual staging rows. This is an engineering assessment, not a complete
quality certification or a financial reconciliation of Stripe balances.
The selected predicates do not validate provider delivery, appointment
overlap, transitions, cross-table amounts or individual payment settlement.

## Security and scope

- Use Lakehouse's private repository worktree, not production or a web root.
  The CLI checks the resolved active staging backend is inside the staging
  releases directory, the exact configured and connected database name is
  lakehous_trustfix_stage, the driver is MySQL/MariaDB, and the caller
  explicitly acknowledges staging read-only access.
- The runner loads Laravel environmental configuration only, without
  booting the normal console kernel or application service providers.
  It uses the existing configured staging connection; a dedicated
  least-privilege SELECT-only database credential is preferable when
  available, but the tool does not provision or modify credentials.
- The immutable query plan is generated from the source-reviewed rule
  catalog. The PHP runner pins the exact bytes of the plan, verifies catalog
  and source hashes, and uses bound literals. No ad hoc SQL, arbitrary
  filters or configurable table targets. Only aggregate count results and
  redacted structural metadata leave the connection.
- One InnoDB repeatable-read, read-only consistent snapshot; same PDO
  connection, checks before/after, explicit ROLLBACK even on failure.
  Required base tables and compatible nongenerated columns are checked
  before record queries. No writes, corrections, migrations, global server
  settings, cron tasks, credentials or provider calls.
- SELECTs can scan whole staging tables. Run during a quiet window, never
  during schema changes. Five-second per-statement and metadata-lock limits
  are required (server-specific settings); if unsupported or a query fails,
  the tool aborts rather than relaxing the limit or producing partial
  results. The runtime cannot guarantee against host/network stalls or
  concurrent DDL that occurs and reverses between metadata checks.
- The report is evidence from the supplied capture, not a signed attestation
  of environment identity or data completeness. Repository pins establish
  expected source rules, not complete runtime release parity.
  Keep all generated counts, schema, and reports private.

## Run in a clean, reviewed staging worktree

```bash
cd "$REPO"
python3 -B tools/record_quality.py check
php -l tools/capture_record_quality.php
OUT="$(mktemp -d "$HOME/trustfix-staging/admin/m6.3.6-record-quality-XXXXXX")"
(
    set -e
    umask 077
    php tools/capture_record_quality.php \
        --backend="$HOME/trustfix-staging/current/backend" \
        --expect-database=lakehous_trustfix_stage \
        --acknowledge-staging-read-only > "$OUT/record_capture.json"
    test -s "$OUT/record_capture.json"
)
```

Stop if capture exits nonzero or the output is empty. A new capture is needed
after any failure; do not edit counts or substitute synthetic results.

```bash
python3 -B tools/metadata_dashboard.py generate \
    --record-capture "$OUT/record_capture.json" \
    --out "$OUT/report"
```

Optional schema comparison uses `--baseline` with the previous staging
schema-only capture; same environment and comparability must be verified by
the operator. The embedded schema and counts are from this capture, never
from a prior independent report. Read MANAGEMENT_SUMMARY.md and
RECORD_QUALITY.csv. Open DASHBOARD.html locally. Never commit the capture,
reports, or thresholds to the public repository.

## Counting semantics and proposed thresholds

- Table rows: COUNT(*) of the target table; per-rule total must agree for
  the same table within the capture.
- Applicable: all rows for mandatory values; for nullable rules, rows with
  non-NULL referenced values. Optional NULLs are excluded, not violations
  or passing evidence. Unexpected mandatory NULLs violate the rule.
- Violations: applicable rows matching the invalid predicate; codes use
  byte-exact comparison rather than case-insensitive collation.
- Rate: violations / applicable, undefined if applicable is zero.
  The dashboard may show a rounded rate, but thresholds compare integer
  counts and basis points exactly. Counts per rule must not be summed as
  distinct individuals, records or incidents.

Default: zero permitted violations, zero basis points (0%), minimum one
applicable record. Thresholds are proposed engineering review settings, not
approved governance policy. Optional private overrides are a JSON object
keyed by known rule ID, e.g. a **stricter coverage** threshold:

```json
{"CAL-10": {"min_applicable": 10}}
```

Pass its private filename via `--thresholds`. Each rule may set
`max_violations`, `max_violation_bps` (0–10000), and `min_applicable` (>=1).
A violation exceeding either limit is FAIL, even with little evidence.
Nonzero violations within BOTH limits are never PASS. Thresholds change
assessment, not SQL. Tradeoffs/approval belong to the responsible steward.

| Assessment | Meaning |
| --- | --- |
| PASS | Applicable count meets minimum and violations zero |
| FAIL | Count or rate exceeds configured threshold |
| WITHIN_TOLERANCE | Nonzero violations within limits, not a pass |
| NO_RECORDS | Table empty |
| NO_APPLICABLE_RECORDS | Rows present, all excluded by optional NULL policy |
| INSUFFICIENT_RECORDS | Applicable count below minimum; not a pass |

All non-PASS states appear in the private review queue (gaps are not defects);
schema exceptions are retained separately. Dashboard generation returns 1
when reviews exist and still writes the report; 1 also indicates a generation
error, so confirm the report and terminal output. The CLI capture itself emits
no valid partial JSON on a failed scan. No automatic fixes.

## Test boundaries

The exact pinned SQL is tested against every existing logical specimen with
SQLite; additional tests cover case, NULL, zero rows, thresholds, metadata
and provenance rejection, private exports and report exit codes. This is not
MySQL/MariaDB integration-test evidence. Actual PHP syntax, database support,
query execution and capture consistency must be verified on Lakehouse.
The existing CI discovers tooling tests and lints tracked PHP. No CI database
credentials or live-provider secrets are required by this milestone.
