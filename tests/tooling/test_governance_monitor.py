import copy
import csv
import os
from pathlib import Path
import tempfile
import unittest

import test_record_quality as fixtures
import governance_monitor as gm
import data_dictionary as dd
import metadata_dashboard as md
import record_quality as rq

ROOT = Path(__file__).resolve().parents[2]

class MonitorTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        fixtures.RecordQualityTests.setUpClass()
        cls.capture = fixtures.RecordQualityTests.capture
        cls.inputs = gm.load_inputs(ROOT)

    def raw(self, day=1):
        r = copy.deepcopy(self.capture)
        r["captured_at"] = "2026-01-{:02d}T00:00:00Z".format(day)
        return r

    def test_baseline_history_gaps_trends_and_privacy(self):
        with tempfile.TemporaryDirectory() as tmp:
            store = Path(tmp) / "history"
            with gm.locked(store, create=True):
                first = gm.record(store, ROOT, self.inputs, self.raw())
                self.assertEqual(first["status"], "REVIEW")
                self.assertEqual(first["record_counts"], {"PASS": 13})
                self.assertEqual(first["baseline_comparison"]["status"], "NOT_COMPARED")
                original = (store/"runs"/first["run_id"]/"alert.json").read_bytes()
                gm.approve(store, first["run_id"])
                self.assertEqual((store/"runs"/first["run_id"]/"alert.json").read_bytes(), original)
                with self.assertRaises(ValueError):
                    gm.approve(store, first["run_id"])
                second = gm.record(store, ROOT, self.inputs, self.raw(2))
                self.assertEqual(second["status"], "OBSERVED_CHECKS_PASS")
                self.assertEqual(second["baseline_comparison"]["status"], "NO_DRIFT")
                self.assertEqual(second["trend"]["status"], "COMPARABLE")
                raw = self.raw(3)
                next(r for r in raw["results"] if r["id"]=="APT-06").update(total=0, applicable=0)
                next(r for r in raw["results"] if r["id"]=="PAY-12").update(violations=1)
                third = gm.record(store, ROOT, self.inputs, raw)
                self.assertEqual(third["record_counts"], {"PASS":11,"NO_RECORDS":1,"FAIL":1})
                self.assertEqual(third["status"], "REVIEW")
                self.assertTrue(any(e["code"]=="VIOLATION_INCREASE" for e in third["exceptions"]))
                self.assertTrue(any(e["level"]=="EVIDENCE_GAP" for e in third["exceptions"]))
                path = store/"runs"/third["run_id"]
                with (path/"RECORD_TRENDS.csv").open() as fd:
                    rows = list(csv.DictReader(fd))
                self.assertEqual(len(rows),39)
                self.assertEqual(third["live_provider_acceptance"], "NOT_EVALUATED")
                self.assertEqual(third["retention_compliance"], "NOT_EVALUATED")
                self.assertTrue((path/"dashboard/DASHBOARD.html").is_file())
                for f in store.rglob("*"):
                    self.assertEqual(f.stat().st_mode & 0o077, 0, str(f))
                self.assertEqual(gm.history(store)[1], first["run_id"])
                gm.approve(store, third["run_id"])
                self.assertEqual(gm.history(store)[1], third["run_id"])
                self.assertEqual(len(list((store/"baselines").glob("*.json"))),2)
                self.assertEqual(len(gm.history(store)[0]),3)

    def test_schema_and_catalog_drift_and_noncomparable(self):
        with tempfile.TemporaryDirectory() as tmp:
            with gm.locked(Path(tmp)/"history", create=True) as store:
                first = gm.record(store, ROOT, self.inputs, self.raw())
                gm.approve(store, first["run_id"])
                raw = self.raw(2)
                col = next(t for t in raw["schema"]["tables"] if t["name"]=="users")["columns"][0]
                col["nullable"] = not col["nullable"]
                catalogs, plan, hashes = self.inputs
                changed = dict(hashes, integration="a"*64)
                alert = gm.record(store, ROOT, (catalogs,plan,changed), raw)
                self.assertEqual(alert["baseline_comparison"]["status"], "DRIFT")
                self.assertTrue(alert["baseline_comparison"]["schema_changes"])
                self.assertIn("integration",alert["baseline_comparison"]["fingerprint_changes"])
                self.assertEqual(alert["trend"]["status"],"NOT_COMPARABLE")
                self.assertEqual(alert["trend"]["changes"],[])
                raw = self.raw(3)
                alert2 = gm.record(store, ROOT, self.inputs, raw)
                self.assertEqual(alert2["baseline_comparison"]["status"],"NO_DRIFT")
                self.assertEqual(alert2["previous_comparison"]["status"],"DRIFT")

    def test_threshold_change_breaks_trend_even_if_schema_same(self):
        with tempfile.TemporaryDirectory() as tmp:
            with gm.locked(Path(tmp)/"history", create=True) as store:
                a = gm.record(store,ROOT,self.inputs,self.raw())
                gm.approve(store,a["run_id"])
                b = gm.record(store,ROOT,self.inputs,self.raw(2),{"APT-06":{"min_applicable":11}})
                self.assertEqual(b["trend"]["status"],"NOT_COMPARABLE")
                self.assertEqual(b["record_counts"]["INSUFFICIENT_RECORDS"],1)

    def test_duplicate_incomplete_wrong_environment_and_corruption(self):
        with tempfile.TemporaryDirectory() as tmp:
            with gm.locked(Path(tmp)/"history",create=True) as store:
                a=gm.record(store,ROOT,self.inputs,self.raw(2))
                for r in (self.raw(),self.raw(2),dict(self.raw(3),environment="PRODUCTION"),
                          dict(self.raw(3),results=[]),dict(self.raw(3),captured_at="2999-01-01T00:00:00Z")):
                    with self.assertRaises(ValueError):
                        gm.record(store,ROOT,self.inputs,r)
                self.assertEqual(len(gm.history(store)[0]),1)
                p=store/"runs"/a["run_id"]/"evidence.json"
                e=dd.read_json(p)
                e["capture"]["results"][0]["violations"]=1
                p.write_text(dd.json_text(e))
                with self.assertRaises(ValueError):
                    gm.history(store)

    def test_private_paths_links_and_concurrent_lock(self):
        with tempfile.TemporaryDirectory() as tmp:
            root=Path(tmp)
            with gm.locked(root/"history",create=True):
                with self.assertRaises(ValueError):
                    with gm.locked(root/"history"):
                        pass
            (root/"linked").symlink_to(root/"history",target_is_directory=True)
            with self.assertRaises(ValueError):
                with gm.locked(root/"linked"):
                    pass
            (root/"history").chmod(0o755)
            with self.assertRaises(ValueError):
                with gm.locked(root/"history"):
                    pass
            (root/"history").chmod(0o700)
            f=root/"capture.json"
            f.write_text("{}")
            f.chmod(0o644)
            with self.assertRaises(ValueError):
                gm.private(f)

    def test_comparison_guard_on_source_change(self):
        e={"capture":self.raw(),"thresholds":rq.thresholds({},self.inputs[1]),"plan":self.inputs[1],
           "fingerprints":self.inputs[2]}
        n=copy.deepcopy(e)
        n["fingerprints"]["source:tools/capture_record_quality.php"]="a"*64
        self.assertEqual(gm.trend(e,n)["status"],"NOT_COMPARABLE")

    def test_capture_refuses_nonstaging_worktree(self):
        with self.assertRaises(ValueError):
            gm.capture_staging(ROOT, "/usr/bin/php")

if __name__ == "__main__":
    unittest.main()
