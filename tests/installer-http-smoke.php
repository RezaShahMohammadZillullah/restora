<?php
declare(strict_types=1);
$dsn=getenv('RESTORA_TEST_DSN') ?: '';
$user=getenv('RESTORA_TEST_DB_USER') ?: 'root';
$pass=getenv('RESTORA_TEST_DB_PASS') ?: '';
if ($dsn==='') throw new RuntimeException('RESTORA_TEST_DSN is required.');
$base=new PDO($dsn,$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db='restora_install_test';
$base->exec("DROP DATABASE IF EXISTS `$db`");
$base->exec("CREATE DATABASE `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$root=dirname(__DIR__);
$private=$root.'/private';
$config=$private.'/config.php';
if (is_file($config)) throw new RuntimeException('Refusing to overwrite an existing private config.');
$port=random_int(18000,28000);
$cmd=[PHP_BINARY,'-S',"127.0.0.1:$port",'-t',$root.'/public',$root.'/public/index.php'];
$process=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,$root);
if (!is_resource($process)) throw new RuntimeException('Could not start PHP test server.');
try {
  $url="http://127.0.0.1:$port/install.php";
  $headers="Host: install.test\r\n";
  $html='';
  for($i=0;$i<40;$i++){
    $ctx=stream_context_create(['http'=>['method'=>'GET','header'=>$headers,'ignore_errors'=>true,'timeout'=>1]]);
    $html=@file_get_contents($url,false,$ctx);
    if($html!==false && isset($http_response_header)) break;
    usleep(100000);
  }
  if(!is_string($html) || !preg_match('/name="csrf" value="([a-f0-9]+)"/',$html,$m)) throw new RuntimeException('Installer form did not load or CSRF token missing.');
  $cookie='';
  foreach($http_response_header as $h) if(stripos($h,'Set-Cookie:')===0) $cookie=trim(explode(';',substr($h,11))[0]);
  $form=http_build_query(['csrf'=>$m[1],'db_host'=>'127.0.0.1','db_name'=>$db,'db_user'=>$user,'db_pass'=>$pass,'platform_name'=>'Test Platform Admin','platform_email'=>'admin@platform.test','platform_password'=>'platform-admin-password-123','restaurant'=>'Install Test Cafe','owner'=>'Test Owner','email'=>'owner@install.test','password'=>'test-password-long-123']);
  $ctx=stream_context_create(['http'=>['method'=>'POST','header'=>$headers."Content-Type: application/x-www-form-urlencoded\r\nCookie: $cookie\r\n",'content'=>$form,'ignore_errors'=>true,'timeout'=>10]]);
  $response=file_get_contents($url,false,$ctx);
  if(!is_string($response) || !str_contains($response,'Master Server installed')) throw new RuntimeException('Installer POST failed: '.(string)$response);
  if(!is_file($config)) throw new RuntimeException('Installer did not create private config.');
  $check=new PDO("mysql:host=127.0.0.1;dbname=$db;charset=utf8mb4",$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
  if((int)$check->query('SELECT COUNT(*) FROM restaurants')->fetchColumn()!==1) throw new RuntimeException('Restaurant seed missing.');
  if((int)$check->query('SELECT COUNT(*) FROM users WHERE role="owner"')->fetchColumn()!==1) throw new RuntimeException('Owner seed missing.');
  if((int)$check->query('SELECT COUNT(*) FROM platform_admins')->fetchColumn()!==1) throw new RuntimeException('Platform administrator seed missing.');
  if((int)$check->query('SELECT COUNT(*) FROM restaurant_domains WHERE domain="install.test"')->fetchColumn()!==1) throw new RuntimeException('Host mapping missing.');
  $ctx=stream_context_create(['http'=>['method'=>'GET','header'=>$headers,'ignore_errors'=>true,'timeout'=>5]]);
  $health=file_get_contents("http://127.0.0.1:$port/health",false,$ctx);
  if(!is_string($health) || !str_contains($health,'"ok":true')) throw new RuntimeException('Installed app health check failed: '.(string)$health);
  echo "Installer HTTP integration test passed.\n";
} finally {
  proc_terminate($process);
  proc_close($process);
  @unlink($config);
  @rmdir($private.'/storage');
  @rmdir($private);
  $base->exec("DROP DATABASE IF EXISTS `$db`");
}
