<?php
/**
 * Quick Payment API
 * پرۆسێسکردنی خێرای پارەدان
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/Auth.php';
require_once __DIR__ . '/../classes/Payment.php';
require_once __DIR__ . '/../classes/Patient.php';
require_once __DIR__ . '/../classes/DebtPayment.php';

header('Content-Type: application/json');

$auth = new Auth();
if (!$auth->isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'تکایە دووبارە بچۆ ژوورەوە']);
    exit;
}

// This endpoint creates an AUTO-APPROVED payment — only roles that are
// allowed to collect money may use it (not doctors / x-ray staff).
if (!$auth->isAdmin() && !$auth->isAccountant() && !$auth->isReceptionist()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'ڕێگەپێدان نییە بۆ وەرگرتنی پارە']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'تەنها POST قبووڵە']);
    exit;
}
Csrf::require();

$db = Database::getInstance();
$debtPayment = new DebtPayment();
$patientManager = new Patient();
$currentUser = $auth->getCurrentUser();

try {
    // Get input data
    $patientId = $_POST['patient_id'] ?? 0;
    $amount = floatval($_POST['amount'] ?? 0);
    $paymentMethod = $_POST['payment_method'] ?? 'cash';
    $notes = $_POST['notes'] ?? '';

    // Validate
    if (!$patientId || $amount <= 0) {
        throw new Exception('تکایە نەخۆش و بڕی پارە بە دروستی داخل بکە');
    }

    // Get patient info
    $patient = $patientManager->getById($patientId);
    if (!$patient) {
        throw new Exception('نەخۆش نەدۆزرایەوە');
    }

    // The same rule and the same writer as the pay window (api/debt_payment.php).
    $payable = $debtPayment->payableTotal((int)$patientId);
    if ($amount > $payable + 0.009) {
        throw new Exception($payable > 0.009
            ? 'بڕی پارە لە قەرزی نەخۆش زیاترە. لێرە تەنها تا ' . number_format($payable) . ' وەردەگیرێت'
            : 'ئەم نەخۆشە هیچ قەرزێکی نییە کە لێرە وەربگیرێت');
    }
    $result = $debtPayment->distributePayment(
        (int)$patientId, $amount, $paymentMethod, $currentUser['id'],
        $notes ?: 'پارەدانی خێرا لە بەشی قەرزەکانەوە'
    );
    if (empty($result['success'])) {
        throw new Exception($result['message'] ?? 'پارەکە تۆمار نەکرا');
    }
    $paymentIds = array_values(array_filter(array_column($result['allocations'], 'payment_id')));
    $first = $paymentIds ? $db->fetch('SELECT payment_number, case_id FROM payments WHERE id = ?', [$paymentIds[0]]) : null;

    echo json_encode([
        'success' => true,
        'message' => $result['message'],
        'payment_id' => $paymentIds[0] ?? null,
        'payment_ids' => $paymentIds,
        'payment_number' => $first['payment_number'] ?? null,
        'patient_name' => $patient['full_name'],
        'amount' => $result['total_paid'],
        'allocations' => $result['allocations'],
        'receipt_url' => $paymentIds ? APP_URL . '/cases/voucher.php?payment=' . $paymentIds[0] : null
    ], JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    if ($db->inTransaction()) {
        $db->rollback();
    }

    http_response_code(400);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
