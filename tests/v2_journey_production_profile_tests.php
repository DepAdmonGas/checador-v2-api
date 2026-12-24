<?php
declare(strict_types=1);

require_once __DIR__.'/../scripts/JourneyEnvironmentProfile.php';

$uid=posix_geteuid();
$config=[
    'environment'=>'production','service_id'=>'journey-production','principal_type'=>'SERVICE','principal_id'=>1,
    'system_uid'=>$uid,'stations'=>[1,2],'database'=>'admongas_portal',
    'sql_account'=>'synthetic_journey@localhost','socket'=>'/run/mysqld/mysqld.sock',
    'execution_enabled'=>false,'batch_execution_enabled'=>false,
    'remote_source_execution_enabled'=>false,'remote_source_batch_execution_enabled'=>false,
];
$pass=0;$fail=0;
$check=static function(bool $ok,string $name)use(&$pass,&$fail):void{echo($ok?'PASS ':'FAIL ').$name.PHP_EOL;$ok?$pass++:$fail++;};

$check(JourneyEnvironmentProfile::isPreparedProduction($config,$uid),'recognizes a complete production profile shape without authorizing a connection');
$check(JourneyEnvironmentProfile::productionDatabaseAllowed('admongas_portal'),'accepts only the canonical production database');
$check(!JourneyEnvironmentProfile::productionDatabaseAllowed('bd_admongas_v2_preprod'),'rejects the preproduction database for production');
$check(!JourneyEnvironmentProfile::productionDatabaseAllowed('synthetic_production_schema'),'rejects a noncanonical production database');
JourneyEnvironmentProfile::validate($config,$uid,2);
try{JourneyEnvironmentProfile::validate($config,$uid,3);$scopeDenied=false;}catch(RuntimeException $e){$scopeDenied=$e->getMessage()==='SERVICE_SCOPE_DENIED';}
$check($scopeDenied,'profile scope rejects an unlisted station');
foreach([
    ['environment'=>'development'],['service_id'=>'journey-local'],['principal_id'=>2],['system_uid'=>$uid+1],
    ['database'=>'synthetic-production;DROP'],['sql_account'=>'root@%'],['socket'=>'mysql.sock'],['stations'=>[1,1]],['stations'=>[]],
] as $change){$bad=array_replace($config,$change);$check(!JourneyEnvironmentProfile::isPreparedProduction($bad,$uid),'rejects altered production profile '.json_encode($change));}

$expected=['database'=>'admongas_portal','account'=>'synthetic_journey@localhost','hostname'=>'synthetic-host',
    'socket'=>'/run/mysqld/mysqld.sock','datadir'=>'/var/lib/mysql/','server_id'=>7,'port'=>3306];
$row=['db'=>$expected['database'],'account'=>$expected['account'],'hostname'=>$expected['hostname'],'socket'=>$expected['socket'],
    'datadir'=>$expected['datadir'],'server_id'=>'7','port'=>'3306'];
$check(JourneyEnvironmentProfile::productionIdentityMatches('localhost via UNIX socket',$row,$expected),'accepts a complete exact socket identity');
foreach(['db'=>'wrong','account'=>'root@localhost','hostname'=>'wrong','socket'=>'/tmp/mysql.sock','datadir'=>'/tmp/','server_id'=>'8','port'=>'3307'] as $key=>$value){$bad=$row;$bad[$key]=$value;$check(!JourneyEnvironmentProfile::productionIdentityMatches('localhost via UNIX socket',$bad,$expected),'rejects production SQL identity mismatch '.$key);}
$check(!JourneyEnvironmentProfile::productionIdentityMatches('127.0.0.1 via TCP/IP',$row,$expected),'rejects production TCP transport');
try{JourneyEnvironmentProfile::productionPolicy('unknown');$modeDenied=false;}catch(InvalidArgumentException $e){$modeDenied=true;}
$check($modeDenied,'rejects an unrecognized production authorization mode');

echo "RESULT: $pass PASS / $fail FAIL\n";
exit($fail?1:0);
