# M2 authenticated scheduling API
Paths relative to the existing /api base, with JWT bearer auth, active-account
middleware, admin audit, throttling. Actor identity comes from token, never JSON.
No public scheduling or partner-token scope changes.

| Method | Path | Purpose |
|---|---|---|
| GET | /jobs/{id}/appointments?page=1 | Job status, capabilities, active visit, history 50/page |
| POST | /jobs/{id}/appointments | Propose visit |
| POST | /jobs/{id}/appointments/{appointmentId}/confirm | Other participant confirms |
| POST | /jobs/{id}/appointments/{appointmentId}/reschedule | New proposal; previous reservation released |
| POST | /jobs/{id}/appointments/{appointmentId}/cancel | Cancel planned visit only |
| POST | /jobs/{id}/appointments/{appointmentId}/finish | Assigned contractor records actual end |
| POST | /jobs/{id}/start | Existing accepted-job start; records visit |
| POST | /jobs/{id}/appointments/start-next | Assigned contractor starts another visit for in-progress job |
| GET | /calendar/appointments?from=2027-01-04&to=2027-01-11&timezone=America%2FDenver | Own calendar; exclusive end date; max 42 calendar days (43 actual days cap for DST), max 500 records |

Proposal body:
    {"start_local":"2027-01-05T10:00","end_local":"2027-01-05T11:30","timezone":"America/Denver"}

Minute-precision local datetime plus IANA timezone. Invalid dates, DST gaps/folds,
nonfuture proposals, durations over 24 hours and starts beyond one year rejected.
UTC persisted and returned with Z. Confirm/cancel/finish require {"revision":1};
reschedule includes time fields AND revision. Read updated revision after writes.

Representative response:
    {"id":42,"job_id":123,"customer_id":18,"contractor_id":27,"proposed_by":27,
     "confirmed_by":null,"kind":"scheduled","status":"proposed","timezone":"America/Denver",
     "revision":1,"starts_at":"2027-01-05T17:00:00Z","ends_at":"2027-01-05T18:30:00Z",
     "actual_started_at":null,"actual_ended_at":null}

200/201 success; 401 unauthenticated; 403 forbidden; 404 unknown; 409 conflict,
stale revision, or existing guard denial; 422 invalid inputs; 429 throttled.
Calendar returns only participant records and job status, no address/contact.
Admin job-scoped read allowed. All starts retain existing funding guards.
Job lock, then participant row locks in sorted ID order serialize distributed
booking changes; lock-based overlap check sees confirmed intervals across both
roles. Half-open intervals allow adjacent appointments. Active actual work blocks
other actual starts. Optimistic revision prevents stale appointment changes.
Job activities retain before/after; system messages appear in workspace. No
automatic notification delivery for appointments is implemented.

See partner-v2.md for partner appointment intents and ../calendar-providers.md for external calendar setup. TrustFix reservations remain canonical.
