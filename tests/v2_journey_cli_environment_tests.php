<?php
declare(strict_types=1);

// Real CLI entry points, synthetic private config, no database connection.
$root = dirname(__DIR__);
require_once $root.'/scripts/journey_batch_runtime.php';
$file = tempnam(sys_get_temp_dir(), 'journey-config-');
if ($file === false) throw new RuntimeException('temp config unavailable');
chmod($file, 0600);
$base = ['service_id'=>'journey-local','system_uid'=>posix_geteuid(),'stations'=>[1],
    'execution_enabled'=>false,'batch_execution_enabled'=>false];
$passed=0; $failed=0;
$check = static function(bool $ok,string $message) use (&$passed,&$failed): void {
    echo ($ok?'PASS ':'FAIL ') . $message . PHP_EOL;
    $ok ? $passed++ : $failed++;
};
$diagnostic = static function(string $stderr): ?array {
    $value = json_decode(trim($stderr), true);
    return is_array($value) && is_array($value['diagnostic'] ?? null) ? $value['diagnostic'] : null;
};
$e2eEnvKeys=['CHECADOR_E2E_ISOLATED','APP_ENV','DB_HOST','DB_NAME','DB_PASS'];
$e2eEnvBefore=[];
foreach($e2eEnvKeys as $key)$e2eEnvBefore[$key]=getenv($key);
$setE2eEnv=static function(array $values) use($e2eEnvKeys):void {
    foreach($e2eEnvKeys as $key)putenv($key.'='.(string)($values[$key]??''));
};
$setE2eEnv(['CHECADOR_E2E_ISOLATED'=>'1','APP_ENV'=>'test','DB_HOST'=>'localhost','DB_NAME'=>'checador_batch_isolated_v1']);
$check(journeyBatchE2eProfileRequested(),'exact explicitly enabled E2E batch identity is recognized');
putenv('DB_PASS');
journeyBatchRestoreEmptyE2ePassword();
$check(getenv('DB_PASS')==='','empty E2E database password survives a child process environment omission');
$setE2eEnv(['CHECADOR_E2E_ISOLATED'=>'0','APP_ENV'=>'test','DB_HOST'=>'localhost','DB_NAME'=>'checador_batch_isolated_v1']);
$check(!journeyBatchE2eProfileRequested(),'E2E profile disabled is rejected');
putenv('DB_PASS');
journeyBatchRestoreEmptyE2ePassword();
$check(getenv('DB_PASS')===false,'missing password is not normalized outside the exact E2E profile');
$setE2eEnv(['CHECADOR_E2E_ISOLATED'=>'1','APP_ENV'=>'production','DB_HOST'=>'localhost','DB_NAME'=>'checador_batch_isolated_v1']);
$check(!journeyBatchE2eProfileRequested(),'wrong APP_ENV is rejected');
$setE2eEnv(['CHECADOR_E2E_ISOLATED'=>'1','APP_ENV'=>'test','DB_HOST'=>'localhost','DB_NAME'=>'bd_admongas']);
$check(!journeyBatchE2eProfileRequested(),'operational schema cannot be presented as the E2E schema');
$setE2eEnv(['CHECADOR_E2E_ISOLATED'=>'1','APP_ENV'=>'test','DB_HOST'=>'127.0.0.1','DB_NAME'=>'checador_batch_isolated_v1']);
$check(!journeyBatchE2eProfileRequested(),'non-socket host setting is rejected for the E2E exception');
foreach($e2eEnvBefore as $key=>$value) {
    if($value===false)putenv($key); else putenv($key.'='.$value);
}
$run = static function(array $config, array $options, array $environment) use ($root,$file): array {
    file_put_contents($file,json_encode($config, JSON_THROW_ON_ERROR));
    $env = array_merge(['PATH'=>(string)getenv('PATH'),'DB_HOST'=>'localhost','DB_NAME'=>'bd_admongas'], $environment);
    $cmd = array_merge([PHP_BINARY,$root.'/scripts/journey_processor.php'], $options, ['--config='.$file]);
    $p=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,$root,$env);
    if (!is_resource($p)) throw new RuntimeException('process unavailable');
    fclose($pipes[0]); $out=stream_get_contents($pipes[1]); fclose($pipes[1]);
    $err=stream_get_contents($pipes[2]); fclose($pipes[2]);
    return [proc_close($p),$out,$err];
};
try {
    $single=['--dry-run','--station=1','--worker=1','--date=2026-11-27'];
    foreach (['--dry-run','--batch-dry-run'] as $mode) {
        $opts=$mode==='--dry-run'?$single:[$mode];
        $invalidConfigs=[['environment'=>'preprod'],['environment'=>'production'],['service_id'=>'other'],['system_uid'=>posix_geteuid()+1]];
        if ($mode === '--dry-run') $invalidConfigs[]=['stations'=>[2]];
        foreach ($invalidConfigs as $invalid) {
            // A bad database sentinel would return DATABASE_SCOPE_DENIED if the identity guard were bypassed.
            [$code,$out,$err]=$run(array_replace($base,$invalid),$opts,['DB_NAME'=>'not_authorized']);
            $detail=$diagnostic($err);
            $check($code===2 && is_array($detail) && isset($detail['stage'],$detail['exception_class'],$detail['domain_code']), "$mode rejects ".json_encode($invalid).' with structured diagnostic');
        }
        foreach ([['DB_HOST'=>'db.example'],['DB_NAME'=>'bd_admongas_v2_preprod'],['DB_NAME'=>'production']] as $invalid) {
            [$code,$out,$err]=$run($base,$opts,$invalid);
            $detail=$diagnostic($err);
            $check($code===2 && ($detail['domain_code']??null)==='DATABASE_SCOPE_DENIED', "$mode rejects ".json_encode($invalid));
        }
    }
    foreach ([
        ['DB_NAME'=>'checador_batch_isolated_v1'],
        ['DB_NAME'=>'checador_batch_isolated_v1','CHECADOR_E2E_ISOLATED'=>'1','APP_ENV'=>'production'],
        ['DB_NAME'=>'checador_batch_isolated_v1','CHECADOR_E2E_ISOLATED'=>'1','APP_ENV'=>'test','DB_HOST'=>'db.example'],
    ] as $invalidE2e) {
        [$code,$out,$err]=$run($base,['--batch-dry-run'],$invalidE2e);
        $detail=$diagnostic($err);
        $check($code===2 && ($detail['domain_code']??null)==='DATABASE_SCOPE_DENIED', 'batch rejects unverified E2E target '.json_encode($invalidE2e));
    }
    foreach ([['--execute','--station=1','--worker=1','--date=2026-11-27'],['--batch-execute']] as $opts) {
        [$code,$out,$err]=$run($base,$opts,[]);
        $detail=$diagnostic($err);
        $check($code===2 && in_array($detail['domain_code']??null,['EXECUTION_DISABLED','BATCH_EXECUTION_DISABLED'],true), $opts[0].' disabled before DB');
    }
    // A valid Fedora identity progresses past the scope guard to the database boundary.
    [$code,$out,$err]=$run($base,$single,['DB_NAME'=>'not_authorized']);
    $detail=$diagnostic($err);
    $check($code===2 && ($detail['domain_code']??null)==='DATABASE_SCOPE_DENIED', 'valid Fedora identity reaches database boundary');
} finally { unlink($file); }
echo "RESULT: $passed PASS / $failed FAIL\n";
exit($failed?1:0);
