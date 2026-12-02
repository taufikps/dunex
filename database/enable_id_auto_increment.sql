-- Run against the application database using MySQL Workbench or the mysql CLI.
-- The procedure preserves each id column's existing integer type and only
-- changes tables whose id is already NOT NULL with a single-column unique key.
DROP PROCEDURE IF EXISTS enable_id_auto_increment;

DELIMITER $$

CREATE PROCEDURE enable_id_auto_increment(IN p_table_name VARCHAR(64))
BEGIN
    DECLARE v_column_count INT DEFAULT 0;
    DECLARE v_column_type VARCHAR(255);
    DECLARE v_data_type VARCHAR(64);
    DECLARE v_is_nullable VARCHAR(3);
    DECLARE v_extra VARCHAR(255);
    DECLARE v_column_default TEXT;
    DECLARE v_column_comment TEXT;
    DECLARE v_unique_index_count INT DEFAULT 0;
    DECLARE v_other_auto_increment_count INT DEFAULT 0;
    DECLARE v_statement TEXT;

    IF p_table_name NOT IN ('purchase_orders', 'invoices') THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'This migration only supports purchase_orders and invoices.';
    END IF;

    SELECT COUNT(*)
    INTO v_column_count
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = p_table_name
      AND COLUMN_NAME = 'id';

    IF v_column_count <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'The selected table does not have exactly one id column.';
    END IF;

    SELECT COLUMN_TYPE, DATA_TYPE, IS_NULLABLE, EXTRA, COLUMN_DEFAULT, COLUMN_COMMENT
    INTO v_column_type, v_data_type, v_is_nullable, v_extra, v_column_default, v_column_comment
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = p_table_name
      AND COLUMN_NAME = 'id';

    IF LOCATE('auto_increment', v_extra) > 0 THEN
        SELECT CONCAT(p_table_name, '.id is already AUTO_INCREMENT.') AS migration_result;
    ELSE
        IF v_data_type NOT IN ('tinyint', 'smallint', 'mediumint', 'int', 'bigint') THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'The id column is not an integer type; no changes were made.';
        END IF;

        IF v_is_nullable <> 'NO' OR v_column_default IS NOT NULL THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'The id column must be NOT NULL with no default; inspect the schema before changing it.';
        END IF;

        SELECT COUNT(*)
        INTO v_unique_index_count
        FROM (
            SELECT INDEX_NAME
            FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = p_table_name
              AND COLUMN_NAME = 'id'
            GROUP BY INDEX_NAME
            HAVING MAX(NON_UNIQUE) = 0
               AND COUNT(*) = 1
               AND MAX(SEQ_IN_INDEX) = 1
        ) AS id_indexes;

        IF v_unique_index_count = 0 THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'The id column needs a single-column PRIMARY KEY or UNIQUE index; no changes were made.';
        END IF;

        SELECT COUNT(*)
        INTO v_other_auto_increment_count
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = p_table_name
          AND COLUMN_NAME <> 'id'
          AND LOCATE('auto_increment', EXTRA) > 0;

        IF v_other_auto_increment_count > 0 THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Another column is already AUTO_INCREMENT; no changes were made.';
        END IF;

        SET v_statement = CONCAT(
            'ALTER TABLE `', p_table_name,
            '` MODIFY COLUMN `id` ', v_column_type,
            ' NOT NULL AUTO_INCREMENT',
            IF(COALESCE(v_column_comment, '') = '', '', CONCAT(' COMMENT ', QUOTE(v_column_comment)))
        );

        SET @enable_id_auto_increment_sql = v_statement;
        PREPARE enable_id_auto_increment_stmt FROM @enable_id_auto_increment_sql;
        EXECUTE enable_id_auto_increment_stmt;
        DEALLOCATE PREPARE enable_id_auto_increment_stmt;

        SELECT CONCAT(p_table_name, '.id is now AUTO_INCREMENT.') AS migration_result;
    END IF;
END$$

DELIMITER ;

CALL enable_id_auto_increment('purchase_orders');
CALL enable_id_auto_increment('invoices');

DROP PROCEDURE enable_id_auto_increment;
