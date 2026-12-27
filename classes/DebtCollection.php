<?php
/**
 * DebtCollection Class
 * کۆکردنەوەی قەرز و بەڕێوەبردنی پەیوەندیکردن
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/XrayManager.php';

class DebtCollection {
    private $db;

    public function __construct() {
        $this->db = Database::getInstance();
    }

    /**
     * Money-critical case debt for one patient, derived from the accounting
     * ledger (v_case_financial_summary.balance = max(0, approved-paid) per
     * case) rather than the legacy patient_folders/cases mirror columns
     * (Task 15: legacy repoint). Self-contained correlated subquery — safe to
     * interpolate more than once into the same outer query, each occurrence
     * gets its own scope.
     */
    private function caseDebtSql($patientAlias = 'p') {
        return "(SELECT COALESCE(SUM(vcs.balance), 0)
                 FROM cases cd
                 INNER JOIN patient_folders pfd ON cd.folder_id = pfd.id
                 INNER JOIN v_case_financial_summary vcs ON vcs.case_id = cd.id
                 WHERE pfd.patient_id = {$patientAlias}.id)";
    }

    /**
     * Get all patients with outstanding debt + their last call info
     *
     * $doctorId     whose patients the VIEWER may see (a restricted doctor: own only).
     * $debtDoctorId the page's «دکتۆر» filter: only patients who still owe for
     *               this doctor's work.
     *
     * Each row also carries debtDetails() and its last payment (lastPayments()).
     */
    public function getDebtors($search = '', $callFilter = '', $sortBy = 'total_debt', $sortDir = 'DESC', $debtTypeFilter = '', $installmentDueFilter = '', $installmentDate = '', $dueDateFrom = '', $dueDateTo = '', $doctorId = null, $debtDoctorId = 0) {
        $params = [];

        // Doctor scope: a doctor sees ONLY their own patients (a folder they own,
        // or an X-ray debt they requested). Null = no scoping (admin/accountant).
        $doctorScopeSql = '';
        if ($doctorId !== null) {
            $doctorScopeSql = " AND (EXISTS (SELECT 1 FROM patient_folders pf_doc WHERE pf_doc.patient_id = p.id AND pf_doc.doctor_id = :doc_scope)
                                  OR EXISTS (SELECT 1 FROM xray_requests xr_doc WHERE xr_doc.patient_id = p.id AND xr_doc.requested_by = :doc_scope2 AND xr_doc.status = 'completed' AND xr_doc.payment_status IN (" . XrayManager::debtStatusSqlList() . ")))";
            $params['doc_scope']  = (int)$doctorId;
            $params['doc_scope2'] = (int)$doctorId;
        }

        $allowedSorts = ['total_debt', 'patient_name', 'last_call_date', 'remaining_balance', 'next_installment_due_date', 'next_due_date', 'work_date'];
        $sortBy = in_array($sortBy, $allowedSorts) ? $sortBy : 'total_debt';
        $sortDir = strtoupper($sortDir) === 'ASC' ? 'ASC' : 'DESC';

        $validDate = function($date) {
            return is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date);
        };
        $dueDateFrom = $validDate($dueDateFrom) ? $dueDateFrom : '';
        $dueDateTo = $validDate($dueDateTo) ? $dueDateTo : '';
        if ($dueDateFrom !== '' && $dueDateTo === '') {
            $dueDateTo = $dueDateFrom;
        }
        if ($dueDateTo !== '' && $dueDateFrom === '') {
            $dueDateFrom = $dueDateTo;
        }
        if ($dueDateFrom !== '' && $dueDateTo !== '' && $dueDateFrom > $dueDateTo) {
            [$dueDateFrom, $dueDateTo] = [$dueDateTo, $dueDateFrom];
        }

        // Task 15: repointed to the derived ledger view — a case's due-date/
        // due-amount now hinges on v_case_financial_summary.balance rather
        // than the legacy cases.total_amount/paid_amount/discount_amount mirror.
        $normalDueDateSql = "(SELECT MIN(c_due.payment_due_date)
                 FROM cases c_due
                 INNER JOIN patient_folders pf_due ON c_due.folder_id = pf_due.id
                 INNER JOIN v_case_financial_summary vcs_due ON vcs_due.case_id = c_due.id
                 WHERE pf_due.patient_id = p.id
                 AND c_due.payment_due_date IS NOT NULL
                 AND vcs_due.balance > 0
                 AND NOT EXISTS (
                    SELECT 1 FROM installment_plans ip_due
                    WHERE ip_due.case_id = c_due.id AND ip_due.status = 'active'
                 ))";

        $normalDueAmountSql = "(SELECT SUM(vcs_due_amt.balance)
                 FROM cases c_due_amt
                 INNER JOIN patient_folders pf_due_amt ON c_due_amt.folder_id = pf_due_amt.id
                 INNER JOIN v_case_financial_summary vcs_due_amt ON vcs_due_amt.case_id = c_due_amt.id
                 WHERE pf_due_amt.patient_id = p.id
                 AND c_due_amt.payment_due_date IS NOT NULL
                 AND vcs_due_amt.balance > 0
                 AND NOT EXISTS (
                    SELECT 1 FROM installment_plans ip_due_amt
                    WHERE ip_due_amt.case_id = c_due_amt.id AND ip_due_amt.status = 'active'
                 ))";

        $nextInstallmentDueDateSql = "(SELECT isch.due_date FROM installment_schedule isch
                 INNER JOIN installment_plans ip2 ON isch.plan_id = ip2.id
                 INNER JOIN cases c2 ON ip2.case_id = c2.id
                 INNER JOIN patient_folders pf3 ON c2.folder_id = pf3.id
                 WHERE pf3.patient_id = p.id
                 AND ip2.status = 'active'
                 AND isch.status IN ('pending', 'partial', 'overdue')
                 AND (isch.amount - isch.paid_amount) > 0
                 ORDER BY isch.due_date ASC, isch.installment_number ASC
                 LIMIT 1)";

        $sql = "SELECT
                p.id as patient_id,
                p.patient_code,
                p.full_name as patient_name,
                p.phone,
                p.phone2,

                -- Folder debt
                COALESCE((SELECT SUM(pf.total_amount) FROM patient_folders pf WHERE pf.patient_id = p.id), 0) as folder_total,
                COALESCE((SELECT SUM(pf.paid_amount) FROM patient_folders pf WHERE pf.patient_id = p.id), 0) as folder_paid,
                COALESCE((SELECT SUM(pf.discount_amount) FROM patient_folders pf WHERE pf.patient_id = p.id), 0) as folder_discount,

                -- X-ray debt
                COALESCE((SELECT SUM(xr.final_amount) FROM xray_requests xr WHERE xr.patient_id = p.id AND xr.status = 'completed'), 0) as xray_total,
                COALESCE((SELECT SUM(xr.final_amount) FROM xray_requests xr WHERE xr.patient_id = p.id AND xr.status = 'completed' AND xr.payment_status = 'paid'), 0) as xray_paid,

                -- Combined totals
                (COALESCE((SELECT SUM(pf.total_amount) FROM patient_folders pf WHERE pf.patient_id = p.id), 0) +
                 COALESCE((SELECT SUM(xr.final_amount) FROM xray_requests xr WHERE xr.patient_id = p.id AND xr.status = 'completed'), 0)) as total_amount,

                (COALESCE((SELECT SUM(pf.paid_amount) FROM patient_folders pf WHERE pf.patient_id = p.id), 0) +
                 COALESCE((SELECT SUM(xr.final_amount) FROM xray_requests xr WHERE xr.patient_id = p.id AND xr.status = 'completed' AND xr.payment_status = 'paid'), 0)) as total_paid,

                -- Review fix (Finding 1): remaining x-ray debt (not the frozen
                -- final_amount) — see XrayManager::remainingAmountSql() docblock.
                -- Post-merge follow-up #1: total_debt now nets against
                -- patient_credits.balance (pc, 1:1 LEFT JOIN below) exactly like
                -- debts.php's post-Task-15 fix, so the call queue agrees with
                -- debts.php/api/patient-debt.php/the statement page for the same
                -- patient — a collector never quotes a number the payment API
                -- won't confirm. GREATEST(0, ...) floors a fully-credit-covered
                -- patient at 0, which HAVING total_debt > 0 below then drops
                -- from the queue entirely.
                GREATEST(0, " . $this->caseDebtSql() . " +
                 COALESCE((SELECT SUM(" . XrayManager::remainingAmountSql('xr', 'pxd') . ") FROM xray_requests xr " . XrayManager::remainingAmountJoinSql('xr', 'pxd') . " WHERE xr.patient_id = p.id AND xr.status = 'completed' AND xr.payment_status IN (" . XrayManager::debtStatusSqlList() . ")), 0)
                 - COALESCE(pc.balance, 0)) as total_debt,

                COALESCE(pc.balance, 0) as credit_balance,

                -- Installment info
                COALESCE((SELECT SUM(GREATEST(ip.total_amount - ip.down_payment - COALESCE((SELECT SUM(ipay.amount) FROM installment_payments ipay WHERE ipay.plan_id = ip.id), 0), 0))
                 FROM installment_plans ip
                 INNER JOIN cases c ON ip.case_id = c.id
                 INNER JOIN patient_folders pf2 ON c.folder_id = pf2.id
                 WHERE pf2.patient_id = p.id AND ip.status = 'active'), 0) as installment_debt,

                -- normal_debt = netted total_debt (patient_credits already
                -- applied) minus active installment debt, floored at 0 — same
                -- derivation as before, now off the net figure so a
                -- credit-covered patient never shows leftover normal debt.
                GREATEST(
                    (" . $this->caseDebtSql() . " +
                     COALESCE((SELECT SUM(" . XrayManager::remainingAmountSql('xr', 'pxd') . ") FROM xray_requests xr " . XrayManager::remainingAmountJoinSql('xr', 'pxd') . " WHERE xr.patient_id = p.id AND xr.status = 'completed' AND xr.payment_status IN (" . XrayManager::debtStatusSqlList() . ")), 0))
                    - COALESCE(pc.balance, 0)
                    - COALESCE((SELECT SUM(GREATEST(ip.total_amount - ip.down_payment - COALESCE((SELECT SUM(ipay.amount) FROM installment_payments ipay WHERE ipay.plan_id = ip.id), 0), 0))
                       FROM installment_plans ip
                       INNER JOIN cases c ON ip.case_id = c.id
                       INNER JOIN patient_folders pf2 ON c.folder_id = pf2.id
                       WHERE pf2.patient_id = p.id AND ip.status = 'active'), 0),
                    0
                ) as normal_debt,

                {$normalDueDateSql} as next_normal_due_date,
                COALESCE({$normalDueAmountSql}, 0) as normal_due_amount,

                (SELECT COUNT(*) FROM installment_plans ip
                 INNER JOIN cases c ON ip.case_id = c.id
                 INNER JOIN patient_folders pf2 ON c.folder_id = pf2.id
                 WHERE pf2.patient_id = p.id AND ip.status = 'active') as active_installments,

                (SELECT isch.installment_number FROM installment_schedule isch
                 INNER JOIN installment_plans ip2 ON isch.plan_id = ip2.id
                 INNER JOIN cases c2 ON ip2.case_id = c2.id
                 INNER JOIN patient_folders pf3 ON c2.folder_id = pf3.id
                 WHERE pf3.patient_id = p.id
                 AND ip2.status = 'active'
                 AND isch.status IN ('pending', 'partial', 'overdue')
                 AND (isch.amount - isch.paid_amount) > 0
                 ORDER BY isch.due_date ASC, isch.installment_number ASC
                 LIMIT 1) as next_installment_number,

                {$nextInstallmentDueDateSql} as next_installment_due_date,

                NULLIF(LEAST(
                    COALESCE({$normalDueDateSql}, '9999-12-31'),
                    COALESCE({$nextInstallmentDueDateSql}, '9999-12-31')
                ), '9999-12-31') as next_due_date,

                (SELECT GREATEST(isch.amount - isch.paid_amount, 0) FROM installment_schedule isch
                 INNER JOIN installment_plans ip2 ON isch.plan_id = ip2.id
                 INNER JOIN cases c2 ON ip2.case_id = c2.id
                 INNER JOIN patient_folders pf3 ON c2.folder_id = pf3.id
                 WHERE pf3.patient_id = p.id
                 AND ip2.status = 'active'
                 AND isch.status IN ('pending', 'partial', 'overdue')
                 AND (isch.amount - isch.paid_amount) > 0
                 ORDER BY isch.due_date ASC, isch.installment_number ASC
                 LIMIT 1) as next_installment_amount,

                (SELECT COUNT(*) FROM installment_schedule isch
                 INNER JOIN installment_plans ip2 ON isch.plan_id = ip2.id
                 INNER JOIN cases c2 ON ip2.case_id = c2.id
                 INNER JOIN patient_folders pf3 ON c2.folder_id = pf3.id
                 WHERE pf3.patient_id = p.id
                 AND ip2.status = 'active'
                 AND isch.status IN ('pending', 'partial', 'overdue')
                 AND isch.due_date < CURDATE()) as overdue_installments,

                COALESCE((SELECT SUM(GREATEST(isch.amount - isch.paid_amount, 0)) FROM installment_schedule isch
                 INNER JOIN installment_plans ip2 ON isch.plan_id = ip2.id
                 INNER JOIN cases c2 ON ip2.case_id = c2.id
                 INNER JOIN patient_folders pf3 ON c2.folder_id = pf3.id
                 WHERE pf3.patient_id = p.id
                 AND ip2.status = 'active'
                 AND isch.status IN ('pending', 'partial', 'overdue')
                 AND isch.due_date < CURDATE()), 0) as overdue_installment_amount,

                (SELECT COUNT(*) FROM installment_schedule isch
                 INNER JOIN installment_plans ip2 ON isch.plan_id = ip2.id
                 INNER JOIN cases c2 ON ip2.case_id = c2.id
                 INNER JOIN patient_folders pf3 ON c2.folder_id = pf3.id
                 WHERE pf3.patient_id = p.id
                 AND ip2.status = 'active'
                 AND isch.status IN ('pending', 'partial', 'overdue')
                 AND (isch.amount - isch.paid_amount) > 0
                 AND isch.due_date = CURDATE()) as due_today_installments,

                (SELECT COUNT(*) FROM installment_schedule isch
                 INNER JOIN installment_plans ip2 ON isch.plan_id = ip2.id
                 INNER JOIN cases c2 ON ip2.case_id = c2.id
                 INNER JOIN patient_folders pf3 ON c2.folder_id = pf3.id
                 WHERE pf3.patient_id = p.id
                 AND ip2.status = 'active'
                 AND isch.status IN ('pending', 'partial', 'overdue')
                 AND (isch.amount - isch.paid_amount) > 0
                 AND isch.due_date > CURDATE()) as upcoming_installments,

                -- Last call info
                (SELECT cl.call_date FROM call_logs cl WHERE cl.patient_id = p.id ORDER BY cl.call_date DESC LIMIT 1) as last_call_date,
                (SELECT cl.call_status FROM call_logs cl WHERE cl.patient_id = p.id ORDER BY cl.call_date DESC LIMIT 1) as last_call_status,
                (SELECT cl.report_note FROM call_logs cl WHERE cl.patient_id = p.id ORDER BY cl.call_date DESC LIMIT 1) as last_call_note,
                (SELECT cl.next_follow_up FROM call_logs cl WHERE cl.patient_id = p.id ORDER BY cl.call_date DESC LIMIT 1) as next_follow_up,
                (SELECT cl.promised_amount FROM call_logs cl WHERE cl.patient_id = p.id AND cl.promised_date IS NOT NULL ORDER BY cl.call_date DESC LIMIT 1) as promised_amount,
                (SELECT cl.promised_date FROM call_logs cl WHERE cl.patient_id = p.id AND cl.promised_date IS NOT NULL ORDER BY cl.call_date DESC LIMIT 1) as promised_date,
                p.debt_call_optout as call_optout,
                (SELECT COUNT(*) FROM call_logs cl WHERE cl.patient_id = p.id) as total_calls

                FROM patients p
                LEFT JOIN patient_credits pc ON pc.patient_id = p.id
                WHERE (EXISTS (SELECT 1 FROM patient_folders pf WHERE pf.patient_id = p.id)
                    OR EXISTS (SELECT 1 FROM xray_requests xr WHERE xr.patient_id = p.id AND xr.status = 'completed' AND xr.payment_status IN (" . XrayManager::debtStatusSqlList() . "))){$doctorScopeSql}
                HAVING total_debt > 0";

        if (!empty($search)) {
            $sql .= " AND (p.full_name LIKE :search OR p.phone LIKE :search2 OR p.patient_code LIKE :search3)";
            $params['search'] = "%{$search}%";
            $params['search2'] = "%{$search}%";
            $params['search3'] = "%{$search}%";
        }

        // Call filter
        if ($callFilter === 'not_called') {
            $sql .= " AND (SELECT COUNT(*) FROM call_logs cl WHERE cl.patient_id = p.id) = 0";
        } elseif ($callFilter === 'called_today') {
            $sql .= " AND (SELECT MAX(cl.call_date) FROM call_logs cl WHERE cl.patient_id = p.id) >= CURDATE()";
        } elseif ($callFilter === 'overdue_call') {
            $sql .= " AND (
                (SELECT MAX(cl.call_date) FROM call_logs cl WHERE cl.patient_id = p.id) < DATE_SUB(CURDATE(), INTERVAL 30 DAY)
                OR (SELECT COUNT(*) FROM call_logs cl WHERE cl.patient_id = p.id) = 0
            )";
        } elseif ($callFilter === 'follow_up_today') {
            $sql .= " AND (SELECT cl.next_follow_up FROM call_logs cl WHERE cl.patient_id = p.id ORDER BY cl.call_date DESC LIMIT 1) <= CURDATE()";
        }

        if ($debtTypeFilter === 'installment') {
            $sql .= " AND installment_debt > 0 AND normal_debt = 0";
        } elseif ($debtTypeFilter === 'normal') {
            $sql .= " AND normal_debt > 0 AND installment_debt = 0";
        } elseif ($debtTypeFilter === 'mixed') {
            $sql .= " AND installment_debt > 0 AND normal_debt > 0";
        } elseif ($debtTypeFilter === 'has_installment') {
            $sql .= " AND installment_debt > 0";
        }

        if ($installmentDueFilter === 'overdue') {
            $sql .= " AND overdue_installments > 0";
        } elseif ($installmentDueFilter === 'today') {
            $sql .= " AND due_today_installments > 0";
        } elseif ($installmentDueFilter === 'upcoming') {
            $sql .= " AND upcoming_installments > 0 AND overdue_installments = 0 AND due_today_installments = 0";
        }

        if (!empty($installmentDate)) {
            $sql .= " AND EXISTS (
                SELECT 1 FROM installment_schedule isch_date
                INNER JOIN installment_plans ip_date ON isch_date.plan_id = ip_date.id
                INNER JOIN cases c_date ON ip_date.case_id = c_date.id
                INNER JOIN patient_folders pf_date ON c_date.folder_id = pf_date.id
                WHERE pf_date.patient_id = p.id
                AND ip_date.status = 'active'
                AND isch_date.status IN ('pending', 'partial', 'overdue')
                AND (isch_date.amount - isch_date.paid_amount) > 0
                AND isch_date.due_date = :installment_date
            )";
            $params['installment_date'] = $installmentDate;
        }

        if ($dueDateFrom !== '' && $dueDateTo !== '') {
            $sql .= " AND (
                EXISTS (
                    SELECT 1
                    FROM cases c_due_filter
                    INNER JOIN patient_folders pf_due_filter ON c_due_filter.folder_id = pf_due_filter.id
                    INNER JOIN v_case_financial_summary vcs_due_filter ON vcs_due_filter.case_id = c_due_filter.id
                    WHERE pf_due_filter.patient_id = p.id
                    AND c_due_filter.payment_due_date BETWEEN :normal_due_from AND :normal_due_to
                    AND vcs_due_filter.balance > 0
                    AND NOT EXISTS (
                        SELECT 1 FROM installment_plans ip_due_filter
                        WHERE ip_due_filter.case_id = c_due_filter.id AND ip_due_filter.status = 'active'
                    )
                )
                OR EXISTS (
                    SELECT 1
                    FROM installment_schedule isch_due_filter
                    INNER JOIN installment_plans ip_due_filter2 ON isch_due_filter.plan_id = ip_due_filter2.id
                    INNER JOIN cases c_due_filter2 ON ip_due_filter2.case_id = c_due_filter2.id
                    INNER JOIN patient_folders pf_due_filter2 ON c_due_filter2.folder_id = pf_due_filter2.id
                    WHERE pf_due_filter2.patient_id = p.id
                    AND ip_due_filter2.status = 'active'
                    AND isch_due_filter.status IN ('pending', 'partial', 'overdue')
                    AND (isch_due_filter.amount - isch_due_filter.paid_amount) > 0
                    AND isch_due_filter.due_date BETWEEN :installment_due_from AND :installment_due_to
                )
            )";
            $params['normal_due_from'] = $dueDateFrom;
            $params['normal_due_to'] = $dueDateTo;
            $params['installment_due_from'] = $dueDateFrom;
            $params['installment_due_to'] = $dueDateTo;
        }

        // Sort mapping
        $sortMap = [
            'total_debt' => 'total_debt',
            'patient_name' => 'p.full_name',
            'last_call_date' => 'last_call_date',
            'remaining_balance' => 'total_debt',
            'next_installment_due_date' => 'next_installment_due_date',
            'next_due_date' => 'next_due_date'
        ];
        $orderCol = $sortMap[$sortBy] ?? 'total_debt';
        $sql .= " ORDER BY {$orderCol} {$sortDir}";

        $rows = $this->db->fetchAll($sql, $params);
        $ids = array_column($rows, 'patient_id');
        $details = $this->debtDetails($ids);
        $payments = $this->lastPayments($ids);
        foreach ($rows as &$row) {
            $row += $details[(int)$row['patient_id']] + $payments[(int)$row['patient_id']];
        }
        unset($row);

        $debtDoctorId = (int)$debtDoctorId;
        if ($debtDoctorId > 0) {
            $rows = array_values(array_filter($rows, fn($r) => isset($r['doctors'][$debtDoctorId])));
        }
        if ($sortBy === 'work_date') {
            $sign = $sortDir === 'ASC' ? 1 : -1;
            usort($rows, fn($a, $b) => $sign * strcmp((string)$a['work_date'], (string)$b['work_date']));
        }

        return $rows;
    }

    /**
     * What each patient's debt is made of: whose work it is and which day it was
     * done. Only receipts (and X-rays) with something still owed count, by the
     * same per-receipt balance v_case_financial_summary adds up, so a patient's
     * parts sum to their debt before credit.
     *
     * patient id => [
     *   'doctors'    => [doctor id => ['name', 'debt']], the largest debt first
     *                   (id 0: an X-ray no doctor of the clinic asked for)
     *   'works'      => [['date', 'no', 'doctor', 'debt', 'old']], oldest first
     *   'work_date'  => the oldest of those days, or null
     *   'discount'   => taken off approved receipts   ┐ why کۆی گشتی − دراوە is
     *   'unapproved' => on receipts not approved yet  ┘ more than ماوەی قەرز
     * ]
     */
    public function debtDetails(array $patientIds): array {
        $ids = array_values(array_unique(array_map('intval', $patientIds)));
        $out = array_fill_keys($ids, ['doctors' => [], 'works' => [], 'work_date' => null, 'discount' => 0.0, 'unapproved' => 0.0]);
        if (!$ids) return $out;
        $in = implode(',', $ids);

        $add = function (int $pid, int $doctorId, string $doctor, string $date, string $no, float $debt, bool $old) use (&$out) {
            $out[$pid]['doctors'][$doctorId]['name'] = $doctor;
            $out[$pid]['doctors'][$doctorId]['debt'] = ($out[$pid]['doctors'][$doctorId]['debt'] ?? 0) + $debt;
            $out[$pid]['works'][] = ['date' => $date, 'no' => $no, 'doctor' => $doctor, 'debt' => $debt, 'old' => $old];
        };

        $invoices = $this->db->fetchAll(
            "SELECT pf.patient_id, ci.case_id, ci.invoice_no, ci.work_date, DATE(ci.created_at) AS entered_on,
                    ci.accounting_status, ci.total_amount, ci.discount_amount,
                    c.is_historical, c.historical_date,
                    COALESCE(iu.id, fu.id, 0) AS doctor_id, COALESCE(iu.full_name, fu.full_name, '') AS doctor_name,
                    GREATEST(0, GREATEST(0, ci.total_amount - ci.discount_amount)
                        - GREATEST(0, COALESCE(ci.draft_received_amount, 0))
                        - GREATEST(0, COALESCE(ci.prior_paid_amount, 0))
                        - GREATEST(0, COALESCE(ci.advance_paid_amount, 0))
                        - COALESCE(ap.paid, 0)) AS balance
             FROM case_invoices ci
             INNER JOIN cases c ON c.id = ci.case_id
             INNER JOIN patient_folders pf ON pf.id = c.folder_id
             LEFT JOIN users iu ON iu.id = ci.doctor_id AND iu.role = 'doctor'
             LEFT JOIN users fu ON fu.id = pf.doctor_id
             LEFT JOIN (SELECT pa.invoice_id, SUM(pa.allocated_amount) AS paid
                        FROM payment_allocations pa
                        INNER JOIN payments py ON py.id = pa.payment_id AND py.status = 'approved'
                        GROUP BY pa.invoice_id) ap ON ap.invoice_id = ci.id
             WHERE pf.patient_id IN ($in) AND ci.accounting_status <> 'cancelled'
             ORDER BY ci.case_id, ci.invoice_seq"
        );
        $seenCase = [];
        foreach ($invoices as $inv) {
            $pid = (int)$inv['patient_id'];
            $first = !isset($seenCase[$inv['case_id']]);
            $seenCase[$inv['case_id']] = true;
            if ($inv['accounting_status'] !== 'approved') {
                $out[$pid]['unapproved'] += (float)$inv['total_amount'];
                continue;
            }
            $out[$pid]['discount'] += (float)$inv['discount_amount'];
            if ((float)$inv['balance'] <= 0.009) continue;

            // کەیسی کۆن: its first receipt is dated the day it was typed in here;
            // the work itself is from the case's own old date.
            $date = self::saneDate($inv['work_date']) ?? $inv['entered_on'];
            $oldDay = $first && !empty($inv['is_historical']) ? self::saneDate($inv['historical_date']) : null;
            $isOld = $oldDay !== null && $oldDay < $date;
            $add($pid, (int)$inv['doctor_id'], (string)$inv['doctor_name'], $isOld ? $oldDay : $date,
                (string)$inv['invoice_no'], (float)$inv['balance'], $isOld);
        }

        $xrays = $this->db->fetchAll(
            "SELECT xr.patient_id, xr.request_number, DATE(xr.created_at) AS day,
                    COALESCE(u.id, 0) AS doctor_id, COALESCE(u.full_name, 'ئێکسڕەی') AS doctor_name,
                    " . XrayManager::remainingAmountSql('xr', 'pxd') . " AS balance
             FROM xray_requests xr " . XrayManager::remainingAmountJoinSql('xr', 'pxd') . "
             LEFT JOIN users u ON u.id = xr.requested_by AND u.role = 'doctor'
             WHERE xr.patient_id IN ($in) AND xr.status = 'completed'
               AND xr.payment_status IN (" . XrayManager::debtStatusSqlList() . ")"
        );
        foreach ($xrays as $x) {
            if ((float)$x['balance'] <= 0.009) continue;
            $add((int)$x['patient_id'], (int)$x['doctor_id'], (string)$x['doctor_name'], (string)$x['day'],
                (string)$x['request_number'], (float)$x['balance'], false);
        }

        foreach ($out as &$d) {
            uasort($d['doctors'], fn($a, $b) => $b['debt'] <=> $a['debt']);
            usort($d['works'], fn($a, $b) => strcmp($a['date'], $b['date']));
            $d['work_date'] = $d['works'][0]['date'] ?? null;
        }
        unset($d);
        return $out;
    }

    /** A real day, or null: some dates were typed with a broken year (0006, 0202). */
    private static function saneDate($date): ?string {
        $date = substr((string)$date, 0, 10);
        return $date >= '2000-01-01' ? $date : null;
    }

    /**
     * When each patient last paid. Money reaches a debt by more ways than the
     * payments table, and each has its own day, as the cash reports date it:
     * chair cash written on the receipt (its work_date), a receipt from the
     * counter, an instalment, ئامانەت put on a receipt (the day it was taken) and
     * a payment of an X-ray debt.
     *
     * patient id => [
     *   'last_payment_date'  => the latest of those, or null
     *   'last_payment_xray'  => the last X-ray paid for in cash. Apart, because a
     *                           fee is not a payment of the debt: it keeps no promise.
     *   'last_payment_prior' => paid before this system (دراوی پێشوو), day unknown
     * ]
     */
    public function lastPayments(array $patientIds): array {
        $ids = array_values(array_unique(array_map('intval', $patientIds)));
        $out = array_fill_keys($ids, ['last_payment_date' => null, 'last_payment_xray' => null, 'last_payment_prior' => false]);
        if (!$ids) return $out;
        $in = implode(',', $ids);

        $sources = [
            "SELECT pf.patient_id, MAX(IF(ci.work_date >= '2000-01-01', ci.work_date, DATE(ci.created_at))) AS day
             FROM case_invoices ci
             INNER JOIN cases c ON c.id = ci.case_id
             INNER JOIN patient_folders pf ON pf.id = c.folder_id
             WHERE pf.patient_id IN ($in) AND ci.accounting_status = 'approved' AND ci.draft_received_amount > 0
             GROUP BY pf.patient_id",
            "SELECT pf.patient_id, MAX(pay.payment_date) AS day
             FROM payments pay
             INNER JOIN cases c ON c.id = pay.case_id
             INNER JOIN patient_folders pf ON pf.id = c.folder_id
             WHERE pf.patient_id IN ($in) AND pay.status = 'approved'
             GROUP BY pf.patient_id",
            "SELECT pf.patient_id, MAX(ip.paid_at) AS day
             FROM installment_payments ip
             INNER JOIN installment_plans pl ON pl.id = ip.plan_id
             INNER JOIN cases c ON c.id = pl.case_id
             INNER JOIN patient_folders pf ON pf.id = c.folder_id
             WHERE pf.patient_id IN ($in) AND ip.payment_id IS NULL
             GROUP BY pf.patient_id",
            "SELECT al.patient_id, MAX(a.received_at) AS day
             FROM patient_advance_allocations al
             INNER JOIN patient_advances a ON a.id = al.advance_id
             WHERE al.patient_id IN ($in) AND al.reversed_at IS NULL
             GROUP BY al.patient_id",
            "SELECT d.patient_id, MAX(xp.created_at) AS day
             FROM xray_debt_payments xp
             INNER JOIN patient_xray_debts d ON d.id = xp.debt_id
             WHERE d.patient_id IN ($in)
             GROUP BY d.patient_id",
        ];
        foreach ($sources as $sql) {
            foreach ($this->db->fetchAll($sql) as $r) {
                $at = &$out[(int)$r['patient_id']]['last_payment_date'];
                if ($r['day'] !== null && ($at === null || $r['day'] > $at)) $at = $r['day'];
                unset($at);
            }
        }

        foreach ($this->db->fetchAll(
            "SELECT patient_id, MAX(COALESCE(paid_at, created_at)) AS day FROM xray_requests
             WHERE patient_id IN ($in) AND status = 'completed' AND payment_status = 'paid' AND final_amount > 0
             GROUP BY patient_id"
        ) as $r) {
            $out[(int)$r['patient_id']]['last_payment_xray'] = $r['day'];
        }
        foreach ($this->db->fetchAll(
            "SELECT DISTINCT pf.patient_id FROM case_invoices ci
             INNER JOIN cases c ON c.id = ci.case_id
             INNER JOIN patient_folders pf ON pf.id = c.folder_id
             WHERE pf.patient_id IN ($in) AND ci.accounting_status = 'approved' AND ci.prior_paid_amount > 0"
        ) as $r) {
            $out[(int)$r['patient_id']]['last_payment_prior'] = true;
        }
        return $out;
    }

    /**
     * «دوایین پارەدان» as every debt list and its print write it.
     * @return array [text, explanation]; the text is '' when nothing was ever paid
     */
    public static function lastPaymentText(array $row): array {
        if (!empty($row['last_payment_date'])) {
            return [date('Y/m/d', strtotime($row['last_payment_date'])), ''];
        }
        if (!empty($row['last_payment_prior'])) {
            return ['پێش سیستەم', 'دراوی پێشوو: پێش ئەم سیستەمە دراوە و بەرواری ڕۆژەکەی تۆمار نەکراوە'];
        }
        if (!empty($row['last_payment_xray'])) {
            return [date('Y/m/d', strtotime($row['last_payment_xray'])), 'پارەی ئێکسڕەی'];
        }
        return ['', ''];
    }

    /** How long ago a day was, in one short word: ئەمڕۆ، 12 ڕۆژ، 3 مانگ، 2 ساڵ. */
    public static function ageText(string $date): string {
        $days = (int)floor((strtotime(date('Y-m-d')) - strtotime($date)) / 86400 + 0.5);
        if ($days <= 0) return 'ئەمڕۆ';
        if ($days < 31) return $days . ' ڕۆژ';
        if ($days < 365) return intdiv($days * 12, 365) . ' مانگ';
        return intdiv($days, 365) . ' ساڵ';
    }

    /**
     * Log a call for a patient
     */
    public function logCall($patientId, $calledBy, $callStatus, $reportNote, $nextFollowUp = null, $promisedAmount = null, $promisedDate = null) {
        $data = [
            'patient_id' => intval($patientId),
            'called_by' => intval($calledBy),
            'call_date' => date('Y-m-d H:i:s'),
            'call_status' => $callStatus,
            'report_note' => trim($reportNote),
            'next_follow_up' => $nextFollowUp ?: null,
            'promised_amount' => ($promisedAmount !== null && $promisedAmount !== '') ? floatval($promisedAmount) : null,
            'promised_date' => $promisedDate ?: null
        ];

        return $this->db->insert('call_logs', $data);
    }

    /**
     * Include or exclude a patient from the daily call queue.
     */
    public function setCallOptOut($patientId, $optOut) {
        return $this->db->update('patients',
            ['debt_call_optout' => $optOut ? 1 : 0],
            'id = :id', ['id' => intval($patientId)]);
    }

    // ── Call queue priority (shared by page + API) ─────────────────────

    /**
     * Patient promised to pay on a FUTURE date and hasn't paid yet:
     * they sit in the blue waiting list — no calls until the date arrives.
     */
    public static function isActivePromise(array $d) {
        $today = date('Y-m-d');
        return !empty($d['promised_date'])
            && substr($d['promised_date'], 0, 10) > $today
            && $d['total_debt'] > 0
            && (empty($d['last_payment_date']) || substr($d['last_payment_date'], 0, 10) < substr($d['promised_date'], 0, 10));
    }

    /**
     * The promised date passed, debt remains, and no payment came after it.
     */
    public static function isBrokenPromise(array $d) {
        $today = date('Y-m-d');
        return !empty($d['promised_date'])
            && substr($d['promised_date'], 0, 10) < $today
            && $d['total_debt'] > 0
            && (empty($d['last_payment_date']) || substr($d['last_payment_date'], 0, 10) < substr($d['promised_date'], 0, 10));
    }

    /**
     * Who to call today, in order:
     * 1 follow-up due · 2 broken promise · 3 overdue installments · 4 never called.
     * 0 = not in the queue (opted out, waiting on an active promise, or nothing due).
     */
    public static function callPriority(array $d) {
        $today = date('Y-m-d');
        if ((int)($d['call_optout'] ?? 0) === 1) return 0;
        if (self::isActivePromise($d)) return 0;
        if (!empty($d['next_follow_up']) && substr($d['next_follow_up'], 0, 10) <= $today) return 1;
        if (self::isBrokenPromise($d)) return 2;
        if (!empty($d['overdue_installments'])) return 3;
        if (empty($d['total_calls'])) return 4;
        return 0;
    }

    // ── Work locks: one employee per patient at a time ─────────────────

    const LOCK_MINUTES = 10;

    private function cleanupLocks() {
        try {
            $this->db->query("DELETE FROM debt_call_locks WHERE locked_at < DATE_SUB(NOW(), INTERVAL " . self::LOCK_MINUTES . " MINUTE)");
        } catch (Exception $e) {
            // table may not exist yet
        }
    }

    /**
     * Lock a patient for this employee. Returns false when someone else holds it.
     */
    public function acquireLock($patientId, $userId) {
        $patientId = intval($patientId);
        $userId = intval($userId);
        try {
            $this->cleanupLocks();
            $existing = $this->db->fetch("SELECT locked_by FROM debt_call_locks WHERE patient_id = :pid", ['pid' => $patientId]);
            if ($existing && (int)$existing['locked_by'] !== $userId) {
                return false;
            }
            $this->db->query(
                "INSERT INTO debt_call_locks (patient_id, locked_by, locked_at) VALUES (:pid, :uid, NOW())
                 ON DUPLICATE KEY UPDATE locked_by = VALUES(locked_by), locked_at = NOW()",
                ['pid' => $patientId, 'uid' => $userId]
            );
            return true;
        } catch (Exception $e) {
            return true; // locks are best-effort: never block calling if the table is missing
        }
    }

    public function releaseLock($patientId, $userId) {
        try {
            $this->db->query(
                "DELETE FROM debt_call_locks WHERE patient_id = :pid AND locked_by = :uid",
                ['pid' => intval($patientId), 'uid' => intval($userId)]
            );
        } catch (Exception $e) {
            // best-effort
        }
    }

    /**
     * All currently held locks with who holds them and for how long.
     */
    public function getActiveLocks() {
        try {
            $this->cleanupLocks();
            return $this->db->fetchAll(
                "SELECT l.patient_id, l.locked_by, u.full_name AS locked_by_name,
                        p.full_name AS patient_name,
                        TIMESTAMPDIFF(MINUTE, l.locked_at, NOW()) AS minutes
                 FROM debt_call_locks l
                 LEFT JOIN users u ON u.id = l.locked_by
                 LEFT JOIN patients p ON p.id = l.patient_id"
            );
        } catch (Exception $e) {
            return [];
        }
    }

    /**
     * "Start Calling": pick the highest-priority debtor that is not locked by
     * a colleague and not already called today, lock them for this employee,
     * and return the row (or null when the queue is empty).
     */
    public function getNextToCall($userId, $doctorId = null) {
        $userId = intval($userId);
        $today = date('Y-m-d');

        $lockedByOthers = [];
        foreach ($this->getActiveLocks() as $lock) {
            if ((int)$lock['locked_by'] !== $userId) {
                $lockedByOthers[] = (int)$lock['patient_id'];
            }
        }

        // Doctor scope: only their own patients are eligible to be assigned.
        $debtorList = $this->getDebtors('', '', 'total_debt', 'DESC', '', '', '', '', '', $doctorId);
        $candidates = array_filter($debtorList, function ($d) use ($lockedByOthers, $today) {
            if (self::callPriority($d) <= 0) return false;
            if (in_array((int)$d['patient_id'], $lockedByOthers, true)) return false;
            // already handled today
            if (!empty($d['last_call_date']) && substr($d['last_call_date'], 0, 10) === $today) return false;
            return true;
        });

        usort($candidates, function ($a, $b) {
            $pa = self::callPriority($a);
            $pb = self::callPriority($b);
            return $pa === $pb ? ($b['total_debt'] <=> $a['total_debt']) : ($pa <=> $pb);
        });

        $next = $candidates[0] ?? null;
        if ($next) {
            $this->acquireLock($next['patient_id'], $userId);
        }
        return $next;
    }

    /**
     * Live room status: who is working on whom right now + today's numbers
     * per employee (for the admin monitoring panel).
     */
    public function getLiveStatus() {
        $perUser = $this->db->fetchAll(
            "SELECT cl.called_by, u.full_name,
                    COUNT(*) AS calls,
                    SUM(CASE WHEN cl.call_status NOT IN ('no_answer', 'busy', 'wrong_number') THEN 1 ELSE 0 END) AS answered,
                    SUM(CASE WHEN cl.call_status = 'promised_to_pay' THEN 1 ELSE 0 END) AS promises,
                    SUM(CASE WHEN cl.call_status = 'paid' THEN 1 ELSE 0 END) AS paid
             FROM call_logs cl
             LEFT JOIN users u ON u.id = cl.called_by
             WHERE DATE(cl.call_date) = CURDATE()
             GROUP BY cl.called_by, u.full_name
             ORDER BY calls DESC"
        );

        $totals = ['calls' => 0, 'answered' => 0, 'promises' => 0, 'paid' => 0];
        foreach ($perUser as $u) {
            $totals['calls'] += (int)$u['calls'];
            $totals['answered'] += (int)$u['answered'];
            $totals['promises'] += (int)$u['promises'];
            $totals['paid'] += (int)$u['paid'];
        }

        return [
            'working_now' => $this->getActiveLocks(),
            'per_user' => $perUser,
            'totals' => $totals
        ];
    }

    /**
     * Get call history for a patient
     */
    public function getCallHistory($patientId, $limit = 20) {
        $sql = "SELECT cl.*, u.full_name as called_by_name
                FROM call_logs cl
                LEFT JOIN users u ON cl.called_by = u.id
                WHERE cl.patient_id = :patient_id
                ORDER BY cl.call_date DESC
                LIMIT {$limit}";
        return $this->db->fetchAll($sql, ['patient_id' => $patientId]);
    }

    /**
     * Get statistics for dashboard
     */
    public function getStatistics() {
        $stats = [];

        // Total debtors (Task 15: repointed to the derived ledger view).
        // Review fix (Finding 1): x-ray part uses the remaining-balance
        // expression, not the frozen final_amount — otherwise a patient whose
        // x-ray debt was fully collected via a partial-payment trail (still
        // status 'debt'/'debt_approved' rows, but remaining_amount = 0) would
        // wrongly still count as a debtor here.
        // Post-merge follow-up #1: nets against patient_credits.balance so a
        // patient fully covered by credit doesn't count here either — same
        // rule as getDebtors()'s HAVING total_debt > 0, so this stat agrees
        // with count($debtors) on the page.
        $sql = "SELECT COUNT(DISTINCT p.id) as count FROM patients p
                LEFT JOIN patient_credits pc ON pc.patient_id = p.id
                WHERE (" . $this->caseDebtSql() . " +
                       COALESCE((SELECT SUM(" . XrayManager::remainingAmountSql('xr', 'pxd') . ") FROM xray_requests xr " . XrayManager::remainingAmountJoinSql('xr', 'pxd') . " WHERE xr.patient_id = p.id AND xr.status = 'completed' AND xr.payment_status IN (" . XrayManager::debtStatusSqlList() . ")), 0)
                       - COALESCE(pc.balance, 0)) > 0";
        $stats['total_debtors'] = $this->db->fetch($sql)['count'] ?? 0;

        // Called today
        $sql = "SELECT COUNT(DISTINCT patient_id) as count FROM call_logs WHERE DATE(call_date) = CURDATE()";
        $stats['called_today'] = $this->db->fetch($sql)['count'] ?? 0;

        // Never called (Task 15: repointed to the derived ledger view; Finding
        // 1 remaining-balance fix as above; post-merge follow-up #1 credit net).
        $sql = "SELECT COUNT(DISTINCT p.id) as count FROM patients p
                LEFT JOIN patient_credits pc ON pc.patient_id = p.id
                WHERE (" . $this->caseDebtSql() . " +
                       COALESCE((SELECT SUM(" . XrayManager::remainingAmountSql('xr', 'pxd') . ") FROM xray_requests xr " . XrayManager::remainingAmountJoinSql('xr', 'pxd') . " WHERE xr.patient_id = p.id AND xr.status = 'completed' AND xr.payment_status IN (" . XrayManager::debtStatusSqlList() . ")), 0)
                       - COALESCE(pc.balance, 0)) > 0
                AND NOT EXISTS (SELECT 1 FROM call_logs cl WHERE cl.patient_id = p.id)";
        $stats['never_called'] = $this->db->fetch($sql)['count'] ?? 0;

        // Follow-ups due today
        $sql = "SELECT COUNT(DISTINCT cl.patient_id) as count
                FROM call_logs cl
                INNER JOIN (SELECT patient_id, MAX(call_date) as max_date FROM call_logs GROUP BY patient_id) latest
                    ON cl.patient_id = latest.patient_id AND cl.call_date = latest.max_date
                WHERE cl.next_follow_up IS NOT NULL AND cl.next_follow_up <= CURDATE()";
        $stats['follow_ups_due'] = $this->db->fetch($sql)['count'] ?? 0;

        // Total outstanding debt: same net-of-credit formula as getDebtors()/
        // debts.php, summed per patient (post-merge follow-up #1) so the stats
        // bar agrees with the list. GREATEST(0, ...) floors each patient's own
        // debt individually BEFORE the SUM — one patient's spare credit can
        // never subsidize another patient's debt. Restricted to patients with
        // any folder or x-ray debt row, same as getDebtors()'s outer WHERE, so
        // this doesn't scan every patient in the clinic.
        $sql = "SELECT COALESCE(SUM(GREATEST(0, d.case_debt + d.xray_debt - d.credit_balance)), 0) as total_debt
                FROM (
                    SELECT p.id,
                           " . $this->caseDebtSql() . " as case_debt,
                           COALESCE((SELECT SUM(" . XrayManager::remainingAmountSql('xr', 'pxd') . ") FROM xray_requests xr " . XrayManager::remainingAmountJoinSql('xr', 'pxd') . " WHERE xr.patient_id = p.id AND xr.status = 'completed' AND xr.payment_status IN (" . XrayManager::debtStatusSqlList() . ")), 0) as xray_debt,
                           COALESCE(pc.balance, 0) as credit_balance
                    FROM patients p
                    LEFT JOIN patient_credits pc ON pc.patient_id = p.id
                    WHERE EXISTS (SELECT 1 FROM patient_folders pf WHERE pf.patient_id = p.id)
                       OR EXISTS (SELECT 1 FROM xray_requests xr2 WHERE xr2.patient_id = p.id AND xr2.status = 'completed' AND xr2.payment_status IN (" . XrayManager::debtStatusSqlList() . "))
                ) d";
        $stats['total_debt'] = (float)($this->db->fetch($sql)['total_debt'] ?? 0);

        // Money actually collected against debts this month (all three debt channels)
        $monthStart = date('Y-m-01');
        $collected = 0;
        try {
            $collected += (float)($this->db->fetch(
                "SELECT COALESCE(SUM(amount),0) t FROM patient_debt_payments WHERE DATE(payment_date) >= :m", ['m' => $monthStart]
            )['t'] ?? 0);
        } catch (Exception $e) { /* table optional */ }
        try {
            $collected += (float)($this->db->fetch(
                "SELECT COALESCE(SUM(amount),0) t FROM installment_payments WHERE DATE(paid_at) >= :m", ['m' => $monthStart]
            )['t'] ?? 0);
        } catch (Exception $e) { /* table optional */ }
        try {
            $collected += (float)($this->db->fetch(
                "SELECT COALESCE(SUM(amount),0) t FROM xray_debt_payments WHERE DATE(created_at) >= :m", ['m' => $monthStart]
            )['t'] ?? 0);
        } catch (Exception $e) { /* table optional */ }
        $stats['collected_month'] = $collected;

        return $stats;
    }

    /**
     * Call log list for the report page (filterable, paginated).
     */
    public function getCallLogs($dateFrom = '', $dateTo = '', $userId = 0, $status = '', $search = '', $page = 1, $perPage = 30) {
        $where = '1=1';
        $params = [];

        $validDate = function ($date) {
            return is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && strtotime($date) !== false;
        };
        // Half-open datetime range so idx_call_date is usable (DATE(col) is not)
        if ($validDate($dateFrom)) {
            $where .= ' AND cl.call_date >= :date_from';
            $params['date_from'] = $dateFrom . ' 00:00:00';
        }
        if ($validDate($dateTo)) {
            $where .= ' AND cl.call_date < :date_to + INTERVAL 1 DAY';
            $params['date_to'] = $dateTo . ' 00:00:00';
        }
        if ($userId > 0) {
            $where .= ' AND cl.called_by = :user_id';
            $params['user_id'] = $userId;
        }
        if (is_string($status) && $status !== '' && array_key_exists($status, self::getCallStatusLabels())) {
            $where .= ' AND cl.call_status = :status';
            $params['status'] = $status;
        }
        if (is_string($search) && $search !== '') {
            $where .= ' AND (p.full_name LIKE :search OR p.phone LIKE :search2 OR p.patient_code LIKE :search3)';
            $params['search'] = "%{$search}%";
            $params['search2'] = "%{$search}%";
            $params['search3'] = "%{$search}%";
        }

        $total = (int)($this->db->fetch(
            "SELECT COUNT(*) AS c FROM call_logs cl LEFT JOIN patients p ON p.id = cl.patient_id WHERE {$where}",
            $params
        )['c'] ?? 0);

        $perPage = max(1, intval($perPage));
        // Clamp to the last page so an out-of-range ?page= shows results, not an
        // empty table under a nonzero total
        $maxPage = max(1, (int)ceil($total / $perPage));
        $page = min(max(1, intval($page)), $maxPage);
        $offset = ($page - 1) * $perPage;

        $rows = $this->db->fetchAll(
            "SELECT cl.*, u.full_name AS called_by_name,
                    p.full_name AS patient_name, p.patient_code, p.phone AS patient_phone
             FROM call_logs cl
             LEFT JOIN users u ON u.id = cl.called_by
             LEFT JOIN patients p ON p.id = cl.patient_id
             WHERE {$where}
             ORDER BY cl.call_date DESC
             LIMIT {$perPage} OFFSET {$offset}",
            $params
        );

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $perPage];
    }

    /**
     * Statistics report for a period: totals, per-status and per-employee.
     * Accepts the same employee/status/search filters as getCallLogs() so the
     * stat cards always describe the same rows the list shows.
     */
    public function getCallReport($dateFrom = '', $dateTo = '', $userId = 0, $status = '', $search = '') {
        $where = '1=1';
        $params = [];
        $validDate = function ($date) {
            return is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && strtotime($date) !== false;
        };
        // Half-open datetime range so idx_call_date is usable (DATE(col) is not)
        if ($validDate($dateFrom)) {
            $where .= ' AND cl.call_date >= :date_from';
            $params['date_from'] = $dateFrom . ' 00:00:00';
        }
        if ($validDate($dateTo)) {
            $where .= ' AND cl.call_date < :date_to + INTERVAL 1 DAY';
            $params['date_to'] = $dateTo . ' 00:00:00';
        }
        if ($userId > 0) {
            $where .= ' AND cl.called_by = :user_id';
            $params['user_id'] = $userId;
        }
        if (is_string($status) && $status !== '' && array_key_exists($status, self::getCallStatusLabels())) {
            $where .= ' AND cl.call_status = :status';
            $params['status'] = $status;
        }
        if (is_string($search) && $search !== '') {
            $where .= ' AND (p.full_name LIKE :search OR p.phone LIKE :search2 OR p.patient_code LIKE :search3)';
            $params['search'] = "%{$search}%";
            $params['search2'] = "%{$search}%";
            $params['search3'] = "%{$search}%";
        }
        $join = ' LEFT JOIN patients p ON p.id = cl.patient_id';

        $totals = $this->db->fetch(
            "SELECT COUNT(*) AS calls,
                    COUNT(DISTINCT cl.patient_id) AS patients,
                    SUM(CASE WHEN cl.call_status NOT IN ('no_answer', 'busy', 'wrong_number') THEN 1 ELSE 0 END) AS answered,
                    SUM(CASE WHEN cl.call_status = 'no_answer' THEN 1 ELSE 0 END) AS no_answer,
                    SUM(CASE WHEN cl.call_status = 'promised_to_pay' THEN 1 ELSE 0 END) AS promises,
                    COALESCE(SUM(CASE WHEN cl.call_status = 'promised_to_pay' THEN cl.promised_amount ELSE 0 END), 0) AS promised_amount,
                    SUM(CASE WHEN cl.call_status = 'paid' THEN 1 ELSE 0 END) AS paid,
                    SUM(CASE WHEN cl.call_status = 'scheduled_visit' THEN 1 ELSE 0 END) AS scheduled
             FROM call_logs cl{$join} WHERE {$where}",
            $params
        ) ?: [];

        $byStatus = $this->db->fetchAll(
            "SELECT cl.call_status, COUNT(*) AS c
             FROM call_logs cl{$join} WHERE {$where}
             GROUP BY cl.call_status ORDER BY c DESC",
            $params
        );

        $byUser = $this->db->fetchAll(
            "SELECT cl.called_by, u.full_name,
                    COUNT(*) AS calls,
                    SUM(CASE WHEN cl.call_status NOT IN ('no_answer', 'busy', 'wrong_number') THEN 1 ELSE 0 END) AS answered,
                    SUM(CASE WHEN cl.call_status = 'promised_to_pay' THEN 1 ELSE 0 END) AS promises,
                    COALESCE(SUM(CASE WHEN cl.call_status = 'promised_to_pay' THEN cl.promised_amount ELSE 0 END), 0) AS promised_amount,
                    SUM(CASE WHEN cl.call_status = 'paid' THEN 1 ELSE 0 END) AS paid
             FROM call_logs cl{$join}
             LEFT JOIN users u ON u.id = cl.called_by
             WHERE {$where}
             GROUP BY cl.called_by, u.full_name
             ORDER BY calls DESC",
            $params
        );

        return ['totals' => $totals, 'by_status' => $byStatus, 'by_user' => $byUser];
    }

    /**
     * Call status labels in Kurdish
     */
    public static function getCallStatusLabels() {
        return [
            'no_answer' => 'وەڵامی نەدایەوە',
            'promised_to_pay' => 'بەڵێنی پارەدانی دا',
            'busy' => 'سەرقاڵ بوو',
            'paid' => 'پارەی دا',
            'refused' => 'ڕەتیکردەوە',
            'wrong_number' => 'ژمارە هەڵەیە',
            'scheduled_visit' => 'سەردانی دیاریکرد',
            'other' => 'هیتر'
        ];
    }

    /**
     * Call status badge colors
     */
    public static function getCallStatusColors() {
        return [
            'no_answer' => '#e74c3c',
            'promised_to_pay' => '#f39c12',
            'busy' => '#95a5a6',
            'paid' => '#27ae60',
            'refused' => '#c0392b',
            'wrong_number' => '#7f8c8d',
            'scheduled_visit' => '#3498db',
            'other' => '#8e44ad'
        ];
    }
}
