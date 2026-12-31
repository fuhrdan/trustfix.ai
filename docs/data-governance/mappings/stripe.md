# Stripe — source-to-target mapping

Design scope: payment agreements, checkout, Stripe operation requests, event inbox and journal. Exact lifecycle transitions are in the owning application services; not all event types create a journal item.

| Source | Transformation / control | Target |
|---|---|---|
| Approved scope and agreed price | Version agreement, calculate integer minor units, bind canonical content digest | payment_agreements, payment_installments |
| Actor consent | Record actor, decision and agreement digest | payment_agreement_consents |
| Outbound payment operation | Stable idempotency key, encrypted request payload, persist processing state | stripe_operation_requests, stripe_operation_processing |
| Stripe PaymentIntent ID | Link processor identifier with internal payment | payments.stripe_payment_intent_id |
| Authenticated Stripe event | Verify signature and applicable mode; deduplicate event and protect payload | stripe_event_receipts.stripe_event_id, livemode, payload_encrypted, payload_sha256 |
| Processing worker | Claim/retry with processing state and lease; reconcile supported events | stripe_event_processing |
| Supported financial event | Apply authoritative payment transition / record journal entry when applicable | payments, payment_journal_entries |
| Processor/account identifier | Associate provider account to contractor profile | contractor_profiles.stripe_account_id |

Always retain currency with amounts; amounts are integers in minor units. Reconciliation is not equivalent to payout execution. Never publish raw webhooks, credentials, financial records or payment details. Activation of live payments, automated payouts, refunds or changes to manual-release gates is outside M6.3. Validate with test-mode fixtures and an independently approved live-mode acceptance plan.
