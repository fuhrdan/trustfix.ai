import copy
import csv
import json
from pathlib import Path
import shutil
import sqlite3
import subprocess
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT/"tools"))
import record_quality as rq
import metadata_dashboard as md
from test_metadata_dashboard import synthetic_snapshot


class RecordQualityTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.catalogs = md.read_catalogs(ROOT)
        cls.plan = rq.load_plan(ROOT)
        s = synthetic_snapshot(cls.catalogs)
        tables = {t["name"]:t for t in s["tables"]}
        for r in cls.plan["rules"]:
            cols = {c["name"]:c for c in tables[r["table"]]["columns"]}
            for c in r["columns"]:
                if r["kind"] == "allowed_values":
                    cols[c].update(type="varchar(32)", character_set="utf8mb4", collation="utf8mb4_unicode_ci")
                else:
                    cols[c].update(type="bigint unsigned", character_set=None, collation=None)
        cls.capture = {"format":"trustfix-record-capture-v1", "environment":rq.STAGING,
                       "captured_at":"2026-01-01T00:00:00Z", "catalog_sha256":cls.plan["catalog_sha256"],
                       "plan_sha256":rq.digest(ROOT/rq.PLAN), "schema":s,
                       "results":[dict(id=r["id"],total=10,applicable=10,violations=0) for r in cls.plan["rules"]]}

    def test_all_pinned_sql_specimens(self):
        self.assertEqual(rq.fixture_check(self.plan, self.catalogs["quality"]),13)
        self.assertTrue(all(r["sql"].startswith("SELECT COUNT(*)") and ";" not in r["sql"] for r in self.plan["rules"]))

    def test_actual_plan_empty_and_case_sensitive_values(self):
        rule = next(r for r in self.plan["rules"] if r["id"]=="PAY-13")
        with sqlite3.connect(":memory:") as con:
            con.execute("CREATE TABLE payment_agreements (currency TEXT COLLATE NOCASE)")
            self.assertEqual(con.execute(rule["sql"],rule["params"]).fetchone(),(0,0,0))
            con.executemany("INSERT INTO payment_agreements VALUES (?)",[("usd",),("USD",),("usd ",),(None,)])
            self.assertEqual(con.execute(rule["sql"],rule["params"]).fetchone(),(4,4,3))
        optional = next(r for r in self.plan["rules"] if r["id"]=="PAR-09")
        with sqlite3.connect(":memory:") as con:
            con.execute("CREATE TABLE partner_v2_operations (action TEXT COLLATE NOCASE)")
            con.executemany("INSERT INTO partner_v2_operations VALUES (?)",[(None,),("request",),("REQUEST",)])
            self.assertEqual(con.execute(optional["sql"],optional["params"]).fetchone(),(3,2,1))

    def test_empty_null_insufficient_and_violation_statuses(self):
        raw = copy.deepcopy(self.capture)
        by_id = {r["id"]:r for r in raw["results"]}
        by_id["APT-06"].update(total=0,applicable=0)
        by_id["PAR-09"].update(applicable=0)
        by_id["PAY-12"].update(violations=1)
        by_id["PAY-13"].update(violations=1)
        overrides = {"PAY-13":{"max_violations":1,"max_violation_bps":1000},
                     "STR-13":{"min_applicable":11}, "PAY-12":{"min_applicable":100}}
        got = {r["id"]:r for r in rq.assess(raw,self.plan,overrides)}
        self.assertEqual(got["APT-06"]["status"],"NO_RECORDS")
        self.assertIsNone(got["APT-06"]["violation_rate_pct"])
        self.assertEqual(got["PAR-09"]["status"],"NO_APPLICABLE_RECORDS")
        self.assertEqual(got["PAR-09"]["excluded_null"],10)
        self.assertEqual(got["PAY-12"]["status"],"FAIL")
        self.assertEqual(got["PAY-13"]["status"],"WITHIN_TOLERANCE")
        self.assertEqual(got["STR-13"]["status"],"INSUFFICIENT_RECORDS")
        self.assertEqual(got["STR-14"]["status"],"PASS")
        # Both count and rate constraints must be met; boundary rate is inclusive.
        for policy in ({"max_violations":0,"max_violation_bps":1000},{"max_violations":1,"max_violation_bps":999}):
            row = next(r for r in rq.assess(raw,self.plan,{"PAY-13":policy}) if r["id"]=="PAY-13")
            self.assertEqual(row["status"],"FAIL")

    def test_capture_shape_evidence_and_totals_fail_closed(self):
        for key, value in (("environment","PRODUCTION"),("catalog_sha256","x"),("plan_sha256","x"),("captured_at","invalid")):
            bad = copy.deepcopy(self.capture);bad[key]=value
            with self.assertRaises(ValueError):rq.validate_capture(bad,self.plan)
        for changes in ({"record_id":42},{"violations":11},{"applicable":9},{"total":True},{"id":"INJECT"}):
            bad=copy.deepcopy(self.capture);bad["results"][0].update(changes)
            with self.assertRaises(ValueError):rq.validate_capture(bad,self.plan)
        bad=copy.deepcopy(self.capture);bad["results"].pop()
        with self.assertRaises(ValueError):rq.validate_capture(bad,self.plan)
        bad=copy.deepcopy(self.capture);next(r for r in bad["results"] if r["id"]=="PAY-13").update(total=9,applicable=9)
        with self.assertRaises(ValueError):rq.validate_capture(bad,self.plan)
        bad=copy.deepcopy(self.capture);bad["results"][1]["id"]=bad["results"][0]["id"]
        with self.assertRaises(ValueError):rq.validate_capture(bad,self.plan)

    def test_incompatible_schema_and_threshold_guards(self):
        for field,value in (("engine","MyISAM"),("kind","VIEW")):
            bad=copy.deepcopy(self.capture)
            next(t for t in bad["schema"]["tables"] if t["name"]=="job_appointments")[field]=value
            with self.assertRaises(ValueError):rq.validate_capture(bad,self.plan)
        bad=copy.deepcopy(self.capture)
        next(c for t in bad["schema"]["tables"] if t["name"]=="job_appointments" for c in t["columns"] if c["name"]=="revision")["type"]="varchar(10)"
        with self.assertRaises(ValueError):rq.validate_capture(bad,self.plan)
        for bad in ({"OTHER":{}},{"APT-06":{"min_applicable":0}},{"APT-06":{"max_violations":True}},{"APT-06":{"max_violation_bps":10001}},{"APT-06":{"sql":"SELECT 1"}}):
            with self.assertRaises(ValueError):rq.thresholds(bad,self.plan)

    def test_dashboard_record_attachment_and_exports(self):
        raw=copy.deepcopy(self.capture)
        raw["results"][0].update(total=0,applicable=0)
        payload=md.build(self.catalogs,raw["schema"])
        md.apply_records(payload,raw,self.plan)
        self.assertEqual(payload["summary"]["record_quality"],"OBSERVED_PARTIAL_OR_TOLERATED")
        self.assertEqual(payload["summary"]["record_quality_counts"],{"NO_RECORDS":1,"PASS":12})
        self.assertEqual(payload["summary"]["quality_counts"]["NOT_EVALUATED"],13)
        self.assertEqual(payload["summary"]["runtime_access_enforcement"],"NOT_EVALUATED")
        self.assertEqual(payload["summary"]["live_provider_acceptance"],"NOT_EVALUATED")
        self.assertTrue(any(e["category"]=="Record evidence gap" for e in payload["exceptions"]))
        self.assertIn("NO_RECORDS", md.management_summary(payload))
        with self.assertRaises(ValueError):md.apply_records(payload,raw,self.plan)
        with tempfile.TemporaryDirectory() as tmp:
            out=Path(tmp)/"report"
            md.write_report(out,payload,ROOT,ROOT/md.TEMPLATE,raw["schema"])
            self.assertTrue((out/"schema_snapshot.json").exists())
            with (out/"RECORD_QUALITY.csv").open() as f:
                self.assertEqual(len(list(csv.DictReader(f))),13)
            self.assertEqual((out/"RECORD_QUALITY.csv").stat().st_mode&0o777,0o600)
            self.assertIn("STAGING_AGGREGATE_CAPTURE",(out/"DASHBOARD.html").read_text())
            self.assertNotIn("actual_value",(out/"DASHBOARD.html").read_text())
        bad=copy.deepcopy(raw);bad["schema"]["tables"][0]["columns"][0]["nullable"]=not bad["schema"]["tables"][0]["columns"][0]["nullable"]
        with self.assertRaises(ValueError):md.apply_records(md.build(self.catalogs,raw["schema"]),bad,self.plan)

    def test_cli_validates_and_retains_report_on_gaps(self):
        raw=copy.deepcopy(self.capture);raw["results"][0].update(total=0,applicable=0)
        with tempfile.TemporaryDirectory() as tmp:
            path=Path(tmp);capture=path/"capture.json";capture.write_text(json.dumps(raw))
            out=path/"report"
            result=subprocess.run([sys.executable,"-B",str(ROOT/"tools/metadata_dashboard.py"),"generate",
                                   "--record-capture",str(capture),"--out",str(out)],stdout=subprocess.PIPE,stderr=subprocess.PIPE)
            self.assertEqual(result.returncode,1,result.stderr)
            self.assertTrue((out/"DASHBOARD.html").is_file())
            capture.write_text(json.dumps(dict(raw,environment="PRODUCTION")))
            result=subprocess.run([sys.executable,"-B",str(ROOT/"tools/metadata_dashboard.py"),"generate",
                                   "--record-capture",str(capture),"--out",str(path/"bad")],stdout=subprocess.PIPE,stderr=subprocess.PIPE)
            self.assertNotEqual(result.returncode,0)
            self.assertFalse((path/"bad").exists())

    def test_php_runner_guards_and_optional_lint(self):
        path=ROOT/rq.RUNNER
        code=path.read_text()
        self.assertIn("const STAGING_DB = 'lakehous_trustfix_stage';",code)
        self.assertIn("START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY",code)
        self.assertIn("SET SESSION TRANSACTION READ ONLY",code)
        self.assertIn("SET SESSION max_execution_time = 5000",code)
        self.assertIn("SET SESSION max_statement_time = 5",code)
        self.assertIn("ROLLBACK",code)
        self.assertNotIn("->commit(",code)
        self.assertNotIn("getMessage()",code)
        php=shutil.which("php")
        if php:
            subprocess.check_call([php,"-l",str(path)])
            attempt=subprocess.run([php,str(path),"--backend=/srv/trustfix/current/backend",
                                    "--expect-database=trustfix_production","--acknowledge-staging-read-only"],
                                   stdout=subprocess.PIPE,stderr=subprocess.PIPE)
            self.assertNotEqual(attempt.returncode,0)
            self.assertEqual(attempt.stdout,b"")

if __name__ == "__main__":
    unittest.main()
