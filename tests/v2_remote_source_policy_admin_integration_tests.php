<?php
declare(strict_types=1);

/** REMOTE-19C writer and revocation tests; disposable MariaDB only. */
function runRemoteSourcePolicyAdminIntegration(): void
{
    if (getenv('DB_DATABASE') !== 'portal_capture_e2e' || getenv('DB_HOST') !== '127.0.0.1') throw new RuntimeException('SOURCE_POLICY_ADMIN_ISOLATION_GUARD_FAILED');
    require_once dirname(__DIR__) . '/modelo/v2/RemoteSourcePolicyAdminService.php';
    require_once dirname(__DIR__) . '/modelo/v2/RemoteSourcePolicyAuthorizationService.php';
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli('127.0.0.1', (string)getenv('DB_USER'), (string)getenv('DB_PASS'), 'portal_capture_e2e', (int)getenv('DB_PORT'));
    $db->set_charset('utf8mb4');
    $passed = 0; $failed = 0;
    $assert = static function (bool $ok, string $label) use (&$passed,&$failed): void {
        echo ($ok ? 'PASS: ' : 'FAIL: ') . 'REMOTE19C_POLICY ' . $label . "\n";
        $ok ? $passed++ : $failed++;
    };
    $controllerSource = (string)file_get_contents(dirname(__DIR__) . '/modelo/v2/RemoteSourcePolicyV2Controller.php');
    $assert(str_contains($controllerSource, "getenv('PORTAL_SOURCE_POLICY_SERVICE_HMAC_SECRET')")
        && !str_contains($controllerSource, "getenv('PORTAL_CAPTURE_SERVICE_HMAC_SECRET')"),
        'writer uses a dedicated HMAC environment variable, never the capture key');
    $assert(str_contains($controllerSource, "getenv('CHECADOR_REMOTE_SOURCE_POLICY_ADMIN_ENABLED') !== '1'"),
        'administrative route remains fail-closed behind its explicit API gate');
    $writer = new RemoteSourcePolicyAdminService($db);
    $denied = RemoteSourcePolicyAuthorizationService::authorize($db,['user_id'=>999999,'id_puesto'=>6]);
    $assert(!($denied['success'] ?? false) && ($denied['status'] ?? null)==='FUNCTION_PERMISSION_DENIED',
        'API independently denies an actor without the effective remote-administration grant');
    $baselineCount=(int)$db->query('SELECT COUNT(*) AS n FROM op_rh_v2_attendance_source_policy_versions WHERE id_personal=900001 AND workplace_id=6')->fetch_assoc()['n'];
    $baselineVersion=(int)$db->query('SELECT COALESCE(MAX(policy_version),0) AS n FROM op_rh_v2_attendance_source_policy_versions WHERE id_personal=900001 AND workplace_id=6')->fetch_assoc()['n'];
    $base = ['action'=>'SET_MODE','source_mode'=>'REMOTE_ONLY','effective_from_local_date'=>'2099-01-01','approval_ref'=>'REMOTE19C-TEST-0001','reason'=>'Prueba aislada de alta prospectiva.'];
    $created = $writer->createVersion(90,900001,6,$base,'remote19c-policy-key-01');
    $row = $created['policy'];
    $assert(!$created['idempotent_replay'] && (int)$row['id_personal']===900001 && (int)$row['workplace_id']===6
        && (int)$row['policy_version']===$baselineVersion+1 && (string)$row['source_mode']==='REMOTE_ONLY'
        && (string)$row['effective_from_local_date']==='2099-01-01' && (string)$row['policy_state']==='ACTIVE',
        'creates prospectively, records actor/version and reads back exact append-only row');

    $replay = $writer->createVersion(90,900001,6,$base,'remote19c-policy-key-01');
    $conflict = false;
    try { $writer->createVersion(90,900001,6,array_merge($base,['reason'=>'Motivo distinto con la misma clave.']),'remote19c-policy-key-01'); }
    catch (DomainException $exception) { $conflict = $exception->getMessage()==='IDEMPOTENCY_CONFLICT'; }
    $assert($replay['idempotent_replay'] && (int)$replay['policy']['id']===(int)$row['id'] && $conflict,
        'replay returns the original row and changed payload with same key conflicts');

    $next = $writer->createVersion(90,900001,6,[
        'action'=>'SET_MODE','source_mode'=>'MIXED','effective_from_local_date'=>'2100-01-01',
        'approval_ref'=>'REMOTE19C-TEST-0002','reason'=>'Cambio futuro de modalidad en prueba aislada.',
    ],'remote19c-policy-key-02');
    $history = $writer->read(900001,6,'2100-01-02');
    $firstRead = $writer->read(900001,6,'2099-01-02');
    $assert((int)$next['policy']['policy_version']===$baselineVersion+2 && $history['effective_source_mode']==='MIXED'
        && count($history['history'])===$baselineCount+2 && $firstRead['effective_source_mode']==='REMOTE_ONLY'
        && (string)$firstRead['effective_policy']['source_mode']==='REMOTE_ONLY',
        'future mode change appends version 2 and preserves version 1/history');

    $revoked = $writer->createVersion(90,900001,6,[
        'action'=>'REVOKE','effective_from_local_date'=>'2101-01-01',
        'approval_ref'=>'REMOTE19C-TEST-0003','reason'=>'Revocación total aislada para validar el addendum.',
    ],'remote19c-policy-key-03');
    $afterRevoke = $writer->read(900001,6,'2101-01-02');
    $assert((string)$revoked['policy']['policy_state']==='REVOKED' && $afterRevoke['status']==='REVOKED'
        && $afterRevoke['effective_source_mode']===null && count($afterRevoke['history'])===$baselineCount+3,
        'revocation is append-only policy state and leaves the three modality values unchanged');

    $retroactive = false;
    try { $writer->createVersion(90,900001,6,array_merge($base,['effective_from_local_date'=>'2020-01-01']),'remote19c-policy-key-04'); }
    catch (DomainException $exception) { $retroactive = $exception->getMessage()==='POLICY_MUST_BE_PROSPECTIVE'; }
    $assert($retroactive, 'rejects retroactive effective dates');

    $workDir=(string)getenv('ISOLATED_WORK'); $childPath=$workDir.'/remote19c_policy_writer_child.php';
    $child=<<<'CHILD'
<?php
declare(strict_types=1);
require_once getenv('API_ROOT') . '/modelo/v2/RemoteSourcePolicyAdminService.php';
$db=new mysqli('127.0.0.1',(string)getenv('DB_USER'),(string)getenv('DB_PASS'),'portal_capture_e2e',(int)getenv('DB_PORT'));
$db->set_charset('utf8mb4');
try {
  $row=(new RemoteSourcePolicyAdminService($db))->createVersion(90,900001,6,['action'=>'SET_MODE','source_mode'=>'BIOMETRIC_ONLY','effective_from_local_date'=>'2102-01-01','approval_ref'=>'REMOTE19C-RACE-0001','reason'=>'Concurrencia aislada de versión futura.'],(string)$argv[1]);
  echo json_encode(['status'=>'CREATED','id'=>(int)$row['policy']['id']],JSON_THROW_ON_ERROR);
} catch (Throwable $e) { echo json_encode(['status'=>$e->getMessage()],JSON_THROW_ON_ERROR); }
CHILD;
    if ($workDir==='' || !is_dir($workDir) || file_put_contents($childPath,$child,LOCK_EX)===false || !chmod($childPath,0600)) throw new RuntimeException('SOURCE_POLICY_CONCURRENCY_FIXTURE_FAILED');
    $processes=[];
    foreach (['remote19c-policy-race-a','remote19c-policy-race-b'] as $key) {
        $pipes=[];
        $process=proc_open([PHP_BINARY,$childPath,$key],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes,null,getenv());
        if (!is_resource($process)) throw new RuntimeException('SOURCE_POLICY_CONCURRENCY_PROCESS_FAILED');
        fclose($pipes[0]); $processes[]=[$process,$pipes];
    }
    $outcomes=[];
    foreach ($processes as [$process,$pipes]) {
        $stdout=stream_get_contents($pipes[1]); $stderr=stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
        $exit=proc_close($process); $outcomes[]=['exit'=>$exit,'data'=>json_decode((string)$stdout,true),'stderr'=>$stderr];
    }
    @unlink($childPath);
    $createdCount=count(array_filter($outcomes,static fn(array $o):bool=>($o['data']['status']??null)==='CREATED'));
    $conflictCount=count(array_filter($outcomes,static fn(array $o):bool=>($o['data']['status']??null)==='POLICY_VERSION_DATE_CONFLICT'));
    $raceRead=$writer->read(900001,6,'2102-01-02');
    $raceCount=count(array_filter($raceRead['history'],static fn(array $item):bool=>(string)$item['effective_from_local_date']==='2102-01-01'));
    $assert($createdCount===1 && $conflictCount===1 && $raceCount===1,
        'two concurrent writers serialize and only one version wins the effective date');

    $db->close();
    echo "REMOTE19C_POLICY_ADMIN_TESTS={$passed}/" . ($passed+$failed) . " failed={$failed}\n";
    if ($failed>0) throw new RuntimeException('SOURCE_POLICY_ADMIN_TESTS_FAILED');
}
