# Source-derived table catalog

This catalog is a candidate inventory from repository migrations and known framework/staging tables. It is not a database snapshot. All business definitions, classifications and owner roles are proposed. Field candidates can include historical names; the generator joins only columns that physically exist.

| Table | Domain | Proposed classification | Purpose |
|---|---|---|---|
| `admin_audit_logs` | Platform operations | Restricted | Administrative action audit trail. |
| `badges` | Contractor and service catalog | Confidential | Catalog of contractor recognition or verification labels. |
| `blocked_ips` | Identity and access | Restricted | Network address restrictions and block lifecycle. |
| `cache` | Platform operations | Restricted | Framework cache entries; payload may have arbitrary application content. |
| `cache_locks` | Platform operations | Restricted | Framework cache lock ownership and expiration. |
| `calendar_connections` | Scheduling and calendar | Restricted | Per-user calendar-provider OAuth connection and sync lifecycle. |
| `calendar_event_links` | Scheduling and calendar | Restricted | Local appointment-to-remote-event sync linkage. |
| `change_orders` | Property and repair | Confidential | Proposed or approved changes to job scope and price. |
| `contractor_badges` | Contractor and service catalog | Confidential | Badge assignments to contractor profiles. |
| `contractor_documents` | Contractor and service catalog | Confidential | Contractor credential/document file references and verification. |
| `contractor_employees` | Contractor and service catalog | Confidential | Employees and roles associated with contractor accounts. |
| `contractor_invitations` | Identity and access | Restricted | Contractor enrollment invitations, lifecycle and token verification. |
| `contractor_profiles` | Contractor and service catalog | Confidential | Contractor business, credentials, verification and payment onboarding. |
| `disputes` | Property and repair | Confidential | Job disputes and resolution records. |
| `documents` | Contractor and service catalog | Confidential | Legacy contractor document verification inventory. |
| `estimate_pricing_profiles` | Estimating | Confidential | User-specific estimating cost and markup assumptions. |
| `handyman_skills` | Contractor and service catalog | Confidential | Contractor-to-skill associations. |
| `job_activities` | Property and repair | Confidential | Recorded events and activity history for jobs. |
| `job_appointments` | Scheduling and calendar | Restricted | Proposed, confirmed and actual job appointment windows. |
| `job_estimate_revisions` | Estimating | Confidential | Historical snapshots of estimate changes. |
| `job_estimates` | Estimating | Confidential | Versioned repair estimates, review, quote and actual-cost information. |
| `job_images` | Property and repair | Confidential | References to photos supplied for a repair. |
| `job_messages` | Property and repair | Confidential | Job-related communications between authorized participants. |
| `jobs` | Property and repair | Confidential | Repair/service request lifecycle and contractor assignment. |
| `legal_document_reviews` | Privacy and consent | Restricted | Staging-only M5.1 draft document review records; not part of the current main publication release. |
| `login_attempts` | Identity and access | Restricted | Authentication outcomes and associated security context. |
| `material_prices` | Estimating | Confidential | Observed material prices and associated source/location context. |
| `migrations` | Platform operations | Restricted | Framework installation history; automatically managed. |
| `oidc_flow_tokens` | Identity and access | Restricted | Temporary OIDC handoff and flow state. |
| `oidc_identities` | Identity and access | Restricted | External identity provider to internal account linkage. |
| `operation_runs` | Platform operations | Restricted | Operational task execution and artifact references. |
| `partner_api_clients` | Partner integrations | Restricted | Partner API identity, authorized scopes and credentials. |
| `partner_member_accounts` | Partner integrations | Restricted | Partner-controlled member identifiers mapped to internal users. |
| `partner_service_requests` | Partner integrations | Restricted | Partner request identity mapped to a TrustFix job. |
| `partner_v2_operations` | Partner integrations | Restricted | Idempotent partner request operations including appointment intents. |
| `password_reset_tokens` | Identity and access | Restricted | Password recovery requests and token verification state. |
| `payment_agreement_consents` | Payments | Restricted | Actor decisions bound to an agreement digest. |
| `payment_agreements` | Payments | Restricted | Versioned financial and scope agreements between parties. |
| `payment_installments` | Payments | Restricted | Agreement amounts allocated to milestones or payable items. |
| `payment_journal_entries` | Payments | Restricted | Recorded financial events linked to payments; preserve history. |
| `payments` | Payments | Restricted | Payment records, amounts, platform fees and processing lifecycle. |
| `profile_claims` | Contractor and service catalog | Confidential | Claims to manage a contractor profile and supporting evidence. |
| `properties` | Property and repair | Confidential | Properties for which service can be requested. |
| `property_images` | Property and repair | Confidential | References to property photos. |
| `property_users` | Property and repair | Confidential | Association between properties and authorized users. |
| `queue_failed_jobs` | Platform operations | Restricted | Failed background work; payload and exception may contain secrets or PII. |
| `queue_job_batches` | Platform operations | Restricted | Background job batch progress and options. |
| `queue_jobs` | Platform operations | Restricted | Pending background jobs and serialized payloads. |
| `reports` | Property and repair | Confidential | Reports about jobs, accounts or contractor profiles. |
| `reviews` | Contractor and service catalog | Confidential | Customer review, rating and moderation metadata. |
| `sessions` | Identity and access | Restricted | Server-side authenticated session state. |
| `skills` | Contractor and service catalog | Confidential | Catalog of recognized service skills. |
| `stripe_event_processing` | Payments | Restricted | Webhook processing, retry and lease state. |
| `stripe_event_receipts` | Payments | Restricted | Persisted Stripe webhook receipt evidence. |
| `stripe_operation_processing` | Payments | Restricted | Processing results and retry state for outbound operations. |
| `stripe_operation_requests` | Payments | Restricted | Persisted outbound Stripe operations and idempotency evidence. |
| `support_cases` | Platform operations | Restricted | Customer support cases, escalation and resolution workflow. |
| `uptime_checks` | Platform operations | Restricted | Recorded monitoring results and target information. |
| `user_roles` | Identity and access | Restricted | Additive role assignments associated with an account. |
| `users` | Identity and access | Restricted | Account identities, contact information, account lifecycle and legacy role. |
