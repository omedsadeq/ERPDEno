<?php
/**
 * X-ray actions API — کردارەکانی بەشی ئێکسڕەی
 *
 * What the X-ray department does with a request's payment from its own pages
 * (xray/index.php, xray/view.php): approve it, discount it, or cancel the
 * receipt. Each is allowed by its own switch in the settings (Auth::
 * canSettleXray / canDiscountXray / canRemoveXray); the accountant and the
 * admin always may. The rules themselves are XrayManager's, the same ones the
 * Approval Center uses.
 *
 * POST action=settle|discount|remove, id, …  →  {ok:true} or
 * {ok:false, error:'…'[, stale:true]}
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../classes/Auth.php';
require_once __DIR__ . '/../classes/XrayManager.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$answer = static function (array $body, int $code = 200): void {
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
};

$auth = new Auth();
if (!$auth->isLoggedIn()) {
    $answer(['ok' => false, 'error' => 'Unauthorized'], 401);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $answer(['ok' => false, 'error' => 'Method not allowed'], 405);
}

$action = (string)($_POST['action'] ?? '');
$isStaff = $auth->isAdmin() || $auth->isAccountant() || $auth->isXrayDepartment();
$allowed = [
    'settle'   => $auth->canSettleXray(),
    'discount' => $isStaff && $auth->canDiscountXray(),
    'remove'   => $auth->canRemoveXray(),
];
if (empty($allowed[$action])) {
    $answer(['ok' => false, 'error' => 'دەسەڵاتی ئەم کردارەت نییە'], 403);
}
Csrf::require(); // answers its own 403 JSON + exits on failure

$manager = new XrayManager();
$id = (int)($_POST['id'] ?? 0);
$actorId = (int)$auth->getCurrentUserId();
$role = (string)($_SESSION['role'] ?? ROLE_XRAY_DEPARTMENT);

if ($action === 'settle') {
    $fields = $_POST;
    // The price is the price list's; from this side only the discount moves.
    unset($fields['new_amount']);
    $result = $manager->settle($id, $fields, $actorId, $role);
} elseif ($action === 'discount') {
    $result = $manager->discountUnsettled($id, $_POST, $actorId);
} else {
    $result = $manager->removeRequest($id, $actorId, $role, (string)($_POST['reason'] ?? ''));
}

if (empty($result['success'])) {
    $answer(['ok' => false, 'error' => $result['message'] ?? 'کردارەکە جێبەجێ نەکرا']
        + (!empty($result['stale']) ? ['stale' => true] : []));
}
$answer(['ok' => true]);
