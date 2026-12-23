-- Cualquier fila bloquea la fase.
SELECT 'server/schema' AS blocker WHERE DATABASE() IS NULL OR VERSION() NOT LIKE '10.11.19-MariaDB%' OR @@collation_database <> 'utf8mb3_general_ci' OR @@foreign_key_checks<>1 OR @@unique_checks<>1 OR @@check_constraint_checks<>1 OR @@read_only<>0 OR @@group_concat_max_len<1048576 OR @@lower_case_table_names<>0
 OR @@innodb_default_row_format<>'dynamic' OR @@default_storage_engine<>'InnoDB'
 OR @@sql_mode<>'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION'
 OR @@character_set_client<>'utf8mb4' OR @@collation_connection<>'utf8mb4_general_ci'
UNION ALL
SELECT 'op_rh_localidades engine/collation' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_localidades' AND ENGINE='InnoDB' AND TABLE_COLLATION='utf8mb3_general_ci')
UNION ALL
SELECT 'op_rh_localidades.id' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_localidades' AND COLUMN_NAME='id' AND COLUMN_TYPE='int(11)' AND COLUMN_KEY='PRI' AND EXTRA='auto_increment' AND IS_NULLABLE='NO')
UNION ALL
SELECT 'op_rh_personal engine/collation' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_personal' AND ENGINE='InnoDB' AND TABLE_COLLATION='utf8mb3_spanish_ci')
UNION ALL
SELECT 'op_rh_personal.id' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_personal' AND COLUMN_NAME='id' AND COLUMN_TYPE='int(11)' AND COLUMN_KEY='PRI' AND EXTRA='auto_increment' AND IS_NULLABLE='NO')
UNION ALL
SELECT 'op_rh_personal_acceso engine/collation' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_personal_acceso' AND ENGINE='InnoDB' AND TABLE_COLLATION='utf8mb3_spanish_ci')
UNION ALL
SELECT 'op_rh_puestos engine/collation' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_puestos' AND ENGINE='InnoDB' AND TABLE_COLLATION='utf8mb3_spanish_ci')
UNION ALL
SELECT 'op_token_telegram engine/collation' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_token_telegram' AND ENGINE='InnoDB' AND TABLE_COLLATION='utf8mb4_general_ci')
UNION ALL
SELECT 'op_token_telegram.id' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_token_telegram' AND COLUMN_NAME='id' AND COLUMN_TYPE='int(11)' AND COLUMN_KEY='PRI' AND EXTRA='auto_increment' AND IS_NULLABLE='NO')
UNION ALL
SELECT 'tb_estaciones engine/collation' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_estaciones' AND ENGINE='InnoDB' AND TABLE_COLLATION='latin1_swedish_ci')
UNION ALL
SELECT 'tb_estaciones.id' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_estaciones' AND COLUMN_NAME='id' AND COLUMN_TYPE='int(11)' AND COLUMN_KEY='PRI' AND EXTRA='auto_increment' AND IS_NULLABLE='NO')
UNION ALL
SELECT 'tb_multiestacion_usuario engine/collation' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_multiestacion_usuario' AND ENGINE='InnoDB' AND TABLE_COLLATION='utf8mb4_unicode_ci')
UNION ALL
SELECT 'tb_multiestacion_usuario.id' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_multiestacion_usuario' AND COLUMN_NAME='id' AND COLUMN_TYPE='int(10) unsigned' AND COLUMN_KEY='PRI' AND EXTRA='auto_increment' AND IS_NULLABLE='NO')
UNION ALL
SELECT 'tb_puestos engine/collation' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_puestos' AND ENGINE='InnoDB' AND TABLE_COLLATION='latin1_swedish_ci')
UNION ALL
SELECT 'tb_puestos.id' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_puestos' AND COLUMN_NAME='id' AND COLUMN_TYPE='int(11)' AND COLUMN_KEY='PRI' AND EXTRA='auto_increment' AND IS_NULLABLE='NO')
UNION ALL
SELECT 'tb_usuarios engine/collation' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_usuarios' AND ENGINE='InnoDB' AND TABLE_COLLATION='latin1_swedish_ci')
UNION ALL
SELECT 'tb_usuarios.id' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_usuarios' AND COLUMN_NAME='id' AND COLUMN_TYPE='int(11)' AND COLUMN_KEY='PRI' AND EXTRA='auto_increment' AND IS_NULLABLE='NO')
UNION ALL
SELECT 'op_rh_puestos.id' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_puestos' AND COLUMN_NAME='id' AND COLUMN_TYPE='int(11)' AND COLUMN_KEY='PRI' AND IS_NULLABLE='NO' AND EXTRA='auto_increment')
UNION ALL
SELECT 'op_rh_personal.id_estacion' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_personal' AND COLUMN_NAME='id_estacion' AND COLUMN_TYPE='int(11)' AND IS_NULLABLE='NO' AND COLUMN_KEY='MUL')
UNION ALL
SELECT 'op_rh_personal_localidad_version engine/collation' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_personal_localidad_version' AND ENGINE='InnoDB' AND TABLE_COLLATION='utf8mb4_unicode_ci')
UNION ALL
SELECT 'op_rh_personal_localidad_version.id' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_personal_localidad_version' AND COLUMN_NAME='id' AND COLUMN_TYPE='int(10) unsigned' AND COLUMN_KEY='PRI' AND EXTRA='auto_increment' AND IS_NULLABLE='NO')
UNION ALL
SELECT 'op_rh_personal_acceso.id' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_personal_acceso' AND COLUMN_NAME='id' AND 1)
UNION ALL
SELECT 'op_rh_personal_acceso.id_personal' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_personal_acceso' AND COLUMN_NAME='id_personal' AND 1)
UNION ALL
SELECT 'op_rh_personal_acceso.huella' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_personal_acceso' AND COLUMN_NAME='huella' AND 1)
UNION ALL
SELECT 'tb_usuarios.estatus' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_usuarios' AND COLUMN_NAME='estatus' AND 1)
UNION ALL
SELECT 'tb_usuarios.id_puesto' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_usuarios' AND COLUMN_NAME='id_puesto' AND 1)
UNION ALL
SELECT 'tb_usuarios.fecha_nacimiento' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_usuarios' AND COLUMN_NAME='fecha_nacimiento' AND 1)
UNION ALL
SELECT 'op_rh_personal.estado' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_personal' AND COLUMN_NAME='estado' AND 1)
UNION ALL
SELECT 'op_rh_personal.puesto' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_personal' AND COLUMN_NAME='puesto' AND 1)
UNION ALL
SELECT 'op_rh_personal.no_colaborador' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_personal' AND COLUMN_NAME='no_colaborador' AND 1)
UNION ALL
SELECT 'op_rh_personal.nombre_completo' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_personal' AND COLUMN_NAME='nombre_completo' AND 1)
UNION ALL
SELECT 'op_rh_puestos.puesto' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_puestos' AND COLUMN_NAME='puesto' AND 1)
UNION ALL
SELECT 'op_rh_localidades.numlista' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_localidades' AND COLUMN_NAME='numlista' AND 1)
UNION ALL
SELECT 'tb_estaciones.numlista' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_estaciones' AND COLUMN_NAME='numlista' AND 1)
UNION ALL
SELECT 'tb_estaciones.nombre' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_estaciones' AND COLUMN_NAME='nombre' AND 1)
UNION ALL
SELECT 'tb_estaciones.estatus' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_estaciones' AND COLUMN_NAME='estatus' AND 1)
UNION ALL
SELECT 'tb_modulos_config.modulo_key' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_modulos_config' AND COLUMN_NAME='modulo_key' AND 1)
UNION ALL
SELECT 'tb_modulos_config.tipo' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_modulos_config' AND COLUMN_NAME='tipo' AND 1)
UNION ALL
SELECT 'tb_modulos_config.tipo_departamento' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_modulos_config' AND COLUMN_NAME='tipo_departamento' AND 1)
UNION ALL
SELECT 'tb_modulos_config.allow_all' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_modulos_config' AND COLUMN_NAME='allow_all' AND 1)
UNION ALL
SELECT 'tb_modulos_config.activo' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_modulos_config' AND COLUMN_NAME='activo' AND 1)
UNION ALL
SELECT 'tb_modulos_config.estaciones_soportadas' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_modulos_config' AND COLUMN_NAME='estaciones_soportadas' AND 1)
UNION ALL
SELECT 'tb_multiestacion_puesto.id_puesto' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_multiestacion_puesto' AND COLUMN_NAME='id_puesto' AND 1)
UNION ALL
SELECT 'tb_multiestacion_puesto.estaciones' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_multiestacion_puesto' AND COLUMN_NAME='estaciones' AND 1)
UNION ALL
SELECT 'tb_multiestacion_puesto.activo' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_multiestacion_puesto' AND COLUMN_NAME='activo' AND 1)
UNION ALL
SELECT 'op_token_telegram.id_usuario' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_token_telegram' AND COLUMN_NAME='id_usuario' AND 1)
UNION ALL
SELECT 'op_token_telegram.chat_id' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_token_telegram' AND COLUMN_NAME='chat_id' AND 1)
UNION ALL
SELECT 'op_token_telegram.estatus' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_token_telegram' AND COLUMN_NAME='estatus' AND 1)
UNION ALL
SELECT 'tb_multiestacion_usuario.id_usuario' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_multiestacion_usuario' AND COLUMN_NAME='id_usuario' AND 1)
UNION ALL
SELECT 'tb_multiestacion_usuario.estaciones' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_multiestacion_usuario' AND COLUMN_NAME='estaciones' AND 1)
UNION ALL
SELECT 'tb_multiestacion_usuario.activo' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tb_multiestacion_usuario' AND COLUMN_NAME='activo' AND 1)
UNION ALL
SELECT 'op_rh_personal_localidad_version.valid_from_utc' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_personal_localidad_version' AND COLUMN_NAME='valid_from_utc' AND 1)
UNION ALL
SELECT 'op_rh_personal_localidad_version.valid_to_utc' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_personal_localidad_version' AND COLUMN_NAME='valid_to_utc' AND 1)
UNION ALL
SELECT 'op_rh_personal_localidad_version.recorded_at_utc' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_personal_localidad_version' AND COLUMN_NAME='recorded_at_utc' AND 1)
UNION ALL
SELECT 'op_rh_personal_localidad_version.supersedes_id' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_personal_localidad_version' AND COLUMN_NAME='supersedes_id' AND 1)
UNION ALL
SELECT 'op_rh_personal_localidad_version.worker_id FK' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_personal_localidad_version' AND COLUMN_NAME='worker_id' AND REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME='op_rh_personal' AND REFERENCED_COLUMN_NAME='id')
UNION ALL
SELECT 'op_rh_personal_localidad_version.workplace_id FK' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_personal_localidad_version' AND COLUMN_NAME='workplace_id' AND REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME='op_rh_localidades' AND REFERENCED_COLUMN_NAME='id')
UNION ALL
SELECT 'op_rh_personal_localidad_version.supersedes_id FK' AS blocker WHERE NOT EXISTS (SELECT 1 FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='op_rh_personal_localidad_version' AND COLUMN_NAME='supersedes_id' AND REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME='op_rh_personal_localidad_version' AND REFERENCED_COLUMN_NAME='id')
UNION ALL
SELECT CONCAT('existing ',TABLE_NAME) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,9)='op_rh_v2_' AND TABLE_NAME NOT IN (
  'op_rh_checador_periodicidad_version',
  'op_rh_v2_portal_remote_attendance_authorization_audit',
  'op_rh_v2_portal_remote_attendance_authorizations',
  'op_rh_v2_portal_worker_identity',
  'op_rh_v2_portal_worker_identity_audit',
  'op_rh_v2_turnos_confirmaciones_periodo')
UNION ALL
SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME IN (
  'tg_op_rh_v2_calculos_jornada_no_delete',
  'tg_op_rh_v2_calculos_jornada_no_update',
  'tg_op_rh_v2_evaluaciones_admin_no_delete',
  'tg_op_rh_v2_evaluaciones_admin_no_update',
  'tg_op_rh_v2_marcaciones_crudas_no_delete',
  'tg_op_rh_v2_marcaciones_crudas_no_update',
  'tg_op_rh_v2_marcaciones_intentos_auditoria_no_delete',
  'tg_op_rh_v2_marcaciones_intentos_auditoria_no_update',
  'tg_op_rh_v2_pareos_jornada_no_delete',
  'tg_op_rh_v2_pareos_jornada_no_update',
  'trg_m06_auth_evidence_no_delete',
  'trg_m06_auth_evidence_no_update',
  'trg_m06_auth_link_no_delete',
  'trg_m06_auth_link_no_update',
  'trg_m06_resp_control_insert_initial',
  'trg_m06_resp_control_no_delete',
  'trg_m06_resp_control_update_successor',
  'trg_m06_resp_position_delete_draft',
  'trg_m06_resp_position_insert_draft',
  'trg_m06_resp_position_update_draft',
  'trg_m06_resp_publication_no_delete',
  'trg_m06_resp_publication_no_update',
  'trg_m06_resp_rule_delete_draft',
  'trg_m06_resp_rule_insert_draft',
  'trg_m06_resp_rule_update_draft',
  'trg_m06_resp_user_delete_draft',
  'trg_m06_resp_user_insert_draft',
  'trg_m06_resp_user_update_draft',
  'trg_m06_resp_version_insert_sequence',
  'trg_m06_resp_version_no_delete',
  'trg_m06_resp_version_publish_only',
  'trg_portal_capture_audit_before_delete',
  'trg_portal_capture_audit_before_update',
  'trg_portal_capture_challenge_before_delete',
  'trg_portal_capture_challenge_before_update',
  'trg_portal_capture_confirm_before_delete',
  'trg_portal_capture_confirm_before_update',
  'trg_portal_capture_operation_before_delete',
  'trg_portal_capture_operation_before_update',
  'trg_source_completeness_before_delete',
  'trg_source_completeness_before_update',
  'trg_source_policy_before_delete',
  'trg_source_policy_before_update')
UNION ALL
SELECT ROUTINE_NAME FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE() AND ROUTINE_NAME='m06_required_trigger_count'
UNION ALL
SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND CONSTRAINT_NAME IN (
  'fk_calculo_source_completeness',
  'fk_coverage_approve_actor',
  'fk_coverage_home_membership',
  'fk_coverage_home_station',
  'fk_coverage_home_workplace',
  'fk_coverage_request_actor',
  'fk_coverage_supersedes',
  'fk_coverage_target_station',
  'fk_coverage_target_workplace',
  'fk_coverage_transition_actor',
  'fk_coverage_worker',
  'fk_disp_estacion_dispositivo',
  'fk_disp_gen_dispositivo',
  'fk_eval_retardo_marcacion',
  'fk_eval_retardo_politica',
  'fk_eval_retardo_segmento',
  'fk_m06_auth_evidence_actor',
  'fk_m06_auth_evidence_grant',
  'fk_m06_auth_evidence_localidad',
  'fk_m06_auth_evidence_policy',
  'fk_m06_auth_evidence_position',
  'fk_m06_auth_evidence_version',
  'fk_m06_auth_link_evidence',
  'fk_m06_auth_link_revision',
  'fk_m06_resp_control_latest',
  'fk_m06_resp_control_localidad',
  'fk_m06_resp_position_catalog',
  'fk_m06_resp_position_rule',
  'fk_m06_resp_publication_actor',
  'fk_m06_resp_publication_grant',
  'fk_m06_resp_publication_position',
  'fk_m06_resp_publication_version',
  'fk_m06_resp_rule_version',
  'fk_m06_resp_user_account',
  'fk_m06_resp_user_rule',
  'fk_m06_resp_version_actor',
  'fk_m06_resp_version_localidad',
  'fk_m06_resp_version_predecessor',
  'fk_m06_resp_version_publisher',
  'fk_m06_revision_authorization_evidence',
  'fk_m06_revision_responsibility_version',
  'fk_marcacion_l2_raw',
  'fk_pareo_level2_evaluation',
  'fk_pareo_source_completeness',
  'fk_portal_capture_audit_actor',
  'fk_portal_capture_audit_operation',
  'fk_portal_capture_challenge_operation',
  'fk_portal_capture_confirm_challenge',
  'fk_portal_capture_confirm_operation',
  'fk_portal_capture_identity',
  'fk_portal_capture_raw',
  'fk_portal_capture_user',
  'fk_portal_capture_worker',
  'fk_portal_capture_workplace',
  'fk_punch_check_event',
  'fk_punch_check_incidence',
  'fk_punch_check_policy',
  'fk_shift_assignment_coverage',
  'fk_shift_read_snapshot_members_header',
  'fk_snapshot_member_raw_punch',
  'fk_snapshot_members_snapshot',
  'fk_source_completeness_policy',
  'fk_source_completeness_shift',
  'fk_source_completeness_worker',
  'fk_source_completeness_workplace',
  'fk_source_policy_actor',
  'fk_source_policy_worker',
  'fk_source_policy_workplace',
  'fk_telemetria_dispositivo',
  'fk_v2_ajuste_anterior',
  'fk_v2_ajuste_calculo',
  'fk_v2_ajuste_shift',
  'fk_v2_asig_plantilla',
  'fk_v2_calc_seg_header',
  'fk_v2_calc_seg_pareo',
  'fk_v2_calculo_jornada_programada',
  'fk_v2_calculo_pareo_jornada',
  'fk_v2_eval_ajuste_adj',
  'fk_v2_eval_ajuste_eval',
  'fk_v2_eval_calculo',
  'fk_v2_eval_incid_app',
  'fk_v2_eval_incid_eval',
  'fk_v2_eval_shift',
  'fk_v2_incid_app_rev',
  'fk_v2_incid_app_shift',
  'fk_v2_incid_rev_maestro',
  'fk_v2_incid_rev_policy_m11',
  'fk_v2_jornada_asignacion',
  'fk_v2_jornada_plantilla',
  'fk_v2_localidad_timezone_localidad',
  'fk_v2_pareo_jornada_programada',
  'fk_v2_pareo_marc_cruda',
  'fk_v2_pareo_marc_header',
  'fk_v2_pareo_marc_segmento',
  'fk_v2_pareo_seg_entrada',
  'fk_v2_pareo_seg_header',
  'fk_v2_pareo_seg_salida',
  'fk_v2_segmentos_plantilla',
  'fk_v2_shift_lineage_local_template',
  'fk_v2_shift_lineage_source_template')
UNION ALL
SELECT CONCAT(t.TABLE_NAME,' PK id exacta')
FROM information_schema.TABLES t
WHERE t.TABLE_SCHEMA=DATABASE()
  AND t.TABLE_NAME IN ('op_rh_puestos','tb_puestos','tb_estaciones','tb_usuarios','op_rh_personal','op_rh_localidades')
  AND NOT EXISTS (
    SELECT 1 FROM information_schema.STATISTICS s
    WHERE s.TABLE_SCHEMA=t.TABLE_SCHEMA AND s.TABLE_NAME=t.TABLE_NAME AND s.INDEX_NAME='PRIMARY'
    GROUP BY s.TABLE_NAME
    HAVING COUNT(*)=1 AND MAX(s.COLUMN_NAME)='id'
  );
