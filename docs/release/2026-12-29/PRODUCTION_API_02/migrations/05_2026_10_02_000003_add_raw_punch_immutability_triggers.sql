DELIMITER $$

CREATE TRIGGER `tg_op_rh_v2_marcaciones_crudas_no_update`
BEFORE UPDATE ON `op_rh_v2_marcaciones_crudas`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = 'ERROR: Hard immutability enforced. UPDATE operations are strictly prohibited on op_rh_v2_marcaciones_crudas.';
END$$

CREATE TRIGGER `tg_op_rh_v2_marcaciones_crudas_no_delete`
BEFORE DELETE ON `op_rh_v2_marcaciones_crudas`
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = 'ERROR: Hard immutability enforced. DELETE operations are strictly prohibited on op_rh_v2_marcaciones_crudas.';
END$$

DELIMITER ;
