<?php
/**
 * DebtCollection Class
 * کۆکردنەوەی قەرز و بەڕێوەبردنی پەیوەندیکردن
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/XrayManager.php';
require_once __DIR__ . '/PatientDebt.php';
require_once __DIR__ . '/Installment.php';

class DebtCollection {
    private $db;

    public function __construct() {
        $this->db = Database::getInstance();
    }

    /**
     * Get all patients with outstanding debt + their last call info
     *
     * $doctorId     whose patients the VIEWER may see (a restricted doctor: own only).
     * $debtDoctorId the page's «دکتۆر» filter: only patients who still owe for
     *               this doctor's work.
     * $workFilter   'done': every work behind the debt has the ✓ of «ئیشی تەواوبوو»;
     *               'open': some have none. Only chooses rows, never the figures.
     *
     * Each row also carries debtDetails() and its last payment (lastPayments()).
     */
    public function getDebtors($search = '', $callFilter = '', $sortBy = 'total_debt', $sortDir = 'DESC', $debtTypeFilter = '', $installmentDueFilter = '', $installmentDate = '', $dueDateFrom = '', $dueDateTo = '', $doctorId = null, $debtDoctorId = 0, $workFilter = '') {
        $params = [];
        $doctorId = $doctorId !== null ? (int)$doctorId : null;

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

        // The debt and its parts are PatientDebt's, as on every other page: a caller
        // never says a number the pay window does not agree with. A restricted
        // doctor gets the debt on their own work only.
        $scope = $doctorId !== null ? " AND pf.doctor_id = {$doctorId}" : '';
        $due = Installment::rowDueSql('isch');
        $sql = "SELECT
                p.id as patient_id,
                p.patient_code,
                p.full_name as patient_name,
                p.phone,
                p.phone2,
                pd.case_debt, pd.xray_debt, pd.opening_debt, pd.credit_balance, pd.total_debt,

                -- the part of the debt that is on a running installment plan, and the rest
                LEAST(COALESCE(pl.plan_left, 0), pd.total_debt) as installment_debt,
                GREATEST(pd.total_debt - COALESCE(pl.plan_left, 0), 0) as normal_debt,
                COALESCE(pl.active_installments, 0) as active_installments,
                pl.next_installment_number,
                pl.next_installment_due_date,
                pl.next_installment_amount,
                COALESCE(pl.overdue_installments, 0) as overdue_installments,
                COALESCE(pl.overdue_installment_amount, 0) as overdue_installment_amount,
                COALESCE(pl.due_today_installments, 0) as due_today_installments,
                COALESCE(pl.upcoming_installments, 0) as upcoming_installments,

                -- the day agreed for a case that is not on instalments
                nd.next_normal_due_date,
                COALESCE(nd.normal_due_amount, 0) as normal_due_amount,
                NULLIF(LEAST(
                    COALESCE(nd.next_normal_due_date, '9999-12-31'),
                    COALESCE(pl.next_installment_due_date, '9999-12-31')
                ), '9999-12-31') as next_due_date,

                lc.call_date as last_call_date, lc.call_status as last_call_status,
                lc.report_note as last_call_note, lc.next_follow_up,
                pr.promised_amount, pr.promised_date, pr.call_date as promised_on,
                p.debt_call_optout as call_optout,
                (SELECT COUNT(*) FROM call_logs cl WHERE cl.patient_id = p.id) as total_calls

                FROM " . PatientDebt::tableSql($doctorId) . " pd
                INNER JOIN patients p ON p.id = pd.patient_id
                LEFT JOIN (
                    SELECT pf.patient_id, COUNT(DISTINCT ip.id) AS active_installments, SUM({$due}) AS plan_left,
                           MIN(CASE WHEN {$due} > 0.009 THEN isch.due_date END) AS next_installment_due_date,
                           SUBSTRING_INDEX(GROUP_CONCAT(CASE WHEN {$due} > 0.009 THEN isch.installment_number END
                                ORDER BY isch.due_date, isch.installment_number), ',', 1) + 0 AS next_installment_number,
                           SUBSTRING_INDEX(GROUP_CONCAT(CASE WHEN {$due} > 0.009 THEN {$due} END
                                ORDER BY isch.due_date, isch.installment_number), ',', 1) + 0 AS next_installment_amount,
                           SUM(isch.due_date < CURDATE() AND {$due} > 0.009) AS overdue_installments,
                           SUM(CASE WHEN isch.due_date < CURDATE() THEN {$due} ELSE 0 END) AS overdue_installment_amount,
                           SUM(isch.due_date = CURDATE() AND {$due} > 0.009) AS due_today_installments,
                           SUM(isch.due_date > CURDATE() AND {$due} > 0.009) AS upcoming_installments
                    FROM installment_plans ip
                    INNER JOIN cases c ON c.id = ip.case_id
                    INNER JOIN patient_folders pf ON pf.id = c.folder_id
                    INNER JOIN installment_schedule isch ON isch.plan_id = ip.id
                    WHERE ip.status = 'active'{$scope}
                    GROUP BY pf.patient_id
                ) pl ON pl.patient_id = p.id
                LEFT JOIN (
                    SELECT pf.patient_id, MIN(c.payment_due_date) AS next_normal_due_date, SUM(v.balance) AS normal_due_amount
                    FROM cases c
                    INNER JOIN patient_folders pf ON pf.id = c.folder_id
                    INNER JOIN v_case_financial_summary v ON v.case_id = c.id
                    WHERE c.payment_due_date IS NOT NULL AND v.balance >= 1{$scope}
                      AND NOT EXISTS (SELECT 1 FROM installment_plans ip WHERE ip.case_id = c.id AND ip.status = 'active')
                    GROUP BY pf.patient_id
                ) nd ON nd.patient_id = p.id
                LEFT JOIN call_logs lc ON lc.id = (SELECT cl.id FROM call_logs cl WHERE cl.patient_id = p.id
                    ORDER BY cl.call_date DESC, cl.id DESC LIMIT 1)
                LEFT JOIN call_logs pr ON pr.id = (SELECT cl.id FROM call_logs cl WHERE cl.patient_id = p.id AND cl.promised_date IS NOT NULL
                    ORDER BY cl.call_date DESC, cl.id DESC LIMIT 1)
                WHERE pd.total_debt > 0";

        if (!empty($search)) {
            $sql .= " AND (p.full_name LIKE :search OR p.phone LIKE :search2 OR p.patient_code LIKE :search3 OR p.phone2 LIKE :search4)";
            $params['search'] = "%{$search}%";
            $params['search2'] = "%{$search}%";
            $params['search3'] = "%{$search}%";
            $params['search4'] = "%{$search}%";
        }

        // Call filter
        if ($callFilter === 'not_called') {
            $sql .= " AND lc.id IS NULL";
        } elseif ($callFilter === 'called_today') {
            $sql .= " AND lc.call_date >= CURDATE()";
        } elseif ($callFilter === 'overdue_call') {
            $sql .= " AND (lc.id IS NULL OR lc.call_date < DATE_SUB(CURDATE(), INTERVAL 30 DAY))";
        } elseif ($callFilter === 'follow_up_today') {
            $sql .= " AND lc.next_follow_up <= CURDATE()";
        }

        $onPlan = 'COALESCE(pl.plan_left, 0) > 0';
        $offPlan = 'pd.total_debt - COALESCE(pl.plan_left, 0) > 0.009';
        if ($debtTypeFilter === 'installment') {
            $sql .= " AND {$onPlan} AND NOT ({$offPlan})";
        } elseif ($debtTypeFilter === 'normal') {
            $sql .= " AND NOT ({$onPlan})";
        } elseif ($debtTypeFilter === 'mixed') {
            $sql .= " AND {$onPlan} AND {$offPlan}";
        } elseif ($debtTypeFilter === 'has_installment') {
            $sql .= " AND {$onPlan}";
        }

        if ($installmentDueFilter === 'overdue') {
            $sql .= ' AND pl.overdue_installments > 0';
        } elseif ($installmentDueFilter === 'today') {
            $sql .= ' AND pl.due_today_installments > 0';
        } elseif ($installmentDueFilter === 'upcoming') {
            $sql .= ' AND pl.upcoming_installments > 0 AND pl.overdue_installments = 0 AND pl.due_today_installments = 0';
        }

        if (!empty($installmentDate)) {
            $sql .= " AND EXISTS (
                SELECT 1 FROM installment_schedule isch_date
                INNER JOIN installment_plans ip_date ON isch_date.plan_id = ip_date.id
                INNER JOIN cases c_date ON ip_date.case_id = c_date.id
                INNER JOIN patient_folders pf_date ON c_date.folder_id = pf_date.id
                WHERE pf_date.patient_id = p.id
                AND ip_date.status = 'active'
                AND " . Installment::rowDueSql('isch_date') . " > 0.009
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
                    AND vcs_due_filter.balance >= 1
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
                    AND " . Installment::rowDueSql('isch_due_filter') . " > 0.009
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
        $sql .= " ORDER BY {$orderCol} {$sortDir}, p.id";

        $rows = $this->db->fetchAll($sql, $params);
        $ids = array_column($rows, 'patient_id');
        $details = $this->debtDetails($ids, $doctorId);
        $payments = $this->lastPayments($ids);
        $billed = PatientDebt::billed($ids, $doctorId); // کۆی گشتی − دراوە = the debt, before any credit
        foreach ($rows as &$row) {
            $id = (int)$row['patient_id'];
            $row += ['total_amount' => $billed[$id]['total'], 'total_paid' => $billed[$id]['paid']] + $details[$id] + $payments[$id];
        }
        unset($row);

        if (in_array($workFilter, ['done', 'open'], true)) {
            $works = PatientDebt::workState($ids, $doctorId);
            $rows = array_values(array_filter($rows, function ($r) use ($works, $workFilter) {
                $w = $works[(int)$r['patient_id']];
                return $w['works'] > 0 && ($w['done'] >= $w['works']) === ($workFilter === 'done');
            }));
        }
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
     *   'discount'   => taken off approved receipts (already out of the debt)
     *   'unapproved' => on receipts not approved yet (not a debt yet)
     * ]
     * قەرزی کۆن is on no receipt and no doctor, so it is not among these parts.
     * $doctorId: only that doctor's own folders and X-rays, as in PatientDebt.
     */
    public function debtDetails(array $patientIds, ?int $doctorId = null): array {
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
             WHERE pf.patient_id IN ($in) AND ci.accounting_status <> 'cancelled'" . ($doctorId !== null ? " AND pf.doctor_id = {$doctorId}" : '') . "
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
             WHERE xr.patient_id IN ($in) AND " . XrayManager::debtWhereSql('xr') . ($doctorId !== null ? " AND xr.requested_by = {$doctorId}" : '')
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
             WHERE patient_id IN ($in) AND status <> 'cancelled' AND payment_status = 'paid' AND final_amount > 0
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
     * Did money come in after the promise was made? Early and part payments count:
     * who paid something is not «بەڵێنی شکاو»; what is left goes on like any debt.
     */
    private static function paidSincePromise(array $d): bool {
        $paid = (string)($d['last_payment_date'] ?? '');
        if ($paid === '') {
            return false;
        }
        if (substr($paid, 0, 10) >= substr((string)$d['promised_date'], 0, 10)) {
            return true;
        }
        $made = (string)($d['promised_on'] ?? '');
        if ($made === '') {
            return false;
        }
        // Chair cash has a day but no time. On the day of the call itself it most
        // likely came first (paid a part, promised the rest), so it keeps nothing.
        return strlen($paid) > 10 && substr($paid, 11, 8) !== '00:00:00'
            ? $paid > $made
            : substr($paid, 0, 10) > substr($made, 0, 10);
    }

    /**
     * Patient promised to pay on a FUTURE date and hasn't paid yet:
     * they sit in the blue waiting list — no calls until the date arrives.
     */
    public static function isActivePromise(array $d) {
        return !empty($d['promised_date'])
            && substr($d['promised_date'], 0, 10) > date('Y-m-d')
            && $d['total_debt'] > 0
            && !self::paidSincePromise($d);
    }

    /**
     * The promised date passed, debt remains, and no payment came after the promise.
     */
    public static function isBrokenPromise(array $d) {
        return !empty($d['promised_date'])
            && substr($d['promised_date'], 0, 10) < date('Y-m-d')
            && $d['total_debt'] > 0
            && !self::paidSincePromise($d);
    }

    /**
     * Who to call today, in order:
     * 1 follow-up due · 2 broken promise · 3 overdue installments · 4 never called ·
     * 5 nobody answered last time · 6 the last call is more than 30 days old.
     * 0 = not in the queue (opted out, waiting on an active promise or a follow-up
     * day that has not come, or spoken to lately).
     */
    public static function callPriority(array $d) {
        $today = date('Y-m-d');
        if ((int)($d['call_optout'] ?? 0) === 1) return 0;
        if (self::isActivePromise($d)) return 0;
        if (!empty($d['next_follow_up']) && substr($d['next_follow_up'], 0, 10) <= $today) return 1;
        if (self::isBrokenPromise($d)) return 2;
        if (!empty($d['overdue_installments'])) return 3;
        if (empty($d['total_calls'])) return 4;
        if (!empty($d['next_follow_up'])) return 0;
        // A call nobody answered is not a call made: try again the next day.
        $lastCall = substr((string)($d['last_call_date'] ?? ''), 0, 10);
        if ($lastCall !== '' && $lastCall < $today && in_array($d['last_call_status'] ?? '', ['no_answer', 'busy'], true)) return 5;
        if ($lastCall !== '' && $lastCall < date('Y-m-d', strtotime('-30 days'))) return 6;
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
        $totals = PatientDebt::totals();
        $debtors = 'SELECT pd.patient_id FROM ' . PatientDebt::tableSql() . ' pd WHERE pd.total_debt > 0';
        $count = fn(string $sql) => (int)($this->db->fetch($sql)['n'] ?? 0);

        // Money that came in on debts this month: every approved receipt of the
        // counter, X-ray debts, and instalments of the old kind (without a receipt).
        // patient_debt_payments is only the cover sheet of such receipts, so adding
        // it here would count the same money twice.
        $collected = 0.0;
        foreach ([
            "SELECT COALESCE(SUM(amount), 0) t FROM payments WHERE status = 'approved' AND payment_date >= :m",
            'SELECT COALESCE(SUM(amount), 0) t FROM xray_debt_payments WHERE created_at >= :m',
            'SELECT COALESCE(SUM(amount), 0) t FROM installment_payments WHERE payment_id IS NULL AND paid_at >= :m',
        ] as $sql) {
            try {
                $collected += (float)$this->db->fetch($sql, ['m' => date('Y-m-01')])['t'];
            } catch (Exception $e) { /* table optional */ }
        }

        return [
            'total_debtors' => $totals['patients'],
            'total_debt' => $totals['total'],
            'called_today' => $count('SELECT COUNT(DISTINCT patient_id) AS n FROM call_logs WHERE call_date >= CURDATE()'),
            'never_called' => $count("SELECT COUNT(*) AS n FROM ({$debtors}) d
                WHERE NOT EXISTS (SELECT 1 FROM call_logs cl WHERE cl.patient_id = d.patient_id)"),
            'follow_ups_due' => $count("SELECT COUNT(DISTINCT cl.patient_id) AS n
                FROM call_logs cl
                INNER JOIN (SELECT patient_id, MAX(call_date) AS max_date FROM call_logs GROUP BY patient_id) latest
                    ON cl.patient_id = latest.patient_id AND cl.call_date = latest.max_date
                INNER JOIN ({$debtors}) d ON d.patient_id = cl.patient_id
                WHERE cl.next_follow_up IS NOT NULL AND cl.next_follow_up <= CURDATE()"),
            'collected_month' => $collected,
        ];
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
