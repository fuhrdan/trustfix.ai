import copy
import hashlib
import json
from pathlib import Path
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "tools"))
import integration_contracts as ic
import data_dictionary as dd


class IntegrationContractTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name).resolve()
        self.source = "backend/app/Services/Fixture.php"
        p = self.root / self.source
        p.parent.mkdir(parents=True)
        p.write_text("<?php // structural fixture\n")
        self.evidence = {"format": "trustfix-integration-evidence-v1",
                         "files": {self.source: hashlib.sha256(p.read_bytes()).hexdigest()}}
        self.annotations = {"fixture": {"columns": {"secret_id": {"classification": "Restricted"}}}}
        self.row = {"source": ["db:fixture.secret_id"], "target": "api:fixture.id",
                    "transform": "Copy", "validation": "Check owned record",
                    "requirement": "required", "classification": "Restricted"}
        self.flow = {"id": "fixture-read", "system": "Fixture", "direction": "outbound",
                     "version": "1", "authority": "Fixture", "description": "Fixture only",
                     "identity": "id", "validation": "Owner", "failure": "Reject",
                     "reconciliation": "Retry read", "boundary": "Metadata only",
                     "evidence": [self.source], "schemas": [], "mappings": [self.row]}
        self.catalog = {"format": "trustfix-integration-contracts-v1",
                        "baseline": "a" * 40, "flows": [self.flow]}

    def check(self, snapshot=None):
        return ic.validate(self.catalog, self.annotations, self.evidence, self.root, snapshot)

    def test_valid_catalog(self):
        self.assertEqual(self.check()["mappings"], 1)

    def test_unknown_or_unclassified_db_fields(self):
        self.row["source"] = ["db:fixture.no_such_field"]
        with self.assertRaisesRegex(ValueError, "Unknown dictionary column"):
            self.check()
        self.row["source"] = ["db:fixture.secret_id"]
        self.annotations["fixture"]["columns"]["secret_id"]["classification"] = "Unclassified"
        with self.assertRaisesRegex(ValueError, "Unclassified"):
            self.check()

    def test_classification_downgrade_and_duplicate(self):
        self.row["classification"] = "Internal"
        with self.assertRaisesRegex(ValueError, "downgrade"):
            self.check()
        self.row["classification"] = "Restricted"
        self.flow["mappings"].append(copy.deepcopy(self.row))
        with self.assertRaisesRegex(ValueError, "Duplicate target"):
            self.check()

    def test_source_drift_and_traversal(self):
        (self.root / self.source).write_text("changed")
        with self.assertRaisesRegex(ValueError, "Source changed"):
            self.check()
        self.evidence["files"]["../secret.php"] = "a" * 64
        self.evidence["files"].pop(self.source)
        with self.assertRaisesRegex(ValueError, "Unexpected source"):
            self.check()

    def test_source_symlink_rejected(self):
        original = self.root / self.source
        alternate = self.root / "alternate.php"
        original.rename(alternate)
        original.symlink_to(alternate)
        with self.assertRaisesRegex(ValueError, "symlinked"):
            self.check()

    def test_openapi_property_drift(self):
        path = "docs/api/partner-v2.openapi.json"
        p = self.root / path
        p.parent.mkdir(parents=True)
        p.write_text(json.dumps({"components":{"schemas":{"Example":{"properties":{"id":{},"new":{}}}}}}))
        self.evidence["files"][path] = hashlib.sha256(p.read_bytes()).hexdigest()
        self.flow["evidence"].append(path)
        self.flow["schemas"] = [{"schema":"Example","side":"target","prefix":"api:fixture."}]
        with self.assertRaisesRegex(ValueError, "property coverage mismatch"):
            self.check()
        self.flow["mappings"].append(dict(self.row, target="api:fixture.new"))
        self.assertEqual(self.check()["openapi_schemas"], 1)

    def test_actual_schema_cross_check(self):
        col = {"name":"secret_id","ordinal":1,"type":"bigint","nullable":False,
               "default_kind":"null_or_unspecified","key":"PRI","auto_increment":False,
               "generated":False,"on_update":False,"character_set":None,"collation":None}
        snap = {"format":"trustfix-schema-v1","tables":[{"name":"fixture","kind":"BASE TABLE",
                "engine":"InnoDB","collation":None,"columns":[col],"indexes":[],"foreign_keys":[]}]}
        self.assertEqual(self.check(snap)["database_columns"], 1)
        col["name"] = "wrong_column"
        with self.assertRaisesRegex(ValueError, "snapshot missing mapped"):
            self.check(snap)

    def test_export_is_private_deterministic_and_refuses_overwrite(self):
        with tempfile.TemporaryDirectory() as d:
            out = Path(d) / "one"
            second = Path(d) / "two"
            summary = self.check()
            ic.export(self.catalog, summary, out, self.root)
            ic.export(self.catalog, summary, second, self.root)
            self.assertEqual(len(list(out.iterdir())), 5)
            for p in out.iterdir():
                self.assertEqual(p.stat().st_mode & 0o777, 0o600)
                self.assertEqual(p.read_bytes(), (second/p.name).read_bytes())
            self.assertEqual(ic.csv_cell(" =SUM(1,2)"), "' =SUM(1,2)")
            with self.assertRaisesRegex(ValueError, "already exist"):
                ic.export(self.catalog, summary, out, self.root)
            with self.assertRaisesRegex(ValueError, "outside"):
                ic.export(self.catalog, summary, self.root/"no", self.root)

    def test_repository_contracts(self):
        catalog = ROOT / ic.CATALOG
        if not (ROOT / "docs/api/partner-v2.openapi.json").exists():
            self.skipTest("Full source not included in package-only test")
        summary = ic.validate(ic.read(catalog), dd.annotations(ROOT / ic.GOV / "annotations.json"),
                              ic.read(ROOT / ic.EVIDENCE), ROOT)
        self.assertGreaterEqual(summary["flows"], 18)
        self.assertGreaterEqual(summary["mappings"], 200)
        self.assertGreaterEqual(summary["openapi_schemas"], 7)


if __name__ == "__main__":
    unittest.main()
