/*
 * ئیشی تەواوبوو — the doctor's own ✓ on a piece of work.
 *
 * A case lists all the work agreed on, and its receipt what it costs; neither
 * says which of it has really been done yet. done_at / done_by do, per row (one
 * tooth's work), set and cleared by the doctor or an admin on the case page
 * (CaseManager::setTreatmentsDone).
 *
 * It is apart from the money: no total, receipt or payment reads it.
 * NULL means "not marked", never "not done" — work from before this column
 * stays NULL and is not shown as unfinished.
 */

ALTER TABLE case_treatments ADD COLUMN done_at DATETIME NULL;
ALTER TABLE case_treatments ADD COLUMN done_by INT NULL;
