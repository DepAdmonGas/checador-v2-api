-- Únicamente datos sintéticos del contenedor.
INSERT INTO op_rh_v2_dispositivos(uuid_dispositivo,id_estacion,nombre) VALUES ('fixture',1,'fixture');
INSERT INTO op_rh_v2_marcaciones_crudas(event_uuid,id_dispositivo,referencia_externa_personal,source_timestamp_raw,recibido_at_utc)
 VALUES ('fixture',1,'synthetic','2026-01-01 00:00:00','2026-01-01');
INSERT INTO op_rh_v2_marcaciones_intentos_auditoria(attempt_uuid,id_dispositivo,id_estacion_resuelta,referencia_externa_personal,event_type,rejection_reason,inferred_direction,attempt_timestamp_local,payload_sha256,recibido_at_utc)
 VALUES ('fixture',1,1,'fixture','fixture','fixture','fixture','2026-01-01',REPEAT('a',64),'2026-01-01');
INSERT INTO op_rh_v2_jornadas_programadas(id_personal,id_estacion,fecha_jornada_local) VALUES(1,1,'2026-01-01');
INSERT INTO op_rh_v2_pareos_jornada(id_jornada_programada,id_personal,id_estacion,fecha_jornada_local,estado_pareo)
 VALUES(1,1,1,'2026-01-01','UNMATCHED_NO_PUNCHES');
INSERT INTO op_rh_v2_calculos_jornada(id_jornada_programada,id_pareo_jornada,id_personal,id_estacion,fecha_jornada_local,estado_calculo,fingerprint_ejecucion)
 VALUES(1,1,1,1,'2026-01-01','UNMATCHED_NO_PUNCHES',REPEAT('b',64));
INSERT INTO op_rh_v2_evaluaciones_administrativas(id_jornada_programada,id_calculo_jornada,id_personal,id_estacion,fecha_jornada_local,estado_evaluacion,fingerprint_ejecucion)
 VALUES(1,1,1,1,'2026-01-01','REVIEW_REQUIRED',REPEAT('c',64));
INSERT INTO op_rh_v2_comparaciones_encabezado(id_evaluacion_administrativa,id_personal,id_estacion,fecha_jornada_local,categoria_resultado,fingerprint_ejecucion)
 VALUES(1,1,1,'2026-01-01','NOT_COMPARABLE',REPEAT('d',64));
