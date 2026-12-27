<?php
/**
 * Write or edit one employee's contract, with the document beside it as it
 * will print.
 *
 *   ?employee_id=N   a new contract, filled from the employee's profile and
 *                    shift and from the template's wording
 *   ?id=N            edit a draft or an active contract (a renewed or ended
 *                    one stays as it was signed)
 *
 * The term is annual (whole years), monthly (a number of months) or custom
 * (two dates); the end is worked out and shown in words, as clause 17 reads.
 * Every field and clause redraws the preview (action=preview, answered from
 * hr/_contract_doc.php — the same markup the PDF prints).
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
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$contract = $id ? $model->get($id) : null;
if ($id && !$contract) {
    hr_flash('error', 'گرێبەست نەدۆزرایەوە');
    hr_redirect(APP_URL . '/hr/contracts.php');
}
if ($contract && !in_array($contract['status'], ['draft', 'active'], true)) {
    hr_flash('error', 'گرێبەستێکی ' . HrContract::STATES[$contract['status']][0] . ' دەستکاری ناکرێت — وەک خۆی لە مێژوودا دەمێنێتەوە');
    hr_redirect(APP_URL . '/hr/employee.php?id=' . (int)$contract['employee_id'] . '#contracts');
}
$employeeId = $contract ? (int)$contract['employee_id'] : (int)($_GET['employee_id'] ?? $_POST['employee_id'] ?? 0);
$found = $employeeId ? (new HrAttendance())->employees(['status' => '', 'ids' => [$employeeId]]) : [];
$emp = $found[0] ?? null;
if (!$emp) {
    hr_flash('error', 'کارمەند نەدۆزرایەوە');
    hr_redirect(APP_URL . '/hr/contracts.php');
}
$back = APP_URL . '/hr/employee.php?id=' . $employeeId . '#contracts';
$template = $model->template();
$profile = $model->defaultsFor($emp);
$error = null;
$signed = $contract && (!empty($contract['party1_signature']) || !empty($contract['party2_signature']));
/** The preview keeps the signatures while the printed wording is what they signed. */
$gkWithSignatures = function (array $c) use ($contract, $signed): array {
    if ($signed && HrContract::printedKey($contract) === HrContract::printedKey($c)) {
        foreach (['party1_signature', 'party1_signed_at', 'party2_signature', 'party2_signed_at'] as $k) {
            $c[$k] = $contract[$k];
        }
    }
    return $c;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::require();
    // the live preview: the form as it stands, drawn, nothing saved
    if (($_POST['action'] ?? '') === 'preview') {
        header('Content-Type: application/json; charset=utf-8');
        try {
            $c = $gkWithSignatures($model->preview($_POST, $contract['contract_no'] ?? 'GK-…'));
            echo json_encode([
                'ok' => true, 'html' => hr_contract_doc_html($c, false),
                'start' => $c['start_date'], 'end' => $c['end_date'], 'duration' => HrContract::durationText($c),
            ], JSON_UNESCAPED_UNICODE);
        } catch (InvalidArgumentException $e) {
            echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
        exit;
    }
    $do = (string)($_POST['do'] ?? 'save');
    try {
        $savedId = $model->save($contract ? $id : null, $employeeId, $_POST, $hrUserId, $do === 'activate');
        $saved = $model->get($savedId);
        AuditLog::log($contract ? 'hr_contract_updated' : 'hr_contract_created', 'hr_contracts', $savedId,
            $contract ? ['status' => $contract['status'], 'start' => $contract['start_date'], 'end' => $contract['end_date'], 'salary' => $contract['salary']] : null,
            ['contract_no' => $saved['contract_no'], 'status' => $saved['status'], 'start' => $saved['start_date'], 'end' => $saved['end_date'], 'salary' => $saved['salary']]);
        hr_flash($model->signaturesCleared ? 'warning' : 'success', 'گرێبەستی ' . $saved['contract_no'] . ($do === 'activate' ? ' پاشەکەوت و چالاک کرا' : ($saved['status'] === 'draft' ? ' وەک ڕەشنووس پاشەکەوت کرا' : ' پاشەکەوت کرا'))
            . ($model->signaturesCleared ? ' — دەقەکە گۆڕا، بۆیە واژووەکان لابران؛ با هەردوو لا دووبارە واژوو بکەن' : ''));
        hr_redirect(($_POST['then'] ?? '') === 'pdf' ? APP_URL . '/hr/contract-pdf.php?id=' . $savedId : $back);
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    }
}

// what the form shows: the posted values after an error, else the contract, else the profile
$f = $contract ?: $profile;
if ($error !== null) {
    $f = array_merge($f, array_intersect_key($_POST, $f + ['duration_years' => 1, 'clauses' => 1]));
    $f['clauses'] = array_values(array_filter(array_map('strval', (array)($_POST['clauses'] ?? [])), fn($s) => trim($s) !== '')) ?: $f['clauses'];
    $f['show_meta'] = !empty($_POST['show_meta']) ? 1 : 0;
}
// the ready list, with the words this contract or the profile already has when they are not on it
$titles = (new HrJobTitle())->names();
foreach ([(string)($f['position'] ?? ''), (string)$profile['position']] as $own) {
    if ($own !== '' && !in_array($own, $titles, true)) {
        $titles[] = $own;
    }
}
$type = $f['duration_type'] ?? 'annual';
$months = (int)($f['duration_months'] ?? 12) ?: 12;
$years = (int)($f['duration_years'] ?? max(1, intdiv($months, 12)));
$v = fn(string $k) => hr_esc((string)($f[$k] ?? ''));
$num = function (string $k) use ($f): string {
    $x = $f[$k] ?? null;
    return $x === null || $x === '' ? '' : hr_esc(rtrim(rtrim(number_format((float)str_replace(',', '', (string)$x), 2, '.', ''), '0'), '.'));
};
$first = $contract ? HrContract::state($contract) : 'draft';
try {
    $initial = $gkWithSignatures($model->preview(array_merge($f, ['duration_years' => $years, 'duration_months' => $months]), $contract['contract_no'] ?? 'GK-…'));
} catch (InvalidArgumentException $e) {
    $initial = $f + ['contract_no' => $contract['contract_no'] ?? 'GK-…'];
}

$pageTitle = $contract ? 'دەستکاری گرێبەستی ' . $contract['contract_no'] : 'گرێبەستی نوێ';
$pageActions = '<a class="btn btn-subtle" href="' . hr_esc($back) . '"><i class="fas fa-arrow-right"></i> گەڕانەوە بۆ پڕۆفایل</a>';
$customCSS = $hrBaseCss . $hrEmpCss . $gkCss . $gkEdCss . hr_contract_doc_css(false);
require_once __DIR__ . '/../includes/header.php';
hr_flash_render();
?>
<div class="gk-emp-banner">
    <span class="ic"><i class="fas fa-file-signature"></i></span>
    <div>
        <b><?= hr_esc($emp['full_name']) ?></b>
        <small><?= hr_esc($emp['position'] ?: ($emp['employee_type'] === 'doctor' ? 'دکتۆر' : 'کارمەند')) ?><?= $emp['shift_name'] ? ' · ' . hr_esc($emp['shift_name']) : '' ?><?= $emp['hire_date'] ? ' · لە ' . hr_esc($emp['hire_date']) : '' ?></small>
    </div>
    <span class="sp"></span>
    <?php if ($contract): ?><span class="gk-chip" style="--c:#fff;--t:rgba(255,255,255,.18)"><?= hr_esc($contract['contract_no']) ?> · <?= hr_esc(HrContract::STATES[$first][0]) ?></span><?php endif; ?>
</div>

<?php if ($error !== null): ?>
<div class="alert alert-danger" style="margin-bottom:14px"><i class="fas fa-circle-exclamation alert-icon"></i> <?= hr_esc($error) ?></div>
<?php endif; ?>
<?php if ($signed): ?>
<div class="alert alert-warning" style="margin-bottom:14px"><i class="fas fa-signature alert-icon"></i>
    <div>ئەم گرێبەستە واژوو کراوە. گۆڕینی هەر شتێک کە چاپ دەکرێت (دەق، مووچە، ماوە، ناوەکان…) واژووەکان لادەبات و پێویستە هەردوو لا دووبارە واژوو بکەن. تێبینی ناوخۆیی واژووەکان لانابات.</div></div>
<?php endif; ?>

<form method="POST" id="gkForm" autocomplete="off" data-preview="<?= hr_esc(APP_URL . '/hr/contract-edit.php' . ($contract ? '?id=' . $id : '?employee_id=' . $employeeId)) ?>">
    <?= Csrf::field() ?>
    <input type="hidden" name="id" value="<?= $contract ? $id : '' ?>">
    <input type="hidden" name="employee_id" value="<?= $employeeId ?>">
    <input type="hidden" name="then" value="">

<div class="gk-ed">
<div class="gk-ed-form">

    <div class="hr-sheet">
        <div class="hr-sheet-h"><i class="fas fa-calendar-days"></i> ماوەی گرێبەست</div>
        <div class="gk-seg" role="radiogroup" aria-label="جۆری ماوە">
            <?php foreach (['annual' => 'fa-calendar', 'monthly' => 'fa-calendar-week', 'custom' => 'fa-calendar-plus'] as $k => $icon): ?>
            <label><input type="radio" name="duration_type" value="<?= $k ?>" <?= $type === $k ? 'checked' : '' ?>><span><i class="fas <?= $icon ?>"></i> <?= HrContract::DURATION_TYPES[$k] ?></span></label>
            <?php endforeach; ?>
        </div>
        <div class="hr-formgrid" style="margin-top:12px">
            <div class="form-group">
                <label class="form-label required">ڕێکەوتی دەستپێک</label>
                <input type="date" name="start_date" class="form-control" required value="<?= $v('start_date') ?>">
            </div>
            <div class="form-group" data-for="annual">
                <label class="form-label">چەند ساڵ</label>
                <select name="duration_years" class="form-control">
                    <?php for ($y = 1; $y <= 5; $y++): ?><option value="<?= $y ?>" <?= $years === $y ? 'selected' : '' ?>><?= ['', 'یەک ساڵ', 'دوو ساڵ', 'سێ ساڵ', 'چوار ساڵ', 'پێنج ساڵ'][$y] ?></option><?php endfor; ?>
                </select>
            </div>
            <div class="form-group" data-for="monthly">
                <label class="form-label">چەند مانگ</label>
                <input type="number" name="duration_months" class="form-control" min="1" max="120" value="<?= $months ?>">
                <div class="gk-quick"><?php foreach ([1, 3, 6, 9] as $m): ?><button type="button" data-months="<?= $m ?>"><?= $m ?> مانگ</button><?php endforeach; ?></div>
            </div>
            <div class="form-group" data-for="custom">
                <label class="form-label required">ڕێکەوتی کۆتایی</label>
                <input type="date" name="end_date" class="form-control" value="<?= $v('end_date') ?>">
            </div>
            <div class="form-group">
                <label class="form-label">ڕێکەوتی واژووکردن</label>
                <input type="date" name="signed_at" class="form-control" value="<?= $v('signed_at') ?>">
                <div class="form-hint">بەتاڵ بێت: ڕۆژی چالاککردن دادەنرێت</div>
            </div>
        </div>
        <div class="gk-term-out" aria-live="polite">
            <i class="fas fa-hourglass-half"></i>
            <span>لە <b dir="ltr" class="o-start"><?= hr_esc($initial['start_date']) ?></b></span>
            <span>تا <b dir="ltr" class="o-end"><?= hr_esc($initial['end_date']) ?></b></span>
            <span class="sep">·</span>
            <span>ماوە: <b class="o-dur"><?= hr_esc(HrContract::durationText($initial)) ?></b></span>
        </div>
    </div>

    <div class="hr-sheet">
        <div class="hr-sheet-h"><i class="fas fa-user-tie"></i> لایەنی یەکەم <small style="color:#94a3b8;font-weight:600">(خاوەنکار)</small></div>
        <div class="hr-formgrid">
            <div class="form-group"><label class="form-label">ناو</label><input type="text" name="party1_name" class="form-control" maxlength="150" value="<?= $v('party1_name') ?>"></div>
            <div class="form-group"><label class="form-label">موبایل</label><input type="text" name="party1_mobile" class="form-control" dir="ltr" maxlength="30" value="<?= $v('party1_mobile') ?>"></div>
            <div class="form-group"><label class="form-label">ژمارەی ناسنامە</label><input type="text" name="party1_id_no" class="form-control" dir="ltr" maxlength="50" value="<?= $v('party1_id_no') ?>"></div>
        </div>
    </div>

    <div class="hr-sheet">
        <div class="hr-sheet-h"><i class="fas fa-user"></i> لایەنی دووەم <small style="color:#94a3b8;font-weight:600">(کارمەند)</small>
            <button type="button" class="btn btn-subtle btn-sm" id="gkFromProfile" style="margin-inline-start:auto"><i class="fas fa-arrows-rotate"></i> لە پڕۆفایلەوە</button>
        </div>
        <div class="hr-formgrid">
            <div class="form-group"><label class="form-label">ناو</label><input type="text" name="party2_name" class="form-control" maxlength="150" value="<?= $v('party2_name') ?>"></div>
            <div class="form-group"><label class="form-label">موبایل</label><input type="text" name="party2_mobile" class="form-control" dir="ltr" maxlength="30" value="<?= $v('party2_mobile') ?>"></div>
            <div class="form-group"><label class="form-label">ژمارەی ناسنامە</label><input type="text" name="party2_id_no" class="form-control" dir="ltr" maxlength="50" value="<?= $v('party2_id_no') ?>"></div>
        </div>
    </div>

    <div class="hr-sheet">
        <div class="hr-sheet-h"><i class="fas fa-briefcase"></i> کار و مووچە</div>
        <div class="hr-formgrid">
            <div class="form-group"><label class="form-label" for="gkPosition">ناونیشانی کار <small>(خاڵی ١)</small></label>
                <div class="gk-inline"><select name="position" id="gkPosition" class="form-control">
                    <option value="">— هەڵبژێرە —</option>
                    <?php foreach ($titles as $title): ?><option value="<?= hr_esc($title) ?>" <?= $title === (string)($f['position'] ?? '') ? 'selected' : '' ?>><?= hr_esc($title) ?></option><?php endforeach; ?>
                </select>
                <button type="button" class="btn btn-subtle btn-sm" id="gkNewTitle" data-url="<?= hr_esc(APP_URL . '/hr/job-titles.php') ?>" title="ناونیشانێکی نوێ بۆ لیستەکە"><i class="fas fa-plus"></i></button></div>
                <div class="form-hint"><a href="<?= hr_esc(APP_URL . '/hr/job-titles.php') ?>" target="_blank">بەڕێوەبردنی لیستی ناونیشانەکان</a></div></div>
            <div class="form-group"><label class="form-label">مووچەی مانگانە (IQD) <small>(خاڵی ٢)</small></label><input type="text" name="salary" class="form-control" dir="ltr" inputmode="decimal" value="<?= $num('salary') ?>" data-money></div>
            <div class="form-group"><label class="form-label">کاتژمێری کاری مانگانە</label><input type="text" name="hours" class="form-control" dir="ltr" inputmode="decimal" value="<?= $num('hours') ?>">
                <?php if (HrContract::monthlyHours($emp) > 0): ?><div class="form-hint">بەپێی شەفتەکەی: <?= HrContract::monthlyHours($emp) ?> کاتژمێر</div><?php endif; ?></div>
            <div class="form-group"><label class="form-label">نرخی کاتژمێرێک (IQD)</label>
                <div class="gk-inline"><input type="text" name="hourly_rate" class="form-control" dir="ltr" inputmode="decimal" value="<?= $num('hourly_rate') ?>" data-money>
                <button type="button" class="btn btn-subtle btn-sm" id="gkCalcRate" title="مووچە ÷ کاتژمێر"><i class="fas fa-calculator"></i></button></div></div>
            <div class="form-group"><label class="form-label">ڕێژە ٪ <small>(خاڵی ١٦)</small></label><input type="text" name="percent" class="form-control" dir="ltr" inputmode="decimal" value="<?= $num('percent') ?>"></div>
            <div class="form-group"><label class="form-label">ئاگادارکردنەوەی دەستلەکارکێشانەوە (مانگ) <small>(خاڵی ١٢)</small></label><input type="number" name="notice_months" class="form-control" min="0" max="24" value="<?= $v('notice_months') ?>"></div>
            <div class="form-group"><label class="form-label">ئاگادارکردنەوەی نوێکردنەوە (مانگ) <small>(خاڵی ١٧)</small></label><input type="number" name="renewal_notice_months" class="form-control" min="0" max="24" value="<?= $v('renewal_notice_months') ?>"></div>
        </div>
        <div class="form-hint" style="margin-top:8px"><i class="fas fa-circle-info"></i> خانەیەکی بەتاڵ لە گرێبەستەکەدا وەک بۆشایی دەمێنێتەوە بۆ پڕکردنەوە بە دەست.</div>
    </div>

    <div class="hr-sheet">
        <div class="hr-sheet-h"><i class="fas fa-file-lines"></i> دەقی گرێبەست
            <span class="gk-text-state" id="gkTextState"></span>
        </div>
        <!-- the wording is long and mostly left as it is: folded until asked for -->
        <div class="gk-fold<?= $error === null ? ' is-folded' : '' ?>" id="gkFold">
            <div class="gk-fold-body">
                <div class="hr-formgrid" style="margin-bottom:12px">
                    <div class="form-group"><label class="form-label">سەردێڕ</label><input type="text" name="title" class="form-control" maxlength="150" value="<?= $v('title') ?>"></div>
                    <div class="form-group" style="grid-column:1/-1"><label class="form-label">دێڕی سەرەتا</label><input type="text" name="intro" class="form-control" maxlength="255" value="<?= $v('intro') ?>"></div>
                </div>
                <?php gk_clause_editor((array)$f['clauses'], $template['clauses']); ?>
            </div>
            <button type="button" class="gk-fold-btn" data-fold></button>
        </div>
    </div>

    <div class="hr-sheet">
        <div class="hr-sheet-h"><i class="fas fa-sliders"></i> زیاتر</div>
        <label class="gk-check" style="margin-bottom:10px"><input type="checkbox" name="show_meta" value="1" <?= !empty($f['show_meta']) ? 'checked' : '' ?>> ژمارەی گرێبەست و ماوەکەی لەژێر سەردێڕ چاپ بکرێت</label>
        <div class="form-group"><label class="form-label">تێبینی ناوخۆیی <small>(چاپ ناکرێت)</small></label><textarea name="notes" class="form-control" rows="2"><?= $v('notes') ?></textarea></div>
    </div>
</div>

<aside class="gk-ed-prev" aria-label="پێشبینینی گرێبەست">
    <div class="gk-ed-prev-h"><i class="fas fa-eye"></i> پێشبینین — وەک چاپ دەکرێت <span class="sp"></span><span class="st" id="gkPrevStatus"></span></div>
    <div class="gk-ed-prev-b"><div class="gk-doc" id="gkPreview"><?= hr_contract_doc_html($initial, false) ?></div></div>
</aside>
</div>

    <div class="hr-savebar">
        <?php if (!$contract || $contract['status'] === 'draft'): ?>
        <button type="submit" name="do" value="draft" class="btn btn-secondary"><i class="fas fa-floppy-disk"></i> پاشەکەوت وەک ڕەشنووس</button>
        <button type="submit" name="do" value="activate" class="btn btn-primary" onclick="return confirm('گرێبەستەکە واژووکراوە و چالاک دەکرێت؟')"><i class="fas fa-signature"></i> پاشەکەوت و چالاککردن</button>
        <?php else: ?>
        <button type="submit" name="do" value="save" class="btn btn-primary"><i class="fas fa-floppy-disk"></i> پاشەکەوتکردن</button>
        <?php endif; ?>
        <button type="submit" name="do" value="<?= $contract && $contract['status'] === 'active' ? 'save' : 'draft' ?>" class="btn btn-subtle" onclick="this.form.then.value='pdf'"><i class="fas fa-file-pdf"></i> پاشەکەوت و PDF</button>
        <a class="btn btn-subtle" href="<?= hr_esc($back) ?>">پاشگەزبوونەوە</a>
    </div>
</form>

<script type="application/json" id="gkProfile"><?= json_encode([
    'party2_name' => $profile['party2_name'], 'party2_mobile' => $profile['party2_mobile'], 'party2_id_no' => $profile['party2_id_no'],
    'position' => $profile['position'], 'salary' => $profile['salary'], 'hours' => $profile['hours'], 'hourly_rate' => $profile['hourly_rate'], 'percent' => $profile['percent'],
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<?php
$customJS = $gkEdJs . <<<'JS'
(function () {
    const form = document.getElementById('gkForm');
    const val = n => form.elements[n];
    // the term: show the fields of the chosen kind
    function syncType() {
        const t = form.querySelector('input[name=duration_type]:checked').value;
        form.querySelectorAll('[data-for]').forEach(el => { el.hidden = el.dataset.for !== t; });
        val('end_date').required = t === 'custom';
    }
    form.querySelectorAll('input[name=duration_type]').forEach(r => r.addEventListener('change', syncType));
    syncType();
    form.querySelectorAll('.gk-quick [data-months]').forEach(b => b.addEventListener('click', () => {
        val('duration_months').value = b.dataset.months;
        val('duration_months').dispatchEvent(new Event('input', { bubbles: true }));
    }));
    // the end and the length in words come back with the preview, worked out as they are saved
    document.addEventListener('gk:preview', e => {
        const d = e.detail, out = document.querySelector('.gk-term-out');
        out.querySelector('.o-start').textContent = d.start;
        out.querySelector('.o-end').textContent = d.end;
        out.querySelector('.o-dur').textContent = d.duration;
        if (form.querySelector('input[name=duration_type]:checked').value !== 'custom') val('end_date').value = d.end;
    });
    // money reads with thousands separators
    const plain = s => String(s || '').replace(/[,\s٬]/g, '').replace(/[٠-٩]/g, c => '٠١٢٣٤٥٦٧٨٩'.indexOf(c));
    const money = n => { const x = parseFloat(plain(n)); return isNaN(x) ? '' : x.toLocaleString('en-US', { maximumFractionDigits: 2 }); };
    form.querySelectorAll('[data-money]').forEach(i => { i.value = money(i.value); i.addEventListener('blur', () => { i.value = money(i.value); }); });
    document.getElementById('gkCalcRate').addEventListener('click', () => {
        const s = parseFloat(plain(val('salary').value)), h = parseFloat(plain(val('hours').value));
        if (!(s > 0 && h > 0)) { alert('سەرەتا مووچە و کاتژمێری کار بنووسە'); return; }
        val('hourly_rate').value = money(Math.round(s / h));
        window.gkRefreshPreview();
    });
    // a post missing from the list: added to it and picked, without leaving the form
    document.getElementById('gkNewTitle').addEventListener('click', async e => {
        const title = (prompt('ناونیشانی نوێی کار بنووسە (دەچێتە لیستی ناونیشانەکان):') || '').trim();
        if (!title) return;
        const fd = new FormData();
        fd.set('action', 'save'); fd.set('title', title); fd.set('csrf_token', val('csrf_token').value);
        let j;
        try {
            j = await (await fetch(e.target.closest('button').dataset.url, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })).json();
        } catch (err) { j = { ok: false, error: 'ناونیشانەکە پاشەکەوت نەکرا، دووبارە هەوڵ بدەرەوە' }; }
        if (!j.ok) { alert(j.error); return; }
        val('position').add(new Option(j.title, j.title));
        val('position').value = j.title;
        window.gkRefreshPreview();
    });
    document.getElementById('gkFromProfile').addEventListener('click', () => {
        const p = JSON.parse(document.getElementById('gkProfile').textContent);
        if (!confirm('ناو، موبایل، ناسنامە، پۆست و مووچە لە پڕۆفایلی کارمەندەکەوە دادەنرێنەوە. بەردەوام بیت؟')) return;
        Object.keys(p).forEach(k => { if (val(k)) val(k).value = p[k] === null ? '' : (val(k).hasAttribute('data-money') ? money(p[k]) : p[k]); });
        window.gkRefreshPreview();
    });
})();
JS;
require_once __DIR__ . '/../includes/footer.php';
