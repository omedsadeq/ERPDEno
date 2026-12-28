<?php
/**
 * Rows of the installment lists (installments.php and its live search).
 * One place, so a plan or an instalment never shows two different «ماوە».
 *
 * Expects: $installments (rows), $status, $isAdmin.
 */
foreach ($installments as $inst):
    $rowPatientName = (string)($inst['patient_name'] ?? '');
    ob_start(); ?>
        <td>
            <a href="<?= APP_URL ?>/patients/view.php?id=<?= (int)($inst['patient_id'] ?? 0) ?>" class="patient-name-cell">
                <?= htmlspecialchars($rowPatientName) ?>
            </a>
        </td>
        <td>
            <span style="font-weight: 600; color: #546e7a;">
                <?php if (!empty($inst['doctor_name'])): ?>
                    <i class="fas fa-user-md" style="font-size: 10px; margin-left: 4px;"></i>
                    <?= htmlspecialchars($inst['doctor_name']) ?>
                <?php else: ?>
                    -
                <?php endif; ?>
            </span>
        </td>
        <td>
            <a href="<?= APP_URL ?>/cases/view.php?id=<?= (int)($inst['case_id'] ?? 0) ?>" class="case-link-cell">
                <?= htmlspecialchars((string)($inst['case_number'] ?? '')) ?>
            </a>
        </td>
    <?php $whoCells = ob_get_clean();

    if (in_array($status, ['overdue', 'upcoming', 'this_week'], true)):
        $left = (float)$inst['due_left'];
        $daysUntil = (int)round((strtotime($inst['due_date']) - strtotime(date('Y-m-d'))) / 86400);
        $payArgs = implode(', ', [(int)$inst['id'], $left, json_encode($rowPatientName, JSON_UNESCAPED_UNICODE), (int)$inst['installment_number']]);
    ?>
    <tr>
        <?= $whoCells ?>
        <td><span class="badge badge-blue">#<?= (int)$inst['installment_number'] ?></span></td>
        <td><span class="amount-cell-installment total"><?= number_format($inst['amount']) ?></span></td>
        <td><span class="amount-cell-installment paid"><?= number_format($inst['paid_amount']) ?></span></td>
        <td>
            <span class="amount-cell-installment remaining"><?= number_format($left) ?></span>
            <?php if ((float)($inst['waived_amount'] ?? 0) > 0.009): ?>
                <small style="display:block;font-size:10px;color:#757575;" title="ئەم بڕە بەهۆی داشکاندن یان گۆڕانی نرخەوە لەسەر نەخۆش نەماوە"><?= number_format($inst['waived_amount']) ?> لابراوە</small>
            <?php endif; ?>
        </td>
        <td>
            <span style="color: <?= $daysUntil < 0 ? '#f44336' : '#757575' ?>; font-weight: 600;">
                <?= htmlspecialchars($inst['due_date']) ?>
                <?php if ($daysUntil > 0): ?>
                    <small style="display: block; font-size: 10px; color: #4caf50;"><?= $daysUntil ?> ڕۆژ ماوە</small>
                <?php elseif ($daysUntil < 0): ?>
                    <small style="display: block; font-size: 10px; color: #f44336;"><?= abs($daysUntil) ?> ڕۆژ دواکەوتوو</small>
                <?php endif; ?>
            </span>
        </td>
        <td>
            <span class="badge <?= $daysUntil < 0 ? 'badge-red' : 'badge-green' ?>">
                <?= $daysUntil < 0 ? 'دواکەوتوو' : ($daysUntil === 0 ? 'ئەمڕۆ' : 'چاوەڕوان') ?>
            </span>
        </td>
        <td>
            <div style="display: flex; gap: 4px; justify-content: center;">
                <?php if ($isAdmin): ?>
                <button type="button" class="btn btn-sm btn-success" onclick="payInstallment(<?= htmlspecialchars($payArgs, ENT_QUOTES) ?>)" title="دانی پارە">
                    <i class="fas fa-money-bill-wave"></i>
                </button>
                <?php endif; ?>
                <button type="button" class="btn btn-sm btn-info" onclick="viewPlanDetails(<?= (int)$inst['plan_id'] ?>)" title="وردەکاری پلان">
                    <i class="fas fa-info-circle"></i>
                </button>
            </div>
        </td>
    </tr>
    <?php elseif ($status === 'pending'):
        $fit = $inst['suggested'];
    ?>
    <tr>
        <?= $whoCells ?>
        <td>
            <span class="amount-cell-installment total"><?= number_format($inst['total_amount']) ?></span>
            <small style="display:block;font-size:10px;color:#757575;">پێشەکی <?= number_format($inst['proposed_down_payment']) ?></small>
        </td>
        <td><span style="font-weight: 600;"><?= (int)$inst['number_of_installments'] ?> مانگ</span></td>
        <td><span class="amount-cell-installment remaining"><?= $fit['due'] === null ? '—' : number_format($fit['due']) ?></span></td>
        <td style="text-align:right;font-size:12px;line-height:1.7;">
            <?php if ($fit['settled']): ?>
                <span class="badge badge-green">هەموو پارەکە دراوە</span> پێویستی بە قیست نەماوە
            <?php elseif ($fit['changed']): ?>
                <span class="badge badge-red">پێویستی بە ڕاستکردنەوەیە</span>
                کۆ <?= number_format($fit['total_amount']) ?>، پێشەکی <?= number_format($fit['down_payment']) ?>
                (دەکەوێتە سەر قیست: <?= number_format($fit['total_amount'] - $fit['down_payment']) ?>)
            <?php else: ?>
                <span class="badge badge-green">لەگەڵ قەرزەکە یەک دەگرێتەوە</span>
            <?php endif; ?>
        </td>
        <td><?= htmlspecialchars(substr((string)$inst['created_at'], 0, 10)) ?></td>
        <td>
            <a href="<?= APP_URL ?>/cases/view.php?id=<?= (int)$inst['case_id'] ?>" class="btn btn-sm btn-primary" title="بینینی کەیس">
                <i class="fas fa-eye"></i>
            </a>
        </td>
    </tr>
    <?php else:
        // paid + waived + left = the plan's total, always (Installment::syncPlan).
        $left = (float)($inst['total_left'] ?? 0);
        $paid = (float)$inst['down_payment'] + (float)($inst['total_paid'] ?? 0);
        $waived = (float)($inst['total_waived'] ?? 0);
        $progress = $inst['total_amount'] > 0 ? max(0, min(100, (1 - $left / $inst['total_amount']) * 100)) : 0;
        $isLate = !empty($inst['next_due']) && $inst['next_due'] < date('Y-m-d');
    ?>
    <tr>
        <?= $whoCells ?>
        <td><span class="amount-cell-installment total"><?= number_format($inst['total_amount']) ?></span></td>
        <td><span class="amount-cell-installment"><?= number_format($inst['down_payment']) ?></span></td>
        <td><span style="font-weight: 600;"><?= (int)$inst['number_of_installments'] ?> مانگ</span></td>
        <td><span class="amount-cell-installment paid"><?= number_format($paid) ?></span></td>
        <td>
            <span class="amount-cell-installment remaining"><?= number_format($left) ?></span>
            <?php if ($waived > 0.009): ?>
                <small style="display:block;font-size:10px;color:#757575;" title="ئەم بڕە بەهۆی داشکاندن یان گۆڕانی نرخەوە لەسەر نەخۆش نەماوە"><?= number_format($waived) ?> لابراوە</small>
            <?php endif; ?>
        </td>
        <td>
            <?php if (!empty($inst['next_due'])): ?>
                <span style="font-weight:600;color:<?= $isLate ? '#f44336' : '#757575' ?>;"><?= htmlspecialchars($inst['next_due']) ?></span>
                <?php if ($isLate): ?><small style="display:block;font-size:10px;color:#f44336;">دواکەوتووە</small><?php endif; ?>
            <?php else: ?>—<?php endif; ?>
        </td>
        <td class="progress-cell">
            <div class="progress-mini">
                <div class="progress-mini-fill" style="width: <?= round($progress, 1) ?>%"></div>
            </div>
            <div class="progress-text"><?= floor($progress) ?>% (<?= (int)($inst['paid_count'] ?? 0) ?>/<?= (int)$inst['number_of_installments'] ?>)</div>
        </td>
        <td>
            <div style="display: flex; gap: 4px; justify-content: center;">
                <a href="<?= APP_URL ?>/cases/view.php?id=<?= (int)$inst['case_id'] ?>" class="btn btn-sm btn-primary" title="بینینی کەیس">
                    <i class="fas fa-eye"></i>
                </a>
                <button type="button" class="btn btn-sm btn-info" onclick="viewPlanDetails(<?= (int)$inst['id'] ?>)" title="وردەکاری قیستەکان">
                    <i class="fas fa-list-alt"></i>
                </button>
                <a href="<?= APP_URL ?>/cases/installment-contract.php?plan=<?= (int)$inst['id'] ?>" target="_blank" class="btn btn-sm btn-secondary" title="چاپکردنی گرێبەستی قیست">
                    <i class="fas fa-file-signature"></i>
                </a>
            </div>
        </td>
    </tr>
    <?php endif;
endforeach;
