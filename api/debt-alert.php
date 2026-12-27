<?php
/**
 * The debt window (includes/debt_window.php).
 *   GET  action=get        patient_id  → what the patient owes and what was agreed
 *   POST action=agree_day  patient_id, day, amount, note → the pay-back day
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../classes/Auth.php';
require_once __DIR__ . '/../classes/DebtAlert.php';

header('Content-Type: application/json; charset=utf-8');

$answer = function (array $data, int $code = 200) {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
};

$auth = new Auth();
if (!$auth->isLoggedIn()) {
    $answer(['success' => false, 'message' => 'نەچووە ژوورەوە'], 401);
}
if (!DebtAlert::mayOpen()) {
    $answer(['success' => false, 'message' => 'دەستگەیشتنت بۆ قەرزەکان نییە'], 403);
}

$patientId = (int)($_REQUEST['patient_id'] ?? 0);
if ($patientId <= 0) {
    $answer(['success' => false, 'message' => 'ناسنامەی نەخۆش پێویستە'], 400);
}
// A restricted doctor: own patients, and the debt on their own work only.
$doctorId = $auth->isRestrictedDoctor() ? (int)$auth->getCurrentUser()['id'] : null;
AccessGuard::requirePatientWork($patientId, true);

try {
    $action = $_REQUEST['action'] ?? 'get';
    if ($action === 'agree_day') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $answer(['success' => false, 'message' => 'کرداری نادیار'], 405);
        }
        Csrf::require();
        $digits = fn(string $s) => strtr($s, array_combine(
            preg_split('//u', '٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY), array_merge(range('0', '9'), range('0', '9'))));
        $wrong = DebtAlert::agreeDay($patientId, (int)$auth->getCurrentUser()['id'], trim((string)($_POST['day'] ?? '')),
            $digits((string)($_POST['amount'] ?? '')), (string)($_POST['note'] ?? ''), $doctorId);
        if ($wrong !== null) {
            $answer(['success' => false, 'message' => $wrong], 422);
        }
    } elseif ($action !== 'get') {
        $answer(['success' => false, 'message' => 'کرداری نادیار'], 400);
    }
    $answer(['success' => true, 'alert' => DebtAlert::forPatients([$patientId], $doctorId)[$patientId] ?? null]);
} catch (Throwable $e) {
    error_log('debt-alert: ' . $e->getMessage());
    $answer(['success' => false, 'message' => 'هەڵەیەک ڕوویدا، تکایە دووبارە هەوڵ بدە'], 500);
}
