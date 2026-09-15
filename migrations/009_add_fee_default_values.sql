ALTER TABLE `entity_type_fees`
    ADD COLUMN `default_value` VARCHAR(50) DEFAULT NULL AFTER `name`;