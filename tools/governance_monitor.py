#!/usr/bin/env python3
"""Private staging governance history, explicit baselines and aggregate trend reporting."""
import argparse
from collections import Counter
from contextlib import contextmanager
import csv
import datetime
import fcntl
import os
from pathlib import Path
import re
import shutil
import stat
import subprocess
import sys
import tempfile

import data_dictionary as dd
import metadata_dashboard as md
import record_quality as rq

ROOT = Path(__file__).resolve().parents[1]
RUN_ID = re.compile(r"[0-9]{8}T[0-9]{6}Z-[a-f0-9]{64}")
HASH = re.compile(r"[a-f0-9]{64}")
GAPS = {"NO_RECORDS", "NO_APPLICABLE_RECORDS", "INSUFFICIENT_RECORDS"}
FORMAT = "trustfix-governance-run-v1"
TOOLS = ("tools/capture_record_quality.php", "backend/app/Services/TrustFixSchemaSnapshot.php",
         "tools/record_quality.py", "tools/data_dictionary.py", "tools/metadata_dashboard.py",
         "tools/quality_audit.py", "tools/integration_contracts.py", "tools/governance_audit.py")

def require(ok, message):
    if not ok:
        raise ValueError(message)

def utc_now():
    return datetime.datetime.now(datetime.timezone.utc).replace(tzinfo=None)

def parse_time(value):
    require(isinstance(value, str) and re.fullmatch(r"[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z", value),
            "Invalid UTC timestamp")
    return datetime.datetime.strptime(value, "%Y-%m-%dT%H:%M:%SZ")

def stamp():
    return utc_now().strftime("%Y-%m-%dT%H:%M:%SZ")

def is_hash(value):
    return isinstance(value, str) and HASH.fullmatch(value) is not None

def identifier(evidence):
    return parse_time(evidence["capture"]["captured_at"]).strftime("%Y%m%dT%H%M%SZ") + "-" + md.sha(evidence)

def safe_path(path):
    path = Path(path).absolute()
    require(path == path.resolve(), "Refusing symbolic link or noncanonical path")
    return path

def private(path, directory=False):
    path = safe_path(path)
    st = path.stat()
    require((stat.S_ISDIR(st.st_mode) if directory else stat.S_ISREG(st.st_mode)) and
            st.st_uid == os.getuid() and st.st_mode & 0o077 == 0,
            "Expected owner-only regular file or directory")
    if not directory:
        require(st.st_nlink == 1, "Refusing hard-linked file")
    return path

def write_json(path, value):
    with os.fdopen(os.open(str(path), os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600), "w", encoding="utf-8") as f:
        f.write(dd.json_text(value))

def write_text(path, value):
    with os.fdopen(os.open(str(path), os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600), "w", encoding="utf-8") as f:
        f.write(value)

@contextmanager
def locked(store, create=False):
    store = safe_path(store)
    if create:
        store.mkdir(mode=0o700, exist_ok=True)
    private(store, True)
    lock = store / ".lock"
    fd = os.open(str(lock), os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    try:
        private(lock)
        require(os.fstat(fd).st_ino == lock.stat().st_ino, "Lock file changed")
        try:
            fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            raise ValueError("Another monitor operation holds the history lock")
        for name in ("runs", "baselines"):
            p = store / name
            if create:
                p.mkdir(mode=0o700, exist_ok=True)
            private(p, True)
        yield store
    finally:
        os.close(fd)

def load_inputs(root):
    catalogs = md.read_catalogs(root)
    plan = rq.load_plan(root)
    require(all(x["status"] == "PASS" for x in md.qa.fixtures(catalogs["quality"])),
            "Synthetic quality check failed")
    md.template_text(root / md.TEMPLATE)
    fingerprints = dict(catalogs["source_hashes"])
    fingerprints["record_plan"] = md.sha(plan)
    fingerprints.update({"source:" + p: rq.digest(safe_path(root / p)) for p in TOOLS})
    return catalogs, plan, fingerprints

def validate_evidence(e, run_id):
    dd.keys(e, "format previous_run baseline_run capture plan thresholds fingerprints metadata_reviews")
    require(e["format"] == FORMAT and identifier(e) == run_id, "Run evidence digest mismatch")
    for key in ("previous_run", "baseline_run"):
        require(e[key] is None or (isinstance(e[key], str) and RUN_ID.fullmatch(e[key])), "Invalid run reference")
    require(isinstance(e["fingerprints"], dict) and set(e["fingerprints"]) ==
            set(md.CATALOG_PATHS) | {"record_plan"} | {"source:" + p for p in TOOLS} and
            all(is_hash(v) for v in e["fingerprints"].values()), "Invalid source fingerprints")
    require(e["fingerprints"]["record_plan"] == md.sha(e["plan"]), "Historical plan digest mismatch")
    # Historical plans are never executed. They are used only to interpret archived counts.
    rq.validate_capture(e["capture"], e["plan"])
    require(e["capture"]["schema"] == dd.canonical(e["capture"]["schema"]), "Noncanonical archived schema")
    require(rq.thresholds(e["thresholds"], e["plan"]) == e["thresholds"], "Invalid historical thresholds")
    require(isinstance(e["metadata_reviews"], list), "Invalid archived metadata reviews")
    for review in e["metadata_reviews"]:
        dd.keys(review, "category reference")
        require(all(isinstance(v, str) and 0 < len(v) <= 1024 for v in review.values()),
                "Invalid archived review reference")
    return e

def history(store):
    runs = []
    prior = None
    for path in sorted((store / "runs").iterdir()):
        if path.name.startswith(".pending-"):
            private(path, True)
            continue
        require(RUN_ID.fullmatch(path.name) is not None, "Unexpected history entry")
        private(path, True)
        e = validate_evidence(dd.read_json(private(path / "evidence.json")), path.name)
        require(e["previous_run"] == prior and (prior is None or path.name[:16] > prior[:16]),
                "History sequence or timestamp mismatch")
        runs.append((path.name, e))
        prior = path.name
    ids = {r[0] for r in runs}
    approvals = {}
    previous = None
    for path in sorted((store / "baselines").iterdir()):
        require(path.suffix == ".json" and path.stem in ids, "Unknown baseline approval")
        a = dd.read_json(private(path))
        dd.keys(a, "format run_id previous_baseline approved_at scope")
        require(a["format"] == "trustfix-baseline-approval-v1" and a["run_id"] == path.stem and
                a["previous_baseline"] == previous and a["scope"] == "STRUCTURE_AND_SOURCE_FINGERPRINTS_ONLY",
                "Baseline approval sequence mismatch")
        parse_time(a["approved_at"])
        approvals[path.stem] = a
        previous = path.stem
    current = None
    for run_id, e in runs:
        require(e["baseline_run"] == current, "Run does not refer to the expected prior baseline")
        if run_id in approvals:
            current = run_id
    return runs, current

def assess(e):
    return rq.assess(e["capture"], e["plan"], e["thresholds"])

def comparison(old, new):
    if old is None:
        return {"status": "NOT_COMPARED", "schema_changes": [], "fingerprint_changes": []}
    schema_changes = dd.compare(old["capture"]["schema"], new["capture"]["schema"])
    hashes = sorted(k for k in old["fingerprints"] if old["fingerprints"][k] != new["fingerprints"][k])
    return {"status": "DRIFT" if schema_changes or hashes else "NO_DRIFT",
            "schema_changes": schema_changes, "fingerprint_changes": hashes}

def trend(old, new):
    if old is None:
        return {"status": "NO_PREVIOUS_RUN", "changes": []}
    if (old["capture"]["plan_sha256"] != new["capture"]["plan_sha256"] or
            old["thresholds"] != new["thresholds"] or
            md.snapshot_hash(old["capture"]["schema"]) != md.snapshot_hash(new["capture"]["schema"]) or
            any(old["fingerprints"][k] != new["fingerprints"][k] for k in
                ("source:tools/capture_record_quality.php", "source:backend/app/Services/TrustFixSchemaSnapshot.php",
                 "source:tools/record_quality.py"))):
        return {"status": "NOT_COMPARABLE", "changes": []}
    previous = {r["id"]: r for r in assess(old)}
    changes = []
    for r in assess(new):
        p = previous[r["id"]]
        changes.append({"id": r["id"], "previous_status": p["status"], "current_status": r["status"],
                        "applicable_delta": r["applicable"] - p["applicable"],
                        "violation_delta": r["violations"] - p["violations"],
                        "rate_delta_pct_points": None if r["violation_rate_pct"] is None or p["violation_rate_pct"] is None
                        else round(r["violation_rate_pct"] - p["violation_rate_pct"], 4)})
    return {"status": "COMPARABLE", "changes": changes}

def build_alert(run_id, evidence, baseline, previous):
    b = comparison(baseline, evidence)
    p = comparison(previous, evidence)
    t = trend(previous, evidence)
    exceptions = []
    def add(code, level, reference):
        exceptions.append({"code": code, "level": level, "reference": reference})
    if baseline is None:
        add("BASELINE_NOT_APPROVED", "REVIEW", "baseline")
    for label, c in (("BASELINE", b), ("PREVIOUS", p)):
        if c["schema_changes"]:
            add(label + "_SCHEMA_DRIFT", "REVIEW", "schema")
        for k in c["fingerprint_changes"]:
            add(label + "_SOURCE_DRIFT", "REVIEW", k)
    if t["status"] == "NOT_COMPARABLE":
        add("TREND_NOT_COMPARABLE", "REVIEW", "record plan, schema, thresholds or capture tooling")
    for ex in evidence["metadata_reviews"]:
        add("METADATA_REVIEW", "REVIEW", ex["category"] + ": " + ex["reference"])
    for r in assess(evidence):
        if r["status"] != "PASS":
            add(r["status"], "EVIDENCE_GAP" if r["status"] in GAPS else "REVIEW", r["id"])
    for change in t["changes"]:
        # Counts and rates can diverge with volume; surface both, don't claim causal deterioration.
        if change["violation_delta"] > 0 or (change["rate_delta_pct_points"] is not None and
                                              change["rate_delta_pct_points"] > 0):
            add("VIOLATION_INCREASE", "REVIEW", change["id"])
    counts = dict(Counter(r["status"] for r in assess(evidence)))
    return {"format": "trustfix-monitor-alert-v1", "environment": rq.STAGING, "run_id": run_id,
            "captured_at": evidence["capture"]["captured_at"], "baseline_run": evidence["baseline_run"],
            "previous_run": evidence["previous_run"], "status": "REVIEW" if exceptions else "OBSERVED_CHECKS_PASS",
            "schema_sha256": md.snapshot_hash(evidence["capture"]["schema"]),
            "record_counts": counts, "baseline_comparison": b, "previous_comparison": p,
            "trend": t, "exceptions": exceptions, "live_provider_acceptance": "NOT_EVALUATED",
            "retention_compliance": "NOT_EVALUATED", "runtime_access_enforcement": "NOT_EVALUATED"}

def write_trends(path, runs):
    with os.fdopen(os.open(str(path), os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600), "w", encoding="utf-8", newline="") as f:
        columns = ["run_id", "captured_at", "baseline_run", "schema_sha256", "plan_sha256",
                   "thresholds_sha256", "comparison_to_previous"] + rq.COLUMNS
        w = csv.DictWriter(f, fieldnames=columns)
        w.writeheader()
        previous = None
        for run_id, e in runs:
            common = {"run_id": run_id, "captured_at": e["capture"]["captured_at"],
                      "baseline_run": e["baseline_run"], "schema_sha256": md.snapshot_hash(e["capture"]["schema"]),
                      "plan_sha256": e["capture"]["plan_sha256"], "thresholds_sha256": md.sha(e["thresholds"]),
                      "comparison_to_previous": trend(previous, e)["status"]}
            for row in assess(e):
                w.writerow(dict(common, **row))
            previous = e

def record(store, root, inputs, capture, overrides=None):
    catalogs, plan, fingerprints = inputs
    rq.validate_capture(capture, plan)
    require(parse_time(capture["captured_at"]) <= utc_now() + datetime.timedelta(minutes=5),
            "Capture timestamp is in the future; inspect clock")
    runs, baseline_id = history(store)
    previous_id, previous = runs[-1] if runs else (None, None)
    require(previous is None or capture["captured_at"] > previous["capture"]["captured_at"],
            "Duplicate or out-of-order capture; capture fresh evidence")
    capture = dict(capture, schema=dd.canonical(capture["schema"]),
                   results=sorted(capture["results"], key=lambda r: r["id"]))
    baseline = dict(runs).get(baseline_id)
    payload = md.build(catalogs, capture["schema"], baseline["capture"]["schema"] if baseline else None)
    reviews = [{"category": ex["category"], "reference": ex["reference"]} for ex in payload["exceptions"]
               if ex["category"] != "Schema drift"]
    e = {"format": FORMAT, "previous_run": previous_id, "baseline_run": baseline_id,
         "capture": capture, "plan": plan, "thresholds": rq.thresholds(overrides if overrides is not None else {}, plan),
         "fingerprints": fingerprints, "metadata_reviews": reviews}
    run_id = identifier(e)
    validate_evidence(e, run_id)
    md.apply_records(payload, capture, plan, e["thresholds"])
    alert = build_alert(run_id, e, baseline, previous)
    tmp = Path(tempfile.mkdtemp(prefix=".pending-", dir=str(store / "runs")))
    try:
        write_json(tmp / "evidence.json", e)
        write_json(tmp / "alert.json", alert)
        md.write_report(tmp / "dashboard", payload, root, root / md.TEMPLATE, capture["schema"])
        write_trends(tmp / "RECORD_TRENDS.csv", runs + [(run_id, e)])
        lines = ["# TrustFix staging governance monitor", "", "Capture: " + capture["captured_at"],
                 "Status: " + alert["status"], "Baseline comparison: " + alert["baseline_comparison"]["status"],
                 "Previous comparison: " + alert["previous_comparison"]["status"],
                 "Trend: " + alert["trend"]["status"], "",
                 "Record rule outcomes: " + ", ".join("{}={}".format(k,v) for k,v in sorted(alert["record_counts"].items())),
                 "", "Review exceptions: {}".format(len(alert["exceptions"])),
                 "", "See alert.json for exact metadata changes and review references, RECORD_TRENDS.csv for",
                 "per-rule history, and dashboard/DASHBOARD.html for the offline current-run dashboard.",
                 "", "Staging aggregate counts only. No live provider acceptance or runtime compliance established."]
        write_text(tmp / "MONITOR_SUMMARY.md", "\n".join(lines) + "\n")
        target = store / "runs" / run_id
        require(not target.exists(), "Run already exists")
        tmp.rename(target)
    finally:
        if tmp.exists():
            shutil.rmtree(str(tmp))
    return alert

def approve(store, run_id):
    runs, current = history(store)
    require(runs and runs[-1][0] == run_id and current != run_id,
            "Approve the latest completed run exactly once")
    # Approval acknowledges a structural/catalog baseline, even if record evidence is incomplete.
    data = {"format": "trustfix-baseline-approval-v1", "run_id": run_id, "previous_baseline": current,
            "approved_at": stamp(), "scope": "STRUCTURE_AND_SOURCE_FINGERPRINTS_ONLY"}
    fd, name = tempfile.mkstemp(prefix=".approval-", dir=str(store))
    try:
        with os.fdopen(fd, "w", encoding="utf-8") as f:
            f.write(dd.json_text(data))
        path = store / "baselines" / (run_id + ".json")
        require(not path.exists(), "Approval already exists")
        os.rename(name, str(path))
    finally:
        if os.path.exists(name):
            os.unlink(name)
    return data

def capture_staging(root, php):
    home = Path.home().resolve()
    admin = home / "trustfix-staging/admin"
    require(root.parent == admin and (root / ".git").is_file(), "Capture requires a private staging Git worktree")
    clean = subprocess.check_output(["git", "-C", str(root), "status", "--porcelain", "--untracked-files=all"],
                                    stderr=subprocess.DEVNULL)
    require(not clean, "Capture requires a clean Git worktree")
    php = Path(php)
    require(php.is_absolute() and php.is_file() and os.access(str(php), os.X_OK), "Specify the absolute PHP CLI executable")
    backend = home / "trustfix-staging/current/backend"
    result = subprocess.run([str(php), str(root / rq.RUNNER), "--backend=" + str(backend),
                             "--expect-database=lakehous_trustfix_stage", "--acknowledge-staging-read-only"],
                            cwd=str(root), stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=180)
    require(result.returncode == 0 and 0 < len(result.stdout) <= 16*1024*1024,
            "Guarded staging capture failed; inspect PHP runner privately")
    # Do not print PHP stdout or stderr (capture is private).
    import json
    def pairs(items):
        d = dict(items)
        require(len(d) == len(items), "Duplicate capture key")
        return d
    return json.loads(result.stdout.decode("utf-8"), object_pairs_hook=pairs)

def show(alert):
    print("{}: {} | {} | {} review exceptions".format(alert["environment"], alert["status"],
          alert["captured_at"], len(alert["exceptions"])))
    print("Run: " + alert["run_id"])
    return 1 if alert["status"] == "REVIEW" else 0

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    sub = parser.add_subparsers(dest="action")
    c = sub.add_parser("check")
    c.add_argument("--root", default=str(ROOT))
    for action in ("record", "capture", "approve", "status"):
        p = sub.add_parser(action)
        p.add_argument("--store", required=True)
        if action in ("record", "capture"):
            p.add_argument("--thresholds")
        if action == "record":
            p.add_argument("--record-capture", required=True)
        if action == "capture":
            p.add_argument("--php", required=True)
            p.add_argument("--acknowledge-staging-read-only", action="store_true", required=True)
        if action == "approve":
            p.add_argument("--run", required=True)
            p.add_argument("--acknowledge-baseline", action="store_true", required=True)
        if action == "status":
            p.add_argument("--max-age-hours", default=36, type=int)
    args = parser.parse_args()
    if args.action == "check":
        load_inputs(safe_path(args.root))
        print("PASS: monitoring inputs and pinned aggregate capture plan. No database access.")
        return 0
    require(args.action is not None, "Choose a monitor command")
    root = ROOT
    admin = safe_path(Path.home() / "trustfix-staging/admin")
    store = safe_path(args.store)
    require(store.parent == admin and store != root and not (store / ".git").exists(),
            "Use a dedicated owner-only history directory directly under staging/admin")
    with locked(store, create=args.action in ("record", "capture")):
        if args.action == "approve":
            approve(store, args.run)
            print("Baseline approved for structure and source fingerprints only; historical reports unchanged.")
            return 0
        if args.action == "status":
            require(1 <= args.max_age_hours <= 8760, "Invalid freshness window")
            runs, baseline = history(store)
            require(runs, "No completed history")
            run_id, e = runs[-1]
            age = utc_now() - parse_time(e["capture"]["captured_at"])
            # Recompute from validated evidence and archived baseline comparisons; current catalog may have changed.
            by_id = dict(runs)
            alert = build_alert(run_id, e, by_id.get(e["baseline_run"]), by_id.get(e["previous_run"]))
            require(alert == dd.read_json(private(store / "runs" / run_id / "alert.json")),
                    "Alert does not match history evidence")
            code = show(alert)
            print("Currently approved baseline: " + (baseline or "NONE"))
            if age > datetime.timedelta(hours=args.max_age_hours) or age < -datetime.timedelta(minutes=5):
                print("REVIEW: latest capture is outside the freshness window.")
                code = 1
            return code
        inputs = load_inputs(root)
        overrides = dd.read_json(private(args.thresholds)) if args.thresholds else None
        # Validate history before starting any database operation.
        history(store)
        rq.thresholds(overrides if overrides is not None else {}, inputs[1])
        raw = (capture_staging(root, args.php) if args.action == "capture"
               else dd.read_json(private(args.record_capture)))
        if args.action == "capture":
            require(abs((utc_now() - parse_time(raw["captured_at"])).total_seconds()) <= 300,
                    "Capture is not fresh")
            require(load_inputs(root)[2] == inputs[2], "Source fingerprints changed during capture")
        return show(record(store, root, inputs, raw, overrides))

if __name__ == "__main__":
    os.umask(0o077)
    try:
        sys.exit(main())
    except Exception:
        # No exception dumps, sensitive values, paths or raw capture contents in cron mail.
        print("STOP: governance monitor could not complete; check permissions, inputs, history and staging guard privately.",
              file=sys.stderr)
        sys.exit(2)
