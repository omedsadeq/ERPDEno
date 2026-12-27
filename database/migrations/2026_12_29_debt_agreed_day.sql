-- ڕۆژی دانەوە: a day agreed for every debt, and the front desk told who owes.
-- Only a new column and a new right, no row and no figure is changed here.
--
-- channel  how a promise was made: 'phone' (a call) or 'desk' (said at the
--          clinic). Both are the patient's latest word about paying, so both are
--          in this one table, but only 'phone' is counted as a call.
-- The debt list reads the money promised on an appointment. A database built from
-- nothing can still miss this column (its own migration sorts before work_type_id
-- exists), and where it is already there this line does nothing.
ALTER TABLE appointments ADD COLUMN promised_amount DECIMAL(10,2) NULL;

ALTER TABLE call_logs
    ADD COLUMN channel VARCHAR(10) NOT NULL DEFAULT 'phone' AFTER called_by;

INSERT IGNORE INTO permission_definitions (permission_key, permission_name, permission_name_ku, category, description) VALUES
('action.debt_alert', 'Debt alert on arrival', 'ئاگادارکردنەوەی قەرز کاتێک نەخۆش دێت', 'actions', 'See who owes money in the waiting room, the new visit window and the appointments, and write the agreed pay-back day');

INSERT IGNORE INTO role_permissions (role, permission_key, is_allowed) VALUES
('receptionist', 'action.debt_alert', 1),
('accountant', 'action.debt_alert', 1);
