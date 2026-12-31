# Data classification and handling (proposed)

| Class | Criteria | Default handling |
|---|---|---|
| Public | Explicitly approved for unrestricted publication | Publish only approved fields; no automatic public designation |
| Internal | Technical/operational metadata with limited sensitivity | Authorized staff; review before publishing |
| Confidential | Non-public business or identifiable customer/contractor information | Role and purpose restrictions; avoid raw exports |
| Restricted | Credentials, private messages/photos, identity documents, security logs, payment records, sensitive payloads | Least privilege, encryption where appropriate, no raw exports; audit access |
| Unclassified | Business meaning or sensitivity not yet reviewed | Treat as Restricted until approved |

Metadata may reveal internal architecture. A classification on a field does not grant access to records or authorize export. Table annotations are contextual; explicit field classification is a separate review. Public contractor information must be deliberately approved; do not infer that all contractor records are public.

- No account records, names, phone numbers, addresses, IP addresses, job photos, credentials, Stripe payloads, OAuth tokens or actual values are extracted by these tools.
- Password hashes, signing/refresh tokens, PKCE verifiers, API credentials and session payloads are not suitable for analytics or test datasets.
- Hashes and external identifiers can still permit linkability; classify conservatively.
- Business owners should approve purpose, access roles, retention, disposal, export and incident response for each domain. Retention values are not invented in this release.
- Keep operational schema snapshots in private directories. Public GitHub receives only reviewed static annotations/source hashes and synthetic test data.

## M6.3.4 handling review

The stewardship registry applies the more restrictive of table and field classifications for proposed handling and records explicit high-risk field overrides. See [governance register](stewardship/README.md). No role-to-data route grants actual permissions, no personal data sale or advertising sharing or customer job information/photo AI training is authorized, and retention approval remains pending.
