<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if ($path === '/health') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true, 'service' => 'restora', 'database' => 'connected']);
    exit;
}
if ($path === '/api' || str_starts_with($path, '/api/')) {
    require __DIR__ . '/api.php';
    exit;
}
$tenant = restora_resolve_tenant($pdo);
header('Content-Type: text/html; charset=utf-8');
readfile(__DIR__ . '/index.html');
