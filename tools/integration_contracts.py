#!/usr/bin/env python3
"""Validate and export TrustFix integration field lineage (metadata only)."""
import argparse
import csv
import hashlib
import json
from pathlib import Path
import re
import sys

import data_dictionary as dd

ROOT = Path(__file__).resolve().parents[1]
GOV = Path("docs/data-governance")
CATALOG = GOV / "integrations/contract_catalog.json"
EVIDENCE = GOV / "integrations/source_evidence.json"
CLASSES = {"Public": 0, "Internal": 1, "Confidential": 2, "Restricted": 3}
REF = re.compile(r"(db|api|runtime|constant):[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)*\Z")
FLOW_ID = re.compile(r"[a-z][a-z0-9]*(?:-[a-z0-9]+)*\Z")
SOURCE = re.compile(r"(?:backend/app/[A-Za-z0-9_/]+\.php|docs/api/[A-Za-z0-9_.-]+\.json)\Z")
SHA = re.compile(r"[a-f0-9]{64}\Z")
FLOW_KEYS = set("id system direction version authority description identity validation failure reconciliation boundary evidence schemas mappings".split())
ROW_KEYS = set("source target transform validation requirement classification".split())


def require(ok, message):
    if not ok:
        raise ValueError(message)


def read(path):
    return dd.read_json(path)


def text(value):
    return isinstance(value, str) and bool(value.strip()) and len(value) <= 2000 and not any(ord(c) < 32 for c in value)


def safe_path(root, rel):
    require(isinstance(rel, str) and SOURCE.fullmatch(rel), "Unexpected source evidence path")
    p = root / rel
    require(p.resolve() == p and p.is_file(), "Missing or symlinked source: " + rel)
    return p


def schema_properties(schema):
    if "oneOf" in schema:
        require(isinstance(schema["oneOf"], list) and schema["oneOf"], "Empty schema alternatives")
        result = set()
        for alternative in schema["oneOf"]:
            result |= schema_properties(alternative)
        return result
    props = schema.get("properties")
    require(isinstance(props, dict) and props, "Unsupported OpenAPI schema shape")
    return set(props)


def validate(catalog, annotations, evidence, root, snapshot=None):
    """Check references, classification floors, OpenAPI coverage and evidence hashes."""
    require(isinstance(catalog, dict) and set(catalog) == {"format", "baseline", "flows"}, "Invalid catalog structure")
    require(catalog["format"] == "trustfix-integration-contracts-v1", "Invalid catalog format")
    require(isinstance(catalog["baseline"], str) and re.fullmatch(r"[0-9a-f]{40}", catalog["baseline"]), "Invalid baseline SHA")
    require(isinstance(evidence, dict) and set(evidence) == {"format", "files"} and evidence["format"] == "trustfix-integration-evidence-v1", "Invalid evidence format")
    files = evidence["files"]
    require(isinstance(files, dict) and files, "Missing source evidence")
    for rel, pin in files.items():
        require(isinstance(pin, str) and SHA.fullmatch(pin), "Invalid source digest")
        path = safe_path(root, rel)
        require(hashlib.sha256(path.read_bytes()).hexdigest() == pin, "Source changed: " + rel + "; review integration mappings and evidence deliberately.")
    physical = None
    if snapshot is not None:
        dd.validate_snapshot(snapshot)
        physical = {t["name"] + "." + c["name"] for t in snapshot["tables"] for c in t["columns"]}
    used = set()
    ids = set()
    db_refs = set()
    schema_count = 0
    openapi = None
    flows = catalog["flows"]
    require(isinstance(flows, list) and flows, "Empty flows")
    for f in flows:
        require(isinstance(f, dict) and set(f) == FLOW_KEYS, "Invalid flow structure")
        require(isinstance(f["id"], str) and FLOW_ID.fullmatch(f["id"]) and f["id"] not in ids, "Invalid or duplicate flow ID")
        ids.add(f["id"])
        require(f["direction"] in ("inbound", "outbound", "internal", "bidirectional"), "Invalid flow direction")
        for key in FLOW_KEYS - {"evidence", "schemas", "mappings"}:
            require(text(f[key]), "Invalid flow text: " + key)
        require(isinstance(f["evidence"], list) and f["evidence"] and len(set(f["evidence"])) == len(f["evidence"]), "Invalid flow evidence")
        require(all(p in files for p in f["evidence"]), "Flow has unpinned evidence")
        used.update(f["evidence"])
        require(isinstance(f["mappings"], list) and f["mappings"], "Empty field mappings")
        targets, sources = set(), set()
        for r in f["mappings"]:
            require(isinstance(r, dict) and set(r) == ROW_KEYS, "Invalid mapping structure")
            require(isinstance(r["source"], list) and r["source"], "Missing mapping source")
            require(all(isinstance(s, str) and REF.fullmatch(s) for s in r["source"]), "Invalid source reference")
            require(len(set(r["source"])) == len(r["source"]), "Duplicate source reference")
            require(isinstance(r["target"], str) and REF.fullmatch(r["target"]) and not r["target"].startswith("constant:"), "Invalid target reference")
            require(r["target"] not in targets, "Duplicate target in " + f["id"] + ": " + r["target"])
            targets.add(r["target"])
            sources.update(r["source"])
            require(r["classification"] in CLASSES, "Unknown classification")
            require(r["requirement"] in ("required", "conditional", "optional", "derived"), "Unknown requirement")
            require(text(r["transform"]) and text(r["validation"]), "Missing transform or quality rule")
            for ref in r["source"] + [r["target"]]:
                if ref.startswith("db:"):
                    parts = ref[3:].split(".")
                    require(len(parts) == 2, "Invalid database column reference")
                    table, col = parts
                    a = annotations.get(table, {}).get("columns", {}).get(col)
                    require(a is not None, "Unknown dictionary column: " + ref)
                    require(a["classification"] in CLASSES, "Unclassified database column: " + ref)
                    require(CLASSES[r["classification"]] >= CLASSES[a["classification"]], "Classification downgrade: " + ref)
                    db_refs.add(ref[3:])
                    require(physical is None or ref[3:] in physical, "Schema snapshot missing mapped column: " + ref)
        require(isinstance(f["schemas"], list), "Invalid schema coverage list")
        for check in f["schemas"]:
            require(isinstance(check, dict) and set(check) == {"schema", "side", "prefix"}, "Invalid schema coverage check")
            require(check["side"] in ("source", "target"), "Invalid coverage side")
            require(isinstance(check["prefix"], str) and REF.fullmatch(check["prefix"] + "sample") and check["prefix"].startswith("api:") and check["prefix"].endswith("."), "Invalid schema prefix")
            require("docs/api/partner-v2.openapi.json" in f["evidence"], "OpenAPI coverage requires pinned partner OpenAPI evidence")
            if openapi is None:
                openapi = read(safe_path(root, "docs/api/partner-v2.openapi.json"))["components"]["schemas"]
            require(check["schema"] in openapi, "Unknown OpenAPI schema")
            expected = schema_properties(openapi[check["schema"]])
            refs = sources if check["side"] == "source" else targets
            actual = {r[len(check["prefix"]):] for r in refs if r.startswith(check["prefix"])}
            require(actual == expected, "OpenAPI property coverage mismatch: " + check["schema"] + " (missing: " + ", ".join(sorted(expected-actual)) + "; extra: " + ", ".join(sorted(actual-expected)) + ")")
            schema_count += 1
    require(used == set(files), "Unused source evidence")
    return {"flows": len(flows), "mappings": sum(len(f["mappings"]) for f in flows), "database_columns": len(db_refs), "source_files": len(files), "openapi_schemas": schema_count}


def csv_cell(value):
    s = str(value)
    return "'" + s if s.lstrip().startswith(("=", "+", "-", "@")) else s


def md(s):
    return str(s).replace("|", "\\|").replace("\n", " ")


def export(catalog, summary, out, root):
    """Create only private structural artifacts outside the repository."""
    out = out.resolve()
    require(out != root and root not in out.parents, "Export outside the repository")
    require(not out.exists(), "Output directory must not already exist")
    out.mkdir(mode=0o700)
    lines = ["# Integration field mappings", "", "Source-reviewed metadata only; not a runtime acceptance result.", "", "## Summary", ""]
    lines += ["- {}: {}".format(k.replace("_", " ").title(), v) for k,v in sorted(summary.items())]
    with (out / "integration_mappings.csv").open("w", encoding="utf-8", newline="") as handle:
        writer = csv.writer(handle)
        writer.writerow(["flow","system","direction","authority","source","target","transform","validation","requirement","classification","evidence"])
        for f in catalog["flows"]:
            lines += ["", "## " + f["id"], "", f["description"], "", "**Authority:** " + f["authority"], "", "**Identity:** " + f["identity"], "", "**Validation:** " + f["validation"], "", "**Failure:** " + f["failure"], "", "**Reconciliation:** " + f["reconciliation"], "", "**Data boundary:** " + f["boundary"], "", "**Evidence:** " + ", ".join(f["evidence"]), "", "| Source | Target | Transform | Validation | Requirement | Classification |", "|---|---|---|---|---|---|"]
            for r in f["mappings"]:
                values = ["; ".join(r["source"]), r["target"], r["transform"], r["validation"], r["requirement"], r["classification"]]
                writer.writerow([csv_cell(x) for x in [f["id"], f["system"], f["direction"], f["authority"]] + values + ["; ".join(f["evidence"])]])
                lines.append("| " + " | ".join(md(v) for v in values) + " |")
    (out / "INTEGRATION_MAPPINGS.md").write_text("\n".join(lines) + "\n", encoding="utf-8")
    (out / "integration_contracts.json").write_text(json.dumps(catalog, indent=2, ensure_ascii=False) + "\n", encoding="utf-8")
    # Each edge denotes an explicit source-to-target relationship, not a causal inference.
    edges = sorted({(f["id"], s, r["target"]) for f in catalog["flows"] for r in f["mappings"] for s in r["source"]})
    (out / "field_lineage.json").write_text(json.dumps([{"flow":f,"source":s,"target":t} for f,s,t in edges], indent=2) + "\n", encoding="utf-8")
    (out / "validation_summary.json").write_text(json.dumps(summary, indent=2, sort_keys=True) + "\n", encoding="utf-8")
    for p in out.iterdir():
        p.chmod(0o600)


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("action", choices=("check", "export"))
    parser.add_argument("--root", type=Path, default=ROOT)
    parser.add_argument("--catalog", type=Path)
    parser.add_argument("--source-evidence", type=Path)
    parser.add_argument("--snapshot", type=Path, help="Optional private structural schema snapshot")
    parser.add_argument("--out", type=Path)
    args = parser.parse_args(argv)
    root = args.root.resolve()
    try:
        catalog = read(args.catalog or root / CATALOG)
        evidence = read(args.source_evidence or root / EVIDENCE)
        annotations = dd.annotations(root / GOV / "annotations.json")
        snapshot = read(args.snapshot) if args.snapshot else None
        summary = validate(catalog, annotations, evidence, root, snapshot)
        if args.action == "export":
            require(args.out is not None, "--out required for export")
            export(catalog, summary, args.out, root)
        else:
            require(args.out is None, "--out only valid for export")
        print("PASS: {flows} flows, {mappings} mappings, {database_columns} dictionary columns, {source_files} pinned source files, {openapi_schemas} OpenAPI coverage checks.".format(**summary))
        print("Physical schema cross-check: " + ("PASS" if snapshot is not None else "not requested") + ". No provider calls or database reads.")
        return 0
    except (ValueError, OSError, KeyError, TypeError) as exc:
        print("FAIL: " + str(exc), file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main())
