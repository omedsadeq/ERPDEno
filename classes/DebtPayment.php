<?php
/**
 * Flexible Debt Payment Distribution System
 *
 * This class handles distributing payments across patient debts
 * following oldest-first order (FIFO).
 *
 * Debts include:
 * - Cases (from patient folders)
 * - X-ray requests
 *
 * Payment distribution:
 * - Payments are allocated to items in chronological order
 * - Partial payments are supported
 * - Overpayments create patient credit
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Payment.php';
require_once __DIR__ . '/CaseManager.php';
require_once __DIR__ . '/XrayManager.php';
require_once __DIR__ . '/AccountingLedger.php';
require_once __DIR__ . '/PatientDebt.php';

class DebtPayment {
    private $db;
    private $ledger;

    public function __construct() {
        $this->db = Database::getInstance();
        $this->ledger = new AccountingLedger();
    }

    /**
     * What a patient can pay a debt on, oldest first: every case and X-ray with
     * something left. The amounts are PatientDebt's — `remaining` summed over
     * the items is case + ئێکسڕەی of the patient's debt, to the dinar.
     *
     * `payable` is how much of it can be taken now. It is lower than `remaining`
     * only while a discount request on the receipt still waits for a decision
     * (AccountingLedger holds that part back).
     *
     * $doctorId: only that doctor's own work.
     */
    public function getPatientDebtItems($patientId, ?int $doctorId = null) {
        $scope = $doctorId !== null ? ' AND pf.doctor_id = ' . (int)$doctorId : '';
        $items = $this->db->fetchAll(
            "SELECT c.id as item_id,
                    'case' as item_type,
                    c.case_number as item_number,
                    v.approved_amount as total_amount,
                    v.paid_amount,
                    v.total_discount as discount_amount,
                    v.balance as remaining,
                    pf.id as folder_id,
                    pf.folder_name,
                    CONCAT(pf.folder_name, ' - ', c.case_number) as item_name,
                    LEAST(pf.created_at, c.created_at) as sort_date,
                    c.created_at as item_date
             FROM v_case_financial_summary v
             INNER JOIN cases c ON c.id = v.case_id
             INNER JOIN patient_folders pf ON c.folder_id = pf.id
             WHERE pf.patient_id = :patient_id AND v.balance >= " . PatientDebt::SMALLEST . "{$scope}
             ORDER BY pf.created_at ASC, c.created_at ASC",
            ['patient_id' => $patientId]
        );
        foreach ($items as &$item) {
            $item['payable'] = min(
                (float)$item['remaining'],
                (float)$this->ledger->autoAllocate($item['item_id'], $item['remaining'], [], false, false)['allocated']
            );
        }
        unset($item);

        $scope = $doctorId !== null ? ' AND xr.requested_by = ' . (int)$doctorId : '';
        $left = XrayManager::remainingAmountSql('xr', 'pxd');
        $xrays = $this->db->fetchAll(
            "SELECT xr.id as item_id,
                    'xray' as item_type,
                    xr.request_number as item_number,
                    xr.final_amount as total_amount,
                    GREATEST(0, xr.final_amount - {$left}) as paid_amount,
                    COALESCE(xr.discount_amount, 0) as discount_amount,
                    {$left} as remaining,
                    {$left} as payable,
                    NULL as folder_id,
                    NULL as folder_name,
                    CONCAT('ئێکسڕەی - ', xr.request_number) as item_name,
                    xr.created_at as sort_date,
                    xr.created_at as item_date
             FROM xray_requests xr " . XrayManager::remainingAmountJoinSql('xr', 'pxd') . "
             WHERE xr.patient_id = :patient_id AND " . XrayManager::debtWhereSql('xr') . "{$scope}
             ORDER BY xr.created_at ASC",
            ['patient_id' => $patientId]
        );
        foreach ($xrays as $item) {
            if ((float)$item['remaining'] > 0) {
                $items[] = $item;
            }
        }

        // Oldest first
        usort($items, function($a, $b) {
            return strtotime($a['sort_date']) - strtotime($b['sort_date']);
        });

        return $items;
    }

    /**
     * How much money can be taken on this patient's debts now. Less than the
     * debt when part of it is قەرزی کۆن (it belongs to no receipt, so no payment
     * can be written on it) or waits for a discount decision.
     */
    public function payableTotal($patientId, ?int $doctorId = null) {
        return round(array_sum(array_map(
            static fn($item) => (float)$item['payable'],
            $this->getPatientDebtItems($patientId, $doctorId)
        )), 2);
    }

    /**
     * Preview payment distribution without actually making the payment
     * Useful for showing user how payment will be allocated
     */
    public function previewDistribution($patientId, $amount, ?int $doctorId = null) {
        $items = $this->getPatientDebtItems($patientId, $doctorId);
        $paidPool = floatval($amount);
        $allocations = [];
        $payable = 0;

        foreach ($items as $item) {
            $payable += (float)$item['payable'];
            $remaining = (float)$item['remaining'];
            $toPay = min($paidPool, (float)$item['payable']);
            $allocations[] = [
                'item' => $item,
                'allocated' => $toPay,
                'remaining_after' => $remaining - $toPay,
                'status' => $toPay <= 0 ? 'unpaid' : ($toPay >= $remaining - 0.009 ? 'fully_paid' : 'partial')
            ];
            $paidPool -= $toPay;
        }

        $debt = PatientDebt::of((int)$patientId, $doctorId);
        $credit = max(0, $paidPool);
        $allocated = $amount - $credit;

        return [
            'total_debt' => $debt['total'],
            'payable' => $payable,
            'payment_amount' => $amount,
            'total_allocated' => $allocated,
            'debt_after' => max(0, $debt['total'] - $allocated),
            'credit' => $credit,
            'allocations' => $allocations
        ];
    }

    /**
     * Distribute and apply payment to patient debts
     *
     * @param int $patientId Patient ID
     * @param float $amount Payment amount
     * @param string $paymentMethod Payment method (cash, card, transfer, other)
     * @param int $receivedBy User ID who received payment
     * @param string $notes Optional notes
     * @return array Result with success status and allocation details
     */
    public function distributePayment($patientId, $amount, $paymentMethod = 'cash', $receivedBy = null, $notes = '') {
        try {
            $this->db->beginTransaction();
            // One payment at a time for a patient: two people pressing «وەرگرتن»
            // together must not both see the same debt.
            $this->db->fetch('SELECT id FROM patients WHERE id = ? FOR UPDATE', [$patientId]);

            $items = $this->getPatientDebtItems($patientId);
            $paidPool = floatval($amount);
            $allocations = [];
            $payable = array_sum(array_column($items, 'payable'));

            if ($payable <= 0) {
                // No debt, entire amount goes to credit
                $this->addPatientCredit($patientId, $amount, $receivedBy, $notes);
                $this->db->commit();

                return [
                    'success' => true,
                    'message' => 'هیچ قەرزێک نەبوو، پارەکە زیادکرا بە باڵانسی نەخۆش',
                    'total_paid' => 0,
                    'credit' => $amount,
                    'allocations' => []
                ];
            }

            // Log the master payment
            $masterPaymentId = $this->logMasterPayment($patientId, $amount, $paymentMethod, $receivedBy, $notes);

            // Distribute payment to items
            foreach ($items as $item) {
                if ($paidPool <= 0) break;

                $remaining = floatval($item['remaining']);
                $toPay = min($paidPool, floatval($item['payable']));

                if ($toPay > 0) {
                    $paymentId = null;
                    // Apply payment based on item type
                    if ($item['item_type'] === 'case') {
                        $paymentId = $this->applyCasePayment(
                            $item['item_id'],
                            $toPay,
                            $paymentMethod,
                            $receivedBy,
                            "پارەدانی قەرز (دابەشکراو) - " . $notes,
                            $masterPaymentId
                        );
                    } else if ($item['item_type'] === 'xray') {
                        $this->applyXrayPayment(
                            $item['item_id'],
                            $toPay,
                            $receivedBy,
                            "پارەدانی قەرز (دابەشکراو) - " . $notes,
                            $masterPaymentId,
                            $paymentMethod
                        );
                    }

                    $allocations[] = [
                        'item_type' => $item['item_type'],
                        'item_id' => $item['item_id'],
                        'item_name' => $item['item_name'],
                        'amount' => $toPay,
                        'remaining_after' => $remaining - $toPay,
                        'payment_id' => $paymentId
                    ];

                    $paidPool -= $toPay;
                }
            }

            // Handle overpayment - add to patient credit
            $credit = 0;
            if ($paidPool > 0) {
                $credit = $paidPool;
                $this->addPatientCredit($patientId, $credit, $receivedBy, "زیادەی پارەدان - " . $notes);
            }

            // Update master payment with allocation details
            $this->updateMasterPaymentAllocations($masterPaymentId, $allocations, $credit);

            $this->db->commit();

            return [
                'success' => true,
                'message' => 'پارەدان بە سەرکەوتوویی تۆمارکرا',
                'master_payment_id' => $masterPaymentId,
                'total_paid' => $amount - $credit,
                'credit' => $credit,
                'allocations' => $allocations
            ];

        } catch (Exception $e) {
            $this->db->rollback();
            return [
                'success' => false,
                'message' => 'هەڵە: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Log master payment record
     */
    private function logMasterPayment($patientId, $amount, $paymentMethod, $receivedBy, $notes) {
        $data = [
            'patient_id' => $patientId,
            'amount' => $amount,
            'payment_method' => $paymentMethod,
            'received_by' => $receivedBy,
            'notes' => $notes,
            'payment_date' => date('Y-m-d H:i:s'),
            'created_at' => date('Y-m-d H:i:s')
        ];

        return $this->db->insert('patient_debt_payments', $data);
    }

    /**
     * Update master payment with allocation details
     */
    private function updateMasterPaymentAllocations($paymentId, $allocations, $credit) {
        $data = [
            'allocations' => json_encode($allocations, JSON_UNESCAPED_UNICODE),
            'credit_amount' => $credit
        ];

        $this->db->update('patient_debt_payments', $data, 'id = :id', ['id' => $paymentId]);
    }

    /**
     * Apply payment to a case
     *
     * Routed through Payment::directPayment so `payments` rows have exactly
     * one writer app-wide: it generates the payment_number/idempotency key,
     * writes FIFO payment_allocations via AccountingLedger, updates case
     * totals, syncs invoice statuses, and audits/notifies — all inside the
     * caller's existing transaction (Database nests via SAVEPOINT, see
     * distributePayment()).
     *
     * @return int The new payment id.
     */
    private function applyCasePayment($caseId, $amount, $paymentMethod, $receivedBy, $notes, $masterPaymentId = null) {
        // Get case details
        $case = $this->db->fetch("SELECT * FROM cases WHERE id = :id", ['id' => $caseId]);
        if (!$case) {
            throw new Exception("کەیس نەدۆزرایەوە");
        }

        // The receipts this money is for are named, oldest first and approved only:
        // a debt is on approved receipts, so paying it must not approve a receipt
        // the accountant has not looked at yet.
        $plan = $this->ledger->autoAllocate($caseId, $amount, [], false, false);
        if (empty($plan['success'])) {
            throw new Exception('لە کەیسی ' . $case['case_number'] . ' تەنها ' . number_format($plan['allocated'])
                . ' وەردەگیرێت، چونکە بەشەکەی تر چاوەڕوانی بڕیاری داشکاندنە');
        }

        $method = in_array($paymentMethod, ['cash', 'card', 'transfer', 'other'], true) ? $paymentMethod : 'other';
        $payment = new Payment();
        $result = $payment->directPayment([
            'case_id'        => $caseId,
            'amount'         => $amount,
            'payment_type'   => 'cash', // booked collection of existing debt
            'payment_method' => $method,
            'allocations'    => array_column($plan['allocations'], 'amount', 'invoice_id'),
            'notes'          => $notes,
            'received_by'    => $receivedBy,
        ], $receivedBy);

        if (empty($result['success'])) {
            throw new Exception($result['message'] ?? 'پارەدان سەرکەوتوو نەبوو');
        }

        return (int) $result['payment_id'];
    }

    /**
     * Apply payment to an X-ray request's debt.
     *
     * xray_requests.final_amount is never mutated after creation (single-writer
     * rule for financial totals). The collection is recorded against
     * patient_xray_debts / xray_debt_payments instead, and payment_status only
     * flips to 'paid' — via XrayManager::markDebtSettled — once the debt
     * reaches zero remaining.
     */
    private function applyXrayPayment($xrayId, $amount, $receivedBy, $notes, $masterPaymentId = null, $paymentMethod = 'cash') {
        // Get xray details
        $xray = $this->db->fetch("SELECT * FROM xray_requests WHERE id = :id", ['id' => $xrayId]);
        if (!$xray) {
            throw new Exception("داواکاری ئێکسڕەی نەدۆزرایەوە");
        }

        $finalAmount = floatval($xray['final_amount']);

        // Ensure a debt record exists for this request (mirrors
        // XrayManager::processDebtPayment's insert) — some legacy 'debt' rows
        // may not have gone through that path.
        $debt = $this->db->fetch("SELECT * FROM patient_xray_debts WHERE request_id = :id", ['id' => $xrayId]);
        if (!$debt) {
            $debtId = $this->db->insert('patient_xray_debts', [
                'patient_id' => $xray['patient_id'],
                'request_id' => $xrayId,
                'amount' => $finalAmount,
                'remaining_amount' => $finalAmount,
                'status' => 'pending'
            ]);
            $debt = $this->db->fetch("SELECT * FROM patient_xray_debts WHERE id = :id", ['id' => $debtId]);
        }

        $remaining = floatval($debt['remaining_amount']);
        $applied = min($amount, $remaining);

        // Record the collection against the debt.
        $this->db->insert('xray_debt_payments', [
            'debt_id' => $debt['id'],
            'amount' => $applied,
            // The column knows cash, card and transfer only.
            'payment_method' => in_array($paymentMethod, ['card', 'transfer'], true) ? $paymentMethod : 'cash',
            'received_by' => $receivedBy,
            'notes' => $notes
        ]);

        $newRemaining = round($remaining - $applied, 2);
        $newStatus = $newRemaining <= 0.009 ? 'paid' : 'partial';
        $this->db->update('patient_xray_debts', [
            'remaining_amount' => $newRemaining,
            'status' => $newStatus
        ], 'id = :id', ['id' => $debt['id']]);

        // Reuse X-ray log user resolution so production FK mismatches do not break debt payments.
        $xrayManager = new XrayManager();
        if ($newStatus === 'paid') {
            $settled = $xrayManager->markDebtSettled($xrayId, $receivedBy);
            if (empty($settled['success'])) {
                // Force the outer transaction to roll back rather than commit
                // patient_xray_debts as paid while xray_requests.payment_status
                // stays stale.
                throw new Exception($settled['message'] ?? 'نەتوانرا قەرزی ئێکسڕەی داخرێت');
            }
        }
        $xrayManager->createPaymentLog([
            'request_id' => $xrayId,
            'action' => 'debt_paid',
            'final_amount' => $applied,
            'notes' => $notes,
            'performed_by' => $receivedBy,
            'created_at' => date('Y-m-d H:i:s')
        ]);
    }

    /**
     * Add credit to patient account
     */
    private function addPatientCredit($patientId, $amount, $addedBy, $notes) {
        // Check if patient has credit record
        $existing = $this->db->fetch(
            "SELECT * FROM patient_credits WHERE patient_id = :patient_id",
            ['patient_id' => $patientId]
        );

        if ($existing) {
            // Update existing credit
            $newBalance = floatval($existing['balance']) + $amount;
            $this->db->update('patient_credits', [
                'balance' => $newBalance,
                'updated_at' => date('Y-m-d H:i:s')
            ], 'patient_id = :patient_id', ['patient_id' => $patientId]);
        } else {
            // Create new credit record
            $this->db->insert('patient_credits', [
                'patient_id' => $patientId,
                'balance' => $amount,
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s')
            ]);
        }

        // Log credit transaction
        $this->db->insert('patient_credit_logs', [
            'patient_id' => $patientId,
            'amount' => $amount,
            'type' => 'credit',
            'description' => $notes,
            'performed_by' => $addedBy,
            'created_at' => date('Y-m-d H:i:s')
        ]);
    }

    /**
     * Get patient credit balance
     */
    public function getPatientCredit($patientId) {
        $result = $this->db->fetch(
            "SELECT balance FROM patient_credits WHERE patient_id = :patient_id",
            ['patient_id' => $patientId]
        );
        return $result ? floatval($result['balance']) : 0;
    }

    /**
     * Use patient credit toward debt
     */
    public function useCredit($patientId, $amount, $usedBy, $notes = '') {
        // All or nothing: the debt goes down and the balance goes down together.
        $this->db->beginTransaction();
        try {
            $row = $this->db->fetch(
                "SELECT balance FROM patient_credits WHERE patient_id = :patient_id FOR UPDATE",
                ['patient_id' => $patientId]
            );
            $currentCredit = (float)($row['balance'] ?? 0);
            if ($currentCredit <= 0.009) {
                throw new Exception('هیچ باڵانسێک نییە');
            }
            // Never more than there is to pay: the rest stays the patient's balance.
            $toUse = round(min((float)$amount, $currentCredit, $this->payableTotal($patientId)), 2);
            if ($toUse <= 0) {
                throw new Exception('هیچ قەرزێک نییە کە باڵانسەکەی لەسەر دابنرێت');
            }

            $result = $this->distributePayment($patientId, $toUse, 'credit', $usedBy, 'بەکارهێنانی باڵانس - ' . $notes);
            if (empty($result['success'])) {
                throw new Exception($result['message']);
            }

            $this->db->update('patient_credits', [
                'balance' => round($currentCredit - $toUse, 2),
                'updated_at' => date('Y-m-d H:i:s')
            ], 'patient_id = :patient_id', ['patient_id' => $patientId]);
            $this->db->insert('patient_credit_logs', [
                'patient_id' => $patientId,
                'amount' => -$toUse,
                'type' => 'debit',
                'description' => 'بەکارهێنان بۆ پارەدانی قەرز - ' . $notes,
                'performed_by' => $usedBy,
                'created_at' => date('Y-m-d H:i:s')
            ]);
            $this->db->commit();
            return $result;
        } catch (Exception $e) {
            $this->db->rollback();
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Get payment history for a patient
     */
    public function getPaymentHistory($patientId, $limit = 50) {
        $sql = "SELECT pdp.*, u.full_name as received_by_name
                FROM patient_debt_payments pdp
                LEFT JOIN users u ON pdp.received_by = u.id
                WHERE pdp.patient_id = :patient_id
                ORDER BY pdp.payment_date DESC
                LIMIT {$limit}";

        return $this->db->fetchAll($sql, ['patient_id' => $patientId]);
    }

    /**
     * A patient's debt and what it is made of. The figures are PatientDebt's,
     * so the pay window opens with the number the list showed.
     */
    public function getDebtSummary($patientId, ?int $doctorId = null) {
        $debt = PatientDebt::of((int)$patientId, $doctorId);
        $items = $this->getPatientDebtItems($patientId, $doctorId);

        return [
            'total_debt' => $debt['gross'],
            'case_debt' => $debt['case'],
            'xray_debt' => $debt['xray'],
            'opening_debt' => $debt['opening'],
            'credit_balance' => $debt['credit'],
            'net_debt' => $debt['total'],
            'payable' => round(array_sum(array_column($items, 'payable')), 2),
            'item_count' => count($items),
            'items' => $items
        ];
    }
}
