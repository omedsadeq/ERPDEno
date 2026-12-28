<?php
/**
 * گرێبەستی قیست — the A4 sheet the patient signs (mPDF).
 *
 *   ?plan=N     a running or finished plan (Installment)
 *   ?sample=1   the sheet with made-up figures, to see the points written in
 *               debt-settings.php
 *
 * Who may see the case may print it; a doctor only for their own cases.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../classes/Auth.php';
require_once __DIR__ . '/../classes/InstallmentContract.php';
require_once __DIR__ . '/../services/InvoicePdfService.php';

$auth = new Auth();
$auth->requireLogin();

if (!empty($_GET['sample'])) {
    if (!$auth->isAdmin()) {
        header('Location: ' . APP_URL . '/403.php');
        exit;
    }
    $sheet = InstallmentContract::sample();
} else {
    $planId = (int)($_GET['plan'] ?? 0);
    $caseId = (int)(Database::getInstance()->fetch('SELECT case_id FROM installment_plans WHERE id = ?', [$planId])['case_id'] ?? 0);
    AccessGuard::requireCaseWork($caseId, false);
    $sheet = InstallmentContract::forPlan($planId);
    if (!$sheet) {
        http_response_code(404);
        exit('<meta charset="utf-8"><p dir="rtl" style="font-family:Tahoma,sans-serif;padding:30px">ئەم پلانە خشتەی قیستی نییە. گرێبەست دوای پەسەندکردنی ژمێریار چاپ دەکرێت.</p>');
    }
}

$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$ltr = fn($v) => '<bdi dir="ltr">' . $e($v) . '</bdi>';
$day = fn($d) => $ltr(date('Y/m/d', strtotime((string)$d)));
$money = fn($n) => number_format((float)$n);
$ink = '#1f2a37';
$quiet = '#5b6874';
$line = '#c9d2dc';
$tint = '#f4f6f9';
$accent = Branding::printColor();

// A long plan: two columns, and tighter rows, so what is signed stays on one sheet
$columns = count($sheet['rows']) > 10 ? 2 : 1;
$perColumn = (int)ceil(count($sheet['rows']) / $columns);
$tight = $perColumn > 7;

// NRT has no bold face: a thin outline in the ink colour stands in for it.
$css = "<style>
body { font-family: nrt; direction: rtl; color: $ink; font-size: 11pt; }
.b { text-outline: 0.13mm $ink; }
.head { width: 100%; border-collapse: collapse; }
.head td { vertical-align: middle; padding: 0; }
.head .name { font-size: 13pt; text-outline: 0.16mm $accent; color: $accent; }
.head small, .q { color: $quiet; font-size: 9pt; }
.rule { border-bottom: 0.6mm solid $accent; margin: 3mm 0 4mm; }
.title { text-align: center; font-size: 17pt; text-outline: 0.2mm $ink; margin: 0 0 4mm; }
.box { width: 100%; border-collapse: collapse; margin-bottom: 4mm; }
.box td { border: 0.25mm solid $line; padding: 2mm 3mm; vertical-align: top; }
.box td.l { background: $tint; color: $quiet; font-size: 9.5pt; width: 17%; }
.sums { width: 100%; border-collapse: collapse; margin-bottom: 4mm; }
.sums td { border: 0.25mm solid $line; text-align: center; padding: 2mm; }
.sums .n { font-size: 14pt; text-outline: 0.16mm $ink; }
.days { width: 100%; border-collapse: collapse; margin-bottom: 4mm; }
.days th { background: $tint; border: 0.25mm solid $line; color: $quiet; font-weight: normal; font-size: 9.5pt; padding: 1.8mm; }
.days td { border: 0.25mm solid $line; text-align: center; padding: " . ($tight ? '0.7mm' : '1.7mm') . " 1mm; }
.days td.gap, .days th.gap { border: 0; background: none; width: 3%; }
.clause { line-height: " . ($tight ? '1.55' : '1.75') . "; margin-bottom: " . ($tight ? '0.6mm' : '1.4mm') . "; }
.sign { width: 100%; border-collapse: collapse; margin-top: " . ($tight ? '4mm' : '7mm') . "; page-break-inside: avoid; }
.sign td { width: 46%; border: 0.25mm solid $line; text-align: center; padding: 2mm; }
.sign td.gap { width: 8%; border: 0; }
.sign td.room { height: " . ($tight ? '17mm' : '24mm') . "; }
</style>";

// The letterhead
$logo = Branding::logoPath();
$html = '<table class="head"><tr>'
    . '<td style="text-align:right"><span class="name">' . $e(Branding::printName()) . '</span><br><small>'
    . $e(Branding::address()) . (Branding::address() !== '' && Branding::phones() ? '<br>' : '') . implode(' &nbsp; ', array_map($ltr, Branding::phones())) . '</small></td>'
    . '<td style="text-align:left;width:26mm">' . (is_file($logo) ? '<img src="' . $e($logo) . '" style="height:19mm">' : '') . '</td>'
    . '</tr></table><div class="rule"></div>'
    . '<div class="title">گرێبەستی قیست</div>';

// Who, and for which work
$who = $sheet['patient'];
$html .= '<table class="box">'
    . '<tr><td class="l">نەخۆش</td><td class="b">' . $e($who['name']) . '</td><td class="l">کۆد</td><td>' . $ltr($who['code']) . '</td></tr>'
    . '<tr><td class="l">مۆبایل</td><td>' . implode(' &nbsp; ', array_map($ltr, array_filter([$who['phone'], $who['phone2']], 'strlen'))) . '</td>'
    . '<td class="l">ناونیشان</td><td>' . $e($who['address']) . '</td></tr>'
    . '<tr><td class="l">دکتۆر</td><td>' . $e($sheet['doctor']) . '</td><td class="l">' . ($sheet['invoice_no'] !== '' ? 'وەسڵ' : 'کەیس') . '</td><td>'
    . $ltr($sheet['invoice_no'] !== '' ? $sheet['invoice_no'] : $sheet['case_no']) . '</td></tr>'
    . '<tr><td class="l">ژمارەی پلان</td><td>' . ($sheet['plan_id'] ? $ltr('P-' . $sheet['plan_id']) : '—') . '</td><td class="l">ڕێکەوت</td><td>' . $day($sheet['date']) . '</td></tr>'
    . '</table>';

// How much
$sums = [['کۆی گشتی', $sheet['total']], ['پێشەکی', $sheet['down']], ['دەکەوێتە سەر قیست', $sheet['on_plan']]];
$html .= '<table class="sums"><tr>';
foreach ($sums as [$label, $amount]) {
    $html .= '<td><span class="q">' . $label . '</span><br><span class="n">' . $money($amount) . '</span> <span class="q">دینار</span></td>';
}
$html .= '</tr></table>';

// When
$head = '<th style="width:' . ($columns > 1 ? 8 : 10) . '%">قیست</th><th>ڕۆژی دانەوە</th><th>بڕ (دینار)</th><th style="width:' . ($columns > 1 ? 14 : 34) . '%">دراوە</th>';
$html .= '<table class="days"><thead><tr>' . implode('<th class="gap"></th>', array_fill(0, $columns, $head)) . '</tr></thead><tbody>';
for ($i = 0; $i < $perColumn; $i++) {
    $cells = [];
    for ($c = 0; $c < $columns; $c++) {
        $row = $sheet['rows'][$c * $perColumn + $i] ?? null;
        if (!$row) {
            $cells[] = '<td class="gap"></td><td class="gap"></td><td class="gap"></td><td class="gap"></td>';
            continue;
        }
        // Left empty to be written on by hand, unless the money is in already.
        $state = $row['state'] === 'paid' ? ($row['paid_on'] ? $day($row['paid_on']) : 'دراوە')
            : ($row['state'] === 'partial' ? $money($row['paid']) : (['skipped' => 'لەسەری نەماوە', 'moved' => 'گوازرایەوە'][$row['state']] ?? ''));
        $cells[] = '<td>' . $row['no'] . '</td><td>' . $day($row['date']) . '</td><td class="b">' . ($row['state'] === 'moved' ? '—' : $money($row['amount'])) . '</td><td class="q">' . $state . '</td>';
    }
    $html .= '<tr>' . implode('<td class="gap"></td>', $cells) . '</tr>';
}
$html .= '</tbody></table>';
if ($sheet['started']) {
    $html .= '<div class="q" style="margin:-2mm 0 4mm">تا ' . $day(date('Y-m-d')) . ': ' . $money($sheet['paid']) . ' دراوە'
        . ($sheet['waived'] > 0.009 ? '، ' . $money($sheet['waived']) . ' لابراوە' : '') . '، ' . $money($sheet['left']) . ' ماوە.</div>';
}

// What both sides agree to, never on another page than the signatures
$html .= '<div style="page-break-inside:avoid">';
foreach ($sheet['clauses'] as $i => $clause) {
    $html .= '<div class="clause"><span class="b">' . ($i + 1) . '-</span> ' . $e($clause) . '</div>';
}

$blank = 'ڕێکەوت: ..... / ..... / ..........';
$html .= '<table class="sign">'
    . '<tr><td class="b" style="background:' . $tint . '">نەخۆش یان بەخێوکەری</td><td class="gap"></td><td class="b" style="background:' . $tint . '">کلینیک</td></tr>'
    . '<tr><td class="room"></td><td class="gap"></td><td class="room"></td></tr>'
    . '<tr><td>' . $e($who['name']) . '<br><span class="q">' . $blank . '</span></td><td class="gap"></td><td>' . $e(Branding::printName()) . '<br><span class="q">' . $blank . '</span></td></tr>'
    . '</table></div>';

$pdf = new InvoicePdfService([
    'orientation' => 'P', 'format' => 'A4', 'show_header' => 0, 'show_footer' => 0, 'font_size' => 11,
    'margin_top_mm' => 12, 'margin_bottom_mm' => 14, 'margin_left_mm' => 15, 'margin_right_mm' => 15,
]);
$pdf->getMpdf()->SetHTMLFooter('<table width="100%" dir="rtl" style="font-family:nrt;font-size:8.5pt;color:' . $quiet . '"><tr><td style="text-align:right">'
    . $e($who['name']) . ' &nbsp;·&nbsp; ' . $ltr($who['code']) . '</td><td style="text-align:left">لاپەڕە {PAGENO} لە {nbpg}</td></tr></table>');
$pdf->setTitle('گرێبەستی قیست — ' . $who['name']);
$pdf->setContent($css . $html);
$pdf->output('installment-contract-' . ($sheet['plan_id'] ?: 'sample') . '.pdf', 'I');
