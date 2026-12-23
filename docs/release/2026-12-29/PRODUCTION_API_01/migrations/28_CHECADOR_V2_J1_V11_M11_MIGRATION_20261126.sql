ALTER TABLE op_rh_v2_attendance_policy_versions
  ADD COLUMN early_entry_allowed_minutes SMALLINT UNSIGNED NULL,
  ADD COLUMN duplicate_punch_window_minutes SMALLINT UNSIGNED NULL,
  ADD COLUMN exit_priority_window_minutes SMALLINT UNSIGNED NULL;
