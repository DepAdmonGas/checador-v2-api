<?php
declare(strict_types=1);

require_once __DIR__ . '/TemporaryAccessV11Configuration.php';

final class TemporaryAccessIssuanceDenied extends RuntimeException
{
    public ?string $diagnosticCode;

    public function __construct(string $message, int $code = 0, ?string $diagnosticCode = null)
    {
        parent::__construct($message, $code);
        $this->diagnosticCode = $diagnosticCode;
    }
}

/** Shared admission for both issuers. Caller owns a READ COMMITTED transaction
 * and the device row lock from before all admission reads until commit/rollback.
 * This code requires the additive V1.1 migration. Never deploy before migration.
 */
final class TemporaryAccessPinIssuanceV11
{
    public static function begin(mysqli $db): void
    {
        if ((int)$db->query('SELECT @@in_transaction AS active')->fetch_assoc()['active'] !== 0) {
            throw new LogicException('TEMPORARY_ISSUANCE_TRANSACTION_ALREADY_ACTIVE');
        }
        $db->query('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $db->begin_transaction();
    }

    /** Current active device-scoped authorizations, locked in stable primary key order. */
    public static function reserve(mysqli $db, int $device, int $station, int $worker, string $uuid, bool $indexed, ?callable $onStage = null): array
    {
        $markStage = static function (string $stage) use ($onStage): void {
            if ($onStage !== null) $onStage($stage);
        };
        $markStage('reservation_limits');
        if ((int)$db->query('SELECT @@in_transaction AS active')->fetch_assoc()['active'] !== 1) throw new LogicException('TRANSACTION_REQUIRED');
        $limits = TemporaryAccessV11Configuration::limits();
        // Expiry is scoped to this device. Preserve bcrypt, binding and history.
        $markStage('reservation_expire_old_authorizations');
        $stmt=$db->prepare("UPDATE op_rh_v2_solicitudes_acceso_temporal SET status='EXPIRED',pin_lookup_key_id=NULL,pin_lookup_hmac=NULL WHERE id_dispositivo=? AND ((status='PENDING' AND request_expires_at_utc<=UTC_TIMESTAMP(6)) OR (status='AUTHORIZED' AND pin_expires_at_utc<=UTC_TIMESTAMP(6)))");
        $stmt->bind_param('i',$device); $stmt->execute(); $stmt->close();
        $markStage('reservation_active_authorizations');
        $stmt=$db->prepare("SELECT id,id_estacion,id_personal_resuelto,pin_hash,pin_lookup_key_id,pin_lookup_hmac,pin_expires_at_utc FROM op_rh_v2_solicitudes_acceso_temporal WHERE id_dispositivo=? AND status='AUTHORIZED' ORDER BY id LIMIT 6 FOR UPDATE");
        $stmt->bind_param('i',$device); $stmt->execute(); $rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();
        foreach($rows as $row) {
            if ((int)$row['id_personal_resuelto']===$worker) throw new TemporaryAccessIssuanceDenied('ACTIVE_AUTHORIZATION_CONFLICT',409);
        }
        if(count($rows)>=$limits['active_authorizations']) throw new TemporaryAccessIssuanceDenied('TEMPORARY_ACCESS_CAPACITY_LIMIT',429);
        // Direct flow cannot silently replace another active request, including PENDING.
        if($indexed) {
            $markStage('reservation_pending_request');
            $stmt=$db->prepare("SELECT id FROM op_rh_v2_solicitudes_acceso_temporal WHERE id_dispositivo=? AND id_personal_resuelto=? AND status='PENDING' AND request_expires_at_utc>UTC_TIMESTAMP(6) ORDER BY id LIMIT 1 FOR UPDATE");
            $stmt->bind_param('ii',$device,$worker); $stmt->execute(); $pending=$stmt->get_result()->num_rows>0; $stmt->close();
            if($pending) throw new TemporaryAccessIssuanceDenied('ACTIVE_AUTHORIZATION_CONFLICT',409);
        }
        $markStage('reservation_device_rate_count');
        $stmt=$db->prepare("SELECT COUNT(*) AS n FROM op_rh_v2_temporary_access_device_rate_events WHERE id_dispositivo=? AND kind='PIN_ISSUE' AND recorded_at_utc>UTC_TIMESTAMP(6)-INTERVAL 600 SECOND");
        $stmt->bind_param('i',$device); $stmt->execute(); $events=(int)$stmt->get_result()->fetch_assoc()['n']; $stmt->close();
        // The canonical table also contains legacy emissions immediately before cutover.
        $markStage('reservation_recent_authorization_count');
        $stmt=$db->prepare("SELECT COUNT(*) AS n FROM op_rh_v2_solicitudes_acceso_temporal WHERE id_dispositivo=? AND authorized_at_utc>UTC_TIMESTAMP(6)-INTERVAL 600 SECOND");
        $stmt->bind_param('i',$device); $stmt->execute(); $historical=(int)$stmt->get_result()->fetch_assoc()['n']; $stmt->close();
        if(max($events,$historical)>=$limits['issuances']) throw new TemporaryAccessIssuanceDenied('TEMPORARY_ACCESS_CAPACITY_LIMIT',429);
        $markStage('reservation_key_separation');
        $ring=$indexed ? self::lookupRing() : null;
        $markStage('reservation_pin_collision_checks');
        foreach($rows as $row) {
            if($row['pin_expires_at_utc']===null) throw new TemporaryAccessIssuanceDenied('TEMPORARY_PIN_UNAVAILABLE',503);
            $hash=$row['pin_hash'];
            if(!is_string($hash)||preg_match('/\A\$2[aby]\$(?:0[4-9]|1[0-4])\$[.\/A-Za-z0-9]{53}\z/D',$hash)!==1) throw new TemporaryAccessIssuanceDenied('TEMPORARY_PIN_UNAVAILABLE',503);
            if(($row['pin_lookup_key_id']===null)!==($row['pin_lookup_hmac']===null)) throw new TemporaryAccessIssuanceDenied('TEMPORARY_PIN_UNAVAILABLE',503);
            if($indexed&&$row['pin_lookup_key_id']!==null && (!isset($ring['keys'][$row['pin_lookup_key_id']])||strlen((string)$row['pin_lookup_hmac'])!==32)) throw new TemporaryAccessIssuanceDenied('TEMPORARY_PIN_UNAVAILABLE',503);
        }
        $pin=null;
        for($attempt=0;$attempt<5;$attempt++) {
            $candidate=str_pad((string)random_int(0,999999),6,'0',STR_PAD_LEFT);
            $collision=false;
            foreach($rows as $row) {
                if(password_verify($candidate,$row['pin_hash'])) {$collision=true;break;}
                if($indexed&&$row['pin_lookup_key_id']!==null && hash_equals($row['pin_lookup_hmac'],self::digest($ring['keys'][$row['pin_lookup_key_id']],$device,(int)$row['id_estacion'],$candidate))) {$collision=true;break;}
            }
            if(!$collision){$pin=$candidate;break;}
        }
        if($pin===null) throw new TemporaryAccessIssuanceDenied('TEMPORARY_PIN_UNAVAILABLE',503);
        $hash=password_hash($pin,PASSWORD_BCRYPT);
        $keyId=$indexed?$ring['active']:null;
        $mac=$indexed?self::digest($ring['keys'][$keyId],$device,$station,$pin):null;
        $markStage('reservation_rate_event_insert');
        $stmt=$db->prepare("INSERT INTO op_rh_v2_temporary_access_device_rate_events(id_dispositivo,operation_uuid,kind,recorded_at_utc) VALUES(?,?,'PIN_ISSUE',UTC_TIMESTAMP(6))");
        $stmt->bind_param('is',$device,$uuid); $stmt->execute(); $stmt->close();
        return ['pin'=>$pin,'hash'=>$hash,'key_id'=>$keyId,'mac'=>$mac];
    }

    /** One canonical encoding for issuance and the future PIN-only validator. */
    public static function digest(string $key,int $device,int $station,string $pin): string
    {
        if(strlen($key)!==32||$device<1||$station<1||preg_match('/\A[0-9]{6}\z/D',$pin)!==1) throw new InvalidArgumentException('INVALID_PIN_LOOKUP_CONTEXT');
        return hash_hmac('sha256',json_encode(['TEMPORARY_ACCESS_PIN_LOOKUP_V1',$device,$station,$pin],JSON_THROW_ON_ERROR),$key,true);
    }

    private static function lookupRing(): array
    {
        $ring=TemporaryAccessV11Configuration::keyRing('pin_lookup');
        $other=[];
        foreach(['JWT_SECRET','CHECADOR_ADMIN_PIN_HMAC_SECRET'] as $name) {
            $value=getenv($name); if(is_string($value)&&$value!=='') {$other[]=$value; $decoded=base64_decode($value,true);if(is_string($decoded))$other[]=$decoded;}
        }
        foreach(['RAW_PUNCH_KEY_RING','CHECADOR_DEVICE_OPERATION_HMAC_KEY_RING','CHECADOR_TEMPORARY_ALERT_HMAC_KEY_RING','CHECADOR_TEMPORARY_ALERT_PAYLOAD_HMAC_KEY_RING'] as $name) {
            $raw=getenv($name);if($raw===false||$raw==='')continue;
            $values=json_decode($raw,true);if(!is_array($values)||!$values)throw new TemporaryAccessIssuanceDenied('TEMPORARY_PIN_UNAVAILABLE',503,'TEMPORARY_V11_KEY_UNAVAILABLE');
            foreach($values as $value) {if(!is_string($value)||$value==='')throw new TemporaryAccessIssuanceDenied('TEMPORARY_PIN_UNAVAILABLE',503,'TEMPORARY_V11_KEY_UNAVAILABLE');$other[]=$value;$decoded=base64_decode($value,true);if(is_string($decoded))$other[]=$decoded;}
        }
        foreach($ring['keys'] as $key)foreach($other as $value)if(hash_equals($key,$value))throw new TemporaryAccessIssuanceDenied('TEMPORARY_PIN_UNAVAILABLE',503,'TEMPORARY_V11_KEYS_NOT_SEPARATE');
        return $ring;
    }
}
