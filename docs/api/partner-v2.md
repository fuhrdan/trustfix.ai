# TrustFix v2 contract
Base (staging): https://api.example.test/api/partner/v2
Authenticate on trusted backend only with Authorization: Bearer <partner token>.
Use HTTPS, Accept: application/json and Content-Type: application/json for writes.
Do not follow redirects with Authorization. Do not log tokens. V2 credentials
must contain only integration:* scopes, no legacy v1 scopes. PARTNER_API_V2_ENABLED
comes off by default; it does not enable the v1 switch. Existing v1 clients
continue as before. Token rotation/deactivation and mapping deactivation revoke
access. Resource checks include tenant, active mapping, active account, and
equality of the mapped account with the job's customer.

| Method | Relative path | Scope |
|---|---|---|
| GET | /capabilities | any integration scope |
| GET | /services | integration:read |
| GET | /service-requests?member_id=wp:25&page=1&per_page=25 | integration:read |
| POST | /service-requests | integration:write |
| GET | /service-requests/{externalRequestId} | integration:read |
| GET | /service-requests/{externalRequestId}/appointments | integration:appointments:read |
| GET | /service-requests/{externalRequestId}/appointment-intents | integration:appointments:read |
| POST | /service-requests/{externalRequestId}/appointment-intents | integration:appointments:read AND integration:appointments:request |
| GET | /service-requests/{externalRequestId}/events | integration:read; appointment event types require integration:appointments:read |

See openapi-v2.json and integrations/examples. The catalog initially matches the
five existing TrustFix required skill codes. Include the same exact external ID
and normalized body on retries (200 replay; 201 new); changed body, old v1 ID
collision, or a changed appointment revision yields 409. External identifiers
are 1–128 characters beginning with an ASCII alphanumeric; permitted subsequent
characters are alphanumeric, dot, underscore, colon, dash. Prefer random IDs;
treat case as significant, never reuse IDs. Idempotency receipts last while the
underlying service request is retained. Do not delete test requests until done.
No arbitrary job/account IDs accepted on creation; no budget, price, roles,
contractor selection, card data, user identifiers beyond mapped member reference,
or raw appointment mutations. Unknown POST fields rejected. Creation requires
an active mapped TrustFix user with customer/company capability.

A service request returns an external ID, mapped member ID, numeric job ID,
current job status, created timestamp and relative job/schedule paths. Root
those paths at the operator-configured trusted frontend URL. TrustFix login
and normal job-level authorization still apply; after login use My Jobs if
the login flow does not resume the exact deep link automatically.

Calendar appointment response lists canonical UTC times and recorded timezone,
status, kind, revision; no actor IDs. Intent request body:
    {"external_intent_id":"pref-001","action":"request","timezone":"America/Denver","start_local":"2027-01-05T10:00","end_local":"2027-01-05T11:00"}
Reschedule: action=reschedule, current appointment_id and revision plus three
time fields. Cancel: action=cancel, current appointment_id and revision only.
Target must be an unstarted appointment on the same request's job and revision
must match. Closed/held jobs reject new intents; a pending posted job can receive
a preferred time for later human review. DST gaps/folds and past or invalid
windows are rejected using M2 validation. Receipt status is always received and
booking_changed=false. It is NOT an appointment or confirmed availability.
The job workspace records the requested window in UTC and a clear system note.
The partner must poll canonical appointments to observe accepted changes.
Maximum 50 intents per retained job; use hosted workspace if limit reached.

Pagination: page 1..10000, per_page 1..100 default 25; data + pagination
(page, per_page, has_more), newest first. Poll events by request using newest
pages; deduplicate immutable event_id, e.g. job-activity-123, and reconcile
request/appointment snapshots regularly. IDs are not a guaranteed commit-order
cursor. No raw text/metadata or globally searchable events. V2 does not send
webhooks. No guaranteed replay/outbox or webhook-specific rate/certification yet.

Responses: 200 success or replay, 201 created, 401 bad/revoked credential,
403 scope/role denied, 404 absent or not authorized, 409 conflicting ID/state,
415 non-JSON write, 422 validation/mapping, 429 throttle, 503 disabled.
The v2 HTTP path is stable; additive fields may appear. Breaking changes require
a new version. Do not transfer a v2 token to frontend JS, expose it in source,
or use it to authorize WordPress users without a real member mapping.
