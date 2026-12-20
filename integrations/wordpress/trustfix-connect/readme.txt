=== TrustFix Connect ===
Contributors: trustfix
Requires at least: 6.4
Requires PHP: 8.0
Stable tag: 0.3.0
License: GPL-2.0-or-later

Sandbox reference connector for TrustFix partner API v2.
Install the separate trustfix-connect.zip on a test WordPress installation.
Configure API base, hosted TrustFix origin and dedicated token in wp-config.php
(server only). Use [trustfix_connect] on a published page. Exclude the page
from full-page and CDN caching. See bundled M3 WORDPRESS.md for onboarding.
Users must be logged into WordPress and mapped to existing TrustFix users;
guests use hosted TrustFix. New requests and preferred appointment windows
are submitted to TrustFix. Actual reservations, confirmations, billing and
accounts stay on TrustFix. No automated WordPress account provisioning, OIDC,
remote webhooks or payment handling is included.
