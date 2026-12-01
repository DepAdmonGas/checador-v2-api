# Instrucciones de implementación coordinada V1.1

Las tres instrucciones requieren conciliación y aprobación arquitectónica expresa antes de ejecutarse. Todas refieren exactamente `docs/contracts/CHECADOR_V2_TEMPORARY_ACCESS_DUAL_ORIGIN_CONTRACT_CANDIDATE_V1.1.md`, SHA-256 `b917eb00fbcd1811c1db1d7c1f704ae2d0e02853d5be7c80de02f87e4e446369`.

## A. API

Implementar el contrato compartido aprobado: desafío stateless firmado de 30 segundos con Device Auth, alertas identificadas por (device_id, alert_uuid), rutas administrativas compuestas con control de estación y pruebas de UUID repetido entre dispositivos, emisión directa mediante escritor canónico, política versionada de reemplazo V1.0/V1.1, límites comunes, colisiones bcrypt entre versiones y rotaciones, limitador PIN persistente común, ACK idempotente y respuesta con referencia canónica para PunchEvent existente. Preparar DDL aditivo y gates independientes apagados; preservar binding, Level 2, M11, J1/J2 y seguridad. Probar concurrencia, migración, expiración, recuperación, aislamiento, bloqueo, V1.0 y rollback en MariaDB sintética. No desplegar ni ejecutar DDL operativo sin autorización posterior.

## B. Portal3

Implementar el contrato compartido aprobado en la sección actual de PIN de asistencia, reutilizando CSS, JavaScript y componentes: lectura persistida autorizada que conserve device_id y alert_uuid juntos en controlador, servicio y JavaScript, alertas y contador, asignación y comprobación presencial de colaborador, selección de dispositivo y motivo, emisión directa por API, cancelación expresa auditada y presentación única del PIN. Manejar conflicto, límite y pérdida de ACK sin generar duplicados. Conservar PIN administrativo y no activar el escritor SQL M08. Probar ACL, estaciones, expiración, concurrencia y experiencia visual.

## C. Lector Windows

Implementar el contrato compartido aprobado: tres capturas físicas válidas consecutivas no reconocidas en 60 segundos; solicitar desafío API vinculado al alert UUID y enviar alerta inmediatamente por Device Auth; no guardar ni reenviar alertas offline o tras reinicio; mostrar confirmación sólo tras ACK, permanecer disponible y permitir PIN-only. Construir PunchEvent existente con la referencia canónica devuelta por API, preservando UUID, binding y cola durable de marcaciones. Conservar huellas y PIN administrativo ante 429. Probar límites, expiración de token, ACK perdido, desconexión y regresiones V1.0 con API sintética.
