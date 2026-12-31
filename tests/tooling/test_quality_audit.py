import copy
import json
from pathlib import Path
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "tools"))
import quality_audit as qa
import data_dictionary as dd


class QualityTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.ann = dd.annotations(ROOT / "docs/data-governance/annotations.json")
        cls.data = dd.read_json(ROOT / qa.REL)
        qa.validate_catalog(cls.data, cls.ann, ROOT)

    def test_catalog_and_source_pins(self):
        self.assertEqual(len(self.data["rules"]), len({r["id"] for r in self.data["rules"]}))
        self.assertTrue(qa.STRUCTURAL | qa.LOGICAL <= {r["kind"] for r in self.data["rules"]})
        for change in (lambda d: d["rules"].append(copy.deepcopy(d["rules"][0])),
                       lambda d: d["rules"][0]["columns"].append("missing_field"),
                       lambda d: d["evidence"].update({d["rules"][0]["evidence"]: "0"*64}),
                       lambda d: d["rules"][0].update(evidence="../outside.php")):
            broken = copy.deepcopy(self.data)
            change(broken)
            with self.assertRaises(ValueError):
                qa.validate_catalog(broken, self.ann, ROOT)

    def test_all_logical_fixtures(self):
        results = qa.fixtures(self.data)
        self.assertEqual(len(results), sum(r["kind"] in qa.LOGICAL for r in self.data["rules"]))
        self.assertTrue(all(r["status"] == "PASS" and r["cases"] >= 2 for r in results))
        # Wrong expectations fail each case, even if total counts would cancel out.
        broken = copy.deepcopy(self.data)
        r = next(r for r in broken["rules"] if r["kind"] == "minimum")
        r["fixtures"]["valid"], r["fixtures"]["invalid"] = r["fixtures"]["invalid"], r["fixtures"]["valid"]
        self.assertEqual(next(x for x in qa.fixtures(broken) if x["id"] == r["id"])["status"], "FAIL")

    def test_schema_constraints_and_failure_modes(self):
        source = dict(name="sample", columns=[dict(name="a", nullable=False, type="bigint(20) unsigned"),
                                               dict(name="b", nullable=False, type="int unsigned")],
                      indexes=[dict(unique=True, columns=[dict(name="a", prefix_length=None),
                                                          dict(name="b", prefix_length=None)])],
                      foreign_keys=[dict(external=False, target_table="parent", delete_rule="CASCADE",
                                         columns=[dict(column="a", target_column="id")])])
        tables = {"sample": source}
        base = dict(table="sample", columns=["a", "b"], params={})
        for kind in ("unique", "not_null", "unsigned_integer"):
            self.assertTrue(qa.schema_result(dict(base, kind=kind), tables))
        self.assertFalse(qa.schema_result(dict(base, kind="unique", columns=["b", "a"]), tables))
        self.assertFalse(qa.schema_result(dict(base, kind="unique", columns=["a"]), tables))
        source["indexes"][0]["columns"][0]["prefix_length"] = 4
        self.assertFalse(qa.schema_result(dict(base, kind="unique"), tables))
        source["indexes"][0]["columns"][0]["prefix_length"] = None
        source["indexes"][0]["unique"] = False
        self.assertFalse(qa.schema_result(dict(base, kind="unique"), tables))
        source["columns"][0].update(nullable=True, type="bigint")
        self.assertFalse(qa.schema_result(dict(base, kind="not_null"), tables))
        self.assertFalse(qa.schema_result(dict(base, kind="unsigned_integer"), tables))
        fk = dict(base, kind="foreign_key", columns=["a"],
                  params=dict(target_table="parent", target_columns=["id"], delete_rule="CASCADE"))
        self.assertTrue(qa.schema_result(fk, tables))
        source["foreign_keys"][0]["delete_rule"] = "RESTRICT"
        self.assertFalse(qa.schema_result(fk, tables))
        self.assertFalse(qa.schema_result(fk, {}))

    def test_audit_fails_missing_schema_and_never_asserts_record_quality(self):
        from test_data_dictionary import sample
        report = qa.audit(self.data, sample(), self.ann)
        self.assertEqual(report["record_quality"], "NOT_EVALUATED")
        self.assertGreater(report["counts"]["FAIL"], 0)
        self.assertEqual(report["counts"]["NOT_EVALUATED"], len(qa.fixtures(self.data)))
        self.assertEqual(report["unclassified_or_unannotated"], 1)
        self.assertNotIn("unknown_fixture", json.dumps(report))
        with tempfile.TemporaryDirectory() as tmp:
            out = Path(tmp) / "report"
            qa.save_report(out, report, ROOT)
            self.assertEqual(out.stat().st_mode & 0o777, 0o700)
            self.assertEqual((out / "quality_report.json").stat().st_mode & 0o777, 0o600)
            self.assertEqual(dd.read_json(out / "quality_report.json"), report)
            with self.assertRaises(OSError):
                qa.save_report(out, report, ROOT)
            with self.assertRaises(ValueError):
                qa.save_report(ROOT / "not-allowed", report, ROOT)

    def test_ci_runtime_pins(self):
        ci = (ROOT / ".github/workflows/ci.yml").read_text()
        self.assertEqual(ci.count("actions/checkout@3d3c42e5aac5ba805825da76410c181273ba90b1"), 2)
        self.assertEqual(ci.count("shivammathur/setup-php@c91f2a269170e088f7ac26baf75b2ed61772ce8a"), 1)
        self.assertNotIn("FORCE_JAVASCRIPT_ACTIONS_TO_NODE24", ci)
        self.assertNotIn("ACTIONS_ALLOW_USE_UNSECURE_NODE_VERSION", ci)
        self.assertIn("php: ['8.2', '8.3']", ci)
        self.assertIn("python3 -m unittest discover -s tests/tooling -v", ci)


if __name__ == "__main__":
    unittest.main()
