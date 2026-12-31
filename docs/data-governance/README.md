# TrustFix Data Governance & Data Dictionary — M6.3 / M6.3.1

A lightweight, DAMA-DMBOK-inspired metadata inventory and stewardship workflow for TrustFix. This is an initial engineering governance foundation, not a claim of DAMA certification or compliance.

## What is authoritative?

| Artifact | Source of truth | Status |
|---|---|---|
| source_inventory.json | Version-controlled Laravel migration source hashes | Source only; does not prove deployment |
| SOURCE_CATALOG.md | Migration-declared table candidates and known framework/staging tables | Proposed |
| annotations.json | Business definitions, owners, classification and quality rules | Proposed; review with stakeholders |
| schema_snapshot.json | Read-only INFORMATION_SCHEMA query of an explicitly named environment database | Observed metadata at capture time |
| Generated dictionary, CSV, JSON, relationship map | Join of observed metadata and annotations | Mixed provenance; pending review visible |
| mappings/ | Reviewed source-code descriptions of application integration flow | Design documentation, not evidence of live operation |

Review the [business glossary](BUSINESS_GLOSSARY.md), [classification](DATA_CLASSIFICATION.md), [quality rules](DATA_QUALITY.md), and [lineage](DATA_LINEAGE.md). Partner, Stripe and calendar mappings have their own pages.

## M6.3.1 field refinement

See [field definition refinement](FIELD_REVIEW.md) for the engineering-reviewed candidate fields, staging validation procedure, and the distinction between proposed annotation coverage and formal stewardship approval.

## Metadata ETL

1. **Extract** the structural metadata from MySQL/MariaDB only. The capture verifies both the configured connection and the connected database against an operator-supplied name.
2. **Transform**: normalize key ordering and integer display widths; validate allowed fields and types; join business annotations to actual tables/columns. Arbitrary SQL defaults, enum/set literals, expressions, database names, cross-schema targets and comments are not published.
3. **Load** private, deterministic files: JSON schema snapshot, dictionary JSON/CSV, Markdown dictionary, relationship map and review queue. No business records are extracted. Never import this metadata into production tables.
4. **Reconcile** metadata changes against a reviewed same-environment baseline. Compare staging with production separately; staging-only changes are not automatically defects.

### Initial capture (staging)

From the private worktree, with the active staging backend installed and initialized:

```bash
ROOT="$HOME/trustfix-staging/current"
OUT="$(mktemp -d "$HOME/trustfix-staging/admin/m6.3-metadata-XXXXXX")"
(umask 077; php tools/capture_schema.php --backend="$ROOT/backend" --expect-database=lakehous_trustfix_stage > "$OUT/staging-schema.json")
python3 -B tools/data_dictionary.py validate --snapshot "$OUT/staging-schema.json"
python3 -B tools/data_dictionary.py generate --snapshot "$OUT/staging-schema.json" --out "$OUT/dictionary"
```

Stop if capture or validation fails; inspect errors privately. Avoid capture during migrations. The extractor makes SELECTs of metadata only, although ordinary Laravel bootstrapping may perform normal framework initialization/logging. Use a controlled environment and a restricted metadata-reading account wherever practicable. Do not run against arbitrary customer databases or from a web root.

Once the command is installed in a reviewed application release, the equivalent capture is:

```bash
php artisan trustfix:data-dictionary --expect-database=lakehous_trustfix_stage
```

Redirect stdout to a private file. No database migration, service reload, application rollout or feature enabling is required by M6.3.

## Lifecycle

- On every schema PR, update annotations and source inventory as needed:
  `python3 -B tools/data_dictionary.py inventory > /tmp/trustfix-source-inventory.json`.
  Review, then copy the reference to this directory.
- CI's existing Python tooling job discovers the new tests; migration source changes fail the inventory test until the reviewed reference is updated.
- Capture a new metadata baseline after staging migration/testing. Review both the dictionary and missing fields; update annotations, rerun the generator.
- `python3 -B tools/data_dictionary.py validate --strict --snapshot SNAPSHOT.json` fails if any captured field remains unclassified or unannotated. Normal validation permits the initial review queue.
- `python3 -B tools/data_dictionary.py compare --baseline OLD.json --snapshot NEW.json` exits nonzero for captured drift. It detects table/column/type/nullability/default category/index/FK metadata changes; not arbitrary default values, enum values, triggers, check expressions, generated expressions, views' SQL, application validation, row-level access, or stored procedures. It does not compare records.
- Never put real data, DB credentials, schema exports, backup files, raw webhook content, or operational captures in this public repository. Review structural metadata for security before sharing. Only manually reviewed schema-only documentation should be committed.
- Owners are proposed roles, not appointed employees. Document approval, data retention schedules and exception decisions in a later governance review.

A column definition generated from the source alone is a candidate, not verified; absent historical fields are ignored by the join. A new physical column with no annotation remains Unclassified and must be treated as Restricted pending review.

## M6.3.2 integration contracts and field lineage

See the [integration register](integrations/README.md) for the source-reviewed,
versioned source-to-target mappings, systems of record, quality rules,
reconciliation procedures and private export commands. The CI tooling test
validates dictionary references, classification floors, pinned evidence and
selected Partner v2 OpenAPI property coverage. A separate staging metadata
cross-check is required to confirm the mapped physical columns exist.

## M6.3.3 executable quality controls

See [quality register](quality/README.md) for offline schema audit, synthetic logical rules, CI checks and private reports. No customer records or provider calls are included.

## M6.3.4 stewardship and retention

See the [governance register](stewardship/README.md) and [lifecycle review](stewardship/LIFECYCLE_AND_RETENTION.md) for proposed responsibilities, access review, sensitive field handling, retention and copy-surface coverage. The offline governance audit and CI tests do not appoint roles, enact policy or modify operational records.

## M6.3.5 metadata dashboard and reconciliation

See the [offline dashboard](dashboard/README.md) for private, interactive
reporting across the dictionary, lineage, quality and governance registers.
The tool evaluates structural coverage from one supplied metadata snapshot,
reports exceptions, and optionally compares a prior same-environment snapshot.
It does not access database records, contact providers, or enforce policies.

## M6.3.6 observed record-quality assessment

See [aggregate staging record checks](quality/RECORD_QUALITY.md).
The opt-in CLI executes the 13 existing logical predicates on the explicitly
guarded staging database; it exports counts, not individual rows. The offline
dashboard accepts a complete capture with its own structural snapshot.
No production, provider, automatic remediation, or access/retention policy changes.

### M6.3.7 — Governance monitoring

[Private staging governance monitoring](monitoring/README.md) adds content-addressed
aggregate assessment history, explicit versioned structural/source baselines,
schema and local integration-contract drift, comparable per-rule trends, private
alert-ready reports, and opt-in staging scheduling instructions. No scheduler,
production assessment, external alert delivery or policy enforcement is installed.
