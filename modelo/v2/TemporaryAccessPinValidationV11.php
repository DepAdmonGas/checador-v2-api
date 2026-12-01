<?php
declare(strict_types=1);

require_once __DIR__ . '/TemporaryAccessV11Configuration.php';
require_once __DIR__ . '/TemporaryAccessPinIssuanceV11.php';

/** Device-first persistent attempt ledger. Caller owns the transaction and device lock. */
final class TemporaryAccessPinValidationV11
{
    private const ATTEMPTS = 'op_rh_v2_temporary_access_pin_attempts';
    private const LIMITER = 'op_rh_v2_temporary_access_pin_device_limit';
    private array $ring;

    public function __construct(private mysqli $db, private int $device, private int $station)
    {
        if ((int)$db->query('SELECT @@in_transaction AS active')->fetch_assoc()['active'] !== 1) throw new LogicException('TRANSACTION_REQUIRED');
        $this->ring = TemporaryAccessV11Configuration::keyRing('pin_attempt');
        // Independent protected key family; never derive a fingerprint from the PIN lookup key.
        foreach (['pin_lookup','alert','alert_payload'] as $purpose) {
            $env = ['pin_lookup'=>'CHECADOR_TEMPORARY_PIN_LOOKUP_HMAC_KEY_RING', 'alert'=>'CHECADOR_TEMPORARY_ALERT_HMAC_KEY_RING', 'alert_payload'=>'CHECADOR_TEMPORARY_ALERT_PAYLOAD_HMAC_KEY_RING'][$purpose];
            if (getenv($env) === false) continue;
            foreach (TemporaryAccessV11Configuration::keyRing($purpose)['keys'] as $other) {
                foreach ($this->ring['keys'] as $key) if (hash_equals($key,$other)) throw new RuntimeException('TEMPORARY_ATTEMPT_KEY_NOT_SEPARATE');
            }
        }
        foreach (['JWT_SECRET','CHECADOR_ADMIN_PIN_HMAC_SECRET'] as $env) {
            $other=getenv($env);
            if (!is_string($other) || $other==='') continue;
            foreach ($this->ring['keys'] as $key) if (hash_equals($key,$other) || hash_equals($key,(string)base64_decode($other,true))) throw new RuntimeException('TEMPORARY_ATTEMPT_KEY_NOT_SEPARATE');
        }
        foreach (['RAW_PUNCH_KEY_RING','CHECADOR_DEVICE_OPERATION_HMAC_KEY_RING'] as $env) {
            $raw=getenv($env); if ($raw===false) continue;
            $ring=json_decode($raw,true);
            if (!is_array($ring)) throw new RuntimeException('TEMPORARY_ATTEMPT_KEY_UNAVAILABLE');
            foreach ($ring as $other) {
                if (!is_string($other)) throw new RuntimeException('TEMPORARY_ATTEMPT_KEY_UNAVAILABLE');
                foreach ($this->ring['keys'] as $key) if (hash_equals($key,$other) || hash_equals($key,(string)base64_decode($other,true))) throw new RuntimeException('TEMPORARY_ATTEMPT_KEY_NOT_SEPARATE');
            }
        }
        self::execute($db,'INSERT INTO '.self::LIMITER.' (id_dispositivo,id_estacion,blocked_until_utc,updated_at_utc) VALUES(?,?,NULL,UTC_TIMESTAMP(6)) ON DUPLICATE KEY UPDATE id_dispositivo=id_dispositivo',[$device,$station])->close();
        $row=self::one($db,'SELECT id_dispositivo FROM '.self::LIMITER.' WHERE id_dispositivo=? FOR UPDATE',[$device]);
        if (!$row) throw new RuntimeException('TEMPORARY_LIMITER_LOCK_FAILED');
    }

    public static function execute(mysqli $db,string $sql,array $params): mysqli_stmt
    {
        $stmt=$db->prepare($sql);
        if (!$stmt || !$stmt->execute($params)) throw new RuntimeException('TEMPORARY_VALIDATION_SQL_FAILED');
        return $stmt;
    }
    public static function one(mysqli $db,string $sql,array $params): ?array
    {
        $stmt=self::execute($db,$sql,$params);
        try {return $stmt->get_result()->fetch_assoc() ?: null;} finally {$stmt->close();}
    }
    public static function all(mysqli $db,string $sql,array $params): array
    {
        $stmt=self::execute($db,$sql,$params);
        try {return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);} finally {$stmt->close();}
    }
    public static function fingerprint(string $key,int $device,int $station,string $uuid,?string $reference,string $pin): string
    {
        return hash_hmac('sha256',json_encode(['TEMPORARY_ACCESS_PIN_ATTEMPT_V1',$device,$station,$uuid,$reference,$pin],JSON_THROW_ON_ERROR),$key,true);
    }
    public function prior(string $uuid,?string $reference,string $pin): ?array
    {
        // The device lock serializes this row; it is immutable once inserted.
        $row=self::one($this->db,'SELECT id_estacion,request_fingerprint_key_id,request_fingerprint,outcome FROM '.self::ATTEMPTS.' WHERE id_dispositivo=? AND validation_uuid=?',[$this->device,$uuid]);
        if (!$row) return null;
        $key=$this->ring['keys'][$row['request_fingerprint_key_id']] ?? null;
        if ($key===null) throw new RuntimeException('TEMPORARY_ATTEMPT_KEY_UNAVAILABLE');
        return ['exact'=>(int)$row['id_estacion']===$this->station && hash_equals($row['request_fingerprint'],self::fingerprint($key,$this->device,$this->station,$uuid,$reference,$pin)), 'outcome'=>$row['outcome']];
    }
    public function retryAfter(): int
    {
        $row=self::one($this->db,'SELECT GREATEST(0,CEIL(TIMESTAMPDIFF(MICROSECOND,UTC_TIMESTAMP(6),blocked_until_utc)/1000000)) AS seconds FROM '.self::LIMITER.' WHERE id_dispositivo=?',[$this->device]);
        return (int)($row['seconds'] ?? 0);
    }
    public function record(string $uuid,?string $reference,string $pin,string $outcome): void
    {
        $keyId=$this->ring['active'];
        $fingerprint=self::fingerprint($this->ring['keys'][$keyId],$this->device,$this->station,$uuid,$reference,$pin);
        self::execute($this->db,'INSERT INTO '.self::ATTEMPTS.' (id_dispositivo,id_estacion,validation_uuid,request_fingerprint_key_id,request_fingerprint,outcome,received_at_utc) VALUES(?,?,?,?,?,?,UTC_TIMESTAMP(6))',[$this->device,$this->station,$uuid,$keyId,$fingerprint,$outcome])->close();
        if ($outcome==='VALID') return;
        // Count the most recent three incorrect submissions, across both wire formats.
        // Device-scoped even if its station changes; historical station remains in the audit.
        $recent=self::all($this->db,'SELECT id FROM '.self::ATTEMPTS.' WHERE id_dispositivo=? AND received_at_utc>UTC_TIMESTAMP(6)-INTERVAL 60 SECOND AND outcome<>\'VALID\' ORDER BY received_at_utc DESC,id DESC LIMIT 3',[$this->device]);
        if (count($recent)===3) self::execute($this->db,'UPDATE '.self::LIMITER.' SET id_estacion=?,blocked_until_utc=UTC_TIMESTAMP(6)+INTERVAL 60 SECOND,updated_at_utc=UTC_TIMESTAMP(6) WHERE id_dispositivo=?',[$this->station,$this->device])->close();
    }
    public static function failure(string $outcome): array
    {
        [$code,$status,$message]=match($outcome) {
            'UNAVAILABLE'=>[400,'INVALID_OR_UNAVAILABLE_PIN','Código temporal incorrecto o no disponible.'],
            'NO_WORKER'=>[404,'WORKER_NOT_FOUND','Trabajador no encontrado.'],
            'SCOPE'=>[403,'STATION_FORBIDDEN','Trabajador o dispositivo fuera del alcance vigente.'],
            'EXPIRED'=>[400,'EXPIRED','No existe una solicitud autorizada activa o el código temporal ha expirado.'],
            'USED'=>[409,'ALREADY_USED','El código temporal ya fue utilizado o no está disponible.'],
            'LOCKED'=>[403,'LOCKED','Código bloqueado por superar el límite de intentos fallidos.'],
            'BAD_PIN_2','BAD_PIN_1'=>[400,'INVALID_PIN','PIN temporal incorrecto.'],
            'CONFLICT'=>[409,'IDEMPOTENCY_CONFLICT','La validación ya corresponde a otro contenido.'],
            default=>throw new RuntimeException('TEMPORARY_ATTEMPT_OUTCOME_UNRECOGNIZED'),
        };
        $result=['success'=>false,'code'=>$code,'status'=>$status,'mensaje'=>$message];
        if ($outcome==='BAD_PIN_2'||$outcome==='BAD_PIN_1') $result['attempts_remaining']=(int)substr($outcome,-1);
        return $result;
    }
}
