-- Waiting room: status must hold 'at_accounting' and 'at_xray', the two
-- stations a patient is sent to.
--
-- 2026_07_10_patient_flow_stages.sql adds them, but on a database built from
-- nothing update_waiting_room_statuses.sql ran after it and put the shorter
-- list back. There a patient sent to X-ray or to the accountant is not queued,
-- and no error is shown (PatientFlow fails quietly).
--
-- That older file is corrected too, for new installs; this one is for a
-- database where it has already run. Where both are there already, as in
-- Lezan's, it does nothing.

SET @sql := IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'waiting_room' AND COLUMN_NAME = 'status'
      AND (COLUMN_TYPE NOT LIKE '%at_accounting%' OR COLUMN_TYPE NOT LIKE '%at_xray%')) = 1,
  'ALTER TABLE waiting_room MODIFY COLUMN status ENUM(''waiting'', ''called'', ''in_treatment'', ''in_progress'', ''on_hold'', ''at_accounting'', ''at_xray'', ''completed'', ''rejected'', ''cancelled'', ''left'') DEFAULT ''waiting''',
  'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
