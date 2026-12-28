-- Migration: Add 'debt' value to xray_requests.payment_type
-- Date: 2026-04-21
-- Description: New payment option so x-ray requests can be marked as debt
--
-- VARCHAR(30), the type 2026_05_13_xray_request_workflow_tracking.sql gives the
-- column. This was an ENUM without 'dont_cash', and on a new database this file
-- runs after that one (letters sort after digits), so it took 'dont_cash' away
-- again. Databases that already ran it: 2026_12_28_xray_payment_type_dont_cash.sql.

ALTER TABLE xray_requests
    MODIFY COLUMN payment_type VARCHAR(30) NOT NULL DEFAULT 'cash';
