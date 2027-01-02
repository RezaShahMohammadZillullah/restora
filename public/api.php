<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';
require dirname(__DIR__) . '/app/security.php';

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$path = trim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/', '/');
$parts = explode('/', $path);
$resource = $parts[0] ?? '';
$action = $parts[1] ?? '';

if ($resource !== 'api') {
    restora_json(['ok' => false, 'error' => 'Not found.'], 404);
}

if ($action === 'master-csrf' && $method === 'GET') {
    restora_json(['ok'=>true,'csrf_token'=>restora_csrf_token()]);
}

if ($action === 'master-login' && $method === 'POST') {
    restora_require_csrf();
    $input=restora_body();
    $email=strtolower(trim((string)($input['email']??'')));
    $password=(string)($input['password']??'');
    if(!filter_var($email,FILTER_VALIDATE_EMAIL) || $password==='' || strlen($password)>4096) restora_json(['ok'=>false,'error'=>'Email or password is invalid.'],422);
    $stmt=$pdo->prepare('SELECT id,full_name,email,password_hash FROM platform_admins WHERE email=:email AND status="active" LIMIT 1');
    $stmt->execute(['email'=>$email]);
    $admin=$stmt->fetch();
    if(!$admin || !password_verify($password,$admin['password_hash'])) { usleep(250000); restora_json(['ok'=>false,'error'=>'Email or password is incorrect.'],401); }
    session_regenerate_id(true);
    $_SESSION['platform_admin_id']=(int)$admin['id'];
    $_SESSION['csrf_token']=bin2hex(random_bytes(32));
    $pdo->prepare('UPDATE platform_admins SET last_login_at=NOW() WHERE id=:id')->execute(['id'=>$admin['id']]);
    restora_json(['ok'=>true,'admin'=>['id'=>(int)$admin['id'],'full_name'=>$admin['full_name'],'email'=>$admin['email']],'csrf_token'=>$_SESSION['csrf_token']]);
}

$requireMaster=static function() use ($pdo): array {
    $id=(int)($_SESSION['platform_admin_id']??0);
    if($id<1) restora_json(['ok'=>false,'error'=>'Master administrator authentication required.'],401);
    $stmt=$pdo->prepare('SELECT id,full_name,email FROM platform_admins WHERE id=:id AND status="active" LIMIT 1');
    $stmt->execute(['id'=>$id]);
    $admin=$stmt->fetch();
    if(!$admin) restora_json(['ok'=>false,'error'=>'Master administrator authentication required.'],401);
    return $admin;
};

if ($action === 'master-me' && $method === 'GET') {
    $admin=$requireMaster();
    restora_json(['ok'=>true,'admin'=>$admin,'csrf_token'=>restora_csrf_token()]);
}

if ($action === 'master-logout' && $method === 'POST') {
    $admin=$requireMaster();
    restora_require_csrf();
    unset($_SESSION['platform_admin_id']);
    $_SESSION['csrf_token']=bin2hex(random_bytes(32));
    restora_json(['ok'=>true]);
}

if ($action === 'master-restaurants' && $method === 'GET') {
    $requireMaster();
    $rows=$pdo->query('SELECT r.id,r.name,r.slug,r.status,r.created_at,d.domain,
        (SELECT COUNT(*) FROM users u WHERE u.restaurant_id=r.id AND u.status="active") AS active_users
        FROM restaurants r LEFT JOIN restaurant_domains d ON d.restaurant_id=r.id AND d.is_primary=1
        ORDER BY r.created_at DESC,r.id DESC')->fetchAll();
    restora_json(['ok'=>true,'restaurants'=>$rows]);
}

if ($action === 'master-restaurants' && $method === 'POST') {
    $requireMaster();
    restora_require_csrf();
    $input=restora_body();
    $name=trim((string)($input['name']??''));
    $domain=strtolower(trim((string)($input['domain']??'')));
    $owner=trim((string)($input['owner_name']??''));
    $email=strtolower(trim((string)($input['owner_email']??'')));
    $password=(string)($input['owner_password']??'');
    if(strlen($name)<2 || strlen($name)>160 || strlen($owner)<2 || strlen($owner)>160 ||
       !preg_match('/^(?=.{1,253}$)[a-z0-9.-]+$/',$domain) || filter_var($domain,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)===false || str_contains($domain,'..') || $domain===strtolower(trim((string)($_SERVER['HTTP_HOST']??''))) ||
       !filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($password)<12) {
        restora_json(['ok'=>false,'error'=>'Restaurant, subdomain, owner email or password details are invalid.'],422);
    }
    $baseSlug=strtolower(trim(preg_replace('/[^a-z0-9]+/i','-',$name),'-'));
    if($baseSlug==='') $baseSlug='restaurant';
    $slug=substr($baseSlug,0,70).'-'.substr(bin2hex(random_bytes(3)),0,6);
    try {
        $pdo->beginTransaction();
        $pdo->prepare("INSERT INTO restaurants(name,slug,status) VALUES(?,?,'active')")->execute([$name,$slug]);
        $tenant=(int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO restaurant_domains(restaurant_id,domain,is_primary) VALUES(?,?,1)')->execute([$tenant,$domain]);
        $pdo->prepare("INSERT INTO users(restaurant_id,full_name,email,password_hash,role,status) VALUES(?,?,?,?,'owner','active')")->execute([$tenant,$owner,$email,password_hash($password,PASSWORD_DEFAULT)]);
        $pdo->commit();
        restora_json(['ok'=>true,'restaurant'=>['id'=>$tenant,'name'=>$name,'slug'=>$slug,'domain'=>$domain,'status'=>'active']],201);
    } catch(PDOException $e) {
        if($pdo->inTransaction()) $pdo->rollBack();
        if((string)$e->getCode()==='23000') restora_json(['ok'=>false,'error'=>'That subdomain or owner email is already in use.'],409);
        throw $e;
    } catch(Throwable $e) {
        if($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

if ($action === 'master-restaurant-status' && $method === 'POST') {
    $requireMaster();
    restora_require_csrf();
    $input=restora_body();
    $id=filter_var($input['restaurant_id']??null,FILTER_VALIDATE_INT);
    $status=(string)($input['status']??'');
    if(!$id || !in_array($status,['active','suspended'],true)) restora_json(['ok'=>false,'error'=>'Restaurant status request is invalid.'],422);
    $stmt=$pdo->prepare('UPDATE restaurants SET status=:status WHERE id=:id');
    $stmt->execute(['status'=>$status,'id'=>$id]);
    if($stmt->rowCount()===0) {
        $check=$pdo->prepare('SELECT id FROM restaurants WHERE id=:id');
        $check->execute(['id'=>$id]);
        if(!$check->fetch()) restora_json(['ok'=>false,'error'=>'Restaurant not found.'],404);
    }
    restora_json(['ok'=>true]);
}

$tenant = restora_resolve_tenant($pdo);
$tenantId = (int)$tenant['id'];

if ($action === 'csrf' && $method === 'GET') {
    restora_json(['ok' => true, 'csrf_token' => restora_csrf_token()]);
}

if ($action === 'login' && $method === 'POST') {
    restora_require_csrf();
    $input = restora_body();
    $email = strtolower(trim((string)($input['email'] ?? '')));
    $password = (string)($input['password'] ?? '');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '' || strlen($password) > 4096) {
        restora_json(['ok' => false, 'error' => 'Email or password is invalid.'], 422);
    }
    $stmt = $pdo->prepare(
        'SELECT id, full_name, email, password_hash, role, session_version
         FROM users WHERE restaurant_id = :tenant AND email = :email AND status = "active" LIMIT 1'
    );
    $stmt->execute(['tenant' => $tenantId, 'email' => $email]);
    $user = $stmt->fetch();
    if (!$user || !password_verify($password, $user['password_hash'])) {
        usleep(250000);
        restora_json(['ok' => false, 'error' => 'Email or password is incorrect.'], 401);
    }
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int)$user['id'];
    $_SESSION['restaurant_id'] = $tenantId;
    $_SESSION['session_version'] = (int)$user['session_version'];
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = :id AND restaurant_id = :tenant')
        ->execute(['id' => $user['id'], 'tenant' => $tenantId]);
    restora_audit($pdo, $tenantId, (int)$user['id'], 'auth.login');
    restora_json([
        'ok' => true,
        'user' => ['id' => (int)$user['id'], 'name' => $user['full_name'], 'email' => $user['email'], 'role' => $user['role']],
        'csrf_token' => $_SESSION['csrf_token'],
    ]);
}

if ($action === 'logout' && $method === 'POST') {
    $user = restora_require_user($pdo, $tenantId);
    restora_require_csrf();
    restora_audit($pdo, $tenantId, (int)$user['id'], 'auth.logout');
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'] ?? '', (bool)$params['secure'], (bool)$params['httponly']);
    }
    session_destroy();
    restora_json(['ok' => true]);
}

if ($action === 'me' && $method === 'GET') {
    $user = restora_require_user($pdo, $tenantId);
    restora_json(['ok' => true, 'restaurant' => ['name' => $tenant['name'], 'slug' => $tenant['slug']], 'user' => $user, 'csrf_token' => restora_csrf_token()]);
}

if ($action === 'menu' && $method === 'GET') {
    restora_require_user($pdo, $tenantId, ['owner','manager','cashier','waiter','kitchen']);
    $stmt = $pdo->prepare(
        'SELECT id, category_id, name, description, price, is_available
         FROM menu_items WHERE restaurant_id = :tenant AND is_available = 1 ORDER BY name'
    );
    $stmt->execute(['tenant' => $tenantId]);
    restora_json(['ok' => true, 'items' => $stmt->fetchAll()]);
}

if ($action === 'staff-admin' && $method === 'GET') {
    restora_require_user($pdo,$tenantId,['owner','manager']);
    $stmt=$pdo->prepare('SELECT id,full_name,email,role,status,last_login_at,created_at FROM users WHERE restaurant_id=:tenant ORDER BY FIELD(role,"owner","manager","cashier","waiter","kitchen"),full_name');
    $stmt->execute(['tenant'=>$tenantId]);
    restora_json(['ok'=>true,'staff'=>$stmt->fetchAll()]);
}

if ($action === 'staff-user' && $method === 'POST') {
    $actor=restora_require_user($pdo,$tenantId,['owner','manager']);
    restora_require_csrf();
    $input=restora_body();
    $name=trim((string)($input['full_name']??''));
    $email=strtolower(trim((string)($input['email']??'')));
    $password=(string)($input['password']??'');
    $role=(string)($input['role']??'');
    $allowed=$actor['role']==='owner'?['manager','cashier','waiter','kitchen']:['cashier','waiter','kitchen'];
    if(strlen($name)<2 || strlen($name)>160 || !filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($password)<12 || strlen($password)>4096 || !in_array($role,$allowed,true)) {
        restora_json(['ok'=>false,'error'=>'Staff name, email, password or role is invalid for your account.'],422);
    }
    try{
        $stmt=$pdo->prepare('INSERT INTO users(restaurant_id,full_name,email,password_hash,role,status) VALUES(:tenant,:name,:email,:hash,:role,"active")');
        $stmt->execute(['tenant'=>$tenantId,'name'=>$name,'email'=>$email,'hash'=>password_hash($password,PASSWORD_DEFAULT),'role'=>$role]);
        $id=(int)$pdo->lastInsertId();
        restora_audit($pdo,$tenantId,(int)$actor['id'],'staff.created','user',$id,['role'=>$role,'email'=>$email]);
        restora_json(['ok'=>true,'staff'=>['id'=>$id,'full_name'=>$name,'email'=>$email,'role'=>$role,'status'=>'active']],201);
    }catch(PDOException $e){
        if((string)$e->getCode()==='23000') restora_json(['ok'=>false,'error'=>'This email is already registered in the restaurant.'],409);
        throw $e;
    }
}

if ($action === 'staff-status' && $method === 'POST') {
    $actor=restora_require_user($pdo,$tenantId,['owner','manager']);
    restora_require_csrf();
    $input=restora_body();
    $id=filter_var($input['user_id']??null,FILTER_VALIDATE_INT);
    $status=(string)($input['status']??'');
    if(!$id || !in_array($status,['active','disabled'],true) || $id===(int)$actor['id']) restora_json(['ok'=>false,'error'=>'Staff status request is invalid. You cannot disable your own account.'],422);
    $find=$pdo->prepare('SELECT id,role FROM users WHERE id=:id AND restaurant_id=:tenant');
    $find->execute(['id'=>$id,'tenant'=>$tenantId]);
    $target=$find->fetch();
    if(!$target) restora_json(['ok'=>false,'error'=>'Staff account not found.'],404);
    if($actor['role']==='manager' && !in_array($target['role'],['cashier','waiter','kitchen'],true)) restora_json(['ok'=>false,'error'=>'Managers cannot change owner or manager accounts.'],403);
    if($target['role']==='owner') restora_json(['ok'=>false,'error'=>'The restaurant owner account cannot be disabled here.'],403);
    $pdo->prepare('UPDATE users SET status=:status WHERE id=:id AND restaurant_id=:tenant')->execute(['status'=>$status,'id'=>$id,'tenant'=>$tenantId]);
    restora_audit($pdo,$tenantId,(int)$actor['id'],'staff.status','user',$id,['status'=>$status]);
    restora_json(['ok'=>true]);
}

if ($action === 'staff-password' && $method === 'POST') {
    $actor=restora_require_user($pdo,$tenantId,['owner','manager']);
    restora_require_csrf();
    $input=restora_body();
    $id=filter_var($input['user_id']??null,FILTER_VALIDATE_INT);
    $password=(string)($input['password']??'');
    if(!$id || $id===(int)$actor['id'] || strlen($password)<12 || strlen($password)>4096) restora_json(['ok'=>false,'error'=>'Password reset details are invalid.'],422);
    $find=$pdo->prepare('SELECT id,role FROM users WHERE id=:id AND restaurant_id=:tenant');
    $find->execute(['id'=>$id,'tenant'=>$tenantId]);
    $target=$find->fetch();
    if(!$target) restora_json(['ok'=>false,'error'=>'Staff account not found.'],404);
    if($target['role']==='owner' || ($actor['role']==='manager' && $target['role']==='manager')) restora_json(['ok'=>false,'error'=>'You cannot reset this account password.'],403);
    $pdo->prepare('UPDATE users SET password_hash=:hash,session_version=session_version+1 WHERE id=:id AND restaurant_id=:tenant')->execute(['hash'=>password_hash($password,PASSWORD_DEFAULT),'id'=>$id,'tenant'=>$tenantId]);
    restora_audit($pdo,$tenantId,(int)$actor['id'],'staff.password_reset','user',$id,['role'=>$target['role']]);
    restora_json(['ok'=>true]);
}

if ($action === 'menu-admin' && $method === 'GET') {
    restora_require_user($pdo,$tenantId,['owner','manager']);
    $categories=$pdo->prepare('SELECT id,name,sort_order,is_active FROM menu_categories WHERE restaurant_id=:tenant ORDER BY sort_order,name');
    $categories->execute(['tenant'=>$tenantId]);
    $items=$pdo->prepare('SELECT m.id,m.category_id,c.name AS category_name,m.name,m.description,m.price,m.is_available
        FROM menu_items m LEFT JOIN menu_categories c ON c.id=m.category_id AND c.restaurant_id=m.restaurant_id
        WHERE m.restaurant_id=:tenant ORDER BY c.sort_order,c.name,m.name');
    $items->execute(['tenant'=>$tenantId]);
    restora_json(['ok'=>true,'categories'=>$categories->fetchAll(),'items'=>$items->fetchAll()]);
}

if ($action === 'menu-category' && $method === 'POST') {
    $user=restora_require_user($pdo,$tenantId,['owner','manager']);
    restora_require_csrf();
    $input=restora_body();
    $name=trim((string)($input['name']??''));
    $sort=filter_var($input['sort_order']??0,FILTER_VALIDATE_INT);
    if($name==='' || strlen($name)>120 || $sort===false || $sort<0 || $sort>10000) restora_json(['ok'=>false,'error'=>'Category name or sort order is invalid.'],422);
    try{
        $stmt=$pdo->prepare('INSERT INTO menu_categories(restaurant_id,name,sort_order) VALUES(:tenant,:name,:sort)');
        $stmt->execute(['tenant'=>$tenantId,'name'=>$name,'sort'=>$sort]);
        $id=(int)$pdo->lastInsertId();
        restora_audit($pdo,$tenantId,(int)$user['id'],'menu.category.created','menu_category',$id,['name'=>$name]);
        restora_json(['ok'=>true,'category'=>['id'=>$id,'name'=>$name,'sort_order'=>$sort,'is_active'=>1]],201);
    }catch(PDOException $e){
        if((string)$e->getCode()==='23000') restora_json(['ok'=>false,'error'=>'A category with this name already exists.'],409);
        throw $e;
    }
}

if ($action === 'menu-item' && $method === 'POST') {
    $user=restora_require_user($pdo,$tenantId,['owner','manager']);
    restora_require_csrf();
    $input=restora_body();
    $idRaw=$input['item_id']??null;
    $id=($idRaw===null || $idRaw==='')?null:filter_var($idRaw,FILTER_VALIDATE_INT);
    $name=trim((string)($input['name']??''));
    $description=trim((string)($input['description']??''));
    $priceRaw=$input['price']??null;
    $categoryRaw=$input['category_id']??null;
    $categoryId=($categoryRaw===null || $categoryRaw==='')?null:filter_var($categoryRaw,FILTER_VALIDATE_INT);
    $available=filter_var($input['is_available']??true,FILTER_VALIDATE_BOOLEAN,FILTER_NULL_ON_FAILURE);
    if($id===false || ($categoryRaw!==null && $categoryRaw!=='' && (!$categoryId || $categoryId===false)) ||
       $name==='' || strlen($name)>160 || strlen($description)>2000 || !is_numeric($priceRaw) ||
       !is_finite((float)$priceRaw) || (float)$priceRaw<0 || (float)$priceRaw>9999999.99 || $available===null) {
        restora_json(['ok'=>false,'error'=>'Menu item details are invalid.'],422);
    }
    if($categoryId!==null){
        $check=$pdo->prepare('SELECT id FROM menu_categories WHERE id=:id AND restaurant_id=:tenant AND is_active=1');
        $check->execute(['id'=>$categoryId,'tenant'=>$tenantId]);
        if(!$check->fetch()) restora_json(['ok'=>false,'error'=>'Selected category is not active in this restaurant.'],422);
    }
    if($id){
        $stmt=$pdo->prepare('UPDATE menu_items SET category_id=:category,name=:name,description=:description,price=:price,is_available=:available WHERE id=:id AND restaurant_id=:tenant');
        $stmt->execute(['category'=>$categoryId,'name'=>$name,'description'=>$description,'price'=>round((float)$priceRaw,2),'available'=>$available?1:0,'id'=>$id,'tenant'=>$tenantId]);
        $exists=$pdo->prepare('SELECT id FROM menu_items WHERE id=:id AND restaurant_id=:tenant');
        $exists->execute(['id'=>$id,'tenant'=>$tenantId]);
        if(!$exists->fetch()) restora_json(['ok'=>false,'error'=>'Menu item not found.'],404);
        restora_audit($pdo,$tenantId,(int)$user['id'],'menu.item.updated','menu_item',$id,['name'=>$name,'price'=>round((float)$priceRaw,2)]);
        restora_json(['ok'=>true,'item_id'=>$id]);
    }
    $stmt=$pdo->prepare('INSERT INTO menu_items(restaurant_id,category_id,name,description,price,is_available) VALUES(:tenant,:category,:name,:description,:price,:available)');
    $stmt->execute(['tenant'=>$tenantId,'category'=>$categoryId,'name'=>$name,'description'=>$description,'price'=>round((float)$priceRaw,2),'available'=>$available?1:0]);
    $newId=(int)$pdo->lastInsertId();
    restora_audit($pdo,$tenantId,(int)$user['id'],'menu.item.created','menu_item',$newId,['name'=>$name,'price'=>round((float)$priceRaw,2)]);
    restora_json(['ok'=>true,'item_id'=>$newId],201);
}

if ($action === 'menu-item-availability' && $method === 'POST') {
    $user=restora_require_user($pdo,$tenantId,['owner','manager']);
    restora_require_csrf();
    $input=restora_body();
    $id=filter_var($input['item_id']??null,FILTER_VALIDATE_INT);
    $available=filter_var($input['is_available']??null,FILTER_VALIDATE_BOOLEAN,FILTER_NULL_ON_FAILURE);
    if(!$id || $available===null) restora_json(['ok'=>false,'error'=>'Availability request is invalid.'],422);
    $stmt=$pdo->prepare('UPDATE menu_items SET is_available=:available WHERE id=:id AND restaurant_id=:tenant');
    $stmt->execute(['available'=>$available?1:0,'id'=>$id,'tenant'=>$tenantId]);
    $exists=$pdo->prepare('SELECT id FROM menu_items WHERE id=:id AND restaurant_id=:tenant');
    $exists->execute(['id'=>$id,'tenant'=>$tenantId]);
    if(!$exists->fetch()) restora_json(['ok'=>false,'error'=>'Menu item not found.'],404);
    restora_audit($pdo,$tenantId,(int)$user['id'],'menu.item.availability','menu_item',$id,['is_available'=>$available]);
    restora_json(['ok'=>true]);
}

if ($action === 'orders' && $method === 'GET') {
    restora_require_user($pdo, $tenantId, ['owner','manager','cashier','waiter','kitchen']);
    $stmt = $pdo->prepare(
        'SELECT id, order_number, order_type, table_label, token_number, status, payment_status, total, created_at
         FROM orders WHERE restaurant_id = :tenant AND status <> "cancelled"
         ORDER BY created_at DESC LIMIT 100'
    );
    $stmt->execute(['tenant' => $tenantId]);
    restora_json(['ok' => true, 'orders' => $stmt->fetchAll()]);
}

if ($action === 'orders' && $method === 'POST') {
    $user = restora_require_user($pdo, $tenantId, ['owner','manager','cashier','waiter']);
    restora_require_csrf();
    $input = restora_body();
    $type = (string)($input['order_type'] ?? 'dine_in');
    $tableLabel = substr(trim((string)($input['table_label'] ?? '')),0,40);
    $allowedTypes = ['dine_in','takeaway','delivery','qr'];
    if ($user['role'] === 'waiter' && $type === 'dine_in') {
        if ($tableLabel === '') restora_json(['ok'=>false,'error'=>'A table must be selected.'],422);
        $tableCheck=$pdo->prepare('SELECT id FROM restaurant_tables WHERE restaurant_id=:tenant AND table_name=:name AND is_active=1 LIMIT 1');
        $tableCheck->execute(['tenant'=>$tenantId,'name'=>$tableLabel]);
        if (!$tableCheck->fetch()) restora_json(['ok'=>false,'error'=>'Selected table is not active. Refresh the table list and try again.'],422);
    }
    $items = $input['items'] ?? null;
    if (!in_array($type, $allowedTypes, true) || !is_array($items) || count($items) < 1 || count($items) > 50) {
        restora_json(['ok' => false, 'error' => 'Order details are invalid.'], 422);
    }
    $idempotency = strtolower(trim((string)($input['idempotency_key'] ?? '')));
    if (!preg_match('/^[a-f0-9-]{36}$/', $idempotency)) {
        restora_json(['ok' => false, 'error' => 'A valid idempotency key is required.'], 422);
    }
    $pdo->beginTransaction();
    try {
        $existing = $pdo->prepare('SELECT id, order_number, total FROM orders WHERE restaurant_id = :tenant AND idempotency_key = :key LIMIT 1');
        $existing->execute(['tenant' => $tenantId, 'key' => $idempotency]);
        if ($row = $existing->fetch()) {
            $pdo->commit();
            restora_json(['ok' => true, 'duplicate' => true, 'order' => $row], 200);
        }
        $ids = [];
        $quantities = [];
        foreach ($items as $item) {
            $id = filter_var($item['menu_item_id'] ?? null, FILTER_VALIDATE_INT);
            $qty = filter_var($item['quantity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 99]]);
            if (!$id || !$qty) {
                throw new InvalidArgumentException('Invalid item or quantity.');
            }
            $ids[$id] = $id;
            $quantities[$id] = ($quantities[$id] ?? 0) + $qty;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $menuStmt = $pdo->prepare("SELECT id,name,price FROM menu_items WHERE restaurant_id = ? AND is_available = 1 AND id IN ($placeholders)");
        $menuStmt->execute(array_merge([$tenantId], array_values($ids)));
        $menu = [];
        foreach ($menuStmt->fetchAll() as $row) {
            $menu[(int)$row['id']] = $row;
        }
        if (count($menu) !== count($ids)) {
            throw new InvalidArgumentException('One or more menu items are unavailable.');
        }
        $subtotal = 0.0;
        foreach ($quantities as $id => $qty) {
            $subtotal += (float)$menu[$id]['price'] * $qty;
        }
        $subtotal = round($subtotal, 2);
        $discount = round(max(0, min($subtotal, (float)($input['discount'] ?? 0))), 2);
        $tax = round(max(0, (float)($input['tax'] ?? 0)), 2);
        $total = round(max(0, $subtotal - $discount + $tax), 2);
        $number = 'R' . date('ymdHis') . random_int(100,999);
        $displayKey = bin2hex(random_bytes(32));
        $displayHash = hash('sha256', $displayKey);
        $insert = $pdo->prepare(
            'INSERT INTO orders (restaurant_id,order_number,order_type,table_label,token_number,subtotal,discount,tax,total,notes,created_by,idempotency_key,display_key_hash)
             VALUES (:tenant,:number,:type,:table,:token,:subtotal,:discount,:tax,:total,:notes,:user,:idem,:display_hash)'
        );
        $insert->execute([
            'tenant' => $tenantId, 'number' => $number, 'type' => $type,
            'table' => $tableLabel !== '' ? $tableLabel : null,
            'token' => substr($number,1), 'subtotal' => $subtotal, 'discount' => $discount,
            'tax' => $tax, 'total' => $total, 'notes' => substr(trim((string)($input['notes'] ?? '')),0,2000),
            'user' => (int)$user['id'], 'idem' => $idempotency, 'display_hash' => $displayHash,
        ]);
        $orderId = (int)$pdo->lastInsertId();
        $line = $pdo->prepare(
            'INSERT INTO order_items (restaurant_id,order_id,menu_item_id,item_name,quantity,unit_price,line_total)
             VALUES (:tenant,:order,:menu,:name,:qty,:price,:line)'
        );
        foreach ($quantities as $id => $qty) {
            $price = (float)$menu[$id]['price'];
            $line->execute(['tenant'=>$tenantId,'order'=>$orderId,'menu'=>$id,'name'=>$menu[$id]['name'],'qty'=>$qty,'price'=>$price,'line'=>$price*$qty]);
        }
        restora_audit($pdo, $tenantId, (int)$user['id'], 'order.created', 'order', $orderId, ['total'=>$total]);
        $pdo->commit();
        restora_json(['ok'=>true,'order'=>['id'=>$orderId,'order_number'=>$number,'token_number'=>substr($number,1),'total'=>$total,'status'=>'new'],'display_key'=>$displayKey],201);
    } catch (InvalidArgumentException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        restora_json(['ok'=>false,'error'=>$e->getMessage()],422);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Restora order create failed: '.$e->getMessage());
        restora_json(['ok'=>false,'error'=>'Order could not be saved.'],500);
    }
}

if ($action === 'tables' && $method === 'GET') {
    $user = restora_require_user($pdo, $tenantId, ['owner','manager','cashier','waiter','kitchen']);
    $stmt = $pdo->prepare(
        'SELECT t.id,t.table_name,t.capacity,t.is_active,
                o.id AS current_order_id,o.order_number,o.status AS order_status,o.total AS order_total
         FROM restaurant_tables t
         LEFT JOIN (
             SELECT restaurant_id,table_label,MAX(id) AS order_id
             FROM orders WHERE restaurant_id=:tenant_active AND status IN ("new","accepted","preparing","ready")
             GROUP BY restaurant_id,table_label
         ) active ON active.restaurant_id=t.restaurant_id AND active.table_label=t.table_name
         LEFT JOIN orders o ON o.id=active.order_id AND o.restaurant_id=t.restaurant_id
         WHERE t.restaurant_id=:tenant
         ORDER BY t.is_active DESC,t.table_name'
    );
    $stmt->execute(['tenant_active'=>$tenantId,'tenant'=>$tenantId]);
    restora_json(['ok'=>true,'tables'=>$stmt->fetchAll()]);
}

if ($action === 'tables' && $method === 'POST') {
    $user = restora_require_user($pdo, $tenantId, ['owner','manager']);
    restora_require_csrf();
    $input = restora_body();
    $name = trim((string)($input['table_name'] ?? ''));
    $capacity = filter_var($input['capacity'] ?? 2, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>40]]);
    if ($name === '' || strlen($name)>40 || !$capacity) restora_json(['ok'=>false,'error'=>'Enter a table name (max 40 characters) and valid seat count.'],422);
    try {
        $stmt=$pdo->prepare('INSERT INTO restaurant_tables (restaurant_id,table_name,capacity) VALUES (:tenant,:name,:capacity)');
        $stmt->execute(['tenant'=>$tenantId,'name'=>$name,'capacity'=>$capacity]);
        $id=(int)$pdo->lastInsertId();
        restora_audit($pdo,$tenantId,(int)$user['id'],'table.created','table',$id,['table_name'=>$name,'capacity'=>$capacity]);
        restora_json(['ok'=>true,'table'=>['id'=>$id,'table_name'=>$name,'capacity'=>$capacity,'is_active'=>1]],201);
    } catch (PDOException $e) {
        if ((string)$e->getCode()==='23000') restora_json(['ok'=>false,'error'=>'A table with this name already exists.'],409);
        throw $e;
    }
}

if ($action === 'table-update' && $method === 'POST') {
    $user=restora_require_user($pdo,$tenantId,['owner','manager']);
    restora_require_csrf();
    $input=restora_body();
    $id=filter_var($input['table_id']??null,FILTER_VALIDATE_INT);
    $name=trim((string)($input['table_name']??''));
    $capacity=filter_var($input['capacity']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>40]]);
    if(!$id || $name==='' || strlen($name)>40 || !$capacity) restora_json(['ok'=>false,'error'=>'Table details are invalid.'],422);
    $current=$pdo->prepare('SELECT table_name,capacity FROM restaurant_tables WHERE id=:id AND restaurant_id=:tenant AND is_active=1');
    $current->execute(['id'=>$id,'tenant'=>$tenantId]);
    $currentRow=$current->fetch();
    if(!$currentRow) restora_json(['ok'=>false,'error'=>'Table not found.'],404);
    if($currentRow['table_name']!==$name){
        $busy=$pdo->prepare('SELECT id FROM orders WHERE restaurant_id=:tenant AND table_label=:name AND status IN ("new","accepted","preparing","ready") LIMIT 1');
        $busy->execute(['tenant'=>$tenantId,'name'=>$currentRow['table_name']]);
        if($busy->fetch()) restora_json(['ok'=>false,'error'=>'An occupied table cannot be renamed until its active order is completed.'],409);
    }
    if($currentRow['table_name']===$name && (int)$currentRow['capacity']===$capacity) restora_json(['ok'=>true,'unchanged'=>true]);
    try {
        $stmt=$pdo->prepare('UPDATE restaurant_tables SET table_name=:name,capacity=:capacity WHERE id=:id AND restaurant_id=:tenant AND is_active=1');
        $stmt->execute(['name'=>$name,'capacity'=>$capacity,'id'=>$id,'tenant'=>$tenantId]);
        if($stmt->rowCount()!==1) restora_json(['ok'=>false,'error'=>'Table not found or unchanged.'],404);
        restora_audit($pdo,$tenantId,(int)$user['id'],'table.updated','table',$id,['table_name'=>$name,'capacity'=>$capacity]);
        restora_json(['ok'=>true]);
    } catch(PDOException $e) {
        if((string)$e->getCode()==='23000') restora_json(['ok'=>false,'error'=>'A table with this name already exists.'],409);
        throw $e;
    }
}

if ($action === 'table-deactivate' && $method === 'POST') {
    $user=restora_require_user($pdo,$tenantId,['owner','manager']);
    restora_require_csrf();
    $input=restora_body();
    $id=filter_var($input['table_id']??null,FILTER_VALIDATE_INT);
    if(!$id) restora_json(['ok'=>false,'error'=>'Table ID is invalid.'],422);
    $stmt=$pdo->prepare('SELECT table_name FROM restaurant_tables WHERE id=:id AND restaurant_id=:tenant AND is_active=1');
    $stmt->execute(['id'=>$id,'tenant'=>$tenantId]);
    $table=$stmt->fetch();
    if(!$table) restora_json(['ok'=>false,'error'=>'Table not found.'],404);
    $active=$pdo->prepare('SELECT id FROM orders WHERE restaurant_id=:tenant AND table_label=:name AND status IN ("new","accepted","preparing","ready") LIMIT 1');
    $active->execute(['tenant'=>$tenantId,'name'=>$table['table_name']]);
    if($active->fetch()) restora_json(['ok'=>false,'error'=>'This table has an active order. Complete the order before deactivating it.'],409);
    $pdo->prepare('UPDATE restaurant_tables SET is_active=0 WHERE id=:id AND restaurant_id=:tenant')->execute(['id'=>$id,'tenant'=>$tenantId]);
    restora_audit($pdo,$tenantId,(int)$user['id'],'table.deactivated','table',$id,['table_name'=>$table['table_name']]);
    restora_json(['ok'=>true]);
}

if ($action === 'waiter-order-edit' && $method === 'POST') {
    $user=restora_require_user($pdo,$tenantId,['owner','manager','waiter']);
    restora_require_csrf();
    $input=restora_body();
    $orderId=filter_var($input['order_id']??null,FILTER_VALIDATE_INT);
    $operation=(string)($input['operation']??'');
    if(!$orderId || !in_array($operation,['add','quantity','remove','notes'],true)) restora_json(['ok'=>false,'error'=>'Invalid order edit request.'],422);
    $pdo->beginTransaction();
    try {
        $q=$pdo->prepare('SELECT id,status,total,subtotal,discount,tax,created_by,payment_status FROM orders WHERE id=:id AND restaurant_id=:tenant FOR UPDATE');
        $q->execute(['id'=>$orderId,'tenant'=>$tenantId]); $order=$q->fetch();
        if(!$order) throw new InvalidArgumentException('Order not found.');
        if($user['role']==='waiter' && (int)$order['created_by']!==(int)$user['id']) throw new InvalidArgumentException('You can only edit your own orders.');
        if(!in_array($order['status'],['new','accepted'],true) || $order['payment_status']!=='unpaid') throw new InvalidArgumentException('Only unpaid orders not yet being prepared can be edited.');
        if($operation==='add') {
            $menuId=filter_var($input['menu_item_id']??null,FILTER_VALIDATE_INT);
            $qty=filter_var($input['quantity']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>99]]);
            if(!$menuId || !$qty) throw new InvalidArgumentException('Select a valid menu item and quantity.');
            $m=$pdo->prepare('SELECT id,name,price FROM menu_items WHERE id=:id AND restaurant_id=:tenant AND is_available=1');
            $m->execute(['id'=>$menuId,'tenant'=>$tenantId]); $item=$m->fetch();
            if(!$item) throw new InvalidArgumentException('Menu item is unavailable.');
            $existing=$pdo->prepare('SELECT id,quantity FROM order_items WHERE restaurant_id=:tenant AND order_id=:order AND menu_item_id=:menu LIMIT 1');
            $existing->execute(['tenant'=>$tenantId,'order'=>$orderId,'menu'=>$menuId]); $line=$existing->fetch();
            if($line) {
                $newQty=(float)$line['quantity']+$qty;
                if($newQty>99) throw new InvalidArgumentException('Maximum quantity per item is 99.');
                $pdo->prepare('UPDATE order_items SET quantity=:qty,line_total=:total WHERE id=:id AND restaurant_id=:tenant')->execute(['qty'=>$newQty,'total'=>$newQty*(float)$item['price'],'id'=>$line['id'],'tenant'=>$tenantId]);
            } else {
                $pdo->prepare('INSERT INTO order_items (restaurant_id,order_id,menu_item_id,item_name,quantity,unit_price,line_total) VALUES (:tenant,:order,:menu,:name,:qty,:price,:total)')
                    ->execute(['tenant'=>$tenantId,'order'=>$orderId,'menu'=>$menuId,'name'=>$item['name'],'qty'=>$qty,'price'=>$item['price'],'total'=>$qty*(float)$item['price']]);
            }
        } elseif($operation==='quantity' || $operation==='remove') {
            $itemId=filter_var($input['item_id']??null,FILTER_VALIDATE_INT);
            if(!$itemId) throw new InvalidArgumentException('Order item is invalid.');
            $lineQ=$pdo->prepare('SELECT id,quantity,unit_price FROM order_items WHERE id=:id AND order_id=:order AND restaurant_id=:tenant');
            $lineQ->execute(['id'=>$itemId,'order'=>$orderId,'tenant'=>$tenantId]); $line=$lineQ->fetch();
            if(!$line) throw new InvalidArgumentException('Order item not found.');
            $qty=$operation==='remove'?0:filter_var($input['quantity']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>99]]);
            if($qty===false || $qty===null) throw new InvalidArgumentException('Quantity must be between 1 and 99.');
            if($qty===0) $pdo->prepare('DELETE FROM order_items WHERE id=:id AND restaurant_id=:tenant')->execute(['id'=>$itemId,'tenant'=>$tenantId]);
            else $pdo->prepare('UPDATE order_items SET quantity=:qty,line_total=:total WHERE id=:id AND restaurant_id=:tenant')->execute(['qty'=>$qty,'total'=>$qty*(float)$line['unit_price'],'id'=>$itemId,'tenant'=>$tenantId]);
        } else {
            $notes=trim((string)($input['notes']??''));
            if(mb_strlen($notes)>2000) throw new InvalidArgumentException('Order notes are too long.');
            $pdo->prepare('UPDATE orders SET notes=:notes WHERE id=:id AND restaurant_id=:tenant')->execute(['notes'=>$notes,'id'=>$orderId,'tenant'=>$tenantId]);
        }
        $sum=$pdo->prepare('SELECT COALESCE(SUM(line_total),0) FROM order_items WHERE restaurant_id=:tenant AND order_id=:order');
        $sum->execute(['tenant'=>$tenantId,'order'=>$orderId]); $subtotal=round((float)$sum->fetchColumn(),2);
        if($subtotal<=0) throw new InvalidArgumentException('An order must contain at least one item. Use Void for an empty order.');
        $discount=min($subtotal,(float)$order['discount']); $tax=(float)$order['tax']; $total=round(max(0,$subtotal-$discount+$tax),2);
        $pdo->prepare('UPDATE orders SET subtotal=:subtotal,discount=:discount,total=:total WHERE id=:id AND restaurant_id=:tenant')
            ->execute(['subtotal'=>$subtotal,'discount'=>$discount,'total'=>$total,'id'=>$orderId,'tenant'=>$tenantId]);
        restora_audit($pdo,$tenantId,(int)$user['id'],'order.edited','order',$orderId,['operation'=>$operation,'total'=>$total]);
        $pdo->commit();
        restora_json(['ok'=>true,'order_id'=>$orderId,'subtotal'=>$subtotal,'total'=>$total]);
    } catch(InvalidArgumentException $e) {
        if($pdo->inTransaction()) $pdo->rollBack();
        restora_json(['ok'=>false,'error'=>$e->getMessage()],422);
    } catch(Throwable $e) {
        if($pdo->inTransaction()) $pdo->rollBack();
        error_log('Restora order edit failed: '.$e->getMessage());
        restora_json(['ok'=>false,'error'=>'Order could not be updated.'],500);
    }
}

if ($action === 'waiter-order-void' && $method === 'POST') {
    $user=restora_require_user($pdo,$tenantId,['owner','manager','waiter']);
    restora_require_csrf();
    $input=restora_body();
    $orderId=filter_var($input['order_id']??null,FILTER_VALIDATE_INT);
    if(!$orderId) restora_json(['ok'=>false,'error'=>'Order ID is invalid.'],422);
    $pdo->beginTransaction();
    try {
        $q=$pdo->prepare('SELECT id,status,payment_status,created_by FROM orders WHERE id=:id AND restaurant_id=:tenant FOR UPDATE');
        $q->execute(['id'=>$orderId,'tenant'=>$tenantId]); $order=$q->fetch();
        if(!$order) throw new InvalidArgumentException('Order not found.');
        if($user['role']==='waiter' && ((int)$order['created_by']!==(int)$user['id'] || $order['status']!=='new')) throw new InvalidArgumentException('Waiters may void only their own orders that are still new.');
        if($user['role']!=='waiter' && !in_array($order['status'],['new','accepted','preparing','ready'],true)) throw new InvalidArgumentException('This order can no longer be voided.');
        if($order['payment_status']!=='unpaid') throw new InvalidArgumentException('Orders with recorded payments cannot be voided. Ask a manager to process a refund.');
        $pay=$pdo->prepare('SELECT COUNT(*) FROM payments WHERE restaurant_id=:tenant AND order_id=:order');
        $pay->execute(['tenant'=>$tenantId,'order'=>$orderId]);
        if((int)$pay->fetchColumn()>0) throw new InvalidArgumentException('Orders with payments cannot be voided.');
        $pdo->prepare('UPDATE orders SET status="cancelled" WHERE id=:id AND restaurant_id=:tenant')->execute(['id'=>$orderId,'tenant'=>$tenantId]);
        restora_audit($pdo,$tenantId,(int)$user['id'],'order.voided','order',$orderId,['previous_status'=>$order['status']]);
        $pdo->commit();
        restora_json(['ok'=>true,'order_id'=>$orderId,'status'=>'cancelled']);
    } catch(InvalidArgumentException $e) {
        if($pdo->inTransaction()) $pdo->rollBack();
        restora_json(['ok'=>false,'error'=>$e->getMessage()],422);
    } catch(Throwable $e) {
        if($pdo->inTransaction()) $pdo->rollBack();
        error_log('Restora order void failed: '.$e->getMessage());
        restora_json(['ok'=>false,'error'=>'Order could not be voided.'],500);
    }
}

if ($action === 'waiter-orders' && $method === 'GET') {
    $user=restora_require_user($pdo,$tenantId,['owner','manager','waiter']);
    $history=(($_GET['view']??'active')==='history');
    $where=$history ? 'o.status IN ("served","cancelled")' : 'o.status IN ("new","accepted","preparing","ready")';
    $params=['tenant'=>$tenantId];
    $scope='';
    if($user['role']==='waiter') {$scope=' AND o.created_by=:user';$params['user']=(int)$user['id'];}
    $stmt=$pdo->prepare(
        'SELECT o.id,o.order_number,o.order_type,o.table_label,o.status,o.payment_status,o.total,o.notes,o.created_at,
                i.id AS item_id,i.item_name,i.quantity,i.unit_price,i.line_total
         FROM orders o LEFT JOIN order_items i ON i.restaurant_id=o.restaurant_id AND i.order_id=o.id
         WHERE o.restaurant_id=:tenant AND '.$where.$scope.'
         ORDER BY o.created_at DESC,o.id DESC LIMIT 250'
    );
    $stmt->execute($params);
    $orders=[];
    foreach($stmt->fetchAll() as $row){
        $id=(int)$row['id'];
        if(!isset($orders[$id])) $orders[$id]=[
            'id'=>$id,'order_number'=>$row['order_number'],'order_type'=>$row['order_type'],
            'table_label'=>$row['table_label'],'status'=>$row['status'],'payment_status'=>$row['payment_status'],
            'total'=>$row['total'],'notes'=>$row['notes'],'created_at'=>$row['created_at'],'items'=>[]
        ];
        if($row['item_name']!==null) $orders[$id]['items'][]=[
            'id'=>(int)$row['item_id'],'name'=>$row['item_name'],'quantity'=>$row['quantity'],'unit_price'=>$row['unit_price'],'line_total'=>$row['line_total']
        ];
    }
    restora_json(['ok'=>true,'orders'=>array_values($orders)]);
}

if ($action === 'public-menu' && $method === 'GET') {
    $stmt = $pdo->prepare(
        'SELECT c.id AS category_id, c.name AS category_name, m.id, m.name, m.description, m.price, m.image_path
         FROM menu_items m LEFT JOIN menu_categories c ON c.id=m.category_id AND c.restaurant_id=m.restaurant_id AND c.is_active=1
         WHERE m.restaurant_id=:tenant AND m.is_available=1
         ORDER BY c.sort_order,c.name,m.name'
    );
    $stmt->execute(['tenant'=>$tenantId]);
    restora_json(['ok'=>true,'restaurant'=>['name'=>$tenant['name']],'items'=>$stmt->fetchAll()]);
}

if ($action === 'qr-orders' && $method === 'POST') {
    $input = restora_body();
    if (!empty($input['website'])) restora_json(['ok'=>true,'message'=>'Order received.'],202);
    $now = time();
    $_SESSION['qr_order_attempts'] = array_values(array_filter($_SESSION['qr_order_attempts'] ?? [], static fn($t) => is_int($t) && $t > $now-60));
    if (count($_SESSION['qr_order_attempts']) >= 5) restora_json(['ok'=>false,'error'=>'Please wait a minute before placing another order.'],429);
    $items = $input['items'] ?? null;
    if (!is_array($items) || count($items)<1 || count($items)>20) restora_json(['ok'=>false,'error'=>'Please choose 1 to 20 menu items.'],422);
    $table = trim((string)($input['table_label'] ?? ''));
    $notes = trim((string)($input['notes'] ?? ''));
    if (strlen($table)>40 || strlen($notes)>300) restora_json(['ok'=>false,'error'=>'Table or note is too long.'],422);
    $quantities=[];
    foreach($items as $item) {
        if (!is_array($item)) restora_json(['ok'=>false,'error'=>'Invalid cart item.'],422);
        $id=filter_var($item['menu_item_id'] ?? null,FILTER_VALIDATE_INT);
        $qty=filter_var($item['quantity'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>20]]);
        if(!$id || !$qty) restora_json(['ok'=>false,'error'=>'Invalid item quantity.'],422);
        $quantities[$id]=($quantities[$id]??0)+$qty;
        if($quantities[$id]>20) restora_json(['ok'=>false,'error'=>'Maximum quantity per item is 20.'],422);
    }
    $_SESSION['qr_order_attempts'][]=$now;
    $ids=array_keys($quantities);
    $marks=implode(',',array_fill(0,count($ids),'?'));
    $stmt=$pdo->prepare("SELECT id,name,price FROM menu_items WHERE restaurant_id=? AND is_available=1 AND id IN ($marks)");
    $stmt->execute(array_merge([$tenantId],$ids));
    $menu=[];
    foreach($stmt->fetchAll() as $row) $menu[(int)$row['id']]=$row;
    if(count($menu)!==count($ids)) restora_json(['ok'=>false,'error'=>'A selected item is no longer available. Please refresh the menu.'],409);
    $subtotal=0.0;
    foreach($quantities as $id=>$qty) $subtotal+=(float)$menu[$id]['price']*$qty;
    $subtotal=round($subtotal,2);
    $number='R'.date('ymdHis').random_int(100,999);
    $displayKey=bin2hex(random_bytes(32));
    $pdo->beginTransaction();
    try {
        $ins=$pdo->prepare('INSERT INTO orders (restaurant_id,order_number,order_type,table_label,token_number,subtotal,total,notes,created_by,idempotency_key,display_key_hash) VALUES (:tenant,:number,"qr",:table,:token,:subtotal,:total,:notes,NULL,:idem,:hash)');
        $ins->execute(['tenant'=>$tenantId,'number'=>$number,'table'=>$table!==''?$table:null,'token'=>substr($number,1),'subtotal'=>$subtotal,'total'=>$subtotal,'notes'=>$notes,'idem'=>bin2hex(random_bytes(16)),'hash'=>hash('sha256',$displayKey)]);
        $orderId=(int)$pdo->lastInsertId();
        $line=$pdo->prepare('INSERT INTO order_items (restaurant_id,order_id,menu_item_id,item_name,quantity,unit_price,line_total) VALUES (:tenant,:order,:menu,:name,:qty,:price,:line)');
        foreach($quantities as $id=>$qty) {
            $price=(float)$menu[$id]['price'];
            $line->execute(['tenant'=>$tenantId,'order'=>$orderId,'menu'=>$id,'name'=>$menu[$id]['name'],'qty'=>$qty,'price'=>$price,'line'=>$price*$qty]);
        }
        $pdo->commit();
        restora_json(['ok'=>true,'order'=>['order_number'=>$number,'token_number'=>substr($number,1),'total'=>$subtotal],'display_key'=>$displayKey],201);
    } catch(Throwable $e) {
        if($pdo->inTransaction()) $pdo->rollBack();
        error_log('Restora QR order failed: '.$e->getMessage());
        restora_json(['ok'=>false,'error'=>'Order could not be submitted. Please try again.'],500);
    }
}

if ($action === 'public-order-status' && $method === 'GET') {
    $key = strtolower(trim((string)($_GET['key'] ?? '')));
    if (!preg_match('/^[a-f0-9]{64}$/', $key)) restora_json(['ok' => false, 'error' => 'Display link is invalid.'], 404);
    $stmt = $pdo->prepare('SELECT token_number,status,table_label FROM orders WHERE restaurant_id=:tenant AND display_key_hash=:key AND created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR) LIMIT 1');
    $stmt->execute(['tenant'=>$tenantId,'key'=>hash('sha256',$key)]);
    $order=$stmt->fetch();
    if (!$order) restora_json(['ok'=>false,'error'=>'Order display link not found or expired.'],404);
    restora_json(['ok'=>true,'order'=>$order]);
}

if ($action === 'kitchen' && $method === 'GET') {
    restora_require_user($pdo, $tenantId, ['owner','manager','kitchen']);
    $stmt = $pdo->prepare(
        'SELECT o.id,o.order_number,o.order_type,o.table_label,o.token_number,o.status,o.created_at,o.notes AS order_notes,
                i.item_name,i.quantity,i.notes AS item_notes
         FROM orders o INNER JOIN order_items i ON i.restaurant_id=o.restaurant_id AND i.order_id=o.id
         WHERE o.restaurant_id=:tenant AND o.status IN ("new","accepted","preparing","ready")
         ORDER BY o.created_at ASC'
    );
    $stmt->execute(['tenant'=>$tenantId]);
    restora_json(['ok'=>true,'tickets'=>$stmt->fetchAll()]);
}

if ($action === 'kitchen-status' && $method === 'POST') {
    $user = restora_require_user($pdo, $tenantId, ['owner','manager','kitchen']);
    restora_require_csrf();
    $input = restora_body();
    $id = filter_var($input['order_id'] ?? null, FILTER_VALIDATE_INT);
    $next = (string)($input['status'] ?? '');
    $transitions = ['new'=>['accepted'],'accepted'=>['preparing'],'preparing'=>['ready'],'ready'=>['served']];
    if (!$id || !isset($transitions[$input['from'] ?? '']) || !in_array($next,$transitions[$input['from']],true)) {
        restora_json(['ok'=>false,'error'=>'Invalid kitchen status transition.'],422);
    }
    $stmt = $pdo->prepare('UPDATE orders SET status=:next WHERE id=:id AND restaurant_id=:tenant AND status=:current');
    $stmt->execute(['next'=>$next,'id'=>$id,'tenant'=>$tenantId,'current'=>$input['from']]);
    if ($stmt->rowCount() !== 1) restora_json(['ok'=>false,'error'=>'Order state changed or order not found.'],409);
    restora_audit($pdo,$tenantId,(int)$user['id'],'order.status_changed','order',(int)$id,['status'=>$next]);
    restora_json(['ok'=>true,'order_id'=>(int)$id,'status'=>$next]);
}



if ($action === 'payments' && $method === 'POST') {
    $user = restora_require_user($pdo, $tenantId, ['owner','manager','cashier']);
    restora_require_csrf();
    $input = restora_body();
    $orderId = filter_var($input['order_id'] ?? null, FILTER_VALIDATE_INT);
    $amount = filter_var($input['amount'] ?? null, FILTER_VALIDATE_FLOAT);
    $methodName = (string)($input['method'] ?? 'cash');
    $reference = trim((string)($input['reference'] ?? ''));
    $idempotency = strtolower(trim((string)($input['idempotency_key'] ?? '')));
    if (!$orderId || $amount === false || !is_finite((float)$amount) || $amount <= 0 || $amount > 1000000000 ||
        !in_array($methodName, ['cash','card','mobile_banking','other'], true) ||
        mb_strlen($reference) > 120 || !preg_match('/^[a-f0-9-]{36}$/', $idempotency)) {
        restora_json(['ok'=>false,'error'=>'Invalid payment details or missing idempotency key.'],422);
    }

    $pdo->beginTransaction();
    try {
        $orderStmt = $pdo->prepare('SELECT id,total,status,payment_status FROM orders WHERE id=:id AND restaurant_id=:tenant FOR UPDATE');
        $orderStmt->execute(['id'=>$orderId,'tenant'=>$tenantId]);
        $order = $orderStmt->fetch();
        if (!$order || $order['status'] === 'cancelled' || $order['payment_status'] === 'refunded') {
            throw new InvalidArgumentException('Order not found or not payable.');
        }

        $duplicate = $pdo->prepare('SELECT id,amount FROM payments WHERE restaurant_id=:tenant AND order_id=:order AND idempotency_key=:key');
        $duplicate->execute(['tenant'=>$tenantId,'order'=>$orderId,'key'=>$idempotency]);
        $existing = $duplicate->fetch();
        if ($existing) {
            $sum = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM payments WHERE restaurant_id=:tenant AND order_id=:order');
            $sum->execute(['tenant'=>$tenantId,'order'=>$orderId]);
            $paid = (float)$sum->fetchColumn();
            $pdo->commit();
            restora_json(['ok'=>true,'duplicate'=>true,'payment_id'=>(int)$existing['id'],'paid'=>$paid,'due'=>max(0,(float)$order['total']-$paid)]);
        }

        $sum = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM payments WHERE restaurant_id=:tenant AND order_id=:order');
        $sum->execute(['tenant'=>$tenantId,'order'=>$orderId]);
        $paidBefore = (float)$sum->fetchColumn();
        $dueBefore = max(0, round((float)$order['total'] - $paidBefore, 2));
        $amount = round((float)$amount, 2);
        if ($amount <= 0 || $amount > $dueBefore + 0.00001) {
            throw new InvalidArgumentException('Payment exceeds the remaining balance.');
        }

        $insert = $pdo->prepare('INSERT INTO payments (restaurant_id,order_id,method,amount,reference,idempotency_key,received_by) VALUES (:tenant,:order,:method,:amount,:reference,:key,:user)');
        $insert->execute(['tenant'=>$tenantId,'order'=>$orderId,'method'=>$methodName,'amount'=>$amount,'reference'=>$reference!==''?$reference:null,'key'=>$idempotency,'user'=>(int)$user['id']]);
        $paymentId = (int)$pdo->lastInsertId();
        $paidAfter = round($paidBefore + $amount, 2);
        $dueAfter = max(0, round((float)$order['total'] - $paidAfter, 2));
        $paymentStatus = $dueAfter <= 0.00001 ? 'paid' : 'partial';
        $update = $pdo->prepare('UPDATE orders SET payment_status=:status WHERE id=:id AND restaurant_id=:tenant');
        $update->execute(['status'=>$paymentStatus,'id'=>$orderId,'tenant'=>$tenantId]);
        restora_audit($pdo,$tenantId,(int)$user['id'],'payment.received','payment',$paymentId,['order_id'=>$orderId,'amount'=>$amount,'method'=>$methodName,'due'=>$dueAfter]);
        $pdo->commit();
        restora_json(['ok'=>true,'payment_id'=>$paymentId,'paid'=>$paidAfter,'due'=>$dueAfter,'payment_status'=>$paymentStatus],201);
    } catch (InvalidArgumentException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        restora_json(['ok'=>false,'error'=>$e->getMessage()],422);
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($e->getCode() === '23000') {
            restora_json(['ok'=>false,'error'=>'Duplicate payment request. Please refresh the order balance.'],409);
        }
        error_log('Restora payment failed: '.$e->getMessage());
        restora_json(['ok'=>false,'error'=>'Payment could not be recorded.'],500);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Restora payment failed: '.$e->getMessage());
        restora_json(['ok'=>false,'error'=>'Payment could not be recorded.'],500);
    }
}

if ($action === 'owner-summary' && $method === 'GET') {
    $user = restora_require_user($pdo, $tenantId, ['owner','manager']);
    $today = $pdo->prepare(
        'SELECT
                SUM(CASE WHEN status <> "cancelled" THEN 1 ELSE 0 END) AS order_count,
                COALESCE(SUM(CASE WHEN status <> "cancelled" THEN total ELSE 0 END),0) AS gross_sales,
                COALESCE(SUM(CASE WHEN status <> "cancelled" THEN
                    GREATEST(total - COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.restaurant_id=orders.restaurant_id AND p.order_id=orders.id),0),0)
                    ELSE 0 END),0) AS outstanding,
                COALESCE(SUM(CASE WHEN status <> "cancelled" THEN
                    COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.restaurant_id=orders.restaurant_id AND p.order_id=orders.id),0)
                    ELSE 0 END),0) AS collected
         FROM orders WHERE restaurant_id=:tenant AND DATE(created_at)=CURDATE()'
    );
    $today->execute(['tenant'=>$tenantId]);
    $daily = $pdo->prepare(
        'SELECT DATE(created_at) AS day,
                COUNT(*) AS order_count,
                COALESCE(SUM(CASE WHEN status <> "cancelled" THEN total ELSE 0 END),0) AS sales
         FROM orders WHERE restaurant_id=:tenant AND created_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
         GROUP BY DATE(created_at) ORDER BY day'
    );
    $daily->execute(['tenant'=>$tenantId]);
    $popular = $pdo->prepare(
        'SELECT i.item_name, SUM(i.quantity) AS quantity, SUM(i.line_total) AS sales
         FROM order_items i INNER JOIN orders o ON o.id=i.order_id AND o.restaurant_id=i.restaurant_id
         WHERE i.restaurant_id=:tenant AND o.status <> "cancelled" AND o.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
         GROUP BY i.item_name ORDER BY quantity DESC LIMIT 5'
    );
    $popular->execute(['tenant'=>$tenantId]);
    $recent = $pdo->prepare(
        'SELECT order_number, order_type, table_label, status, payment_status, total, created_at
         FROM orders WHERE restaurant_id=:tenant ORDER BY created_at DESC LIMIT 8'
    );
    $recent->execute(['tenant'=>$tenantId]);
    restora_json(['ok'=>true,'today'=>$today->fetch(),'daily'=>$daily->fetchAll(),'popular'=>$popular->fetchAll(),'recent'=>$recent->fetchAll()]);
}


if ($action === 'inventory' && $method === 'GET') {
    restora_require_user($pdo, $tenantId, ['owner','manager']);
    $stmt = $pdo->prepare(
        'SELECT i.id,i.name,i.unit,i.current_stock,i.low_stock_level,
                CASE WHEN i.current_stock <= i.low_stock_level THEN 1 ELSE 0 END AS is_low,
                COALESCE(SUM(CASE WHEN m.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) AND m.movement_type="purchase" THEN m.quantity ELSE 0 END),0) AS purchased_30d
         FROM inventory_items i LEFT JOIN stock_movements m ON m.inventory_item_id=i.id AND m.restaurant_id=i.restaurant_id
         WHERE i.restaurant_id=:tenant AND i.is_active=1
         GROUP BY i.id,i.name,i.unit,i.current_stock,i.low_stock_level
         ORDER BY is_low DESC,i.name'
    );
    $stmt->execute(['tenant'=>$tenantId]);
    restora_json(['ok'=>true,'items'=>$stmt->fetchAll()]);
}

if ($action === 'inventory-items' && $method === 'POST') {
    $user = restora_require_user($pdo, $tenantId, ['owner','manager']);
    restora_require_csrf();
    $input = restora_body();
    $name = trim((string)($input['name'] ?? ''));
    $unit = trim((string)($input['unit'] ?? 'pcs'));
    $opening = filter_var($input['opening_stock'] ?? 0, FILTER_VALIDATE_FLOAT);
    $low = filter_var($input['low_stock_level'] ?? 0, FILTER_VALIDATE_FLOAT);
    if ($name==='' || mb_strlen($name)>160 || $unit==='' || mb_strlen($unit)>32 || $opening===false || $low===false || $opening<0 || $low<0 || $opening>100000000 || $low>100000000) {
        restora_json(['ok'=>false,'error'=>'Please enter valid item, unit and stock values.'],422);
    }
    $pdo->beginTransaction();
    try {
        $stmt=$pdo->prepare('INSERT INTO inventory_items (restaurant_id,name,unit,current_stock,low_stock_level) VALUES (:tenant,:name,:unit,:stock,:low)');
        $stmt->execute(['tenant'=>$tenantId,'name'=>$name,'unit'=>$unit,'stock'=>$opening,'low'=>$low]);
        $id=(int)$pdo->lastInsertId();
        if($opening>0) {
            $move=$pdo->prepare('INSERT INTO stock_movements (restaurant_id,inventory_item_id,movement_type,quantity,note,created_by) VALUES (:tenant,:item,"opening",:qty,"Opening balance",:user)');
            $move->execute(['tenant'=>$tenantId,'item'=>$id,'qty'=>$opening,'user'=>$user['id']]);
        }
        restora_audit($pdo,$tenantId,(int)$user['id'],'inventory.item_created','inventory_item',$id);
        $pdo->commit();
        restora_json(['ok'=>true,'id'=>$id],201);
    } catch(Throwable $e) {
        if($pdo->inTransaction()) $pdo->rollBack();
        error_log('Restora inventory create failed: '.$e->getMessage());
        restora_json(['ok'=>false,'error'=>'Inventory item could not be saved.'],500);
    }
}

if ($action === 'stock-movement' && $method === 'POST') {
    $user = restora_require_user($pdo, $tenantId, ['owner','manager']);
    restora_require_csrf();
    $input = restora_body();
    $id=filter_var($input['item_id'] ?? null,FILTER_VALIDATE_INT);
    $qty=filter_var($input['quantity'] ?? null,FILTER_VALIDATE_FLOAT);
    $type=(string)($input['movement_type'] ?? '');
    $note=trim((string)($input['note'] ?? ''));
    if(!$id || $qty===false || $qty<=0 || $qty>100000000 || !in_array($type,['purchase','adjustment','waste'],true) || mb_strlen($note)>300) {
        restora_json(['ok'=>false,'error'=>'Invalid stock movement details.'],422);
    }
    $pdo->beginTransaction();
    try {
        $lock=$pdo->prepare('SELECT current_stock FROM inventory_items WHERE id=:id AND restaurant_id=:tenant AND is_active=1 FOR UPDATE');
        $lock->execute(['id'=>$id,'tenant'=>$tenantId]);
        $item=$lock->fetch();
        if(!$item) throw new InvalidArgumentException('Inventory item not found.');
        $delta=$type==='waste'?-abs((float)$qty):($type==='purchase'?abs((float)$qty):(float)$qty);
        $next=(float)$item['current_stock']+$delta;
        if($next<0) throw new InvalidArgumentException('Stock cannot become negative.');
        $update=$pdo->prepare('UPDATE inventory_items SET current_stock=:stock WHERE id=:id AND restaurant_id=:tenant');
        $update->execute(['stock'=>$next,'id'=>$id,'tenant'=>$tenantId]);
        $move=$pdo->prepare('INSERT INTO stock_movements (restaurant_id,inventory_item_id,movement_type,quantity,note,created_by) VALUES (:tenant,:item,:type,:qty,:note,:user)');
        $move->execute(['tenant'=>$tenantId,'item'=>$id,'type'=>$type,'qty'=>abs((float)$qty),'note'=>$note!==''?$note:null,'user'=>$user['id']]);
        restora_audit($pdo,$tenantId,(int)$user['id'],'inventory.stock_'.$type,'inventory_item',$id,['quantity'=>$qty,'new_stock'=>$next,'note'=>$note]);
        $pdo->commit();
        restora_json(['ok'=>true,'current_stock'=>$next]);
    } catch(InvalidArgumentException $e) {
        if($pdo->inTransaction()) $pdo->rollBack();
        restora_json(['ok'=>false,'error'=>$e->getMessage()],422);
    } catch(Throwable $e) {
        if($pdo->inTransaction()) $pdo->rollBack();
        error_log('Restora stock movement failed: '.$e->getMessage());
        restora_json(['ok'=>false,'error'=>'Stock could not be updated.'],500);
    }
}

restora_json(['ok'=>false,'error'=>'API endpoint not found.'],404);
