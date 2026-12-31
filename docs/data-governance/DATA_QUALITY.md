# Data quality and reconciliation

Initial controls are design rules, not a claim that all production records currently satisfy them. M6.3 performs metadata and annotation checks; data-level quality queries require separate approval, test fixtures and access.

| Domain | Candidate control | How to verify |
|---|---|---|
| Identity | Required identifiers unique as specified; role assignments valid | Migration/constraint test; role/authorization tests |
| Properties/jobs | References exist; actor has authorization | FK map plus ownership feature tests |
| Appointments | UTC start before end, valid timezone/DST, expected revision and transitions | AppointmentTime/AppointmentService tests, overlapping-window tests |
| Partner requests | Partner scope retained in external ID deduplication, conflicting retries rejected | Partner V2 integration tests and composite unique keys |
| Payments | Integer minor units, currency consistency, journal/processor reconciliation | Payment agreement, journal and event-inbox tests; approved synthetic reconciliation |
| Stripe | Signed webhook, mode guard, idempotent receipt/operation; processing must finish separately | Signed fixture and replay tests; approved live acceptance gate later |
| Calendar | Local-to-provider event link stable, retries and revoked connections handled | CalendarSyncTest and provider sandbox acceptance |
| Privacy | Restricted fields not included in exports; unknown classifications reviewed | Metadata test, permissions/export review |
| Operations | Deployment migration source & observed schema reviewed | CI hash inventory plus same-environment compare |

Proposed metrics: annotation coverage by physical columns; unresolved definitions; unclassified fields; unexpected physical drift; integration failure/retry counts; duplicate/orphan exceptions in approved test environments. Baseline actual counts after staging capture, not from migration guesses. Data stewards review exceptions before promotion. Where a rule is not a database constraint, an application test or reconciliation may be needed.

## Executable controls (M6.3.3)

The [quality register](quality/README.md) defines explicit source-pinned structural checks and synthetic logical predicates. Run it against a private metadata snapshot; a successful synthetic test does not certify record quality, financial reconciliation, authorization or provider operation.
