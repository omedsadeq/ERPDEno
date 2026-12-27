<?php
/**
 * Export Debts to Excel/PDF
 * هەناردەکردنی قەرزەکان بۆ Excel/PDF
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/Auth.php';
require_once __DIR__ . '/../classes/Patient.php';
require_once __DIR__ . '/../classes/PatientDebt.php';
require_once __DIR__ . '/../classes/Installment.php';
require_once __DIR__ . '/../classes/DebtCollection.php';

$auth = new Auth();
if (!$auth->isLoggedIn()) {
    header('Location: ' . APP_URL . '/login.php');
    exit;
}

// Doctor isolation: this is a clinic-wide debtor export (an accounting function).
// A doctor must never see other doctors' patients' finances — deny outright.
// Doctors still see their own patients' debt in the patient/case views.
if ($auth->isRestrictedDoctor()) {
    header('Location: ' . APP_URL . '/403.php');
    exit;
}

$db = Database::getInstance();
$currentUser = $auth->getCurrentUser();
$exportType = $_GET['type'] ?? 'excel'; // excel or pdf

// The same rows, in the same order, as debts.php.
(new Installment())->refreshStale();
$debtors = PatientDebt::debtorList();
$lastPayments = (new DebtCollection())->lastPayments(array_column($debtors, 'id'));

if ($exportType === 'excel') {
    // Export to CSV (Excel compatible)
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="debts_report_' . date('Y-m-d') . '.csv"');

    // Add UTF-8 BOM for proper encoding
    echo "\xEF\xBB\xBF";

    $output = fopen('php://output', 'w');

    // Headers
    fputcsv($output, [
        'کۆد',
        'ناوی نەخۆش',
        'ژمارەی مۆبایل',
        'کۆی گشتی',
        'بڕی دراو',
        'بڕی ماوە (قەرز)',
        'قەرزەکە لە چی پێکهاتووە',
        'قیستی دواکەوتوو',
        'جۆری قەرز',
        'دوایین پارەدان',
        'دۆخ'
    ], ',', '"', '\\');

    // Data rows
    foreach ($debtors as $debtor) {
        $hasOverdue = $debtor['overdue_count'] > 0;
        $hasInstallment = $debtor['plans'] > 0;
        $status = $hasOverdue ? 'دواکەوتوو' : 'چالاک';
        $debtType = $hasInstallment ? 'قیستی مانگانە' : 'قەرزی ئاسایی';
        $lastPayment = DebtCollection::lastPaymentText($lastPayments[(int)$debtor['id']])[0] ?: '-';

        fputcsv($output, [
            $debtor['patient_code'],
            $debtor['full_name'],
            $debtor['phone'],
            number_format($debtor['billed_total']),
            number_format($debtor['billed_paid']),
            number_format($debtor['total_debt']),
            PatientDebt::partsText($debtor) ?: 'کەیس',
            $debtor['overdue_amount'] > 0 ? number_format($debtor['overdue_amount']) : '-',
            $debtType,
            $lastPayment,
            $status
        ], ',', '"', '\\');
    }

    fclose($output);

} else {
    // Export to PDF using InvoicePdfService
    require_once __DIR__ . '/../services/InvoicePdfService.php';

    // Use landscape orientation for debts report
    $pdfService = new InvoicePdfService(['orientation' => 'L']);
    $pdfService->setTitle('ڕاپۆرتی قەرز و قیستەکان');
    $pdfService->setAuthor($currentUser['full_name']);

    $totalDebt = array_sum(array_column($debtors, 'total_debt'));
    $totalAmount = array_sum(array_column($debtors, 'billed_total'));
    $totalPaid = array_sum(array_column($debtors, 'billed_paid'));

    $html = '
    <!DOCTYPE html>
    <html dir="rtl">
    <head>
        <meta charset="UTF-8">
        <style>
            body { font-family: nrt, sans-serif; direction: rtl; }
            h1 { text-align: center; color: #f44336; margin-bottom: 5px; }
            .date { text-align: center; color: #666; font-size: 12px; margin-bottom: 20px; }
            .summary { margin: 20px 0; padding: 15px; background: #f5f5f5; border-radius: 5px; }
            .summary-row { display: flex; justify-content: space-between; margin: 5px 0; }
            table { width: 100%; border-collapse: collapse; font-size: 11px; }
            th { background: #f44336; color: white; padding: 10px 5px; text-align: right; }
            td { padding: 8px 5px; border-bottom: 1px solid #ddd; text-align: right; }
            tr:hover { background: #fafafa; }
            .debt { color: #f44336; font-weight: bold; }
            .paid { color: #4caf50; font-weight: bold; }
            .overdue { background: #ffebee; }
        </style>
    </head>
    <body>
        <h1>ڕاپۆرتی قەرز و قیستەکان</h1>
        <div class="date">' . date('Y/m/d - H:i') . '</div>

        <div class="summary">
            <div class="summary-row">
                <strong>کۆی گشتی قەرزەکان:</strong>
                <strong style="color: #f44336;">' . number_format($totalDebt) . ' دینار</strong>
            </div>
            <div class="summary-row">
                <strong>کۆی بڕی دراو:</strong>
                <strong style="color: #4caf50;">' . number_format($totalPaid) . ' دینار</strong>
            </div>
            <div class="summary-row">
                <strong>ژمارەی قەرزداران:</strong>
                <strong>' . count($debtors) . ' نەخۆش</strong>
            </div>
        </div>

        <table>
            <thead>
                <tr>
                    <th>#</th>
                    <th>کۆد</th>
                    <th>ناوی نەخۆش</th>
                    <th>مۆبایل</th>
                    <th>کۆی گشتی</th>
                    <th>بڕی دراو</th>
                    <th>بڕی ماوە</th>
                    <th>جۆر</th>
                    <th>دۆخ</th>
                </tr>
            </thead>
            <tbody>';

    $index = 1;
    foreach ($debtors as $debtor) {
        $hasOverdue = $debtor['overdue_count'] > 0;
        $hasInstallment = $debtor['plans'] > 0;
        $status = $hasOverdue ? 'دواکەوتوو: ' . number_format($debtor['overdue_amount']) : 'چالاک';
        $debtType = $hasInstallment ? 'قیست' : 'ئاسایی';
        $rowClass = $hasOverdue ? 'overdue' : '';

        $html .= '<tr class="' . $rowClass . '">
            <td>' . $index++ . '</td>
            <td>' . htmlspecialchars($debtor['patient_code']) . '</td>
            <td>' . htmlspecialchars($debtor['full_name']) . '</td>
            <td>' . htmlspecialchars($debtor['phone']) . '</td>
            <td>' . number_format($debtor['billed_total']) . '</td>
            <td class="paid">' . number_format($debtor['billed_paid']) . '</td>
            <td class="debt">' . number_format($debtor['total_debt'])
                . (($parts = PatientDebt::partsText($debtor)) !== '' ? '<br><span style="font-weight:normal;font-size:9px;color:#666;">' . $parts . '</span>' : '') . '</td>
            <td>' . $debtType . '</td>
            <td>' . $status . '</td>
        </tr>';
    }

    $html .= '
            </tbody>
        </table>
    </body>
    </html>';

    // Set content and output PDF
    $pdfService->setContent($html);
    $pdfService->output('debts_report_' . date('Y-m-d') . '.pdf', 'D');
}
