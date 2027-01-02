<?php
declare(strict_types=1);

function restora_json(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function restora_csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function restora_require_csrf(): void
{
    $sent = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $known = (string)($_SESSION['csrf_token'] ?? '');
    if ($sent === '' || $known === '' || !hash_equals($known, $sent)) {
        restora_json(['ok' => false, 'error' => 'CSRF validation failed.'], 419);
    }
}

function restora_body(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '', true);
    if (!is_array($data)) {
        restora_json(['ok' => false, 'error' => 'Request body must be valid JSON.'], 400);
    }
    return $data;
}

function restora_current_user(PDO $pdo, int $restaurantId): ?array
{
    $id = (int)($_SESSION['user_id'] ?? 0);
    $sessionTenant = (int)($_SESSION['restaurant_id'] ?? 0);
    if ($id < 1 || $sessionTenant !== $restaurantId) {
        return null;
    }
    $stmt = $pdo->prepare(
        'SELECT id, restaurant_id, full_name, email, role, session_version
         FROM users WHERE id = :id AND restaurant_id = :tenant AND status = "active" LIMIT 1'
    );
    $stmt->execute(['id' => $id, 'tenant' => $restaurantId]);
    $user=$stmt->fetch();
    if(!$user || (int)($user['session_version']??0)!==(int)($_SESSION['session_version']??0)) {
        unset($_SESSION['user_id'],$_SESSION['restaurant_id'],$_SESSION['session_version']);
        return null;
    }
    return $user;
}

function restora_require_user(PDO $pdo, int $restaurantId, array $roles = []): array
{
    $user = restora_current_user($pdo, $restaurantId);
    if (!$user) {
        restora_json(['ok' => false, 'error' => 'Authentication required.'], 401);
    }
    if ($roles && !in_array($user['role'], $roles, true)) {
        restora_json(['ok' => false, 'error' => 'Permission denied.'], 403);
    }
    return $user;
}

function restora_audit(PDO $pdo, int $tenantId, ?int $userId, string $action, ?string $type = null, ?int $entityId = null, array $details = []): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO audit_logs (restaurant_id,user_id,action,entity_type,entity_id,details,ip_address)
         VALUES (:tenant,:user,:action,:type,:entity,:details,:ip)'
    );
    $stmt->execute([
        'tenant' => $tenantId,
        'user' => $userId,
        'action' => $action,
        'type' => $type,
        'entity' => $entityId,
        'details' => $details ? json_encode($details, JSON_UNESCAPED_UNICODE) : null,
        'ip' => substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) ?: null,
    ]);
}
