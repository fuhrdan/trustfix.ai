# Data lineage and integration catalog (design)

TrustFix's operational MySQL database is the system of record for internal jobs, appointments, accounts and recorded payment workflow. External platforms remain authoritative for their own identifiers, processor outcomes and calendar events. This is a source-code-oriented view, not a live data-flow trace.

```mermaid
flowchart LR
  C[Customer / contractor] --> A[TrustFix frontend and API]
  P[Partner API / WordPress client] --> V[Partner identity and validation]
  V --> R[Partner request + member linkage]
  A --> J[Jobs and property]
  R --> J
  J --> AP[Appointment workflow]
  AP --> L[Calendar connection and event link]
  L --> CAL[Google or Microsoft calendar]
  J --> AG[Agreement and installments]
  AG --> S[Stripe operation requests]
  S --> ST[Stripe]
  ST --> W[Webhook inbox and processing]
  W --> PJ[Payments and payment journal]
  J -. structure only .-> M[Metadata snapshot]
  AP -. structure only .-> M
  PJ -. structure only .-> M
  M --> DD[Private dictionary and review queue]
```

Arrow directions describe principal flows, not permission scopes or every route. Partner/client activation and live Stripe and provider consent flows are separate acceptance gates. See:
- [Partner API](mappings/partner-api.md)
- [Stripe](mappings/stripe.md)
- [Calendar providers](mappings/calendar.md)

For each new integration, record: source owner and contract/version; authentication; incoming fields, transforms, destination and system of record; identifiers and deduplication; validation, failure/retry and reconciliation; classifications; approved retention; sandbox fixture and acceptance evidence. Never store credentials or raw customer payloads in mapping documents.

## Field-level lineage (M6.3.2)

The [integration register](integrations/README.md) expands these diagrams into
explicit source-to-target field edges. The machine-readable catalog distinguishes
database columns, API properties, runtime context and server constants; the
evidence inventory pins reviewed implementation files. See the existing
provider-specific overview documents above for wider context.
