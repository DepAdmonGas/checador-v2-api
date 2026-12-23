# FINAL-API-05 — resultados de verificación

Fecha: 2026-12-23. Base: candidato `11ab2e76839cc42e1400e1ede130df6ff9d32357`.

| Prueba | Resultado |
| --- | --- |
| `php tests/v2_journey_batch_processor_tests.php` | 46 PASS. Ventana pura difiere; blocker combinado/íntegro y fallo técnico conservan error; checkpoint y bloqueo de página anterior preservados. |
| `php tests/v2_journey_v11_evaluation_plan_tests.php` | 26 PASS. Ventana futura no es ejecutable; competencia/Level 2 permanecen fail-closed. |
| `tests/run_v2_m11_lateness_batch_mariadb_tests.sh` | PASS en MariaDB 11.8.8 desechable. T01/T03/T04/T05/T06/T07/T08/T09/P01/P02/P05/P07/P10, matriz M11 sintética y nuevos casos de ventana futura. Cleanup confirmado. |
| SQL de PREPROD_FINAL_API_04 + SQL FINAL-API-05 | PASS: parse y ejecución contra esquema sintético compatible; fixture M06 es un stub de parse, no valida disponibilidad real del contrato. |
| `tests/run_v2_journey_batch_day_off_mariadb_tests.sh` | 34 PASS / 0 FAIL. Casos de jornada vecina, ventana futura, ambigüedad, J2 y persistencia protegidos. Cleanup confirmado. |
| `tests/run_remote_capture_migration_isolated_mariadb.sh` | PASS: 5 tablas, 8 triggers, 10 foreign keys, 9 checks, campos RAW y no alteración biométrica. MariaDB 11.8.8 desechable. |
| `tests/run_v2_remote_capture_e2e_isolated_mariadb.sh` | No ejecutada: requiere `../Portal3`, fuera del alcance autorizado. El script termina al resolver esa ruta ausente. No se considera PASS. |
| PHP lint, `bash -n`, `git diff --check` | PASS después de los cambios finales. |

No se instaló ni configuró MariaDB 10.11. No se ejecutaron migraciones sobre bases reales.
