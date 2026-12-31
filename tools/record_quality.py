#!/usr/bin/env python3
"""Compile the fixed logical catalog into aggregate-only SQL; validate staging captures offline."""
import argparse
from collections import Counter
import datetime
import hashlib
from pathlib import Path
import re
import sqlite3
import sys

import data_dictionary as dd
import quality_audit as qa

ROOT = Path(__file__).resolve().parents[1]
PLAN = Path("docs/data-governance/quality/record_query_plan.json")
RUNNER = Path("tools/capture_record_quality.php")
CATALOG = qa.REL
STAGING = "LAKEHOUSE_STAGING"
MAX_ROWS = 10**12
DEFAULT = {"max_violations": 0, "max_violation_bps": 0, "min_applicable": 1}
COLUMNS = ["id", "table", "kind", "total", "applicable", "excluded_null", "violations",
           "violation_rate_pct", "status", "max_violations", "max_violation_bps", "min_applicable"]


def require(ok, message):
    if not ok:
        raise ValueError(message)


def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()


def quoted(name):
    dd.name(name)
    return "`" + name + "`"


def compile_rule(rule):
    """Portable aggregate SELECT (MySQL/MariaDB + SQLite test specimens)."""
    cols = [quoted(c) for c in rule["columns"]]
    null = "(" + " OR ".join(c + " IS NULL" for c in cols) + ")"
    p = rule["params"]
    applicable = "NOT " + null if p["nullable"] else "1=1"
    if rule["kind"] == "minimum":
        invalid, params = cols[0] + " < ?", [p["minimum"]]
    elif rule["kind"] == "allowed_values":
        # HEX compares bytes rather than the database's case-insensitive or padded collation.
        invalid, params = "HEX(" + cols[0] + ") NOT IN (" + ",".join("HEX(?)" for _ in p["values"]) + ")", p["values"]
    elif rule["kind"] == "lte":
        invalid, params = cols[0] + " > " + cols[1], []
    else:
        raise ValueError("Unsupported logical rule")
    violation = "(" + applicable + ") AND (" + invalid + ")" if p["nullable"] else null + " OR (" + invalid + ")"
    sql = ("SELECT COUNT(*) AS total, "
           "COALESCE(SUM(CASE WHEN " + applicable + " THEN 1 ELSE 0 END),0) AS applicable, "
           "COALESCE(SUM(CASE WHEN " + violation + " THEN 1 ELSE 0 END),0) AS violations "
           "FROM " + quoted(rule["table"]))
    return {"id": rule["id"], "table": rule["table"], "columns": rule["columns"], "kind": rule["kind"],
            "nullable": p["nullable"], "sql": sql, "params": params}


def compile_plan(catalog, catalog_hash):
    return {"format": "trustfix-record-plan-v1", "catalog_sha256": catalog_hash,
            "rules": [compile_rule(r) for r in catalog["rules"] if r["kind"] in qa.LOGICAL]}


def load_plan(root, plan_path=None, runner_path=None):
    catalog = qa.validate_catalog(dd.read_json(root / CATALOG),
                                  dd.annotations(root / "docs/data-governance/annotations.json"), root)
    expected = compile_plan(catalog, digest(root / CATALOG))
    plan_path = plan_path or root / PLAN
    runner_path = runner_path or root / RUNNER
    actual = dd.read_json(plan_path)
    require(actual == expected and len(actual["rules"]) == 13, "Record plan differs from reviewed logical catalog")
    runner = runner_path.read_text(encoding="utf-8")
    require("const PLAN_SHA256 = '" + digest(plan_path) + "';" in runner, "PHP plan hash pin mismatch")
    return actual


def compatible_schema(snapshot, plan):
    tables = {t["name"]: t for t in dd.canonical(snapshot)["tables"]}
    for r in plan["rules"]:
        t = tables.get(r["table"], {})
        require(t.get("kind") == "BASE TABLE" and t.get("engine", "").lower() == "innodb",
                "Record rule requires an InnoDB base table: " + r["id"])
        cols = {c["name"]: c for c in t["columns"]}
        for name in r["columns"]:
            c = cols.get(name, {})
            require(c and not c["generated"], "Missing/generated record rule column: " + r["id"])
            if r["kind"] == "allowed_values":
                ok = re.fullmatch(r"(?:var)?char\([0-9]+\)|enum\(values redacted\)", c["type"]) and c["character_set"] in ("utf8mb4", "utf8mb3", "utf8", "ascii", "latin1")
            else:
                ok = re.fullmatch(r"(?:tinyint|smallint|mediumint|int|bigint)(?: unsigned)?(?: zerofill)?", c["type"])
            require(ok, "Incompatible record rule column type: " + r["id"])


def validate_capture(capture, plan):
    dd.keys(capture, "format environment captured_at catalog_sha256 plan_sha256 schema results")
    require(capture["format"] == "trustfix-record-capture-v1" and capture["environment"] == STAGING,
            "Not a staging record capture")
    require(capture["catalog_sha256"] == plan["catalog_sha256"] and
            capture["plan_sha256"] == hashlib.sha256(dd.json_text(plan).encode("utf-8")).hexdigest(), "Record capture evidence differs from reviewed plan")
    stamp = capture["captured_at"]
    require(isinstance(stamp, str) and re.fullmatch(r"[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z", stamp), "Invalid capture timestamp")
    datetime.datetime.strptime(stamp, "%Y-%m-%dT%H:%M:%SZ")
    compatible_schema(capture["schema"], plan)
    expected = {r["id"]: r for r in plan["rules"]}
    seen = set()
    totals = {}
    require(isinstance(capture["results"], list) and len(capture["results"]) == len(expected), "Incomplete record capture")
    for row in capture["results"]:
        dd.keys(row, "id total applicable violations")
        require(isinstance(row["id"], str) and row["id"] in expected and row["id"] not in seen, "Unexpected or duplicate record rule")
        seen.add(row["id"])
        total, applicable, errors = (row[k] for k in ("total", "applicable", "violations"))
        require(all(type(n) is int and 0 <= n <= MAX_ROWS for n in (total, applicable, errors)) and
                errors <= applicable <= total, "Invalid aggregate counts")
        require(expected[row["id"]]["nullable"] or applicable == total, "Unexpected excluded records")
        table = expected[row["id"]]["table"]
        require(totals.setdefault(table, total) == total, "Inconsistent table totals within capture")
    return capture


def thresholds(overrides, plan):
    ids = {r["id"] for r in plan["rules"]}
    require(isinstance(overrides, dict) and set(overrides) <= ids, "Unknown rule threshold")
    result = {}
    for id_ in sorted(ids):
        override = overrides.get(id_, {})
        require(isinstance(override, dict) and set(override) <= set(DEFAULT), "Invalid threshold keys")
        policy = dict(DEFAULT, **override)
        require(all(type(n) is int for n in policy.values()) and
                0 <= policy["max_violations"] <= MAX_ROWS and 0 <= policy["max_violation_bps"] <= 10000 and
                1 <= policy["min_applicable"] <= MAX_ROWS, "Invalid threshold value")
        result[id_] = policy
    return result


def assess(capture, plan, overrides=None):
    validate_capture(capture, plan)
    policies = thresholds({} if overrides is None else overrides, plan)
    raw = {r["id"]: r for r in capture["results"]}
    rows = []
    for r in plan["rules"]:
        id_ = r["id"]
        n, a, v = (raw[id_][k] for k in ("total", "applicable", "violations"))
        policy = policies[id_]
        # A genuine violation is never obscured by low sample size.
        if v and (v > policy["max_violations"] or v * 10000 > a * policy["max_violation_bps"]):
            status = "FAIL"
        elif a == 0:
            status = "NO_RECORDS" if n == 0 else "NO_APPLICABLE_RECORDS"
        elif a < policy["min_applicable"]:
            status = "INSUFFICIENT_RECORDS"
        elif v:
            status = "WITHIN_TOLERANCE"
        else:
            status = "PASS"
        rows.append(dict(raw[id_], table=r["table"], kind=r["kind"], excluded_null=n-a,
                         violation_rate_pct=round(100*v/a, 4) if a else None, status=status, **policy))
    return rows


def fixture_check(plan, catalog):
    rules = {r["id"]:r for r in catalog["rules"]}
    for r in plan["rules"]:
        spec = rules[r["id"]]
        with sqlite3.connect(":memory:") as con:
            con.execute("CREATE TABLE " + quoted(r["table"]) + " (" + ",".join(quoted(c) for c in r["columns"]) + ")")
            for key, want in (("valid", 0), ("invalid", 1)):
                for values in spec["fixtures"][key]:
                    con.execute("DELETE FROM " + quoted(r["table"]))
                    con.execute("INSERT INTO " + quoted(r["table"]) + " VALUES (" + ",".join("?" for _ in values) + ")", values)
                    eligible = int(not (r["nullable"] and None in values))
                    require(con.execute(r["sql"], r["params"]).fetchone() == (1, eligible, want),
                            "Aggregate SQL fixture failed: " + r["id"])
    return len(plan["rules"])


def main():
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument("action", choices=["check"])
    p.add_argument("--root", default=str(ROOT))
    p.add_argument("--plan", type=Path, help="Offline package preflight only")
    p.add_argument("--runner", type=Path, help="Offline package preflight only")
    args = p.parse_args()
    root = Path(args.root).resolve()
    plan = load_plan(root, args.plan, args.runner)
    n = fixture_check(plan, dd.read_json(root / CATALOG))
    print("PASS: {} pinned aggregate SELECT plans and all logical specimens. No database access.".format(n))


if __name__ == "__main__":
    try:
        main()
    except (ValueError, TypeError, KeyError, OSError, sqlite3.Error) as exc:
        print("STOP: " + type(exc).__name__, file=sys.stderr)
        sys.exit(1)
