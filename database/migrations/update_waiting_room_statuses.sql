-- Migration: Update Waiting Room Statuses
-- Adds new status values for better patient management

-- Modify the status column to include new values. at_accounting and at_xray come
-- from 2026_07_10_patient_flow_stages.sql; on a new database this file runs after
-- that one (letters sort after digits) and used to take them away again.
-- Databases that already ran it: 2026_12_28_waiting_room_station_statuses.sql.
ALTER TABLE waiting_room
MODIFY COLUMN status ENUM('waiting', 'called', 'in_treatment', 'in_progress', 'on_hold', 'at_accounting', 'at_xray', 'completed', 'rejected', 'cancelled', 'left') DEFAULT 'waiting';

-- Add check_out_time column for tracking when patient leaves
-- Note: Run this only if the column doesn't exist (check first with SHOW COLUMNS)
-- SHOW COLUMNS FROM waiting_room LIKE 'check_out_time';
ALTER TABLE waiting_room ADD COLUMN check_out_time DATETIME DEFAULT NULL AFTER called_time;
