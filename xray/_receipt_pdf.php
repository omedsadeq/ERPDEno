<?php
/**
 * The X-ray form as a PDF (xray/receipt.php?pdf=1) — the same sheet the browser
 * prints, drawn with plain tables because that is what mPDF lays out reliably.
 *
 * What it says comes from xrayReceiptFigures() in receipt.php; only the drawing
 * is here. One A5 page, like the printed form: when a long note does not fit,
 * the whole sheet is drawn a little smaller.
 */

require_once __DIR__ . '/../services/InvoicePdfService.php';

function xrayReceiptPdf(array $request, array $figures, $patientAge, ?array $nextAppointment): \Mpdf\Mpdf
{
    $scales = [1.0, 0.92, 0.84, 0.76, 0.68, 0.6];
    foreach ($scales as $n => $scale) {
        $pdf = new InvoicePdfService([
            'orientation' => 'P', 'format' => 'A5', 'show_header' => 0, 'show_footer' => 0, 'font_size' => 9,
            'direction' => 'rtl',
            'margin_top_mm' => 6, 'margin_bottom_mm' => 6, 'margin_left_mm' => 6, 'margin_right_mm' => 6,
        ]);
        $pdf->setTitle('X-Ray Request - ' . $request['request_number']);
        $mpdf = $pdf->getMpdf();
        // NRT has no ✓ and no accented letters: take those from a font that does
        $mpdf->useSubstitutions = true;
        $mpdf->WriteHTML(xrayReceiptPdfHtml($request, $figures, $patientAge, $nextAppointment, $scale));
        if ($mpdf->page <= 1 || $n === count($scales) - 1) {
            break;
        }
    }
    return $mpdf;
}

function xrayReceiptPdfHtml(array $request, array $figures, $patientAge, ?array $nextAppointment, float $scale): string
{
    $e = static function ($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
    $ltr = static function ($v) use ($e): string { return '<bdi dir="ltr">' . $e($v) . '</bdi>'; };
    $pt = static function (float $size) use ($scale): string { return round($size * $scale, 2) . 'pt'; };
    $mm = static function (float $size) use ($scale): string { return round($size * $scale, 2) . 'mm'; };
    $orDots = static function ($v) use ($e): string { return trim((string)$v) !== '' ? $e($v) : '........'; };
    // ◉ ○ and ☑ ☐ — a character survives every viewer and a black-and-white print
    $mark = static function (bool $on, string $shape = 'circle'): string {
        $sign = $shape === 'circle' ? ($on ? '&#9673;' : '&#9675;') : ($on ? '&#9745;' : '&#9744;');
        return '<span class="mark">' . $sign . '</span>&nbsp;';
    };
    $option = static function (bool $on, string $label, string $shape = 'circle', string $bold = '') use ($mark, $e): string {
        // left-to-right, or the Kurdish page turns «CBCT (3D)» into «(CBCT (3D»
        return $mark($on, $shape) . '<bdi dir="ltr" class="en">' . $e($label) . ($bold !== '' ? ' — <b>' . $e($bold) . '</b>' : '') . '</bdi>';
    };
    $title = static function (string $text) use ($e): string {
        return '<div class="title"><span class="mark">&#9632;</span> ' . $e($text) . ' :</div>';
    };

    $accent = '#6a5a8e';
    // NRT has no bold face: a thin outline in the text colour stands in for it.
    $css = "<style>
.sheet { border: 0.5mm solid $accent; padding: {$mm(1.8)} {$mm(2.4)}; font-family: nrt; font-size: {$pt(9)}; color: #333; line-height: 1.35; }
table { border-collapse: collapse; width: 100%; margin: 0; font-family: nrt; font-size: {$pt(9)}; color: #333; }
td { padding: 0; vertical-align: middle; }
.en { font-family: freesans; }
.mark { font-family: dejavusans; font-size: {$pt(10)}; color: #222; }
.b { text-outline: 0.1mm #333; }
.name { font-size: {$pt(13)}; color: #2a2a5a; text-outline: 0.15mm #2a2a5a; }
.dept { font-size: {$pt(9.5)}; color: #8a6aaa; text-outline: 0.1mm #8a6aaa; }
.small { font-size: {$pt(7.5)}; color: #444; }
.en-name { font-family: freesans; font-weight: bold; font-size: {$pt(6)}; color: #2a2a5a; }
.rule { border-top: 0.5mm solid $accent; margin: {$mm(1.2)} 0; }
.thin { border-top: 0.2mm solid #ccc; margin: {$mm(1.4)} 0; }
.who td { padding: {$mm(0.9)} 0; }
.who td.v { border-bottom: 0.2mm dotted #333; text-align: center; white-space: nowrap; }
.who td.l { white-space: nowrap; padding-left: {$mm(1)}; padding-right: {$mm(1)}; text-outline: 0.1mm #333; }
.title { font-family: freesans; font-weight: bold; font-size: {$pt(9)}; color: #000; margin: {$mm(1.6)} 0 {$mm(0.8)}; }
.opts td { padding: {$mm(0.55)} 0; }
.cross td { border: 0.2mm solid #999; width: 50%; height: {$mm(5.4)}; text-align: center; font-family: freesans; font-weight: bold; font-size: {$pt(8.5)}; }
.cbct-areas { font-family: freesans; }
.note { font-size: {$pt(8)}; }
.money { border: 0.25mm solid; }
.money td { padding: {$mm(0.5)} {$mm(1)}; }
.dots { border-bottom: 0.2mm dotted #333; }
.foot { text-align: center; font-size: {$pt(6.5)}; color: #666; }
</style>";

    // ── Letterhead ──
    $logo = Branding::logoPath();
    $phones = Branding::phones();
    $html = '<div class="sheet"><table><tr>'
        . '<td style="width:' . $mm(18) . ';text-align:center;vertical-align:top">'
        . (is_file($logo) ? '<img src="' . $e($logo) . '" style="height:' . $mm(12.5) . '"><br>' : '')
        . '<span class="en-name">' . $e(Branding::nameEn()) . '</span></td>'
        . '<td style="text-align:right;vertical-align:top;line-height:1.55;padding-right:' . $mm(2.5) . '"><span class="name">' . $e(Branding::printName()) . '</span><br>'
        . '<span class="dept">بەشی تیشک ( أشعة )</span><br>'
        . ($phones ? '<span class="small">' . $ltr(implode(' - ', $phones)) . '</span><br>' : '')
        . '<span class="small">' . $e(Branding::address()) . '</span></td>'
        . '</tr></table><div class="rule"></div>';

    // ── Who the patient is, who sent them and when ──
    $made = strtotime((string)$request['created_at']);
    $html .= '<table class="who"><tr>'
        . '<td class="l" style="width:9%">ناو :</td><td class="v" style="width:51%">' . $e($request['patient_name'] ?? '') . '</td>'
        . '<td class="l" style="width:14%">تەمەن :</td><td class="v" style="width:26%">' . $orDots($patientAge ?: '') . '</td>'
        . '</tr></table><table class="who"><tr>'
        . '<td class="l" style="width:18%">دکتۆری نێردراو :</td><td class="v" style="width:26%">' . $orDots($figures['doctorName']) . '</td>'
        . '<td class="l" style="width:13%">ژ. مۆبایل :</td><td class="v" style="width:17%">' . ($figures['patientPhone'] !== '' ? $ltr($figures['patientPhone']) : '........') . '</td>'
        . '<td class="l" style="width:10%">ڕێکەوت :</td><td class="v" style="width:16%">' . '<bdi dir="ltr">' . date('j', $made) . '&nbsp;/&nbsp;' . date('n', $made) . '&nbsp;/&nbsp;' . date('Y', $made) . '</bdi>' . '</td>'
        . '</tr></table><div class="thin"></div>';

    // ── Which image ──
    $type = $request['xray_type'] ?? '';
    $cbct = $type === 'cbct' ? (XRAY_CBCT_OPTIONS[$request['cbct_option'] ?? '']['en'] ?? '') : '';
    $html .= $title('Please Specify the Radiographic Image')
        . '<table class="opts"><tr>'
        . '<td style="width:34%">' . $option($type === 'panoramic', 'Panoramic') . '</td>'
        . '<td style="width:33%">' . $option($type === 'cephalometric', 'Cephalometric') . '</td>'
        . '<td style="width:33%">' . $option($type === 'periapical', 'Periapical') . '</td></tr>'
        . '<tr><td colspan="3">' . $option($type === 'cbct', 'CBCT (3D)', 'circle', $cbct) . '</td></tr>'
        . '<tr><td colspan="3">' . $option(!empty($request['full_mouth']), 'Full Mouth', 'square') . '</td></tr></table>';

    // Left on the left of the page and Right on the right, as the doctor picked
    // them: the table is LTR so the RTL page cannot hand over a mirror image.
    $quadrant = static function (string $q) use ($figures, $e): string {
        return $figures['teethQuadrants'][$q] ? $e(implode(', ', $figures['teethQuadrants'][$q])) : '&nbsp;';
    };
    $where = $figures['cbctAreas']
        ? CbctAreas::html($figures['cbctAreas'])
        : '<table class="cross" dir="ltr"><tr><td>' . $quadrant('UL') . '</td><td>' . $quadrant('UR') . '</td></tr>'
            . '<tr><td>' . $quadrant('LL') . '</td><td>' . $quadrant('LR') . '</td></tr></table>'
            . (!empty($request['determine_details']) ? '<div class="note">' . $e($request['determine_details']) . '</div>' : '');
    $html .= '<table><tr><td style="width:' . $mm(28) . '">'
        . $option(!empty($request['determine_details']) || $figures['hasChartTeeth'], 'Or Determine', 'square')
        . '</td><td>' . $where . '</td></tr></table>';

    // ── Why ──
    $reasons = [
        ['implant' => 'Dental Implant', 'impaction' => 'Impactions'],
        ['pathology' => 'Pathology', 'trauma' => 'Maxillofacial Trauma'],
        ['endo' => 'Endo', 'other' => 'Other'],
    ];
    $html .= $title('Please Specify the Reason') . '<table class="opts">';
    foreach ($reasons as $pair) {
        $html .= '<tr>';
        foreach ($pair as $key => $label) {
            $html .= '<td style="width:50%">' . $option(($request['xray_reason'] ?? '') === $key, $label) . '</td>';
        }
        $html .= '</tr>';
    }
    $html .= '</table>';

    // ── Money ──
    $mode = $figures['paymentMode'];
    $money = '';
    if ($mode === 'free') {
        $money = '<table class="money" style="border-color:#999;background-color:#f4f4f4"><tr><td class="b" style="text-align:center">بێ بەرامبەر</td></tr></table>';
    } elseif ($figures['printedAmount'] > 0) {
        [$edge, $tint, $ink, $line] = $mode === 'debt'
            ? ['#b03a2e', '#fdf3f2', '#96271a', '#f0d9d6']
            : [$accent, '#f6f4fa', '#4a3f6b', '#ddd8e8'];
        $cell = static function (string $label, float $amount, string $color) use ($line, $pt): string {
            $style = 'border-top:0.2mm solid ' . $line . ';font-size:' . $pt(7.5) . ';';
            return '<td style="' . $style . 'color:#6b6480;text-align:right">' . $label . '</td>'
                . '<td style="' . $style . 'color:' . $color . ';text-align:left;font-family:freesans;font-weight:bold">' . number_format($amount) . '</td>';
        };
        $money = '<table class="money" style="border-color:' . $edge . ';background-color:' . $tint . '">'
            . '<tr><td colspan="4" style="text-align:center;font-size:' . $pt(8) . ';color:' . $ink . ';text-outline:0.1mm ' . $ink . '">' . $figures['amountLabel'] . '</td></tr>'
            . '<tr><td colspan="4" style="text-align:center;font-family:freesans"><bdi dir="ltr"><span style="font-size:' . $pt(13) . ';font-weight:bold;color:#1a1a1a">'
            . number_format($figures['amountValue']) . '</span> <span style="font-size:' . $pt(7.5) . ';color:#666">IQD</span></bdi></td></tr>'
            . '<tr>' . $cell('کۆی گشتی', $figures['grossAmount'], '#1a1a1a') . $cell('داشکاندن', $figures['discountAmount'], '#1a1a1a') . '</tr>'
            . '<tr>' . $cell('بڕی وەرگیراوە', $figures['receivedAmount'], '#14713b') . $cell('ماوە', $figures['remainingAmount'], '#96271a') . '</tr>'
            . '</table>';
    }
    $html .= $title('Payment')
        . '<table><tr>'
        . '<td style="width:17%">' . $option($mode === 'cash', 'Cash') . '</td>'
        . '<td style="width:23%">' . $option($mode === 'free', "Don't Cash") . '</td>'
        . '<td style="width:17%">' . $option($mode === 'debt', 'Debt') . '</td>'
        . '<td style="width:43%">' . $money . '</td></tr></table>'
        . '<table style="margin-top:' . $mm(0.8) . '"><tr><td class="en" style="width:12%">Reason:</td><td class="dots">'
        . ($mode === 'cash' ? '' : $e($request['payment_reason'] ?? '')) . '&nbsp;</td></tr></table>';

    // ── Notes, with one spare line to write on ──
    $html .= $title('Notes')
        . '<div class="dots">' . (trim((string)($request['notes'] ?? '')) !== '' ? nl2br($e($request['notes'])) : '&nbsp;') . '</div>'
        . '<div class="dots">&nbsp;</div>';

    // ── Signature ──
    $html .= '<div class="title">&gt; Name &amp; Signature</div>'
        . '<table><tr><td class="dots" style="text-align:left;padding-left:' . $mm(2) . ';height:' . $mm(7.5) . ';vertical-align:bottom">د. ' . $e($figures['doctorName']) . '</td></tr></table>';

    if ($nextAppointment) {
        $html .= '<table style="margin-top:' . $mm(1.6) . '"><tr><td style="border:0.25mm solid ' . $accent . ';background-color:#f6f4fa;color:#2a2a5a;text-align:center;padding:' . $mm(0.8) . ' ' . $mm(2) . ';font-size:' . $pt(8.5) . '">'
            . 'مەوعیدی داهاتوو : <span style="text-outline:0.1mm #2a2a5a">' . $e($nextAppointment['day']) . ' ' . $ltr($nextAppointment['date_display'])
            . ' — کاتژمێر ' . $ltr($nextAppointment['time']) . '</span>'
            . (!empty($nextAppointment['doctor_name']) ? ' — ' . $e($nextAppointment['doctor_name']) : '') . '</td></tr></table>';
    }

    // ── Footer ──
    $html .= '<div class="thin"></div>'
        . '<div class="foot">' . implode(' &nbsp;&nbsp; ', array_map($ltr, Branding::socials())) . '</div>'
        . '<div class="foot" style="font-size:' . $pt(9) . ';color:#777">ژمارەی داواکاری: <bdi dir="ltr" style="font-family:freesans;font-weight:bold">' . $e($request['request_number']) . '</bdi></div>'
        . '</div>';

    return $css . $html;
}
