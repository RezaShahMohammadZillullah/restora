<?php
declare(strict_types=1);

$dsn = getenv('RESTORA_TEST_DSN') ?: '';
if ($dsn === '') {
    fwrite(STDERR, "RESTORA_TEST_DSN is required.\n");
    exit(2);
}
$pdo = new PDO($dsn, getenv('RESTORA_TEST_DB_USER') ?: 'root', getenv('RESTORA_TEST_DB_PASS') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

function applySqlFile(PDO $pdo, string $path): void
{
    $sql = file_get_contents($path);
    if ($sql === false) {
        throw new RuntimeException("Cannot read {$path}");
    }
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);
    foreach (preg_split('/;\s*(?:\r?\n|$)/', $sql) as $statement) {
        $statement = trim($statement);
        if ($statement !== '') {
            $pdo->exec($statement);
        }
    }
}

function expectConstraintFailure(callable $operation, string $label): void
{
    try {
        $operation();
    } catch (PDOException $e) {
        return;
    }
    throw new RuntimeException("Tenant isolation test failed: {$label} was accepted.");
}

$root = dirname(__DIR__);
applySqlFile($pdo, $root . '/database/schema.sql');
applySqlFile($pdo, $root . '/database/tenant-integrity.sql');
// Simulate an installation that predates the table registry, then verify the upgrade migration.
$pdo->exec('DROP TABLE restaurant_tables');
applySqlFile($pdo, $root . '/database/migrations/2027_01_02_restaurant_tables.sql');

$pdo->exec("INSERT INTO restaurants (name,slug,status) VALUES
    ('Tenant A','tenant-a','active'),('Tenant B','tenant-b','active')");
$a = (int)$pdo->query("SELECT id FROM restaurants WHERE slug='tenant-a'")->fetchColumn();
$b = (int)$pdo->query("SELECT id FROM restaurants WHERE slug='tenant-b'")->fetchColumn();

$pdo->prepare('INSERT INTO restaurant_domains (restaurant_id,domain) VALUES (?,?)')
    ->execute([$a, 'a.test']);
$pdo->prepare('INSERT INTO restaurant_domains (restaurant_id,domain) VALUES (?,?)')
    ->execute([$b, 'b.test']);

$hash = password_hash('integration-test-password', PASSWORD_DEFAULT);
$u = $pdo->prepare('INSERT INTO users (restaurant_id,full_name,email,password_hash,role) VALUES (?,?,?,?,?)');
$u->execute([$a, 'Owner A', 'owner@a.test', $hash, 'owner']);
$userA = (int)$pdo->lastInsertId();
$u->execute([$a, 'Waiter A', 'waiter@a.test', $hash, 'waiter']);
$waiterA = (int)$pdo->lastInsertId();
$u->execute([$b, 'Owner B', 'owner@b.test', $hash, 'owner']);
$userB = (int)$pdo->lastInsertId();

$c = $pdo->prepare('INSERT INTO menu_categories (restaurant_id,name) VALUES (?,?)');
$c->execute([$a, 'A Category']);
$catA = (int)$pdo->lastInsertId();
$c->execute([$b, 'B Category']);
$catB = (int)$pdo->lastInsertId();

$m = $pdo->prepare('INSERT INTO menu_items (restaurant_id,category_id,name,price) VALUES (?,?,?,?)');
$m->execute([$a, $catA, 'A Item', 100]);
$itemA = (int)$pdo->lastInsertId();
$m->execute([$b, $catB, 'B Item', 200]);
$itemB = (int)$pdo->lastInsertId();

expectConstraintFailure(
    fn() => $m->execute([$a, $catB, 'Cross Tenant Category', 1]),
    'cross-tenant menu category reference'
);

$inv = $pdo->prepare('INSERT INTO inventory_items (restaurant_id,name,unit,current_stock) VALUES (?,?,?,?)');
$inv->execute([$a, 'A Flour', 'kg', 10]);
$invA = (int)$pdo->lastInsertId();
$inv->execute([$b, 'B Flour', 'kg', 10]);
$invB = (int)$pdo->lastInsertId();

$stock = $pdo->prepare('INSERT INTO stock_movements (restaurant_id,inventory_item_id,movement_type,quantity,created_by) VALUES (?,?,?,?,?)');
expectConstraintFailure(
    fn() => $stock->execute([$a, $invB, 'purchase', 1, $userA]),
    'cross-tenant inventory reference'
);
$stock->execute([$a, $invA, 'purchase', 2, $userA]);

$order = $pdo->prepare('INSERT INTO orders (restaurant_id,order_number,created_by) VALUES (?,?,?)');
$order->execute([$a, 'A-TEST-001', $userA]);
$orderA = (int)$pdo->lastInsertId();
$order->execute([$b, 'B-TEST-001', $userB]);
$orderB = (int)$pdo->lastInsertId();

$line = $pdo->prepare('INSERT INTO order_items (restaurant_id,order_id,menu_item_id,item_name,quantity,unit_price,line_total) VALUES (?,?,?,?,?,?,?)');
expectConstraintFailure(
    fn() => $line->execute([$a, $orderA, $itemB, 'B Item', 1, 200, 200]),
    'cross-tenant order item reference'
);
$line->execute([$a, $orderA, $itemA, 'A Item', 1, 100, 100]);

$payment = $pdo->prepare('INSERT INTO payments (restaurant_id,order_id,method,amount,idempotency_key,received_by) VALUES (?,?,?,?,?,?)');
expectConstraintFailure(
    fn() => $payment->execute([$a, $orderB, 'cash', 10, '00000000-0000-4000-8000-000000000099', $userA]),
    'cross-tenant payment order reference'
);

file_put_contents(sys_get_temp_dir() . '/restora-fixtures.json', json_encode([
    'tenant_a' => $a,
    'tenant_b' => $b,
    'item_a' => $itemA,
    'owner_email' => 'owner@a.test',
    'waiter_email' => 'waiter@a.test',
    'owner_b_email' => 'owner@b.test',
    'owner_password' => 'integration-test-password',
], JSON_THROW_ON_ERROR));

echo "PASS: schema import, tenant integrity migration, valid tenant records, and cross-tenant reference rejection.\n";
