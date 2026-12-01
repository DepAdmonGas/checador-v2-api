<?php
declare(strict_types=1);

/** Stateless alert freshness proof. Callers must independently enforce Device Auth. */
final class TemporaryAccessAlertChallengeV11
{
    private static function key(string $keyId): string
    {
        $ring = json_decode((string) getenv('CHECADOR_TEMPORARY_ALERT_HMAC_KEY_RING'), true);
        if (preg_match('/\A[A-Za-z0-9_-]{1,32}\z/D', $keyId) !== 1 || !is_array($ring)
            || !isset($ring[$keyId]) || !is_string($ring[$keyId])) {
            throw new RuntimeException('TEMPORARY_ALERT_KEY_UNAVAILABLE');
        }
        $key = base64_decode($ring[$keyId], true);
        if (!is_string($key) || strlen($key) !== 32) throw new RuntimeException('TEMPORARY_ALERT_KEY_UNAVAILABLE');
        return $key;
    }

    private static function validUuid(string $uuid): bool
    {
        return preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', $uuid) === 1;
    }

    public static function issue(int $deviceId, int $stationId, string $alertUuid, int $now): string
    {
        if ($deviceId < 1 || $stationId < 1 || !self::validUuid($alertUuid) || $now < 1) throw new InvalidArgumentException('INVALID_ALERT_SCOPE');
        $id = (string) getenv('CHECADOR_TEMPORARY_ALERT_ACTIVE_KEY_ID');
        $payload = ['v'=>1, 'purpose'=>'CREATE_BIOMETRIC_ALERT', 'device'=>$deviceId,
            'station'=>$stationId, 'alert_uuid'=>$alertUuid, 'iat'=>$now, 'exp'=>$now + 30, 'kid'=>$id];
        $encoded = rtrim(strtr(base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        $signature = hash_hmac('sha256', "temporary-alert-challenge-v1\0" . $encoded, self::key($id), true);
        return $encoded . '.' . rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    }

    public static function verify(string $token, int $deviceId, int $stationId, string $alertUuid, int $now): bool
    {
        if (strlen($token) > 2048 || preg_match('/\A([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]{43})\z/D', $token, $m) !== 1) return false;
        $json = base64_decode(strtr($m[1], '-_', '+/'), true);
        $p = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($p) || array_keys($p) !== ['v','purpose','device','station','alert_uuid','iat','exp','kid']
            || $p['v'] !== 1 || $p['purpose'] !== 'CREATE_BIOMETRIC_ALERT'
            || $p['device'] !== $deviceId || $p['station'] !== $stationId
            || !is_string($p['alert_uuid']) || !self::validUuid($p['alert_uuid']) || !hash_equals($p['alert_uuid'], $alertUuid)
            || !is_int($p['iat']) || !is_int($p['exp']) || $p['iat'] < 1 || $p['iat'] > $now
            || $p['exp'] !== $p['iat'] + 30 || $now >= $p['exp'] || !is_string($p['kid'])) return false;
        try { $key = self::key($p['kid']); } catch (RuntimeException $e) { return false; }
        $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', "temporary-alert-challenge-v1\0" . $m[1], $key, true)), '+/', '-_'), '=');
        return hash_equals($expected, $m[2]);
    }
}
