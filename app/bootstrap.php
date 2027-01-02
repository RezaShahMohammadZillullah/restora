<?php
declare(strict_types=1);

function restora_fail(int $status, string $message): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

$configPath = getenv('RESTORA_CONFIG') ?: dirname(__DIR__) . '/private/config.php';
if (!is_file($configPath) || !is_readable($configPath)) {
    restora_fail(500, 'Private application configuration is missing.');
}
$config = require $configPath;
if (!is_array($config) || empty($config['db']) || empty($config['storage_path'])) {
    restora_fail(500, 'Application configuration is invalid.');
}
if (($config['app_env'] ?? 'production') === 'production' &&
    (empty($config['app_key']) || str_starts_with($config['app_key'], 'REPLACE_'))) {
    restora_fail(500, 'Production application key is not configured.');
}

date_default_timezone_set('Asia/Dhaka');
ini_set('display_errors', '0');
ini_set('log_errors', '1');
$requestPath = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
// Keep platform administrator cookies isolated from restaurant staff sessions.
session_name(str_starts_with($requestPath, '/api/master-') ? 'restora_master_session' : 'restora_session');
session_set_cookie_params([
    'httponly' => true,
    'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
    'samesite' => 'Lax',
    'path' => '/',
]);
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$db = $config['db'];
$dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s',
    $db['host'], (int)($db['port'] ?? 3306), $db['name'], $db['charset'] ?? 'utf8mb4');
try {
    $pdo = new PDO($dsn, $db['user'], $db['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
} catch (Throwable $e) {
    error_log('Restora database connection failed: ' . $e->getMessage());
    restora_fail(503, 'Database connection unavailable.');
}

/** Resolve only by exact active host mapping, never by client-supplied tenant id. */
function restora_resolve_tenant(PDO $pdo): array
{
    $host = strtolower(trim(explode(':', (string)($_SERVER['HTTP_HOST'] ?? ''))[0]));
    if ($host === '' || !preg_match('/^(?=.{1,253}$)[a-z0-9.-]+$/', $host)) {
        restora_fail(400, 'Invalid request host.');
    }
    $stmt = $pdo->prepare(
        'SELECT r.id, r.name, r.slug, r.status
         FROM restaurant_domains d
         INNER JOIN restaurants r ON r.id = d.restaurant_id
         WHERE d.domain = :domain AND d.is_primary = 1 LIMIT 1'
    );
    $stmt->execute(['domain' => $host]);
    $tenant = $stmt->fetch();
    if (!$tenant || $tenant['status'] !== 'active') {
        restora_fail(404, 'Restaurant workspace not found.');
    }
    return $tenant;
}
