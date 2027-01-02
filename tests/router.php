<?php
declare(strict_types=1);
$public=dirname(__DIR__).'/public';
if(!empty($_SERVER['HTTP_X_TEST_HOST'])) $_SERVER['HTTP_HOST']=(string)$_SERVER['HTTP_X_TEST_HOST'];
$path=parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH)?:'/';
if($path!=='/' && is_file($public.$path)){
    if(str_ends_with($path,'.php')) { require $public.$path; return true; }
    return false;
}
require $public.'/index.php';
