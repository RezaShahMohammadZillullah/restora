<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if ($path === '/health') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true, 'service' => 'restora', 'database' => 'connected']);
    exit;
}
$tenant = restora_resolve_tenant($pdo);
header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'ok' => true,
    'service' => 'restora',
    'workspace' => ['name' => $tenant['name'], 'slug' => $tenant['slug']],
    'message' => 'Restaurant workspace foundation is online.',
], JSON_UNESCAPED_UNICODE);
