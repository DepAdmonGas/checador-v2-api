<?php
declare(strict_types=1);

/** Configuration for the three independent V1.1 features; absent or invalid means denied. */
final class TemporaryAccessV11Configuration
{
    private const GATES = [
        'alerts' => 'CHECADOR_TEMPORARY_ALERTS_ENABLED',
        'direct' => 'CHECADOR_TEMPORARY_DIRECT_ENABLED',
        'pin_only' => 'CHECADOR_TEMPORARY_PIN_ONLY_ENABLED',
    ];

    public static function enabled(string $feature): bool
    {
        return self::readiness($feature)['enabled'];
    }

    /** Safe, non-secret explanation for fail-closed feature-gate diagnostics. */
    public static function readiness(string $feature): array
    {
        if (!isset(self::GATES[$feature])) {
            return ['enabled' => false, 'failure_code' => 'TEMPORARY_V11_FEATURE_UNKNOWN', 'exception_class' => null];
        }
        if (getenv(self::GATES[$feature]) !== '1') {
            return ['enabled' => false, 'failure_code' => 'TEMPORARY_V11_FEATURE_DISABLED', 'exception_class' => null];
        }
        try {
            self::keyRing($feature === 'alerts' ? 'alert' : 'pin_lookup');
            self::limits();
            if (getenv('CHECADOR_TEMPORARY_ALERTS_ENABLED') === '1'
                && (getenv('CHECADOR_TEMPORARY_DIRECT_ENABLED') === '1' || getenv('CHECADOR_TEMPORARY_PIN_ONLY_ENABLED') === '1')) self::distinctKeys();
            return ['enabled' => true, 'failure_code' => null, 'exception_class' => null];
        } catch (Throwable $e) {
            $failureCode = in_array($e->getMessage(), [
                'TEMPORARY_V11_KEY_UNAVAILABLE',
                'TEMPORARY_V11_KEYS_NOT_SEPARATE',
                'TEMPORARY_V11_LIMIT_INVALID',
            ], true) ? $e->getMessage() : 'TEMPORARY_V11_CONFIGURATION_INVALID';
            return ['enabled' => false, 'failure_code' => $failureCode, 'exception_class' => get_class($e)];
        }
    }

    /** @return array{active:string,keys:array<string,string>} */
    public static function keyRing(string $purpose): array
    {
        $names = [
            'alert' => ['CHECADOR_TEMPORARY_ALERT_ACTIVE_KEY_ID', 'CHECADOR_TEMPORARY_ALERT_HMAC_KEY_RING'],
            'pin_lookup' => ['CHECADOR_TEMPORARY_PIN_LOOKUP_ACTIVE_KEY_ID', 'CHECADOR_TEMPORARY_PIN_LOOKUP_HMAC_KEY_RING'],
            'pin_attempt' => ['CHECADOR_TEMPORARY_PIN_ATTEMPT_ACTIVE_KEY_ID', 'CHECADOR_TEMPORARY_PIN_ATTEMPT_HMAC_KEY_RING'],
            'alert_payload' => ['CHECADOR_TEMPORARY_ALERT_PAYLOAD_ACTIVE_KEY_ID', 'CHECADOR_TEMPORARY_ALERT_PAYLOAD_HMAC_KEY_RING'],
        ];
        if (!isset($names[$purpose])) throw new RuntimeException('TEMPORARY_V11_KEY_UNAVAILABLE');
        [$activeName, $ringName] = $names[$purpose];
        $active = getenv($activeName);
        $json = getenv($ringName);
        $values = is_string($json) ? json_decode($json, true) : null;
        if (!is_string($active) || !is_array($values) || $values === [] || !isset($values[$active])) {
            throw new RuntimeException('TEMPORARY_V11_KEY_UNAVAILABLE');
        }
        $keys = [];
        foreach ($values as $id => $encoded) {
            if (!is_string($id) || preg_match('/\A[A-Za-z0-9_-]{1,32}\z/D', $id) !== 1 || !is_string($encoded)) throw new RuntimeException('TEMPORARY_V11_KEY_UNAVAILABLE');
            $key = base64_decode($encoded, true);
            if (!is_string($key) || strlen($key) !== 32) throw new RuntimeException('TEMPORARY_V11_KEY_UNAVAILABLE');
            $keys[$id] = $key;
        }
        return ['active'=>$active, 'keys'=>$keys];
    }

    /** Enforce different bytes across both temporary key families, including retained keys. */
    public static function distinctKeys(): void
    {
        $alert = self::keyRing('alert')['keys'];
        $lookup = self::keyRing('pin_lookup')['keys'];
        foreach ($alert as $a) foreach ($lookup as $b) {
            if (hash_equals($a, $b)) throw new RuntimeException('TEMPORARY_V11_KEYS_NOT_SEPARATE');
        }
    }

    /** Reject any configured reused key, without exposing any secret. */
    public static function assertAlertKeySeparation(string $deviceSecret): void
    {
        $keys = self::keyRing('alert')['keys'];
        $others = [$deviceSecret];
        foreach (['JWT_SECRET', 'CHECADOR_ADMIN_PIN_HMAC_SECRET'] as $name) {
            $secret = getenv($name);
            if (is_string($secret) && $secret !== '') { $others[] = $secret; $decoded = base64_decode($secret, true); if (is_string($decoded)) $others[] = $decoded; }
        }
        foreach (['RAW_PUNCH_KEY_RING', 'CHECADOR_DEVICE_OPERATION_HMAC_KEY_RING', 'CHECADOR_TEMPORARY_PIN_LOOKUP_HMAC_KEY_RING'] as $name) {
            $raw = getenv($name);
            if ($raw === false || $raw === '') continue;
            $ring = json_decode($raw, true);
            if (!is_array($ring) || !$ring) throw new RuntimeException('TEMPORARY_V11_KEY_UNAVAILABLE');
            foreach ($ring as $value) {
                if (!is_string($value) || $value === '') throw new RuntimeException('TEMPORARY_V11_KEY_UNAVAILABLE');
                $others[] = $value;
                $decoded = base64_decode($value, true);
                if (is_string($decoded)) $others[] = $decoded;
            }
        }
        foreach ($keys as $key) foreach ($others as $other) {
            if (hash_equals($key, $other)) throw new RuntimeException('TEMPORARY_V11_KEYS_NOT_SEPARATE');
        }
        if (getenv('CHECADOR_TEMPORARY_ALERT_PAYLOAD_HMAC_KEY_RING') !== false) {
            $payloadKeys = self::keyRing('alert_payload')['keys'];
            foreach ($payloadKeys as $payload) {
                foreach ($keys as $key) if (hash_equals($payload, $key)) throw new RuntimeException('TEMPORARY_V11_KEYS_NOT_SEPARATE');
                foreach ($others as $other) if (hash_equals($payload, $other)) throw new RuntimeException('TEMPORARY_V11_KEYS_NOT_SEPARATE');
            }
        }
    }

    /** Fixed approved bounds; runtime limits may be reduced but never raised. */
    public static function limits(): array
    {
        $result = ['active_authorizations'=>5, 'issuances'=>10, 'issuance_window_seconds'=>600,
            'pin_failures'=>3, 'pin_window_seconds'=>60, 'pin_block_seconds'=>60,
            'challenge_ttl_seconds'=>30, 'alert_ttl_seconds'=>1800, 'challenge_rate'=>10, 'alert_rate'=>10];
        foreach (['active_authorizations'=>'CHECADOR_TEMPORARY_MAX_ACTIVE', 'issuances'=>'CHECADOR_TEMPORARY_MAX_ISSUANCES', 'challenge_rate'=>'CHECADOR_TEMPORARY_CHALLENGE_RATE_LIMIT', 'alert_rate'=>'CHECADOR_TEMPORARY_ALERT_RATE_LIMIT'] as $key => $name) {
            $raw = getenv($name);
            if ($raw === false) continue;
            if (preg_match('/\A[1-9][0-9]*\z/D', $raw) !== 1 || (int)$raw > $result[$key]) throw new RuntimeException('TEMPORARY_V11_LIMIT_INVALID');
            $result[$key] = (int)$raw;
        }
        return $result;
    }
}
