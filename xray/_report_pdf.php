<?php
/**
 * ڕاپۆرتی ئێکسڕەی — PDF (mPDF). Included by xray/report.php (?export=pdf) with
 * its variables in scope: the period ($from, $to, $basis), the filters as
 * words ($filterWords), the figures ($tot, $byState, $byType) and the list
 * ($list — one row per patient per day, or per request, $rowsMode) with the
 * page's own helpers ($stateOf, $typesOf, $roomsOf). The same rows the screen
 * shows, so the paper never disagrees with it.
 *
 * Landscape A4, tables only (mPDF has no grid or flex): the clinic's head,
 * the figures as a strip, the money states and the types side by side, then
 * the list with its total row. The list's head repeats on every page.
 */

require_once __DIR__ . '/../services/InvoicePdfService.php';
require __DIR__ . '/../includes/clinic_branding.php';

$pe = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$pm = static fn($v) => number_format((float)$v);
$ltr = static fn(string $s) => '<bdo dir="ltr">' . $s . '</bdo>';
$viewer = $auth->getCurrentUser();
// short words for the two state columns, so a row stays one line
$shortMoney = ['paid' => 'دراوە', 'partial' => 'بەشێکی', 'debt' => 'قەرز', 'pending' => 'چاوەڕوان', 'free' => 'بێ بەرامبەر', 'refunded' => 'گەڕێنراوە'];
$shortRoom = ['pending_accountant' => 'لای ژمێریار', 'returned_to_accountant' => 'گەڕێنراوە', 'pending_xray' => 'لە ڕیز', 'in_xray' => 'لە ژوور', 'completed' => 'تەواوبوو', 'cancelled' => 'هەڵوەشاوە'];
$shortRooms = static fn(array $g): string => implode('، ', array_map(fn($k) => $shortRoom[$k] ?? (XR_ROOM_STATES[$k] ?? $k), array_keys($g['rooms'])));
$periodText = $from === $to ? $from : $from . ' بۆ ' . $to;
// the dates LTR, the word between them RTL
$periodHtml = $from === $to ? $ltr($pe($from)) : $ltr($pe($from)) . ' بۆ ' . $ltr($pe($to));

$css = '
<style>
body { font-family: nrt; direction: rtl; font-size: 8.5pt; color: #172b3a; line-height: 1.25; }
.head { width: 100%; border-collapse: collapse; border-bottom: 0.6mm solid #0e9f9a; margin-bottom: 2.5mm; }
.head td { vertical-align: middle; padding-bottom: 1.5mm; }
.clinic { font-size: 11pt; font-weight: bold; color: #0b5f8a; }
.sub { font-size: 7.5pt; color: #64748b; }
.title { font-size: 15pt; font-weight: bold; color: #0f172a; }
.period { font-size: 9pt; color: #334155; }
.filters { font-size: 7.5pt; color: #64748b; }
.strip { width: 100%; border-collapse: separate; border-spacing: 1.5mm 0; margin: 0 -1.5mm 2.5mm; }
.strip td { border: 0.25mm solid #e2e8f0; border-top: 1mm solid #3b82f6; background: #ffffff; text-align: center; padding: 1mm 1mm; }
.strip .v { font-size: 12pt; font-weight: bold; color: #0f172a; }
.strip .l { font-size: 7.5pt; color: #334155; font-weight: bold; }
.strip .s { font-size: 6.8pt; color: #64748b; }
.two { width: 100%; border-collapse: separate; border-spacing: 2mm 0; margin: 0 -2mm 2.5mm; }
.two > tr > td { vertical-align: top; padding: 0; }
.mini { width: 100%; border-collapse: collapse; }
.mini th { background: #eef4fc; color: #1e293b; font-size: 7.5pt; padding: 1.2mm 2mm; text-align: right; border-bottom: 0.3mm solid #cbd5e1; }
.mini td { font-size: 7.4pt; padding: 0.7mm 2mm; border-bottom: 0.2mm solid #eef2f5; }
.mini td.n { text-align: left; direction: ltr; }
.sec { background: #0e9f9a; color: #ffffff; font-size: 9.5pt; font-weight: bold; padding: 1.5mm 3mm; margin: 1mm 0 0; }
.tbl { width: 100%; border-collapse: collapse; }
.tbl th { background: #f1f5f9; color: #1e293b; font-size: 7.2pt; padding: 1mm 1.2mm; text-align: right; border-bottom: 0.4mm solid #cbd5e1; }
.tbl td { font-size: 7.3pt; padding: 0.6mm 1.2mm; border-bottom: 0.2mm solid #e5e7eb; vertical-align: top; line-height: 1.2; }
.tbl td.n, .tbl th.n { text-align: left; direction: ltr; }
.tbl td.c, .tbl th.c { text-align: center; }
.tbl .i { color: #94a3b8; text-align: center; }
.tbl .small { font-size: 6.2pt; color: #64748b; }
.tbl .pos { color: #15803d; font-weight: bold; }
.tbl .neg { color: #be123c; font-weight: bold; }
.tbl tr.alt td { background: #f8fafc; }
.tbl tr.tot td { background: #eef4fc; font-weight: bold; border-top: 0.4mm solid #94a3b8; }
.st { font-weight: bold; }
.note { font-size: 7.2pt; color: #64748b; margin-top: 1.5mm; }
</style>';

// ── the head ──
$html = $css . '
<table class="head"><tr>
    <td style="width:16mm;">' . (is_file($logoPath) ? '<img src="' . $pe($logoPath) . '" style="width:14mm;">' : '') . '</td>
    <td>
        <div class="clinic">' . $pe($clinicName) . '</div>
        <div class="sub">' . $pe(implode(' — ', array_filter([implode(' · ', $clinicPhones), $clinicAddress]))) . '</div>
    </td>
    <td style="text-align:center;">
        <div class="title">ڕاپۆرتی ئێکسڕەی</div>
        <div class="period">' . $periodHtml . ' · بەپێی ' . ($basis === 'money' ? 'بەرواری پارەدان' : 'بەرواری داواکاری') . '</div>
        ' . ($filterWords ? '<div class="filters">پاڵاوتن: ' . $pe(implode(' · ', $filterWords)) . '</div>' : '') . '
    </td>
    <td style="width:48mm;text-align:left;direction:rtl;" class="sub">
        <div style="direction:rtl;">چاپکراوە لەلایەن ' . $pe($viewer['full_name'] ?? '') . '</div>
        <div>' . $ltr(date('Y-m-d H:i')) . '</div>
        <div style="direction:rtl;">' . ($rowsMode === 'patient' ? 'هەر نەخۆشێک یەک ڕیز لە ڕۆژێکدا' : 'هەر داواکارییەک ڕیزێک') . '</div>
    </td>
</tr></table>';

// ── the figures ──
$cells = [
    ['#6366f1', $pm($tot['patients']), 'نەخۆش', $pm($tot['requests']) . ' داواکاری'],
    ['#0e9f9a', $pm($tot['completed']), 'ئێکسڕەی کراو', 'تەواوبوو'],
    ['#3b82f6', $pm($tot['final']), 'کۆی گشتی', 'داشکاندن ' . $pm($tot['discount'])],
    ['#15803d', $pm($byState['paid']['n']), 'دراوە (نەقد)', $pm($byState['paid']['amount'])],
    ['#b45309', $pm($byState['partial']['n']), 'بەشێکی دراوە', $pm($byState['partial']['amount'])],
    ['#be123c', $pm($byState['debt']['n']), 'قەرز (نەدراوە)', $pm($byState['debt']['amount'])],
    ['#1d4ed8', $pm($byState['pending']['n']), 'چاوەڕوانی ژمێریار', $pm($byState['pending']['amount'])],
    ['#6d28d9', $pm($byState['free']['n']), 'بێ بەرامبەر', 'بێ پارە'],
    ['#15803d', $pm($tot['received']), 'کۆی وەرگیراو', 'پارەی هاتوو'],
    ['#be123c', $pm($tot['remaining']), 'کۆی ماوە', 'قەرزی نەدراو'],
];
$html .= '<table class="strip"><tr>';
foreach ($cells as [$c, $v, $l, $s]) {
    $html .= '<td style="border-top-color:' . $c . ';width:10%;"><div class="v">' . $ltr($v) . '</div><div class="l">' . $l . '</div><div class="s">' . $s . '</div></td>';
}
$html .= '</tr></table>';

// ── by type, by money state — side by side ──
$typesTable = '<table class="mini"><tr><th>جۆری ئێکسڕەی</th><th class="n">ژمارە</th><th class="n">وەرگیراو</th></tr>';
foreach (XrayManager::TYPES as $k => $label) {
    if (!$byType[$k]['n']) {
        continue;
    }
    $typesTable .= '<tr><td>' . $pe($label) . '</td><td class="n">' . $pm($byType[$k]['n']) . '</td><td class="n">' . $pm($byType[$k]['received']) . '</td></tr>';
}
$typesTable .= '</table>';
$statesTable = '<table class="mini"><tr><th>دۆخی پارە</th><th class="n">ژمارە</th><th class="n">بڕ</th></tr>';
foreach (XR_MONEY_STATES as $k => [$label, $colour]) {
    if (!$byState[$k]['n']) {
        continue;
    }
    $statesTable .= '<tr><td style="color:' . $colour . ';font-weight:bold;">' . $label . '</td><td class="n">' . $pm($byState[$k]['n']) . '</td><td class="n">' . ($k === 'free' ? '—' : $pm($byState[$k]['amount'])) . '</td></tr>';
}
$statesTable .= '</table>';
$html .= '<table class="two"><tr><td style="width:50%;">' . $typesTable . '</td><td style="width:50%;">' . $statesTable . '</td></tr></table>';

// ── the list ──
$html .= '<div class="sec">' . ($rowsMode === 'patient' ? 'نەخۆشەکان' : 'داواکارییەکان') . ' (' . $pm(count($list)) . ')</div>';
if (!$list) {
    $html .= '<div class="note">هیچ ئێکسڕەیەک لەم ماوەیەدا نییە.</div>';
} else {
    $html .= '<table class="tbl"><thead><tr>
        <th class="i" style="width:6mm;">#</th><th style="width:27mm;">بەروار</th><th style="width:23mm;">ژمارەی داواکاری</th><th style="width:44mm;">نەخۆش</th><th style="width:25mm;">دکتۆر</th>
        <th style="width:20mm;">ئێکسڕەی</th><th class="c" style="width:6mm;">ژ.</th>
        <th class="n" style="width:15mm;">نرخ</th><th class="n" style="width:14mm;">داشکاندن</th><th class="n" style="width:16mm;">کۆی کۆتایی</th>
        <th class="n" style="width:16mm;">وەرگیراو</th><th class="n" style="width:16mm;">ماوە</th><th style="width:18mm;">پارە</th><th style="width:23mm;">دۆخی ئێکسڕەی</th>
    </tr></thead><tbody>';
    foreach ($list as $i => $g) {
        $s = $stateOf($g);
        [$sl, $sc] = XR_MONEY_STATES[$s] ?? [$s, '#475569'];
        $html .= '<tr' . ($i % 2 ? ' class="alt"' : '') . '>'
            . '<td class="i">' . ($i + 1) . '</td>'
            . '<td style="white-space:nowrap;">' . $ltr($pe($g['at'])) . '</td>'
            . '<td class="small" style="white-space:nowrap;">' . $ltr(implode('<br>', array_map($pe, $g['numbers']))) . '</td>'
            . '<td>' . $pe($g['patient_name']) . ' <span class="small">' . $ltr($pe($g['patient_code'])) . '</span></td>'
            . '<td>' . $pe(implode('، ', array_keys($g['doctors']))) . ($g['external'] ? ' <span class="small">(دەرەوە)</span>' : '') . '</td>'
            . '<td>' . $pe($typesOf($g)) . '</td>'
            . '<td class="c">' . $pm($g['n']) . '</td>'
            . '<td class="n">' . $pm($g['price']) . '</td>'
            . '<td class="n">' . ($g['discount'] > 0.5 ? $pm($g['discount']) : '—') . '</td>'
            . '<td class="n">' . $pm($g['final']) . '</td>'
            . '<td class="n' . ($g['received'] > 0.5 ? ' pos' : '') . '">' . $pm($g['received']) . '</td>'
            . '<td class="n' . ($g['remaining'] > 0.5 ? ' neg' : '') . '">' . $pm($g['remaining']) . '</td>'
            . '<td class="st" style="color:' . $sc . ';white-space:nowrap;">' . ($shortMoney[$s] ?? $sl) . '</td>'
            . '<td style="white-space:nowrap;">' . $pe($shortRooms($g)) . '</td>'
            . '</tr>';
    }
    $html .= '<tr class="tot"><td></td><td>کۆ</td><td></td><td>' . $pm($tot['patients']) . ' نەخۆش</td><td></td><td></td><td class="c">' . $pm($tot['requests']) . '</td>'
        . '<td class="n"></td><td class="n">' . $pm($tot['discount']) . '</td><td class="n">' . $pm($tot['final']) . '</td>'
        . '<td class="n pos">' . $pm($tot['received']) . '</td><td class="n neg">' . $pm($tot['remaining']) . '</td><td></td><td></td></tr>';
    $html .= '</tbody></table>';
    if ($capped) {
        $html .= '<div class="note">تەنها ٣٬٠٠٠ داواکاری لێرەیە — ماوەکە کورتتر بکەرەوە یان پاڵاوتن بەکاربهێنە.</div>';
    }
    if ($rowsMode === 'patient') {
        $html .= '<div class="note">هەر نەخۆشێک لە ڕۆژێکدا یەک ڕیزە: ئێکسڕەیەکانی ئەو ڕۆژەی پێکەوە (ژمارەی داواکارییەکان لەژێر بەروارەکە)، و پارەکانیان کۆکراوە.</div>';
    }
}

$pdf = new InvoicePdfService([
    'orientation'      => 'L',
    'format'           => 'A4',
    'show_header'      => 0,
    'show_footer'      => 0,
    'margin_top_mm'    => 8,
    'margin_bottom_mm' => 17,
    'margin_left_mm'   => 8,
    'margin_right_mm'  => 8,
]);
$pdf->setTitle('ڕاپۆرتی ئێکسڕەی — ' . $periodText);
$pdf->getMpdf()->SetHTMLFooter(
    '<table width="100%" style="font-family:nrt;font-size:7pt;color:#7a8b98;border-top:0.2mm solid #d5dde3;">'
    . '<tr><td style="text-align:right;">' . $pe($clinicName) . ' — ڕاپۆرتی ئێکسڕەی ' . $periodHtml . '</td>'
    . '<td style="text-align:left;direction:ltr;">{PAGENO} / {nbpg}</td></tr></table>'
);
$pdf->setContent($html);
$pdf->output('xray-report-' . $from . ($from !== $to ? '_' . $to : '') . '.pdf', 'I');
exit;
