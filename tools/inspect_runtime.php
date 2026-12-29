<?php
// CLI-only, private deployment diagnostic; no DB query, HTTP request, migration or config write.
// Reports only allowlisted statuses, never raw environment values.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
ini_set('display_errors', '0');

$options = getopt('', ['root:', 'profile:']);
$profile = $options['profile'] ?? '';
$root = realpath($options['root'] ?? '');
if (!in_array($profile, ['staging', 'production'], true)
    || !$root || !is_file($root.'/backend/artisan') || !is_file($root.'/frontend/config.php')) {
    fwrite(STDERR, "Usage: php tools/inspect_runtime.php --root /path/to/current --profile staging|production\n");
    exit(2);
}
$backend = $root.'/backend';
$frontend = $root.'/frontend';
$stage = $profile === 'staging';
$frontendExpected = $stage ? 'https://trustfix.lakehousesoftware.com' : 'https://trustfixhome.com';
$apiExpected = $stage ? 'https://trustfix-stage-api.lakehousesoftware.com' : 'https://api.trustfixhome.com';
$dbExpected = $stage ? 'lakehous_trustfix_stage' : 'trustfix_production';
$failures = 0;
$warnings = 0;

function finding(string $status, string $message): void
{
    global $failures, $warnings;
    if ($status === 'FAIL') ++$failures;
    if ($status === 'WARN') ++$warnings;
    echo $status.': '.$message.PHP_EOL;
}
function checked(bool $ok, string $name): void
{
    finding($ok ? 'PASS' : 'FAIL', $name.($ok ? ' matches expectation' : ' needs investigation'));
}
function present($value): bool
{
    return is_string($value) && trim($value) !== '';
}
function endpoint($value, string $expected, string $name, bool $legacyAllowed = false): void
{
    $normalized = is_string($value) ? rtrim($value, '/') : '';
    if ($normalized === $expected) {
        finding('PASS', $name.' matches target');
    } elseif ($legacyAllowed && in_array($normalized, [
        'https://api.lakehousesoftware.com', 'https://api.lakehousesoftware.com/api',
        'https://api.lakehousesoftware.com/up'
    ], true)) {
        finding('WARN', $name.' still uses the legacy API hostname; ownership/cutover must be verified');
    } else {
        finding('FAIL', $name.' does not match the expected deployment');
    }
}

echo "TrustFix CLI configuration diagnostic ($profile). No configuration values or secrets printed.\n";
try {
    // Load only the environment and configuration; do not boot providers,
    // run application commands or query the database.
    require $backend.'/vendor/autoload.php';
    $app = require $backend.'/bootstrap/app.php';
    $app->bootstrapWith([
        \Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables::class,
        \Illuminate\Foundation\Bootstrap\LoadConfiguration::class,
    ]);
    checked(config('app.debug') === false, 'Backend debug disabled');
    checked(present(config('app.key')), 'Application key configured');
    $algo = config('jwt.algo');
    $jwtReady = is_string($algo) && str_starts_with($algo, 'HS')
        ? present(config('jwt.secret')) : present(config('jwt.keys.private')) && present(config('jwt.keys.public'));
    checked($jwtReady, 'JWT signing configuration');
    checked(in_array(config('database.default'), ['mysql','mariadb'], true), 'Database driver');
    $connection = config('database.connections.'.config('database.default'));
    checked(($connection['database'] ?? null) === $dbExpected, 'Configured database name');
    if (present($connection['url'] ?? null)) {
        finding('WARN', 'Database URL override is present; confirm the actual connected database separately');
    }
    endpoint(config('app.url'), $apiExpected, 'Backend APP_URL', !$stage);
    endpoint(config('trustfix.frontend_url'), $frontendExpected, 'Frontend URL in backend');
    endpoint(config('services.stripe.frontend_url'), $frontendExpected, 'Stripe return frontend URL');
    endpoint(config('operations.monitoring.targets.frontend.url'), $frontendExpected.'/login.php', 'Frontend monitoring URL');
    endpoint(config('operations.monitoring.targets.api.url'), $apiExpected.'/up', 'API monitoring URL', !$stage);
    $mail = config('mail.from.address');
    checked(is_string($mail) && filter_var($mail, FILTER_VALIDATE_EMAIL) !== false
        && !str_ends_with($mail,'@example.com') && !str_ends_with($mail,'@example.invalid'), 'Non-placeholder mail sender');
    $storage = realpath($backend.'/storage/app/private');
    checked($storage !== false && $storage === realpath((string)config('filesystems.disks.private.root')), 'Private storage path');
    finding('INFO', 'Backend configuration cache '.($app->configurationIsCached() ? 'present' : 'not present'));
    foreach ([
        'payments.enabled'=>'Payments',
        'payments.test_mode_only'=>'Stripe test-mode guard',
        'payments.releases_enabled'=>'Manual payout release',
        'payments.refunds_enabled'=>'Refunds',
        'payments.auto_release_enabled'=>'Automatic release',
        'partner_api.enabled'=>'Partner API',
        'partner_api.v2_enabled'=>'Partner V2',
        'partner_api.webhooks_enabled'=>'Partner webhooks',
        'identity.oidc.enabled'=>'OIDC',
        'calendar_sync.enabled'=>'Calendar sync',
        'operations.backups.enabled'=>'Database backups',
        'operations.monitoring.enabled'=>'Uptime monitoring',
    ] as $key => $label) {
        finding('INFO', $label.' '.(config($key) === true ? 'ON' : 'OFF'));
    }
    if ($stage && config('payments.enabled') === true) {
        checked(config('payments.test_mode_only') === true, 'Staging Stripe test-mode guard');
        checked(str_starts_with((string)config('services.stripe.key'), 'pk_test_')
            && str_starts_with((string)config('services.stripe.secret'), 'sk_test_'), 'Staging Stripe test keys');
    }
    if (config('payments.enabled') === true) {
        checked(present(config('services.stripe.key')) && present(config('services.stripe.secret'))
            && present(config('services.stripe.webhook_secret')), 'Enabled Stripe credential presence');
    }
    if (config('calendar_sync.enabled') === true) {
        endpoint(config('calendar_sync.redirect_uri'), $frontendExpected.'/calendar_connections.php', 'Calendar callback');
        foreach (['google','microsoft'] as $provider) {
            if (config("calendar_sync.providers.$provider.enabled") === true) {
                checked(present(config("calendar_sync.providers.$provider.client_id"))
                    && present(config("calendar_sync.providers.$provider.client_secret")), ucfirst($provider).' calendar credential presence');
            }
        }
    }
    if (config('identity.oidc.enabled') === true && config('identity.oidc.providers.crane.enabled') === true) {
        checked(present(config('identity.oidc.providers.crane.client_id'))
            && present(config('identity.oidc.providers.crane.client_secret')), 'Crane OIDC credential presence');
        endpoint(config('identity.oidc.providers.crane.redirect_uri'), $apiExpected.'/auth/oidc/crane/callback', 'Crane OIDC callback');
    }

    // Mirror only the existing frontend config resolution; do not include
    // config.php (starts a session). A local config is trusted operator PHP.
    // CLI environment is not necessarily the Nginx/PHP-FPM web environment.
    $readFrontend = static function (string $frontend): array {
        $configured = getenv('TRUSTFIX_API_BASE');
        $apiBase = $configured ?: 'https://api.lakehousesoftware.com/api';
        $apiTimeout = (int)(getenv('TRUSTFIX_API_TIMEOUT') ?: 75);
        $verifyApiSsl = getenv('TRUSTFIX_VERIFY_API_SSL') !== 'false';
        $oidcBackendBase = getenv('TRUSTFIX_OIDC_BACKEND_BASE') ?: null;
        $craneOidcEnabled = filter_var(getenv('TRUSTFIX_OIDC_CRANE_ENABLED') ?: false, FILTER_VALIDATE_BOOLEAN);
        $localConfig = $frontend.'/config.local.php';
        if (is_file($localConfig)) {
            ob_start();
            try {
                require $localConfig;
            } finally {
                ob_end_clean();
            }
        }
        return [$apiBase, $verifyApiSsl, $configured !== false || is_file($localConfig)];
    };
    [$base, $ssl, $explicit] = $readFrontend($frontend);
    endpoint($base, $apiExpected.'/api', 'Frontend API base (CLI)', !$stage);
    checked($ssl === true, 'Frontend TLS verification (CLI)');
    if (!$explicit) finding('WARN','No frontend API override visible to CLI; web SAPI may differ');
    finding('INFO','CLI checks do not prove the actual database connection, PHP-FPM configuration or HTTP routing');
} catch (Throwable $e) {
    finding('FAIL','Could not inspect configuration; investigate locally without printing secrets');
}
echo "Result: $failures failures, $warnings warnings. No deployment actions performed.\n";
exit($failures ? 1 : 0);
