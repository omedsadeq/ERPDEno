<?php
/**
 * Debts and Installments Management Page
 * بەشی بەڕێوەبردنی قەرز و قیستەکان
 */

$pageTitle = 'قەرز و قیستەکان';
$currentPage = 'debts';

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/classes/Database.php';
require_once __DIR__ . '/classes/Auth.php';
require_once __DIR__ . '/classes/Patient.php';
require_once __DIR__ . '/classes/Installment.php';
require_once __DIR__ . '/classes/PatientDebt.php';
require_once __DIR__ . '/classes/DebtCollection.php';

$db = Database::getInstance();
$auth = new Auth();

if (!$auth->isLoggedIn()) {
    header('Location: ' . APP_URL . '/login.php');
    exit;
}

$currentUser = $auth->getCurrentUser();
$isAdmin = $auth->isAdmin();
$isDoctor = $auth->isDoctor();

// Doctors may use this page, but only for the debt on their own work.
$doctorFilter = $auth->isRestrictedDoctor() ? (int)$currentUser['id'] : null;
// Taking money is the front desk's job (api/debt_payment.php refuses the others).
$canTakeMoney = $isAdmin || $auth->isAccountant() || $auth->isReceptionist();

$installment = new Installment();
$installment->refreshStale(); // older plans are lined up once with what is really owed
$installmentStats = $installment->getStatistics($doctorFilter);

// Named *List because includes/header.php later overwrites $overdueInstallments
// with the nav badge's count.
$overdueInstallmentsList = $installment->getOverdue($doctorFilter);
$overdueAmount = array_sum(array_column($overdueInstallmentsList, 'due_left'));
$overduePatients = [];
foreach ($overdueInstallmentsList as $overdue) {
    $pid = (int)$overdue['patient_id'];
    $overduePatients[$pid] = $overduePatients[$pid] ?? ['id' => $pid, 'name' => $overdue['patient_name'], 'amount' => 0, 'since' => $overdue['due_date'], 'count' => 0];
    $overduePatients[$pid]['amount'] += (float)$overdue['due_left'];
    $overduePatients[$pid]['count']++;
}

// Every figure below comes from PatientDebt, so this list, the patient's page,
// the call list, the pay window and the exports all say the same debt.
$debtors = PatientDebt::debtorList($doctorFilter);
$lastPayments = (new DebtCollection())->lastPayments(array_column($debtors, 'id'));
$totalDebt = array_sum(array_column($debtors, 'total_debt'));
// The agreed pay-back day of each, as the call list says it
$nextDue = [];
foreach ((new DebtCollection())->getDebtors('', '', 'total_debt', 'DESC', '', '', '', '', '', $doctorFilter) as $row) {
    $nextDue[(int)$row['patient_id']] = DebtCollection::nextDue($row);
}

require_once __DIR__ . '/includes/header.php';
?>

<style>
.debts-container {
    max-width: 1400px;
    margin: 0 auto;
}

.page-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 24px;
    flex-wrap: wrap;
    gap: 16px;
}

.page-title {
    display: flex;
    align-items: center;
    gap: 12px;
}

.page-title h2 {
    margin: 0;
    font-size: 22px;
    color: #1a1a1a;
}

.page-title .icon {
    width: 50px;
    height: 50px;
    background: linear-gradient(135deg, #f44336, #d32f2f);
    border-radius: 12px;
    display: flex;
    align-items: center;
    justify-content: center;
    color: white;
    font-size: 22px;
    box-shadow: 0 4px 12px rgba(244, 67, 54, 0.3);
}

/* Statistics Cards */
.stats-overview {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
    gap: 16px;
    margin-bottom: 24px;
}

.stat-card {
    background: white;
    border-radius: 12px;
    padding: 20px;
    box-shadow: 0 2px 12px rgba(0,0,0,0.08);
    position: relative;
    overflow: hidden;
    transition: transform 0.2s;
}

.stat-card:hover {
    transform: translateY(-2px);
    box-shadow: 0 4px 16px rgba(0,0,0,0.12);
}

.stat-card::before {
    content: '';
    position: absolute;
    top: 0;
    right: 0;
    width: 100px;
    height: 100px;
    opacity: 0.1;
    border-radius: 50%;
}

.stat-card.total-debt::before {
    background: #f44336;
    right: -30px;
    top: -30px;
}

.stat-card.upcoming::before {
    background: #ff9800;
    right: -30px;
    top: -30px;
}

.stat-card.overdue::before {
    background: #9c27b0;
    right: -30px;
    top: -30px;
}

.stat-card.expected::before {
    background: #4caf50;
    right: -30px;
    top: -30px;
}

.stat-header {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-bottom: 12px;
}

.stat-icon {
    width: 45px;
    height: 45px;
    border-radius: 10px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 20px;
    color: white;
}

.stat-card.total-debt .stat-icon {
    background: linear-gradient(135deg, #f44336, #d32f2f);
}

.stat-card.upcoming .stat-icon {
    background: linear-gradient(135deg, #ff9800, #f57c00);
}

.stat-card.overdue .stat-icon {
    background: linear-gradient(135deg, #9c27b0, #7b1fa2);
}

.stat-card.expected .stat-icon {
    background: linear-gradient(135deg, #4caf50, #388e3c);
}

.stat-label {
    font-size: 13px;
    color: #666;
    font-weight: 600;
}

.stat-value {
    font-size: 28px;
    font-weight: 700;
    color: #1a1a1a;
    margin-bottom: 4px;
}

.stat-subtext {
    font-size: 12px;
    color: #999;
}

.stat-subtext i {
    margin-left: 4px;
}

/* Filters */
.filters-section {
    background: white;
    border-radius: 12px;
    padding: 16px 20px;
    margin-bottom: 20px;
    box-shadow: 0 2px 8px rgba(0,0,0,0.06);
}

.filters-row {
    display: flex;
    gap: 12px;
    align-items: center;
    flex-wrap: wrap;
}

.filter-group {
    display: flex;
    align-items: center;
    gap: 8px;
}

.filter-group label {
    font-size: 13px;
    color: #666;
    font-weight: 600;
    white-space: nowrap;
}

.filter-group select,
.filter-group input {
    padding: 8px 12px;
    border: 1.5px solid #e0e0e0;
    border-radius: 6px;
    font-size: 13px;
    font-family: inherit;
    min-width: 180px;
}

.filter-group select:focus,
.filter-group input:focus {
    border-color: #f44336;
    outline: none;
}

.btn-filter {
    padding: 8px 16px;
    background: linear-gradient(135deg, #f44336, #d32f2f);
    color: white;
    border: none;
    border-radius: 6px;
    cursor: pointer;
    font-size: 13px;
    font-family: inherit;
    display: flex;
    align-items: center;
    gap: 6px;
    transition: all 0.2s;
}

.btn-filter:hover {
    background: linear-gradient(135deg, #d32f2f, #c62828);
}

.btn-reset {
    padding: 8px 16px;
    background: #6c757d;
    color: white;
    border: none;
    border-radius: 6px;
    cursor: pointer;
    font-size: 13px;
    font-family: inherit;
}

.btn-reset:hover {
    background: #5a6268;
}

/* Debtors Table */
.debtors-table-section {
    background: white;
    border-radius: 12px;
    overflow: hidden;
    box-shadow: 0 2px 12px rgba(0,0,0,0.08);
}

.table-header {
    background: linear-gradient(135deg, #f5f5f5, #eeeeee);
    padding: 16px 20px;
    border-bottom: 2px solid #e0e0e0;
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.table-title {
    font-size: 16px;
    font-weight: 700;
    color: #333;
    display: flex;
    align-items: center;
    gap: 8px;
}

.table-count {
    background: #f44336;
    color: white;
    padding: 2px 10px;
    border-radius: 12px;
    font-size: 12px;
    font-weight: 600;
}

.table-actions {
    display: flex;
    gap: 8px;
}

.btn-export {
    padding: 8px 14px;
    border: none;
    border-radius: 6px;
    cursor: pointer;
    font-size: 12px;
    font-family: inherit;
    display: flex;
    align-items: center;
    gap: 6px;
    transition: all 0.2s;
}

.btn-excel {
    background: #4caf50;
    color: white;
}

.btn-excel:hover {
    background: #43a047;
}

.btn-pdf {
    background: #f44336;
    color: white;
}

.btn-pdf:hover {
    background: #e53935;
}

.debtors-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 13px;
}

.debtors-table thead {
    background: #fafafa;
}

.debtors-table th {
    padding: 14px 12px;
    text-align: right;
    font-weight: 600;
    color: #555;
    border-bottom: 2px solid #e0e0e0;
    white-space: nowrap;
}

.debtors-table td {
    padding: 14px 12px;
    border-bottom: 1px solid #f0f0f0;
    vertical-align: middle;
}

.debtors-table tbody tr {
    transition: background 0.2s;
}

.debtors-table tbody tr:hover {
    background: #fafafa;
}

.patient-info {
    display: flex;
    align-items: center;
    gap: 10px;
}

.patient-avatar {
    width: 38px;
    height: 38px;
    border-radius: 50%;
    background: linear-gradient(135deg, #9c27b0, #7b1fa2);
    color: white;
    display: flex;
    align-items: center;
    justify-content: center;
    font-weight: 700;
    font-size: 14px;
}

.patient-details {
    display: flex;
    flex-direction: column;
    gap: 2px;
}

.patient-name {
    font-weight: 600;
    color: #333;
}

.patient-code {
    font-size: 11px;
    color: #999;
    font-family: var(--app-font-family);
}

.patient-phone {
    font-size: 12px;
    color: #666;
    display: flex;
    align-items: center;
    gap: 4px;
}

.patient-phone i {
    color: #4caf50;
    font-size: 11px;
}

.amount {
    font-weight: 700;
    font-family: var(--app-font-family);
}

.amount.total {
    color: #333;
}

.amount.paid {
    color: #4caf50;
}

.amount.debt {
    color: #f44336;
    font-size: 15px;
}

.debt-type-badge {
    display: inline-block;
    padding: 4px 10px;
    border-radius: 12px;
    font-size: 11px;
    font-weight: 600;
}

.debt-type-badge.installment {
    background: #e3f2fd;
    color: #1976d2;
}

.debt-type-badge.regular {
    background: #fff3e0;
    color: #f57c00;
}

.status-badge {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    padding: 4px 10px;
    border-radius: 12px;
    font-size: 11px;
    font-weight: 600;
}

.status-badge.active {
    background: #e8f5e9;
    color: #2e7d32;
}

.status-badge.overdue {
    background: #ffebee;
    color: #c62828;
    animation: pulse 2s infinite;
}

@keyframes pulse {
    0%, 100% { opacity: 1; }
    50% { opacity: 0.7; }
}

.status-badge.paid {
    background: #f5f5f5;
    color: #9e9e9e;
}

.last-payment {
    font-size: 12px;
    color: #666;
}

.action-buttons {
    display: flex;
    gap: 6px;
}

.btn-action {
    padding: 6px 12px;
    border: none;
    border-radius: 6px;
    cursor: pointer;
    font-size: 12px;
    font-family: inherit;
    display: flex;
    align-items: center;
    gap: 4px;
    transition: all 0.2s;
}

.btn-view {
    background: #2196f3;
    color: white;
}

.btn-view:hover {
    background: #1976d2;
}

.btn-pay {
    background: #4caf50;
    color: white;
}

.btn-pay:hover {
    background: #43a047;
}

/* Payment Modal */
.modal {
    display: none;
    position: fixed;
    top: 0;
    left: 0;
    width: 100%;
    height: 100%;
    background: rgba(0,0,0,0.5);
    z-index: 9999;
    align-items: center;
    justify-content: center;
}

.modal.show {
    display: flex;
}

.modal-content {
    background: white;
    border-radius: 12px;
    width: 90%;
    max-width: 500px;
    max-height: 90vh;
    overflow-y: auto;
    box-shadow: 0 10px 40px rgba(0,0,0,0.3);
    animation: slideDown 0.3s;
}

@keyframes slideDown {
    from {
        opacity: 0;
        transform: translateY(-50px);
    }
    to {
        opacity: 1;
        transform: translateY(0);
    }
}

.modal-header {
    background: linear-gradient(135deg, #4caf50, #388e3c);
    color: white;
    padding: 20px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    border-radius: 12px 12px 0 0;
}

.modal-title {
    font-size: 18px;
    font-weight: 700;
    display: flex;
    align-items: center;
    gap: 10px;
}

.btn-close {
    background: rgba(255,255,255,0.2);
    border: none;
    color: white;
    width: 32px;
    height: 32px;
    border-radius: 50%;
    cursor: pointer;
    font-size: 18px;
    transition: all 0.2s;
}

.btn-close:hover {
    background: rgba(255,255,255,0.3);
}

.modal-body {
    padding: 24px;
}

.patient-summary {
    background: #f8f9fa;
    padding: 16px;
    border-radius: 8px;
    margin-bottom: 20px;
}

.summary-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 8px 0;
    border-bottom: 1px solid #e0e0e0;
}

.summary-row:last-child {
    border-bottom: none;
    margin-top: 8px;
    padding-top: 12px;
    border-top: 2px solid #e0e0e0;
}

.summary-label {
    font-size: 13px;
    color: #666;
}

.summary-value {
    font-size: 14px;
    font-weight: 700;
    color: #333;
}

.summary-value.debt {
    color: #f44336;
    font-size: 18px;
}

.form-group {
    margin-bottom: 16px;
}

.form-group label {
    display: block;
    font-size: 13px;
    color: #555;
    font-weight: 600;
    margin-bottom: 6px;
}

.form-group input,
.form-group select,
.form-group textarea {
    width: 100%;
    padding: 10px 14px;
    border: 1.5px solid #e0e0e0;
    border-radius: 6px;
    font-size: 14px;
    font-family: inherit;
}

.form-group input:focus,
.form-group select:focus,
.form-group textarea:focus {
    border-color: #4caf50;
    outline: none;
}

.modal-footer {
    padding: 16px 24px;
    border-top: 1px solid #e0e0e0;
    display: flex;
    gap: 10px;
    justify-content: flex-end;
}

.btn-submit {
    padding: 10px 24px;
    background: linear-gradient(135deg, #4caf50, #388e3c);
    color: white;
    border: none;
    border-radius: 6px;
    cursor: pointer;
    font-size: 14px;
    font-family: inherit;
    font-weight: 600;
}

.btn-submit:hover {
    background: linear-gradient(135deg, #388e3c, #2e7d32);
}

.btn-cancel {
    padding: 10px 24px;
    background: #f5f5f5;
    color: #666;
    border: none;
    border-radius: 6px;
    cursor: pointer;
    font-size: 14px;
    font-family: inherit;
}

.btn-cancel:hover {
    background: #e0e0e0;
}

/* Empty State */
.empty-state {
    text-align: center;
    padding: 60px 20px;
    color: #999;
}

.empty-state i {
    font-size: 64px;
    color: #ddd;
    margin-bottom: 16px;
}

.empty-state h3 {
    font-size: 18px;
    color: #666;
    margin: 0 0 8px;
}

.empty-state p {
    font-size: 14px;
    color: #999;
    margin: 0;
}

/* Responsive */
@media (max-width: 768px) {
    .stats-overview {
        grid-template-columns: 1fr;
    }

    .filters-row {
        flex-direction: column;
        align-items: stretch;
    }

    .filter-group {
        flex-direction: column;
        align-items: stretch;
    }

    .filter-group select,
    .filter-group input {
        width: 100%;
    }

    .debtors-table {
        font-size: 11px;
    }

    .debtors-table th,
    .debtors-table td {
        padding: 8px 6px;
    }
}
</style>

<div class="debts-container">
    <!-- Page Header -->
    <div class="page-header">
        <div class="page-title">
            <div class="icon"><i class="fas fa-hand-holding-usd"></i></div>
            <div>
                <h2>قەرز و قیستی نەخۆشەکان</h2>
                <small style="color: #888;">بەڕێوەبردنی داهات و قەرزەکان</small>
            </div>
        </div>
    </div>

    <!-- Overdue Notifications -->
    <?php if (!empty($overdueInstallmentsList)): ?>
    <div style="background: linear-gradient(135deg, #ffebee, #ffcdd2); border-right: 4px solid #f44336; border-radius: 12px; padding: 16px 20px; margin-bottom: 20px; box-shadow: 0 2px 12px rgba(244, 67, 54, 0.15);">
        <div style="display: flex; align-items: center; gap: 12px; margin-bottom: 12px;">
            <div style="width: 40px; height: 40px; background: #f44336; border-radius: 50%; display: flex; align-items: center; justify-content: center; color: white; font-size: 20px;">
                <i class="fas fa-exclamation-triangle"></i>
            </div>
            <div>
                <div style="font-size: 16px; font-weight: 700; color: #c62828;">ئاگاداری! قیستی دواکەوتوو هەیە</div>
                <div style="font-size: 13px; color: #d32f2f;">
                    <?= count($overduePatients) ?> نەخۆش <?= number_format(count($overdueInstallmentsList)) ?> قیستی دواکەوتوویان هەیە، بە کۆی <?= number_format($overdueAmount) ?> دینار
                </div>
            </div>
        </div>
        <div style="display: flex; gap: 8px; flex-wrap: wrap;">
            <?php foreach (array_slice($overduePatients, 0, 5) as $overdue):
                $daysLate = (int)round((strtotime(date('Y-m-d')) - strtotime($overdue['since'])) / 86400);
            ?>
            <a href="<?= APP_URL ?>/patients/view.php?id=<?= $overdue['id'] ?>" style="background: white; padding: 8px 12px; border-radius: 8px; font-size: 12px; border: 1px solid #ef5350; text-decoration: none; color: inherit;">
                <strong><?= htmlspecialchars($overdue['name']) ?></strong>
                <span style="color: #666;"> - </span>
                <span style="color: #f44336; font-weight: 600;"><?= number_format($overdue['amount']) ?> د</span>
                <span style="color: #757575;"> (<?= $daysLate ?> ڕۆژ دواکەوتوو<?= $overdue['count'] > 1 ? '، ' . $overdue['count'] . ' قیست' : '' ?>)</span>
            </a>
            <?php endforeach; ?>
            <?php if (count($overduePatients) > 5): ?>
            <button type="button" style="background: #f44336; color: white; padding: 8px 12px; border: 0; border-radius: 8px; font: inherit; font-size: 12px; font-weight: 600; cursor: pointer;" onclick="document.getElementById('statusFilter').value='overdue'; applyFilters();">
                +<?= count($overduePatients) - 5 ?> زیاتر - کلیک بکە بۆ بینین
            </button>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- Filters -->
    <div class="filters-section">
        <div class="filters-row">
            <div class="filter-group">
                <label>گەڕان:</label>
                <input type="text" id="searchInput" placeholder="ناو، کۆد، یان ژمارەی مۆبایل...">
            </div>
            <div class="filter-group">
                <label>جۆری قەرز:</label>
                <select id="debtTypeFilter">
                    <option value="">هەموو</option>
                    <option value="installment">قیستی مانگانە</option>
                    <option value="regular">قەرزی ئاسایی</option>
                    <option value="xray">قەرزی ئێکسڕەی</option>
                    <option value="opening">قەرزی کۆن</option>
                </select>
            </div>
            <div class="filter-group">
                <label>دۆخ:</label>
                <select id="statusFilter">
                    <option value="">هەموو</option>
                    <option value="active">چالاک</option>
                    <option value="overdue">دواکەوتوو</option>
                </select>
            </div>
            <div class="filter-group">
                <label title="تەنها بۆ بینین و جیاکردنەوەیە، ژمارەی قەرز ناگۆڕێت">ئیشەکانی:</label>
                <select id="workFilter" title="تەنها بۆ بینین و جیاکردنەوەیە، ژمارەی قەرز ناگۆڕێت">
                    <option value="">هەموو</option>
                    <option value="done">هەمووی تەواوبووە ✓</option>
                    <option value="open">ئیشی ماوە یان ✓ نەکراوە</option>
                </select>
            </div>
            <button class="btn-filter" onclick="applyFilters()">
                <i class="fas fa-search"></i>
                گەڕان
            </button>
            <button class="btn-reset" onclick="resetFilters()">
                <i class="fas fa-undo"></i>
                ڕێکخستنەوە
            </button>
        </div>
        <p id="workFilterNote" style="display:none;margin:10px 0 0;font-size:12px;color:#616161;line-height:1.8;">
            ئەم فلتەرە سەیری نیشانەی «ئیشی تەواوبوو» دەکات کە لەسەر ئیشەکانی کەیس دادەنرێت. ئیشێک کە نیشانەی نەبێت لەوانەیە تەواو بووبێت و تەنها نیشانەی بۆ دانەنرابێت.
            ژمارەی قەرزەکە بەم فلتەرە ناگۆڕێت.
        </p>
    </div>

    <!-- Debtors Table -->
    <div class="debtors-table-section">
        <div class="table-header">
            <div class="table-title">
                <i class="fas fa-list"></i>
                لیستی قەرزداران
                <span class="table-count" id="debtorCount"><?= is_array($debtors) ? count($debtors) : 0 ?></span>
            </div>
            <div class="table-actions">
                <button class="btn-export btn-excel" onclick="exportToExcel()">
                    <i class="fas fa-file-excel"></i>
                    Excel
                </button>
                <button class="btn-export btn-pdf" onclick="exportToPDF()">
                    <i class="fas fa-file-pdf"></i>
                    PDF
                </button>
            </div>
        </div>

        <div style="overflow-x: auto;">
            <table class="debtors-table" id="debtorsTable">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>نەخۆش</th>
                        <th>کۆی گشتی</th>
                        <th>بڕی دراو</th>
                        <th>بڕی ماوە</th>
                        <th>جۆری قەرز</th>
                        <th>دوایین پارەدان</th>
                        <th>دۆخ</th>
                        <th>کردارەکان</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($debtors)): ?>
                    <tr>
                        <td colspan="9">
                            <div class="empty-state">
                                <i class="fas fa-smile"></i>
                                <h3>هیچ قەرزێک نییە!</h3>
                                <p>هەموو نەخۆشەکان پارەی خۆیان داوە</p>
                            </div>
                        </td>
                    </tr>
                    <?php else: ?>
                    <?php $index = 1; foreach ($debtors as $debtor):
                        $due = $nextDue[(int)$debtor['id']] ?? null;
                        $hasOverdue = $debtor['overdue_count'] > 0 || !empty($due['late']);
                        $hasInstallment = $debtor['plans'] > 0;
                        $status = $hasOverdue ? 'overdue' : 'active';
                        $partsText = PatientDebt::partsText($debtor);
                        $kinds = trim(($hasInstallment ? 'installment' : 'regular') . ($debtor['xray_debt'] > 0 ? ' xray' : '') . ($debtor['opening_debt'] > 0 ? ' opening' : ''));
                        $searchText = implode(' ', [$debtor['full_name'], $debtor['patient_code'], $debtor['phone'], $debtor['phone2']]);
                    ?>
                    <tr data-patient-id="<?= $debtor['id'] ?>"
                        data-search="<?= htmlspecialchars(mb_strtolower($searchText)) ?>"
                        data-debt="<?= (float)$debtor['total_debt'] ?>"
                        data-billed="<?= (float)$debtor['billed_total'] ?>"
                        data-paid="<?= (float)$debtor['billed_paid'] ?>"
                        data-work="<?= $debtor['works'] > 0 ? ($debtor['works_done'] >= $debtor['works'] ? 'done' : 'open') : '' ?>"
                        data-debt-type="<?= $kinds ?>"
                        data-status="<?= $status ?>">
                        <td><?= $index++ ?></td>
                        <td>
                            <div class="patient-info">
                                <div class="patient-avatar">
                                    <?= mb_substr($debtor['full_name'], 0, 1, 'UTF-8') ?>
                                </div>
                                <div class="patient-details">
                                    <div class="patient-name"><?= htmlspecialchars($debtor['full_name']) ?></div>
                                    <div class="patient-code"><?= htmlspecialchars($debtor['patient_code']) ?></div>
                                    <?php if ((string)$debtor['phone'] !== ''): ?>
                                    <div class="patient-phone">
                                        <i class="fas fa-phone"></i>
                                        <a href="tel:<?= htmlspecialchars((string)$debtor['phone']) ?>" style="color:inherit;text-decoration:none;direction:ltr;unicode-bidi:embed;"><?= htmlspecialchars((string)$debtor['phone']) ?></a>
                                    </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </td>
                        <td>
                            <span class="amount total"><?= number_format($debtor['billed_total']) ?></span>
                        </td>
                        <td>
                            <span class="amount paid"><?= number_format($debtor['billed_paid']) ?></span>
                        </td>
                        <td>
                            <span class="amount debt"><?= number_format($debtor['total_debt']) ?> د</span>
                            <?php if ($partsText !== ''): ?>
                            <div style="font-size:11px;color:#757575;margin-top:3px;"><?= $partsText ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="debt-type-badge <?= $hasInstallment ? 'installment' : 'regular' ?>">
                                <?= $hasInstallment ? 'قیستی مانگانە' : 'قەرزی ئاسایی' ?>
                            </span>
                            <?php if ($hasInstallment): ?>
                            <div style="font-size:11px;color:#757575;margin-top:3px;">لە قیستدا ماوە: <?= number_format($debtor['plan_left']) ?></div>
                            <?php endif; ?>
                            <?php if ($debtor['works_done'] > 0): ?>
                            <div style="font-size:11px;color:#107c10;margin-top:3px;">✓ <?= $debtor['works_done'] ?> لە <?= $debtor['works'] ?> ئیش تەواوبووە</div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="last-payment">
                                <?php [$lastPay, $lastPayHint] = DebtCollection::lastPaymentText($lastPayments[(int)$debtor['id']]); ?>
                                <?php if ($lastPay !== ''): ?>
                                    <i class="fas fa-calendar"></i>
                                    <span title="<?= htmlspecialchars($lastPayHint) ?>"><?= $lastPay ?></span>
                                <?php else: ?>
                                    <span style="color: #999;">-</span>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td>
                            <span class="status-badge <?= $status ?>">
                                <?php if ($debtor['overdue_count'] > 0): ?>
                                    <i class="fas fa-exclamation-circle"></i>
                                    دواکەوتوو (<?= $debtor['overdue_count'] ?>)
                                    <b><?= number_format($debtor['overdue_amount']) ?></b>
                                <?php elseif ($hasOverdue): ?>
                                    <i class="fas fa-exclamation-circle"></i>
                                    <?= $due['label'] ?>
                                    <?php if ($due['amount'] > 0): ?><b><?= number_format($due['amount']) ?></b><?php endif; ?>
                                <?php else: ?>
                                    <i class="fas fa-check-circle"></i>
                                    چالاک
                                <?php endif; ?>
                            </span>
                            <button type="button" class="debt-chip is-<?= !$due ? 'open' : ($due['late'] ? 'late' : ($due['today'] ? 'today' : 'agreed')) ?>" style="margin-top:4px;"
                                    onclick="openDebtWindow(<?= (int)$debtor['id'] ?>)" title="<?= $due ? $due['label'] . '. بۆ گۆڕینی کلیک بکە' : 'هێشتا ڕۆژی دانەوەی دیاری نەکراوە' ?>">
                                <i class="fas fa-calendar-check"></i> <?= $due ? date('Y/m/d', strtotime($due['date'])) : 'ڕۆژی دانەوە دیاری بکە' ?>
                            </button>
                        </td>
                        <td>
                            <div class="action-buttons">
                                <button class="btn-action btn-view"
                                        onclick="window.location.href='<?= APP_URL ?>/patients/view.php?id=<?= $debtor['id'] ?>'">
                                    <i class="fas fa-eye"></i>
                                    بینین
                                </button>
                                <?php if ($canTakeMoney): ?>
                                <button class="btn-action btn-pay"
                                        data-id="<?= (int)$debtor['id'] ?>" data-name="<?= htmlspecialchars($debtor['full_name']) ?>"
                                        data-debt="<?= (float)$debtor['total_debt'] ?>" data-code="<?= htmlspecialchars((string)$debtor['patient_code']) ?>"
                                        onclick="openPaymentModal(+this.dataset.id, this.dataset.name, +this.dataset.debt, this.dataset.code)">
                                    <i class="fas fa-dollar-sign"></i>
                                    پارەدان
                                </button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
                <?php if (!empty($debtors)): ?>
                <?php
                    $sumTotal = array_sum(array_column($debtors, 'billed_total'));
                    $sumPaid = array_sum(array_column($debtors, 'billed_paid'));
                ?>
                <tfoot>
                    <tr style="background:#1a1a2e;font-weight:800;">
                        <td colspan="2" style="padding:12px 14px;color:#fff;">
                            <i class="fas fa-coins"></i>
                            کۆی گشتی قەرزەکان — <span id="footCount"><?= number_format(count($debtors)) ?></span> نەخۆش
                        </td>
                        <td id="footBilled" style="padding:12px 14px;direction:ltr;text-align:right;color:#fff;"><?= number_format($sumTotal) ?></td>
                        <td style="padding:12px 14px;direction:ltr;text-align:right;color:#2ecc71;" id="footPaid"><?= number_format($sumPaid) ?></td>
                        <td style="padding:12px 14px;direction:ltr;text-align:right;color:#ff6b6b;font-size:15px;" id="footDebt"><?= number_format($totalDebt) ?></td>
                        <td colspan="4" style="padding:12px 14px;color:#fff;font-size:12px;font-weight:600;">
                            قیستی ئەم مانگە: <?= number_format($installmentStats['due_this_month']) ?>
                            <span style="margin:0 6px;color:#8a8fa3;">|</span>
                            دواکەوتوو: <?= number_format($overdueAmount) ?>
                        </td>
                    </tr>
                </tfoot>
                <?php endif; ?>
            </table>
        </div>
    </div>
</div>

<?php include __DIR__ . '/includes/debt_window.php'; ?>

<script>
// Filter and Search Functions. The totals under the table follow what is shown.
function applyFilters() {
    const words = kurdishDigitsToLatin(document.getElementById('searchInput').value).toLowerCase().split(/\s+/).filter(Boolean);
    const debtType = document.getElementById('debtTypeFilter').value;
    const status = document.getElementById('statusFilter').value;
    const work = document.getElementById('workFilter').value;
    document.getElementById('workFilterNote').style.display = work ? 'block' : 'none';

    const sums = { count: 0, billed: 0, paid: 0, debt: 0 };
    document.querySelectorAll('#debtorsTable tbody tr[data-patient-id]').forEach(row => {
        const data = row.dataset;
        const show = words.every(word => data.search.includes(word))
            && (!debtType || data.debtType.split(' ').includes(debtType))
            && (!status || data.status === status)
            && (!work || data.work === work);
        row.style.display = show ? '' : 'none';
        if (show) {
            sums.count++;
            sums.billed += Number(data.billed);
            sums.paid += Number(data.paid);
            sums.debt += Number(data.debt);
        }
    });

    document.getElementById('debtorCount').textContent = sums.count;
    if (document.getElementById('footDebt')) {
        document.getElementById('footCount').textContent = formatNumber(sums.count);
        document.getElementById('footBilled').textContent = formatNumber(Math.round(sums.billed));
        document.getElementById('footPaid').textContent = formatNumber(Math.round(sums.paid));
        document.getElementById('footDebt').textContent = formatNumber(Math.round(sums.debt));
    }
}

function kurdishDigitsToLatin(text) {
    return String(text)
        .replace(/[٠-٩]/g, d => '٠١٢٣٤٥٦٧٨٩'.indexOf(d))
        .replace(/[۰-۹]/g, d => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d));
}

function resetFilters() {
    ['searchInput', 'debtTypeFilter', 'statusFilter', 'workFilter'].forEach(id => { document.getElementById(id).value = ''; });
    applyFilters();
}
['debtTypeFilter', 'statusFilter', 'workFilter'].forEach(id => document.getElementById(id).addEventListener('change', applyFilters));

// Export Functions
function exportToExcel() {
    window.location.href = '<?= APP_URL ?>/api/export-debts.php?type=excel';
}

function exportToPDF() {
    window.location.href = '<?= APP_URL ?>/api/export-debts.php?type=pdf';
}

// Real-time search
document.getElementById('searchInput').addEventListener('input', function() {
    applyFilters();
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
