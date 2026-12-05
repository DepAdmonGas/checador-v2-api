-- Additive F02 provenance. Apply only after schema and privilege preflight.
ALTER TABLE op_rh_v2_pareos_jornada
  ADD COLUMN id_level2_window_evaluation BIGINT UNSIGNED NULL,
  ADD CONSTRAINT fk_pareo_level2_evaluation
    FOREIGN KEY (id_level2_window_evaluation)
    REFERENCES op_rh_v2_level2_window_evaluations (id)
    ON DELETE RESTRICT;
