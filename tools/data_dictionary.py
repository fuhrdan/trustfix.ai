#!/usr/bin/env python3
"""TrustFix metadata ETL, source inventory and drift checks (Python 3.6+)."""
import argparse
import csv
import hashlib
import json
from pathlib import Path
import re
import sys

ROOT = Path(__file__).resolve().parents[1]
GOV = ROOT / "docs/data-governance"
CLASSES = ("Public", "Internal", "Confidential", "Restricted", "Unclassified")
ID = re.compile(r"^[A-Za-z0-9_]+$")
TYPE = re.compile(r"^[a-z]+(?:\((?:[0-9]+(?:,[0-9]+)?|values redacted|details redacted)\))?(?: unsigned)?(?: zerofill)?$")


def require(ok, message):
    if not ok:
        raise ValueError(message)


def read_json(path):
    def pairs(items):
        result = {}
        for k, v in items:
            require(k not in result, "Duplicate JSON key")
            result[k] = v
        return result
    return json.loads(Path(path).read_text(encoding="utf-8"), object_pairs_hook=pairs)


def json_text(value):
    return json.dumps(value, indent=2, ensure_ascii=False, sort_keys=True) + "\n"


def keys(obj, names):
    require(isinstance(obj, dict) and set(obj) == set(names.split()), "Invalid metadata shape")


def name(value, nullable=False):
    require((nullable and value is None) or (isinstance(value, str) and ID.fullmatch(value) is not None),
            "Unexpected identifier in metadata (inspect privately)")


def integer(v, nullable=False):
    require((nullable and v is None) or (type(v) is int and v > 0), "Invalid metadata position/length")


def boolean(v):
    require(type(v) is bool, "Invalid metadata boolean")


def choice(v, options):
    require(v in options, "Unexpected metadata value")


def validate_snapshot(data):
    keys(data, "format tables")
    require(data["format"] == "trustfix-schema-v1", "Unsupported snapshot format")
    require(isinstance(data["tables"], list) and data["tables"], "Empty or invalid table list")
    seen = {}
    for t in data["tables"]:
        keys(t, "name kind engine collation columns indexes foreign_keys")
        name(t["name"])
        require(t["name"] not in seen, "Duplicate table")
        choice(t["kind"], ("BASE TABLE", "VIEW", "SYSTEM VERSIONED"))
        name(t["engine"], True); name(t["collation"], True)
        require(isinstance(t["columns"], list) and t["columns"], "Empty or invalid column list")
        cols, ordinals = set(), set()
        for c in t["columns"]:
            keys(c, "name ordinal type nullable default_kind key auto_increment generated on_update character_set collation")
            name(c["name"]); integer(c["ordinal"])
            require(c["name"] not in cols and c["ordinal"] not in ordinals, "Duplicate column or ordinal")
            cols.add(c["name"]); ordinals.add(c["ordinal"])
            require(isinstance(c["type"], str) and TYPE.fullmatch(c["type"]), "Unexpected column type")
            for field in ("nullable", "auto_increment", "generated", "on_update"):
                boolean(c[field])
            choice(c["default_kind"], ("null_or_unspecified", "redacted", "current_timestamp"))
            choice(c["key"], ("", "PRI", "UNI", "MUL"))
            name(c["character_set"], True); name(c["collation"], True)
        seen[t["name"]] = cols
        for section in ("indexes", "foreign_keys"):
            require(isinstance(t[section], list), "Invalid key list")
            used = set()
            for k in t[section]:
                keys(k, "name unique type columns" if section == "indexes" else
                     "name target_table external update_rule delete_rule columns")
                name(k["name"]); require(k["name"] not in used, "Duplicate key")
                used.add(k["name"])
                if section == "indexes":
                    boolean(k["unique"]); name(k["type"])
                else:
                    boolean(k["external"]); name(k["target_table"], k["external"])
                    require((k["target_table"] is None) == k["external"], "Invalid FK target")
                    for rule in ("update_rule", "delete_rule"):
                        choice(k[rule], ("RESTRICT", "CASCADE", "SET NULL", "NO ACTION", "SET DEFAULT"))
                require(isinstance(k["columns"], list) and k["columns"], "Empty key")
                pos = set()
                for c in k["columns"]:
                    keys(c, "position name prefix_length sort_order" if section == "indexes" else
                         "position column target_column")
                    integer(c["position"]); require(c["position"] not in pos, "Duplicate key position")
                    pos.add(c["position"])
                    if section == "indexes":
                        name(c["name"], True); integer(c["prefix_length"], True)
                        choice(c["sort_order"], (None, "A", "D"))
                        require(c["name"] is None or c["name"] in cols, "Index references missing column")
                    else:
                        name(c["column"]); name(c["target_column"], k["external"])
                        require(c["column"] in cols, "FK references missing column")
                        require((c["target_column"] is None) == k["external"], "Invalid FK target")
    for t in data["tables"]:
        for k in t["foreign_keys"]:
            if not k["external"]:
                require(k["target_table"] in seen, "Foreign key target missing")
                require(all(c["target_column"] in seen[k["target_table"]] for c in k["columns"]),
                        "Foreign key target column missing")
    return data


def canonical(data):
    validate_snapshot(data)
    # New structure; no caller mutations. Order of key columns is significant.
    result = json.loads(json.dumps(data))
    result["tables"].sort(key=lambda t: t["name"])
    for t in result["tables"]:
        t["columns"].sort(key=lambda c: c["ordinal"])
        for part in ("indexes", "foreign_keys"):
            t[part].sort(key=lambda k: k["name"])
            for k in t[part]:
                k["columns"].sort(key=lambda c: c["position"])
    return result


def annotations(path):
    data = read_json(path)
    keys(data, "format tables")
    require(data["format"] == "trustfix-business-metadata-v1" and isinstance(data["tables"], dict),
            "Invalid annotation format")
    for table, t in data["tables"].items():
        name(table)
        keys(t, "domain description owner classification columns")
        choice(t["classification"], CLASSES)
        require(all(isinstance(t[x], str) and t[x].strip() for x in ("domain", "description", "owner")),
                "Missing table annotation")
        require(isinstance(t["columns"], dict), "Invalid column annotations")
        for col, c in t["columns"].items():
            name(col)
            keys(c, "description classification source rule")
            choice(c["classification"], CLASSES)
            require(all(isinstance(c[x], str) and c[x].strip() for x in ("description", "source", "rule")),
                    "Missing column annotation")
    return data["tables"]


def enrich(snapshot, catalog):
    rows = []
    for t in canonical(snapshot)["tables"]:
        meta = catalog.get(t["name"], {})
        for c in t["columns"]:
            note = meta.get("columns", {}).get(c["name"])
            known = note is not None and note["classification"] != "Unclassified"
            # Default to restricted handling, never infer that an unknown field is safe to export.
            classification = note["classification"] if known else "Unclassified"
            fks = []
            for fk in t["foreign_keys"]:
                for link in fk["columns"]:
                    if link["column"] == c["name"]:
                        fks.append("external schema (redacted)" if fk["external"] else
                                   fk["target_table"] + "." + link["target_column"])
            rows.append({
                "table": t["name"], "column": c["name"], "ordinal": c["ordinal"], "type": c["type"],
                "nullable": c["nullable"], "default_kind": c["default_kind"], "key": c["key"],
                "references": "; ".join(fks), "domain": meta.get("domain", "Unassigned"),
                "table_description": meta.get("description", "Review required"),
                "owner_proposed": meta.get("owner", "Unassigned"),
                "description": note["description"] if note else "Business definition required",
                "classification_proposed": classification,
                "source": note["source"] if note else "Review required",
                "quality_rule": note["rule"] if note else "Review required",
                "annotation_status": "proposed" if known else "review_required",
            })
    return rows


def markdown(s):
    return str(s).replace("\\", "\\\\").replace("|", "\\|").replace("\r", " ").replace("\n", " ").replace("<", "&lt;").replace(">", "&gt;")


def safe_cell(value):
    s = str(value)
    # Prevent formula execution in Excel/other spreadsheet readers.
    return "'" + s if s.lstrip().startswith(("=", "+", "-", "@")) or s.startswith(("\t", "\r")) else s


def generate(snapshot, catalog, out):
    snapshot = canonical(snapshot)
    rows = enrich(snapshot, catalog)
    out = Path(out)
    require(not out.exists(), "Output directory must not already exist")
    out.mkdir(mode=0o700, parents=False)
    (out / "schema_snapshot.json").write_text(json_text(snapshot), encoding="utf-8")
    (out / "data_dictionary.json").write_text(json_text({"format":"trustfix-dictionary-v1", "fields": rows}), encoding="utf-8")
    with (out / "data_dictionary.csv").open("w", encoding="utf-8", newline="") as f:
        w = csv.DictWriter(f, fieldnames=list(rows[0]))
        w.writeheader()
        w.writerows({k: safe_cell(v) for k, v in row.items()} for row in rows)
    missing = sum(r["annotation_status"] == "review_required" for r in rows)
    lines = ["# TrustFix Data Dictionary", "", "Metadata-only snapshot; business annotations and owners are proposed, not approved.",
             "", "{} tables/views, {} columns, {} requiring field review.".format(len(snapshot["tables"]), len(rows), missing), ""]
    for t in snapshot["tables"]:
        lines.extend(["## " + t["name"], "", catalog.get(t["name"], {}).get("description", "Review required"), "",
                      "| Field | SQL type | Nullable | Key / references | Business definition | Classification |",
                      "|---|---|---|---|---|---|"])
        for r in rows:
            if r["table"] == t["name"]:
                vals = (r["column"], r["type"], r["nullable"], r["key"] + " " + r["references"],
                        r["description"], r["classification_proposed"])
                lines.append("| " + " | ".join(markdown(x) for x in vals) + " |")
        lines.append("")
    (out / "DATA_DICTIONARY.md").write_text("\n".join(lines), encoding="utf-8")
    # Graph of physical relationships, not inferred cardinalities; FK details are in snapshot.
    graph = ["# Physical relationship map", "", "Each arrow is a declared local foreign key (child → parent).",
             "No cardinality is inferred. Cross-schema target names are redacted.", "", "```mermaid", "flowchart LR"]
    for i, t in enumerate(snapshot["tables"]):
        graph.append('  t{}["{}"]'.format(i, t["name"]))
    ids = {t["name"]: i for i, t in enumerate(snapshot["tables"])}
    for t in snapshot["tables"]:
        for fk in t["foreign_keys"]:
            if not fk["external"]:
                graph.append("  t{} -->|\"{}\"| t{}".format(ids[t["name"]],
                             ", ".join(c["column"] for c in fk["columns"]), ids[fk["target_table"]]))
    graph.extend(["```", ""])
    (out / "ENTITY_RELATIONSHIPS.md").write_text("\n".join(graph), encoding="utf-8")
    (out / "review_queue.json").write_text(json_text([{"table":r["table"],"column":r["column"]}
        for r in rows if r["annotation_status"]=="review_required"]), encoding="utf-8")
    print("Generated {} tables/views, {} columns; {} field annotations need review.".format(len(snapshot["tables"]), len(rows), missing))


def compare(before, after):
    a = {t["name"]:t for t in canonical(before)["tables"]}
    b = {t["name"]:t for t in canonical(after)["tables"]}
    differences = []
    for n in sorted(set(a)-set(b)): differences.append("REMOVED table " + n)
    for n in sorted(set(b)-set(a)): differences.append("ADDED table " + n)
    for n in sorted(set(a)&set(b)):
        for prop in ("kind", "engine", "collation"):
            if a[n][prop] != b[n][prop]: differences.append("CHANGED {}.{}".format(n, prop))
        for section in ("columns", "indexes", "foreign_keys"):
            x = {r["name"]:r for r in a[n][section]}; y = {r["name"]:r for r in b[n][section]}
            for k in sorted(set(x)-set(y)): differences.append("REMOVED {} {}.{}".format(section, n, k))
            for k in sorted(set(y)-set(x)): differences.append("ADDED {} {}.{}".format(section, n, k))
            for k in sorted(set(x)&set(y)):
                if x[k] != y[k]:
                    changed = ",".join(p for p in sorted(x[k]) if x[k][p] != y[k][p])
                    differences.append("CHANGED {} {}.{} ({})".format(section, n, k, changed))
    return differences


def source_inventory(directory):
    path = Path(directory)
    files = sorted(path.glob("*.php"))
    require(bool(files), "No migration PHP files found")
    result = []
    for f in files:
        require(f.is_file() and not f.is_symlink(), "Refusing symlinked migration")
        text = f.read_text(encoding="utf-8") # normalizes CRLF
        up = re.split(r"\bfunction\s+down\s*\(", text, maxsplit=1)[0]
        tables = sorted(set(re.findall(r"Schema::(?:create|table)\(\s*['\"]([A-Za-z0-9_]+)['\"]", up)))
        result.append({"file": f.name, "sha256": hashlib.sha256(text.encode("utf-8")).hexdigest(), "declared_tables": tables})
    return {"format": "trustfix-migration-source-v1", "migrations": result}


def main(argv=None):
    p = argparse.ArgumentParser(description=__doc__)
    sub = p.add_subparsers(dest="command")
    for cmd in ("generate","validate"):
        s = sub.add_parser(cmd); s.add_argument("--snapshot", required=True)
        s.add_argument("--annotations", default=str(GOV / "annotations.json"))
        if cmd == "generate": s.add_argument("--out", required=True)
        else: s.add_argument("--strict", action="store_true")
    s = sub.add_parser("compare"); s.add_argument("--baseline", required=True); s.add_argument("--snapshot", required=True)
    for cmd in ("inventory","check-source"):
        s = sub.add_parser(cmd); s.add_argument("--migrations", default=str(ROOT / "backend/database/migrations"))
        if cmd == "check-source": s.add_argument("--reference", default=str(GOV / "source_inventory.json"))
    args = p.parse_args(argv)
    if args.command == "inventory":
        sys.stdout.write(json_text(source_inventory(args.migrations))); return 0
    if args.command == "check-source":
        actual = source_inventory(args.migrations); expected = read_json(args.reference)
        if actual != expected:
            old = {r["file"]:r for r in expected["migrations"]}; new = {r["file"]:r for r in actual["migrations"]}
            for n in sorted(set(old)^set(new)): print(("ADDED " if n in new else "REMOVED ") + n)
            for n in sorted(set(old)&set(new)):
                if old[n] != new[n]: print("CHANGED " + n)
            print("FAIL: Migration source inventory differs. Review dictionary and regenerate reference deliberately.")
            return 1
        print("PASS: {} migration source hashes match.".format(len(actual["migrations"])))
        return 0
    if args.command == "compare":
        diff = compare(read_json(args.baseline), read_json(args.snapshot))
        print("\n".join(diff) if diff else "PASS: No captured schema drift.")
        return int(bool(diff))
    if args.command in ("generate", "validate"):
        snapshot = canonical(read_json(args.snapshot)); catalog = annotations(args.annotations)
        if args.command == "generate":
            generate(snapshot, catalog, args.out); return 0
        rows = enrich(snapshot, catalog)
        pending = sum(r["annotation_status"] != "proposed" for r in rows)
        print("PASS: Snapshot structure valid; {} fields, {} requiring review.".format(len(rows), pending))
        return int(args.strict and pending > 0)
    p.print_help()
    return 1


if __name__ == "__main__":
    try:
        sys.exit(main())
    except (OSError, ValueError, KeyError, TypeError) as exc:
        # Validation errors are fixed strings, never echo suspect snapshot content.
        print("STOP: Metadata operation failed: " + type(exc).__name__, file=sys.stderr)
        sys.exit(1)
