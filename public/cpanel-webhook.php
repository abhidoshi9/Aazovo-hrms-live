<?php
/**
 * Aazovo HRMS - cPanel / GitHub Webhook Deployer (Client Package)
 *
 * Configure DEPLOY_SECRET in your web server environment or PHP-FPM pool
 * before enabling webhook requests.
 */

$deploySecret = getenv('DEPLOY_SECRET') ?: ($_SERVER['DEPLOY_SECRET'] ?? '');

if ($deploySecret === '') {
    http_response_code(503);
    header('Content-Type: application/json');
    echo json_encode([
        'status' => 'error',
        'message' => 'Webhook secret is not configured in server environment (DEPLOY_SECRET).',
    ]);
    exit;
}

$providedSecret = $_GET['secret'] ?? $_SERVER['HTTP_X_DEPLOY_SECRET'] ?? '';
$githubSignature = $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '';
$authorized = false;

if ($providedSecret !== '' && hash_equals($deploySecret, $providedSecret)) {
    $authorized = true;
}

if (!$authorized && $githubSignature !== '') {
    $payload = (string) file_get_contents('php://input');
    $calculated = 'sha256=' . hash_hmac('sha256', $payload, $deploySecret);
    if (hash_equals($calculated, $githubSignature)) {
        $authorized = true;
    }
}

if (!$authorized) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode([
        'status' => 'error',
        'message' => 'Unauthorized deployment webhook request.',
    ]);
    exit;
}

@set_time_limit(300);
header('Content-Type: application/json');

$appRoot = realpath(__DIR__ . '/..');
if ($appRoot === false || !is_file($appRoot . '/artisan')) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Laravel root not found.']);
    exit;
}

$commands = [
    'git' => sprintf('cd %s && git pull --ff-only 2>&1', escapeshellarg($appRoot)),
    'composer' => sprintf('cd %s && composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction 2>&1', escapeshellarg($appRoot)),
    'migrate' => sprintf('cd %s && php artisan migrate --force 2>&1', escapeshellarg($appRoot)),
    'optimize' => sprintf('cd %s && php artisan optimize:clear && php artisan config:cache && php artisan route:cache && php artisan view:cache 2>&1', escapeshellarg($appRoot)),
];

$results = [];
foreach ($commands as $step => $cmd) {
    $lines = [];
    $exitCode = 0;
    exec($cmd, $lines, $exitCode);
    $results[$step] = ['exit_code' => $exitCode, 'output' => $lines];
    if ($exitCode !== 0 && $step !== 'git') {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'step' => $step, 'results' => $results], JSON_PRETTY_PRINT);
        exit;
    }
}

echo json_encode(['status' => 'success', 'results' => $results], JSON_PRETTY_PRINT);
