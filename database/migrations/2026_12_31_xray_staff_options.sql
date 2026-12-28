-- What the X-ray department asked for, as four switches on «ڕێکخستنەکان ← ئێکسڕەی»
-- (Settings::XRAY_SWITCHES). They arrive switched ON; a clinic that does not
-- want one unticks it there. Nothing existing is changed or removed.

-- A CBCT asked for by the machine's five areas (classes/CbctAreas.php). NULL
-- on every older request, which keeps showing its teeth as before.
ALTER TABLE xray_requests ADD COLUMN cbct_jaw VARCHAR(10) NULL AFTER cbct_option;
ALTER TABLE xray_requests ADD COLUMN cbct_areas VARCHAR(100) NULL AFTER cbct_jaw;

INSERT IGNORE INTO settings (setting_key, setting_value, setting_type, description) VALUES
('xray_discount_staff_only', '1', 'boolean', 'داشکاندنی ئێکسڕەی تەنها لای بەشی ئێکسڕەی، ژمێریار و بەڕێوەبەر'),
('xray_staff_settle', '1', 'boolean', 'کارمەندی ئێکسڕەی خۆی پارەی ئێکسڕەی پەسەند دەکات'),
('xray_staff_remove', '1', 'boolean', 'کارمەندی ئێکسڕەی وەسڵی ئێکسڕەی هەڵدەوەشێنێتەوە'),
('xray_cbct_areas', '1', 'boolean', 'CBCT بە پێنج ناوچەی ئامێرەکە داوا دەکرێت، نەک بە ژمارەی ددان');
