import copy
import csv
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "tools"))
import governance_audit as ga
import data_dictionary as dd


class GovernanceTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.ann = dd.annotations(ROOT / ga.GOV / "annotations.json")
        cls.integration = dd.read_json(ROOT / ga.GOV / "integrations/contract_catalog.json")
        cls.catalog = dd.read_json(ROOT / ga.CATALOG)
        cls.counts = ga.validate_catalog(cls.catalog, cls.ann, cls.integration)

    def check(self, modified):
        return ga.validate_catalog(modified, self.ann, self.integration)

    def test_dictionary_and_integration_coverage(self):
        same = self.check(self.catalog)
        self.assertEqual(same["tables"], len(self.ann))
        self.assertEqual(same["candidate_fields"], sum(len(t["columns"]) for t in self.ann.values()))
        self.assertEqual(same["integration_flows"], len(self.integration["flows"]))
        self.assertEqual(same["domains"], len(set(t["domain"] for t in self.ann.values())))
        self.assertEqual(same["raci_activities"], len(ga.RACI_ACTIVITIES))
        # Tuple-level sensitivity never weakens table-level handling.
        self.assertEqual(ga.effective_class("Restricted", "Internal"), "Restricted")
        self.assertEqual(ga.effective_class("Confidential", "Restricted"), "Restricted")

    def test_drift_requires_review(self):
        bad = copy.deepcopy(self.ann)
        bad["users"]["columns"]["new_field"] = {"classification": "Restricted"}
        with self.assertRaises(ValueError):
            ga.validate_catalog(self.catalog, bad, self.integration)
        for edit in (
            lambda d: d["tables"].pop("users"),
            lambda d: d["tables"]["users"]["fields"].pop("id"),
            lambda d: d["tables"]["users"]["fields"].update(password="Internal"),
            lambda d: d["tables"]["users"].update(domain="Payments"),
            lambda d: d["tables"]["users"].update(retention_profile="missing"),
            lambda d: d["domains"]["Identity and access"].update(owner="payment_owner"),
            lambda d: d["tables"]["legal_document_reviews"].update(environment_scope="source_candidate"),
        ):
            d = copy.deepcopy(self.catalog)
            edit(d)
            with self.assertRaises(ValueError):
                self.check(d)

    def test_access_and_raci_fail_closed(self):
        for edit in (
            lambda d: d["global_denials"].remove("customer_job_data_ai_training"),
            lambda d: d["global_denials"].remove("advertising_customer_data_sharing"),
            lambda d: d["global_denials"].remove("personal_data_sale"),
            lambda d: d["domains"]["Identity and access"]["access_routes"][0]["operations"].append("raw_export"),
            lambda d: d["domains"]["Identity and access"]["access_routes"][0].update(scope="partner_tenant"),
            lambda d: d["domains"]["Identity and access"].update(steward="account_owner"),
            lambda d: d["raci"]["business_definition"].update(A=["domain_owner", "domain_steward"]),
            lambda d: d["raci"]["access_review"].update(A="domain_steward"),
            lambda d: d["raci"]["retention_policy"].update(A="domain_owner"),
            lambda d: d["field_controls"].pop("users.password"),
            lambda d: d["field_controls"].update({"stripe_event_receipts.payload_encrypted": "credential"}),
        ):
            d = copy.deepcopy(self.catalog)
            edit(d)
            with self.assertRaises((ValueError, TypeError)):
                self.check(d)

    def test_no_approved_retention_or_disposition(self):
        for edit in (
            lambda d: d.update(status="ENFORCED"),
            lambda d: d["roles"]["account_owner"].update(appointment_status="APPOINTED"),
            lambda d: d["retention_profiles"]["transient_expired"].update(approval_status="APPROVED"),
            lambda d: d["retention_profiles"]["transient_expired"].update(disposition="auto_delete"),
            lambda d: d["retention_profiles"]["financial_evidence"].update(candidate_days_after_trigger=7),
            lambda d: d["tables"]["payments"].update(retention_profile="transient_expired"),
            lambda d: d["tables"]["admin_audit_logs"].update(retention_profile="operational_telemetry"),
            lambda d: d["copy_surfaces"].pop("backups"),
            lambda d: d["copy_surfaces"]["stripe"]["flow_ids"].pop(),
            lambda d: d["copy_surfaces"]["partner"]["flow_ids"].append("stripe-reserve"),
        ):
            d = copy.deepcopy(self.catalog)
            edit(d)
            with self.assertRaises(ValueError):
                self.check(d)

    def test_public_policy_alignment(self):
        policy = (ROOT / "frontend/privacy.php").read_text(encoding="utf-8")
        self.assertIn("does not sell personal data or share customer data for advertising", policy)
        self.assertIn("does not use customer job information or photographs to train AI models", policy)
        self.assertIn("OpenAI and Anthropic", policy)
        self.assertIn("estimate_ai", self.catalog["copy_surfaces"])
        self.assertIn("customer_job_data_ai_training", self.catalog["global_denials"])
        self.assertTrue(any(r["scope"] == "approved_estimate_inference" and r["role"] == "provider_service"
                            for r in self.catalog["domains"]["Estimating"]["access_routes"]))

    def sample(self):
        # Synthetic metadata only: invented column types, no claims about deployed schema.
        from test_data_dictionary import col, table
        return {"format": "trustfix-schema-v1", "tables": [
            table(name, [col(c, i + 1) for i, c in enumerate(sorted(t["fields"]))])
            for name, t in sorted(self.catalog["tables"].items())]}

    def test_offline_coverage_and_candidate_absence(self):
        s = self.sample()
        report = ga.audit(self.catalog, self.ann, self.integration, s)
        self.assertEqual(report["covered_tables"], self.counts["tables"])
        self.assertEqual(report["covered_fields"], self.counts["candidate_fields"])
        self.assertEqual(report["candidate_fields_not_observed"], 0)
        self.assertEqual(report["observed_field_overrides"], self.counts["field_controls"])
        self.assertEqual(report["record_quality"], "NOT_EVALUATED")
        self.assertEqual(report["runtime_access_enforcement"], "NOT_EVALUATED")
        self.assertEqual(report["retention_compliance"], "NOT_EVALUATED")
        self.assertEqual(report["policy_status"], ga.STATUS)
        s["tables"].reverse()
        self.assertEqual(ga.audit(self.catalog, self.ann, self.integration, s), report)
        s["tables"][0]["columns"].pop()
        narrower = ga.audit(self.catalog, self.ann, self.integration, s)
        self.assertEqual(narrower["candidate_fields_not_observed"], 1)
        self.assertEqual(narrower["observed_fields"], narrower["covered_fields"])
        self.assertEqual(narrower["uncovered_fields"], [])

    def test_unclassified_physical_drift_and_private_reports(self):
        from test_data_dictionary import col, table
        s = self.sample()
        s["tables"].append(table("new_fixture", [col("id", 1)]))
        s["tables"][0]["columns"].append(col("unknown_fixture", 100))
        report = ga.audit(self.catalog, self.ann, self.integration, s)
        self.assertEqual(report["uncovered_tables"], ["new_fixture"])
        self.assertEqual(len(report["uncovered_fields"]), 2)
        self.assertEqual(report["effective_handling_counts"]["Restricted"],
                         ga.audit(self.catalog, self.ann, self.integration, self.sample())["effective_handling_counts"]["Restricted"] + 2)
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp)
            snapshot = path / "snapshot.json"
            snapshot.write_text(dd.json_text(s))
            out = path / "reports"
            result = subprocess.run([sys.executable, "-B", str(ROOT/"tools/governance_audit.py"), "audit",
                                     "--snapshot", str(snapshot), "--out", str(out)],
                                    stdout=subprocess.PIPE, stderr=subprocess.PIPE)
            self.assertEqual(result.returncode, 1, result.stderr)
            self.assertIn(b"NOT_EVALUATED", result.stdout)
            self.assertEqual(out.stat().st_mode & 0o777, 0o700)
            self.assertEqual({p.name for p in out.iterdir()},
                             {"governance_coverage.json", "RETENTION_REGISTER.csv",
                              "ACCESS_REVIEW_MATRIX.csv", "GOVERNANCE_REPORT.md"})
            self.assertTrue(all((p.stat().st_mode & 0o777) == 0o600 for p in out.iterdir()))
            self.assertEqual(dd.read_json(out/"governance_coverage.json"), report)
            with (out/"RETENTION_REGISTER.csv").open(newline="") as f:
                rows = list(csv.DictReader(f))
                self.assertEqual(len(rows), self.counts["tables"])
                self.assertTrue(all(r["status"] == ga.STATUS for r in rows))
            with (out/"ACCESS_REVIEW_MATRIX.csv").open(newline="") as f:
                self.assertEqual(len(list(csv.DictReader(f))), self.counts["access_routes"])
            with self.assertRaises(OSError):
                ga.write_report(out, report, self.catalog, ROOT)
            with self.assertRaises(ValueError):
                ga.write_report(ROOT/"not-allowed", report, self.catalog, ROOT)


if __name__ == "__main__":
    unittest.main()
