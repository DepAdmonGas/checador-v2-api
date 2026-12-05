<?php
declare(strict_types=1);
require_once __DIR__.'/../modelo/v2/Level2ServerService.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$socket=getenv('F01_SOCKET'); $port=(int)getenv('F01_HTTP_PORT');
if (!is_string($socket) || !preg_match('~^/tmp/checador-f01-env-[A-Za-z0-9]+/socket/mysql\\.sock$~D',$socket) || $port<1024 || $port>65535) throw new RuntimeException('ISOLATION_DENIED');
$db=new mysqli('localhost','root','','f01_environment_fixture',0,$socket);
$identity=$db->query('SELECT DATABASE() d,@@socket s,@@port p,@@skip_networking n')->fetch_assoc();
if ($identity['d']!=='f01_environment_fixture'||$identity['s']!=='/fixture/mysql.sock'||(int)$identity['p']!==0||(int)$identity['n']!==1) throw new RuntimeException('DATABASE_IDENTITY_DENIED');
$db->query("INSERT INTO tb_estaciones(id,numlista,estatus) VALUES(501,501,0)");
$db->query("INSERT INTO op_rh_localidades(id,numlista,localidad,recuperacion_vapores) VALUES(701,501,'Synthetic',0)");
$db->query("INSERT INTO op_rh_personal(id,no_colaborador,nombre_completo,id_estacion) VALUES(9001,999,'Synthetic',701)");
$uuid='f01-synthetic-device'; $key='f01-synthetic-key'; $secret=bin2hex(random_bytes(24)); $hash=password_hash($secret,PASSWORD_BCRYPT); $now=gmdate('Y-m-d H:i:s');
$q=$db->prepare("INSERT INTO op_rh_v2_dispositivos(uuid_dispositivo,id_estacion,nombre,timezone,estado) VALUES(?,501,'Synthetic','UTC',1)"); $q->bind_param('s',$uuid); $q->execute(); $device=(int)$q->insert_id; $q->close();
$q=$db->prepare("INSERT INTO op_rh_v2_dispositivo_credenciales(id_dispositivo,credential_key,secret_hash,valido_desde,valido_hasta,estado,creado_at) VALUES(?,?,?,'2020-01-01',NULL,'ACTIVE',?)"); $q->bind_param('isss',$device,$key,$hash,$now); $q->execute(); $q->close();
$db->query("INSERT INTO op_rh_v2_dispositivo_identidad_personal(id_dispositivo,referencia_externa_personal,id_personal,valido_desde,valido_hasta,es_activo) VALUES($device,'synthetic-worker',9001,'2020-01-01',NULL,1)");
$service=new Level2ServerService(); $gen='f01-generation';
if (empty($service->registrarGeneracion($db,$device,$uuid,$gen)['success']) || empty($service->registrarAsignacionEstacion($db,$device,501,'2020-01-01 00:00:00')['success'])) throw new RuntimeException('FIXTURE_SETUP_FAILED');
$send=static function(array $payload) use($port,$uuid,$key,$secret): array {
    $ctx=stream_context_create(['http'=>['method'=>'POST','header'=>"Content-Type: application/json\r\nX-Device-Id: $uuid\r\nX-Credential-Key: $key\r\nAuthorization: Bearer $secret\r\n",'content'=>json_encode($payload,JSON_THROW_ON_ERROR),'ignore_errors'=>true,'timeout'=>10]]);
    $output=file_get_contents("http://127.0.0.1:$port/api/v2/punch-events",false,$ctx); preg_match('~^HTTP/\\S+ (\\d+)~',$http_response_header[0]??'',$m);
    return [(int)($m[1]??0),json_decode((string)$output,true)];
};
$body=['event_uuid'=>'f01-accepted','external_worker_reference'=>'synthetic-worker','source_timestamp'=>gmdate('Y-m-d\\TH:i:s\\Z',time()-60),'source_timezone'=>'UTC','capture_method'=>'BIOMETRIC','device_generation'=>$gen,'device_sequence'=>1,'metadata'=>['fixture'=>'synthetic']];
[$code,$response]=$send($body); if($code!==201) throw new RuntimeException('ACCEPT_FAILED '.json_encode([$code,$response])); echo "HTTP_ACCEPT PASS\n";
[$code,$response]=$send($body); if($code!==200) throw new RuntimeException('RETRY_FAILED '.json_encode([$code,$response])); echo "HTTP_RETRY PASS\n";
$conflict=$body; $conflict['event_uuid']='f01-conflict';
[$code,$response]=$send($conflict); if($code!==409 || ($response['status']??'')!=='SEQUENCE_COLLISION') throw new RuntimeException('COLLISION_FAILED '.json_encode([$code,$response]));
$row=$db->query("SELECT COUNT(*) n FROM op_rh_v2_marcaciones_crudas WHERE event_uuid='f01-conflict'")->fetch_assoc();
$audits=$db->query("SELECT payload_json FROM op_rh_v2_marcaciones_intentos_auditoria WHERE rejection_reason='SEQUENCE_COLLISION'")->fetch_all(MYSQLI_ASSOC);
if((int)$row['n']!==0 || count($audits)!==1 || (json_decode($audits[0]['payload_json'],true)['accepted_event_uuid']??null)!=='f01-accepted') throw new RuntimeException('AUDIT_READBACK_FAILED'); echo "HTTP_COLLISION_ROLLBACK_AND_AUDIT PASS\n";
[$code,$response]=$send($conflict); $n=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_marcaciones_intentos_auditoria WHERE rejection_reason='SEQUENCE_COLLISION'")->fetch_assoc()['n']; if($code!==409||$n!==1) throw new RuntimeException('COLLISION_RETRY_FAILED'); echo "HTTP_COLLISION_RETRY PASS\n";
$db->query("CREATE TRIGGER f01_fail_audit BEFORE INSERT ON op_rh_v2_marcaciones_intentos_auditoria FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic audit failure'");
$conflict['event_uuid']='f01-failure'; [$code,$response]=$send($conflict); $n=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_marcaciones_crudas WHERE event_uuid='f01-failure'")->fetch_assoc()['n']; if($code!==503||($response['status']??'')!=='SEQUENCE_COLLISION_AUDIT_UNAVAILABLE'||$n!==0) throw new RuntimeException('AUDIT_FAILURE_NOT_CLOSED '.json_encode([$code,$response])); echo "HTTP_AUDIT_FAILURE_ROLLBACK PASS\n";
$db->query('DROP TRIGGER f01_fail_audit');
[$code,$response]=$send($conflict); $n=(int)$db->query("SELECT COUNT(*) n FROM op_rh_v2_marcaciones_intentos_auditoria WHERE rejection_reason='SEQUENCE_COLLISION'")->fetch_assoc()['n'];
if($code!==409||($response['status']??'')!=='SEQUENCE_COLLISION'||$n!==2) throw new RuntimeException('AUDIT_RECOVERY_FAILED'); echo "HTTP_AUDIT_RECOVERY PASS\n";
$immutable=false; try { $db->query("UPDATE op_rh_v2_marcaciones_intentos_auditoria SET rejection_reason='OTHER' WHERE rejection_reason='SEQUENCE_COLLISION'"); } catch (mysqli_sql_exception $e) { $immutable=true; }
if (!$immutable) throw new RuntimeException('AUDIT_IMMUTABILITY_FAILED'); echo "AUDIT_IMMUTABILITY PASS\n";
