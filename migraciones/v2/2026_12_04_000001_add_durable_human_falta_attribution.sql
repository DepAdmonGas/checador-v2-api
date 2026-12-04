-- B01: durable attribution for an explicit human FALTA confirmation.
-- Additive and forward-only: historical rows remain NULL and are never backfilled.
-- The idempotency key is actor-scoped SHA-256; the raw key is not persisted.
ALTER TABLE op_rh_v2_evaluaciones_administrativas
  ADD COLUMN revisado_por_usuario_id INT NULL DEFAULT NULL
    COMMENT 'ID de tb_usuarios del actor que emitió la decisión humana; NULL si no hubo decisión atribuible'
    AFTER estado_revision_humana,
  ADD COLUMN revisado_por_puesto_id INT NULL DEFAULT NULL
    COMMENT 'Snapshot de tb_usuarios.id_puesto al momento de la decisión humana'
    AFTER revisado_por_usuario_id,
  ADD COLUMN motivo_revision_humana TEXT NULL
    COMMENT 'Motivo expresado por el actor para confirmar FALTA; NULL para evaluaciones ordinarias'
    AFTER revisado_por_puesto_id,
  ADD COLUMN idempotency_key_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL
    COMMENT 'SHA-256 actor-scoped de Idempotency-Key; nunca almacena la clave original'
    AFTER motivo_revision_humana,
  ADD UNIQUE KEY uk_v2_eval_human_falta_idempotency (idempotency_key_hash);

-- This migration is intentionally forward-only. Dropping these audit columns
-- would erase durable human decision provenance; rollback requires an explicit
-- data-retention decision and a separately approved archival procedure.
