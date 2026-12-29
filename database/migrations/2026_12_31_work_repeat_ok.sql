/*
 * ئیشی دووبارە — the same work entered again on another receipt of the case
 * (classes/WorkRepeat.php).
 *
 * repeat_ok_at / repeat_ok_by: someone said this row is real, separate work —
 * the doctor when the case page asked «هەمان ئیشە یان ئیشێکی نوێیە؟», or
 * whoever checked it on work-repeats.php. NULL means nobody has said so yet.
 *
 * They are apart from the money: no total, receipt or debt reads them.
 */

ALTER TABLE case_treatments ADD COLUMN repeat_ok_at DATETIME NULL;
ALTER TABLE case_treatments ADD COLUMN repeat_ok_by INT NULL;
