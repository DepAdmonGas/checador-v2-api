-- Portable rollback reference for 2026_10_20_000002.
-- DESTRUCTIVE: drops immutable rejected-attempt audit evidence. Never execute
-- against a populated target without separate approval and data-loss review.

DROP TRIGGER IF EXISTS `tg_op_rh_v2_marcaciones_intentos_auditoria_no_update`;
DROP TRIGGER IF EXISTS `tg_op_rh_v2_marcaciones_intentos_auditoria_no_delete`;
DROP TABLE IF EXISTS `op_rh_v2_marcaciones_intentos_auditoria`;
