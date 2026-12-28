<?php
/**
 * هەڵبژاردنەکانی CBCT — the X-ray department's own three choices
 *
 * How the five CBCT areas behave for everybody who asks for one: which side is
 * drawn first, whether the jaw is asked, and whether the price follows the
 * number of areas (Settings::XRAY_CBCT_CHOICES, classes/CbctAreas.php). Open to
 * the X-ray department and the admin; the prices themselves stay in
 * admin/xray-pricing.php. Whether a CBCT is asked for by area at all is the
 * admin's switch on «ڕێکخستنەکان ← ئێکسڕەی».
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/Auth.php';
require_once __DIR__ . '/../classes/CbctAreas.php';
require_once __DIR__ . '/../classes/AuditLog.php';

$auth = new Auth();
if (!$auth->isLoggedIn()) {
    header('Location: ' . APP_URL . '/login.php');
    exit;
}
if (!$auth->isXrayDepartment() && !$auth->isAdmin()) {
    header('Location: ' . APP_URL . '/403.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::require();
    foreach (Settings::XRAY_CBCT_CHOICES as $key => $allowed) {
        $new = $_POST[$key] ?? null;
        $old = Settings::cbctChoice($key);
        if (in_array($new, $allowed, true) && $new !== $old) {
            Settings::set($key, $new, 'text', 'هەڵبژاردنی بەشی ئێکسڕەی بۆ CBCT');
            AuditLog::log('settings_xray', 'settings', null, [$key => $old], [$key => $new]);
        }
    }
    header('Location: ' . APP_URL . '/xray/cbct-options.php?saved=1');
    exit;
}

// The small pictures inside the choices
$row = static function (array $areas): string {
    $out = '<span class="co-row" dir="ltr">';
    foreach ($areas as $area) {
        $out .= '<span><b dir="rtl">' . $area['ku'] . '</b><small>' . $area['en'] . '</small></span>';
    }
    return $out . '</span>';
};
$pills = static function (array $names): string {
    return '<span class="co-pills"><span>' . implode('</span><span>', $names) . '</span></span>';
};
$said = static function (string $text): string {
    return '<span class="co-said">' . $text . '</span>';
};

// key => title, question, note, and value => [name, what it means]
$questions = [
    Settings::XRAY_CBCT_ORDER => [
        'icon' => 'fa-arrows-alt-h', 'title' => 'ڕیزی چەپ و ڕاست',
        'ask'  => 'سەیری شاشەی ئامێرەکە بکە و ئەوەیان هەڵبژێرە کە هەمان ڕیزی هەیە.',
        'note' => 'هەمان ڕیز لە فۆڕمی داواکردن، پەڕەی داواکارییەکە و وەسڵی چاپکراویشدا دەردەکەوێت.',
        'choices' => [
            'left'  => ['چەپ لە لای چەپ', $row(CbctAreas::AREAS)],
            'right' => ['ڕاست لە لای چەپ', $row(array_reverse(CbctAreas::AREAS, true))],
        ],
    ],
    Settings::XRAY_CBCT_JAW => [
        'icon' => 'fa-arrows-alt-v', 'title' => 'سەرەوە یان خوارەوە',
        'ask'  => 'لەگەڵ ناوچەکەدا، پرسیاری شەویلگەی سەرەوە یان خوارەوەش بکرێت؟',
        'note' => 'ئەو داواکارییانەی پێشتر نووسراون وەک خۆیان دەمێننەوە.',
        'choices' => [
            'ask'  => ['بەڵێ، بپرسرێت', $pills(array_column(CbctAreas::JAWS, 'ku'))],
            'none' => ['نەخێر، تەنها ناوچەکە بەسە', $said('لە فۆڕم و لەسەر وەسڵەکە تەنها ناوچەکە دەردەکەوێت.')],
        ],
    ],
    Settings::XRAY_CBCT_PRICE => [
        'icon' => 'fa-tags', 'title' => 'نرخی CBCT',
        'ask'  => 'نرخەکە بەپێی چی دابنرێت؟',
        'note' => 'خودی نرخەکان ناگۆڕێن؛ هەر ئەوانەن کە لە لیستی نرخدا دانراون.',
        'choices' => [
            'segment' => ['بەپێی بەش (Segment)', $pills(array_column(XRAY_CBCT_SCOPES, 'ku'))
                . $said('ئەوەی داواکارییەکە دەنووسێت خۆی بەشەکە هەڵدەبژێرێت؛ ژمارەی ناوچەکان نرخ ناگۆڕێت.')],
            'areas'   => ['خۆکار، بەپێی ژمارەی ناوچەکان', $pills(['١ ناوچە = ١ بەش', '٢ ناوچە = ٢ بەش', '٣ یان زیاتر = هەموو دەم'])
                . $said('تەنها بە ڕاپۆرت یان بێ ڕاپۆرت هەڵدەبژێردرێت. سەرەوە و خوارەوەی یەک ناوچە بە یەک دەژمێردرێن.')],
        ],
    ],
];

$pageTitle = 'هەڵبژاردنەکانی CBCT';
$breadcrumb = [
    ['title' => 'ئێکسڕەی', 'url' => APP_URL . '/xray/index.php'],
    ['title' => $pageTitle],
];
require_once __DIR__ . '/../includes/header.php';
?>
<style>
.co-page { max-width: 900px; margin: 0 auto; }
.co-page > h3 { margin: 0 0 4px; font-size: 19px; color: #1f2c38; }
.co-page > p { margin: 0 0 16px; color: #5c6b7a; font-size: 13px; line-height: 1.8; }
.co-card { margin: 0 0 14px; padding: 16px; background: #fff; border: 1px solid #e3e8ee; border-radius: 12px; }
.co-card legend { float: inline-start; width: 100%; padding: 0; font-size: 15px; font-weight: 700; color: #2c3e50; }
.co-card legend i { width: 22px; color: #6a1b9a; }
.co-ask { clear: both; margin: 0; padding: 6px 0 12px; font-size: 13px; color: #455a64; }
.co-choices { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.co-choice { position: relative; display: flex; flex-direction: column; gap: 10px; padding: 14px; border: 2px solid #e0e5ea; border-radius: 10px; cursor: pointer; }
.co-choice:hover { border-color: #b388d6; }
.co-choice:has(input:checked) { border-color: #6a1b9a; background: #faf5fd; }
.co-choice:has(input:focus-visible) { outline: 3px solid #d9c2e8; outline-offset: 2px; }
.co-name { display: flex; align-items: center; gap: 8px; font-size: 14px; font-weight: 700; color: #263545; }
.co-name input { width: 18px; height: 18px; margin: 0; accent-color: #6a1b9a; }
.co-row { display: grid; grid-template-columns: repeat(5, 1fr); gap: 4px; }
.co-row span { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 2px; min-height: 50px; padding: 5px 2px; text-align: center; background: #fff; border: 1.5px solid #d9c2e8; border-radius: 8px; }
.co-row b { font-size: 11.5px; color: #4a148c; }
.co-row small { font-size: 9.5px; color: #7b5a92; }
.co-pills { display: flex; flex-wrap: wrap; gap: 6px; }
.co-pills span { padding: 4px 11px; border-radius: 14px; background: #efe4f7; color: #6a1b9a; font-size: 12px; font-weight: 700; }
.co-said, .co-note { font-size: 12.5px; line-height: 1.8; color: #5c6b7a; }
.co-note { margin: 10px 0 0; }
@media (max-width: 700px) { .co-choices { grid-template-columns: 1fr; } .co-page .btn { width: 100%; justify-content: center; } }
</style>

<div class="co-page">
    <h3>هەڵبژاردنەکانی CBCT</h3>
    <p>ئەم سێ خاڵە بەشی ئێکسڕەی خۆی هەڵیاندەبژێرێت، و بۆ هەموو ئەوانە کار دەکات کە CBCT داوا دەکەن. هەر کاتێک بتەوێت دەیانگۆڕیتەوە.</p>

    <?php if (isset($_GET['saved'])): ?>
    <div class="alert alert-success" data-auto-hide><i class="fas fa-check-circle alert-icon"></i> هەڵبژاردنەکان پاشەکەوتکران</div>
    <?php endif; ?>
    <?php if (!Settings::getBool(Settings::XRAY_CBCT_AREAS)): ?>
    <div class="alert alert-warning"><i class="fas fa-info-circle alert-icon"></i> ئێستا CBCT بە ژمارەی ددان داوا دەکرێت، نەک بە ناوچە؛ بۆیە ئەم هەڵبژاردنانە کار ناکەن تا بەڕێوەبەر لە «ڕێکخستنەکان ← ئێکسڕەی» ناوچەکان چالاک دەکات.</div>
    <?php endif; ?>

    <form method="POST" action="">
        <?php foreach ($questions as $key => $q): $now = Settings::cbctChoice($key); ?>
        <fieldset class="co-card">
            <legend><i class="fas <?= $q['icon'] ?>"></i> <?= $q['title'] ?></legend>
            <p class="co-ask"><?= $q['ask'] ?></p>
            <div class="co-choices">
                <?php foreach ($q['choices'] as $value => [$name, $means]): ?>
                <label class="co-choice">
                    <span class="co-name"><input type="radio" name="<?= $key ?>" value="<?= $value ?>" <?= $now === $value ? 'checked' : '' ?>> <?= $name ?></span>
                    <?= $means ?>
                </label>
                <?php endforeach; ?>
            </div>
            <p class="co-note"><i class="fas fa-info-circle"></i> <?= $q['note'] ?></p>
        </fieldset>
        <?php endforeach; ?>
        <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> پاشەکەوتکردن</button>
    </form>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
