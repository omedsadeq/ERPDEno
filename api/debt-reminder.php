<?php
/**
 * The WhatsApp reminders of debt-overview.php (classes/DebtReminder.php).
 *   POST action=sent      patient_id, date → the message was opened to be sent
 *   POST action=not_sent  patient_id, date → it was not sent after all
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../classes/Auth.php';
require_once __DIR__ . '/../classes/DebtReminder.php';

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
if (!DebtReminder::allowed()) {
    $answer(['success' => false, 'message' => 'دەستگەیشتنت بۆ قەرزەکان نییە'], 403);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $answer(['success' => false, 'message' => 'کرداری نادیار'], 405);
}
Csrf::require();

$patientId = (int)($_POST['patient_id'] ?? 0);
$date = (string)($_POST['date'] ?? '');
if ($patientId <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    $answer(['success' => false, 'message' => 'زانیارییەکە تەواو نییە'], 400);
}
AccessGuard::requirePatientWork($patientId, true);
$user = $auth->getCurrentUser();

try {
    switch ($_POST['action'] ?? '') {
        case 'sent':
            $sent = DebtReminder::markSent($patientId, $date, (int)$user['id'], $auth->isRestrictedDoctor() ? (int)$user['id'] : null);
            if (!$sent) {
                $answer(['success' => false, 'message' => 'ئەم بیرخستنەوەیە نەماوە، لاپەڕەکە نوێ بکەرەوە'], 409);
            }
            $answer(['success' => true, 'sent' => $sent]);
        case 'not_sent':
            DebtReminder::markNotSent($patientId, $date);
            $answer(['success' => true]);
    }
    $answer(['success' => false, 'message' => 'کرداری نادیار'], 400);
} catch (Throwable $e) {
    error_log('debt-reminder: ' . $e->getMessage());
    $answer(['success' => false, 'message' => 'هەڵەیەک ڕوویدا، تکایە دووبارە هەوڵ بدە'], 500);
}
