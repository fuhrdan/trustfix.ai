<?php
// Operator CLI: use an already installed backend without installing new code there.
// Never run this from a web server or copy this script into a document root.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
$options = getopt('', ['backend:', 'expect-database:']);
$backend = realpath((string) ($options['backend'] ?? ''));
$expected = (string) ($options['expect-database'] ?? '');
if (!$backend || $expected === '' || !is_file($backend.'/artisan') ||
    !is_file($backend.'/vendor/autoload.php') || !is_file($backend.'/bootstrap/app.php')) {
    fwrite(STDERR, "Usage: php tools/capture_schema.php --backend=/absolute/backend --expect-database=NAME\n");
    exit(1);
}
try {
    chdir($backend);
    require $backend.'/vendor/autoload.php';
    require_once __DIR__.'/../backend/app/Services/TrustFixSchemaSnapshot.php';
    $app = require $backend.'/bootstrap/app.php';
    $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $snapshot = (new \App\Services\TrustFixSchemaSnapshot())->capture($app->make('db')->connection(), $expected);
    fwrite(STDOUT, json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
} catch (\Throwable $e) {
    fwrite(STDERR, "STOP: Metadata capture failed (".get_class($e)."). Inspect configuration privately; no exception details printed.\n");
    exit(1);
}
