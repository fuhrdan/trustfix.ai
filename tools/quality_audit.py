#!/usr/bin/env python3
"""Offline data quality metadata checks and synthetic-only logical fixtures (Python 3.6+)."""
import argparse
from collections import Counter
import hashlib
import json
import os
from pathlib import Path
import re
import sqlite3
import sys

import data_dictionary as dd

ROOT = Path(__file__).resolve().parents[1]
REL = Path("docs/data-governance/quality/rule_catalog.json")
STRUCTURAL = {"not_null", "unique", "foreign_key", "unsigned_integer"}
LOGICAL = {"minimum", "allowed_values", "lte"}


def require(ok, message):
    if not ok:
        raise ValueError(message)


def safe_source(root, rel):
    require(isinstance(rel, str) and re.fullmatch(r"backend/(?:app|database/migrations)/[A-Za-z0-9_/.-]+\.php", rel),
            "Invalid source evidence path")
    p = root / rel
    require(".." not in Path(rel).parts and p.resolve() == p and p.is_file(),
            "Missing or unsafe source evidence")
    return p


def validate_catalog(data, annotations, root=None):
    dd.keys(data, "format evidence rules")
    require(data["format"] == "trustfix-quality-v1", "Invalid quality format")
    evidence = data["evidence"]
    require(isinstance(evidence, dict) and evidence, "Missing source evidence")
    require(isinstance(data["rules"], list) and data["rules"], "Missing rules")
    seen = set()
    used = set()

    def columns(t, names):
        dd.name(t)
        require(isinstance(names, list) and names, "Empty field reference")
        for c in names:
            dd.name(c)
            note = annotations.get(t, {}).get("columns", {}).get(c)
            require(note is not None and note["classification"] != "Unclassified",
                    "Missing or unclassified dictionary field")
        require(len(set(names)) == len(names), "Duplicate columns")

    for r in data["rules"]:
        dd.keys(r, "id table columns kind evidence description params fixtures")
        require(isinstance(r["id"], str) and re.fullmatch(r"[A-Z]{3}-[0-9]{2}", r["id"]) and r["id"] not in seen,
                "Invalid or duplicate rule ID")
        seen.add(r["id"])
        columns(r["table"], r["columns"])
        require(isinstance(r["description"], str) and r["description"].strip(), "Missing rationale")
        require(r["evidence"] in evidence, "Missing rule evidence")
        used.add(r["evidence"])
        kind, params, f = r["kind"], r["params"], r["fixtures"]
        require(kind in STRUCTURAL | LOGICAL, "Unknown rule kind")
        if kind in STRUCTURAL:
            require(f is None, "Unexpected structural fixture")
            if kind == "foreign_key":
                dd.keys(params, "target_table target_columns delete_rule")
                columns(params["target_table"], params["target_columns"])
                require(len(r["columns"]) == len(params["target_columns"]), "Mismatched FK arity")
                require(params["delete_rule"] in ("CASCADE", "RESTRICT", "NO ACTION", "SET NULL"), "Invalid delete rule")
            else:
                require(params == {}, "Unexpected structural params")
        else:
            expected = {"minimum": "minimum nullable", "allowed_values": "values nullable", "lte": "nullable"}[kind]
            dd.keys(params, expected)
            require(type(params["nullable"]) is bool, "Invalid null policy")
            require(len(r["columns"]) == (2 if kind == "lte" else 1), "Invalid logical arity")
            if kind == "minimum":
                require(type(params["minimum"]) is int and abs(params["minimum"]) <= 10**9, "Invalid minimum")
            if kind == "allowed_values":
                v = params["values"]
                require(isinstance(v, list) and v and all(isinstance(x, str) and re.fullmatch(r"[a-z_]{1,32}", x) for x in v)
                        and len(set(v)) == len(v), "Invalid allowed values")
            dd.keys(f, "valid invalid")
            for rows in f.values():
                require(isinstance(rows, list) and 0 < len(rows) <= 100, "Invalid fixture set")
                for row in rows:
                    require(isinstance(row, list) and len(row) == len(r["columns"]), "Invalid fixture row")
                    for value in row:
                        require(value is None or (isinstance(value, str) and re.fullmatch(r"[a-z_]{1,32}", value)
                                if kind == "allowed_values" else type(value) is int and abs(value) <= 10**9 or value is None),
                                "Invalid synthetic fixture value")
    require(set(evidence) == used, "Unused evidence")
    for rel, expected in evidence.items():
        require(isinstance(expected, str) and re.fullmatch(r"[0-9a-f]{64}", expected), "Invalid source hash")
        if root is not None:
            actual = hashlib.sha256(safe_source(root, rel).read_bytes()).hexdigest()
            require(actual == expected, "Source drift: " + rel)
    return data


def schema_result(r, tables):
    table = tables.get(r["table"])
    if table is None:
        return False
    cols = {c["name"]: c for c in table["columns"]}
    names, kind, p = r["columns"], r["kind"], r["params"]
    if any(c not in cols for c in names):
        return False
    if kind == "not_null":
        return all(not cols[c]["nullable"] for c in names)
    if kind == "unsigned_integer":
        return all(re.fullmatch(r"(?:tinyint|smallint|mediumint|int|bigint)(?:\([0-9]+\))? unsigned", cols[c]["type"]) for c in names)
    if kind == "unique":
        # Exact ordered tuple, never a prefix, expression index or longer unique key.
        return any(k["unique"] and [c["name"] for c in k["columns"]] == names
                   and all(c["prefix_length"] is None for c in k["columns"]) for k in table["indexes"])
    if kind == "foreign_key":
        return any(not k["external"] and k["target_table"] == p["target_table"]
                   and [c["column"] for c in k["columns"]] == names
                   and [c["target_column"] for c in k["columns"]] == p["target_columns"]
                   and k["delete_rule"] == p["delete_rule"] for k in table["foreign_keys"])
    raise ValueError("Not a structural rule")


def synthetic_count(r, rows):
    # Only fixed catalog specimens, fixed table, generated column aliases, bound parameters.
    p = r["params"]
    cols = ["c" + str(i) for i in range(len(r["columns"]))]
    any_null = " OR ".join(c + " IS NULL" for c in cols)
    kind = r["kind"]
    if kind == "minimum":
        invalid, values = cols[0] + " < ?", [p["minimum"]]
    elif kind == "allowed_values":
        values = p["values"]
        invalid = cols[0] + " NOT IN (" + ",".join("?" for _ in values) + ")"
    elif kind == "lte":
        invalid, values = cols[0] + " > " + cols[1], []
    else:
        raise ValueError("Not a logical rule")
    predicate = ("NOT (" + any_null + ") AND (" + invalid + ")") if p["nullable"] else ("(" + any_null + ") OR (" + invalid + ")")
    con = sqlite3.connect(":memory:")
    try:
        con.execute("CREATE TABLE specimen (" + ",".join(cols) + ")")
        con.executemany("INSERT INTO specimen VALUES (" + ",".join("?" for _ in cols) + ")", rows)
        return con.execute("SELECT COUNT(*) FROM specimen WHERE " + predicate, values).fetchone()[0]
    finally:
        con.close()


def fixtures(data):
    # Test each specimen independently: a swapped good/bad pair cannot mask a faulty predicate.
    result = []
    for r in data["rules"]:
        if r["kind"] not in LOGICAL:
            continue
        failed = sum(synthetic_count(r, [row]) != expected
                     for key, expected in (("valid", 0), ("invalid", 1)) for row in r["fixtures"][key])
        result.append({"id": r["id"], "status": "FAIL" if failed else "PASS",
                       "cases": len(r["fixtures"]["valid"]) + len(r["fixtures"]["invalid"]),
                       "failed": failed})
    return result


def audit(data, snapshot, annotations):
    canonical = dd.canonical(snapshot)
    tables = {t["name"]: t for t in canonical["tables"]}
    enriched = dd.enrich(canonical, annotations)
    missing = sum(r["annotation_status"] == "review_required" for r in enriched)
    results = []
    for r in data["rules"]:
        status = ("PASS" if schema_result(r, tables) else "FAIL") if r["kind"] in STRUCTURAL else "NOT_EVALUATED"
        results.append({"id": r["id"], "table": r["table"], "kind": r["kind"], "status": status})
    return {"format": "trustfix-quality-report-v1", "scope": "offline schema metadata only",
            "tables": len(tables), "fields": len(enriched), "unclassified_or_unannotated": missing,
            "counts": dict(Counter(r["status"] for r in results)), "results": results,
            "record_quality": "NOT_EVALUATED"}


def save_report(out, report, root):
    out = Path(out).absolute()
    require(out.parent.resolve() == out.parent and out.resolve() == out and out != root and root not in out.parents,
            "Use a fresh private report directory outside the repository")
    out.mkdir(mode=0o700)
    path = out / "quality_report.json"
    with os.fdopen(os.open(str(path), os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600), "w") as f:
        f.write(dd.json_text(report))
    with os.fdopen(os.open(str(out / "QUALITY_REPORT.md"), os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600), "w") as f:
        f.write("# Offline schema quality report\n\nNo database rows were read; record quality is NOT_EVALUATED.\n\n")
        f.write("Tables/views: {} | Fields: {} | Unclassified/unannotated: {}\n\n".format(
            report["tables"], report["fields"], report["unclassified_or_unannotated"]))
        f.write("| Rule | Table | Kind | Status |\n|---|---|---|---|\n")
        for r in report["results"]:
            f.write("| {id} | {table} | {kind} | {status} |\n".format(**r))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("action", choices=("check", "fixtures", "audit"))
    parser.add_argument("--root", default=str(ROOT))
    parser.add_argument("--catalog")
    parser.add_argument("--snapshot")
    parser.add_argument("--out")
    args = parser.parse_args()
    root = Path(args.root).resolve()
    require((args.action == "audit") == bool(args.snapshot), "Only audit accepts and requires a snapshot")
    require(not args.out or args.action == "audit", "Only audit accepts an output directory")
    annotations = dd.annotations(root / "docs/data-governance/annotations.json")
    data = validate_catalog(dd.read_json(args.catalog or root / REL), annotations, root)
    print("PASS: {} rules, {} source hashes and dictionary references.".format(len(data["rules"]), len(data["evidence"])))
    if args.action == "check":
        return 0
    if args.action == "fixtures":
        results = fixtures(data)
        for r in results:
            print("{status}: {id} ({cases} synthetic cases)".format(**r))
        print("Synthetic SQL predicate validation only; no customer records or provider calls.")
        return int(any(r["failed"] for r in results))
    report = audit(data, dd.read_json(args.snapshot), annotations)
    for r in report["results"]:
        if r["status"] == "FAIL":
            print("FAIL: {id} {table} {kind}".format(**r))
    print("Metadata: {} tables/views, {} fields; {} annotations require review.".format(
        report["tables"], report["fields"], report["unclassified_or_unannotated"]))
    print("Rules: " + ", ".join("{}={}".format(k, v) for k, v in sorted(report["counts"].items())))
    print("Record quality: NOT_EVALUATED. No database or provider access.")
    if args.out:
        save_report(args.out, report, root)
        print("Private report written.")
    return int(bool(report["counts"].get("FAIL") or report["unclassified_or_unannotated"]))


if __name__ == "__main__":
    try:
        sys.exit(main())
    except (ValueError, OSError, KeyError, TypeError, sqlite3.Error) as exc:
        # Do not echo snapshot or specimen values on malformed input.
        print("STOP: {}".format(str(exc) if isinstance(exc, ValueError) and not isinstance(exc, json.JSONDecodeError)
                                else type(exc).__name__), file=sys.stderr)
        sys.exit(1)
