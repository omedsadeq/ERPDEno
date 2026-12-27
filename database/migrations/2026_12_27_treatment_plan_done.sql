/*
 * ئیشی تەواوبوو on a treatment plan — the same ✓ as on a case
 * (2026_12_27_treatment_done.sql), for work that is still only planned.
 *
 * It belongs to the item until the item moves to a case; the move hands it to
 * the case's row (TreatmentPlan::transferItems), and from then on that row is
 * the one truth on both pages. NULL means "not marked", never "not done".
 */

ALTER TABLE treatment_plan_items ADD COLUMN done_at DATETIME NULL;
ALTER TABLE treatment_plan_items ADD COLUMN done_by INT NULL;
