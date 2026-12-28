-- بیرخستنەوەی قیست: who was reminded of which agreed day, and by whom, so two
-- people do not write to the same patient.
-- Only a new table; no row and no figure that is already here is changed.
--
-- due_date      the agreed day the message was about
-- cancelled_at  «نەنێردرا»: the message was opened but not sent (kept, not deleted)
CREATE TABLE IF NOT EXISTS debt_reminders (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    patient_id INT UNSIGNED NOT NULL,
    due_date DATE NOT NULL,
    amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    phone VARCHAR(20) NOT NULL,
    sent_by INT UNSIGNED NOT NULL,
    sent_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    cancelled_at DATETIME NULL,
    INDEX idx_patient_due (patient_id, due_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
