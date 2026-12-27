-- نوسراوی فەرمی — Lezan only: Dr. Hersh Hassan Sherwani's title lines, as they
-- stand on his card, go under his name on the official letters (Kurdish and
-- English). Asked for by the clinic on 2026-12-27.
--
-- Every clinic runs this same file, so it looks at the clinic's own name
-- first (admin/settings.php «ناسنامە»): the Kurdish and the English name must
-- both be Lezan's. In Rewan, or anywhere else, it does nothing. It runs once;
-- after that the lines are edited on letters/settings.php like any doctor's.
--
-- The Kurdish lines replace what was typed there (cut short by the old
-- 255-letter limit). English lines already written stay.

INSERT INTO official_letter_signers (doctor_id, signer_title, signer_title_en)
SELECT d.id,
       '* ماستەر لە چاندنی ددان - فرانکفۆرت - ئەڵمانیا\n* دبلۆمی بۆردی کۆنگرێسی نێودەوڵەتی پزیشکانی چاندنی ددان - ئەمریکا\n* ماستەر لە ڕاستکردنەوە و جوانکاری ددان\n* بەکالۆریۆس لە پزیشکی و نەشتەرگەری دەم و ددان\n* وانەبێژ و ڕاهێنەر لە ئەکادیمیای سویسری بۆ چاندنی ددان\n* شارەزا لە چاندن و لێنانەوەی ددان',
       'B.D.S., M. Sc (Implantology), M. Sc (Orthodontics), BCD, (ICOI).'
  FROM doctors d
 WHERE d.is_active = 1
   AND d.name LIKE '%هێرش%' AND d.name LIKE '%حسن%' AND d.name LIKE '%شێروانی%'
   AND EXISTS (SELECT 1 FROM settings s WHERE s.setting_key = 'clinic_name'    AND s.setting_value LIKE '%لێزان%')
   AND EXISTS (SELECT 1 FROM settings s WHERE s.setting_key = 'clinic_name_en' AND s.setting_value LIKE '%Lezan%')
ON DUPLICATE KEY UPDATE
       signer_title    = VALUES(signer_title),
       signer_title_en = COALESCE(NULLIF(official_letter_signers.signer_title_en, ''), VALUES(signer_title_en));
