<?php
/**
 * دەقی گرێبەست — the wording every new contract starts from: the title, the
 * first party, the opening line and the clauses with their placeholders.
 * Changing it changes contracts written from now on; a contract already
 * written keeps its own copy. «گەڕانەوە بۆ دەقی بنەڕەت» brings back the
 * clinic's paper contract as it came.
 *
 * hr.contracts.manage.
 */

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/_employee_ui.php';
require_once __DIR__ . '/_contract_ui.php';
require_once __DIR__ . '/_contract_doc.php';
hr_require('hr.contracts.manage');
$hrNavPage = 'contracts';

$model = new HrContract();
$self = APP_URL . '/hr/contract-template.php';

/** The posted wording as a blank contract, for the preview. */
$blankFrom = function (array $in) use ($model): array {
    $t = $model->template();
    foreach (['title', 'party1_name', 'party1_mobile', 'party1_id_no', 'intro'] as $k) {
        $t[$k] = trim((string)($in[$k] ?? ''));
    }
    $t['clauses'] = array_values(array_filter(array_map(fn($s) => trim((string)$s), (array)($in['clauses'] ?? [])), fn($s) => $s !== ''));
    return hr_contract_blank($t);
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::require();
    $action = (string)($_POST['action'] ?? 'save');
    if ($action === 'preview') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true, 'html' => hr_contract_doc_html($blankFrom($_POST), false)], JSON_UNESCAPED_UNICODE);
        exit;
    }
    try {
        if ($action === 'reset') {
            $model->resetTemplate($hrUserId);
            AuditLog::log('hr_contract_template_reset', 'hr_contract_templates', (int)$model->template()['id']);
            hr_flash('success', 'دەقی گرێبەست گەڕایەوە بۆ دەقی بنەڕەت');
        } else {
            $old = $model->template();
            $model->saveTemplate($_POST, $hrUserId);
            AuditLog::log('hr_contract_template_saved', 'hr_contract_templates', (int)$old['id'], ['clauses' => count($old['clauses'])], ['clauses' => count($model->template()['clauses'])]);
            hr_flash('success', 'دەقی گرێبەست پاشەکەوت کرا — گرێبەستە نوێکان بەم دەقە دەنووسرێن');
        }
    } catch (InvalidArgumentException $e) {
        hr_flash('error', $e->getMessage());
    }
    hr_redirect($self);
}

$t = $model->template();
$v = fn(string $k) => hr_esc((string)($t[$k] ?? ''));
$used = (int)Database::getInstance()->fetch("SELECT COUNT(*) AS n FROM hr_contracts")['n'];

$pageTitle = 'دەقی گرێبەست';
$pageActions = '<a class="btn btn-subtle" href="' . APP_URL . '/hr/contracts.php"><i class="fas fa-arrow-right"></i> گرێبەستەکان</a>'
    . '<a class="btn btn-subtle" href="' . APP_URL . '/hr/contract-pdf.php?blank=1" target="_blank"><i class="fas fa-file-pdf"></i> گرێبەستی بەتاڵ</a>';
$customCSS = $hrBaseCss . $hrEmpCss . $gkCss . $gkEdCss . hr_contract_doc_css(false);
require_once __DIR__ . '/../includes/header.php';
hr_flash_render();
?>
<div class="alert alert-info" style="margin-bottom:14px">
    <i class="fas fa-circle-info alert-icon"></i>
    <div>ئەمە ئەو دەقەیە کە هەموو گرێبەستێکی نوێ پێی دەست پێدەکات. گۆڕینی تەنها گرێبەستە نوێکان دەگرێتەوە<?= $used ? '؛ ئەو ' . $used . ' گرێبەستەی پێشتر نووسراون وەک خۆیان دەمێننەوە' : '' ?>.
    خانە خۆکارەکانی وەک <code dir="ltr" style="white-space:nowrap">{salary}</code> لە هەر گرێبەستێکدا بە زانیاری کارمەندەکە پڕ دەبنەوە.</div>
</div>

<form method="POST" id="gkForm" autocomplete="off" data-preview="<?= hr_esc($self) ?>">
    <?= Csrf::field() ?>
    <input type="hidden" name="action" value="save">
<div class="gk-ed">
<div class="gk-ed-form">
    <div class="hr-sheet">
        <div class="hr-sheet-h"><i class="fas fa-heading"></i> سەردێڕ و سەرەتا</div>
        <div class="hr-formgrid">
            <div class="form-group"><label class="form-label">سەردێڕ</label><input type="text" name="title" class="form-control" maxlength="150" value="<?= $v('title') ?>"></div>
            <div class="form-group" style="grid-column:1/-1"><label class="form-label">دێڕی سەرەتا</label><input type="text" name="intro" class="form-control" maxlength="255" value="<?= $v('intro') ?>"></div>
        </div>
    </div>
    <div class="hr-sheet">
        <div class="hr-sheet-h"><i class="fas fa-user-tie"></i> لایەنی یەکەم <small style="color:#94a3b8;font-weight:600">(بۆ هەموو گرێبەستەکان)</small></div>
        <div class="hr-formgrid">
            <div class="form-group"><label class="form-label">ناو</label><input type="text" name="party1_name" class="form-control" maxlength="150" value="<?= $v('party1_name') ?>"></div>
            <div class="form-group"><label class="form-label">موبایل</label><input type="text" name="party1_mobile" class="form-control" dir="ltr" maxlength="30" value="<?= $v('party1_mobile') ?>"></div>
            <div class="form-group"><label class="form-label">ژمارەی ناسنامە</label><input type="text" name="party1_id_no" class="form-control" dir="ltr" maxlength="50" value="<?= $v('party1_id_no') ?>"></div>
        </div>
    </div>
    <div class="hr-sheet">
        <div class="hr-sheet-h"><i class="fas fa-list-ol"></i> خاڵەکان</div>
        <?php gk_clause_editor($t['clauses'], HrContract::DEFAULT_CLAUSES); ?>
    </div>
    <div class="hr-sheet">
        <div class="hr-sheet-h"><i class="fas fa-sliders"></i> زیاتر</div>
        <label class="gk-check"><input type="checkbox" name="show_meta" value="1" <?= !empty($t['show_meta']) ? 'checked' : '' ?>> گرێبەستە نوێکان ژمارە و ماوەکەیان لەژێر سەردێڕ چاپ بکەن</label>
    </div>
</div>
<aside class="gk-ed-prev" aria-label="پێشبینینی گرێبەست">
    <div class="gk-ed-prev-h"><i class="fas fa-eye"></i> پێشبینین — گرێبەستی بەتاڵ <span class="sp"></span><span class="st" id="gkPrevStatus"></span></div>
    <div class="gk-ed-prev-b"><div class="gk-doc" id="gkPreview"><?= hr_contract_doc_html(hr_contract_blank($t), false) ?></div></div>
</aside>
</div>
    <div class="hr-savebar">
        <button type="submit" class="btn btn-primary"><i class="fas fa-floppy-disk"></i> پاشەکەوتکردن</button>
        <a class="btn btn-subtle" href="<?= APP_URL ?>/hr/contracts.php">پاشگەزبوونەوە</a>
        <span class="spacer"></span>
        <button type="submit" class="btn btn-danger" onclick="if(!confirm('سەردێڕ، سەرەتا و هەموو خاڵەکان دەگەڕێنەوە بۆ دەقی گرێبەستە کاغەزییەکەی کلینیک. بەردەوام بیت؟'))return false;this.form.action.value='reset';">
            <i class="fas fa-rotate-left"></i> گەڕانەوە بۆ دەقی بنەڕەت
        </button>
    </div>
</form>
<?php
$customJS = $gkEdJs;
require_once __DIR__ . '/../includes/footer.php';
