/*
 * سەرچاوە مرۆییەکان — واژووی هەردوو لای گرێبەست.
 *
 * Each party signs on the screen (a pad in a dialog, hr/_contract_ui.php);
 * the drawing is kept as a JPEG data URL, as the salary receipt keeps its
 * signature, and printed above the party's name (hr/contract-pdf.php).
 * Changing a signed contract's printed wording clears both signatures
 * (classes/HrContract.php): they agreed to the old text.
 */

ALTER TABLE hr_contracts ADD COLUMN party1_signature MEDIUMTEXT NULL AFTER party1_id_no;
ALTER TABLE hr_contracts ADD COLUMN party1_signed_at DATETIME NULL AFTER party1_signature;
ALTER TABLE hr_contracts ADD COLUMN party2_signature MEDIUMTEXT NULL AFTER party2_id_no;
ALTER TABLE hr_contracts ADD COLUMN party2_signed_at DATETIME NULL AFTER party2_signature;
