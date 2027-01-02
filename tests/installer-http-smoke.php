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
$cmd=[PHP_BINARY,'-S',"127.0.0.1:$port",'-t',$root.'/public',$root.'/tests/router.php'];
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
  $form=http_build_query(['csrf'=>$m[1],'db_host'=>'127.0.0.1','db_name'=>$db,'db_user'=>$user,'db_pass'=>$pass,'platform_name'=>'Test Platform Admin','platform_email'=>'admin@platform.test','platform_password'=>'platform-admin-password-123','restaurant_domain'=>'first.install.test','restaurant'=>'Install Test Cafe','owner'=>'Test Owner','email'=>'owner@install.test','password'=>'test-password-long-123']);
  $ctx=stream_context_create(['http'=>['method'=>'POST','header'=>$headers."Content-Type: application/x-www-form-urlencoded\r\nCookie: $cookie\r\n",'content'=>$form,'ignore_errors'=>true,'timeout'=>10]]);
  $response=file_get_contents($url,false,$ctx);
  if(!is_string($response) || !str_contains($response,'Master Server installed')) throw new RuntimeException('Installer POST failed: '.(string)$response);
  if(!is_file($config)) throw new RuntimeException('Installer did not create private config.');
  $check=new PDO("mysql:host=127.0.0.1;dbname=$db;charset=utf8mb4",$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
  if((int)$check->query('SELECT COUNT(*) FROM restaurants')->fetchColumn()!==1) throw new RuntimeException('Restaurant seed missing.');
  if((int)$check->query('SELECT COUNT(*) FROM users WHERE role="owner"')->fetchColumn()!==1) throw new RuntimeException('Owner seed missing.');
  if((int)$check->query('SELECT COUNT(*) FROM platform_admins')->fetchColumn()!==1) throw new RuntimeException('Platform administrator seed missing.');
  if((int)$check->query('SELECT COUNT(*) FROM restaurant_domains WHERE domain="first.install.test"')->fetchColumn()!==1) throw new RuntimeException('Host mapping missing.');
  $ctx=stream_context_create(['http'=>['method'=>'GET','header'=>$headers,'ignore_errors'=>true,'timeout'=>5]]);
  $health=file_get_contents("http://127.0.0.1:$port/health",false,$ctx);
  if(!is_string($health) || !str_contains($health,'"ok":true')) throw new RuntimeException('Installed app health check failed: '.(string)$health);
  $firstTenantCtx=stream_context_create(['http'=>['method'=>'GET','header'=>"X-Test-Host: first.install.test\r\n",'ignore_errors'=>true,'timeout'=>5]]);
  $firstTenantMenu=file_get_contents("http://127.0.0.1:$port/api/public-menu",false,$firstTenantCtx);
  if(!is_string($firstTenantMenu) || !str_contains($firstTenantMenu,'Install Test Cafe')) throw new RuntimeException('First restaurant subdomain mapping failed: '.(string)$firstTenantMenu);

  $apiCall=function(string $path,string $method='GET',?array $body=null,string $sessionCookie='',string $csrf='',string $host='master.test') use ($port): array {
    $headers="X-Test-Host: $host\r\n";
    if($method!=='GET') $headers.="Content-Type: application/json\r\nX-CSRF-Token: $csrf\r\n";
    if($sessionCookie!=='') $headers.="Cookie: $sessionCookie\r\n";
    $options=['http'=>['method'=>$method,'header'=>$headers,'ignore_errors'=>true,'timeout'=>5]];
    if($body!==null) $options['http']['content']=json_encode($body);
    $ctx=stream_context_create($options);
    $response=file_get_contents("http://127.0.0.1:$port/api/$path",false,$ctx);
    $cookie=$sessionCookie;
    foreach(($http_response_header??[]) as $header) if(stripos($header,'Set-Cookie:')===0) $cookie=trim(explode(';',substr($header,11))[0]);
    return [is_string($response)?json_decode($response,true):null,$cookie,$response];
  };
  $masterHomeCtx=stream_context_create(['http'=>['method'=>'GET','header'=>"X-Test-Host: master.test\r\n",'ignore_errors'=>true,'timeout'=>5]]);
  $masterHome=file_get_contents("http://127.0.0.1:$port/",false,$masterHomeCtx);
  if(!is_string($masterHome) || !str_contains($masterHome,'Restora Master Server')) throw new RuntimeException('Master Server root page did not load.');
  [$csrfData,$masterCookie]=$apiCall('master-csrf');
  if(empty($csrfData['csrf_token']) || !str_starts_with($masterCookie,'restora_master_session=')) throw new RuntimeException('Master API CSRF/session cookie isolation failed.');
  [$loginData,$masterCookie,$raw]=$apiCall('master-login','POST',['email'=>'admin@platform.test','password'=>'platform-admin-password-123'],$masterCookie,$csrfData['csrf_token']);
  if(empty($loginData['ok']) || empty($loginData['csrf_token']) || $masterCookie==='') throw new RuntimeException('Master administrator login failed: '.(string)$raw);
  $masterCsrf=$loginData['csrf_token'];
  [$listData,$masterCookie]=$apiCall('master-restaurants','GET',null,$masterCookie);
  if(empty($listData['ok']) || count($listData['restaurants']??[])!==1) throw new RuntimeException('Master restaurant list failed.');
  [$created,$masterCookie,$raw]=$apiCall('master-restaurants','POST',[
    'name'=>'Second Test Cafe','domain'=>'second.install.test','owner_name'=>'Second Owner',
    'owner_email'=>'owner@second.install.test','owner_password'=>'second-owner-password-123'
  ],$masterCookie,$masterCsrf);
  if(empty($created['ok']) || ($created['restaurant']['domain']??'')!=='second.install.test') throw new RuntimeException('Master Server could not create a restaurant: '.(string)$raw);
  [$tenantMenu,$tenantCookie,$tenantRaw]=$apiCall('public-menu','GET',null,'','','second.install.test');
  if(empty($tenantMenu['ok']) || ($tenantMenu['restaurant']['name']??'')!=='Second Test Cafe') throw new RuntimeException('Exact subdomain tenant resolution failed: '.(string)$tenantRaw);
  [$statusData,$masterCookie,$raw]=$apiCall('master-restaurant-status','POST',[
    'restaurant_id'=>(int)$created['restaurant']['id'],'status'=>'suspended'
  ],$masterCookie,$masterCsrf);
  if(empty($statusData['ok'])) throw new RuntimeException('Master Server could not suspend a restaurant: '.(string)$raw);
  [$suspendedMenu,$tenantCookie,$tenantRaw]=$apiCall('public-menu','GET',null,'','','second.install.test');
  if(!empty($suspendedMenu['ok'])) throw new RuntimeException('Suspended tenant remained publicly accessible.');
  if((int)$check->query('SELECT COUNT(*) FROM restaurants')->fetchColumn()!==2) throw new RuntimeException('Master Server restaurant provisioning count mismatch.');

  echo "Installer and Master Server HTTP integration test passed.\n";
} finally {
  proc_terminate($process);
  proc_close($process);
  @unlink($config);
  @rmdir($private.'/storage');
  @rmdir($private);
  $base->exec("DROP DATABASE IF EXISTS `$db`");
}
