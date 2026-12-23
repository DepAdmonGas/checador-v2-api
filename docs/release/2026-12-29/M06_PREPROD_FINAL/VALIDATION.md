# Validación CHECADOR-M06-PREPROD-FINAL

## Evidencia

- SHA-256 de `M06_PREPROD_EVIDENCE.json`: `d93684bdaaf5f6b77e314ccdba534b43c7e51a7200d5c0192f3870cc0b11c1f9` — verificado.
- Tres registros exactos; metadata contiene timing, evento, tabla, orden, DEFINER, SQL_MODE, charset/collations y cuerpo.
- Cada `SHA2(ACTION_STATEMENT,256)` coteja con el hash suministrado. Los tres SHA-256 compuestos calculados con la canonicalización de `repair_m06.py` coinciden con los valores del JSON. El texto pegado de la solicitud transcribe el SHA2 del tercer cuerpo con 65 caracteres (`...aee677c74...`); es inválido como SHA-256. El `PLESK_API02.txt` fuente y el cuerpo del JSON coinciden en el valor válido de 64 caracteres `...aee50475...`, que usa este paquete.
- Cuerpos defectuosos iguales a las referencias reconstruidas desde la migración 37. SHA-256 de `reference/M06_MIGRATION_37.sql`: `167e7efd477372bb950ddc2b15252c3fd46f3c1ffd35f27fe856f63c06237bcb`.
- La corrección cambia exclusivamente `r.id_rule` del alias `r` a `r.id`. `OLD.id_rule` y `NEW.id_rule` permanecen intactos. DEFINER, SQL_MODE, charset, collations, acción, tabla y orden se mantienen.

| Trigger | SHA2 original del cuerpo | Firma compuesta del JSON |
|---|---|---|
| `trg_m06_resp_position_update_draft` | `45ef6356fcd631f9b5ab6c35c37ace11b313c8a89299b6d096c11266adf98c1b` | `f77a1b51565ab41e77b34266596aa18236269c767840c949b24570785fd7ad4a` |
| `trg_m06_resp_user_delete_draft` | `0c8cd38dfb6657562d0fb0a5aac5f6e2a5e108d65ec763f122425e95b7aaebdc` | `b8307f8eb0874d9e5c5720580ecd089c2423be4d10296b5e2fd1025a710b691d` |
| `trg_m06_resp_user_update_draft` | `a86c99876484d7d24da57120434868b6115264198ffe62aee50475befa4a94c7` | `181570b430f5e1c9a540621e4bff9367768a16b345eb010284e310a5c59e6668` |

## MariaDB aislada

`test_isolated.py` recreó los cuerpos originales en MariaDB 10.11.19 dentro de Podman rootless, sin red. Resultado observado: `ORIGINAL_1054_REPRODUCED=3/3 PASS`, `PARTIAL_RECOVERY=PASS`, `NEGATIVE_TESTS=9 PASS`, `TOTAL_ASSERTIONS=27 PASS`. Incluyó:

- 1054 reproducido en las dos actualizaciones y el borrado antes de reparar;
- DRAFT permite actualizar puestos, actualizar usuarios y borrar usuarios;
- cinco intentos de alterar o mover selecciones publicadas se rechazan;
- captura 0600 con los tres SHOW CREATE antes del primer DDL;
- recuperación simulada de un trigger corregido, uno ausente y uno original;
- repetición reconocida sin emitir DDL cuando los tres ya están corregidos;
- rechazo de metadata/body/firma alterados, entorno equivocado, versión equivocada, trigger competidor y definición divergente;
- verificación de que las filas de fixture y un trigger M06 ajeno al cambio se conservan.

No se abrió Plesk ni se consultó o modificó la base real. La reparación productiva no se ejecutó. El preflight real por socket sigue siendo obligatorio en la ventana supervisada, inmediatamente antes de cualquier aplicación manual.
