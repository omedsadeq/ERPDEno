-- نوسراوی فەرمی — a letter is written in Kurdish or in English.
--
-- official_letters.lang decides the sheet's own words and their side:
--   ku  ژمارە / بەروار / بابەت on the right, right-to-left
--   en  Number / Date / Subject on the left, left-to-right
-- and which of the signing doctor's two titles goes under the name.
--
-- Until now every sheet had the English words. Letters already written in
-- Kurdish become 'ku'; the others (English, Arabic) stay 'en', as they were
-- printed. Kurdish is told from Arabic by its own vowels (ە ێ ۆ): a name or
-- two in an Arabic text has one or two of them, a Kurdish sentence many.
--
-- A template's lang: NULL = Kurdish, the form's default.

ALTER TABLE official_letters ADD COLUMN lang VARCHAR(2) NULL AFTER design;
UPDATE official_letters
   SET lang = IF(CHAR_LENGTH(CONCAT(subject, ' ', body))
               - CHAR_LENGTH(REPLACE(REPLACE(REPLACE(CONCAT(subject, ' ', body), 'ە', ''), 'ێ', ''), 'ۆ', '')) >= 4,
                 'ku', 'en')
 WHERE lang IS NULL;
ALTER TABLE official_letters MODIFY COLUMN lang VARCHAR(2) NOT NULL DEFAULT 'ku';

ALTER TABLE official_letter_templates ADD COLUMN lang VARCHAR(2) NULL AFTER design;
UPDATE official_letter_templates
   SET lang = 'en'
 WHERE lang IS NULL AND COALESCE(body, '') <> ''
   AND CHAR_LENGTH(body) - CHAR_LENGTH(REPLACE(REPLACE(REPLACE(body, 'ە', ''), 'ێ', ''), 'ۆ', '')) < 4;

-- Every doctor's block in both languages: the name and the title lines
-- (ناونیشان: post, specialty, degree). What was written in English so far
-- (nothing but ASCII) moves to the English side.
ALTER TABLE official_letter_signers ADD COLUMN signer_name_en VARCHAR(150) NULL AFTER signer_name;
ALTER TABLE official_letter_signers ADD COLUMN signer_title_en VARCHAR(255) NULL AFTER signer_title;
UPDATE official_letter_signers
   SET signer_name_en = signer_name, signer_name = NULL, updated_at = updated_at
 WHERE signer_name_en IS NULL AND signer_name <> '' AND LENGTH(signer_name) = CHAR_LENGTH(signer_name);
UPDATE official_letter_signers
   SET signer_title_en = signer_title, signer_title = NULL, updated_at = updated_at
 WHERE signer_title_en IS NULL AND signer_title <> '' AND LENGTH(signer_title) = CHAR_LENGTH(signer_title);
