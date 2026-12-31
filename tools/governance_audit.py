#!/usr/bin/env python3
"""Review proposed governance coverage against dictionary and offline schema metadata."""
import argparse
from collections import Counter
import csv
import json
import os
from pathlib import Path
import sys

import data_dictionary as dd

ROOT = Path(__file__).resolve().parents[1]
GOV = Path("docs/data-governance")
CATALOG = GOV / "stewardship/governance_catalog.json"
STATUS = "PROPOSED_NOT_ENFORCED"
DENIALS = {
    "personal_data_sale", "advertising_customer_data_sharing", "customer_job_data_ai_training",
    "direct_database_access_from_catalog", "raw_restricted_export",
    "automatic_disposition", "implicit_permission_grant",
}
RACI_ACTIVITIES = {"business_definition", "quality_exception", "access_review", "retention_policy",
                   "disposition_execution", "schema_contract_change", "privacy_request_review", "incident_response"}
SCOPE_OPS = {
    "policy_review": {"metadata_review", "aggregate_review"},
    "approved_change": {"metadata_review"},
    "own_account": {"workflow_read", "workflow_write"},
    "authorized_job": {"workflow_read", "workflow_write"},
    "assigned_job": {"workflow_read", "workflow_write"},
    "own_profile": {"workflow_read", "workflow_write"},
    "approved_public_view": {"workflow_read"},
    "assigned_case": {"workflow_read", "workflow_write"},
    "partner_tenant": {"workflow_read", "workflow_write"},
    "consented_connection": {"workflow_read", "workflow_write"},
    "approved_payment_case": {"workflow_read", "workflow_write"},
    "approved_privacy_case": {"workflow_read"},
    "approved_estimate_inference": {"workflow_read"},
}
ACTOR_SCOPES = {
    "customer": {"own_account", "authorized_job", "approved_public_view"},
    "contractor": {"own_account", "assigned_job", "own_profile"},
    "support_operator": {"assigned_case"},
    "partner_client": {"partner_tenant"},
    "provider_service": {"consented_connection", "approved_payment_case", "approved_estimate_inference"},
    "payment_operator": {"approved_payment_case"},
    "privacy_reviewer": {"approved_privacy_case"},
}
COPY_SURFACES = {"mysql", "private_storage", "backups", "runtime", "metadata_exports",
                 "stripe", "partner", "calendar", "oidc", "mail", "estimate_ai"}
SYSTEM_SURFACE = {"Partner API v2": "partner", "Stripe": "stripe", "Calendars": "calendar",
                  "Google Calendar": "calendar", "Microsoft Calendar": "calendar"}
FIELD_PROFILES = {"credential", "opaque_payload", "private_file", "evidence_digest"}
# Security-sensitive minimums independent of the editable registry.
REQUIRED_CREDENTIALS = {
    "users.password", "users.remember_token", "password_reset_tokens.token",
    "oidc_flow_tokens.token_hash", "calendar_connections.access_token",
    "calendar_connections.refresh_token", "calendar_connections.code_verifier",
    "calendar_connections.state_hash", "contractor_invitations.token_hash",
    "partner_api_clients.api_token_hash", "partner_api_clients.token_hint",
    "partner_api_clients.webhook_secret", "stripe_event_processing.lease_token",
    "stripe_operation_processing.lease_token",
}
REQUIRED_OPAQUE = {"sessions.payload", "cache.value", "queue_jobs.payload", "queue_failed_jobs.payload",
                   "queue_failed_jobs.exception", "oidc_flow_tokens.claims", "stripe_event_receipts.payload_encrypted",
                   "stripe_operation_requests.payload_encrypted", "payment_agreements.scope_snapshot",
                   "payment_agreements.schedule_snapshot", "job_estimates.pricing_snapshot",
                   "job_estimate_revisions.snapshot"}
REQUIRED_PRIVATE = {"documents.file_path", "job_images.image_path", "property_images.image_path",
                    "contractor_documents.stored_filename", "contractor_documents.original_filename"}
REQUIRED_EVIDENCE = {"legal_document_reviews.document_hashes", "legal_document_reviews.fingerprint",
                     "stripe_event_receipts.payload_sha256", "stripe_operation_requests.credential_sha256",
                     "stripe_operation_requests.payload_sha256", "payment_agreements.scope_sha256",
                     "payment_agreements.agreement_sha256"}
MINIMUM_CONTROLS = {"credential": REQUIRED_CREDENTIALS, "opaque_payload": REQUIRED_OPAQUE,
                    "private_file": REQUIRED_PRIVATE, "evidence_digest": REQUIRED_EVIDENCE}
CLASS_RANK = {c: i for i, c in enumerate(dd.CLASSES)}


def need(ok, msg):
    if not ok:
        raise ValueError(msg)


def nonempty(v):
    need(isinstance(v, str) and bool(v.strip()), "Missing policy text")


def listset(v):
    need(isinstance(v, list) and all(isinstance(x, str) for x in v) and len(set(v)) == len(v),
         "Invalid or duplicate policy list")
    return set(v)


def mapping(v):
    need(isinstance(v, dict) and v, "Missing policy mapping")
    return v


def proposed(value):
    need(value == "PROPOSED", "M6.3.4 catalog must stay proposed")


def validate_catalog(data, ann, integration):
    dd.keys(data, "format status global_denials roles domains raci retention_profiles tables "
                  "field_control_profiles field_controls copy_surfaces")
    need(data["format"] == "trustfix-governance-v1" and data["status"] == STATUS, "Unsupported governance status")
    need(listset(data["global_denials"]) == DENIALS, "Required safeguards missing or changed")
    roles = mapping(data["roles"])
    for name, role in roles.items():
        dd.name(name)
        dd.keys(role, "label responsibility appointment_status")
        nonempty(role["label"]); nonempty(role["responsibility"]); proposed(role["appointment_status"])
    need(set(ACTOR_SCOPES) | {"technical_custodian", "security_reviewer", "policy_approver"} <= set(roles),
         "Missing required governance roles")

    domains = mapping(data["domains"])
    need(set(domains) == {t["domain"] for t in ann.values()}, "Domain coverage differs from dictionary")
    access_count = 0
    for name, d in domains.items():
        dd.keys(d, "owner steward custodian reviewers approval_status access_routes")
        proposed(d["approval_status"])
        trio = [d[x] for x in ("owner", "steward", "custodian")]
        need(len(set(trio)) == 3 and set(trio) <= set(roles), "Missing or overlapping governance assignments")
        need(d["custodian"] == "technical_custodian", "Unexpected custodian")
        need(listset(d["reviewers"]) == {"privacy_reviewer", "security_reviewer"}
             and not set(trio) & set(d["reviewers"]), "Independent reviewers required")
        routes = d["access_routes"]
        need(isinstance(routes, list) and routes, "Missing access routes")
        seen = set()
        for route in routes:
            dd.keys(route, "role scope purpose operations")
            actor, scope = route["role"], route["scope"]
            nonempty(route["purpose"])
            need(actor in roles and scope in SCOPE_OPS, "Unknown access actor or scope")
            ops = listset(route["operations"])
            need(ops and ops <= SCOPE_OPS[scope], "Access route exceeds scope")
            allowed = ({"policy_review"} if actor in trio[:2] else
                       {"approved_change"} if actor == trio[2] else ACTOR_SCOPES.get(actor, set()))
            need(scope in allowed, "Actor scope not permitted")
            special = {"partner_tenant": "Partner integrations", "consented_connection": "Scheduling and calendar",
                       "approved_payment_case": "Payments", "approved_privacy_case": "Privacy and consent",
                       "approved_estimate_inference": "Estimating"}
            need(scope not in special or name == special[scope], "Actor scope does not match domain")
            need((actor, scope) not in seen, "Duplicate access route")
            seen.add((actor, scope))
            access_count += 1
        need({(trio[0], "policy_review"), (trio[1], "policy_review"),
              (trio[2], "approved_change")} <= seen, "Missing core access review route")

    raci = mapping(data["raci"])
    need(set(raci) == RACI_ACTIVITIES, "RACI coverage differs")
    for activity, r in raci.items():
        dd.keys(r, "R A C I")
        c, i = listset(r["C"]), listset(r["I"])
        need(isinstance(r["R"], str) and isinstance(r["A"], str), "RACI requires a single R and A")
        for d in domains.values():
            resolved = {"domain_owner": d["owner"], "domain_steward": d["steward"],
                        "domain_custodian": d["custodian"]}
            all_items = [resolved.get(v, v) for v in [r["R"], r["A"]] + sorted(c) + sorted(i)]
            need(set(all_items) <= set(roles) and len(set(all_items)) == len(all_items),
                 "RACI role missing or conflicting")
    need(raci["retention_policy"]["A"] == "policy_approver" and
         raci["disposition_execution"]["R"] == "domain_custodian" and
         raci["disposition_execution"]["A"] == "domain_owner", "Disposition accountability changed")

    profiles = mapping(data["retention_profiles"])
    for name, p in profiles.items():
        dd.name(name)
        dd.keys(p, "label trigger candidate_days_after_trigger approval_status disposition review_requirements rationale")
        proposed(p["approval_status"])
        for field in ("label", "trigger", "review_requirements", "rationale"):
            nonempty(p[field])
        days = p["candidate_days_after_trigger"]
        need(days is None or type(days) is int and 1 <= days <= 3650, "Invalid candidate review window")
        need(p["disposition"] in ("review_minimization", "preserve_pending_review"),
             "No automatic disposal is allowed")
        need(p["disposition"] != "preserve_pending_review" or days is None,
             "Preservation profile must not specify a candidate expiry")
    for name in ("financial_evidence", "security_evidence", "consent_evidence"):
        need(name in profiles and profiles[name]["disposition"] == "preserve_pending_review",
             "Evidence preservation profile missing")

    tables = mapping(data["tables"])
    need(set(tables) == set(ann), "Table coverage differs; review stewardship registry")
    used = set()
    for name, t in tables.items():
        dd.name(name)
        dd.keys(t, "domain classification retention_profile environment_scope fields")
        a = ann[name]
        need(t["domain"] == a["domain"] and t["classification"] == a["classification"],
             "Dictionary table domain or classification changed")
        need(roles[domains[t["domain"]]["owner"]]["label"] == a["owner"],
             "Owner role differs from dictionary")
        need(t["retention_profile"] in profiles, "Missing retention profile")
        used.add(t["retention_profile"])
        need(t["environment_scope"] == ("staging_only" if name == "legal_document_reviews" else "source_candidate"),
             "Unexpected environment scope")
        expected = {field: v["classification"] for field, v in a["columns"].items()}
        need(t["fields"] == expected, "Field inventory/classification changed: " + name)
        need(all(c in CLASS_RANK and c != "Unclassified" for c in expected.values()) and
             t["classification"] in CLASS_RANK and t["classification"] != "Unclassified",
             "Unclassified fields or table require governance review")
        if t["domain"] == "Payments":
            need(t["retention_profile"] == "financial_evidence", "Payment evidence cannot use ordinary cleanup")
        if name == "legal_document_reviews":
            need(t["retention_profile"] == "consent_evidence", "Consent evidence requires dedicated review")
        if name in ("login_attempts", "blocked_ips", "admin_audit_logs"):
            need(t["retention_profile"] == "security_evidence", "Security evidence requires dedicated review")
    need(used == set(profiles), "Unused retention profile requires review")

    field_profiles = mapping(data["field_control_profiles"])
    need(set(field_profiles) == FIELD_PROFILES, "Field handling profiles changed")
    for p in field_profiles.values():
        dd.keys(p, "handling retention_review")
        nonempty(p["handling"]); nonempty(p["retention_review"])
    controls = mapping(data["field_controls"])
    for ref, profile in controls.items():
        parts = ref.split(".")
        need(len(parts) == 2 and parts[0] in tables and parts[1] in tables[parts[0]]["fields"],
             "Field control points to unknown field")
        need(profile in FIELD_PROFILES and tables[parts[0]]["fields"][parts[1]] == "Restricted",
             "Sensitive override must retain Restricted classification")
    for profile, refs in MINIMUM_CONTROLS.items():
        need(all(controls.get(ref) == profile for ref in refs), "Required sensitive handling control missing")

    copies = mapping(data["copy_surfaces"])
    need(set(copies) == COPY_SURFACES, "Copy surface register incomplete")
    flow_index = {}
    for f in integration["flows"]:
        need(f["id"] not in flow_index and f["system"] in SYSTEM_SURFACE, "Unexpected integration flow")
        flow_index[f["id"]] = SYSTEM_SURFACE[f["system"]]
    assigned = set()
    for name, surface in copies.items():
        dd.keys(surface, "scope owner flow_ids review approval_status")
        nonempty(surface["scope"]); nonempty(surface["review"]); proposed(surface["approval_status"])
        need(surface["owner"] in {d["owner"] for d in domains.values()}, "Unknown copy-surface owner")
        ids = listset(surface["flow_ids"])
        need(not ids & assigned and all(flow_index.get(f) == name for f in ids), "Wrong or duplicate flow assignment")
        assigned |= ids
    need(assigned == set(flow_index), "Missing integration copy-surface review")
    return {"domains": len(domains), "roles": len(roles), "tables": len(tables),
            "candidate_fields": sum(len(t["fields"]) for t in tables.values()),
            "retention_profiles": len(profiles), "field_controls": len(controls),
            "copy_surfaces": len(copies), "integration_flows": len(assigned),
            "access_routes": access_count, "raci_activities": len(raci)}


def effective_class(table_class, field_class):
    return max((table_class, field_class), key=CLASS_RANK.get)


def audit(data, ann, integration, snapshot):
    counts = validate_catalog(data, ann, integration)
    snapshot = dd.canonical(snapshot)
    observed = {t["name"]: {c["name"] for c in t["columns"]} for t in snapshot["tables"]}
    candidates = {(table, col) for table, t in data["tables"].items() for col in t["fields"]}
    actual = {(table, col) for table, fields in observed.items() for col in fields}
    missing = actual - candidates
    missing_tables = set(observed) - set(data["tables"])
    absent = candidates - actual
    rows = []
    handling = Counter()
    overrides = 0
    for table, names in sorted(observed.items()):
        t = data["tables"].get(table)
        if not t:
            continue
        known = set(t["fields"]) & names
        d = data["domains"][t["domain"]]
        rows.append({"table": table, "domain": t["domain"], "owner": d["owner"], "steward": d["steward"],
                     "retention_profile": t["retention_profile"], "observed_fields": len(names),
                     "covered_fields": len(known), "environment_scope": t["environment_scope"]})
        for c in known:
            handling[effective_class(t["classification"], t["fields"][c])] += 1
            overrides += table + "." + c in data["field_controls"]
    # Unknown metadata retains a restricted handling floor while coverage still fails.
    handling["Restricted"] += len(missing)
    return {"format": "trustfix-governance-report-v1", "scope": "schema_snapshot_only",
            "policy_status": STATUS, "record_quality": "NOT_EVALUATED",
            "runtime_access_enforcement": "NOT_EVALUATED", "retention_compliance": "NOT_EVALUATED",
            "approval_status": "PENDING_ROLE_APPOINTMENTS_AND_POLICY_APPROVAL",
            "catalog": counts, "observed_tables": len(observed), "observed_fields": len(actual),
            "covered_tables": len(observed) - len(missing_tables), "covered_fields": len(actual) - len(missing),
            "uncovered_tables": sorted(missing_tables), "uncovered_fields": sorted(".".join(p) for p in missing),
            "candidate_fields_not_observed": len(absent),
            "candidate_tables_not_observed": len(set(data["tables"]) - set(observed)),
            "effective_handling_counts": dict(handling), "observed_field_overrides": overrides,
            "table_coverage": rows}


def private_open(out, name):
    return os.fdopen(os.open(str(out / name), os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600),
                     "w", encoding="utf-8", newline="")


def csv_row(writer, values):
    writer.writerow([dd.safe_cell(v) for v in values])


def write_report(out, report, data, root):
    out = Path(out).absolute()
    need(out.resolve() == out and out.parent.resolve() == out.parent and out != root and root not in out.parents,
         "Use a fresh private output directory outside the repository")
    out.mkdir(mode=0o700)
    with private_open(out, "governance_coverage.json") as f:
        f.write(dd.json_text(report))
    with private_open(out, "RETENTION_REGISTER.csv") as f:
        w = csv.writer(f)
        csv_row(w, ["table", "domain", "owner_role", "steward_role", "profile",
                    "trigger", "candidate_days_after_trigger", "disposition", "review_requirements", "status"])
        for t in report["table_coverage"]:
            p = data["retention_profiles"][t["retention_profile"]]
            csv_row(w, [t["table"], t["domain"], t["owner"], t["steward"], t["retention_profile"], p["trigger"],
                        "TBD" if p["candidate_days_after_trigger"] is None else p["candidate_days_after_trigger"],
                        p["disposition"], p["review_requirements"], "PROPOSED_NOT_ENFORCED"])
    with private_open(out, "ACCESS_REVIEW_MATRIX.csv") as f:
        w = csv.writer(f)
        csv_row(w, ["domain", "role", "scope", "operations", "purpose", "status"])
        for domain, d in sorted(data["domains"].items()):
            for route in d["access_routes"]:
                csv_row(w, [domain, route["role"], route["scope"], ", ".join(route["operations"]),
                            route["purpose"], "PROPOSED_NOT_ENFORCED"])
    with private_open(out, "GOVERNANCE_REPORT.md") as f:
        f.write("# Governance coverage (proposed, not enforced)\n\n"
                "This is an offline metadata report. Record quality, runtime access enforcement and retention compliance were not evaluated. "
                "No roles appointed, no access granted, no disposal authorized.\n\n")
        f.write("Covered tables: {covered_tables}/{observed_tables}; covered fields: {covered_fields}/{observed_fields}. "
                "Source-candidate fields not in this snapshot: {candidate_fields_not_observed}.\n\n".format(**report))
        f.write("## Proposed table responsibilities\n\n| Table | Domain | Owner role | Steward role | Retention profile | Fields covered |\n"
                "|---|---|---|---|---|---|\n")
        for t in report["table_coverage"]:
            f.write("| " + " | ".join(dd.markdown(t[k]) for k in
                                      ("table", "domain", "owner", "steward", "retention_profile"))
                    + " | {covered_fields}/{observed_fields} |\n".format(**t))
        f.write("\n## Uncovered metadata (review required)\n\n")
        for ref in report["uncovered_fields"]:
            f.write("- " + dd.markdown(ref) + "\n")
        if not report["uncovered_fields"]:
            f.write("None.\n")
        f.write("\nAll temporal windows are candidate review proposals, not active deadlines. Unknown fields must be treated as Restricted.\n")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("action", choices=("check", "audit"))
    parser.add_argument("--root", default=str(ROOT))
    parser.add_argument("--catalog")
    parser.add_argument("--snapshot")
    parser.add_argument("--out")
    args = parser.parse_args()
    root = Path(args.root).resolve()
    need((args.action == "audit") == bool(args.snapshot), "Audit requires a snapshot; check does not")
    need(not args.out or args.action == "audit", "Only audit accepts a report path")
    ann = dd.annotations(root / GOV / "annotations.json")
    integration = dd.read_json(root / GOV / "integrations/contract_catalog.json")
    data = dd.read_json(args.catalog or root / CATALOG)
    counts = validate_catalog(data, ann, integration)
    print("PASS: {domains} domains, {tables} tables, {candidate_fields} candidate fields, {retention_profiles} proposed retention profiles, "
          "{field_controls} sensitive field controls, {access_routes} access review routes, {integration_flows} mapped flows.".format(**counts))
    print("Policy status: PROPOSED_NOT_ENFORCED. All appointments and approvals pending.")
    if args.action == "check":
        return 0
    report = audit(data, ann, integration, dd.read_json(args.snapshot))
    print("Metadata: {covered_tables}/{observed_tables} tables/views, {covered_fields}/{observed_fields} observed fields covered; "
          "{candidate_fields_not_observed} source candidates not observed.".format(**report))
    print("Uncovered field count: {}. Record, access enforcement and retention compliance: NOT_EVALUATED.".format(len(report["uncovered_fields"])))
    if args.out:
        write_report(args.out, report, data, root)
        print("Private governance reports written.")
    return int(bool(report["uncovered_tables"] or report["uncovered_fields"]))


if __name__ == "__main__":
    try:
        sys.exit(main())
    except (ValueError, TypeError, KeyError, AttributeError, OSError) as exc:
        # Keep malformed metadata or input values out of console output.
        msg = str(exc) if isinstance(exc, ValueError) and not isinstance(exc, json.JSONDecodeError) else type(exc).__name__
        print("STOP: " + msg, file=sys.stderr)
        sys.exit(1)
