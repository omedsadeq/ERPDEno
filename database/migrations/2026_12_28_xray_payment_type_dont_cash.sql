-- X-ray requests: payment_type must hold 'dont_cash' (پارە لە نەخۆش وەرناگیرێت).
--
-- 2026_05_13_xray_request_workflow_tracking.sql makes the column VARCHAR(30),
-- but on a database built from nothing add_debt_to_xray_payment_type.sql ran
-- after it and turned it back into ENUM('cash','non_cash','debt'). There MySQL
-- refuses a free X-ray request, and it is never saved.
--
-- That older file is corrected too, for new installs; this one is for a
-- database where it has already run. Where the column is VARCHAR already, as
-- in Lezan's, it does nothing.

SET @sql := IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'xray_requests'
      AND COLUMN_NAME = 'payment_type' AND DATA_TYPE = 'enum') = 1,
  'ALTER TABLE xray_requests MODIFY COLUMN payment_type VARCHAR(30) NOT NULL DEFAULT ''cash''',
  'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
