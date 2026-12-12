-- ==========================================================================
-- PHPNuxBill performance indexes (idempotent migration for EXISTING installs)
-- ==========================================================================
-- Run with the mysql/mariadb client against the app database, e.g.:
--   mysql -u root -p phpnuxbill < install/perf_indexes.sql
--
-- Safe to re-run: each index/column is only created when missing
-- (information_schema checks). Fresh installs already contain these in
-- install/phpnuxbill.sql, so they do not need this file.
--
-- Rollback: drop the named indexes, e.g.
--   ALTER TABLE tbl_customers DROP INDEX idx_customers_username; ...
-- (see docs/perf-optimization.md for the full list).
-- ==========================================================================

DELIMITER $$
DROP PROCEDURE IF EXISTS add_index_if_missing $$
CREATE PROCEDURE add_index_if_missing(IN tbl VARCHAR(64), IN idx VARCHAR(64), IN cols VARCHAR(512))
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = tbl AND INDEX_NAME = idx
    ) THEN
        SET @ddl = CONCAT('CREATE INDEX `', idx, '` ON `', tbl, '` (', cols, ')');
        PREPARE stmt FROM @ddl;
        EXECUTE stmt;
        DEALLOCATE PREPARE stmt;
    END IF;
END $$

DROP PROCEDURE IF EXISTS add_column_if_missing $$
CREATE PROCEDURE add_column_if_missing(IN tbl VARCHAR(64), IN col VARCHAR(64), IN definition VARCHAR(512))
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = tbl AND COLUMN_NAME = col
    ) THEN
        SET @ddl = CONCAT('ALTER TABLE `', tbl, '` ADD COLUMN `', col, '` ', definition);
        PREPARE stmt FROM @ddl;
        EXECUTE stmt;
        DEALLOCATE PREPARE stmt;
    END IF;
END $$
DELIMITER ;

-- Referenced by plan.php (batch filter/sort) but missing on older installs.
CALL add_column_if_missing('tbl_voucher', 'batch_name', "varchar(128) NOT NULL DEFAULT '' COMMENT 'print batch (plan.php)'");

CALL add_index_if_missing('tbl_customers', 'idx_customers_username', 'username');
CALL add_index_if_missing('tbl_customers', 'idx_customers_status', 'status');
CALL add_index_if_missing('tbl_customers', 'idx_customers_pppoe_username', 'pppoe_username');

CALL add_index_if_missing('tbl_user_recharges', 'idx_tur_customer_status', 'customer_id, status');
CALL add_index_if_missing('tbl_user_recharges', 'idx_tur_username_status', 'username, status');
CALL add_index_if_missing('tbl_user_recharges', 'idx_tur_status_expiration', 'status, expiration');
CALL add_index_if_missing('tbl_user_recharges', 'idx_tur_plan_id', 'plan_id');
CALL add_index_if_missing('tbl_user_recharges', 'idx_tur_routers_type', 'routers, type');

CALL add_index_if_missing('tbl_transactions', 'idx_tx_username_recharged', 'username, recharged_on');
CALL add_index_if_missing('tbl_transactions', 'idx_tx_user_recharged', 'user_id, recharged_on');
CALL add_index_if_missing('tbl_transactions', 'idx_tx_invoice', 'invoice');
CALL add_index_if_missing('tbl_transactions', 'idx_tx_recharged_on_time', 'recharged_on, recharged_time');
CALL add_index_if_missing('tbl_transactions', 'idx_tx_type_recharged', 'type, recharged_on');
CALL add_index_if_missing('tbl_transactions', 'idx_tx_plan_name', 'plan_name');
CALL add_index_if_missing('tbl_transactions', 'idx_tx_routers', 'routers');

CALL add_index_if_missing('tbl_voucher', 'idx_voucher_code', 'code');
CALL add_index_if_missing('tbl_voucher', 'idx_voucher_plan_status', 'id_plan, status');
CALL add_index_if_missing('tbl_voucher', 'idx_voucher_status_created', 'status, created_at');
CALL add_index_if_missing('tbl_voucher', 'idx_voucher_user', 'user');
CALL add_index_if_missing('tbl_voucher', 'idx_voucher_batch_created', 'batch_name, created_at');

CALL add_index_if_missing('tbl_plans', 'idx_plans_type_enabled', 'type, enabled');
CALL add_index_if_missing('tbl_plans', 'idx_plans_routers_type', 'routers, type');
CALL add_index_if_missing('tbl_plans', 'idx_plans_id_bw', 'id_bw');

CALL add_index_if_missing('tbl_routers', 'idx_routers_name', 'name');

CALL add_index_if_missing('tbl_customers_inbox', 'idx_inbox_customer_read', 'customer_id, date_read');

CALL add_index_if_missing('tbl_payment_gateway', 'idx_pg_user_status', 'user_id, status');
CALL add_index_if_missing('tbl_payment_gateway', 'idx_pg_username', 'username');

-- Referenced by Invoice::saveToDatabase()/getAll() but missing on older installs.
CREATE TABLE IF NOT EXISTS `tbl_invoices` (
  `id` int NOT NULL AUTO_INCREMENT,
  `number` varchar(25) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '',
  `customer_id` int NOT NULL DEFAULT '0',
  `fullname` varchar(100) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '',
  `email` varchar(128) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '',
  `address` mediumtext COLLATE utf8mb4_general_ci,
  `status` varchar(20) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '',
  `due_date` date DEFAULT NULL,
  `filename` varchar(255) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '',
  `amount` varchar(40) COLLATE utf8mb4_general_ci NOT NULL DEFAULT '',
  `data` mediumtext COLLATE utf8mb4_general_ci,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_invoices_number` (`number`),
  KEY `idx_invoices_customer` (`customer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

DROP PROCEDURE IF EXISTS add_index_if_missing;
DROP PROCEDURE IF EXISTS add_column_if_missing;
