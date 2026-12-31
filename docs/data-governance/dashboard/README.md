# M6.3.5 — Metadata dashboard and reconciliation

This self-contained, offline dashboard brings the data dictionary, physical
relationships, field lineage, quality controls and proposed stewardship
together from a single structural metadata snapshot. It recalculates the
metadata controls from the versioned catalogs and checks their source evidence,
rather than merging previously generated reports from different captures.

## Generate privately

Use Python 3.6 or newer and a clean, reviewed repository worktree:

```bash
SNAP="$HOME/trustfix-staging/admin/m6.3-metadata-P5kIa4/staging-schema.json"
OUT="$(mktemp -d "$HOME/trustfix-staging/admin/m6.3.5-dashboard-XXXXXX")"
python3 -B tools/metadata_dashboard.py check
(umask 077; python3 -B tools/metadata_dashboard.py generate --snapshot "$SNAP" --out "$OUT/report")
```

The report directory must not already exist and must be outside the
repository. It is created with permission 0700; each artifact is 0600.
Transfer DASHBOARD.html privately to your computer and open it locally in a
modern browser. No web server, CDN, external libraries, app login or database
connection is required. Do not put the report in a public web root, commit it
to GitHub, or redistribute restricted metadata without review.

| Artifact | Purpose |
|---|---|
| DASHBOARD.html | Interactive offline overview, searchable/filterable fields, declared foreign keys, integrations, quality, governance and review queue |
| dashboard_summary.json | Machine-readable metrics, statuses and canonical source fingerprints |
| MANAGEMENT_SUMMARY.md | Shareable-with-review management summary and exception list |
| DATA_DICTIONARY.csv | Observed fields, definitions, handling and candidate retention profiles |
| INTEGRATION_MAPPINGS.csv | Source-to-target transformations and physical coverage |
| RECONCILIATION_QUEUE.csv | Metadata review conditions and optional schema differences |

The browser can also export filtered table CSVs and the summary JSON, or
print the current view. CSV exports guard formula-like text; the HTML embeds
escaped inert JSON and a fixed-script hash CSP with network connections
disabled.

## Interpret the results

- Structural checks evaluate captured metadata only. Logical record quality
  is NOT_EVALUATED even when a corresponding synthetic SQL fixture passes.
- A mapped-column pass confirms the referenced columns exist in the supplied
  snapshot; it does not validate delivery, authentication, payment settlement,
  provider operations, or live reconciliation of records.
- Governance and retention profiles are PROPOSED_NOT_ENFORCED. No role
  appointments, approvals, deletion operations, or actual access controls are
  enacted by the dashboard.
- Candidate fields not physically observed are distinct from observed fields
  missing an annotation. Treat unknown fields as Restricted pending review.
- A review item is a condition, not a unique record, incident, or customer.
  Missing mapped columns, failed structural controls, missing governance or
  dictionary coverage and structural drift enter the review queue.
- Without a baseline, comparison is NOT_COMPARED. The supplied snapshot does
  not identify its actual environment or freshness; record that separately
  and review the canonical SHA-256 fingerprints.
- The command returns 0 if it detects no review items; 1 if review items were
  found (report still written), or if generation fails. Confirm the report
  exists and read the terminal message. Never interpret 0 as production
  readiness or formal governance certification.

## Compare a later capture

Capture a fresh, explicitly named staging database snapshot using the
existing metadata-only extractor documented in the parent README. With two
independently captured, comparable snapshots from the same environment:

```bash
python3 -B tools/metadata_dashboard.py generate \
  --snapshot /private/path/new-schema.json \
  --baseline /private/path/previous-schema.json \
  --out /private/path/new-report
```

The operator must verify comparability. The report does not connect to any
database or provider, infer capture times, or compare data rows. Structural
differences may be intentional and require review rather than automatic
remediation. See the parent README for excluded schema semantics. CI
discovers synthetic tests through the existing tooling suite; there is no
runtime/application deployment or change to CI permissions.

## M6.3.6: optional observed staging results

The original schema-only command remains unchanged. The optional
`--record-capture` mode replaces `--snapshot`: it uses the capture's
fresh embedded schema and refuses incomplete/mismatched evidence. Use
`--baseline` only with a prior comparable schema, and `--thresholds`
only with a reviewed private rule-threshold JSON object.

In this mode the dashboard quality tab also shows per-rule table counts,
applicable counts, excluded optional NULLs, violations, rate and threshold
status; it produces `RECORD_QUALITY.csv` and `schema_snapshot.json`
in addition to the six original private files. The reconciliation queue
includes evidence gaps and tolerated violations, not just failures. The
management summary and browser label identify the staging capture UTC time
and distinguish observed record rules from structural and synthetic results.

See [record-quality procedure](../quality/RECORD_QUALITY.md) before capture.
This dashboard itself remains offline; no database credentials or individual
record values are embedded. No provider, production or runtime policy
assessment is inferred.
