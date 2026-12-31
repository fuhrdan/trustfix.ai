# Google Calendar / Microsoft Outlook — source-to-target mapping

Design scope: CalendarConnectionController, CalendarProvider, CalendarSyncService and appointment services. Confirm provider configuration, consent, refresh, disconnect and retries in a sandbox before enabling providers.

| Source / consumer | Transformation / identity control | Target |
|---|---|---|
| Authenticated user selects provider | Scope connection by user and provider | calendar_connections.user_id, provider |
| OAuth callback / token response | Validate state and PKCE flow, retain encrypted credentials, track expiry | calendar_connections.state_hash, code_verifier, access_token, refresh_token, token_expires_at |
| Provider identity | Capture linkable identity digest | calendar_connections.identity_hash |
| Eligible TrustFix appointment | Convert/retain UTC time window and IANA timezone; use limited event payload | job_appointments.starts_at, ends_at, timezone → provider event |
| Remote API response | Preserve event correlation key and provider identifier | calendar_event_links.event_key, remote_event_id, job_appointment_id |
| Changes / cancellation | Reconcile eligible updates/removal, track retries and processing result | calendar_event_links.status, applied_hash, attempts, retry_at |
| Disconnection / revoked credentials | Use provider-specific lifecycle; do not assume remote deletion succeeded | calendar_connections.status, last_error |

TrustFix appointments are the internal scheduling authority; the sync design links events outward. Do not imply arbitrary remote event edits are imported into TrustFix. Provider credentials and private event contents must not appear in a dictionary/analytics export. Exact OAuth scopes and provider format are in application config and docs/calendar-providers.md; no provider settings changed here.
