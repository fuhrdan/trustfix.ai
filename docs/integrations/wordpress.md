# Install TrustFix Connect on a WordPress TEST site

After TrustFix's M3 staging API is installed and independently enabled:
1. Log into the TrustFix staging admin. Open admin_partner_integrations.php.
   Create a new client e.g. WordPress Sandbox, slug wordpress-sandbox.
   Select the four M3 v2 scopes (read, write, appointment read, appointment
   request). Do not select legacy v1 scopes. Leave webhook URL empty.
   Copy the one-time API token privately. Do not send it in chat or email.
2. Go to WordPress Admin → Plugins → Add New Plugin → Upload Plugin.
   Build a ZIP with the trustfix-connect/ directory from integrations/wordpress/, then upload and activate. This is a separate
   WordPress plugin, not a file for the TrustFix PHP frontend.
3. In the TEST WordPress site's private wp-config.php, before the stop-editing
   line, set constants (replace only the placeholder privately):

       define('TRUSTFIX_API_BASE', 'https://api.example.test/api/partner/v2');
       define('TRUSTFIX_HOSTED_URL', 'https://app.example.test');
       define('TRUSTFIX_API_TOKEN', 'REPLACE_WITH_THE_ONE_TIME_STAGING_PARTNER_TOKEN');

   The token never enters a shortcode, URL, HTML, JS or WordPress options.
   A host-provided secret injection mechanism is also fine. Keep wp-config
   and backups private and don't commit a token into Git.
4. Open Settings → TrustFix Connect → Test connection. It should show API
   version 2 and granted scopes, no secret.
5. Create a published WordPress page named Request a Repair and place one
   Shortcode block: [trustfix_connect]. Exclude that exact page from WordPress
   page-cache plugins, reverse proxy and CDN caching for ALL visitors (plugin
   sets no-store for normal dynamic render; early full-page cache can bypass PHP).
   Do not use this shortcode in third-party page builders that bypass the
   normal post content/page recognizer until cache behavior is verified.
6. Create a synthetic WordPress subscriber; find their numeric WP user ID,
   e.g. 25. Separately create and verify an eligible synthetic TrustFix customer.
   In TrustFix staging admin partner integrations, map external member ID
   wp:25 to the actual TrustFix user ID for this same test person. Mapping
   is a deliberate authorization decision, not an automatic email match.
   Use a separate client per WordPress site; WP IDs are unique only per site.
7. Sign in as that WP test user. Submit synthetic repair request, confirm it
   appears in My TrustFix requests and in the mapped account's TrustFix jobs.
   Test a preferred visit window. The intent is received, not booked. Confirm
   the workspace shows system note, and use TrustFix to propose/confirm actual
   appointment once assigned. Back on WordPress, refresh the detail view
   to read recorded visit times (UTC). For time change/cancel use hosted link.
8. Sign out or sign in as a different/unmapped user. The first user's request
   must not be visible even if its tf_request URL is copied. Guests only see
   hosted link. Disable the partner client in TrustFix and confirm no traffic
   succeeds until deliberately re-enabled.

Limitations: The plugin displays the 20 most recent requests for the logged-in
member and 10 most recent visits on a selected request; older history is in
TrustFix My Jobs. No WordPress admin 'act as member', guest intake, OIDC,
appointment confirmation, webhook receiver or auto-provisioning. The UI uses
static codes matching the v2 catalog. A failed submission retains an external
reference in the redirect; retry using identical details, or review requests
before opening a new form. The plugin does not store a second job database.
Production rollout requires real WP runtime test, cache/role/privacy validation,
a dedicated production client and explicit approval. No live credentials yet.
