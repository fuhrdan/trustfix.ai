# M6.3.7 — Private staging governance monitoring

This is an operational extension of M6.3 through M6.3.6. It records the existing
metadata and aggregate-only staging evaluation, compares it against a deliberately
approved reference, and preserves rule-by-rule history. It does not turn on providers,
change production, create migrations, enforce retention, or install a scheduler.

## Inputs and guardrails

- Use a clean, dedicated Git worktree under `$HOME/trustfix-staging/admin`.
- The existing M6.3.6 PHP runner independently checks the resolved staging backend,
  database name, read-only transaction, query timeouts, SQL plan and source pins.
  No new SQL, customer row exports or provider calls are added.
- One complete capture contains the schema and 13 aggregate rule results.
  The monitor verifies the plan, dictionary, integration contracts, governance and
  quality catalogs, migration inventory, synthetic cases, and dashboard template.
- Canonical schema fingerprints and source fingerprints detect changes in
  observed schema, reviewed local integration contracts and their source evidence,
  catalogs, policy drafts and capture/report tooling. These are **not** live
  external-provider API or contract tests.
- Store history in a dedicated owner-only directory directly under the private
  staging admin directory, not in the Git tree, web root, shared storage or public
  repository. The tool refuses symlink paths, nonprivate history, duplicate or
  out-of-order capture timestamps and concurrent operations. Imported inputs must
  be complete, private, owner-readable staging captures from the guarded runner.
  The environment marker is validated, not cryptographically authenticated.
- History is append-only by convention, with content-addressed evidence and
  previous-run links. It is not tamper-proof against the account owner or root.
  Baseline approvals are separate append-only records, not legal approvals.
  Do not edit or delete run folders to suppress an exception.

## First run (after merge, on Lakehouse only)

Use the approved worktree and the private completed M6.3.6 capture, or capture
a new one with the command below. Commands use system Python 3.6+ and PHP 8.2+.

```bash
REPO="$HOME/trustfix-staging/admin/github-m6.3.7-monitor"
STORE="$HOME/trustfix-staging/admin/governance-monitor-history"
CAPTURE="$HOME/trustfix-staging/admin/m6.3.6-record-quality-Ftwz2i/record_capture.json"

cd "$REPO"
python3 -B tools/governance_monitor.py check
python3 -B tools/governance_monitor.py record --store "$STORE" --record-capture "$CAPTURE"
```

If using the archived capture, confirm its exact location, permissions and review
the actual results first. Importing does not access the database. Exit 1 is expected
for an initial unapproved reference or any remaining evidence gaps. The completed
run is still saved. Review the private `alert.json`, dashboard and summary.

To explicitly accept the latest completed run as the structural and local-source
reference, copy its **entire** run ID from the command output. This approval
does not approve row quality, privacy/retention policy, or provider acceptance.

```bash
RUN='paste-full-run-id-from-output'
python3 -B tools/governance_monitor.py approve --store "$STORE" --run "$RUN" --acknowledge-baseline
```

Then capture a genuinely new observation (not a replay of the old JSON).

```bash
python3 -B tools/governance_monitor.py capture --store "$STORE" \
  --php "$(command -v php)" --acknowledge-staging-read-only
python3 -B tools/governance_monitor.py status --store "$STORE" --max-age-hours 36
```

## Outputs and interpretation

- `runs/<run-id>/evidence.json`: validated canonical schema, aggregate counts,
  interpreted plan, thresholds, source fingerprints, metadata review references,
  previous-run and active-baseline references. No row-level values.
- `alert.json`: review/evidence-gap codes, schema and source differences against the
  approved baseline and previous observation, per-rule comparisons, and explicit
  NOT_EVALUATED limitations. Designed for a later private alert transport.
- `MONITOR_SUMMARY.md`, `RECORD_TRENDS.csv`, `dashboard/DASHBOARD.html`:
  human-readable brief, cumulative per-rule trend data and interactive local report.
  Dashboard assets are offline; do not expose the reports via the public web server.
- `baselines/<run-id>.json`: each explicit baseline approval. Only the latest
  completed run can be approved; no historical alerts or evidence are rewritten.

Default thresholds inherit M6.3.6: zero violations allowed and at least one
applicable record. Optional private JSON threshold overrides are validated using
the existing rule policy; changing thresholds breaks trend comparability.
A zero denominator is an evidence gap, not a zero violation rate. Counts for
different predicates may overlap; never sum them as a count of bad customers.

Compare trends only when the canonical schema, query plan, configured thresholds
and key capture/assessment tooling match. Volume may change; both violation counts
and rates are reported, not interpreted as causal findings. Metadata and local
source differences are always independently reported. A previous-run comparison
can detect a change even if the schema has returned to an older approved baseline.

## Optional scheduling (not installed)

First obtain absolute executable paths with `command -v python3` and
`command -v php` after deactivating the Python 3.5 virtual environment. Verify
the worktree is clean and its commit is approved. Confirm the staging host's
cron time zone, load window and account limitations. For example, **after manual
testing and explicit operator approval**, in the Lakehouse cPanel cron interface:

```text
15 3 * * * umask 077; /absolute/python3 -B /home/lakehous/trustfix-staging/admin/github-m6.3.7-monitor/tools/governance_monitor.py capture --store /home/lakehous/trustfix-staging/admin/governance-monitor-history --php /absolute/php --acknowledge-staging-read-only
```

Replace executable placeholders. The command's normal stdout contains only
environment, status, timestamp, count of exceptions and run ID. The error path
does not print raw capture contents or credentials. Configure a monitored private
cron destination separately if desired; this release sends no email or webhook.
Keep the history directory outside the checkout and ensure adequate space.
A separate daily freshness check should report if the newest capture is older
than the expected interval; `status --max-age-hours 36` is available for that purpose.
Do not assume cron mails or alerts are delivered until separately tested.

## Exit codes and response procedure

| Code | Meaning | Operator action |
| --- | --- | --- |
| 0 | Command succeeded; for assessments, observed checks passed | Keep private evidence; not proof of production/provider readiness |
| 1 | Completed assessment requires review, or freshness check is overdue | Inspect private report; triage gaps, drift and violations separately |
| 2 | Tool, guard, input, concurrency or capture failure | No completed new assessment; investigate privately before retrying |

If a schema change makes a pinned predicate incompatible, the existing runner
fails **before** a complete record capture can be published. The monitor returns
an operational failure rather than fabricating counts or silently re-baselining.
Use the existing guarded metadata-only capture and dictionary comparison to
diagnose that change, update reviewed source pins and logical plans through a PR,
and rerun. A source-pin failure also stops assessment before database access.

If a run is interrupted mid-write, a private `.pending-*` directory may remain:
it is not completed evidence and is ignored by history; inspect it manually.
Running operations are serialized with a non-blocking local file lock. No automatic
pruning or expiry is implemented until retention policy is approved. Report
generation revalidates prior evidence and exports cumulative trends, suitable for
the current small daily history; benchmark and design archival/rotation before
large histories. Keep backups private and monitor disk use.

Before approving a new baseline, identify and review the relevant source changes
and database migration, resolve or document exceptions, and record approval in
the team PR/operations log. Rebaseline only intentionally; do not treat a baseline
approval as release acceptance. No runtime authorization, policy enforcement,
production record-quality measurement or live integration acceptance is implied.
