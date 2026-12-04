# Checador V2 — M11 escritura operativa de políticas V1.0

Autorizada expresamente por el propietario para Portal3 y API. Esta adenda complementa los contratos históricos sin modificarlos ni alterar Architecture Freeze.

El escritor HTTP M11 existente admite solicitudes en los entornos operativos. Cada solicitud exige autenticación, permisos efectivos y alcance autorizado de localidad; conserva la transacción, idempotencia, vigencia prospectiva, historial y readback. Portal3 no escribe políticas por SQL.

El cliente puede enviar conjuntamente `early_entry_allowed_minutes` (0–10), `duplicate_punch_window_minutes` (1–10) y `exit_priority_window_minutes` (30–120). El escritor valida, persiste y devuelve los tres para la nueva versión de la localidad. Una solicitud parcial o inválida se rechaza. Si se omiten los tres, se heredan exclusivamente de la última versión válida de esa localidad; si no existe, la operación falla de forma segura. La idempotencia compara los parámetros explícitos. No se introducen valores globales ni se modifican versiones históricas.

La tolerancia, plazo y umbral mantienen sus validaciones y semántica actuales. El alcance no habilita otros endpoints ni modifica el motor o el Lector.
