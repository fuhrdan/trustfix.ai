"""Regression controls for M6.3.1's engineering-proposed annotations."""
import json
from pathlib import Path
import unittest

GOV = Path(__file__).resolve().parents[2] / "docs/data-governance"


class FieldRefinementTests(unittest.TestCase):
    def setUp(self):
        self.catalog = json.loads((GOV / "annotations.json").read_text(encoding="utf-8"))["tables"]
        self.manifest = json.loads((GOV / "field_review_manifest.json").read_text(encoding="utf-8"))

    def test_all_reviewed_candidates_are_defined_and_classified(self):
        self.assertEqual(self.manifest["format"], "trustfix-field-review-v1")
        fields = self.manifest["fields"]
        self.assertTrue(fields)
        unique = {(x["table"], x["column"]) for x in fields}
        self.assertEqual(len(fields), len(unique))
        for field in fields:
            self.assertIn(field["prior_status"], ("missing", "Unclassified"))
            d = self.catalog[field["table"]]["columns"][field["column"]]
            self.assertIn(d["classification"], ("Internal", "Confidential", "Restricted"))
            self.assertEqual(set(d), {"classification", "description", "source", "rule"})
            for key in ("description", "source", "rule"):
                self.assertTrue(d[key].strip())
                self.assertNotIn("business definition pending", d[key].lower())
                self.assertNotIn("review required", d[key].lower())

    def test_security_sensitive_fields_are_not_downgraded(self):
        groups = {
            "blocked_ips": ("ip_address", "reason", "blocked_by", "unblocked_by"),
            "login_attempts": ("email", "ip_address", "user_agent", "risk_score"),
            "users": ("name", "username", "password", "lat", "lng"),
            "contractor_profiles": ("license_number", "background_check_status", "insurance_expiration_date"),
            "calendar_connections": ("access_token", "refresh_token", "code_verifier"),
            "stripe_operation_requests": ("credential_sha256", "payload_encrypted", "idempotency_key"),
            "legal_document_reviews": ("fingerprint", "statement", "version"),
            "cache": ("key", "value"),
            "cache_locks": ("owner",),
            "queue_job_batches": ("options",),
            "admin_audit_logs": ("summary", "route_path"),
        }
        for table, columns in groups.items():
            for column in columns:
                with self.subTest(table=table, column=column):
                    self.assertEqual(self.catalog[table]["columns"][column]["classification"], "Restricted")

    def test_semantic_distinctions_remain_explicit(self):
        def definition(table, col):
            return self.catalog[table]["columns"][col]["description"].lower()
        self.assertIn("not a user id", definition("change_orders", "requested_by"))
        self.assertIn("decimal", definition("jobs", "agreed_price"))
        self.assertIn("draft", definition("legal_document_reviews", "version"))
        self.assertIn("heuristic", definition("login_attempts", "risk_score"))
        self.assertIn("additive", definition("user_roles", "id"))
        self.assertIn("not a verified", self.catalog["job_estimates"]["columns"]["project_type"]["rule"].lower())
        self.assertIn("basis points", definition("payment_agreements", "platform_fee_basis_points"))
        self.assertIn("not evidence", self.catalog["contractor_profiles"]["columns"]["stripe_payouts_enabled"]["rule"].lower())


if __name__ == "__main__":
    unittest.main()
