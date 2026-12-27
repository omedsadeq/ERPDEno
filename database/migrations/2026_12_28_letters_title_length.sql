-- نوسراوی فەرمی — the title lines under a signer's name had room for 255
-- letters, which cut a doctor's card short in the middle of its fifth line.
-- TEXT everywhere they are kept: the doctor's block, the letter, the template.

ALTER TABLE official_letter_signers MODIFY COLUMN signer_title TEXT NULL;
ALTER TABLE official_letter_signers MODIFY COLUMN signer_title_en TEXT NULL;
ALTER TABLE official_letters MODIFY COLUMN signer_title TEXT NULL;
ALTER TABLE official_letter_templates MODIFY COLUMN signer_title TEXT NULL;
