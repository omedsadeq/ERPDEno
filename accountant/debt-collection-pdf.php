<?php
/**
 * Debt Collection PDF Report
 * ڕاپۆرتی PDF ی کۆکردنەوەی قەرز
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../classes/Auth.php';
require_once __DIR__ . '/../classes/DebtCollection.php';
require_once __DIR__ . '/../services/InvoicePdfService.php';

$auth = new Auth();
$auth->requireLogin();

if (!$auth->isAdmin() && !$auth->isAccountant() && !$auth->isDoctor()) {
    header('Location: ' . APP_URL . '/403.php');
    exit;
}

$currentUser = $auth->getCurrentUser();
$debtCollection = new DebtCollection();

// Apply same filters as the page
$search = trim($_GET['search'] ?? '');
$callFilter = $_GET['call_filter'] ?? '';
$sortBy = $_GET['sort'] ?? 'total_debt';
$sortDir = $_GET['dir'] ?? ($sortBy === 'work_date' ? 'ASC' : 'DESC');
$debtTypeFilter = $_GET['debt_type'] ?? '';
$installmentDueFilter = $_GET['installment_due'] ?? '';
$installmentDate = $_GET['installment_date'] ?? '';
$dueFilter = $_GET['due_filter'] ?? '';
$dueDate = $_GET['due_date'] ?? '';
$dueFrom = $_GET['due_from'] ?? '';
$dueTo = $_GET['due_to'] ?? '';

$isValidDate = function($date) {
    return is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date);
};

$selectedDueFrom = '';
$selectedDueTo = '';
if ($dueFilter === 'today') {
    $selectedDueFrom = date('Y-m-d');
    $selectedDueTo = date('Y-m-d');
} elseif ($dueFilter === 'tomorrow') {
    $selectedDueFrom = date('Y-m-d', strtotime('+1 day'));
    $selectedDueTo = $selectedDueFrom;
} elseif ($dueFilter === 'week') {
    $selectedDueFrom = date('Y-m-d', strtotime('monday this week'));
    $selectedDueTo = date('Y-m-d', strtotime('sunday this week'));
} elseif ($dueFilter === 'custom_date' && $isValidDate($dueDate)) {
    $selectedDueFrom = $dueDate;
    $selectedDueTo = $dueDate;
} elseif ($dueFilter === 'range') {
    $selectedDueFrom = $isValidDate($dueFrom) ? $dueFrom : '';
    $selectedDueTo = $isValidDate($dueTo) ? $dueTo : '';
    if ($selectedDueFrom !== '' && $selectedDueTo === '') $selectedDueTo = $selectedDueFrom;
    if ($selectedDueTo !== '' && $selectedDueFrom === '') $selectedDueFrom = $selectedDueTo;
    if ($selectedDueFrom !== '' && $selectedDueTo !== '' && $selectedDueFrom > $selectedDueTo) {
        [$selectedDueFrom, $selectedDueTo] = [$selectedDueTo, $selectedDueFrom];
    }
}

// As on the page: a doctor prints ONLY their own patients, everyone else may pick one doctor.
$dcDoctorId = $auth->isRestrictedDoctor() ? (int)$currentUser['id'] : null;
$doctorFilter = $dcDoctorId === null ? (int)($_GET['doctor'] ?? 0) : 0;
$doctorName = $doctorFilter > 0
    ? (Database::getInstance()->fetch("SELECT full_name FROM users WHERE id = ? AND role = 'doctor'", [$doctorFilter])['full_name'] ?? null)
    : null;
if ($doctorName === null) {
    $doctorFilter = 0;
}
$debtors = $debtCollection->getDebtors($search, $callFilter, $sortBy, $sortDir, $debtTypeFilter, $installmentDueFilter, $installmentDate, $selectedDueFrom, $selectedDueTo, $dcDoctorId, $doctorFilter, (string)($_GET['work'] ?? ''));
$visitFilter = (string)($_GET['visit'] ?? '');
if (isset(DebtCollection::VISIT_FILTERS[$visitFilter])) {
    $debtors = array_values(array_filter($debtors, fn($d) => DebtCollection::visitMatches($d, $visitFilter)));
}
// «لیستی ئەمڕۆ» (or one reason of it) and «بەڵێنەکان» print as they are on the page
$listTitle = DebtCollection::VISIT_FILTERS[$visitFilter] ?? '';
if (($_GET['queue'] ?? '') === 'today') {
    $reason = (string)($_GET['reason'] ?? '');
    $reason = isset(DebtCollection::CALL_REASONS[$reason]) ? $reason : '';
    $debtors = array_values(array_filter($debtors, fn($d) => $reason === '' ? DebtCollection::callPriority($d) > 0 : DebtCollection::callReason($d) === $reason));
    usort($debtors, fn($a, $b) => [DebtCollection::callPriority($a), $b['total_debt']] <=> [DebtCollection::callPriority($b), $a['total_debt']]);
    $listTitle = 'لیستی پەیوەندی ئەمڕۆ' . ($reason !== '' ? ': ' . DebtCollection::CALL_REASONS[$reason][0] : '');
} elseif (($_GET['promised'] ?? '') === '1') {
    $debtors = array_values(array_filter($debtors, fn($d) => DebtCollection::isActivePromise($d)));
    usort($debtors, fn($a, $b) => strcmp((string)$a['promised_date'], (string)$b['promised_date']));
    $listTitle = 'بەڵێنەکان';
}
if ($dcDoctorId !== null || $doctorFilter || $listTitle !== '') {
    // A part of the list: the figures on top are that part's, not the whole clinic's.
    $stats = [
        'total_debtors' => count($debtors),
        'total_debt' => array_sum(array_column($debtors, 'total_debt')),
        'called_today' => count(array_filter($debtors, fn($d) => substr((string)$d['last_call_date'], 0, 10) === date('Y-m-d'))),
        'never_called' => count(array_filter($debtors, fn($d) => (int)$d['total_calls'] === 0)),
    ];
} else {
    $stats = $debtCollection->getStatistics();
}
$doctorLine = $doctorFilter
    ? '<div class="report-meta">دکتۆر: <strong>' . htmlspecialchars($doctorName) . '</strong> &nbsp;|&nbsp; قەرزی ئیشی ئەم دکتۆرە: <strong>'
        . number_format(array_sum(array_map(fn($d) => $d['doctors'][$doctorFilter]['debt'], $debtors))) . '</strong></div>'
    : '';
$callStatusLabels = DebtCollection::getCallStatusLabels();

$reportDate = date('Y/m/d');
$reportTime = date('H:i');

// Build HTML
$html = '
<style>
    body { font-family: nrt, sans-serif; direction: rtl; }
    h2 { text-align: center; color: #1a1a2e; margin-bottom: 5px; font-size: 18px; }
    .report-meta { text-align: center; font-size: 11px; color: #666; margin-bottom: 15px; }
    .stats-row { display: flex; justify-content: space-around; margin-bottom: 15px; border: 1px solid #ddd; border-radius: 8px; padding: 10px; }
    .stat-item { text-align: center; }
    .stat-val { font-size: 16px; font-weight: bold; color: #1a1a2e; }
    .stat-lbl { font-size: 10px; color: #666; }
    table { width: 100%; border-collapse: collapse; font-size: 11px; margin-top: 10px; }
    th { background: #f0f4f8; padding: 8px 6px; text-align: right; border: 1px solid #ddd; font-weight: 600; color: #333; font-size: 10px; }
    td { padding: 7px 6px; border: 1px solid #eee; vertical-align: middle; }
    tr:nth-child(even) { background: #fafafa; }
    .amount-red { color: #e74c3c; font-weight: bold; }
    .amount-green { color: #27ae60; }
    .badge { display: inline-block; padding: 2px 8px; border-radius: 10px; font-size: 9px; color: #fff; }
    .no-data { text-align: center; padding: 40px; color: #999; font-size: 14px; }
    .footer-note { text-align: center; font-size: 9px; color: #999; margin-top: 15px; border-top: 1px solid #eee; padding-top: 8px; }
</style>

<h2>ڕاپۆرتی کۆکردنەوەی قەرز و پەیوەندیکردن</h2>' . ($listTitle !== '' ? '
<div class="report-meta"><strong>' . htmlspecialchars($listTitle) . '</strong></div>' : '') . '
<div class="report-meta">
    بەروار: ' . $reportDate . ' &nbsp;|&nbsp; کات: ' . $reportTime . ' &nbsp;|&nbsp; ئامادەکار: ' . htmlspecialchars($currentUser['full_name']) . '
</div>
' . $doctorLine . '

<table style="width:80%;margin:0 auto 15px;border:none;">
    <tr>
        <td style="border:1px solid #ddd;text-align:center;padding:8px;border-radius:4px;">
            <div class="stat-val">' . $stats['total_debtors'] . '</div>
            <div class="stat-lbl">کۆی قەرزداران</div>
        </td>
        <td style="border:1px solid #ddd;text-align:center;padding:8px;border-radius:4px;">
            <div class="stat-val">' . number_format($stats['total_debt']) . '</div>
            <div class="stat-lbl">کۆی قەرز</div>
        </td>
        <td style="border:1px solid #ddd;text-align:center;padding:8px;border-radius:4px;">
            <div class="stat-val">' . $stats['called_today'] . '</div>
            <div class="stat-lbl">پەیوەندی ئەمڕۆ</div>
        </td>
        <td style="border:1px solid #ddd;text-align:center;padding:8px;border-radius:4px;">
            <div class="stat-val">' . $stats['never_called'] . '</div>
            <div class="stat-lbl">هەرگیز پەیوەندی نەکراو</div>
        </td>
    </tr>
</table>';

if (empty($debtors)) {
    $html .= '<div class="no-data">هیچ قەرزدارێک نەدۆزرایەوە</div>';
} else {
    $html .= '
    <table>
        <thead>
            <tr>
                <th style="width:3%;">#</th>
                <th style="width:16%;">نەخۆش</th>
                <th style="width:9%;">دکتۆر</th>
                <th style="width:9%;">بەرواری ئیش</th>
                <th style="width:8%;">بەرواری پارەدان</th>
                <th style="width:9%;">ژمارەی مۆبایل</th>
                <th style="width:10%;">کۆی گشتی</th>
                <th style="width:7%;">دراوە</th>
                <th style="width:8%;">ماوەی قەرز</th>
                <th style="width:8%;">دوایین پارەدان</th>
                <th style="width:7%;">دۆخی پەیوەندی</th>
                <th style="width:6%;">تێبینی</th>
            </tr>
        </thead>
        <tbody>';

    $totalDebtSum = 0;
    $totalPaidSum = 0;
    $totalAmountSum = 0;

    foreach ($debtors as $i => $debtor) {
        $totalDebtSum += $debtor['total_debt'];
        $totalPaidSum += $debtor['total_paid'];
        $totalAmountSum += $debtor['total_amount'];

        $callStatusLabel = '';
        if ($debtor['last_call_status']) {
            $callStatusLabel = $callStatusLabels[$debtor['last_call_status']] ?? $debtor['last_call_status'];
            if ($debtor['last_call_date']) {
                $callStatusLabel .= ' (' . date('m/d', strtotime($debtor['last_call_date'])) . ')';
            }
        } else {
            $callStatusLabel = 'پەیوەندی نەکراوە';
        }

        $lastPayment = DebtCollection::lastPaymentText($debtor)[0] ?: '—';
        $showParts = $dcDoctorId === null && count($debtor['doctors']) > 1;
        $doctorCell = implode('<br>', array_map(fn($d) => htmlspecialchars($d['name'])
            . ($showParts ? '<br><span style="font-size:9px;color:#666;">' . number_format($d['debt']) . '</span>' : ''), $debtor['doctors']));
        $workCell = '—';
        if ($debtor['work_date']) {
            $moreWorks = count($debtor['works']) - 1;
            $workCell = date('Y/m/d', strtotime($debtor['work_date'])) . '<br><span style="font-size:9px;color:#666;">'
                . DebtCollection::ageText($debtor['work_date']) . ($debtor['works'][0]['old'] ? ' · کەیسی کۆن' : '')
                . ($moreWorks > 0 ? '<br>+' . $moreWorks . ' وەسڵی تر' : '') . '</span>';
        }
        $totalNote = $debtor['discount'] > 0.009
            ? '<br><span style="font-size:9px;color:#666;">دوای داشکاندنی ' . number_format($debtor['discount']) . '</span>' : '';
        if ($debtor['unapproved'] > 0.009) {
            $totalNote .= '<br><span style="font-size:9px;color:#666;">پەسەندنەکراو: ' . number_format($debtor['unapproved']) . '</span>';
        }
        $note = $debtor['last_call_note'] ? mb_substr($debtor['last_call_note'], 0, 40) . (mb_strlen($debtor['last_call_note']) > 40 ? '...' : '') : '—';
        $due = DebtCollection::nextDue($debtor);
        $dueLabel = $due
            ? date('Y/m/d', strtotime($due['date'])) . '<br><span style="font-size:9px;color:' . ($due['late'] ? '#a61b1b' : '#666') . ';">' . $due['label'] . '</span>'
            : '—';
        // why this patient is called today, and when they come
        $reasonNote = !in_array(DebtCollection::callReason($debtor), ['', 'never', 'visit'], true)
            ? '<br><span style="font-size:9px;color:#8a4500;">' . htmlspecialchars(DebtCollection::callReasonText($debtor)) . '</span>' : '';
        if ($debtor['next_visit']) {
            $reasonNote .= '<br><span style="font-size:9px;color:#1565c0;">مەوعید: ' . date('Y/m/d', strtotime($debtor['next_visit'])) . '</span>';
        }

        $html .= '
            <tr>
                <td>' . ($i + 1) . '</td>
                <td><strong>' . htmlspecialchars($debtor['patient_name']) . '</strong><br><span style="font-size:9px;color:#888;">' . htmlspecialchars($debtor['patient_code']) . '</span>' . $reasonNote . '</td>
                <td style="font-size:10px;">' . $doctorCell . '</td>
                <td>' . $workCell . '</td>
                <td>' . $dueLabel . '</td>
                <td style="direction:ltr;text-align:right;">' . htmlspecialchars($debtor['phone'] ?? '') . '</td>
                <td>' . number_format($debtor['total_amount']) . $totalNote . '</td>
                <td class="amount-green">' . number_format($debtor['total_paid']) . '</td>
                <td class="amount-red">' . number_format($debtor['total_debt'])
                    . (($parts = PatientDebt::partsText($debtor)) !== '' ? '<br><span style="font-size:9px;color:#666;font-weight:normal;">' . $parts . '</span>' : '') . '</td>
                <td>' . $lastPayment . '</td>
                <td style="font-size:10px;">' . $callStatusLabel . '</td>
                <td style="font-size:10px;">' . htmlspecialchars($note) . '</td>
            </tr>';
    }

    $html .= '
            <tr style="background:#f0f4f8;font-weight:bold;">
                <td colspan="6" style="text-align:center;">کۆی گشتی</td>
                <td>' . number_format($totalAmountSum) . '</td>
                <td class="amount-green">' . number_format($totalPaidSum) . '</td>
                <td class="amount-red">' . number_format($totalDebtSum) . '</td>
                <td colspan="3"></td>
            </tr>
        </tbody>
    </table>';
}

$html .= '<div class="footer-note">ئەم ڕاپۆرتە بە شێوەی ئۆتۆماتیکی دروستکراوە لە سیستەمی ' . APP_NAME . '</div>';

// Generate PDF
$pdfService = new InvoicePdfService(['orientation' => 'L', 'format' => 'A4']);
$pdfService->setContent($html);

$filename = 'debt-collection-report-' . date('Y-m-d') . '.pdf';
$pdfService->output($filename, 'I');
