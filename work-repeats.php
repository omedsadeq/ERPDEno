<?php
/**
 * ئیشی دووبارە — the same work on more than one receipt of one case
 * (classes/WorkRepeat.php).
 *
 * A doctor who came back to a case on another day used to type the earlier
 * work again on the new receipt, so it was billed twice. The case page now
 * asks before that happens; this page lists what is already in the books, for
 * the accountant to go through with the doctor.
 *
 * Nothing is corrected here: a wrong row is removed on the case itself, by the
 * people and rules that already govern a receipt. «ئیشی جیاوازە» only says the
 * repeat was looked at and is real work, so it leaves the list.
 *
 *   ?show=answered   the ones somebody has answered for
 */

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/classes/Auth.php';
require_once __DIR__ . '/classes/Permission.php';
require_once __DIR__ . '/classes/Csrf.php';
require_once __DIR__ . '/classes/WorkRepeat.php';
require_once __DIR__ . '/classes/DentalChart.php';

$gate = new Auth();
$gate->requireLogin();
if (!Permission::getInstance()->can('page.debts')) {
    header('Location: ' . APP_URL . '/403.php');
    exit;
}
$me = $gate->getCurrentUser();
$scope = $gate->isRestrictedDoctor() ? (int)$me['id'] : null;
// Saying a repeat is real work answers for money: the accountant and the admin.
$canAnswer = $gate->isAdmin() || $gate->isAccountant();
$answered = ($_GET['show'] ?? '') === 'answered';
$self = APP_URL . '/work-repeats.php' . ($answered ? '?show=answered' : '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::require();
    if (!$canAnswer) {
        header('Location: ' . APP_URL . '/403.php');
        exit;
    }
    $caseId = (int)($_POST['case_id'] ?? 0);
    $ids = array_filter(array_map('intval', explode(',', (string)($_POST['ids'] ?? ''))));
    if ($caseId > 0 && $ids) {
        WorkRepeat::setOk($caseId, $ids, (int)$me['id'], ($_POST['ok'] ?? '1') === '1');
    }
    header('Location: ' . $self);
    exit;
}

$groups = WorkRepeat::groups($scope, $answered);
$openCount = $answered ? count(WorkRepeat::groups($scope, false)) : count($groups);
$extra = array_sum(array_column($groups, 'extra'));
$caseCount = count(array_unique(array_column($groups, 'case_id')));

$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$n = fn($v) => number_format((float)$v);
$day = fn($d) => $d ? date('Y/m/d', strtotime($d)) : '—';
$chart = new DentalChart();
$where = function (array $g) use ($e, $chart) {
    if ($g['tooth_number']) {
        return $e($chart->getToothName($g['tooth_number']) ?: 'ددان ' . $g['tooth_number']);
    }
    return $g['arch_type'] === 'upper' ? 'ماکزیلا / سەرەوە' : ($g['arch_type'] === 'lower' ? 'ماندیبل / خوارەوە' : 'بێ ژمارەی ددان');
};

$pageTitle = 'ئیشی دووبارە';
$breadcrumb = [['title' => 'پوختەی قەرز', 'url' => APP_URL . '/debt-overview.php'], ['title' => 'ئیشی دووبارە']];
require_once __DIR__ . '/includes/header.php';
?>
<link rel="stylesheet" href="<?= APP_URL ?>/assets/css/debt-pages.css?v=<?= filemtime(__DIR__ . '/assets/css/debt-pages.css') ?>">
<style>
.wr-receipts { display: grid; gap: 4px; }
.wr-receipt { display: flex; gap: 8px; align-items: baseline; flex-wrap: wrap; font-size: 12.5px; }
.wr-receipt.is-repeat { color: #a61b1b; }
.wr-receipt .tag { font-size: 11px; padding: 1px 7px; border-radius: 10px; background: #eef2f6; color: #44546a; }
.wr-receipt.is-repeat .tag { background: #fde8e8; color: #a61b1b; }
.wr-note { font-size: 12.5px; line-height: 1.9; color: #44546a; margin: 0; }
.wr-tabs { display: flex; gap: 8px; margin-inline-start: auto; }
.wr-tabs a.on { font-weight: 700; text-decoration: underline; }
</style>

<div class="dov">
    <section class="dov-card" style="margin-bottom:14px">
        <div class="dov-head">
            <h3>ئیشی دووبارە<?= $answered ? '، پشکنراوەکان' : '' ?></h3>
            <span class="n">هەمان ئیش لە زیاتر لە یەک وەسڵی هەمان کەیس</span>
        </div>
        <?php if (!$answered): ?>
        <div class="dov-total"><b class="num"><?= $n($extra) ?></b><span>دینار لەسەر ڕیزە دووبارەکان، لە <?= $n($caseCount) ?> کەیس</span></div>
        <?php endif; ?>
        <p class="wr-note">
            ئەمانە هەڵە نین تا نەپشکنرێن: هەندێک جار ئیشێک بەڕاستی دووبارە دەکرێتەوە.
            لەگەڵ دکتۆر سەیری هەر یەکێک بکە. ئەگەر <b>هەڵەیە</b>، کەیسەکە بکەرەوە و ڕیزە زیادەکە لە وەسڵەکە لاببە.
            ئەگەر <b>ئیشی جیاوازە</b>، دوگمەی «ئیشی جیاوازە» دابگرە تا لەم لیستە نەمێنێت.
        </p>
    </section>

    <section class="dov-card">
        <div class="dag-tools">
            <h3><?= count($groups) ?> ئیش</h3>
            <input type="search" id="wrSearch" placeholder="ناوی نەخۆش، کۆد یان ژمارەی کەیس" aria-label="گەڕان">
            <span class="wr-tabs">
                <a class="link<?= $answered ? '' : ' on' ?>" href="<?= APP_URL ?>/work-repeats.php">نەپشکنراو (<?= $n($openCount) ?>)</a>
                <a class="link<?= $answered ? ' on' : '' ?>" href="<?= APP_URL ?>/work-repeats.php?show=answered">پشکنراو</a>
            </span>
        </div>
        <?php if (!$groups): ?>
        <div class="dls-empty"><?= $answered ? 'هێشتا هیچ ئیشێکی دووبارە نەپشکنراوە.' : 'هیچ ئیشێکی دووبارەی نەپشکنراو نییە.' ?></div>
        <?php else: ?>
        <div class="dag-scroll"><table class="dag-table" id="wrTable">
            <thead><tr><th>نەخۆش</th><th>ئیش</th><th>وەسڵەکان</th><th class="m"><?= $answered ? 'پشکنین' : 'زیادە' ?></th><th></th></tr></thead>
            <tbody>
                <?php foreach ($groups as $g): ?>
                <tr data-find="<?= $e(mb_strtolower($g['patient_name'] . ' ' . $g['patient_code'] . ' ' . $g['case_number'])) ?>">
                    <td class="who">
                        <?php if ($g['patient_id']): ?><a href="<?= APP_URL ?>/patients/view.php?id=<?= (int)$g['patient_id'] ?>"><?= $e($g['patient_name']) ?></a><?php else: ?>—<?php endif; ?>
                        <small><bdi dir="ltr"><?= $e($g['case_number']) ?></bdi></small>
                    </td>
                    <td><b><?= $e($g['treatment_name']) ?></b><small><?= $where($g) ?></small></td>
                    <td>
                        <div class="wr-receipts">
                            <?php foreach ($g['receipts'] as $r): ?>
                            <div class="wr-receipt<?= $r['is_repeat'] ? ' is-repeat' : '' ?>">
                                <span class="tag"><?= $r['is_repeat'] ? 'دووبارە' : 'یەکەم' ?></span>
                                <bdi><?= $day($r['work_date']) ?></bdi>
                                <bdi dir="ltr"><?= $e($r['invoice_no']) ?></bdi>
                                <span><?= $e($r['state']) ?></span>
                                <span>ژمارە <?= $n($r['quantity']) ?></span>
                                <b><?= $n($r['price']) ?></b>
                                <?php if ($scope === null && $r['doctor_name']): ?><span><?= $e($r['doctor_name']) ?></span><?php endif; ?>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </td>
                    <td class="m">
                        <?php if ($answered): ?>
                        <?= $e($g['ok_by'] ?: '—') ?><small><?= $day($g['ok_at']) ?></small>
                        <?php else: ?>
                        <b><?= $n($g['extra']) ?></b>
                        <?php endif; ?>
                    </td>
                    <td style="white-space:nowrap">
                        <a class="dbtn" href="<?= APP_URL ?>/cases/view.php?id=<?= (int)$g['case_id'] ?>&amp;tab=treatments">کردنەوەی کەیس</a>
                        <?php if ($canAnswer): ?>
                        <form method="POST" action="<?= $e($self) ?>" style="display:inline"
                              onsubmit="return confirm('<?= $answered ? 'بگەڕێتەوە بۆ لیستی نەپشکنراو؟' : 'دڵنیایت ئەمە ئیشێکی جیاوازە و هەڵە نییە؟' ?>')">
                            <?= Csrf::field() ?>
                            <input type="hidden" name="case_id" value="<?= (int)$g['case_id'] ?>">
                            <input type="hidden" name="ids" value="<?= $e(implode(',', $answered ? $g['repeat_ids'] : $g['open_ids'])) ?>">
                            <input type="hidden" name="ok" value="<?= $answered ? '0' : '1' ?>">
                            <button type="submit" class="dbtn"><?= $answered ? 'گەڕاندنەوە' : 'ئیشی جیاوازە' ?></button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php endif; ?>
    </section>
</div>

<script>
(function () {
    const table = document.getElementById('wrTable');
    const box = document.getElementById('wrSearch');
    if (!table || !box) return;
    box.addEventListener('input', function () {
        const words = this.value.toLowerCase().trim().split(/\s+/);
        table.querySelectorAll('tbody tr').forEach(row => { row.hidden = !words.every(w => row.dataset.find.includes(w)); });
    });
})();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
