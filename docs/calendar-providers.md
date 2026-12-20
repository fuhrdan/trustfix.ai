# Calendar provider configuration — staging only
Use separate staging registrations and dedicated sandbox calendars/accounts.
Do not paste credentials into chat, commit them, or put them in frontend PHP,
WordPress, a public webroot, or cron arguments. You need administrative access
to the respective cloud consoles. This package uses existing Laravel HTTP
client infrastructure with fixed provider HTTPS endpoints, S256 PKCE and server
client secrets (no extra packages required); first release uses direct OAuth
protocol/REST integration, not Google's/Microsoft's official SDKs.

## Shared callback URL
Register exactly this HTTPS URL (web application, not SPA/native):
https://app.example.test/calendar_connections.php

Replace the example host with the effective trusted frontend HTTPS origin. It must not be the API host.
The configured callback must equal that trusted origin + path.

## Google Calendar
1. Open https://console.cloud.google.com/ and create/select a dedicated
   TrustFix staging project. Enable Google Calendar API.
2. Configure Google Auth Platform branding, support/developer contact, audience
   and Data Access. For external staging testing, add only test accounts.
   Request openid and https://www.googleapis.com/auth/calendar.events.owned.
   The latter permits managing events on calendars the user owns; this
   connector touches only its marked events in the primary calendar.
3. Create OAuth client ID, type Web application. Add exact authorized redirect
   URI above. Do NOT configure the API host as redirect or use API keys.
4. Save client ID and client secret value privately. Staging testing grants may
   expire after seven days for non-basic scopes; reconnect when necessary.
   A public launch may require Google's OAuth verification, appropriate privacy
   disclosures and verified domains; review Google requirements before production.

## Microsoft Outlook / Microsoft 365
1. Open https://entra.microsoft.com/ > App registrations > New registration.
   Select accounts in any organizational directory and personal Microsoft
   accounts for the implemented common authority. Use a separate staging app.
   Register platform Web with exact callback above, not SPA.
2. API permissions > Microsoft Graph > Delegated permissions:
   Calendars.ReadWrite and User.Read. Request offline_access for refresh.
   Do not choose Application permissions or mailbox-wide app-only access.
   User.Read supplies a stable mailbox/account identity; the integration
   does not store profile content. Calendars.ReadWrite is broader than the
   operations this connector actually performs. Organization consent policies
   or lack of an Exchange Online mailbox may prevent linking.
3. Certificates & secrets > New client secret. Copy the secret VALUE, not ID,
   into the private backend environment. Track expiry and rotate before expiry.
   The Application (client) ID is also needed. No tenant secret or Graph admin
   credentials in the frontend. Common authority covers personal and work
   accounts that are allowed access by their tenant.

## Stage configuration
Back up the private shared .env, then use your host's secure configuration editor (not secrets in command history). Add/update the following names, one of each.
Empty values are placeholders, NOT actual secrets. Start with one provider.

    CALENDAR_SYNC_ENABLED=true
    CALENDAR_OAUTH_REDIRECT_URI=https://app.example.test/calendar_connections.php

    CALENDAR_GOOGLE_ENABLED=false
    CALENDAR_GOOGLE_CLIENT_ID=
    CALENDAR_GOOGLE_CLIENT_SECRET=

    CALENDAR_MICROSOFT_ENABLED=false
    CALENDAR_MICROSOFT_CLIENT_ID=
    CALENDAR_MICROSOFT_CLIENT_SECRET=

Set the chosen provider's ID/secret and switch to true. Quote values if needed
for .env syntax. Never modify existing app key, database, Stripe, Crane, or
PARTNER_API flags. Ensure APP_DEBUG=false and frontend API TLS verification is
enabled. Protect access/error logs; the callback receives a short-lived code and
state in its query and immediately redirects to a clean URL, no OAuth inputs go
to the admin audit logger. Avoid third-party analytics or request-body logging on
OAuth endpoints. No shared caching of connected-account pages or REST responses.
Clear config cache and check readiness without printing credentials:

    (cd backend && php artisan config:clear && php artisan tinker --execute='echo json_encode(["google"=>\App\Services\CalendarProvider::ready("google"),"microsoft"=>\App\Services\CalendarProvider::ready("microsoft")]).PHP_EOL;')

Login as a synthetic customer or assigned contractor. Dashboard menu >
Calendar > Calendar connections > Connect. Complete provider consent. If an
administrator only has admin role, use a test participant account instead.
A connected status means consent worked, not that the worker has completed.
Reconnect must select the same external account; disconnect clears local
credentials but does not delete past exported events or revoke the provider grant.
Remove the consent separately in the provider's account/security settings.

## Official references
- https://developers.google.com/identity/protocols/oauth2/web-server
- https://developers.google.com/identity/protocols/oauth2
- https://developers.google.com/workspace/calendar/api/v3/reference/events
- https://learn.microsoft.com/en-us/entra/identity-platform/v2-oauth2-auth-code-flow
- https://learn.microsoft.com/en-us/entra/identity-platform/scopes-oidc
- https://learn.microsoft.com/en-us/graph/permissions-reference
- https://learn.microsoft.com/en-us/graph/api/user-post-events
- https://learn.microsoft.com/en-us/graph/api/singlevaluelegacyextendedproperty-get
