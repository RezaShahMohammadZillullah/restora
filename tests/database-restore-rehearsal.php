<?php
declare(strict_types=1);
$dsn=getenv('RESTORA_TEST_DSN') ?: '';
$user=getenv('RESTORA_TEST_DB_USER') ?: 'root';
$pass=getenv('RESTORA_TEST_DB_PASS') ?: '';
if($dsn==='') throw new RuntimeException('RESTORA_TEST_DSN is required.');
$source=new PDO($dsn,$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db='restora_restore_test';
$source->exec("DROP DATABASE IF EXISTS $db");
$source->exec("CREATE DATABASE $db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$targetDsn=preg_replace('/dbname=[^;]+/','dbname='.$db,$dsn);
$target=new PDO($targetDsn,$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
try{
  $tables=$source->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
  if(!$tables) throw new RuntimeException('Source database has no tables to back up.');
  $priority=['restaurants','restaurant_domains','users','menu_categories','menu_items','orders','order_items','payments','audit_logs','inventory_items','stock_movements','restaurant_tables'];
  usort($tables,fn($a,$b)=>(array_search($a,$priority,true)===false?999:array_search($a,$priority,true))<=>(array_search($b,$priority,true)===false?999:array_search($b,$priority,true)));
  $dump="SET FOREIGN_KEY_CHECKS=0;\n";
  foreach($tables as $table){
    if(!preg_match('/^[A-Za-z0-9_]+$/',$table)) throw new RuntimeException('Unexpected table identifier.');
    $create=$source->query("SHOW CREATE TABLE $table")->fetch(PDO::FETCH_NUM);
    if(!$create || empty($create[1])) throw new RuntimeException("Cannot export table $table.");
    $dump.="DROP TABLE IF EXISTS $table;\n".$create[1].";\n";
    $rows=$source->query("SELECT * FROM $table")->fetchAll(PDO::FETCH_ASSOC);
    if(!$rows) continue;
    $columns=array_keys($rows[0]);
    $q=chr(96);
    $quotedColumns=implode(',',array_map(fn($c)=>$q.str_replace($q,$q.$q,$c).$q,$columns));
    foreach(array_chunk($rows,100) as $chunk){
      $values=[];
      foreach($chunk as $row){
        $parts=[];
        foreach($columns as $column){
          $value=$row[$column];
          $parts[]=$value===null?'NULL':$source->quote((string)$value);
        }
        $values[]='('.implode(',',$parts).')';
      }
      $dump.="INSERT INTO $table ($quotedColumns) VALUES ".implode(',',$values).";\n";
    }
  }
  $dump.="SET FOREIGN_KEY_CHECKS=1;\n";
  $statements=preg_split('/;\\s*(?:\\r?\\n|$)/',$dump);
  foreach($statements as $sql){$sql=trim($sql);if($sql!=='')$target->exec($sql);}
  foreach($tables as $table){
    $a=(int)$source->query("SELECT COUNT(*) FROM $table")->fetchColumn();
    $b=(int)$target->query("SELECT COUNT(*) FROM $table")->fetchColumn();
    if($a!==$b) throw new RuntimeException("Restore row-count mismatch for $table: $a != $b");
  }
  echo "Database backup/restore rehearsal passed for ".count($tables)." tables.\n";
}finally{
  $source->exec("DROP DATABASE IF EXISTS $db");
}
