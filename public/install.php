<?php
declare(strict_types=1);
session_name('restora_install');
session_set_cookie_params(['httponly'=>true,'samesite'=>'Strict','secure'=>!empty($_SERVER['HTTPS']),'path'=>'/']);
session_start();
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
$root = dirname(__DIR__);
$private = $root . '/private';
$configFile = $private . '/config.php';
function esc(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function stop_install(string $message): never { http_response_code(400); $GLOBALS['error']=$message; }
if (is_file($configFile)) { http_response_code(409); exit('Restora is already configured. Remove this installer file.'); }
if (empty($_SESSION['install_csrf'])) $_SESSION['install_csrf']=bin2hex(random_bytes(32));
$error='';
$done=false;
if ($_SERVER['REQUEST_METHOD']==='POST') {
  try {
    if (!hash_equals((string)$_SESSION['install_csrf'], (string)($_POST['csrf']??''))) throw new RuntimeException('Security token expired. Reload and retry.');
    $host=strtolower(trim((string)($_SERVER['HTTP_HOST']??'')));
    $host=preg_replace('/:\\d+$/','',$host);
    if (!$host || !preg_match('/^(?=.{1,253}$)[a-z0-9.-]+$/',$host) || str_contains($host,'..')) throw new RuntimeException('Invalid subdomain host.');
    $restaurantDomain=strtolower(trim((string)($_POST['restaurant_domain']??$host)));
    if (!preg_match('/^(?=.{1,253}$)[a-z0-9.-]+$/',$restaurantDomain) || filter_var($restaurantDomain,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)===false || str_contains($restaurantDomain,'..')) throw new RuntimeException('Enter a valid first restaurant subdomain.');
    $dbHost=trim((string)($_POST['db_host']??'localhost'));
    $dbName=trim((string)($_POST['db_name']??''));
    $dbUser=trim((string)($_POST['db_user']??''));
    $dbPass=(string)($_POST['db_pass']??'');
    $platformName=trim((string)($_POST['platform_name']??''));
    $platformEmail=strtolower(trim((string)($_POST['platform_email']??'')));
    $platformPassword=(string)($_POST['platform_password']??'');
    $restaurant=trim((string)($_POST['restaurant']??''));
    $owner=trim((string)($_POST['owner']??''));
    $email=strtolower(trim((string)($_POST['email']??'')));
    $password=(string)($_POST['password']??'');
    if (!$dbHost || !preg_match('/^[A-Za-z0-9_]+$/',$dbName) || !preg_match('/^[A-Za-z0-9_]+$/',$dbUser)) throw new RuntimeException('Database name/user may contain only letters, numbers and underscores.');
    if (strlen($platformName)<2 || strlen($platformName)>160 || !filter_var($platformEmail,FILTER_VALIDATE_EMAIL) || strlen($platformPassword)<14 || strlen($restaurant)<2 || strlen($restaurant)>160 || strlen($owner)<2 || strlen($owner)>160 || !filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($password)<12) throw new RuntimeException('Enter valid platform administrator and restaurant owner details. Platform admin password must be at least 14 characters; owner password at least 12.');
    $pdo=new PDO('mysql:host='.$dbHost.';dbname='.$dbName.';charset=utf8mb4',$dbUser,$dbPass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    $existing=(int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()")->fetchColumn();
    if ($existing>0) throw new RuntimeException('The selected database is not empty. Create a fresh database before installing.');
    $apply=function(string $path) use ($pdo): void {
      $sql=file_get_contents($path);
      if ($sql===false) throw new RuntimeException('Cannot read required SQL file: '.basename($path));
      $sql=preg_replace('/^\\s*--.*$/m','',$sql);
      foreach (preg_split('/;\\s*(?:\\r?\\n|$)/',$sql) as $statement) { $statement=trim($statement); if ($statement!=='') $pdo->exec($statement); }
    };
    $apply($root.'/database/schema.sql');
    $apply($root.'/database/tenant-integrity.sql');
    $slug=strtolower(trim(preg_replace('/[^a-z0-9]+/i','-',$restaurant),'-'));
    if ($slug==='') $slug='restaurant';
    $slug=substr($slug,0,70).'-'.substr(bin2hex(random_bytes(3)),0,6);
    $pdo->beginTransaction();
    $pdo->prepare("INSERT INTO platform_admins(full_name,email,password_hash,status) VALUES(?,?,?,'active')")->execute([$platformName,$platformEmail,password_hash($platformPassword,PASSWORD_DEFAULT)]);
    $q=$pdo->prepare("INSERT INTO restaurants(name,slug,status) VALUES(?,?, 'active')");
    $q->execute([$restaurant,$slug]); $tenant=(int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO restaurant_domains(restaurant_id,domain,is_primary) VALUES(?,?,1)')->execute([$tenant,$restaurantDomain]);
    $pdo->prepare("INSERT INTO users(restaurant_id,full_name,email,password_hash,role,status) VALUES(?,?,?,?, 'owner','active')")->execute([$tenant,$owner,$email,password_hash($password,PASSWORD_DEFAULT)]);
    $pdo->commit();
    if (!is_dir($private) && !mkdir($private,0700,true) && !is_dir($private)) throw new RuntimeException('Cannot create private directory outside public web root.');
    $storage=$private.'/storage';
    if (!is_dir($storage) && !mkdir($storage,0700,true) && !is_dir($storage)) throw new RuntimeException('Cannot create private storage directory.');
    $cfg="<?php\ndeclare(strict_types=1);\nreturn ".var_export(['app_env'=>'production','app_key'=>bin2hex(random_bytes(32)),'db'=>['host'=>$dbHost,'port'=>3306,'name'=>$dbName,'user'=>$dbUser,'pass'=>$dbPass,'charset'=>'utf8mb4'],'storage_path'=>$storage],true).";\n";
    $tmp=$configFile.'.tmp';
    if (file_put_contents($tmp,$cfg,LOCK_EX)===false || !rename($tmp,$configFile)) throw new RuntimeException('Database created, but private config could not be written. Check folder permissions before retrying.');
    @chmod($configFile,0600);
    $done=true;
    @unlink(__FILE__);
  } catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    $error=$e->getMessage();
  }
}
?><!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Restora Setup</title><style>body{font:16px system-ui;background:#f3f6f5;margin:0;padding:24px;color:#172b25}.wrap{max-width:620px;margin:5vh auto;background:white;padding:28px;border-radius:16px;box-shadow:0 8px 32px #16382b18}label{display:block;font-weight:600;margin:14px 0 5px}input{width:100%;box-sizing:border-box;padding:11px;border:1px solid #bdcbc5;border-radius:8px;font:inherit}button{margin-top:22px;padding:12px 18px;background:#08734e;color:white;border:0;border-radius:8px;font-weight:700}small{color:#52665d}.err{background:#fff0ed;padding:12px;border-radius:8px;color:#922}.ok{background:#e9f8ef;padding:14px;border-radius:8px}</style><div class="wrap"><h1>Restora setup</h1><?php if($done): ?><div class="ok">Master Server installed. Open /master.html on the Master Server host and sign in with the platform administrator credentials. The first restaurant owner signs in on the restaurant subdomain you entered. The installer has removed itself. Keep the private config and storage directories outside public_html.</div><?php else: ?><?php if($error!==''): ?><p class="err"><?=esc($error)?></p><?php endif; ?><p><small>Use a new, empty MySQL database. This setup creates the Master Server administrator and the first restaurant workspace.</small></p><form method="post"><input type="hidden" name="csrf" value="<?=esc($_SESSION['install_csrf'])?>"><h3>Database</h3><label>Database host</label><input name="db_host" value="localhost" required><label>Database name</label><input name="db_name" required><label>Database username</label><input name="db_user" required><label>Database password</label><input type="password" name="db_pass" autocomplete="new-password"><h3>Master Server administrator</h3><label>Administrator full name</label><input name="platform_name" required><label>Administrator email</label><input type="email" name="platform_email" required><label>Administrator password (minimum 14 characters)</label><input type="password" name="platform_password" minlength="14" autocomplete="new-password" required><h3>First restaurant workspace</h3><label>First restaurant subdomain (create it in cPanel first)</label><input name="restaurant_domain" value="<?=esc($host)?>" required><label>Restaurant name</label><input name="restaurant" required><h3>First restaurant owner</h3><label>Restaurant name</label><input name="restaurant" required><label>Owner full name</label><input name="owner" required><label>Owner email</label><input type="email" name="email" required><label>Owner password (minimum 12 characters)</label><input type="password" name="password" minlength="12" autocomplete="new-password" required><button type="submit">Install Restora</button></form><?php endif; ?></div></html>
