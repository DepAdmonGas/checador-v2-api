-- CHECADOR V2 / INTERLOMAS — POSTCHECK EXCLUSIVAMENTE DE LECTURA
-- Ejecutar después de una futura operación aprobada y revisar junto al mismo
-- preflight, snapshot de IDs y backup. No constituye autorización de reset.

START TRANSACTION READ ONLY;

SELECT DATABASE() AS database_name,
       VERSION() AS server_version,
       CURRENT_USER() AS sql_principal,
       @@hostname AS server_hostname,
       @@port AS tcp_port,
       @@socket AS socket_path,
       @@datadir AS data_directory,
       CASE WHEN DATABASE() = 'bd_admongas_v2_preprod' THEN 'EXPECTED_DATABASE'
            ELSE 'STOP_WRONG_DATABASE' END AS target_check;

-- Repetir la resolución del nombre y el mapping canónico. El mismo conjunto de
-- station_id/workplace_id debe compararse con el preflight aprobado.
SELECT e.id AS station_id, e.numlista, e.nombre AS station_name,
       e.estatus AS station_status, l.id AS workplace_id,
       l.localidad AS locality_name,
       (SELECT COUNT(*) FROM tb_estaciones e2 WHERE e2.numlista=e.numlista) AS station_mapping_count,
       (SELECT COUNT(*) FROM op_rh_localidades l2 WHERE l2.numlista=e.numlista) AS locality_mapping_count
FROM tb_estaciones e
LEFT JOIN op_rh_localidades l ON l.numlista=e.numlista
WHERE LOWER(TRIM(e.nombre)) LIKE '%interlomas%'
   OR LOWER(TRIM(l.localidad)) LIKE '%interlomas%'
ORDER BY e.id, l.id;

-- Guardar estos IDs/estados antes y después y comparar el conjunto completo localmente.
SELECT id AS worker_id, id_estacion AS current_station_id, estado AS personnel_status
FROM op_rh_personal
ORDER BY id;
SELECT COUNT(*) AS total_personnel,
       COUNT(DISTINCT id) AS distinct_personnel_ids
FROM op_rh_personal;

-- Verificar que no se hayan alterado las huellas. Devuelve conteos y huellas de
-- contenido sin exponer plantilla, PIN o credenciales. Usar sólo si las columnas
-- se confirmaron en el preflight real.
SELECT COUNT(*) AS access_rows,
       COUNT(DISTINCT id_personal) AS workers_with_access_rows,
       SUM(huella IS NOT NULL AND CHAR_LENGTH(huella)>0) AS nonempty_templates
FROM op_rh_personal_acceso;

-- Releer los conteos por estación/dispositivo/worker para horarios, jornadas,
-- raw punches, metadata, telemetría, accesos temporales, alertas e incidencias
-- usando exactamente las consultas/bloques del preflight. Comparar resultados
-- con el snapshot previo; no asumir que “cero” es el resultado esperado.

-- Revisar filas de las demás estaciones con los mismos conteos del preflight.
-- Cualquier diferencia fuera del alcance detiene la aceptación.

ROLLBACK;
