# Partner API v2 — source-to-target mapping

Design scope from PartnerV2Controller, partner models and appointment service. This is not evidence of a live partner connection.

| Source | Transformation / identity rule | Target |
|---|---|---|
| Authenticated partner client | Resolve client, active state and authorized scope; do not persist bearer token as request data | partner_api_clients |
| External member identifier | Resolve in partner namespace | partner_member_accounts.external_member_id, user_id |
| External service request ID | Deduplicate and associate with the authenticated partner | partner_service_requests.external_request_id, partner_api_client_id |
| Validated repair request | Validate service intake; record internal job and relationship | jobs, partner_service_requests.job_id |
| Appointment intent external operation ID | Validate target and fingerprint; reject mismatched replay; scope to request and operation | partner_v2_operations.external_operation_id, request_fingerprint |
| Proposed time window and timezone | Validate timezone and convert to UTC; apply appointment workflow | partner_v2_operations.starts_at, ends_at, timezone; job_appointments as applicable |
| Target revision | Check against current appointment version; reject stale action | partner_v2_operations.target_revision, job_appointments.revision |
| Query status/events/appointments | Scope access to authenticated partner; derive response from linked job/appointment | API response, not new independent source of truth |

API contracts: `docs/api/partner-v2.md`, `docs/api/partner-v2.openapi.json`.
Endpoints include `/api/partner/v2/service-requests` and per-request `appointment-intents`, `appointments`, `events`. Review the contract for exact field names, response and error codes. No partner features enabled by this release. Acceptance: synthetic partner test, replay, ownership, conflict cases and an actual approved sandbox WordPress/client integration.
