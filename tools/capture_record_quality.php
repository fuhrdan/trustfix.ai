<?php
declare(strict_types=1);

// CLI-only, staging-only. Never install in a web root or schedule automatically.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
ini_set('display_errors', '0');
ini_set('log_errors', '0');
const PLAN_SHA256 = 'c3581aed965755790e8e38bedb4ce50f6bed049d2600dfdc04548004a2e12945';
const STAGING_DB = 'lakehous_trustfix_stage';
const MAX_ROWS = 1000000000000;

function requireAudit(bool $ok, string $phase): void
{
    if (!$ok) {
        throw new RuntimeException($phase);
    }
}

function countValue($v): int
{
    requireAudit(is_int($v) || (is_string($v) && preg_match('/^(0|[1-9][0-9]{0,12})$/D', $v) === 1), 'aggregate');
    $n = (int) $v;
    requireAudit($n >= 0 && $n <= MAX_ROWS, 'aggregate');
    return $n;
}

function verifyRuleSchema(array $snapshot, array $plan): void
{
    $tables = array_column($snapshot['tables'], null, 'name');
    foreach ($plan['rules'] as $rule) {
        $table = $tables[$rule['table']] ?? [];
        requireAudit(($table['kind'] ?? '') === 'BASE TABLE' &&
            strtolower((string) ($table['engine'] ?? '')) === 'innodb', 'table shape');
        $columns = array_column($table['columns'], null, 'name');
        foreach ($rule['columns'] as $name) {
            $column = $columns[$name] ?? [];
            requireAudit(isset($column['type']) && $column['generated'] === false, 'column shape');
            if ($rule['kind'] === 'allowed_values') {
                requireAudit(preg_match('/^(?:(?:var)?char\([0-9]+\)|enum\(values redacted\))$/D', $column['type']) === 1 &&
                    in_array($column['character_set'], ['utf8mb4', 'utf8mb3', 'utf8', 'ascii', 'latin1'], true), 'text type');
            } else {
                requireAudit(preg_match('/^(?:tinyint|smallint|mediumint|int|bigint)(?: unsigned)?(?: zerofill)?$/D', $column['type']) === 1, 'integer type');
            }
        }
    }
}

function checkConnection($db, PDO $pdo): void
{
    requireAudit($db->getPdo() === $pdo && $pdo->inTransaction(), 'transaction lost');
    requireAudit($pdo->query('SELECT DATABASE()')->fetchColumn() === STAGING_DB, 'database changed');
}

$phase = 'arguments';
$pdo = null;
$transaction = false;
$buffer = ob_get_level();
ob_start();
try {
    // Explicit consent to the one known staging database; no flags for production or other databases.
    $options = getopt('', ['backend:', 'expect-database:', 'acknowledge-staging-read-only'], $rest);
    requireAudit($rest === $argc && isset($options['acknowledge-staging-read-only']) &&
        ($options['expect-database'] ?? '') === STAGING_DB &&
        is_string($options['backend'] ?? null), 'arguments');
    $home = realpath((string) getenv('HOME'));
    requireAudit($home !== false, 'home');
    $stage = $home.'/trustfix-staging';
    $backend = realpath($options['backend']);
    requireAudit($backend !== false && $backend === realpath($stage.'/current/backend') &&
        str_starts_with($backend, $stage.'/releases/') && is_file($backend.'/artisan') &&
        is_file($backend.'/vendor/autoload.php') && is_file($backend.'/bootstrap/app.php'), 'backend path');

    $phase = 'pinned plan and source evidence';
    $root = dirname(__DIR__);
    requireAudit(str_starts_with($root, $stage.'/admin/'), 'private worktree path');
    $planPath = $root.'/docs/data-governance/quality/record_query_plan.json';
    $planBytes = file_get_contents($planPath);
    requireAudit(is_string($planBytes) && hash_equals(PLAN_SHA256, hash('sha256', $planBytes)), 'plan hash');
    $plan = json_decode($planBytes, true, 512, JSON_THROW_ON_ERROR);
    $catalogPath = $root.'/docs/data-governance/quality/rule_catalog.json';
    $catalogBytes = file_get_contents($catalogPath);
    requireAudit(is_string($catalogBytes) && hash_equals($plan['catalog_sha256'], hash('sha256', $catalogBytes)), 'catalog hash');
    $catalog = json_decode($catalogBytes, true, 512, JSON_THROW_ON_ERROR);
    foreach ($catalog['evidence'] as $relative => $hash) {
        $file = $root.'/'.$relative;
        requireAudit(realpath($file) === $file && is_file($file) &&
            hash_equals($hash, hash_file('sha256', $file)), 'source evidence');
    }

    $phase = 'staging configuration';
    chdir($backend);
    require $backend.'/vendor/autoload.php';
    require_once $root.'/backend/app/Services/TrustFixSchemaSnapshot.php';
    $app = require $backend.'/bootstrap/app.php';
    // Load only environment/configuration; do not boot the application kernel, app providers,
    // HTTP routes, jobs, observers, or scheduled tasks.
    (new \Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables())->bootstrap($app);
    (new \Illuminate\Foundation\Bootstrap\LoadConfiguration())->bootstrap($app);
    $manager = new \Illuminate\Database\DatabaseManager($app, new \Illuminate\Database\Connectors\ConnectionFactory($app));
    $db = $manager->connection();
    requireAudit(in_array($db->getDriverName(), ['mysql', 'mariadb'], true) &&
        $db->getDatabaseName() === STAGING_DB && $db->getTablePrefix() === '', 'database configuration');
    $pdo = $db->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
    requireAudit(!$pdo->inTransaction() && $pdo->query('SELECT DATABASE()')->fetchColumn() === STAGING_DB, 'connected database');

    $phase = 'read-only transaction and timeouts';
    // Session settings only; do not change global server configuration.
    // If the server cannot set limits or a read-only transaction, abort, never retry without them.
    $version = (string) $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
    $pdo->exec('SET SESSION lock_wait_timeout = 5');
    if (stripos($version, 'mariadb') !== false) {
        $pdo->exec('SET SESSION max_statement_time = 5');
    } else {
        $pdo->exec('SET SESSION max_execution_time = 5000');
    }
    $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $pdo->exec('SET SESSION TRANSACTION READ ONLY');
    $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
    $transaction = true;
    checkConnection($db, $pdo);

    $phase = 'structural preflight';
    $captured = gmdate('Y-m-d\TH:i:s\Z');
    $service = new \App\Services\TrustFixSchemaSnapshot();
    $snapshot = $service->capture($db, STAGING_DB);
    checkConnection($db, $pdo);
    verifyRuleSchema($snapshot, $plan);
    $results = [];
    $totals = [];
    foreach ($plan['rules'] as $rule) {
        $phase = 'aggregate rule '.$rule['id'];
        checkConnection($db, $pdo);
        // Exactly the reviewed immutable SELECT, bound scalar parameters, no keys or row values exported.
        $statement = $pdo->prepare($rule['sql']);
        foreach ($rule['params'] as $i => $parameter) {
            $statement->bindValue($i + 1, $parameter, is_int($parameter) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $statement->execute();
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        requireAudit(is_array($row) && array_keys($row) === ['total', 'applicable', 'violations'] &&
            $statement->fetch(PDO::FETCH_ASSOC) === false, 'aggregate shape');
        $statement->closeCursor();
        $n = countValue($row['total']);
        $a = countValue($row['applicable']);
        $v = countValue($row['violations']);
        requireAudit($v <= $a && $a <= $n && ($rule['nullable'] || $a === $n), 'aggregate counts');
        requireAudit(!isset($totals[$rule['table']]) || $totals[$rule['table']] === $n, 'table total changed');
        $totals[$rule['table']] = $n;
        $results[] = ['id' => $rule['id'], 'total' => $n, 'applicable' => $a, 'violations' => $v];
    }

    $phase = 'schema consistency and rollback';
    checkConnection($db, $pdo);
    $after = $service->capture($db, STAGING_DB);
    checkConnection($db, $pdo);
    requireAudit($after === $snapshot, 'metadata changed');
    $pdo->exec('ROLLBACK');
    $transaction = false;
    // Only emit a complete capture after rollback. All errors and partial scans fail closed.
    $phase = 'serialize';
    $json = json_encode([
        'format' => 'trustfix-record-capture-v1', 'environment' => 'LAKEHOUSE_STAGING',
        'captured_at' => $captured, 'catalog_sha256' => $plan['catalog_sha256'],
        'plan_sha256' => PLAN_SHA256, 'schema' => $snapshot, 'results' => $results,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    while (ob_get_level() > $buffer) {
        ob_end_clean();
    }
    fwrite(STDOUT, $json);
} catch (Throwable $e) {
    if ($transaction && $pdo instanceof PDO) {
        try {
            $pdo->exec('ROLLBACK');
        } catch (Throwable $ignored) {
            // CLI process exits and closes its connection. Never commit.
        }
    }
    while (ob_get_level() > $buffer) {
        ob_end_clean();
    }
    fwrite(STDERR, 'STOP: Record quality capture failed at '.$phase.". No completed capture; inspect staging privately.\n");
    exit(1);
}
