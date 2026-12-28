<?php
/**
 * «ڕێکخستنەکان ← ئێکسڕەی» — what the X-ray department may do by itself, and how
 * a CBCT is asked for. Included by admin/settings.php, which saves it.
 * The rules behind each switch: Settings::XRAY_SWITCHES, Auth::canDiscountXray /
 * canSettleXray / canRemoveXray, classes/CbctAreas.php.
 */
$xraySwitches = [
    Settings::XRAY_DISCOUNT_STAFF_ONLY => [
        'icon'  => 'fa-percentage',
        'title' => 'داشکاندنی ئێکسڕەی تەنها لای بەشی ئێکسڕەی و ژمێریار بێت',
        'on'    => 'خانەی داشکاندن لای هەموو دکتۆرەکان نامێنێت و نرخەکە وەک خۆی دەڕوات (OPG، Ceph، CBCT، P.A).
                    تەنها کارمەندی ئێکسڕەی، ژمێریار و بەڕێوەبەر دەتوانن دایبشکێنن.',
        'off'   => 'دکتۆریش لە کاتی داواکردندا دەتوانێت داشکاندن بنووسێت.',
    ],
    Settings::XRAY_STAFF_SETTLE => [
        'icon'  => 'fa-cash-register',
        'title' => 'کارمەندی ئێکسڕەی خۆی پارەی ئێکسڕەی پەسەند بکات',
        'on'    => 'لە لیستی ئێکسڕەی و لە پەڕەی هەر داواکارییەک دوگمەی «پەسەندکردنی پارە» هەیە: هەمووی، بەشێکی یان قەرز،
                    لەگەڵ ڕۆژی پارەدان. پارەکە دەچێتە سندوقی ئێکسڕەی. ژمێریار وەک پێشوو دەتوانێت پەسەندی بکات.',
        'off'   => 'تەنها ژمێریار و بەڕێوەبەر لە ناوەندی پەسەندکردن پەسەندی دەکەن.',
    ],
    Settings::XRAY_STAFF_REMOVE => [
        'icon'  => 'fa-ban',
        'title' => 'کارمەندی ئێکسڕەی وەسڵی ئێکسڕەی هەڵبوەشێنێتەوە',
        'on'    => 'هەر وەسڵێکی ئێکسڕەی، پەسەندکراویش، بە نووسینی هۆکار هەڵدەوەشێنرێتەوە. پارە و قەرزەکەی دەگەڕێنەوە،
                    وەسڵەکە ون نابێت: بە دۆخی «هەڵوەشاوە» لە مێژوودا دەمێنێتەوە لەگەڵ ناوی ئەوەی هەڵیوەشاندووەتەوە.',
        'off'   => 'کارمەندی ئێکسڕەی تەنها ئەو داواکارییانە هەڵدەوەشێنێتەوە کە هێشتا پەسەند نەکراون.',
    ],
    Settings::XRAY_CBCT_AREAS => [
        'icon'  => 'fa-crosshairs',
        'title' => 'CBCT بە ناوچە داوا بکرێت، نەک بە ژمارەی ددان',
        'on'    => 'کاتێک CBCT هەڵدەبژێردرێت، لە جیاتی ژمارەی ددانەکان پێنج دوگمەی ئامێرەکە دێن:
                    Left Molar، Left، Incisor، Right، Right Molar، لەگەڵ شەویلگەی سەرەوە یان خوارەوە. لەسەر وەسڵی چاپکراویش هەمان ناوچە دێت.',
        'off'   => 'CBCT وەک جۆرەکانی تر بە ژمارەی ددان داوا دەکرێت.',
    ],
];
?>
<div class="panel-body">
    <form method="POST" action="">
        <input type="hidden" name="action" value="save_settings">
        <input type="hidden" name="return_tab" value="xray">
        <h4 class="mb-3">بەشی ئێکسڕەی</h4>

        <?php foreach ($xraySwitches as $xrayKey => $sw): ?>
        <div class="access-card">
            <div class="access-card-main">
                <div class="access-card-text">
                    <div class="access-card-title">
                        <i class="fas <?= $sw['icon'] ?>"></i> <label for="<?= $xrayKey ?>" style="margin:0;cursor:pointer;"><?= $sw['title'] ?></label>
                    </div>
                    <div class="access-card-desc">
                        <b>چالاک:</b> <?= $sw['on'] ?>
                        <br>
                        <b>ناچالاک:</b> <?= $sw['off'] ?>
                    </div>
                </div>
                <div class="toggle-switch">
                    <input type="hidden" name="settings[<?= $xrayKey ?>]" value="0">
                    <input type="checkbox" id="<?= $xrayKey ?>" name="settings[<?= $xrayKey ?>]" value="1"
                           <?= Settings::getBool($xrayKey) ? 'checked' : '' ?>>
                    <span class="toggle-slider"></span>
                </div>
            </div>
        </div>
        <?php endforeach; ?>

        <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> پاشەکەوتکردن</button>
        <?php if ($auth->isAdmin()): ?>
        <a href="<?= APP_URL ?>/xray/cbct-options.php" class="btn btn-secondary"><i class="fas fa-crosshairs"></i> هەڵبژاردنەکانی CBCT</a>
        <a href="<?= APP_URL ?>/admin/xray-pricing.php" class="btn btn-secondary"><i class="fas fa-tags"></i> نرخەکانی ئێکسڕەی</a>
        <?php endif; ?>
    </form>
</div>
