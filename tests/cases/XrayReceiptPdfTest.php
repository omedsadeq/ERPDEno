<?php // tests/cases/XrayReceiptPdfTest.php
// xray/receipt.php?pdf=1 — the X-ray form as a PDF. It used to come out as some
// 1,400 near-empty pages, because mPDF was handed the markup of the browser page.
// The whole page is run here, as the button opens it: one A5 sheet, always.
require_once __DIR__ . '/../../classes/XrayManager.php';
require_once __DIR__ . '/../../classes/CbctAreas.php';
require_once __DIR__ . '/../../xray/_receipt_pdf.php';

$db = Database::getInstance();
$xrpDoctor = fx_user('doctor');
$xrpAdmin = fx_user('admin');

$xrpMake = static function (array $with) use ($db, $xrpDoctor): int {
    $made = (new XrayManager())->createRequest([
        'patient_id' => fx_patient(), 'requested_by' => $xrpDoctor, 'xray_type' => 'panoramic', 'xray_reason' => 'pathology',
        'payment_type' => 'cash', 'amount' => 35000, 'original_amount' => 35000, 'discount_amount' => 0, 'final_amount' => 35000,
        'payment_status' => 'pending_payment', 'priority' => 'normal',
    ]);
    $db->update('xray_requests', $with, 'id = :id', ['id' => (int)$made['request_id']]);
    return (int)$made['request_id'];
};

// The page in a process of its own, signed in as the admin: [what it sent, errors]
$xrpOpen = static function (int $id, bool $pdf) use ($xrpAdmin): array {
    $code = 'define("MIGRATIONS_RUNNING", true); putenv("DB_NAME=" . $argv[1]); $_ENV["DB_NAME"] = $argv[1];'
        . '$_GET = ["id" => $argv[2]] + ($argv[4] === "1" ? ["pdf" => "1"] : []);'
        . 'require $argv[5] . "/config/config.php";'
        . '$_SESSION = ["logged_in" => true, "role" => "admin", "user_id" => (int)$argv[3]];'
        . 'require $argv[5] . "/xray/receipt.php";';
    $process = proc_open([PHP_BINARY, '-r', $code, '--', DB_NAME, (string)$id, (string)$xrpAdmin, $pdf ? '1' : '0', APP_ROOT],
        [1 => ['pipe', 'w'], 2 => ['file', DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null', 'w']], $pipes, null, null, ['bypass_shell' => true]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    return [$out, proc_close($process)];
};

$xrpNote = str_repeat('تکایە ناوچەی چەناگەی سەرەوە بە وردی بگیرێت. ', 30);
$xrpSheets = [
    'a paid sheet with teeth' => ['selected_teeth' => '16,26', 'payment_status' => 'paid'],
    'a CBCT by areas, a debt and a long note' => CbctAreas::columns(CbctAreas::clean('upper', ['incisor', 'right_molar']))
        + ['xray_type' => 'cbct', 'cbct_option' => '2seg_report', 'payment_type' => 'debt', 'payment_status' => 'debt_approved', 'notes' => $xrpNote],
    'a free sheet with nothing filled in' => ['payment_type' => 'dont_cash', 'payment_status' => 'not_required', 'selected_teeth' => null, 'notes' => null, 'amount' => 0, 'final_amount' => 0, 'original_amount' => null],
];
foreach ($xrpSheets as $xrpWhat => $xrpWith) {
    $xrpId = $xrpMake($xrpWith);
    [$xrpPdf, $xrpExit] = $xrpOpen($xrpId, true);
    $t->assertSame(0, $xrpExit, "$xrpWhat: the page ends well");
    $t->assertTrue(strpos($xrpPdf, '%PDF') === 0 && strlen($xrpPdf) > 5000, "$xrpWhat: nothing but a PDF is sent");
    $t->assertSame(1, preg_match_all('#/Type /Page\b(?!s)#', $xrpPdf), "$xrpWhat: one page");
    $t->assertSame(1, preg_match('#/MediaBox \[0 0 419\.\d+ 595\.\d+\]#', $xrpPdf), "$xrpWhat: A5");
    [$xrpPage] = $xrpOpen($xrpId, false);
    $t->assertTrue(strpos($xrpPage, '<div class="page">') !== false && strpos($xrpPage, 'window.print()') !== false, "$xrpWhat: the printed page is still there");
}

// ── What the PDF says ──
$xrpFigures = [
    'teethQuadrants' => ['UR' => ['6'], 'UL' => ['7'], 'LR' => [], 'LL' => ['3', 'E']], 'cbctAreas' => null, 'hasChartTeeth' => true,
    'doctorName' => 'Test <Doctor>', 'patientPhone' => '0750 000 0000', 'paymentMode' => 'debt', 'printedAmount' => 50000.0, 'grossAmount' => 60000.0,
    'discountAmount' => 10000.0, 'receivedAmount' => 0.0, 'remainingAmount' => 50000.0, 'amountLabel' => 'پارەی قەرز', 'amountValue' => 50000.0,
];
$xrpRow = ['request_number' => 'XR-T-1', 'patient_name' => 'A & B', 'created_at' => '2026-10-05 10:00:00', 'xray_type' => 'cbct', 'cbct_option' => '1seg_report',
    'xray_reason' => 'endo', 'notes' => '3 < 5', 'payment_reason' => 'later'];
$xrpHtml = xrayReceiptPdfHtml($xrpRow, $xrpFigures, 30, null, 1.0);
foreach (['XR-T-1', 'A &amp; B', 'Test &lt;Doctor&gt;', '3 &lt; 5', 'later', 'پارەی قەرز', '>50,000<', '>60,000<', '>10,000<', '1 Segment — With Report'] as $xrpText) {
    $t->assertTrue(strpos($xrpHtml, $xrpText) !== false, "the PDF says $xrpText");
}
$t->assertSame(1, preg_match('#dir="ltr"><tr><td>7</td><td>6</td></tr><tr><td>3, E</td><td>&nbsp;</td></tr>#', $xrpHtml), 'left teeth on the left, right teeth on the right');
$t->assertSame(3, substr_count($xrpHtml, '&#9673;'), 'one circle filled in each of the three questions');
$t->assertTrue(strpos($xrpHtml, 'مەوعیدی داهاتوو') === false, 'no visit booked, no line for it');

$xrpHtml = xrayReceiptPdfHtml($xrpRow, ['cbctAreas' => CbctAreas::clean(null, ['incisor']), 'paymentMode' => 'free'] + $xrpFigures, '', [
    'day' => 'هەینی', 'date_display' => '2027/01/01', 'time' => '16:30', 'doctor_name' => 'Next Doctor',
], 1.0);
$t->assertTrue(strpos($xrpHtml, 'cbct-areas') !== false && strpos($xrpHtml, '<table class="cross"') === false, 'the areas are drawn in place of the teeth');
$t->assertTrue(strpos($xrpHtml, 'بێ بەرامبەر') !== false && strpos($xrpHtml, '50,000') === false, 'a free sheet shows no amount');
$t->assertTrue(strpos($xrpHtml, '2027/01/01') !== false && strpos($xrpHtml, 'Next Doctor') !== false, 'the next visit is on it');
