<?php
declare(strict_types=1);

require_once __DIR__ . '/shift/ShiftSchedulingAuthorizationService.php';

/** Resolves the existing remote-attendance administrator capability at request time. */
final class RemoteSourcePolicyAuthorizationService
{
    public const MANAGE = 'checador.asistencia.remota.administrar';

    /** @return array{success:bool,code:int,status:string,error:string,authorized_workplaces?:list<int>} */
    public static function authorize(mysqli $db, array $user): array
    {
        $userId = (int)($user['user_id'] ?? 0);
        $positionId = (int)($user['id_puesto'] ?? 0);
        if ($userId < 1 || !in_array($positionId, [Portal3JwtAuthHelper::ENCARGADO_PUESTO_ID, Portal3JwtAuthHelper::DIRECCION_OPERACIONES_PUESTO_ID], true)) {
            return self::failure(403, 'FUNCTION_PERMISSION_DENIED', 'El actor no puede administrar políticas de fuente.');
        }

        try {
            if (!self::grantSchemaSupportsValidity($db)) {
                return self::failure(503, 'AUTH_DEPENDENCY_UNAVAILABLE', 'No se pudo validar la vigencia del permiso administrativo.');
            }
            $now = self::nowUtc($db);
            $userGrant = self::grant($db, 'USER', $userId);
            $effective = $userGrant ?? self::grant($db, 'POSITION', $positionId);
            if ($effective === null || (int)$effective['active'] !== 1 || (int)$effective['granted'] !== 1
                || ($effective['valid_from_utc'] !== null && (string)$effective['valid_from_utc'] > $now)
                || ($effective['valid_until_utc'] !== null && (string)$effective['valid_until_utc'] <= $now)) {
                return self::failure(403, 'FUNCTION_PERMISSION_DENIED', 'El permiso efectivo para administrar asistencia remota no está vigente.');
            }

            $scope = ShiftSchedulingAuthorizationService::resolveStationScope($db, $user);
            if ($scope === []) return self::failure(403, 'STATION_SCOPE_DENIED', 'No fue posible resolver localidades canónicas autorizadas.');
            $departments = ShiftSchedulingAuthorizationService::resolveAutolavadoDepartmentScope($db, $user, $scope);
            $scope = array_values(array_unique(array_merge($scope, $departments)));
            sort($scope, SORT_NUMERIC);
            return ['success'=>true, 'code'=>200, 'status'=>'AUTHORIZED', 'error'=>'', 'authorized_workplaces'=>$scope];
        } catch (Throwable) {
            return self::failure(503, 'AUTH_DEPENDENCY_UNAVAILABLE', 'No fue posible resolver el permiso o alcance administrativo.');
        }
    }

    private static function grantSchemaSupportsValidity(mysqli $db): bool
    {
        $result = $db->query("SELECT COUNT(*) AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_v2_permission_grants' AND COLUMN_NAME IN ('valid_from_utc','valid_until_utc')");
        return $result instanceof mysqli_result && (int)($result->fetch_assoc()['n'] ?? 0) === 2;
    }

    private static function grant(mysqli $db, string $type, int $id): ?array
    {
        $stmt = $db->prepare('SELECT active,granted,valid_from_utc,valid_until_utc FROM op_rh_v2_permission_grants WHERE permission_key=? AND principal_type=? AND principal_id=? LIMIT 1');
        if (!$stmt) throw new RuntimeException('PERMISSION_STORE_UNAVAILABLE');
        $permission = self::MANAGE;
        $stmt->bind_param('ssi', $permission, $type, $id);
        if (!$stmt->execute()) { $stmt->close(); throw new RuntimeException('PERMISSION_STORE_UNAVAILABLE'); }
        $row = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
        return $row;
    }

    private static function nowUtc(mysqli $db): string
    {
        $result = $db->query('SELECT UTC_TIMESTAMP(6) AS now_utc');
        if (!$result instanceof mysqli_result) throw new RuntimeException('PERMISSION_CLOCK_UNAVAILABLE');
        return (string)$result->fetch_assoc()['now_utc'];
    }

    private static function failure(int $code, string $status, string $message): array
    {
        return ['success'=>false, 'code'=>$code, 'status'=>$status, 'error'=>$message];
    }
}
