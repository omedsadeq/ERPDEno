<?php
/**
 * AJAX Installments Search Endpoint
 */

header('Content-Type: application/json');

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/classes/Database.php';
require_once __DIR__ . '/classes/Auth.php';
require_once __DIR__ . '/classes/Installment.php';

// Check authentication
$auth = new Auth();
if (!$auth->isLoggedIn()) {
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

$installmentManager = new Installment();
$isAdmin = $auth->isAdmin();
$isDoctor = $auth->isDoctor();
$currentUser = $auth->getCurrentUser();

// Doctor filter: Doctors only see their own installments, Admins see all
$doctorFilter = null;
if ($auth->isRestrictedDoctor()) {
    $doctorFilter = $currentUser['id'];
}

$status = $_POST['status'] ?? '';
if (!in_array($status, ['', 'pending', 'overdue', 'this_week', 'upcoming'], true)) {
    $status = '';
}
$installments = $installmentManager->listFor($status, (string)($_POST['search'] ?? ''), $doctorFilter);

ob_start();
if (empty($installments)):
?>
<div class="empty-state-installments">
    <i class="fas fa-inbox"></i>
    <h3>هیچ قیستێک نەدۆزرایەوە</h3>
    <p>هیچ قیستێک بۆ ئەم گەڕانە نییە</p>
</div>
<?php
else:
    require __DIR__ . '/includes/installment-rows.php';
endif;

echo json_encode(['success' => true, 'html' => ob_get_clean(), 'viewType' => $status]);
