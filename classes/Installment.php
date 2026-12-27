<?php
/**
 * Installment Class
 * سیستەمی زیرەکی کلینیکی ددان
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/AuditLog.php';

class Installment {
    private $db;

    public function __construct() {
        $this->db = Database::getInstance();
    }

    /** Amount already carried inside a linked treatment invoice. */
    private function bundledInvoiceReceived($invoiceId) {
        if (!(int)$invoiceId) return 0.0;
        $row = $this->db->fetch(
            "SELECT LEAST(
                        GREATEST(0,total_amount-discount_amount),
                        GREATEST(0,COALESCE(draft_received_amount,0))
                          + GREATEST(0,COALESCE(prior_paid_amount,0))
                          + GREATEST(0,COALESCE(advance_paid_amount,0))
                    ) AS amount
               FROM case_invoices WHERE id=:id",
            ['id' => (int)$invoiceId]
        );
        return max(0, (float)($row['amount'] ?? 0));
    }

    // ======================================
    // قیست = قەرز: ONE FIGURE
    // ======================================
    //
    // A plan is an agreement about WHEN a debt is paid; HOW MUCH is left is the
    // receipt's own balance. Money may reach that receipt without passing
    // through the plan (an ordinary قەبز, نەقدی لای دکتۆر, a discount, a price
    // correction), so what is left on a plan is never more than what is left on
    // its receipt (position()), and the instalments are lined up with it
    // (syncPlan(), called after every money move by CaseManager::updateCaseTotals).

    /** The note a booked down payment carries: how it is told from an instalment. */
    private const DOWN_NOTE = 'پارەی پێشەکی - پلانی قیست';

    /** What is left to pay on one installment_schedule row, whatever its status says. */
    public static function rowDueSql(string $alias = 'isch'): string {
        return "GREATEST(0, {$alias}.amount - COALESCE({$alias}.paid_amount, 0) - {$alias}.waived_amount)";
    }

    /** A day $months later: the 31st becomes the month's last day, never the 1st-3rd of the next. */
    public static function monthsLater(string $date, int $months): string {
        $d = new DateTime($date);
        $day = (int)$d->format('j');
        $d->modify('first day of this month')->modify('+' . $months . ' month');
        return $d->format('Y-m-') . sprintf('%02d', min($day, (int)$d->format('t')));
    }

    /**
     * What the plan's receipt (or, for a plan on the whole case, the case) says:
     * ['net','received','due']. NULL when there is no sent or approved receipt to
     * ask — then the plan's own terms are all there is.
     */
    private function owedFor(int $caseId, int $invoiceId = 0): ?array {
        $row = $this->db->fetch(
            "SELECT COUNT(*) AS n, COALESCE(SUM(x.net),0) AS net, COALESCE(SUM(LEAST(x.net, x.got)),0) AS received,
                    COALESCE(SUM(x.discount_amount),0) AS discount
             FROM (
                SELECT ci.discount_amount, GREATEST(0, ci.total_amount - ci.discount_amount) AS net,
                       GREATEST(0, COALESCE(ci.draft_received_amount,0)) + GREATEST(0, COALESCE(ci.prior_paid_amount,0))
                         + GREATEST(0, COALESCE(ci.advance_paid_amount,0))
                         + COALESCE((SELECT SUM(pa.allocated_amount) FROM payment_allocations pa
                                     JOIN payments p ON p.id = pa.payment_id AND p.status = 'approved'
                                     WHERE pa.invoice_id = ci.id), 0) AS got
                FROM case_invoices ci
                WHERE " . ($invoiceId ? 'ci.id' : 'ci.case_id') . " = :id AND ci.accounting_status IN ('sent','approved')
             ) x",
            ['id' => $invoiceId ?: $caseId]
        );
        if (!(int)$row['n']) {
            return null;
        }
        $net = (float)$row['net'];
        if (!$invoiceId) {
            // Work of the case that is on no receipt yet belongs to a whole-case plan too.
            $case = $this->db->fetch('SELECT total_amount FROM cases WHERE id = ?', [$caseId]);
            $net = max($net, (float)($case['total_amount'] ?? 0) - (float)$row['discount']);
        }
        $received = min($net, (float)$row['received']);
        $due = round($net - $received, 2);
        // Less than a dinar left over is no debt (PatientDebt::SMALLEST), so it keeps no plan open.
        return ['net' => round($net, 2), 'received' => round($received, 2), 'due' => $due < 1 ? 0.0 : $due];
    }

    /**
     * Where a plan stands: what is left on it, the money that covered it, and
     * what nobody has to pay any more (waived).
     */
    private function position(array $plan): array {
        $planId = (int)$plan['id'];
        $invoiceId = (int)($plan['invoice_id'] ?? 0);
        $down = (float)$plan['down_payment'];
        $target = max(0, (float)$plan['total_amount'] - $down);

        // Money collected through the plan itself.
        $events = $this->db->fetchAll(
            "SELECT ip.amount, COALESCE(p.payment_date, ip.paid_at) AS at
             FROM installment_payments ip LEFT JOIN payments p ON p.id = ip.payment_id
             WHERE ip.plan_id = ? AND (ip.payment_id IS NULL OR p.status = 'approved')",
            [$planId]
        );
        $collected = array_sum(array_map(static fn($e) => (float)$e['amount'], $events));
        $left = max(0, $target - $collected);

        $running = in_array($plan['status'], ['active', 'completed'], true);
        $owed = $running ? $this->owedFor((int)$plan['case_id'], $invoiceId) : null;
        $money = min($target, $collected);
        if ($owed !== null && $owed['due'] < $left - 0.009) {
            $left = $owed['due'];
            // The receipt was paid past the plan: by ordinary receipts since the plan
            // began (the down payment is not an instalment) …
            $since = $plan['approved_at'] ?: $plan['created_at'];
            $others = $this->db->fetchAll(
                "SELECT p.id, SUM(pa.allocated_amount) AS amount, p.payment_date AS at
                 FROM payment_allocations pa
                 JOIN payments p ON p.id = pa.payment_id AND p.status = 'approved'
                 JOIN case_invoices ci ON ci.id = pa.invoice_id
                 WHERE " . ($invoiceId ? 'ci.id' : 'ci.case_id') . " = :id AND p.created_at >= :since
                   AND COALESCE(p.notes,'') <> :down
                   AND NOT EXISTS (SELECT 1 FROM installment_payments x WHERE x.payment_id = p.id)
                 GROUP BY p.id, p.payment_date",
                ['id' => $invoiceId ?: (int)$plan['case_id'], 'since' => $since, 'down' => self::DOWN_NOTE]
            );
            // … or on the receipt itself, above the down payment the plan counted.
            $bundled = $this->bundledInvoiceReceived($invoiceId);
            if ($bundled > $down + 0.009 && (float)$plan['total_amount'] > $owed['net'] - $bundled + 0.009) {
                $others[] = ['amount' => $bundled - $down, 'at' => $since];
            }
            $events = array_merge($events, $others);
            $money = min($target - $left, array_sum(array_map(static fn($e) => (float)$e['amount'], $events)));
        }
        usort($events, static fn($a, $b) => strcmp((string)$a['at'], (string)$b['at']));

        return [
            'target' => $target, 'collected' => $collected, 'money' => round($money, 2), 'left' => round($left, 2),
            'waived' => round(max(0, $target - $left - $money), 2), 'credit' => max(0, $collected - $target),
            'events' => $events, 'owed' => $owed,
        ];
    }

    /**
     * The schedule as it stands now. Money fills it from the first instalment;
     * what is waived comes off the last ones, so the next one due stays as agreed.
     * Adds to each row: dynamic_paid, dynamic_waived, dynamic_remaining,
     * dynamic_status, dynamic_paid_date, is_overdue.
     */
    private function layout(array $plan, array $pos): array {
        $rows = $this->db->fetchAll(
            'SELECT * FROM installment_schedule WHERE plan_id = :plan_id ORDER BY due_date ASC, installment_number ASC',
            ['plan_id' => (int)$plan['id']]
        );
        $today = date('Y-m-d');
        $money = $pos['money'];
        foreach ($rows as &$row) {
            $row['dynamic_paid'] = round(min($money, (float)$row['amount']), 2);
            $money = round($money - $row['dynamic_paid'], 2);
        }
        unset($row);

        $waive = max(0, array_sum(array_map(static fn($r) => (float)$r['amount'], $rows)) - $pos['money'] - $pos['left']);
        for ($i = count($rows) - 1; $i >= 0; $i--) {
            $rows[$i]['dynamic_waived'] = round(min($waive, (float)$rows[$i]['amount'] - $rows[$i]['dynamic_paid']), 2);
            $waive = round($waive - $rows[$i]['dynamic_waived'], 2);
        }

        $filled = 0.0; // money used up to and including this row
        foreach ($rows as &$row) {
            $paid = $row['dynamic_paid'];
            $due = max(0, round((float)$row['amount'] - $paid - $row['dynamic_waived'], 2));
            $filled += $paid;
            $row['dynamic_remaining'] = $due;
            $row['dynamic_status'] = $due <= 0.009
                ? ($paid > 0.009 ? 'paid' : 'skipped')
                : ($paid > 0.009 ? 'partial' : ($row['due_date'] < $today ? 'overdue' : 'pending'));
            $row['is_overdue'] = $due > 0.009 && $row['due_date'] < $today;
            // The day the money that finished this instalment came in.
            $row['dynamic_paid_date'] = null;
            if ($row['dynamic_status'] === 'paid') {
                $sum = 0.0;
                foreach ($pos['events'] as $event) {
                    $sum += (float)$event['amount'];
                    if ($sum >= $filled - 0.009) {
                        $row['dynamic_paid_date'] = substr((string)$event['at'], 0, 10);
                        break;
                    }
                }
            }
        }
        unset($row);
        return $rows;
    }

    /**
     * Write the plan's and its instalments' figures where they differ from what is
     * true now. No money moves and nothing is deleted: `amount` (what was agreed)
     * stays, only paid / waived / status / date follow. Returns whether anything changed.
     */
    public function syncPlan(int $planId): bool {
        $plan = $this->getPlanById($planId);
        if (!$plan || !in_array($plan['status'], ['active', 'completed'], true)) {
            return false;
        }
        $pos = $this->position($plan);
        // A finished plan opens again only when its own receipt is owed money
        // again. One on the whole case has no receipt of its own: new work on the
        // case is a new debt, not the old plan, so only taken-back money opens it.
        if ($plan['status'] === 'completed' && empty($plan['invoice_id'])
            && $pos['money'] >= min($pos['target'], (float)$plan['total_paid']) - 0.009) {
            return false;
        }

        $before = [];
        $changed = false;
        foreach ($this->layout($plan, $pos) as $row) {
            $new = [
                'paid_amount' => $row['dynamic_paid'],
                'waived_amount' => $row['dynamic_waived'],
                'status' => $row['dynamic_status'],
                'paid_date' => $row['dynamic_paid_date'],
            ];
            if (abs((float)$row['paid_amount'] - $new['paid_amount']) > 0.004 || abs((float)$row['waived_amount'] - $new['waived_amount']) > 0.004
                || $row['status'] !== $new['status'] || $row['paid_date'] !== $new['paid_date']) {
                $this->db->update('installment_schedule', $new, 'id = :id', ['id' => (int)$row['id']]);
                $before[] = array_intersect_key($row, ['id' => 1] + $new);
                $changed = true;
            }
        }

        $new = [
            'total_paid' => $pos['money'],
            'credit_balance' => $pos['credit'],
            'status' => $pos['left'] <= 0.009 ? 'completed' : 'active',
        ];
        $planChanged = abs((float)$plan['total_paid'] - $new['total_paid']) > 0.004
            || abs((float)$plan['credit_balance'] - $new['credit_balance']) > 0.004 || $plan['status'] !== $new['status'];
        if ($planChanged || empty($plan['synced_at'])) {
            $this->db->update('installment_plans', $new + ['synced_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $planId]);
        }
        // What an old plan said before it was lined up for the first time.
        if (empty($plan['synced_at']) && $before) {
            AuditLog::log('installment_plan_synced', 'installment_plans', $planId,
                ['total_paid' => $plan['total_paid'], 'status' => $plan['status'], 'schedule' => $before],
                $new + ['left' => $pos['left'], 'waived' => $pos['waived']]);
        }
        return $changed || $planChanged;
    }

    /** Line up a case's running plans after money on the case moved. */
    public function syncCase(int $caseId): void {
        foreach ($this->db->fetchAll(
            "SELECT id FROM installment_plans WHERE case_id = ? AND status IN ('active','completed') ORDER BY id",
            [$caseId]
        ) as $plan) {
            $this->syncPlan((int)$plan['id']);
        }
    }

    /** Plans made before syncPlan() existed: line each up once, the first time a page needs them. */
    public function refreshStale(): void {
        foreach ($this->db->fetchAll(
            "SELECT id FROM installment_plans WHERE status IN ('active','completed') AND synced_at IS NULL ORDER BY id LIMIT 200"
        ) as $plan) {
            try {
                $this->db->beginTransaction();
                $this->db->fetch('SELECT id FROM installment_plans WHERE id = ? FOR UPDATE', [(int)$plan['id']]);
                $this->syncPlan((int)$plan['id']);
                $this->db->commit();
            } catch (Throwable $e) {
                $this->db->rollback();
                error_log('Installment::refreshStale #' . $plan['id'] . ': ' . $e->getMessage());
            }
        }
    }

    /**
     * Terms that agree with what is owed. Returns [total, down payment, whether
     * that down payment is NEW money to book].
     *
     *   total ≤ what is left  → the plan is about the rest of the debt; a down
     *                           payment on it is money being paid now.
     *   total > what is left  → the total counts what was already received, so the
     *                           down payment is part of that and is not booked again.
     *
     * Terms that would leave more on instalments than the patient owes are put
     * right ($auto: a doctor's proposal nobody changed) or refused with the right
     * number.
     */
    private function fitTerms(int $caseId, int $invoiceId, float $total, float $down, bool $auto): array {
        $owed = $this->owedFor($caseId, $invoiceId);
        if ($owed === null) {
            return [$total, $down, $down > 0.009];
        }
        ['net' => $net, 'received' => $received, 'due' => $due] = $owed;
        if ($due <= 0.009) {
            throw new RuntimeException('هەموو پارەکە دراوە و هیچ قەرزێک نەماوە، بۆیە پلانی قیستی ناوێت');
        }
        if ($total <= $due + 0.009) {
            return [$total, $down, $down > 0.009];
        }
        if ($total - $down <= $due + 0.009 && $down <= $received + 0.009) {
            return [$total, $down, false];
        }
        if ($auto) {
            return [$net, $received, false];
        }
        throw new InvalidArgumentException($down > $received + 0.009
            ? 'پارەی پێشەکی ناتوانێت لە بڕی وەرگیراوی ناو وەسڵ زیاتر بێت (وەرگیراو: ' . number_format($received) . '). بۆ وەرگرتنی پێشەکی نوێ، کۆی پلان بکە بە قەرزی ماوە: ' . number_format($due)
            : 'قەرزی ماوە تەنها ' . number_format($due) . 'ـە، بەڵام ئەم پلانە ' . number_format($total - $down)
                . ' دەخاتە سەر قیست. کۆی پلان بکە بە ' . number_format($due) . '، یان پێشەکی بکە بە ' . number_format($received));
    }

    /**
     * READ-ONLY: the terms a waiting plan should be approved with, for the
     * Approval Center's form. 'changed' says they differ from what was proposed
     * (money came in, or a discount was given, while the plan waited).
     */
    public function suggestTerms(int $planId): ?array {
        $plan = $this->getPlanById($planId);
        if (!$plan || $plan['status'] !== 'pending') {
            return null;
        }
        $total = (float)$plan['total_amount'];
        $down = min((float)$plan['proposed_down_payment'], $total);
        $owed = $this->owedFor((int)$plan['case_id'], (int)($plan['invoice_id'] ?? 0));
        $out = ['total_amount' => $total, 'down_payment' => $down, 'due' => $owed['due'] ?? null,
                'received' => $owed['received'] ?? null, 'changed' => false, 'settled' => false];
        if ($owed === null) {
            return $out;
        }
        if ($owed['due'] <= 0.009) {
            return ['settled' => true] + $out;
        }
        [$fitTotal, $fitDown] = $this->fitTerms((int)$plan['case_id'], (int)($plan['invoice_id'] ?? 0), $total, $down, true);
        return ['total_amount' => $fitTotal, 'down_payment' => $fitDown,
                'changed' => abs($fitTotal - $total) > 0.009 || abs($fitDown - $down) > 0.009] + $out;
    }

    /**
     * The receipt was approved, and the doctor sent it «بە قیست» with a plan: the
     * plan starts with it, so nobody has to remember a second approval. Only what
     * the receipt already says is used — a down payment that would need new money
     * is left for the accountant. Returns the plan id, or null.
     */
    public function activateWithInvoice(int $invoiceId, ?int $actorId): ?int {
        try {
            $plan = $this->db->fetch(
                "SELECT ip.id, ip.total_amount, ip.proposed_down_payment FROM installment_plans ip
                 JOIN case_invoices ci ON ci.id = ip.invoice_id AND ci.case_id = ip.case_id
                 WHERE ip.invoice_id = ? AND ip.status = 'pending'
                   AND ci.accounting_status = 'approved' AND ci.payment_intent = 'installment'
                 ORDER BY ip.id DESC LIMIT 1",
                [$invoiceId]
            );
            if (!$plan) {
                return null;
            }
            $terms = $this->suggestTerms((int)$plan['id']);
            if (!$terms || $terms['settled'] || ($terms['down_payment'] > 0.009 && $terms['total_amount'] <= $terms['due'] + 0.009)) {
                return null;
            }
            $this->activatePlan((int)$plan['id'], [], $actorId);
            return (int)$plan['id'];
        } catch (Throwable $e) {
            // The receipt is approved either way; the plan just stays in the waiting list.
            error_log('Installment::activateWithInvoice #' . $invoiceId . ': ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Create installment plan
     */
    public function createPlan($data) {
        try {
            $totalAmount = max(0, (float) ($data['total_amount'] ?? 0));
            $downPayment = max(0, min((float) ($data['down_payment'] ?? 0), $totalAmount));
            $numberOfInstallments = max(1, (int) ($data['number_of_installments'] ?? 1));

            if ($totalAmount <= 0) {
                return ['success' => false, 'message' => 'کۆی پلانی قیست دەبێت گەورەتر بێت لە سفر'];
            }

            // One active-OR-pending plan per case — a second plan (even a still
            // unapproved proposal) makes payment allocation ambiguous once either
            // one activates. Uses hasBlockingPlan(), NOT getPlanByCase() — that
            // method stays 'active'-only for display/balance callers (see below).
            if ($this->hasBlockingPlan($data['case_id'])) {
                return ['success' => false, 'message' => 'ئەم کەیسە پێشتر پلانی قیستی چالاک یان چاوەڕوانی هەیە'];
            }

            $invoiceId = !empty($data['invoice_id']) ? (int)$data['invoice_id'] : 0;

            $this->db->beginTransaction();
            [$totalAmount, $downPayment, $bookDown] = $this->fitTerms((int)$data['case_id'], $invoiceId, $totalAmount, $downPayment, false);

            // Calculate installment amount
            $remainingAmount = max(0, $totalAmount - $downPayment);
            $installmentAmount = ceil($remainingAmount / $numberOfInstallments);
            // ceil() can overshoot for small amounts (e.g. 5 ÷ 4 → per=2, last=-1);
            // fall back to floor so the last installment never goes negative.
            if ($remainingAmount - ($installmentAmount * ($numberOfInstallments - 1)) < 0) {
                $installmentAmount = floor($remainingAmount / $numberOfInstallments);
            }

            $planData = [
                'case_id' => $data['case_id'],
                // Which visit receipt this plan was agreed against. NULL for a
                // plan covering the case as a whole (how it used to work).
                'invoice_id' => !empty($data['invoice_id']) ? (int)$data['invoice_id'] : null,
                'total_amount' => $totalAmount,
                'down_payment' => $downPayment,
                'remaining_amount' => $remainingAmount,
                'number_of_installments' => $numberOfInstallments,
                'installment_amount' => $installmentAmount,
                'start_date' => $data['start_date'],
                'status' => 'active',
                'notes' => $data['notes'] ?? null,
                'created_by' => $data['created_by'] ?? null
            ];

            $planId = $this->db->insert('installment_plans', $planData);

            // Create schedule (shared with activatePlan() — see buildSchedule()).
            $this->buildSchedule($planId, $totalAmount, $downPayment, $numberOfInstallments, $data['start_date']);

            // A down payment the receipt already holds is not paid a second time (fitTerms).
            if ($bookDown) {
                require_once __DIR__ . '/Payment.php';
                $payment = new Payment();
                $downResult = $payment->directPayment([
                    'case_id' => $data['case_id'],
                    'invoice_id' => !empty($data['invoice_id']) ? (int)$data['invoice_id'] : null,
                    'payment_type' => PAYMENT_INSTALLMENT,
                    'amount' => $downPayment,
                    'payment_method' => 'cash',
                    'notes' => self::DOWN_NOTE
                ], $data['created_by']);
                if (empty($downResult['success'])) {
                    $this->db->rollback();
                    return ['success' => false, 'message' => 'تۆمارکردنی پێشەکی سەرنەکەوت: ' . ($downResult['message'] ?? '')];
                }
            }

            $this->syncPlan((int)$planId);
            $this->db->commit();

            // Notify admins + accountants about the new plan (fail-soft)
            try {
                require_once __DIR__ . '/Notification.php';
                $ctx = $this->db->fetch(
                    "SELECT p.full_name AS patient_name
                     FROM cases c
                     LEFT JOIN patient_folders pf ON c.folder_id = pf.id
                     LEFT JOIN patients p ON pf.patient_id = p.id
                     WHERE c.id = :id",
                    ['id' => (int)$data['case_id']]
                );
                (new Notification())->notifyInstallmentPlan(
                    $data['case_id'],
                    $ctx['patient_name'] ?? '',
                    $totalAmount,
                    $numberOfInstallments,
                    $data['created_by'] ?? null
                );
            } catch (Exception $e) {
                error_log('Installment::createPlan notify failed: ' . $e->getMessage());
            }

            return ['success' => true, 'plan_id' => $planId];
        } catch (Exception $e) {
            $this->db->rollback();
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Build the installment_schedule rows for a plan. Extracted from
     * createPlan()'s original schedule loop so createPlan() (direct
     * accountant/admin creation) and activatePlan() (pending -> active)
     * build an identical schedule from the same total/down/n/start inputs.
     * Recomputes remaining/installment amount with createPlan's own
     * ceil-then-floor-fallback formula so the stored per-row amounts always
     * match what a caller who also stores installment_amount computed.
     *
     * @return float the per-installment amount actually used (all but the
     *                last row; the last row absorbs the rounding remainder)
     */
    private function buildSchedule($planId, $totalAmount, $downPayment, $numberOfInstallments, $startDate) {
        $remainingAmount = max(0, $totalAmount - $downPayment);
        $installmentAmount = ceil($remainingAmount / $numberOfInstallments);
        // ceil() can overshoot for small amounts (e.g. 5 ÷ 4 → per=2, last=-1);
        // fall back to floor so the last installment never goes negative.
        if ($remainingAmount - ($installmentAmount * ($numberOfInstallments - 1)) < 0) {
            $installmentAmount = floor($remainingAmount / $numberOfInstallments);
        }

        for ($i = 1; $i <= $numberOfInstallments; $i++) {
            // Last installment might have different amount
            $amount = ($i == $numberOfInstallments)
                ? $remainingAmount - ($installmentAmount * ($numberOfInstallments - 1))
                : $installmentAmount;

            $this->db->insert('installment_schedule', [
                'plan_id' => $planId,
                'installment_number' => $i,
                'due_date' => self::monthsLater($startDate, $i),
                'amount' => $amount,
                'status' => 'pending'
            ]);
        }

        return $installmentAmount;
    }

    /**
     * One active-OR-pending plan per case. Deliberately separate from
     * getPlanByCase() (below), which stays 'active'-only: callers of
     * getPlanByCase() want the currently-in-force plan for display/balance
     * purposes, where a pending proposal must NOT show up (Step 3 of the
     * spec — a pending plan counts in no balance/debt figure anywhere).
     * This uniqueness guard is the one place a pending plan DOES need to be
     * seen, so a second proposal/plan can't be created out from under it.
     */
    private function hasBlockingPlan($caseId) {
        return (bool) $this->db->fetch(
            "SELECT id FROM installment_plans WHERE case_id = :case_id AND status IN ('active', 'pending')",
            ['case_id' => $caseId]
        );
    }

    /**
     * Doctor path: propose an installment plan. Pending until an
     * accountant/admin activates it via activatePlan() — no schedule is
     * built and no money moves yet; proposed_down_payment is a STORED
     * INTENT only, not the real down_payment column (kept at 0 until
     * activation books it).
     */
    public function proposePlan(array $data, int $doctorUserId): int {
        $totalAmount = max(0, (float) ($data['total_amount'] ?? 0));
        $proposedDownPayment = max(0, min((float) ($data['down_payment'] ?? 0), $totalAmount));
        $numberOfInstallments = max(1, (int) ($data['number_of_installments'] ?? 1));

        if ($totalAmount <= 0) {
            throw new InvalidArgumentException('کۆی پلانی قیست دەبێت گەورەتر بێت لە سفر');
        }
        if ($this->hasBlockingPlan($data['case_id'])) {
            throw new Exception('ئەم کەیسە پێشتر پلانی قیستی چالاک یان چاوەڕوانی هەیە');
        }

        $planData = [
            'case_id' => $data['case_id'],
            'invoice_id' => !empty($data['invoice_id']) ? (int) $data['invoice_id'] : null,
            'total_amount' => $totalAmount,
            'down_payment' => 0, // real down payment is 0 until activation books it
            'proposed_down_payment' => $proposedDownPayment,
            'remaining_amount' => $totalAmount, // no money moved yet — full total is still owed
            'number_of_installments' => $numberOfInstallments,
            'installment_amount' => 0, // no schedule yet
            'start_date' => $data['start_date'],
            'status' => 'pending',
            'notes' => $data['notes'] ?? null,
            'created_by' => $doctorUserId,
        ];

        $planId = (int) $this->db->insert('installment_plans', $planData);

        AuditLog::log('installment_plan_proposed', 'installment_plans', $planId, null, $planData, $doctorUserId);

        // Notify admins + accountants a proposal is waiting (fail-soft).
        try {
            require_once __DIR__ . '/Notification.php';
            $ctx = $this->db->fetch(
                "SELECT p.full_name AS patient_name
                 FROM cases c
                 LEFT JOIN patient_folders pf ON c.folder_id = pf.id
                 LEFT JOIN patients p ON pf.patient_id = p.id
                 WHERE c.id = :id",
                ['id' => (int) $data['case_id']]
            );
            (new Notification())->notifyInstallmentPlan(
                $data['case_id'],
                $ctx['patient_name'] ?? '',
                $totalAmount,
                $numberOfInstallments,
                $doctorUserId
            );
        } catch (Exception $e) {
            error_log('Installment::proposePlan notify failed: ' . $e->getMessage());
        }

        return $planId;
    }

    /**
     * Accountant/admin path: activate a pending plan, optionally editing its
     * terms first. Builds the schedule and books the down payment here —
     * this is the ONLY place a proposed plan's money/schedule become real.
     * Optimistic guard on status='pending'; throws (does not return a
     * ['success'=>false] array) so a caller's assumptions about a plan
     * having activated are never silently wrong.
     *
     * @param array $edits whitelist: total_amount, number_of_installments,
     *              start_date, down_payment. installment_amount is always
     *              recomputed (createPlan's formula) so the stored value
     *              never drifts from the schedule buildSchedule() writes.
     */
    public function activatePlan(int $planId, array $edits, ?int $accountantUserId): array {
        $this->db->beginTransaction();
        try {
            $plan = $this->db->fetch("SELECT * FROM installment_plans WHERE id = ? FOR UPDATE", [$planId]);
            if (!$plan || $plan['status'] !== 'pending') {
                throw new Exception('تەنها پلانی چاوەڕوان دەگۆڕدرێت');
            }

            $totalAmount = array_key_exists('total_amount', $edits)
                ? max(0, (float) $edits['total_amount'])
                : (float) $plan['total_amount'];
            $numberOfInstallments = array_key_exists('number_of_installments', $edits)
                ? max(1, (int) $edits['number_of_installments'])
                : (int) $plan['number_of_installments'];
            $startDate = $edits['start_date'] ?? $plan['start_date'];
            $downPayment = array_key_exists('down_payment', $edits)
                ? max(0, min((float) $edits['down_payment'], $totalAmount))
                : max(0, min((float) $plan['proposed_down_payment'], $totalAmount));

            if ($totalAmount <= 0) {
                throw new InvalidArgumentException('کۆی پلانی قیست دەبێت گەورەتر بێت لە سفر');
            }

            // Money may have come in while the proposal waited. Terms nobody touched
            // are lined up with the debt; terms the accountant typed are checked.
            $invoiceId = !empty($plan['invoice_id']) ? (int)$plan['invoice_id'] : 0;
            $untouched = abs($totalAmount - (float)$plan['total_amount']) < 0.01
                && abs($downPayment - min((float)$plan['proposed_down_payment'], (float)$plan['total_amount'])) < 0.01;
            [$totalAmount, $downPayment, $bookDown] = $this->fitTerms((int)$plan['case_id'], $invoiceId, $totalAmount, $downPayment, $untouched);

            // Same ceil-then-floor-fallback formula as createPlan(); the loop
            // in buildSchedule() below recomputes the identical value.
            $remainingAmount = max(0, $totalAmount - $downPayment);
            $installmentAmount = ceil($remainingAmount / $numberOfInstallments);
            if ($remainingAmount - ($installmentAmount * ($numberOfInstallments - 1)) < 0) {
                $installmentAmount = floor($remainingAmount / $numberOfInstallments);
            }

            $updateData = [
                'status' => 'active',
                'total_amount' => $totalAmount,
                'down_payment' => $downPayment,
                'remaining_amount' => $remainingAmount,
                'number_of_installments' => $numberOfInstallments,
                'installment_amount' => $installmentAmount,
                'start_date' => $startDate,
                'approved_by' => $accountantUserId,
                'approved_at' => date('Y-m-d H:i:s'),
            ];
            $stmt = $this->db->update('installment_plans', $updateData, 'id = :id AND status = :expected', [
                'id' => $planId, 'expected' => 'pending'
            ]);
            if ($stmt->rowCount() !== 1) {
                throw new Exception('پلانەکە پێشتر گۆڕدراوە. تکایە دووبارە هەوڵ بدەرەوە');
            }

            $this->buildSchedule($planId, $totalAmount, $downPayment, $numberOfInstallments, $startDate);

            // A down payment the receipt already holds is not paid a second time (fitTerms).
            if ($bookDown) {
                require_once __DIR__ . '/Payment.php';
                $payment = new Payment();
                $downResult = $payment->directPayment([
                    'case_id' => $plan['case_id'],
                    'invoice_id' => !empty($plan['invoice_id']) ? (int) $plan['invoice_id'] : null,
                    'payment_type' => PAYMENT_INSTALLMENT,
                    'amount' => $downPayment,
                    'payment_method' => 'cash',
                    'notes' => self::DOWN_NOTE
                ], $accountantUserId);
                if (empty($downResult['success'])) {
                    throw new Exception('تۆمارکردنی پێشەکی سەرنەکەوت: ' . ($downResult['message'] ?? ''));
                }
            }

            $this->syncPlan($planId);
            AuditLog::log('installment_plan_activated', 'installment_plans', $planId, $plan, $updateData, $accountantUserId);

            $this->db->commit();
        } catch (Exception $e) {
            $this->db->rollback();
            throw $e;
        }

        // Notify the proposing doctor of the decision (fail-soft, outside the transaction).
        try {
            require_once __DIR__ . '/Notification.php';
            (new Notification())->notifyInstallmentDecision(
                $planId,
                'activated',
                (int) $plan['created_by']
            );
        } catch (Exception $e) {
            error_log('Installment::activatePlan notify failed: ' . $e->getMessage());
        }

        return $this->getPlanById($planId);
    }

    /**
     * READ-ONLY limits editApprovedPlan() enforces, so the Approval Center's
     * «تەعدیل» form can say them up front: the lowest total the plan may be
     * set to (what is already paid on it), and the highest down payment —
     * null when the down payment is a separate receipt and cannot change.
     */
    public function approvedEditLimits(int $planId): array {
        $plan = $this->getPlanById($planId);
        if (!$plan) {
            return ['paid_so_far' => 0.0, 'down_payment_max' => null];
        }
        $collected = $this->position($plan)['money'];
        $invoiceId = !empty($plan['invoice_id']) ? (int)$plan['invoice_id'] : 0;
        $bundled = $this->bundledInvoiceReceived($invoiceId);
        return [
            'paid_so_far'      => round((float)$plan['down_payment'] + $collected, 2),
            'collected'        => round($collected, 2),
            'down_payment_max' => ($invoiceId && $bundled > 0.009) ? round($bundled, 2) : null,
        ];
    }

    /**
     * Correct the terms of an APPROVED plan (active or completed) in place.
     * It stays approved: status, approved_by and approved_at are never
     * written, so it keeps its place and date in the Approval Center's
     * پەسەندکراو list. Same fields activatePlan() accepts — total, down
     * payment, number of instalments, start date.
     *
     * The schedule is rebuilt from the new terms, and NO money moves: every
     * paid/remaining figure on it is derived from the plan's collections
     * (installment_payments → approved receipts), which are left exactly as
     * they are and re-applied to the new rows by recomputePlan().
     *
     * Guards:
     *   - the new total may not fall below what is already paid on the plan
     *     (down payment + collections);
     *   - the down payment may only change when it is part of the invoice's
     *     chair-side received figure (and stays within it); one booked as its
     *     own receipt is money on record and is refused here.
     *
     * Gated on Settings::allowEditApprovedInvoice(); throws like
     * activatePlan() so a caller never mistakes a refusal for success.
     */
    public function editApprovedPlan(int $planId, array $edits, int $actorUserId): array {
        require_once __DIR__ . '/Settings.php';
        if (!Settings::allowEditApprovedInvoice()) {
            throw new RuntimeException('دەستکاریکردنی تۆماری پەسەندکراو ناچالاکە — لە ڕێکخستنەکان چالاکی بکە');
        }
        $this->db->beginTransaction();
        try {
            $plan = $this->db->fetch("SELECT * FROM installment_plans WHERE id = ? FOR UPDATE", [$planId]);
            if (!$plan || !in_array($plan['status'], ['active', 'completed'], true)) {
                throw new RuntimeException('تەنها پلانی چالاک یان تەواوبوو بەم شێوەیە دەگۆڕدرێت');
            }

            $total = array_key_exists('total_amount', $edits)
                ? round(max(0, (float)$edits['total_amount']), 2)
                : round((float)$plan['total_amount'], 2);
            $count = array_key_exists('number_of_installments', $edits)
                ? (int)$edits['number_of_installments']
                : (int)$plan['number_of_installments'];
            $start = array_key_exists('start_date', $edits) ? (string)$edits['start_date'] : (string)$plan['start_date'];
            $down = array_key_exists('down_payment', $edits)
                ? round(max(0, (float)$edits['down_payment']), 2)
                : round((float)$plan['down_payment'], 2);

            if ($total <= 0) {
                throw new InvalidArgumentException('کۆی پلانی قیست دەبێت گەورەتر بێت لە سفر');
            }
            if ($count < 1 || $count > 120) {
                throw new InvalidArgumentException('ژمارەی قیست دەبێت لە نێوان ١ و ١٢٠ بێت');
            }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) || strtotime($start) === false) {
                throw new InvalidArgumentException('بەرواری دەستپێک نادروستە');
            }
            if ($down > $total + 0.009) {
                throw new InvalidArgumentException('پارەی پێشەکی ناتوانێت لە کۆی پلان زیاتر بێت');
            }

            if (abs($down - (float)$plan['down_payment']) > 0.009) {
                $invoiceId = !empty($plan['invoice_id']) ? (int)$plan['invoice_id'] : 0;
                $bundled = $this->bundledInvoiceReceived($invoiceId);
                if (!$invoiceId || $bundled <= 0.009) {
                    throw new RuntimeException('پارەی پێشەکی ئەم پلانە بە قەبزێکی جیا وەرگیراوە — لێرە ناگۆڕدرێت');
                }
                if ($down > $bundled + 0.009) {
                    throw new InvalidArgumentException('پارەی پێشەکی ناتوانێت لە بڕی وەرگیراوی ناو وەسڵ زیاتر بێت (' . number_format($bundled) . ')');
                }
            }

            $pos = $this->position($plan);
            $collected = $pos['money'];
            // The new terms may not put more on instalments than the receipt is still owed.
            $after = $total - $down - $collected;
            if ($pos['owed'] !== null && $after > $pos['owed']['due'] + 0.009 && $after > $pos['left'] + $pos['waived'] + 0.009) {
                throw new InvalidArgumentException('قەرزی ماوە تەنها ' . number_format($pos['owed']['due']) . 'ـە — کۆی پلان ناتوانێت لە '
                    . number_format($down + $collected + $pos['owed']['due']) . ' زیاتر بێت');
            }
            if ($down + $collected > $total + 0.009) {
                throw new InvalidArgumentException('کۆی نوێی پلان لە پارەی دراو کەمترە (' . number_format($down + $collected) . ')');
            }

            // Same ceil-then-floor formula as activatePlan()/buildSchedule().
            $remaining = max(0, $total - $down);
            $per = ceil($remaining / $count);
            if ($remaining - ($per * ($count - 1)) < 0) {
                $per = floor($remaining / $count);
            }

            $changes = [
                'total_amount'           => $total,
                'down_payment'           => $down,
                'remaining_amount'       => $remaining,
                'number_of_installments' => $count,
                'installment_amount'     => $per,
                'start_date'             => $start,
            ];
            $moved = false;
            foreach ($changes as $k => $v) {
                $old = $plan[$k] ?? null;
                $same = (is_numeric($old) && is_numeric($v)) ? abs((float)$old - (float)$v) < 0.005 : (string)$old === (string)$v;
                if (!$same) { $moved = true; break; }
            }
            if (!$moved) {
                $this->db->rollback();
                return $this->getPlanById($planId);
            }

            // buildSchedule() appends, so the old rows go first. Their paid
            // figures were derived, never money: recomputePlan() re-derives
            // them on the new rows from the untouched collections.
            $this->db->delete('installment_schedule', 'plan_id = :plan', ['plan' => $planId]);
            $this->db->update('installment_plans', $changes, 'id = :id', ['id' => $planId]);
            $this->buildSchedule($planId, $total, $down, $count, $start);
            AuditLog::logChange('installment_plan_approved_edited', 'installment_plans', $planId, $plan, $changes, $actorUserId);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
        $this->recomputePlan($planId);
        return $this->getPlanById($planId);
    }

    /**
     * Accountant/admin path: reject a pending plan. Reason is server-enforced
     * non-empty. Optimistic guard on status='pending'; throws on any failure.
     */
    public function rejectPlan(int $planId, string $reason, int $userId): bool {
        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException('هۆکاری ڕەتکردنەوە پێویستە');
        }

        $this->db->beginTransaction();
        try {
            $plan = $this->db->fetch("SELECT * FROM installment_plans WHERE id = ? FOR UPDATE", [$planId]);
            if (!$plan || $plan['status'] !== 'pending') {
                throw new Exception('تەنها پلانی چاوەڕوان دەگۆڕدرێت');
            }

            $changes = [
                'status' => 'rejected',
                'reject_reason' => $reason,
            ];
            $stmt = $this->db->update('installment_plans', $changes, 'id = :id AND status = :expected', [
                'id' => $planId, 'expected' => 'pending'
            ]);
            if ($stmt->rowCount() !== 1) {
                throw new Exception('پلانەکە پێشتر گۆڕدراوە. تکایە دووبارە هەوڵ بدەرەوە');
            }

            AuditLog::log('installment_plan_rejected', 'installment_plans', $planId, $plan, $changes, $userId);
            $this->db->commit();
        } catch (Exception $e) {
            $this->db->rollback();
            throw $e;
        }

        // Notify the proposing doctor of the decision (fail-soft, outside the transaction).
        try {
            require_once __DIR__ . '/Notification.php';
            (new Notification())->notifyInstallmentDecision(
                $planId,
                'rejected',
                (int) $plan['created_by'],
                $reason
            );
        } catch (Exception $e) {
            error_log('Installment::rejectPlan notify failed: ' . $e->getMessage());
        }

        return true;
    }

    /**
     * Get plan by ID
     */
    public function getPlanById($id) {
        $sql = "SELECT ip.*, c.case_number, p.full_name as patient_name, p.phone as patient_phone
                FROM installment_plans ip
                LEFT JOIN cases c ON ip.case_id = c.id
                LEFT JOIN patient_folders pf ON c.folder_id = pf.id
                LEFT JOIN patients p ON pf.patient_id = p.id
                WHERE ip.id = :id";
        return $this->db->fetch($sql, ['id' => $id]);
    }

    /**
     * Get plan by case. Step 3: 'active'-only by design — a pending
     * proposal must not surface as "the" plan for balance/display callers
     * (cases/view.php, accountant/report-detail.php, Payment::approve).
     * The uniqueness guard that DOES need to see pending plans uses the
     * separate hasBlockingPlan() above, not this method.
     */
    public function getPlanByCase($caseId) {
        $sql = "SELECT * FROM installment_plans WHERE case_id = :case_id AND status = 'active'";
        return $this->db->fetch($sql, ['case_id' => $caseId]);
    }

    /**
     * Get schedule for plan
     */
    public function getSchedule($planId) {
        $sql = "SELECT is2.*, pay.payment_number, pay.payment_date
                FROM installment_schedule is2
                LEFT JOIN payments pay ON is2.payment_id = pay.id
                WHERE is2.plan_id = :plan_id
                ORDER BY is2.installment_number";
        return $this->db->fetchAll($sql, ['plan_id' => $planId]);
    }

    /**
     * Pay installment (legacy schedule-row entry point). Step 4: unified onto
     * installment_payments — delegates to makeFlexiblePayment() instead of
     * writing installment_schedule.paid_amount directly, so this path and the
     * flexible-payment path share one accounting trail. Callers
     * (installments.php, cases/view.php) only ever read $result['success'] /
     * $result['message'], which makeFlexiblePayment() still returns.
     */
    public function payInstallment($scheduleId, $amount, $userId, $method = 'cash', $notes = '') {
        $schedule = $this->getScheduleById($scheduleId);
        if (!$schedule) {
            return ['success' => false, 'message' => 'قیست نەدۆزرایەوە'];
        }
        $notes = trim((string)$notes);
        return $this->makeFlexiblePayment($schedule['plan_id'], [
            'amount' => $amount,
            'payment_method' => $method,
            'notes' => 'قیستی ژمارە ' . $schedule['installment_number'] . ($notes !== '' ? ' - ' . $notes : '')
        ], $userId);
    }

    /**
     * Get schedule by ID
     */
    public function getScheduleById($id) {
        $sql = "SELECT * FROM installment_schedule WHERE id = :id";
        return $this->db->fetch($sql, ['id' => $id]);
    }

    /** The rows both lists below are made of: a running plan's instalments with something left. */
    private function dueRows(string $when, array $params, $doctorId): array {
        $due = self::rowDueSql('is2');
        $sql = "SELECT is2.*, {$due} AS due_left, ip.case_id, c.case_number, p.id AS patient_id,
                p.full_name as patient_name, p.phone as patient_phone, p.patient_code,
                u.full_name as doctor_name, pf.doctor_id
                FROM installment_schedule is2
                INNER JOIN installment_plans ip ON is2.plan_id = ip.id AND ip.status = 'active'
                LEFT JOIN cases c ON ip.case_id = c.id
                LEFT JOIN patient_folders pf ON c.folder_id = pf.id
                LEFT JOIN patients p ON pf.patient_id = p.id
                LEFT JOIN users u ON pf.doctor_id = u.id
                WHERE {$due} > 0.009 AND {$when}";
        if ($doctorId) {
            $sql .= " AND pf.doctor_id = :doctor_id";
            $params['doctor_id'] = $doctorId;
        }
        return $this->db->fetchAll($sql . " ORDER BY is2.due_date, is2.id", $params);
    }

    /**
     * Get overdue installments: every one whose day passed with something left,
     * whether its status says pending, partial or overdue. `due_left` is what is
     * still to pay on it.
     * @param int|null $doctorId Filter by doctor (null = all doctors for admin)
     */
    public function getOverdue($doctorId = null) {
        return $this->dueRows('is2.due_date < CURDATE()', [], $doctorId);
    }

    /**
     * Get upcoming installments (with something left on them; see due_left)
     * @param int $days Number of days to look ahead
     * @param int|null $doctorId Filter by doctor (null = all doctors for admin)
     */
    public function getUpcoming($days = 7, $doctorId = null) {
        return $this->dueRows('is2.due_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL :days DAY)', ['days' => (int)$days], $doctorId);
    }

    /**
     * Update overdue status (run daily via cron)
     */
    public function updateOverdueStatus() {
        $sql = "UPDATE installment_schedule isch
                JOIN installment_plans ip ON ip.id = isch.plan_id AND ip.status = 'active'
                SET isch.status = 'overdue'
                WHERE isch.status = 'pending' AND isch.due_date < CURDATE() AND " . self::rowDueSql('isch') . " > 0.009";
        return $this->db->query($sql);
    }

    /**
     * Get all active plans
     * Step 3: already status='active'-only — pending plans are naturally excluded.
     * @param int $page Page number
     * @param int $limit Items per page
     * @param int|null $doctorId Filter by doctor (null = all doctors for admin)
     */
    public function getActivePlans($page = 1, $limit = ITEMS_PER_PAGE, $doctorId = null) {
        $offset = ($page - 1) * $limit;
        $sql = "SELECT ip.*, c.case_number, p.full_name as patient_name, p.phone as patient_phone, p.patient_code,
                u.full_name as doctor_name, pf.doctor_id, p.id AS patient_id,
                (SELECT COUNT(*) FROM installment_schedule is2 WHERE is2.plan_id = ip.id AND is2.status = 'paid') as paid_count,
                (SELECT SUM(paid_amount) FROM installment_schedule is2 WHERE is2.plan_id = ip.id) as total_paid,
                (SELECT SUM(" . self::rowDueSql('is2') . ") FROM installment_schedule is2 WHERE is2.plan_id = ip.id) as total_left,
                (SELECT SUM(is2.waived_amount) FROM installment_schedule is2 WHERE is2.plan_id = ip.id) as total_waived,
                (SELECT MIN(is2.due_date) FROM installment_schedule is2 WHERE is2.plan_id = ip.id AND " . self::rowDueSql('is2') . " > 0.009) as next_due
                FROM installment_plans ip
                LEFT JOIN cases c ON ip.case_id = c.id
                LEFT JOIN patient_folders pf ON c.folder_id = pf.id
                LEFT JOIN patients p ON pf.patient_id = p.id
                LEFT JOIN users u ON pf.doctor_id = u.id
                WHERE ip.status = 'active'";

        $params = [];
        if ($doctorId) {
            $sql .= " AND pf.doctor_id = :doctor_id";
            $params['doctor_id'] = $doctorId;
        }

        $sql .= " ORDER BY ip.created_at DESC LIMIT {$limit} OFFSET {$offset}";
        return $this->db->fetchAll($sql, $params);
    }

    /**
     * The rows of one tab of the installments page ('' = running plans, 'pending',
     * 'overdue', 'this_week', 'upcoming'), narrowed by a name, phone, patient code
     * or case number.
     */
    public function listFor(string $status, string $search = '', $doctorId = null): array {
        switch ($status) {
            case 'pending':   $rows = $this->getPendingPlans($doctorId); break;
            case 'overdue':   $rows = $this->getOverdue($doctorId); break;
            case 'this_week': $rows = $this->getUpcoming(7, $doctorId); break;
            case 'upcoming':  $rows = $this->getUpcoming(30, $doctorId); break;
            default:          $rows = $this->getActivePlans(1, 100000, $doctorId);
        }
        // Digits typed on a Kurdish keyboard find the same phone.
        $needle = strtr(trim($search), ['٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']);
        if ($needle === '') {
            return $rows;
        }
        return array_values(array_filter($rows, function ($row) use ($needle) {
            foreach (['patient_name', 'patient_phone', 'patient_code', 'case_number'] as $key) {
                if (mb_stripos((string)($row[$key] ?? ''), $needle) !== false) {
                    return true;
                }
            }
            return false;
        }));
    }

    /**
     * Plans a doctor sent that the accountant has not approved yet, oldest first,
     * each with the terms that agree with today's debt ('suggested', see
     * suggestTerms()). Read-only.
     */
    public function getPendingPlans($doctorId = null): array {
        $sql = "SELECT ip.*, c.case_number, p.id AS patient_id, p.full_name AS patient_name, p.phone AS patient_phone, p.patient_code,
                       u.full_name AS doctor_name, pf.doctor_id
                FROM installment_plans ip
                JOIN cases c ON c.id = ip.case_id
                JOIN patient_folders pf ON pf.id = c.folder_id
                JOIN patients p ON p.id = pf.patient_id
                LEFT JOIN users u ON u.id = pf.doctor_id
                WHERE ip.status = 'pending'" . ($doctorId ? ' AND pf.doctor_id = ' . (int)$doctorId : '') . "
                ORDER BY ip.created_at, ip.id";
        $plans = $this->db->fetchAll($sql);
        foreach ($plans as &$plan) {
            $plan['suggested'] = $this->suggestTerms((int)$plan['id']);
        }
        return $plans;
    }

    /**
     * Cancel plan
     */
    public function cancelPlan($planId, $reason = '') {
        try {
            $this->db->update('installment_plans', [
                'status' => 'cancelled',
                'notes' => $reason
            ], 'id = :id', ['id' => $planId]);
            return ['success' => true];
        } catch (Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    // ======================================
    // FLEXIBLE INSTALLMENT PAYMENT METHODS
    // ======================================

    /**
     * Make a flexible payment toward an installment plan
     * Payment is not tied to a specific schedule row
     *
     * @param int $planId Plan ID
     * @param array $data Payment data (amount, payment_method, notes)
     * @param int $userId User making the payment
     * @return array Result with success status
     */
    public function makeFlexiblePayment($planId, $data, $userId) {
        try {
            $this->db->beginTransaction();

            $plan = $this->getPlanById($planId);
            if (!$plan) {
                throw new Exception('پلانی قیست نەدۆزرایەوە');
            }

            if ($plan['status'] !== 'active') {
                throw new Exception('ئەم پلانە چالاک نییە');
            }

            $amount = floatval($data['amount']);
            if ($amount <= 0) {
                throw new Exception('بڕی پارە دەبێت گەورەتر بێت لە سفر');
            }
            // More than the plan has left is not instalment money: it would become a
            // balance nobody sees in the day's cash.
            $left = $this->position($plan)['left'];
            if ($amount > $left + 0.009) {
                throw new Exception('لەم پلانەدا تەنها ' . number_format($left) . ' ماوە. ئەگەر نەخۆشەکە زیاتری دا، زیادەکە بە «ئامانەت» وەربگرە');
            }

            // Record the money in the main payments table (auto-approved:
            // this direct path is used by admin/accountant collection only).
            require_once __DIR__ . '/Payment.php';
            $payment = new Payment();
            $payResult = $payment->directPayment([
                'case_id' => $plan['case_id'],
                'invoice_id' => !empty($plan['invoice_id']) ? (int)$plan['invoice_id'] : null,
                'payment_type' => PAYMENT_INSTALLMENT,
                'amount' => $amount,
                'payment_method' => $data['payment_method'] ?? 'cash',
                'notes' => $data['notes'] ?? 'پارەدانی قیست'
            ], $userId);
            if (empty($payResult['success'])) {
                throw new Exception($payResult['message'] ?? 'تۆمارکردنی پارەدان سەرنەکەوت');
            }

            // Apply to the plan schedule (installment_payments + schedule + completion)
            $paymentId = $this->applyFlexibleToPlan($planId, $amount, $data['payment_method'] ?? 'cash', $data['notes'] ?? 'پارەدانی قیست', $userId);

            // Keep the legacy installment row as schedule metadata, but link it
            // to the one canonical payment receipt used by the ledger.
            $this->db->update('installment_payments', [
                'payment_id' => (int)$payResult['payment_id']
            ], 'id = :id', ['id' => (int)$paymentId]);
            $installmentPaymentId = (int)$paymentId;
            $paymentId = (int)$payResult['payment_id'];
            $this->syncPlan((int)$planId);

            $this->db->commit();

            return [
                'success' => true,
                'payment_id' => $paymentId,
                'installment_payment_id' => $installmentPaymentId,
                'message' => 'پارەدان بە سەرکەوتوویی تۆمارکرا'
            ];

        } catch (Exception $e) {
            $this->db->rollback();
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Apply an installment payment amount to the plan's own bookkeeping
     * (installment_payments row + plan totals + schedule statuses + completion).
     *
     * This is deliberately SEPARATE from creating the payments-table row, so it
     * can be called two ways:
     *   1. makeFlexiblePayment() — direct collection (admin/accountant).
     *   2. Payment::approve() — when the accountant confirms a doctor's PENDING
     *      installment request, the plan allocation is deferred to approval.
     * Only this step touches the schedule, so a pending (unconfirmed) request
     * never moves the installment schedule.
     */
    public function applyFlexibleToPlan($planId, $amount, $method, $notes, $userId, $canonicalPaymentId = null) {
        $method = in_array($method, ['cash', 'card', 'transfer', 'other'], true)
            || ($method === 'advance' && $canonicalPaymentId) ? $method : 'cash';
        $ipId = $this->db->insert('installment_payments', [
            'plan_id' => $planId,
            'payment_id' => $canonicalPaymentId ? (int)$canonicalPaymentId : null,
            'amount' => $amount,
            'payment_method' => $method,
            'paid_at' => date('Y-m-d H:i:s'),
            'received_by' => $userId,
            'notes' => $notes
        ]);
        $this->syncPlan((int)$planId);
        return $ipId;
    }

    /**
     * Doctor path: file a flexible installment payment as a PENDING request that
     * the accountant must approve (same flow as a regular payment). Creates only
     * the pending payments-table row — the plan schedule is untouched until the
     * accountant confirms it (see Payment::approve → applyFlexibleToPlan).
     */
    public function requestFlexiblePayment($planId, $data, $userId) {
        $plan = $this->getPlanById($planId);
        if (!$plan) {
            return ['success' => false, 'message' => 'پلانی قیست نەدۆزرایەوە'];
        }
        if ($plan['status'] !== 'active') {
            return ['success' => false, 'message' => 'ئەم پلانە چالاک نییە'];
        }
        $amount = floatval($data['amount']);
        if ($amount <= 0) {
            return ['success' => false, 'message' => 'بڕی پارە دەبێت گەورەتر بێت لە سفر'];
        }

        // Cap at the plan's remaining balance minus any installment requests
        // already pending on this case, so stacked requests can't over-collect
        // the plan when the accountant approves them.
        $summary = $this->getPlanSummary($planId);
        $planRemaining = (float)($summary['remaining_balance'] ?? 0);
        $pendingReq = (float)($this->db->fetch(
            "SELECT COALESCE(SUM(amount), 0) AS t FROM payments
             WHERE case_id = :cid AND status = 'pending' AND payment_type = :ptype",
            ['cid' => $plan['case_id'], 'ptype' => PAYMENT_INSTALLMENT]
        )['t'] ?? 0);
        $available = max(0, $planRemaining - $pendingReq);
        if ($amount > $available + 0.01) {
            if ($available <= 0.01) {
                return ['success' => false, 'message' => 'ئەم پلانە باڵانسی کراوەی نییە یان داواکاری چاوەڕوانی هەیە'];
            }
            return ['success' => false, 'message' => 'بڕی داواکراو زۆرترە لە ماوەی پلان (' . number_format($available) . ')'];
        }

        require_once __DIR__ . '/Payment.php';
        $payment = new Payment();
        return $payment->createRequest([
            'case_id' => $plan['case_id'],
            'invoice_id' => !empty($plan['invoice_id']) ? (int)$plan['invoice_id'] : null,
            'payment_type' => PAYMENT_INSTALLMENT,
            'amount' => $amount,
            'payment_method' => $data['payment_method'] ?? 'cash',
            'notes' => ($data['notes'] ?? '') !== '' ? $data['notes'] : 'داواکاری پارەدانی قیست',
            'received_by' => $userId
        ]);
    }

    /**
     * Get all payments for a plan
     */
    public function getPlanPayments($planId) {
        $sql = "SELECT ip.*, u.full_name as received_by_name,
                       p.payment_number, p.status AS payment_status, p.reversed_at
                FROM installment_payments ip
                LEFT JOIN users u ON ip.received_by = u.id
                LEFT JOIN payments p ON p.id = ip.payment_id
                WHERE ip.plan_id = :plan_id
                ORDER BY ip.paid_at DESC";
        return $this->db->fetchAll($sql, ['plan_id' => $planId]);
    }

    /**
     * Get payment summary for a plan (dynamic calculation)
     */
    public function getPlanSummary($planId) {
        $plan = $this->getPlanById($planId);
        if (!$plan) {
            return null;
        }

        $pos = $this->position($plan);
        $totalPaidFromPayments = $pos['money'];
        $totalPaid = $plan['down_payment'] + $totalPaidFromPayments; // includes the down payment
        $remainingBalance = $pos['left'];
        $creditBalance = $pos['credit'];
        $schedule = $this->layout($plan, $pos);

        // Calculate overdue amount
        $overdueAmount = 0;
        $today = date('Y-m-d');
        foreach ($schedule as $sch) {
            if ($sch['due_date'] < $today && $sch['dynamic_remaining'] > 0) {
                $overdueAmount += $sch['dynamic_remaining'];
            }
        }

        return [
            'plan' => $plan,
            'total_amount' => $plan['total_amount'],
            'down_payment' => $plan['down_payment'],
            'total_paid' => $totalPaid,
            'total_paid_installments' => $totalPaidFromPayments,
            'remaining_balance' => $remainingBalance,
            'credit_balance' => $creditBalance,
            // Agreed once, but nobody has to pay it any more: a discount or a lower price.
            'waived_amount' => $pos['waived'],
            'overdue_amount' => $overdueAmount,
            'schedule' => $schedule,
            'is_completed' => $remainingBalance <= 0,
            'progress_percent' => $plan['total_amount'] > 0 ? max(0, min(100, round((1 - $remainingBalance / $plan['total_amount']) * 100, 1))) : 0
        ];
    }

    /**
     * Get schedule with dynamically calculated status
     * Payments are allocated to earliest due dates first (see layout())
     */
    public function getScheduleWithDynamicStatus($planId) {
        $plan = $this->getPlanById($planId);
        return $plan ? $this->layout($plan, $this->position($plan)) : [];
    }

    /**
     * Rebuild a plan's cached totals and schedule statuses after money on it
     * moved from OUTSIDE this class — a canonical receipt reversed elsewhere
     * (classes/ApprovalReversal.php), or a schedule entry removed.
     */
    public function recomputePlan($planId) {
        $plan = $this->getPlanById((int)$planId);
        if ($plan && !in_array($plan['status'], ['active', 'completed'], true)) {
            // Not running any more: only money that really went through it counts.
            $pos = $this->position($plan);
            $this->db->update('installment_plans', ['total_paid' => $pos['money'], 'credit_balance' => $pos['credit']],
                'id = :id', ['id' => (int)$planId]);
            return;
        }
        $this->syncPlan((int)$planId);
    }

    /**
     * Delete a payment (with recalculation)
     */
    public function deletePayment($paymentId, $userId) {
        try {
            $this->db->beginTransaction();

            // Get payment info
            $sql = "SELECT * FROM installment_payments WHERE id = :id";
            $payment = $this->db->fetch($sql, ['id' => $paymentId]);

            if (!$payment) {
                throw new Exception('پارەدان نەدۆزرایەوە');
            }

            $planId = $payment['plan_id'];

            // Accounting payments are never hard-deleted. Reverse the linked
            // canonical receipt; its allocations remain as immutable history
            // and stop counting because the receipt becomes refunded.
            if (empty($payment['payment_id'])) {
                throw new Exception('ئەم پارەدانە تۆماری کۆنە و قەبزی نییە، بۆیە ناسڕدرێتەوە');
            }
            require_once __DIR__ . '/Payment.php';
            $reversal = (new Payment())->refund(
                (int)$payment['payment_id'],
                'هەڵوەشاندنەوەی پارەدانی قیست',
                (int)$userId
            );
            if (empty($reversal['success'])) {
                throw new Exception($reversal['message'] ?? 'هەڵوەشاندنەوەی پارەدان سەرنەکەوت');
            }

            // Payment::refund() already lined the plan up (a finished one is open again).
            $this->syncPlan((int)$planId);

            $this->db->commit();
            return ['success' => true, 'message' => 'پارەدان سڕایەوە'];

        } catch (Exception $e) {
            $this->db->rollback();
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Update schedule dates (without losing payment data)
     */
    public function updateScheduleDates($planId, $newDates) {
        try {
            $this->db->beginTransaction();

            foreach ($newDates as $scheduleId => $newDate) {
                $this->db->update('installment_schedule', [
                    'due_date' => $newDate
                ], 'id = :id AND plan_id = :plan_id', [
                    'id' => $scheduleId,
                    'plan_id' => $planId
                ]);
            }

            // Recalculate statuses with new dates
            $this->syncPlan((int)$planId);

            $this->db->commit();
            return ['success' => true, 'message' => 'بەروارەکان نوێکرایەوە'];

        } catch (Exception $e) {
            $this->db->rollback();
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Skip a month and move remaining balance to next month
     * ڕاپەڕاندنی مانگ و گواستنەوەی ماوە بۆ مانگی داهاتوو
     *
     * @param int $scheduleId Current month schedule ID to skip
     * @return array Result
     */
    public function skipMonth($scheduleId) {
        try {
            $this->db->beginTransaction();

            // Get current schedule
            $current = $this->getScheduleById($scheduleId);
            if (!$current) {
                throw new Exception('قیست نەدۆزرایەوە');
            }

            $planId = $current['plan_id'];

            // Get the summary to find dynamic remaining for this installment
            $summary = $this->getPlanSummary($planId);
            $currentRemaining = 0;

            foreach ($summary['schedule'] as $sch) {
                if ($sch['id'] == $scheduleId) {
                    $currentRemaining = $sch['dynamic_remaining'];
                    break;
                }
            }

            if ($currentRemaining <= 0) {
                throw new Exception('ئەم قیستە تەواو دراوە، پێویست بە ڕاپەڕاندن نییە');
            }

            // Find next month schedule
            $sql = "SELECT * FROM installment_schedule
                    WHERE plan_id = :plan_id
                    AND installment_number > :num
                    ORDER BY installment_number ASC
                    LIMIT 1";
            $next = $this->db->fetch($sql, [
                'plan_id' => $planId,
                'num' => $current['installment_number']
            ]);

            if (!$next) {
                // No next month - extend the plan by adding a new month
                $lastSchedule = $this->db->fetch(
                    "SELECT * FROM installment_schedule WHERE plan_id = :plan_id ORDER BY installment_number DESC LIMIT 1",
                    ['plan_id' => $planId]
                );

                // Keep the plan's own day of the month (31 → 28 → 31), unless it was moved by hand.
                $start = $this->getPlanById($planId)['start_date'];
                $lastNo = (int)$lastSchedule['installment_number'];
                $newDueDate = self::monthsLater($start, $lastNo) === $lastSchedule['due_date']
                    ? self::monthsLater($start, $lastNo + 1)
                    : self::monthsLater($lastSchedule['due_date'], 1);

                $this->db->insert('installment_schedule', [
                    'plan_id' => $planId,
                    'installment_number' => $lastSchedule['installment_number'] + 1,
                    'due_date' => $newDueDate,
                    'amount' => $currentRemaining,
                    'status' => 'pending'
                ]);

                // Update plan's number of installments
                $plan = $this->getPlanById($planId);
                $this->db->update('installment_plans', [
                    'number_of_installments' => $plan['number_of_installments'] + 1
                ], 'id = :id', ['id' => $planId]);
            } else {
                // Add remaining to next month
                $newAmount = $next['amount'] + $currentRemaining;
                $this->db->update('installment_schedule', [
                    'amount' => $newAmount
                ], 'id = :id', ['id' => $next['id']]);
            }

            // Set current month's amount to what was covered (paid, or waived)
            $dynamicPaid = $current['amount'] - $currentRemaining;
            $this->db->update('installment_schedule', [
                'amount' => $dynamicPaid,
                'status' => $dynamicPaid > 0 ? 'paid' : 'skipped',
                'notes' => 'ڕاپەڕێندراو - ' . number_format($currentRemaining) . ' گوازرایەوە بۆ مانگی داهاتوو'
            ], 'id = :id', ['id' => $scheduleId]);

            // Recalculate statuses
            $this->syncPlan((int)$planId);

            $this->db->commit();

            return [
                'success' => true,
                'message' => number_format($currentRemaining) . ' گوازرایەوە بۆ مانگی داهاتوو',
                'moved_amount' => $currentRemaining
            ];

        } catch (Exception $e) {
            $this->db->rollback();
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Get installment statistics, of what is really left on the running plans.
     * A pending proposal contributes nothing until it is activated.
     * @param int|null $doctorId Only this doctor's patients (null = everybody)
     */
    public function getStatistics($doctorId = null) {
        $due = self::rowDueSql('is2');
        $doctor = $doctorId ? ' AND pf.doctor_id = ' . (int)$doctorId : '';
        $row = $this->db->fetch(
            "SELECT COUNT(DISTINCT ip.id) AS plans, COALESCE(SUM({$due}), 0) AS total_remaining,
                    COALESCE(SUM(CASE WHEN is2.due_date < CURDATE() THEN {$due} ELSE 0 END), 0) AS overdue,
                    COALESCE(SUM(CASE WHEN is2.due_date BETWEEN DATE_FORMAT(CURDATE(), '%Y-%m-01') AND LAST_DAY(CURDATE())
                                      THEN {$due} ELSE 0 END), 0) AS due_this_month
             FROM installment_plans ip
             JOIN cases c ON c.id = ip.case_id
             JOIN patient_folders pf ON pf.id = c.folder_id
             LEFT JOIN installment_schedule is2 ON is2.plan_id = ip.id
             WHERE ip.status = 'active'{$doctor}"
        );
        return [
            'active_plans' => (int)$row['plans'],
            'total_remaining' => (float)$row['total_remaining'],
            'overdue_amount' => (float)$row['overdue'],
            'due_this_month' => (float)$row['due_this_month'],
        ];
    }

    // autoAllocatePayment removed 2026-08-26: dead code (no callers).
}
