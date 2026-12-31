# Business glossary (proposed)

| Term | Meaning | Related data |
|---|---|---|
| Customer | Account requesting or responsible for a repair job. | users, jobs, properties |
| Contractor | Service provider account and associated business profile; authorization is not inferred solely from a profile. | users, user_roles, contractor_profiles |
| Property | Physical service location; authorization may include associated users. | properties, property_users |
| Job | TrustFix service request and lifecycle record. | jobs |
| Estimate | Proposed scope/cost model, potentially revised before acceptance; not a payment. | job_estimates, job_estimate_revisions |
| Change order | Proposed/approved change to job scope and price. | change_orders |
| Appointment | A scheduled visit linked to a job; a proposal is not a confirmation. | job_appointments |
| Appointment revision | Version used to detect stale scheduling actions. | job_appointments.revision |
| Partner | Authorized external API client, not the same thing as a contractor. | partner_api_clients |
| External request ID | Service request identifier meaningful within a partner namespace. | partner_service_requests.external_request_id |
| Payment agreement | Versioned financial/scope terms bound to an agreement hash. | payment_agreements |
| Installment | Payable amount associated with an agreement/milestone. | payment_installments |
| Payment journal | Financial-event history supporting reconciliation, not necessarily a bank settlement statement. | payment_journal_entries |
| Webhook receipt | Authenticated processor event receipt (separate from processing completion). | stripe_event_receipts, stripe_event_processing |
| Calendar connection | User-authorized provider connection used for synchronization. | calendar_connections |
| Data lineage | Trace from source data through validation/transformation to destination and consumer. | mappings/ |
| Data owner | Proposed functional role accountable for definition and approved use. | annotations.json |
| Data steward | Role responsible for reviewing definitions and quality exceptions. | governance review workflow |
| Restricted | Credential, identity, financial, private content or other high-risk data; strongest handling. | DATA_CLASSIFICATION.md |
