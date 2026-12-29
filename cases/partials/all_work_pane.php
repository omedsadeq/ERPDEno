<?php
/**
 * «هەموو ئیشەکان» — the work of the whole case in one table.
 *
 * A receipt is one day's bill, and each used to be a page of its own: a doctor
 * who came back to the case on another day met an empty receipt, could not see
 * the earlier work, and typed it again — billed twice. Here every receipt that
 * is with the accountant is listed under its own day, top to bottom, and the
 * receipts still open show whole right under this table (invoice_pane.php,
 * data-open), so new work is added beside the old, not on an empty page.
 *
 * Nothing here is editable and no money is worked out: a row is locked with
 * its receipt, and the figures are the rows' own prices. The receipts
 * themselves stay what the accountant approves, prints and collects on.
 *
 * Rendered on page load and shipped back with every AJAX change (all_html),
 * by render_all_work_pane() in cases/view.php.
 *
 * Expects: $case, $allWorkTabs (the case's invoice rows), $allWorkRows (its
 * case_treatments rows), $allWorkPayments (its payments), $allWorkHidden,
 * $dentalChart, $palmerNumbers, $canMarkWorkDone, $isDoctor
 */

require_once __DIR__ . '/work_rows.php';

$awMoney = static function ($value) {
    $value = round((float)$value, 2);
    return number_format($value, abs($value - round($value)) > 0.0001 ? 2 : 0);
};
$awDay = static fn($d) => $d ? date('Y/n/j', strtotime((string)$d)) : '';

// The receipts that are with the accountant, oldest first; the open ones are counted only.
$awLocked = [];
$awOpen = 0;
foreach ($allWorkTabs as $awTab) {
    $awState = $awTab['accounting_status'] ?? ($awTab['status'] === 'draft' ? 'draft' : 'approved');
    if (in_array($awState, ['draft', 'returned'], true)) {
        $awOpen++;
    } elseif ($awState !== 'cancelled') {
        $awLocked[] = $awTab;
    }
}
usort($awLocked, static fn($a, $b) => [$a['work_date'], (int)$a['id']] <=> [$b['work_date'], (int)$b['id']]);

$awRowsOf = [];
foreach ($allWorkRows as $awRow) {
    $awRowsOf[(int)($awRow['invoice_id'] ?? 0)][] = $awRow;
}

// Money already taken, by day — the receipts of the پارەدان tab and what a receipt itself says.
$awPaid = [];
foreach ($allWorkPayments as $awPay) {
    if (in_array($awPay['status'] ?? '', ['approved', 'pending'], true) && (float)($awPay['amount'] ?? 0) > 0.009) {
        $awPaid[] = [
            'day' => $awDay($awPay['payment_date'] ?? ''),
            'sort' => (string)($awPay['payment_date'] ?? ''),
            'amount' => (float)$awPay['amount'],
            'note' => ($awPay['status'] ?? '') === 'pending' ? 'چاوەڕوانی پەسەند' : '',
        ];
    }
}
foreach ($allWorkTabs as $awTab) {
    if (($awTab['accounting_status'] ?? '') === 'cancelled') {
        continue;
    }
    if ((float)($awTab['declared_received_amount'] ?? 0) > 0.009) {
        $awPaid[] = ['day' => $awDay($awTab['work_date']), 'sort' => $awTab['work_date'],
                     'amount' => (float)$awTab['declared_received_amount'], 'note' => 'لەگەڵ وەسڵ'];
    }
    if ((float)($awTab['prior_paid_amount'] ?? 0) > 0.009) {
        $awPaid[] = ['day' => '', 'sort' => '', 'amount' => (float)$awTab['prior_paid_amount'], 'note' => 'دراوی پێشوو'];
    }
}
usort($awPaid, static fn($a, $b) => strcmp($a['sort'], $b['sort']));

$awCount = 0;
$awSum = 0.0;
?>
<div class="vt-pane vt-all<?= $awLocked ? '' : ' is-empty' ?>" data-invoice-pane="-1" <?= !empty($allWorkHidden) ? 'hidden' : '' ?>>
<?php if ($awLocked): ?>
    <div class="table-container">
        <table class="table rcpt-table aw-table">
            <thead>
                <tr>
                    <th class="rt-c-no">ژ</th>
                    <th class="rt-c-desc">ناوەڕۆک<span class="en">Description</span></th>
                    <th class="rt-c-teeth">چارتی ددان<span class="en">Teeth</span></th>
                    <th class="rt-c-qty">ژمارە<span class="en">Quantity</span></th>
                    <th class="rt-c-unit">نرخی تاک<span class="en">Unit Price</span></th>
                    <th class="rt-c-total">نرخی کۆ<span class="en">Total Price</span></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($awLocked as $awTab):
                    $awId = (int)$awTab['id'];
                    [$awGroups, $awDone] = case_work_groups($awRowsOf[$awId] ?? [], $dentalChart, $palmerNumbers);
                    $awApproved = ($awTab['accounting_status'] ?? '') === 'approved';
                ?>
                <tr class="aw-receipt">
                    <td colspan="6">
                        <span class="aw-receipt-line">
                            <span class="aw-date"><i class="fas fa-calendar-day"></i> <?= htmlspecialchars($awDay($awTab['work_date'])) ?></span>
                            <span class="aw-no" dir="ltr"><?= htmlspecialchars($awTab['invoice_no']) ?></span>
                            <?php if ($awTab['status'] === 'processed'): ?>
                            <span class="vt-head-badge is-done"><i class="fas fa-check-double"></i> پارە وەرگیراوە</span>
                            <?php elseif ($awApproved): ?>
                            <span class="vt-head-badge is-sent"><i class="fas fa-circle-check"></i> پەسەندکراو</span>
                            <?php else: ?>
                            <span class="vt-head-badge is-sent"><i class="fas fa-paper-plane"></i> لای ژمێریار</span>
                            <?php endif; ?>
                            <?php if (empty($isDoctor) && !empty($awTab['doctor_name'])): ?>
                            <span class="aw-doctor"><i class="fas fa-user-doctor"></i> <?= htmlspecialchars($awTab['doctor_name']) ?></span>
                            <?php endif; ?>
                            <span class="aw-receipt-total"><?= $awMoney($awTab['total_amount']) ?></span>
                            <button type="button" class="vt-btn" onclick="switchVisitTab(<?= $awId ?>)" title="کردنەوەی ئەم وەسڵە: داشکاندن، وەرگیراو و پارەکەی">
                                <i class="fas fa-receipt"></i> وەسڵ
                            </button>
                            <button type="button" class="vt-btn" onclick="openReceiptDialog(<?= $awId ?>)" title="چاپکردنی ئەم وەسڵە">
                                <i class="fas fa-print"></i>
                            </button>
                        </span>
                    </td>
                </tr>
                <?php foreach ($awGroups as $awKey => $gt):
                    $awCount++;
                    $awSum += (float)$gt['total_price'];
                ?>
                <tr>
                    <td class="rt-c-no"><?= $awCount ?></td>
                    <td class="rt-c-desc"><?= case_work_desc_cell($gt, $awDone[$awKey], !empty($canMarkWorkDone)) ?></td>
                    <td class="rt-c-teeth"><?= case_work_teeth_cell($gt) ?></td>
                    <td class="rt-c-qty"><?= number_format($gt['total_quantity']) ?></td>
                    <td class="rt-c-unit"><?= $awMoney($gt['unit_price']) ?></td>
                    <td class="rt-c-total"><?= $awMoney($gt['total_price']) ?></td>
                </tr>
                <?php endforeach; ?>
                <?php if (!$awGroups): ?>
                <tr class="aw-none"><td colspan="6">ئەم وەسڵە هیچ ئیشێکی تێدا نییە</td></tr>
                <?php endif; ?>
                <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr class="aw-sum">
                    <td colspan="5">کۆی نرخی ئەم <?= $awCount ?> ئیشە <span class="aw-sum-note">(پێش داشکاندن)</span></td>
                    <td class="rt-c-total"><?= $awMoney($awSum) ?></td>
                </tr>
            </tfoot>
        </table>
    </div>

    <?php if ($awPaid): ?>
    <div class="aw-paid">
        <span class="aw-paid-title"><i class="fas fa-money-bill-wave"></i> پارەدانەکان</span>
        <?php foreach ($awPaid as $awP): ?>
        <span class="aw-pay<?= $awP['note'] === 'چاوەڕوانی پەسەند' ? ' is-waiting' : '' ?>">
            <?php if ($awP['day'] !== ''): ?><bdi><?= htmlspecialchars($awP['day']) ?></bdi><?php endif; ?>
            <b><?= $awMoney($awP['amount']) ?></b>
            <?php if ($awP['note'] !== ''): ?><small><?= htmlspecialchars($awP['note']) ?></small><?php endif; ?>
        </span>
        <?php endforeach; ?>
        <a href="#tab-payments" class="aw-paid-more" onclick="switchTab('payments'); return false;">وردەکاری</a>
    </div>
    <?php endif; ?>

    <?php if (($case['status'] ?? '') === 'open'): ?>
    <div class="aw-next">
        <i class="fas fa-arrow-down"></i>
        <?= $awOpen ? 'ئیشی نوێ لە وەسڵە نەنێردراوەکەی خوارەوە زیاد بکە — ئیشەکانی سەرەوە دووبارە مەنووسەوە.'
                    : 'بۆ ئیشی نوێ لە خوارەوە دەست پێبکە — ئیشەکانی سەرەوە دووبارە مەنووسەوە.' ?>
    </div>
    <?php endif; ?>
<?php endif; ?>
</div>
