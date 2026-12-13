<?php
/**
 * گرێبەستی کارکردن — PDF (mPDF), as the clinic's paper contract.
 *
 *   ?id=N        one employee's contract
 *   ?blank=1     the template, blank, to print and fill by hand
 *
 * hr.contracts.view; the document is hr/_contract_doc.php's, the same the
 * editor previews, with a band at the top, the page number at the foot and
 * the clinic's logo faint behind the text.
 */

require_once __DIR__ . '/_bootstrap.php';
hr_require('hr.contracts.view');
require_once __DIR__ . '/_contract_doc.php';
require_once __DIR__ . '/../services/InvoicePdfService.php';

$model = new HrContract();
if (!empty($_GET['blank'])) {
    $c = hr_contract_blank($model->template());
    $file = 'contract-blank.pdf';
} else {
    $c = $model->get((int)($_GET['id'] ?? 0));
    if (!$c) {
        hr_flash('error', 'گرێبەست نەدۆزرایەوە');
        hr_redirect(APP_URL . '/hr/contracts.php');
    }
    $file = 'contract-' . $c['contract_no'] . '.pdf';
}

$html = hr_contract_doc_css(true) . hr_contract_doc_html($c, true);

$pdf = new InvoicePdfService([
    'orientation'      => 'P',
    'format'           => 'A4',
    'show_header'      => 0,
    'show_footer'      => 0,
    'font_size'        => 13,
    'margin_top_mm'    => 20,
    'margin_bottom_mm' => 20,
    'margin_left_mm'   => 22,
    'margin_right_mm'  => 22,
]);
$mpdf = $pdf->getMpdf();
// a thin navy and teal band at the top of each page, the contract and page number at the foot
$mpdf->SetHTMLHeader('<div style="border-bottom:0.9mm solid ' . GK_NAVY . ';"></div><div style="height:0.7mm;"></div><div style="border-bottom:0.4mm solid ' . GK_TEAL . ';"></div>');
$mpdf->SetHTMLFooter(hr_contract_doc_footer($c));
// the clinic's logo, faint, behind the text (an RGB logo: mPDF draws it without GD)
$logo = Branding::logoPath();
if (is_file($logo)) {
    $mpdf->SetWatermarkImage($logo, 0.04, [95, 95], 'F');
    $mpdf->showWatermarkImage = true;
    $mpdf->watermarkImgBehind = false;   // over the page, so a signature's white ground does not cut it
}
$pdf->setTitle(($c['title'] ?: HrContract::DEFAULT_TITLE) . (!empty($c['party2_name']) ? ' — ' . $c['party2_name'] : ''));
$pdf->setContent($html);
$pdf->output($file, (!empty($_GET['download']) ? 'D' : 'I'));
