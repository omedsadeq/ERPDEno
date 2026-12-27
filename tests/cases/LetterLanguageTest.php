<?php // tests/cases/LetterLanguageTest.php — نوسراوی فەرمی in Kurdish, English or Arabic, and the doctor's title under the name
require_once __DIR__ . '/../../classes/OfficialLetter.php';
require_once __DIR__ . '/../../letters/_render.php';

$llDb = fx_db();
$ll = new OfficialLetter();
$llUser = fx_user('admin');
$llCfg = $ll->settings();
/** The visible words of a drawn letter, tags gone. */
$llText = function (array $L) use ($llCfg) {
    $html = '';
    foreach (lt_blocks($L, $llCfg, [], ['design' => 'modern']) as $b) { $html .= $b['html'] . "\n"; }
    return [$html, trim(preg_replace('/\s+/u', ' ', strip_tags(str_replace('</div>', ' ', $html))))];
};
$llDoctor = function (string $name) use ($llDb) {
    return (int)$llDb->insert('doctors', ['name' => $name, 'is_active' => 1]);
};
$llInput = [
    'letter_date' => '2026-12-27', 'letter_number' => '105', 'recipient' => 'لایەنە پەیوەندیدارەکان',
    'subject' => 'پشتگیری چارەسەر کردن', 'body' => 'دڵنیاتان دەکەینەوە کە پێویستی بە چاندنی ددان هەیە.',
];

// ── The sheet's own words ──
$llKu = OfficialLetter::fromInput($llInput + ['lang' => 'ku']);
[$llHtml, $llWords] = $llText($llKu);
$t->assertTrue(strpos($llWords, 'ژمارە : 105') !== false, 'Kurdish: ژمارە : 105');
$t->assertTrue(strpos($llWords, 'بەروار : 27/12/2026') !== false, 'Kurdish: بەروار : 27/12/2026');
$t->assertTrue(strpos($llWords, 'بابەت : پشتگیری چارەسەر کردن') !== false, 'Kurdish: the label comes before the subject');
$t->assertTrue(!preg_match('/Number|Date|Subject/', $llWords), 'Kurdish: no English label is left');
$t->assertTrue(strpos($llHtml, 'class="ltm-meta-ku" dir="rtl"') !== false, 'Kurdish: number and date run right-to-left');
$t->assertTrue(strpos($llHtml, 'class="ltm-subject-rtl" dir="rtl"') !== false, 'Kurdish: the subject runs right-to-left');

$llEn = OfficialLetter::fromInput(['lang' => 'en', 'recipient' => 'To whom it may concern', 'subject' => 'Support letter',
    'body' => 'This is to certify that Zhalya Mirza (ژالیا میرزا) needs implants.', 'reference_text' => 'your letter 45'] + $llInput);
[$llHtml, $llWords] = $llText($llEn);
$t->assertTrue(strpos($llWords, 'Number : 105 Date : 27/12/2026 Subject : Support letter') !== false, 'English: Number, Date, Subject');
$t->assertTrue(!preg_match('/ژمارە|بەروار|بابەت|ئاماژە/u', $llWords), 'English: no Kurdish label is left');
$t->assertTrue(strpos($llWords, 'With reference to your letter 45, This is') !== false, 'English: the reference is in English');
$t->assertTrue(strpos($llHtml, 'class="ltm-p ltm-ltr" dir="ltr"') !== false, 'English: one Kurdish name does not turn the text right-to-left');

$llAr = OfficialLetter::fromInput(['lang' => 'ar', 'recipient' => 'إلى بنك الشرق', 'subject' => 'كتاب تأييد', 'reference_text' => 'كتابكم 45',
    'body' => 'نؤيد لكم بأن الدكتور يعمل في عيادتنا.', 'cc_list' => 'الحسابات'] + $llInput);
[$llHtml, $llWords] = $llText($llAr);
$t->assertTrue(strpos($llWords, 'العدد : 105 التاريخ : 27/12/2026 الموضوع : كتاب تأييد') !== false, 'Arabic: العدد، التاريخ، الموضوع');
$t->assertTrue(strpos($llWords, 'إشارة إلى كتابكم 45، نؤيد') !== false && strpos($llWords, 'نسخة منه إلى:') !== false, 'Arabic: the reference and the copies too');
$t->assertTrue(!preg_match('/ژمارە|بەروار|بابەت|ئاماژە|وێنەیەک|Number|Date|Subject/u', $llWords), 'Arabic: no word of another language is left');
$t->assertTrue(strpos($llHtml, 'class="ltm-meta-ku" dir="rtl"') !== false, 'Arabic: number and date on the right');
foreach (LT_WORDS as $llLang => $llSet) {
    $t->assertSame(array_keys(LT_WORDS['ku']), array_keys($llSet), "$llLang has every word");
    $t->assertTrue(OfficialLetter::defaultText($llCfg, 'greeting', $llLang) !== '' && OfficialLetter::defaultText($llCfg, 'closing', $llLang) !== '', "$llLang has a greeting and a closing");
}
$t->assertSame(array_keys(OfficialLetter::LANGS), array_keys(LT_WORDS), 'the choices are the languages the sheet has words for');

$t->assertSame('ku', OfficialLetter::fromInput($llInput)['lang'], 'no language given: Kurdish');
$t->assertSame('ku', OfficialLetter::fromInput($llInput + ['lang' => 'xx'])['lang'], 'an unknown language: Kurdish');
$t->assertSame('en', OfficialLetter::fromInput(['name' => 'n', 'lang' => 'en'], true)['lang'], 'a template keeps its language');
$llTyped = OfficialLetter::fromInput(['subject' => 'بابەت: پشتگیری'] + $llInput);
$t->assertSame(1, substr_count($llText($llTyped)[1], 'بابەت'), 'a label the writer typed is not printed twice');

// ── The doctor's title, in the letter's language ──
$llDoc = $llDoctor('د.هێرش حسن');
$ll->saveSigner($llDoc, ['signer_name' => 'د. هێرش حسن', 'signer_name_en' => 'Dr. Hersh Hassan',
    'signer_title' => "پسپۆڕی چاندنی ددان\r\nبەڕێوەبەر", 'signer_title_en' => 'Implant Specialist'], null, false, $llUser);
$llRow = null;
foreach ($ll->signers() as $s) { if ($s['doctor_id'] === $llDoc) { $llRow = $s; } }
$t->assertSame(['name' => 'د. هێرش حسن', 'title' => "پسپۆڕی چاندنی ددان\nبەڕێوەبەر"], OfficialLetter::signerBlock($llRow, 'ku'), 'Kurdish block');
$t->assertSame(['name' => 'Dr. Hersh Hassan', 'title' => 'Implant Specialist'], OfficialLetter::signerBlock($llRow, 'en'), 'English block');

$t->assertSame(['name' => 'د. هێرش حسن', 'title' => 'Implant Specialist'], OfficialLetter::signerBlock($llRow, 'ar'), 'no Arabic yet: the Kurdish name, the English title');

$llSaved = $ll->create(['signer_doctor_id' => $llDoc, 'signer_name' => 'د. هێرش حسن', 'signer_title' => "پسپۆڕی چاندنی ددان\nبەڕێوەبەر"] + $llKu, $llCfg, $llUser, true);
$llL = $ll->find($llSaved);
$t->assertSame('ku', $llL['lang'], 'the language is saved with the letter');
$t->assertTrue(strpos($llText($ll->inLanguage($llL, $llCfg))[1], 'د. هێرش حسن پسپۆڕی چاندنی ددان بەڕێوەبەر') !== false, 'the title stands under the name');
$llOther = $ll->inLanguage($llL, $llCfg, 'en');
$t->assertSame(['en', 'Dr. Hersh Hassan', 'Implant Specialist'], [$llOther['lang'], $llOther['signer_name'], $llOther['signer_title']], 'printed in English: the English name and title');
$t->assertSame($llL['body'], $llOther['body'], 'the text itself is never changed');
$t->assertSame('ku', $ll->find($llSaved)['lang'], 'printing in English saves nothing');
$t->assertSame('ku', $ll->inLanguage($llL, $llCfg, ['en'])['lang'], 'a broken ?lang= keeps the letter\'s own');

// A letter written before the doctor had a title gets it once it is written.
$llDoc2 = $llDoctor('د.شوان عصمت');
$llOld = $ll->create(['signer_doctor_id' => $llDoc2, 'signer_name' => 'د.شوان عصمت', 'signer_title' => ''] + $llKu, $llCfg, $llUser, true);
$t->assertSame('', (string)$ll->inLanguage($ll->find($llOld), $llCfg)['signer_title'], 'no title written yet: nothing under the name');
$ll->saveSigner($llDoc2, ['signer_title' => 'پزیشکی ددان'], null, false, $llUser);
$t->assertSame('پزیشکی ددان', $ll->inLanguage($ll->find($llOld), $llCfg)['signer_title'], 'written later: the saved letter shows it');
$llOther = $ll->inLanguage($ll->find($llOld), $llCfg, 'en');
$t->assertSame(['د.شوان عصمت', 'پزیشکی ددان'], [$llOther['signer_name'], $llOther['signer_title']], 'no English written: what there is stays');

// Nothing written makes no row; clearing a written block empties it.
$llDoc3 = $llDoctor('د.دانا');
$ll->saveSigner($llDoc3, ['signer_name' => ' ', 'signer_title_en' => ''], null, false, $llUser);
$t->assertSame(0, (int)$llDb->fetch('SELECT COUNT(*) c FROM official_letter_signers WHERE doctor_id = :d', ['d' => $llDoc3])['c'], 'an empty block is not saved');
$ll->saveSigner($llDoc2, [], null, false, $llUser);
$t->assertSame(null, $llDb->fetch('SELECT signer_title t FROM official_letter_signers WHERE doctor_id = :d', ['d' => $llDoc2])['t'], 'a cleared title is gone');

// ── A whole doctor's card fits, and is drawn like the card ──
$llCard = [
    'ماستەر لە چاندنی ددان - فرانکفۆرت - ئەڵمانیا',
    'دبلۆمی بۆردی کۆنگرێسی نێودەوڵەتی پزیشکانی چاندنی ددان - ئەمریکا',
    'ماستەر لە ڕاستکردنەوە و جوانکاری ددان',
    'بەکالۆریۆس لە پزیشکی و نەشتەرگەری دەم و ددان',
    'وانەبێژ و ڕاهێنەر لە ئەکادیمیای سویسری بۆ چاندنی ددان',
    'شارەزا لە چاندن و لێنانەوەی ددان',
];
$llTitle = '* ' . implode("\n* ", $llCard);
$t->assertTrue(mb_strlen($llTitle) > 255, 'the card is longer than the old limit');
$ll->saveSigner($llDoc, ['signer_title' => $llTitle], null, false, $llUser);
$t->assertSame($llTitle, $llDb->fetch('SELECT signer_title t FROM official_letter_signers WHERE doctor_id = :d', ['d' => $llDoc])['t'], 'all six lines are kept on the doctor');
$llLong = $ll->create(OfficialLetter::fromInput(['signer_doctor_id' => $llDoc, 'signer_name' => 'د.هێرش حسن', 'signer_title' => $llTitle] + $llInput), $llCfg, $llUser, true);
$t->assertSame($llTitle, $ll->find($llLong)['signer_title'], 'and on the letter');
$llTpl = $ll->saveTemplate(OfficialLetter::fromInput(['name' => 'card', 'signer_title' => $llTitle], true), $llUser);
$t->assertSame($llTitle, $ll->findTemplate($llTpl)['signer_title'], 'and on a template');
[$llHtml, $llWords] = $llText($ll->find($llLong));
$t->assertSame(6, substr_count($llHtml, 'class="ltm-bullet"'), 'every starred line has the card\'s mark');
$t->assertTrue(strpos($llWords, '*') === false, 'the star itself is not printed');
$t->assertTrue(strpos($llWords, 'د. هێرش حسن') !== false, 'a space after «د.»');
$t->assertSame([1, 6], [substr_count($llHtml, 'class="ltm-sign-row" align="center"'), substr_count($llHtml, 'class="ltm-sign-row" align="right"')], 'the name in the middle, the starred lines on the right');
$t->assertSame(2, substr_count($llText(['signer_title' => 'بەڕێوەبەر'] + $ll->find($llLong))[0], 'class="ltm-sign-row" align="center"'), 'a line without a star is centred under the name');

// ── Dr. Hersh's card comes with the update in Lezan, and in no other clinic ──
$llMigrations = __DIR__ . '/../../database/migrations/2026_12_28_letters_title_';
$llCardSql = [file_get_contents($llMigrations . 'lezan_card.sql'),
    strstr(file_get_contents($llMigrations . 'three_languages.sql'), 'UPDATE official_letter_signers g')];
$llApply = function () use ($llDb, $llCardSql) { foreach ($llCardSql as $sql) { $llDb->getConnection()->exec($sql); } };
$llCardDoc = $llDoctor('د.هێرش حسن شێروانی');
$llClinic = function (string $ku, string $en) use ($llDb) {
    foreach (['clinic_name' => $ku, 'clinic_name_en' => $en] as $k => $v) {
        $llDb->query("INSERT INTO settings (setting_key, setting_value) VALUES (:k, :v) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)", ['k' => $k, 'v' => $v]);
    }
};
$llBlock = function () use ($llDb, $llCardDoc) {
    return $llDb->fetch('SELECT * FROM official_letter_signers WHERE doctor_id = :d', ['d' => $llCardDoc]) ?: null;
};
$llBefore = array_column($llDb->fetchAll("SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('clinic_name', 'clinic_name_en')"), 'setting_value', 'setting_key');
foreach ([['سەنتەری ڕێوان', 'Rewan Dental Clinics'], ['سەنتەری ڕێوان', 'Lezan Dental Clinics'], ['سەنتەری لێزان', 'Rewan Dental Clinics']] as $llOtherClinic) {
    $llClinic(...$llOtherClinic);
    $llApply();
    $t->assertSame(null, $llBlock(), 'nothing is written in ' . implode(' / ', $llOtherClinic));
}
$llClinic('سەنتەری لێزان', 'Lezan Dental Clinics');
$ll->saveSigner($llCardDoc, ['signer_title' => mb_substr($llTitle, 0, 230)], null, false, $llUser);   // cut, as it was typed
$llApply();
$llNow = $llBlock();
$t->assertSame($llTitle, $llNow['signer_title'], 'Lezan: all six Kurdish lines');
$t->assertSame([6, 6], [substr_count($llNow['signer_title_en'], '* '), substr_count($llNow['signer_title_ar'], '* ')], 'the same six in English and Arabic');
$t->assertTrue(strpos($llNow['signer_title_en'], "B.D.S., M. Sc (Implantology), M. Sc (Orthodontics), BCD, (ICOI).\n* Master's Degree in Dental Implantology") === 0, 'the English card line stands first');
$t->assertSame(['Dr. Hersh Hassan Sherwani', 'د. هيرش حسن شيرواني'], [$llNow['signer_name_en'], $llNow['signer_name_ar']], 'and the name in both');
$ll->saveSigner($llCardDoc, ['signer_name_en' => 'Dr. H. Sherwany', 'signer_title_en' => 'Implantologist', 'signer_title_ar' => 'طبيب أسنان'] + $llNow, null, false, $llUser);
$llApply();
$t->assertSame(['Dr. H. Sherwany', 'Implantologist', 'طبيب أسنان'], [$llBlock()['signer_name_en'], $llBlock()['signer_title_en'], $llBlock()['signer_title_ar']], 'what the clinic wrote itself stays');
$llClinic($llBefore['clinic_name'] ?? '', $llBefore['clinic_name_en'] ?? '');

// ── The PDF, in both ──
require_once APP_ROOT . '/vendor/autoload.php';
foreach (['ku', 'en', 'ar'] as $llLang) {
    $llPdf = lt_pdf($ll->inLanguage($llL, $llCfg, $llLang), $llCfg, [], ['font_dir' => APP_ROOT . '/fonts/NRT Font'])->Output('', \Mpdf\Output\Destination::STRING_RETURN);
    $t->assertTrue(strpos($llPdf, '%PDF') === 0 && strlen($llPdf) > 5000, "PDF in $llLang");
}
