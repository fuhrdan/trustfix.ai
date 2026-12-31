import base64
import copy
import csv
import hashlib
import json
from pathlib import Path
import re
import subprocess
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "tools"))
import metadata_dashboard as md
import data_dictionary as dd


def synthetic_snapshot(catalogs):
    """Invented metadata for testing UI and predicates, not a database capture."""
    from test_data_dictionary import col, table
    tables = {}
    for name, t in sorted(catalogs["annotations"].items()):
        cols = []
        for i, c in enumerate(sorted(t["columns"])):
            typ = "bigint unsigned" if c == "id" or c.endswith("_id") or c.endswith("_cents") else (
                "datetime" if c.endswith("_at") else "varchar(255)")
            cols.append(col(c, i+1, typ))
        tables[name] = table(name, cols)
    for rule in catalogs["quality"]["rules"]:
        t = tables[rule["table"]]
        p, names, kind = rule["params"], rule["columns"], rule["kind"]
        if kind == "unsigned_integer":
            for c in t["columns"]:
                if c["name"] in names:
                    c["type"] = "bigint unsigned"
        elif kind == "unique":
            t["indexes"].append({"name": rule["id"].replace("-","_"), "unique": True, "type": "BTREE",
                                 "columns": [{"position":i+1,"name":c,"prefix_length":None,"sort_order":"A"}
                                             for i,c in enumerate(names)]})
        elif kind == "foreign_key":
            t["foreign_keys"].append({"name":rule["id"].replace("-","_"), "target_table":p["target_table"],
                                      "external":False, "update_rule":"RESTRICT", "delete_rule":p["delete_rule"],
                                      "columns":[{"position":i+1,"column":c,"target_column":p["target_columns"][i]}
                                                 for i,c in enumerate(names)]})
    return {"format":"trustfix-schema-v1", "tables":list(tables.values())}


class DashboardTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.catalogs = md.read_catalogs(ROOT)
        cls.snapshot = synthetic_snapshot(cls.catalogs)
        cls.full = md.build(cls.catalogs, cls.snapshot)
        cls.template = ROOT/md.TEMPLATE

    def test_coherent_summary_and_no_false_record_pass(self):
        s = self.full["summary"]
        self.assertEqual(s["tables"], len(self.snapshot["tables"]))
        self.assertEqual(s["annotated"], s["fields"])
        self.assertEqual(s["fields"], sum(len(t["columns"]) for t in self.snapshot["tables"]))
        self.assertEqual(s["governance"]["covered_fields"], s["fields"])
        self.assertEqual(s["integration"]["observed_mapped_columns"], s["integration"]["database_columns"])
        self.assertEqual(s["integration"]["missing_mapped_columns"], 0)
        self.assertEqual(s["integration"]["physical_status"], "PASS")
        self.assertEqual(s["quality_counts"]["PASS"], sum(r["kind"] in md.qa.STRUCTURAL for r in self.catalogs["quality"]["rules"]))
        self.assertEqual(s["quality_counts"]["NOT_EVALUATED"], s["fixture_counts"]["PASS"])
        self.assertEqual(s["exception_count"], 0)
        self.assertEqual(s["record_quality"], "NOT_EVALUATED")
        self.assertEqual(s["runtime_access_enforcement"], "NOT_EVALUATED")
        self.assertEqual(s["retention_compliance"], "NOT_EVALUATED")
        self.assertEqual(s["live_provider_acceptance"], "NOT_EVALUATED")
        self.assertEqual(s["governance"]["policy_status"], "PROPOSED_NOT_ENFORCED")
        self.assertEqual(s["schema_comparison"]["status"], "NOT_COMPARED")
        self.assertNotIn("baseline", self.full["comparison"]["counts"])
        # Canonical ordering, no timestamps, and no arbitrary raw snapshot data.
        reversed_snapshot = copy.deepcopy(self.snapshot)
        reversed_snapshot["tables"].reverse()
        reversed_snapshot["tables"][0]["columns"].reverse()
        self.assertEqual(md.build(self.catalogs,reversed_snapshot),self.full)

    def test_schema_drift_only_with_explicit_baseline(self):
        same=md.build(self.catalogs,self.snapshot,self.snapshot)
        self.assertEqual(same["comparison"]["status"],"NO_DRIFT")
        self.assertEqual(same["comparison"]["baseline_sha256"],same["comparison"]["current_sha256"])
        changed=copy.deepcopy(self.snapshot)
        t=next(t for t in changed["tables"] if t["name"]=="users")
        t["columns"][0]["nullable"]=not t["columns"][0]["nullable"]
        changed_report=md.build(self.catalogs,changed,self.snapshot)
        self.assertEqual(changed_report["comparison"]["status"],"DRIFT")
        self.assertGreater(changed_report["comparison"]["counts"].get("CHANGED",0),0)
        self.assertTrue(any(e["category"]=="Schema drift" for e in changed_report["exceptions"]))
        self.assertNotEqual(changed_report["comparison"]["baseline_sha256"],changed_report["comparison"]["current_sha256"])

    def test_incomplete_schema_reports_all_review_categories(self):
        from test_data_dictionary import sample
        report=md.build(self.catalogs,sample())
        cats={r["category"] for r in report["exceptions"]}
        self.assertTrue({"Dictionary coverage","Governance coverage","Structural quality","Mapped column coverage"}<=cats)
        self.assertGreater(report["summary"]["integration"]["missing_mapped_columns"],0)
        self.assertEqual(report["summary"]["integration"]["physical_status"],"REVIEW")
        self.assertEqual(report["summary"]["schema_comparison"]["status"],"NOT_COMPARED")
        field=next(r for r in report["fields"] if r["column"]=="unknown_fixture")
        self.assertEqual(field["effective_classification"],"Restricted")
        self.assertEqual(report["summary"]["record_quality"],"NOT_EVALUATED")
        self.assertGreater(report["summary"]["quality_counts"]["FAIL"],0)

    def test_escaped_embedded_payload_and_hash_csp(self):
        injected=copy.deepcopy(self.full)
        probe="</script><img src=x onerror=alert(42)> & <script>"
        injected["fields"][0]["description"]=probe
        html=md.render(injected,self.template)
        self.assertNotIn(probe,html)
        self.assertNotIn("<img src=x",html)
        found=re.search(r'<script type="application/json" id="dashboard-data">(.*?)</script>',html,re.S)
        self.assertEqual(json.loads(found.group(1))["fields"][0]["description"],probe)
        executable=re.search(r"<script>(.*?)</script>",html,re.S).group(1)
        pin=base64.b64encode(hashlib.sha256(executable.encode("utf-8")).digest()).decode("ascii")
        self.assertIn("script-src 'sha256-"+pin+"'",html)
        self.assertIn("connect-src 'none'",html)
        self.assertNotIn(md.DATA_TOKEN,html)
        self.assertNotIn(md.CSP_TOKEN,html)
        self.assertNotRegex(html,r'<(?:script|link)\b[^>]*(?:src|href)="https?://')

    def test_private_exports_csv_and_no_overwrite(self):
        with tempfile.TemporaryDirectory() as tmp:
            out=Path(tmp)/"reports"
            payload=copy.deepcopy(self.full)
            payload["fields"][0]["description"]="=1+1"
            md.write_report(out,payload,ROOT,self.template)
            self.assertEqual(out.stat().st_mode & 0o777,0o700)
            self.assertEqual({p.name for p in out.iterdir()},
                             {"DASHBOARD.html","dashboard_summary.json","MANAGEMENT_SUMMARY.md","DATA_DICTIONARY.csv",
                              "INTEGRATION_MAPPINGS.csv","RECONCILIATION_QUEUE.csv"})
            self.assertTrue(all(p.stat().st_mode & 0o777 == 0o600 for p in out.iterdir()))
            self.assertEqual(dd.read_json(out/"dashboard_summary.json")["summary"],payload["summary"])
            with (out/"DATA_DICTIONARY.csv").open(newline="") as f:
                rows=list(csv.DictReader(f))
            self.assertEqual(rows[0]["description"],"'=1+1")
            self.assertEqual(len(rows),payload["summary"]["fields"])
            with self.assertRaises(OSError):
                md.write_report(out,payload,ROOT,self.template)
            alias=Path(tmp)/"alias";alias.symlink_to(out,target_is_directory=True)
            with self.assertRaises(ValueError):
                md.write_report(alias/"new",payload,ROOT,self.template)
            with self.assertRaises(ValueError):
                md.write_report(ROOT/"not-allowed",payload,ROOT,self.template)

    def test_cli_preserves_reviews_and_exits_nonzero(self):
        from test_data_dictionary import sample
        with tempfile.TemporaryDirectory() as tmp:
            path=Path(tmp); inp=path/"sample.json";inp.write_text(dd.json_text(sample()),encoding="utf-8")
            out=path/"report"
            run=subprocess.run([sys.executable,"-B",str(ROOT/"tools/metadata_dashboard.py"),"generate",
                                "--snapshot",str(inp),"--out",str(out)],stdout=subprocess.PIPE,stderr=subprocess.PIPE)
            self.assertEqual(run.returncode,1,run.stderr)
            self.assertTrue((out/"DASHBOARD.html").is_file())
            report=dd.read_json(out/"dashboard_summary.json")["summary"]
            self.assertGreater(report["exception_count"],0)
            self.assertEqual(report["schema_comparison"]["status"],"NOT_COMPARED")
            self.assertNotIn(b"unknown_fixture",run.stdout)
            # A malformed metadata key is rejected before output.
            bad=sample();bad["tables"][0]["columns"][0]["actual_value"]="DO_NOT_EXPORT"
            inp.write_text(dd.json_text(bad),encoding="utf-8")
            other=path/"bad-report"
            run=subprocess.run([sys.executable,"-B",str(ROOT/"tools/metadata_dashboard.py"),"generate",
                                "--snapshot",str(inp),"--out",str(other)],stdout=subprocess.PIPE,stderr=subprocess.PIPE)
            self.assertNotEqual(run.returncode,0)
            self.assertNotIn(b"DO_NOT_EXPORT",run.stderr)
            self.assertFalse(other.exists())


if __name__=="__main__":
    unittest.main()
