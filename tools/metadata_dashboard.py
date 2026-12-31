#!/usr/bin/env python3
"""Build a private offline dashboard from TrustFix schema metadata and reviewed catalogs."""
import argparse
import base64
from collections import Counter
import csv
import hashlib
import json
import os
from pathlib import Path
import re
import sys

import data_dictionary as dd
import governance_audit as ga
import integration_contracts as ic
import quality_audit as qa

ROOT = Path(__file__).resolve().parents[1]
GOV = Path("docs/data-governance")
TEMPLATE = GOV / "dashboard/dashboard.html"
CATALOG_PATHS = {"dictionary": GOV / "annotations.json", "integration": ic.CATALOG,
                 "integration_evidence": ic.EVIDENCE, "quality": GOV / "quality/rule_catalog.json",
                 "governance": ga.CATALOG, "migration_inventory": GOV / "source_inventory.json"}
DATA_TOKEN = "__TRUSTFIX_METADATA_JSON__"
CSP_TOKEN = "__TRUSTFIX_SCRIPT_HASH__"


def require(ok, message):
    if not ok:
        raise ValueError(message)


def sha(data):
    return hashlib.sha256(dd.json_text(data).encode("utf-8")).hexdigest()


def read_catalogs(root):
    """Validate authoritative metadata inputs without using database or provider clients."""
    parsed = {k: dd.read_json(root / p) for k, p in CATALOG_PATHS.items()}
    ann = dd.annotations(root / CATALOG_PATHS["dictionary"])
    require(dd.source_inventory(root / "backend/database/migrations") == parsed["migration_inventory"],
            "Migration inventory drift: review source before generating dashboard")
    integration = ic.validate(parsed["integration"], ann, parsed["integration_evidence"], root)
    quality = qa.validate_catalog(parsed["quality"], ann, root)
    governance = ga.validate_catalog(parsed["governance"], ann, parsed["integration"])
    return {"annotations": ann, "integration": parsed["integration"], "integration_counts": integration,
            "quality": quality, "governance": parsed["governance"], "governance_counts": governance,
            "source_hashes": {k: sha(v) for k, v in parsed.items()},
            "migration_count": len(parsed["migration_inventory"]["migrations"])}


def snapshot_hash(snapshot):
    return sha(dd.canonical(snapshot))


def physical_refs(snapshot):
    return {t["name"] + "." + c["name"] for t in snapshot["tables"] for c in t["columns"]}


def build(catalogs, snapshot, baseline=None):
    """Recompute the preceding milestones on one consistent offline snapshot."""
    s = dd.canonical(snapshot)
    ann = catalogs["annotations"]
    integration = catalogs["integration"]
    governance = catalogs["governance"]
    fields = dd.enrich(s, ann)
    coverage = ga.audit(governance, ann, integration, s)
    quality = qa.audit(catalogs["quality"], s, ann)
    fixtures = qa.fixtures(catalogs["quality"])
    actual = physical_refs(s)
    q_by_id = {r["id"]: r for r in quality["results"]}
    f_by_id = {r["id"]: r for r in fixtures}
    qrows = []
    for rule in catalogs["quality"]["rules"]:
        item = q_by_id[rule["id"]]
        f = f_by_id.get(rule["id"])
        qrows.append({"id": item["id"], "table": item["table"], "kind": item["kind"],
                      "columns": ", ".join(rule["columns"]), "description": rule["description"],
                      "evidence": rule["evidence"], "status": item["status"],
                      "fixture_status": f["status"] if f else "NOT_APPLICABLE",
                      "fixture_cases": f["cases"] if f else 0})
    t_rows = []
    groups = {}
    for t in s["tables"]:
        name = t["name"]
        meta = ann.get(name, {})
        domain = meta.get("domain", "Unassigned")
        g = groups.setdefault(domain, {"domain": domain, "tables": 0, "fields": 0, "annotated": 0})
        g["tables"] += 1
        g["fields"] += len(t["columns"])
        t_rows.append({"name": name, "kind": t["kind"], "domain": domain,
                       "fields": len(t["columns"]), "classification": meta.get("classification", "Unclassified"),
                       "description": meta.get("description", "Review required"),
                       "indexes": len(t["indexes"]), "foreign_keys": len(t["foreign_keys"])})
    for row in fields:
        known = row["annotation_status"] == "proposed"
        groups[row["domain"]]["annotated"] += int(known)
        table_meta = ann.get(row["table"], {})
        row["effective_classification"] = (ga.effective_class(table_meta["classification"], row["classification_proposed"])
                                            if known and table_meta["classification"] != "Unclassified" else "Restricted")
        gov = governance["tables"].get(row["table"], {})
        row["retention_profile"] = gov.get("retention_profile", "Review required")
        row["field_override"] = governance["field_controls"].get(row["table"] + "." + row["column"], "")
    # One row per declared foreign key (ordered column tuple); no inferred cardinalities.
    relationships = []
    for t in s["tables"]:
        for k in t["foreign_keys"]:
            relationships.append({"child": t["name"], "key": k["name"],
                                  "source": ", ".join(c["column"] for c in k["columns"]),
                                  "parent": "External schema (redacted)" if k["external"] else k["target_table"],
                                  "target": ", ".join(c["target_column"] or "(redacted)" for c in k["columns"]),
                                  "delete_rule": k["delete_rule"], "update_rule": k["update_rule"],
                                  "external": k["external"]})

    mappings = []
    flows = []
    missing_refs = set()
    all_refs = set()
    for f in integration["flows"]:
        flow_missing = set()
        for r in f["mappings"]:
            refs = {p[3:] for p in r["source"] + [r["target"]] if p.startswith("db:")}
            all_refs |= refs
            missing = refs - actual
            flow_missing |= missing
            mappings.append({"flow": f["id"], "system": f["system"], "direction": f["direction"],
                             "source": "; ".join(r["source"]), "target": r["target"],
                             "transform": r["transform"], "validation": r["validation"],
                             "classification": r["classification"], "requirement": r["requirement"],
                             "physical_status": "MISSING_COLUMN" if missing else
                                                "PASS" if refs else "NO_DATABASE_REFERENCE",
                             "missing_columns": ", ".join(sorted(missing))})
        missing_refs |= flow_missing
        flows.append(dict({k: f[k] for k in ("id", "system", "direction", "version", "authority",
                                        "description", "identity", "failure", "validation", "boundary", "reconciliation", "evidence")},
                                        mapping_count=len(f["mappings"]), missing_columns=sorted(flow_missing),
                                        schema_status="REVIEW" if flow_missing else "PASS"))
    # Resolve the proposed owner/steward labels for observed table coverage.
    domains = governance["domains"]
    roles = governance["roles"]
    gov_rows = []
    for t in coverage["table_coverage"]:
        p = governance["retention_profiles"][t["retention_profile"]]
        gov_rows.append(dict(t, owner_label=roles[t["owner"]]["label"],
                             steward_label=roles[t["steward"]]["label"], retention_label=p["label"],
                             review_trigger=p["trigger"], candidate_days=p["candidate_days_after_trigger"],
                             disposition=p["disposition"], review_requirements=p["review_requirements"],
                             policy_status=ga.STATUS))
    access = []
    for name, d in sorted(domains.items()):
        for route in d["access_routes"]:
            access.append(dict(route, domain=name, role_label=roles[route["role"]]["label"],
                               operations=", ".join(route["operations"])))
    profiles = [dict(p, id=name) for name, p in sorted(governance["retention_profiles"].items())]
    copies = [dict(p, id=name, owner_label=roles[p["owner"]]["label"],
                   flow_count=len(p["flow_ids"])) for name, p in sorted(governance["copy_surfaces"].items())]
    current_hash = snapshot_hash(s)
    comparison = {"status": "NOT_COMPARED", "baseline_sha256": None, "current_sha256": current_hash,
                  "changes": [], "counts": {}, "scope": "Operator must supply comparable same-environment snapshots."}
    if baseline is not None:
        b = dd.canonical(baseline)
        changes = dd.compare(b, s)
        old_hash = snapshot_hash(b)
        comparison.update(status="DRIFT" if changes else "NO_DRIFT", baseline_sha256=old_hash,
                          changes=[{"kind": c.split(" ", 1)[0], "detail": c} for c in changes],
                          counts=dict(Counter(c.split(" ", 1)[0] for c in changes)),
                          scope="Canonical structural comparison only; environment and independent capture not verified.")

    exceptions = []
    def add(category, ref, detail):
        exceptions.append({"category": category, "reference": ref, "detail": detail, "status": "REVIEW_REQUIRED"})
    for row in fields:
        if row["annotation_status"] == "review_required":
            add("Dictionary coverage", row["table"] + "." + row["column"],
                "Definition/classification review required; handle as Restricted.")
    for ref in coverage["uncovered_tables"]:
        add("Governance coverage", ref, "No table governance coverage.")
    # Group by condition, not by duplicate dictionary gap: an uncovered field is independently a governance issue.
    for ref in coverage["uncovered_fields"]:
        add("Governance coverage", ref, "Observed field has no proposed governance coverage.")
    for q in qrows:
        if q["status"] == "FAIL":
            add("Structural quality", q["id"], q["table"] + ": " + q["description"])
        if q["fixture_status"] == "FAIL":
            add("Synthetic predicate", q["id"], "One or more built-in synthetic cases failed.")
    for ref in sorted(missing_refs):
        add("Mapped column coverage", ref, "Mapped database column absent from the supplied snapshot.")
    for c in comparison["changes"]:
        add("Schema drift", c["kind"], c["detail"])
    annotated = sum(row["annotation_status"] == "proposed" for row in fields)
    summary = {"tables": len(s["tables"]), "fields": len(fields), "annotated": annotated,
               "annotation_gaps": len(fields)-annotated, "relationships": len(relationships),
               "classifications": dict(Counter(row["classification_proposed"] for row in fields)),
               "effective_handling": dict(Counter(row["effective_classification"] for row in fields)),
               "quality_counts": quality["counts"], "fixture_counts": dict(Counter(r["status"] for r in fixtures)),
               "fixture_cases": sum(r["cases"] for r in fixtures),
               "integration": dict(catalogs["integration_counts"], observed_mapped_columns=len(all_refs - missing_refs),
                                   missing_mapped_columns=len(missing_refs),
                                   physical_status="REVIEW" if missing_refs else "PASS"),
               "governance": {k: coverage[k] for k in ("covered_tables", "covered_fields", "candidate_fields_not_observed",
                                                     "candidate_tables_not_observed", "observed_field_overrides",
                                                     "policy_status", "approval_status", "catalog")},
               "exception_count": len(exceptions), "exception_counts": dict(Counter(e["category"] for e in exceptions)),
               "schema_comparison": {k: comparison[k] for k in ("status", "baseline_sha256", "current_sha256", "counts")},
               "record_quality": "NOT_EVALUATED", "runtime_access_enforcement": "NOT_EVALUATED",
               "retention_compliance": "NOT_EVALUATED",
               "live_provider_acceptance": "NOT_EVALUATED",
               "source_hashes": catalogs["source_hashes"], "migration_count": catalogs["migration_count"]}
    return {"format": "trustfix-dashboard-v1", "source_kind": "OFFLINE_SCHEMA_SNAPSHOT",
            "summary": summary, "tables": t_rows, "fields": fields, "domains": sorted(groups.values(), key=lambda x:x["domain"]),
            "relationships": relationships, "flows": flows, "mappings": mappings, "quality": qrows,
            "governance": gov_rows, "access_routes": access, "retention_profiles": profiles, "copy_surfaces": copies,
            "field_controls": governance["field_control_profiles"], "comparison": comparison, "exceptions": exceptions}


def template_text(path):
    path = Path(path).absolute()
    require(path.resolve() == path and path.is_file(), "Missing or symlinked dashboard template")
    t = path.read_text(encoding="utf-8")
    require(t.count(DATA_TOKEN) == t.count(CSP_TOKEN) == 1, "Invalid dashboard template placeholders")
    matches = re.findall(r"<script>(.*?)</script>", t, flags=re.S)
    require(len(matches) == 1, "Expected one fixed executable script")
    script_hash = base64.b64encode(hashlib.sha256(matches[0].encode("utf-8")).digest()).decode("ascii")
    return t, script_hash


def html_data(payload):
    # Script data is inert, and no input can close its script element or create markup.
    return (json.dumps(payload, sort_keys=True, ensure_ascii=True, separators=(",", ":"))
            .replace("&", "\\u0026").replace("<", "\\u003c").replace(">", "\\u003e"))


def render(payload, template):
    t, script_hash = template_text(template)
    return t.replace(CSP_TOKEN, script_hash).replace(DATA_TOKEN, html_data(payload))


def private_open(out, name):
    return os.fdopen(os.open(str(out / name), os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600),
                     "w", encoding="utf-8", newline="")


def csv_export(out, name, rows, columns):
    with private_open(out, name) as f:
        w = csv.writer(f)
        w.writerow(columns)
        for row in rows:
            w.writerow([dd.safe_cell(row.get(c, "")) for c in columns])


def management_summary(payload):
    s = payload["summary"]
    q, g, i = s["quality_counts"], s["governance"], s["integration"]
    lines = ["# TrustFix data governance dashboard — management summary", "",
             "Offline structural metadata only; no customer records, actual access enforcement, retention compliance or live provider acceptance evaluated.", "",
             "| Measure | Result |", "|---|---|",
             "| Observed tables/views | {} |".format(s["tables"]),
             "| Annotated observed fields | {}/{} |".format(s["annotated"], s["fields"]),
             "| Governance covered fields | {}/{} |".format(g["covered_fields"], s["fields"]),
             "| Structural quality | {} PASS / {} FAIL |".format(q.get("PASS",0), q.get("FAIL",0)),
             "| Logical record quality | {} NOT_EVALUATED |".format(q.get("NOT_EVALUATED",0)),
             "| Synthetic predicate tests | {} PASS / {} FAIL |".format(s["fixture_counts"].get("PASS",0), s["fixture_counts"].get("FAIL",0)),
             "| Integration physical coverage | {}/{} mapped columns |".format(i["observed_mapped_columns"], i["database_columns"]),
             "| Schema comparison | {} |".format(s["schema_comparison"]["status"]),
             "| Review items (not unique incidents) | {} |".format(s["exception_count"]),
             "| Policy status | PROPOSED_NOT_ENFORCED |", "",
             "Source-candidate fields absent from observed snapshot: {} (not automatically errors).".format(g["candidate_fields_not_observed"]),
             "Canonical snapshot SHA-256: " + s["schema_comparison"]["current_sha256"],
             "", "## Review items", ""]
    if payload["exceptions"]:
        lines += ["- {} — {}: {}".format(dd.markdown(e["category"]), dd.markdown(e["reference"]), dd.markdown(e["detail"]))
                  for e in payload["exceptions"]]
    else:
        lines.append("No review items detected in evaluated metadata controls. This does not establish record quality, runtime compliance or production readiness.")
    return "\n".join(lines) + "\n"


def write_report(out, payload, root, template):
    out = Path(out).absolute()
    require(out.resolve() == out and out.parent.resolve() == out.parent and out != root and root not in out.parents,
            "Use a fresh private output directory outside the repo")
    page = render(payload, template)  # validate before creating any outputs
    out.mkdir(mode=0o700)
    with private_open(out, "DASHBOARD.html") as f:
        f.write(page)
    with private_open(out, "dashboard_summary.json") as f:
        f.write(dd.json_text({"format": "trustfix-dashboard-summary-v1", "source_kind": payload["source_kind"],
                              "summary": payload["summary"]}))
    with private_open(out, "MANAGEMENT_SUMMARY.md") as f:
        f.write(management_summary(payload))
    csv_export(out, "DATA_DICTIONARY.csv", payload["fields"],
               ["table", "column", "type", "nullable", "key", "references", "domain", "description",
                "classification_proposed", "effective_classification", "owner_proposed", "annotation_status",
                "retention_profile", "field_override"])
    csv_export(out, "INTEGRATION_MAPPINGS.csv", payload["mappings"],
               ["flow", "system", "direction", "source", "target", "transform", "validation",
                "classification", "requirement", "physical_status", "missing_columns"])
    csv_export(out, "RECONCILIATION_QUEUE.csv", payload["exceptions"],
               ["category", "reference", "detail", "status"])


def main():
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument("action", choices=("check", "generate"))
    p.add_argument("--root", default=str(ROOT))
    p.add_argument("--template")
    p.add_argument("--snapshot")
    p.add_argument("--baseline", help="Optional prior same-environment structural snapshot")
    p.add_argument("--out")
    args = p.parse_args()
    root = Path(args.root).resolve()
    template = Path(args.template).absolute() if args.template else root / TEMPLATE
    require((args.action == "generate") == bool(args.snapshot) == bool(args.out),
            "Generate requires --snapshot and --out; check has neither")
    require(not args.baseline or args.action == "generate", "--baseline applies only to generate")
    catalogs = read_catalogs(root)
    template_text(template)
    print("PASS: catalogs, source evidence, migration inventory and dashboard template validated.")
    if args.action == "check":
        return 0
    snapshot = dd.read_json(args.snapshot)
    baseline = dd.read_json(args.baseline) if args.baseline else None
    payload = build(catalogs, snapshot, baseline)
    write_report(args.out, payload, root, template)
    s = payload["summary"]
    print("Snapshot: {tables} tables/views, {annotated}/{fields} annotated fields.".format(**s))
    print("Structural controls: {} PASS, {} FAIL; {} logical NOT_EVALUATED.".format(
        s["quality_counts"].get("PASS",0), s["quality_counts"].get("FAIL",0), s["quality_counts"].get("NOT_EVALUATED",0)))
    print("Integration mapped columns: {observed_mapped_columns}/{database_columns} present.".format(**s["integration"]))
    print("Governance coverage: {}/{} fields. Policy PROPOSED_NOT_ENFORCED.".format(s["governance"]["covered_fields"],s["fields"]))
    print("Comparison: {}; review items: {}.".format(s["schema_comparison"]["status"], s["exception_count"]))
    print("Private dashboard and exports written. No database, provider or record access.")
    return int(bool(s["exception_count"]))


if __name__ == "__main__":
    try:
        sys.exit(main())
    except (ValueError, TypeError, KeyError, OSError, AttributeError) as exc:
        print("STOP: " + (str(exc) if isinstance(exc, ValueError) and not isinstance(exc, json.JSONDecodeError)
                         else type(exc).__name__), file=sys.stderr)
        sys.exit(1)
