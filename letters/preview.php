<?php
/**
 * Live preview for letters/edit.php and letters/settings.php: draws the
 * posted, unsaved letter (or a sample one) on the A4 sheet. Writes nothing.
 *
 *   POST letter fields          → that letter with the saved letterhead
 *   POST sample=1 + cfg[...]    → a sample letter with the unsaved letterhead
 *                                 (cfg is honoured only for letters.settings)
 *        + sample_doctor=ID     → signed with that doctor's block as typed in
 *                                 doc[ID][signer_…] and their saved signature
 *   lang=ku|en|ar               → the language of either
 */

require_once __DIR__ . '/_bootstrap.php';
letters_require('letters.create', 'letters.settings');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}
Csrf::require();

$cfg = $letters->settings();
if (!empty($_POST['cfg']) && is_array($_POST['cfg']) && $perm->can('letters.settings')) {
    foreach ($_POST['cfg'] as $key => $value) {
        // Image file names only change through an upload on save.
        if (array_key_exists($key, $cfg) && !in_array($key, OfficialLetter::ASSETS, true) && is_string($value)) {
            $cfg[$key] = $value;
        }
    }
    $cfg = OfficialLetter::sanitizeSettings($cfg);
}

$field = function (string $key, string $placeholder = '') {
    $v = trim(str_replace(["\r\n", "\r"], "\n", (string)($_POST[$key] ?? '')));
    return $v !== '' ? $v : $placeholder;
};

$lang = OfficialLetter::lang($_POST['lang'] ?? null);
if (!empty($_POST['sample'])) {
    // The kind of letter the sheet was designed for.
    $sampleText = [
        'en' => [
        'recipient' => 'To: [Name of the bank], Erbil branch',
        'subject'   => 'Support letter',
        'body'      => 'This is to certify that Dr. [full name] works at our clinic as a specialist in oral diagnosis, with a monthly salary of [amount] Iraqi dinars. This letter was issued at the doctor\'s own request.',
        ],
        'ar' => [
        'recipient' => 'إلى بنك [اسم البنك] فرع اربيل',
        'subject'   => 'كتاب تأييد',
        'body'      => 'نؤيد لكم بأن الدكتور [الاسم الكامل] يعمل في عيادتنا كطبيب اختصاصي تشخيص امراض الفم و الأسنان بمرتب شهري قدره [المبلغ] دينار عراقي، و لاجله زودناه بهذا التأييد.',
        ],
        'ku' => [
        'recipient' => 'بۆ بەڕێوەبەرایەتی بانکی [ناوی بانک]، لقی هەولێر',
        'subject'   => 'پشتگیری کارکردن',
        'body'      => 'پشتگیری دەکەین کە دکتۆر [ناوی تەواو] لە کلینیکەکەمان وەک پزیشکی پسپۆڕی نەخۆشییەکانی دەم و ددان کار دەکات، بە مووچەی مانگانەی [بڕ] دیناری عێراقی. ئەم نوسراوە لەسەر داوای خۆی پێدرا.',
        ],
    ][$lang];
    $sampleSigner = [
        'ku' => ['ناوی واژۆکەر', 'خاوەن و نوێنەری ڕێپێدراو'],
        'en' => ['Signer Name', "Owner and Authorized Representative\n" . Branding::nameEn()],
        'ar' => ['اسم الموقّع', 'المالك والممثل المخوّل'],
    ][$lang];
    $date = date('Y-m-d');
    $L = [
        'design'         => 'modern',
        'letter_number'  => OfficialLetter::formatNumber($cfg['letter_number_format'], 12, $date),
        'letter_date'    => $date,
        'greeting'       => OfficialLetter::defaultText($cfg, 'greeting', $lang),
        'closing'        => OfficialLetter::defaultText($cfg, 'closing', $lang),
        'signer_name'    => OfficialLetter::defaultText($cfg, 'signer_name', $lang) ?: $sampleSigner[0],
        'signer_title'   => OfficialLetter::defaultText($cfg, 'signer_title', $lang) ?: $sampleSigner[1],
        'show_signature' => 1,
        'show_seal'      => 1,
    ] + $sampleText;
    // The doctor whose block is being written in the settings.
    $sampleDoctor = (int)($_POST['sample_doctor'] ?? 0);
    if ($sampleDoctor > 0 && $perm->can('letters.settings')) {
        $typed = is_array($_POST['doc'][$sampleDoctor] ?? null) ? $_POST['doc'][$sampleDoctor] : [];
        $typed = array_map('trim', array_filter($typed, 'is_string'));
        $block = OfficialLetter::signerBlock($typed + ['doctor_name' => 'Doctor Name'], $lang);
        $L['signer_doctor_id'] = $sampleDoctor;
        $L['signer_name'] = $block['name'];
        $L['signer_title'] = $block['title'];
    }
} else {
    $date = OfficialLetter::normalizeDigits($field('letter_date', date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) {
        $date = date('Y-m-d');
    }
    $L = [
        'design'         => 'modern',
        'signer_doctor_id' => (int)($_POST['signer_doctor_id'] ?? 0),
        'letter_number'  => $field('letter_number'),
        'letter_date'    => $date,
        'recipient'      => $field('recipient', '..........'),
        'subject'        => $field('subject', '..........'),
        'reference_text' => $field('reference_text'),
        'greeting'       => $field('greeting'),
        'body'           => $field('body', '........................................'),
        'closing'        => $field('closing'),
        'signer_name'    => $field('signer_name'),
        'signer_title'   => $field('signer_title'),
        'cc_list'        => $field('cc_list'),
        'attachments'    => $field('attachments'),
        'show_signature' => !empty($_POST['show_signature']),
        'show_seal'      => !empty($_POST['show_seal']),
        'lang'           => $lang,
    ];
    $L = $letters->inLanguage($L, $cfg);   // the doctor's title when the field is empty
}
$L['status'] = 'active';
$L['lang'] = $lang;

header('Content-Type: text/html; charset=utf-8');
echo lt_document($L, $cfg, $letters->letterImages($L, $cfg, false), [
    'title'    => 'پێشبینین',
    'preview'  => true,
    'font_css' => asset_url('assets/css/fonts.css'),
] + letters_render_opts($cfg));
