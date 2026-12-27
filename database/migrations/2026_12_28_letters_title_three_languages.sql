-- نوسراوی فەرمی — Arabic beside Kurdish and English (official_letters.lang =
-- 'ar': العدد / التاريخ / الموضوع on the right), and a doctor's name and title
-- in all three.

ALTER TABLE official_letter_signers ADD COLUMN signer_name_ar VARCHAR(150) NULL AFTER signer_name_en;
ALTER TABLE official_letter_signers ADD COLUMN signer_title_ar TEXT NULL AFTER signer_title_en;

-- Letters written in Arabic so far carried the English words. Arabic script
-- takes two bytes a letter and English one, which tells the two apart (the
-- Kurdish ones are 'ku' already, 2026_12_28_letters_language.sql).
UPDATE official_letters SET lang = 'ar'
 WHERE lang = 'en' AND LENGTH(body) > CHAR_LENGTH(body) * 1.4;
UPDATE official_letter_templates SET lang = 'ar'
 WHERE lang = 'en' AND LENGTH(body) > CHAR_LENGTH(body) * 1.4;

-- Lezan only, as in 2026_12_28_letters_title_lezan_card.sql: Dr. Hersh's card
-- translated line by line into English and Arabic. What the clinic has written
-- itself stays; only an empty field, or the card's own short English line, is
-- filled.
UPDATE official_letter_signers g
  JOIN doctors d ON d.id = g.doctor_id
   SET g.signer_name_en  = COALESCE(NULLIF(g.signer_name_en, ''), 'Dr. Hersh Hassan Sherwani'),
       g.signer_name_ar  = COALESCE(NULLIF(g.signer_name_ar, ''), 'د. هيرش حسن شيرواني'),
       g.signer_title_en = IF(COALESCE(g.signer_title_en, '') IN ('', 'B.D.S., M. Sc (Implantology), M. Sc (Orthodontics), BCD, (ICOI).'),
           'B.D.S., M. Sc (Implantology), M. Sc (Orthodontics), BCD, (ICOI).\n* Master\'s Degree in Dental Implantology - Frankfurt, Germany\n* Board Diploma, International Congress of Oral Implantologists - USA\n* Master\'s Degree in Orthodontics and Aesthetic Dentistry\n* Bachelor\'s Degree in Oral and Dental Medicine and Surgery\n* Lecturer and Trainer at the Swiss Academy of Dental Implantology\n* Experienced in Dental Implants and Prosthetics',
           g.signer_title_en),
       g.signer_title_ar = COALESCE(NULLIF(g.signer_title_ar, ''),
           '* ماجستير في زراعة الأسنان - فرانكفورت - ألمانيا\n* دبلوم بورد الكونغرس الدولي لأطباء زراعة الأسنان - أمريكا\n* ماجستير في تقويم وتجميل الأسنان\n* بكالوريوس في طب وجراحة الفم والأسنان\n* محاضر ومدرب في الأكاديمية السويسرية لزراعة الأسنان\n* خبرة في زراعة وتعويض الأسنان')
 WHERE d.is_active = 1
   AND d.name LIKE '%هێرش%' AND d.name LIKE '%حسن%' AND d.name LIKE '%شێروانی%'
   AND EXISTS (SELECT 1 FROM settings s WHERE s.setting_key = 'clinic_name'    AND s.setting_value LIKE '%لێزان%')
   AND EXISTS (SELECT 1 FROM settings s WHERE s.setting_key = 'clinic_name_en' AND s.setting_value LIKE '%Lezan%');
