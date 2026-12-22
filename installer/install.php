<?php
/**
 * Aazovo HRMS - Client Environment & Database Preflight Validator
 *
 * Supports CLI (`php installer/install.php --preflight` / `--check-db`)
 * and optional web preflight status check without exposing credentials.
 */

$appDir = realpath(__DIR__ . '/..');
if ($appDir === false) {
    fwrite(STDERR, "Unable to locate application root.\n");
    exit(1);
}

$requiredPhp = '8.3.0';
$requiredExtensions = [
    'ctype',
    'curl',
    'dom',
    'fileinfo',
    'filter',
    'hash',
    'iconv',
    'json',
    'libxml',
    'mbstring',
    'openssl',
    'pcre',
    'pdo',
    'session',
    'tokenizer',
    'xml',
];
$recommendedExtensions = ['pdo_mysql', 'bcmath', 'gd', 'intl', 'zip'];

$isCli = (PHP_SAPI === 'cli');
$args = $isCli ? ($argv ?? []) : [];
$mode = 'preflight';
if (in_array('--check-db', $args, true)) {
    $mode = 'check-db';
}

function parseEnvFileSafe(string $path): array
{
    $vars = [];
    if (!is_file($path) || !is_readable($path)) {
        return $vars;
    }
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#') || !str_contains($trimmed, '=')) {
            continue;
        }
        [$k, $v] = explode('=', $trimmed, 2);
        $k = trim($k);
        $v = trim($v);
        if (
            (str_starts_with($v, '"') && str_ends_with($v, '"'))
            || (str_starts_with($v, "'") && str_ends_with($v, "'"))
        ) {
            $v = substr($v, 1, -1);
        }
        $vars[$k] = $v;
    }
    return $vars;
}

function checkPreflight(string $appDir, string $requiredPhp, array $requiredExtensions, array $recommendedExtensions): array
{
    $errors = [];
    $warnings = [];

    if (version_compare(PHP_VERSION, $requiredPhp, '<')) {
        $errors[] = "PHP >= {$requiredPhp} is required. Detected: " . PHP_VERSION;
    }

    foreach ($requiredExtensions as $ext) {
        if (!extension_loaded($ext)) {
            $errors[] = "Missing required PHP extension: {$ext}";
        }
    }

    foreach ($recommendedExtensions as $ext) {
        if (!extension_loaded($ext)) {
            $warnings[] = "Recommended PHP extension not loaded: {$ext}";
        }
    }

    if (!extension_loaded('pdo_mysql') && !extension_loaded('pdo_sqlite')) {
        $errors[] = 'At least one PDO database driver (pdo_mysql or pdo_sqlite) must be enabled.';
    }

    foreach (['storage', 'bootstrap/cache'] as $relDir) {
        $full = $appDir . '/' . $relDir;
        if (!is_dir($full) || !is_writable($full)) {
            $errors[] = "Directory must exist and be writable: {$relDir}";
        }
    }

    if (!is_file($appDir . '/public/index.php') || !is_file($appDir . '/public/index.html')) {
        $errors[] = 'Missing required web entry files in public/ (index.php / index.html).';
    }

    return [
        'ok' => empty($errors),
        'php_version' => PHP_VERSION,
        'ioncube_loader' => extension_loaded('ionCube Loader'),
        'sourceguardian_loader' => extension_loaded('SourceGuardian'),
        'errors' => $errors,
        'warnings' => $warnings,
    ];
}

function checkDatabaseConnection(string $appDir): array
{
    $env = parseEnvFileSafe($appDir . '/.env');
    $driver = $env['DB_CONNECTION'] ?? 'mysql';

    try {
        if ($driver === 'sqlite') {
            $dbPath = $env['DB_DATABASE'] ?? ($appDir . '/database/database.sqlite');
            if ($dbPath !== ':memory:' && !str_starts_with($dbPath, '/')) {
                $dbPath = $appDir . '/' . $dbPath;
            }
            new PDO('sqlite:' . $dbPath);
            return ['ok' => true, 'driver' => 'sqlite', 'message' => 'SQLite database connection succeeded.'];
        }

        $host = $env['DB_HOST'] ?? '127.0.0.1';
        $port = $env['DB_PORT'] ?? '3306';
        $dbName = $env['DB_DATABASE'] ?? '';
        $username = $env['DB_USERNAME'] ?? '';
        $password = $env['DB_PASSWORD'] ?? '';

        if ($dbName === '' || $username === '') {
            return ['ok' => false, 'driver' => $driver, 'message' => 'DB_DATABASE or DB_USERNAME is not configured in .env.'];
        }

        $dsn = "{$driver}:host={$host};port={$port};dbname={$dbName};charset=utf8mb4";
        new PDO($dsn, $username, $password, [
            PDO::ATTR_TIMEOUT => 5,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        return ['ok' => true, 'driver' => $driver, 'message' => "Database connection succeeded ({$driver} @ {$host}:{$port})."];
    } catch (Throwable $e) {
        // Deliberately do not log or print DSN credentials/password.
        return ['ok' => false, 'driver' => $driver, 'message' => 'Database connection failed: ' . $e->getMessage()];
    }
}

$preflight = checkPreflight($appDir, $requiredPhp, $requiredExtensions, $recommendedExtensions);

if ($isCli) {
    if ($mode === 'check-db') {
        $db = checkDatabaseConnection($appDir);
        echo ($db['ok'] ? 'OK: ' : 'ERROR: ') . $db['message'] . "\n";
        exit($db['ok'] ? 0 : 1);
    }

    echo 'PHP Version       : ' . $preflight['php_version'] . "\n";
    echo 'ionCube Loader    : ' . ($preflight['ioncube_loader'] ? 'loaded' : 'not loaded') . "\n";
    echo 'SourceGuardian    : ' . ($preflight['sourceguardian_loader'] ? 'loaded' : 'not loaded') . "\n";
    foreach ($preflight['warnings'] as $w) {
        echo "WARNING: {$w}\n";
    }
    foreach ($preflight['errors'] as $err) {
        fwrite(STDERR, "ERROR: {$err}\n");
    }
    exit($preflight['ok'] ? 0 : 1);
}

header('Content-Type: application/json');
http_response_code($preflight['ok'] ? 200 : 500);
echo json_encode([
    'status' => $preflight['ok'] ? 'ok' : 'error',
    'preflight' => $preflight,
], JSON_PRETTY_PRINT);
