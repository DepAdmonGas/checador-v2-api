# Procedimiento de activación separado

Este documento no autoriza activar production. Requiere aprobación explícita posterior del responsable de operación, API y DBA.

1. Confirmar que el commit API con pin exacto a `admongas_portal` está desplegado y que su hash corresponde al candidato aprobado.
2. Confirmar PRODUCTION_API_02 completa: 66 tablas obligatorias, preflight limpio, DDL aceptado por propietarios y grants de Journey revisados. No ejecutar migraciones desde este paquete.
3. Confirmar que ninguna ejecución Journey productiva concurrente cubre las mismas estaciones/fechas. Elegir normal o source-aware; nunca agendar ambos sobre igual scope.
4. Revisar uid/grupo dedicado, JSON `0600`, policy root, host fingerprint y env `0600 root:root`. Verificar gates y autorizaciones en dos personas.
5. Ejecutar dry-run con el perfil aprobado y revisar sólo el resumen sanitizado. No poner tokens ni DB_PASS en la línea de comandos.
6. Para writes normales, sólo tras aprobación explícita: policy `batch_write_authorized=true`, profile `execution_enabled=true` y `batch_execution_enabled=true`; env gates `CHECADOR_JOURNEY_CLI_EXECUTION_ENABLED`, `CHECADOR_J1_V11_PERSISTENCE_ENABLED`, `CHECADOR_JOURNEY_BATCH_EXECUTION_ENABLED` y `CHECADOR_JOURNEY_BATCH_PRODUCTION_EXECUTION_ENABLED` a `1`.
7. La habilitación del timer (`systemctl enable --now checador-journey-prod.timer`) es una operación posterior separada. Verificar en la primera corrida que la DB, cuenta y server identity coinciden y que el checkpoint aparece sólo bajo el directorio dedicado.

Para `--remote-source` se exige aprobación específica adicional, config remota habilitada, J1 V1.2/J2 source-aware, evidencia y gates production remotos. Cambiar el comando sólo después de elegir ese modo; dejar desactivado el modo normal en el mismo alcance. No habilitar Telegram ni una fuente real por esta guía.
