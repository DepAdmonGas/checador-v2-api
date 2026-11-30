-- Synthetic T09 schema only; execute after creating an empty isolated baseline.
-- The owner confirmed this legacy column is NOT NULL with no explicit default,
-- separate index, UNIQUE constraint, or foreign key.
ALTER TABLE op_rh_personal ADD COLUMN no_colaborador INT(11) NOT NULL;
