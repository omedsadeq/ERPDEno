<?php
/**
 * تەمەنی قەرز — how old the debt is, by doctor and by patient
 * (classes/DebtAgeing.php).
 *
 *   ?doctor=ID     only the debt on this doctor's work
 *   ?bucket=CODE   only patients with money of that age (DebtAgeing::BUCKETS)
 *   ?export=excel | pdf   the same list, with the same choices
 */

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/classes/Auth.php';
require_once __DIR__ . '/classes/Permission.php';
require_once __DIR__ . '/classes/DebtAgeing.php';

$gate = new Auth();
$gate->requireLogin();
if (!Permission::getInstance()->can('page.debts')) {
    header('Location: ' . APP_URL . '/403.php');
    exit;
}

$scope = $gate->isRestrictedDoctor() ? (int)$gate->getCurrentUser()['id'] : null;
$buckets = DebtAgeing::BUCKETS;
$debtors = (new DebtCollection())->getDebtors('', '', 'total_debt', 'DESC', '', '', '', '', '', $scope);

$all = DebtAgeing::split($debtors);
$doctors = DebtAgeing::byDoctor($all);
$doctor = (int)($_GET['doctor'] ?? 0);
if ($doctor <= 0 || !isset($doctors[$doctor]) || $scope !== null) {
    $doctor = 0;
}
$bucket = isset($buckets[$_GET['bucket'] ?? '']) ? $_GET['bucket'] : '';

$rows = $doctor ? DebtAgeing::split($debtors, $doctor) : $all;
$totals = DebtAgeing::totals($rows);
$whole = array_sum(array_column($rows, 'total_debt'));
if ($bucket !== '') {
    $rows = array_values(array_filter($rows, fn($r) => $r['ageing'][$bucket] > 0.009));
    usort($rows, fn($a, $b) => $b['ageing'][$bucket] <=> $a['ageing'][$bucket]);
} else {
    usort($rows, fn($a, $b) => $b['total_debt'] <=> $a['total_debt']);
}
$sums = DebtAgeing::totals($rows);
$listDebt = array_sum(array_column($rows, 'total_debt'));

$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$n = fn($v) => number_format((float)$v);
$day = fn($d) => $d ? date('Y/m/d', strtotime($d)) : '—';
$url = fn(array $q) => APP_URL . '/debt-ageing.php' . (($q = array_filter($q)) ? '?' . http_build_query($q) : '');
$choice = implode('، ', array_filter([$doctor ? 'ئیشی ' . $doctors[$doctor]['name'] : '', $bucket !== '' ? $buckets[$bucket][0] : '']));
$doctorNames = fn(array $r) => $doctor ? $doctors[$doctor]['name'] : implode('، ', array_filter(array_column($r['doctors'], 'name'), 'strlen'));

$export = $_GET['export'] ?? '';
if ($export === 'excel') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="debt_ageing_' . date('Y-m-d') . '.csv"');
    echo "\xEF\xBB\xBF"; // so Excel reads the Kurdish letters
    $out = fopen('php://output', 'w');
    $put = fn(array $cells) => fputcsv($out, $cells, ',', '"', '\\');
    $put(array_merge(['کۆد', 'ناوی نەخۆش', 'مۆبایل', 'دکتۆر', 'کۆنترین ئیش'], array_column($buckets, 0), ['قەرز', 'دوایین پارەدان', 'ڕۆژی دانەوە']));
    foreach ($rows as $r) {
        $due = DebtCollection::nextDue($r);
        $put(array_merge(
            [$r['patient_code'], $r['patient_name'], $r['phone'], $doctorNames($r), $day($r['aged_since'])],
            array_map(fn($a) => round($a), array_values($r['ageing'])),
            [round($r['total_debt']), DebtCollection::lastPaymentText($r)[0] ?: '-', $due ? $day($due['date']) : '-']
        ));
    }
    fclose($out);
    exit;
}
if ($export === 'pdf') {
    require_once __DIR__ . '/services/InvoicePdfService.php';
    $heads = implode('', array_map(fn($b) => '<th width="9.4%">' . $b[0] . '</th>', $buckets));
    $cells = fn(array $ageing) => implode('', array_map(fn($a) => '<td class="m">' . (abs($a) > 0.5 ? $n($a) : '—') . '</td>', $ageing));
    $html = '<style>
        body { font-family: nrt; direction: rtl; color: #24313d; }
        h2 { text-align: center; font-size: 15pt; margin: 0 0 1mm; }
        .meta { text-align: center; color: #5b6874; font-size: 9.5pt; margin-bottom: 4mm; }
        h3 { font-size: 11pt; margin: 4mm 0 2mm; }
        table { width: 100%; border-collapse: collapse; font-size: 8.5pt; }
        th { background: #f0f3f6; border: 0.2mm solid #c9d2dc; padding: 1.6mm; font-weight: normal; color: #44525f; text-align: right; }
        td { border: 0.2mm solid #dfe5ea; padding: 1mm 1.5mm; text-align: right; }
        td.m { text-align: left; }
        tr.sum td { background: #f0f3f6; }
    </style><h2>تەمەنی قەرز</h2><div class="meta">' . date('Y/m/d') . ($choice !== '' ? ' — ' . $e($choice) : '')
        . ' — ' . count($rows) . ' نەخۆش، ' . $n($listDebt) . ' دینار</div>';
    if (!$doctor && $bucket === '' && $scope === null) {
        $html .= '<h3>بەپێی دکتۆر</h3><table><thead><tr><th>دکتۆر</th><th>نەخۆش</th>' . $heads . '<th>کۆ</th></tr></thead><tbody>';
        foreach ($doctors as $line) {
            $html .= '<tr><td>' . $e($line['name']) . '</td><td>' . $line['patients'] . '</td>' . $cells($line['ageing']) . '<td class="m">' . $n($line['total']) . '</td></tr>';
        }
        $html .= '<tr class="sum"><td>کۆ</td><td>' . count($rows) . '</td>' . $cells(array_column($totals, 'amount')) . '<td class="m">' . $n($whole) . '</td></tr></tbody></table><h3>بەپێی نەخۆش</h3>';
    }
    $html .= '<table><thead><tr><th width="4%">#</th><th width="20%">نەخۆش</th><th width="10%">مۆبایل</th><th width="9%">کۆنترین ئیش</th>' . $heads . '<th width="10%">قەرز</th></tr></thead><tbody>';
    foreach ($rows as $i => $r) {
        $html .= '<tr><td>' . ($i + 1) . '</td><td>' . $e($r['patient_name']) . '</td><td><bdi dir="ltr">' . $e($r['phone']) . '</bdi></td><td>' . $day($r['aged_since']) . '</td>'
            . $cells($r['ageing']) . '<td class="m">' . $n($r['total_debt']) . '</td></tr>';
    }
    $html .= '<tr class="sum"><td colspan="4">کۆ</td>' . $cells(array_column($sums, 'amount')) . '<td class="m">' . $n($listDebt) . '</td></tr></tbody></table>';
    $pdf = new InvoicePdfService(['orientation' => 'L', 'format' => 'A4']);
    $pdf->setTitle('تەمەنی قەرز');
    $pdf->setContent($html);
    $pdf->output('debt_ageing_' . date('Y-m-d') . '.pdf', 'I');
    exit;
}

$pageTitle = 'تەمەنی قەرز';
$breadcrumb = [['title' => 'پوختەی قەرز', 'url' => APP_URL . '/debt-overview.php'], ['title' => 'تەمەنی قەرز']];
require_once __DIR__ . '/includes/header.php';
$query = ['doctor' => $doctor, 'bucket' => $bucket];
$moneyCell = fn($a) => '<td class="m' . (abs($a) > 0.5 ? '' : ' zero') . '">' . (abs($a) > 0.5 ? $n($a) : '—') . '</td>';
$bucketHeads = '';
foreach ($buckets as [$label, , , $color]) {
    $bucketHeads .= '<th class="m"><i class="k" style="--c:' . $color . '"></i>' . $label . '</th>';
}
?>
<link rel="stylesheet" href="<?= APP_URL ?>/assets/css/debt-pages.css?v=<?= filemtime(__DIR__ . '/assets/css/debt-pages.css') ?>">

<div class="dov">
    <section class="dov-card" style="margin-bottom:14px">
        <div class="dov-head">
            <h3>تەمەنی قەرز<?= $doctor ? '، ئیشی ' . $e($doctors[$doctor]['name']) : '' ?></h3>
            <span class="n">لە ڕۆژی ئیشەکەوە دەژمێردرێت</span>
        </div>
        <div class="dov-total"><b class="num"><?= $n($whole) ?></b><span>دینار</span></div>
        <div class="dag-legend">
            <?php foreach ($buckets as $code => [$label, , , $color]): ?>
            <a href="<?= $e($url(['doctor' => $doctor, 'bucket' => $bucket === $code ? '' : $code])) ?>" class="<?= $bucket === $code ? 'on' : '' ?>" <?= $bucket === $code ? 'aria-current="true"' : '' ?>>
                <span class="k"><i style="--c:<?= $color ?>"></i><?= $label ?></span>
                <b><?= $n($totals[$code]['amount']) ?></b>
                <small><?= $n($totals[$code]['patients']) ?> نەخۆش<?= $whole > 0 ? '، ' . round($totals[$code]['amount'] / $whole * 100) . '%' : '' ?></small>
            </a>
            <?php endforeach; ?>
        </div>
    </section>

    <?php if ($scope === null): ?>
    <section class="dov-card" style="margin-bottom:14px">
        <div class="dov-head"><h3>بەپێی دکتۆر</h3></div>
        <div class="dag-scroll"><table class="dag-table">
            <thead><tr><th>دکتۆر</th><th>نەخۆش</th><?= $bucketHeads ?><th class="m">کۆ</th></tr></thead>
            <tbody>
                <?php foreach ($doctors as $id => $line): ?>
                <tr class="<?= $id > 0 && $id === $doctor ? 'on' : '' ?>">
                    <td><?php if ($id > 0): ?><a href="<?= $e($url(['doctor' => $id === $doctor ? 0 : $id, 'bucket' => $bucket])) ?>"><?= $e($line['name']) ?></a><?php else: ?><?= $e($line['name']) ?><?php endif; ?></td>
                    <td><?= $line['patients'] ?></td>
                    <?= implode('', array_map($moneyCell, $line['ageing'])) ?>
                    <td class="m"><?= $n($line['total']) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
            <tfoot><tr><td>کۆ</td><td><?= count($all) ?></td><?= implode('', array_map($moneyCell, array_column(DebtAgeing::totals($all), 'amount'))) ?><td class="m"><?= $n(array_sum(array_column($all, 'total_debt'))) ?></td></tr></tfoot>
        </table></div>
    </section>
    <?php endif; ?>

    <section class="dov-card">
        <div class="dag-tools">
            <h3>بەپێی نەخۆش</h3>
            <span class="quiet" style="font-size:12.5px"><span id="dagCount"><?= count($rows) ?></span> نەخۆش<?= $choice !== '' ? '، ' . $e($choice) : '' ?></span>
            <?php if ($choice !== ''): ?><a class="link" href="<?= $e($url([])) ?>">هەمووی پیشان بدە</a><?php endif; ?>
            <input type="search" id="dagSearch" placeholder="ناو، کۆد یان مۆبایل" aria-label="گەڕان">
            <span class="end">
                <a class="dbtn" href="<?= $e($url($query + ['export' => 'excel'])) ?>"><i class="fas fa-file-excel"></i> Excel</a>
                <a class="dbtn" target="_blank" href="<?= $e($url($query + ['export' => 'pdf'])) ?>"><i class="fas fa-file-pdf"></i> PDF</a>
            </span>
        </div>
        <?php if (!$rows): ?>
        <div class="dls-empty">هیچ قەرزێک لەم تەمەنەدا نییە.</div>
        <?php else: ?>
        <div class="dag-scroll"><table class="dag-table" id="dagTable">
            <thead><tr><th>نەخۆش</th><th>کۆنترین ئیش</th><?= $bucketHeads ?><th class="m">قەرز</th><th>دوایین پارەدان</th><th>ڕۆژی دانەوە</th><th></th></tr></thead>
            <tbody>
                <?php foreach ($rows as $r): $due = DebtCollection::nextDue($r); ?>
                <tr data-find="<?= $e(mb_strtolower($r['patient_name'] . ' ' . $r['patient_code'] . ' ' . $r['phone'] . ' ' . $r['phone2'])) ?>">
                    <td class="who"><a href="<?= APP_URL ?>/patients/view.php?id=<?= (int)$r['patient_id'] ?>"><?= $e($r['patient_name']) ?></a>
                        <small><bdi><?= $e($r['phone']) ?></bdi></small><?php if ($scope === null && !$doctor): ?><small><?= $e($doctorNames($r)) ?></small><?php endif; ?></td>
                    <td><?= $day($r['aged_since']) ?><small><?= $r['aged_since'] ? DebtCollection::ageText($r['aged_since']) : '' ?></small></td>
                    <?= implode('', array_map($moneyCell, $r['ageing'])) ?>
                    <td class="m"><b><?= $n($r['total_debt']) ?></b></td>
                    <td><?= $e(DebtCollection::lastPaymentText($r)[0] ?: '—') ?></td>
                    <td><?php if ($due): ?><?= $day($due['date']) ?><small<?= $due['late'] ? ' style="color:#a61b1b"' : '' ?>><?= $e($due['label']) ?></small><?php else: ?>—<?php endif; ?></td>
                    <td><button type="button" class="dbtn" onclick="openDebtWindow(<?= (int)$r['patient_id'] ?>)">کردنەوە</button></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
            <tfoot><tr><td colspan="2">کۆ</td><?= implode('', array_map($moneyCell, array_column($sums, 'amount'))) ?><td class="m"><?= $n($listDebt) ?></td><td colspan="3"></td></tr></tfoot>
        </table></div>
        <?php endif; ?>
    </section>
</div>

<?php require_once __DIR__ . '/includes/debt_window.php'; ?>
<script>
(function () {
    const table = document.getElementById('dagTable');
    if (!table) return;
    const latin = t => t.replace(/[٠-٩]/g, d => '٠١٢٣٤٥٦٧٨٩'.indexOf(d)).replace(/[۰-۹]/g, d => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d));
    document.getElementById('dagSearch').addEventListener('input', function () {
        const words = latin(this.value).toLowerCase().trim().split(/\s+/);
        let shown = 0;
        table.querySelectorAll('tbody tr').forEach(row => {
            row.hidden = !words.every(w => row.dataset.find.includes(w));
            shown += row.hidden ? 0 : 1;
        });
        table.tFoot.hidden = this.value.trim() !== ''; // the sums are of the whole list
        document.getElementById('dagCount').textContent = shown;
    });
})();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
