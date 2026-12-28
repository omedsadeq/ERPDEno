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
     * $onlyPatients these patients alone (who is at the clinic now, one window).
     *
     * Each row also carries debtDetails(), its last payment (lastPayments()), what
     * came in on its promise (paidSince()) and its visits (visits()).
     * next_due_date is the day the money was last agreed for: a promise that is
     * not kept yet, a receipt's own day, or an instalment, whichever comes first.
     */
    public function getDebtors($search = '', $callFilter = '', $sortBy = 'total_debt', $sortDir = 'DESC', $debtTypeFilter = '', $installmentDueFilter = '', $installmentDate = '', $dueDateFrom = '', $dueDateTo = '', $doctorId = null, $debtDoctorId = 0, $workFilter = '', ?array $onlyPatients = null) {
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
                COALESCE(pl.due_today_installment_amount, 0) as due_today_installment_amount,
                COALESCE(pl.upcoming_installments, 0) as upcoming_installments,
                pl.last_overdue_installment,

                -- receipts with an agreed day that are not on instalments
                nd.next_normal_due_date,
                COALESCE(nd.normal_due_amount, 0) as normal_due_amount,
                COALESCE(nd.dated_debt, 0) as dated_debt,
                COALESCE(nd.overdue_receipt_amount, 0) as overdue_receipt_amount,
                COALESCE(nd.due_today_receipt_amount, 0) as due_today_receipt_amount,
                nd.last_overdue_receipt,

                lc.call_date as last_call_date, lc.call_status as last_call_status, lc.channel as last_call_channel,
                lc.report_note as last_call_note, lc.next_follow_up,
                pr.promised_amount, pr.promised_date, pr.call_date as promised_on, pr.channel as promise_channel,
                p.debt_call_optout as call_optout, p.updated_at as patient_updated_at,
                " . self::unansweredDaysSql('p.id') . " as unanswered_days,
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
                           MAX(CASE WHEN isch.due_date < CURDATE() AND {$due} > 0.009 THEN isch.due_date END) AS last_overdue_installment,
                           SUM(isch.due_date = CURDATE() AND {$due} > 0.009) AS due_today_installments,
                           SUM(CASE WHEN isch.due_date = CURDATE() THEN {$due} ELSE 0 END) AS due_today_installment_amount,
                           SUM(isch.due_date > CURDATE() AND {$due} > 0.009) AS upcoming_installments
                    FROM installment_plans ip
                    INNER JOIN cases c ON c.id = ip.case_id
                    INNER JOIN patient_folders pf ON pf.id = c.folder_id
                    INNER JOIN installment_schedule isch ON isch.plan_id = ip.id
                    WHERE ip.status = 'active'{$scope}
                    GROUP BY pf.patient_id
                ) pl ON pl.patient_id = p.id
                LEFT JOIN (
                    SELECT days.patient_id, MIN(days.due_date) AS next_normal_due_date, SUM(days.balance) AS dated_debt,
                           SUM(CASE WHEN days.due_date < CURDATE() THEN days.balance ELSE 0 END) AS overdue_receipt_amount,
                           SUM(CASE WHEN days.due_date = CURDATE() THEN days.balance ELSE 0 END) AS due_today_receipt_amount,
                           MAX(CASE WHEN days.due_date < CURDATE() THEN days.due_date END) AS last_overdue_receipt,
                           -- all that is late, or else what is due on the first day
                           COALESCE(NULLIF(SUM(CASE WHEN days.due_date < CURDATE() THEN days.balance ELSE 0 END), 0),
                               SUBSTRING_INDEX(GROUP_CONCAT(days.balance ORDER BY days.due_date), ',', 1) + 0) AS normal_due_amount
                    FROM (SELECT dr.patient_id, dr.due_date, SUM(dr.balance) AS balance
                          FROM (" . self::datedReceiptsSql($scope) . ") dr
                          GROUP BY dr.patient_id, dr.due_date) days
                    GROUP BY days.patient_id
                ) nd ON nd.patient_id = p.id
                LEFT JOIN call_logs lc ON lc.id = (SELECT cl.id FROM call_logs cl WHERE cl.patient_id = p.id
                    ORDER BY cl.call_date DESC, cl.id DESC LIMIT 1)
                LEFT JOIN call_logs pr ON pr.id = (SELECT cl.id FROM call_logs cl WHERE cl.patient_id = p.id AND cl.promised_date IS NOT NULL
                    ORDER BY cl.call_date DESC, cl.id DESC LIMIT 1)
                WHERE pd.total_debt > 0";

        if ($onlyPatients !== null) {
            $sql .= ' AND p.id IN (' . (implode(',', array_map('intval', $onlyPatients)) ?: '0') . ')';
        }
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
            $sql .= " AND lc.call_date >= CURDATE() AND lc.channel = 'phone'";
        } elseif ($callFilter === 'overdue_call') {
            $sql .= " AND (lc.id IS NULL OR lc.call_date < DATE_SUB(CURDATE(), INTERVAL 30 DAY))";
        } elseif ($callFilter === 'follow_up_today') {
            $sql .= " AND lc.next_follow_up <= CURDATE()";
        } elseif ($callFilter === 'no_answer') {
            $sql .= " AND lc.call_status IN ('no_answer', 'busy')";
        } elseif ($callFilter === 'wrong_number') {
            $sql .= " AND lc.call_status = 'wrong_number'";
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

        // Sort mapping
        $sortMap = [
            'total_debt' => 'total_debt',
            'patient_name' => 'p.full_name',
            'last_call_date' => 'last_call_date',
            'remaining_balance' => 'total_debt',
            'next_installment_due_date' => 'next_installment_due_date IS NULL, next_installment_due_date'
        ];
        $orderCol = $sortMap[$sortBy] ?? 'total_debt';
        $sql .= " ORDER BY {$orderCol} {$sortDir}, p.id";

        $rows = $this->db->fetchAll($sql, $params);
        $ids = array_column($rows, 'patient_id');
        $details = $this->debtDetails($ids, $doctorId);
        $payments = $this->lastPayments($ids);
        $billed = PatientDebt::billed($ids, $doctorId); // کۆی گشتی − دراوە = the debt, before any credit
        $visits = $this->visits($ids, $doctorId);
        $since = $this->paidSince(array_filter(array_column($rows, 'promised_on', 'patient_id')), array_column($rows, 'promised_date', 'patient_id'));
        foreach ($rows as &$row) {
            $id = (int)$row['patient_id'];
            $row += ['total_amount' => $billed[$id]['total'], 'total_paid' => $billed[$id]['paid'], 'paid_since_promise' => $since[$id] ?? 0.0]
                + $details[$id] + $payments[$id] + $visits[$id];
            $row['next_due_date'] = min(array_filter([
                $row['next_normal_due_date'], $row['next_installment_due_date'],
                self::promiseOpen($row) ? $row['promised_date'] : null,
            ]) ?: [null]);
        }
        unset($row);

        if ($dueDateFrom !== '' && $dueDateTo !== '') {
            $inDays = array_flip(array_column($this->agreedDays($dueDateFrom, $dueDateTo, $doctorId), 'patient_id'));
            $rows = array_values(array_filter($rows, fn($r) => isset($inDays[(int)$r['patient_id']])
                || (self::promiseOpen($r) && $r['promised_date'] >= $dueDateFrom && $r['promised_date'] <= $dueDateTo)));
        }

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
        } elseif ($sortBy === 'next_due_date') { // who has no agreed day comes last, whichever way
            $sign = $sortDir === 'ASC' ? 1 : -1;
            usort($rows, fn($a, $b) => [$a['next_due_date'] === null, $sign * strcmp((string)$a['next_due_date'], (string)$b['next_due_date'])]
                <=> [$b['next_due_date'] === null, 0]);
        }

        return $rows;
    }

    /** Days in a row on which nobody answered, up to the patient's last call. */
    private static function unansweredDaysSql(string $patientId): string {
        return "(SELECT COUNT(DISTINCT DATE(na.call_date)) FROM call_logs na
                  WHERE na.patient_id = {$patientId} AND na.call_status IN ('no_answer', 'busy')
                    AND na.id > COALESCE((SELECT MAX(an.id) FROM call_logs an
                        WHERE an.patient_id = {$patientId} AND an.call_status NOT IN ('no_answer', 'busy')), 0))";
    }

    public function unansweredDays(int $patientId): int {
        return (int)$this->db->fetch('SELECT ' . self::unansweredDaysSql((string)$patientId) . ' AS n')['n'];
    }

    /** What a receipt still owes, for a query with case_invoices ci and paidOnReceiptsSql() ap. */
    private const RECEIPT_BALANCE = "GREATEST(0, GREATEST(0, ci.total_amount - ci.discount_amount)
                        - GREATEST(0, COALESCE(ci.draft_received_amount, 0))
                        - GREATEST(0, COALESCE(ci.prior_paid_amount, 0))
                        - GREATEST(0, COALESCE(ci.advance_paid_amount, 0))
                        - COALESCE(ap.paid, 0))";

    private const PAID_ON_RECEIPTS = "(SELECT pa.invoice_id, SUM(pa.allocated_amount) AS paid
                        FROM payment_allocations pa
                        INNER JOIN payments py ON py.id = pa.payment_id AND py.status = 'approved'
                        GROUP BY pa.invoice_id)";

    /**
     * Receipts still owed that carry an agreed pay-back day (their own, or the
     * case's) and are not on a running instalment plan. The patient's last word
     * counts: a promise made after the receipt was sent takes the place of its day.
     */
    private static function datedReceiptsSql(string $scope): string {
        return "SELECT pf.patient_id, ci.id AS invoice_id, COALESCE(ci.promised_date, c.payment_due_date) AS due_date,
                       " . self::RECEIPT_BALANCE . " AS balance
                FROM case_invoices ci
                INNER JOIN cases c ON c.id = ci.case_id
                INNER JOIN patient_folders pf ON pf.id = c.folder_id
                LEFT JOIN " . self::PAID_ON_RECEIPTS . " ap ON ap.invoice_id = ci.id
                WHERE ci.accounting_status = 'approved'{$scope}
                  AND COALESCE(ci.promised_date, c.payment_due_date) >= '2000-01-01'
                  AND NOT EXISTS (SELECT 1 FROM installment_plans ip WHERE ip.case_id = ci.case_id AND ip.status = 'active')
                  AND NOT EXISTS (SELECT 1 FROM call_logs lw WHERE lw.patient_id = pf.patient_id AND lw.promised_date IS NOT NULL
                        AND lw.call_date > COALESCE(ci.sent_at, ci.created_at))
                HAVING balance >= " . PatientDebt::SMALLEST;
    }

    /**
     * Every unpaid instalment and every receipt's own day between two days, the
     * earliest first: [['patient_id', 'due_date', 'kind' => installment|receipt,
     * 'number' (of the instalment, else 0), 'amount']].
     */
    public function agreedDays(string $from, string $to, ?int $doctorId = null): array {
        $scope = $doctorId !== null ? " AND pf.doctor_id = {$doctorId}" : '';
        $due = Installment::rowDueSql('isch');
        return $this->db->fetchAll(
            "SELECT dr.patient_id, dr.due_date, 'receipt' AS kind, 0 AS number, dr.balance AS amount
             FROM (" . self::datedReceiptsSql($scope) . ") dr WHERE dr.due_date BETWEEN :rf AND :rt
             UNION ALL
             SELECT pf.patient_id, isch.due_date, 'installment', isch.installment_number, {$due}
             FROM installment_schedule isch
             INNER JOIN installment_plans ip ON ip.id = isch.plan_id AND ip.status = 'active'
             INNER JOIN cases c ON c.id = ip.case_id
             INNER JOIN patient_folders pf ON pf.id = c.folder_id
             WHERE {$due} > 0.009 AND isch.due_date BETWEEN :if AND :it{$scope}
             ORDER BY due_date, patient_id, number",
            ['rf' => $from, 'rt' => $to, 'if' => $from, 'it' => $to]
        );
    }

    /** Patients who promised to pay between two days and said nothing later: ids (the promise may be kept by now). */
    public function promisedBetween(string $from, string $to): array {
        return array_map('intval', array_column($this->db->fetchAll(
            "SELECT cl.patient_id FROM call_logs cl
             WHERE cl.promised_date BETWEEN :pf AND :pt
               AND cl.id = (SELECT l.id FROM call_logs l WHERE l.patient_id = cl.patient_id AND l.promised_date IS NOT NULL
                            ORDER BY l.call_date DESC, l.id DESC LIMIT 1)",
            ['pf' => $from, 'pt' => $to]
        ), 'patient_id'));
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
     *   'works'      => [['date', 'no', 'doctor_id', 'doctor', 'debt', 'old']], oldest first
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
            $out[$pid]['works'][] = ['date' => $date, 'no' => $no, 'doctor_id' => $doctorId, 'doctor' => $doctor, 'debt' => $debt, 'old' => $old];
        };

        $invoices = $this->db->fetchAll(
            "SELECT pf.patient_id, ci.case_id, ci.invoice_no, ci.work_date, DATE(ci.created_at) AS entered_on,
                    ci.accounting_status, ci.total_amount, ci.discount_amount,
                    c.is_historical, c.historical_date,
                    COALESCE(iu.id, fu.id, 0) AS doctor_id, COALESCE(iu.full_name, fu.full_name, '') AS doctor_name,
                    " . self::RECEIPT_BALANCE . " AS balance
             FROM case_invoices ci
             INNER JOIN cases c ON c.id = ci.case_id
             INNER JOIN patient_folders pf ON pf.id = c.folder_id
             LEFT JOIN users iu ON iu.id = ci.doctor_id AND iu.role = 'doctor'
             LEFT JOIN users fu ON fu.id = pf.doctor_id
             LEFT JOIN " . self::PAID_ON_RECEIPTS . " ap ON ap.invoice_id = ci.id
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
     * What each patient paid on the debt after a promise: receipts of the counter,
     * instalments, ئامانەت and X-ray debts. Chair cash is not in it, because it is
     * written on the receipt of a new work and pays for that work.
     *
     * @param array $madeAt   patient id => when the promise was made
     * @param array $promised patient id => the promised day
     * @return array patient id => amount
     */
    private function paidSince(array $madeAt, array $promised): array {
        if (!$madeAt) return [];
        $in = implode(',', array_map('intval', array_keys($madeAt)));
        $out = array_fill_keys(array_map('intval', array_keys($madeAt)), 0.0);
        foreach ([
            "SELECT pf.patient_id, pay.payment_date AS day, pay.amount
             FROM payments pay
             INNER JOIN cases c ON c.id = pay.case_id
             INNER JOIN patient_folders pf ON pf.id = c.folder_id
             WHERE pf.patient_id IN ($in) AND pay.status = 'approved'",
            "SELECT pf.patient_id, ip.paid_at AS day, ip.amount
             FROM installment_payments ip
             INNER JOIN installment_plans pl ON pl.id = ip.plan_id
             INNER JOIN cases c ON c.id = pl.case_id
             INNER JOIN patient_folders pf ON pf.id = c.folder_id
             WHERE pf.patient_id IN ($in) AND ip.payment_id IS NULL",
            "SELECT al.patient_id, a.received_at AS day, al.amount
             FROM patient_advance_allocations al
             INNER JOIN patient_advances a ON a.id = al.advance_id
             WHERE al.patient_id IN ($in) AND al.reversed_at IS NULL AND al.payment_id IS NULL",
            "SELECT d.patient_id, xp.created_at AS day, xp.amount
             FROM xray_debt_payments xp
             INNER JOIN patient_xray_debts d ON d.id = xp.debt_id
             WHERE d.patient_id IN ($in)",
        ] as $sql) {
            foreach ($this->db->fetchAll($sql) as $r) {
                $pid = (int)$r['patient_id'];
                if (self::paidAfter((string)$r['day'], (string)$madeAt[$pid], (string)$promised[$pid])) {
                    $out[$pid] += (float)$r['amount'];
                }
            }
        }
        return $out;
    }

    /**
     * When each patient comes and came, for the call list and the front desk.
     *
     * patient id => [
     *   'next_visit'      => the next appointment day (today included), or null
     *   'next_visit_time', 'next_visit_doctor'
     *   'visit_promised'  => the money said to be brought on that visit, or null
     *   'last_visit'      => the last day at the clinic, or null
     *   'in_clinic'       => in the waiting room right now
     * ]
     * $doctorId: only that doctor's appointments and patients in the room.
     */
    public function visits(array $patientIds, ?int $doctorId = null): array {
        $ids = array_values(array_unique(array_map('intval', $patientIds)));
        $out = array_fill_keys($ids, ['next_visit' => null, 'next_visit_time' => null, 'next_visit_doctor' => null,
            'visit_promised' => null, 'last_visit' => null, 'in_clinic' => false]);
        if (!$ids) return $out;
        $in = implode(',', $ids);
        $mine = fn(string $alias) => $doctorId !== null ? " AND {$alias}.doctor_id = " . (int)$doctorId : '';

        foreach ($this->db->fetchAll(
            "SELECT a.patient_id, a.appointment_date, a.appointment_time, a.promised_amount, u.full_name AS doctor
             FROM appointments a
             LEFT JOIN users u ON u.id = a.doctor_id
             WHERE a.patient_id IN ($in) AND a.appointment_date >= CURDATE()
               AND a.status IN ('scheduled', 'confirmed', 'rescheduled', 'waiting', 'in_progress')" . $mine('a') . "
             ORDER BY a.appointment_date DESC, a.appointment_time DESC"
        ) as $r) { // the earliest is written last
            $pid = (int)$r['patient_id'];
            $out[$pid]['next_visit'] = $r['appointment_date'];
            $out[$pid]['next_visit_time'] = substr((string)$r['appointment_time'], 0, 5);
            $out[$pid]['next_visit_doctor'] = $r['doctor'];
            $out[$pid]['visit_promised'] = (float)$r['promised_amount'] > 0 ? (float)$r['promised_amount'] : null;
        }

        $came = ["SELECT wr.patient_id, DATE(MAX(wr.check_in_time)) AS day,
                         MAX(wr.status NOT IN ('completed', 'rejected', 'cancelled', 'left') AND wr.check_in_time >= CURDATE()) AS here
                  FROM waiting_room wr
                  WHERE wr.patient_id IN ($in) AND wr.status NOT IN ('rejected', 'cancelled')" . $mine('wr') . "
                  GROUP BY wr.patient_id"];
        if ($doctorId === null) {
            $came[] = "SELECT v.patient_id, MAX(v.visit_date) AS day, 0 AS here FROM visits v
                       WHERE v.patient_id IN ($in) AND v.visit_date <= CURDATE() GROUP BY v.patient_id";
        }
        foreach ($came as $sql) {
            foreach ($this->db->fetchAll($sql) as $r) {
                $pid = (int)$r['patient_id'];
                $out[$pid]['last_visit'] = max((string)$out[$pid]['last_visit'], (string)$r['day']) ?: null;
                $out[$pid]['in_clinic'] = $out[$pid]['in_clinic'] || (int)$r['here'] === 1;
            }
        }
        return $out;
    }

    /** The «سەردان» filter of the call list: what each choice means. */
    public const VISIT_FILTERS = [
        'soon'  => 'مەوعیدی هەیە لە 7 ڕۆژی داهاتوو',
        'next'  => 'مەوعیدی داهاتووی هەیە',
        'came'  => 'دوای دوایین ئیش هاتووە و پارەی نەداوە',
        'away'  => 'مەوعیدی نییە و 30 ڕۆژە نەهاتووە',
    ];

    /** Does a row of getDebtors() belong to one of VISIT_FILTERS? Any other word keeps it. */
    public static function visitMatches(array $d, string $filter): bool {
        $next = (string)($d['next_visit'] ?? '');
        $lastWork = $d['works'] ? end($d['works'])['date'] : '';
        $lastVisit = (string)($d['last_visit'] ?? '');
        switch ($filter) {
            case 'soon':
                return $next !== '' && $next <= date('Y-m-d', strtotime('+7 days'));
            case 'next':
                return $next !== '';
            case 'came':
                return $lastVisit !== '' && $lastWork !== '' && $lastVisit > $lastWork
                    && substr((string)($d['last_payment_date'] ?? ''), 0, 10) <= $lastWork;
            case 'away':
                return $next === '' && max($lastVisit, $lastWork) <= date('Y-m-d', strtotime('-30 days'));
        }
        return true;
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
     * Log a call for a patient. $channel 'desk' = said at the clinic, not a call
     * (DebtAlert::agreeDay).
     */
    public function logCall($patientId, $calledBy, $callStatus, $reportNote, $nextFollowUp = null, $promisedAmount = null, $promisedDate = null, $channel = 'phone') {
        $data = [
            'patient_id' => intval($patientId),
            'called_by' => intval($calledBy),
            'channel' => $channel === 'desk' ? 'desk' : 'phone',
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

    // ── Promises ───────────────────────────────────────────────────────

    /** Did this money come in after the promise was made (or on the promised day itself)? */
    private static function paidAfter(string $paid, string $made, string $promisedDay): bool {
        if ($paid === '') {
            return false;
        }
        if (substr($paid, 0, 10) >= substr($promisedDay, 0, 10)) {
            return true;
        }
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
     * Where the patient's last promise stands: '' (none), 'waiting' (its day has
     * not come: no calls until then), 'today', 'broken' (the day passed) or 'kept'.
     * A promise of an amount is kept by that amount; one without an amount by any
     * payment.
     */
    public static function promiseState(array $d): string {
        if (empty($d['promised_date']) || $d['total_debt'] <= 0) {
            return '';
        }
        $kept = (float)($d['promised_amount'] ?? 0) > 0
            ? self::promiseLeft($d) < PatientDebt::SMALLEST
            : self::paidAfter((string)($d['last_payment_date'] ?? ''), (string)($d['promised_on'] ?? ''), (string)$d['promised_date']);
        if ($kept) {
            return 'kept';
        }
        $day = substr($d['promised_date'], 0, 10);
        $today = date('Y-m-d');
        return $day > $today ? 'waiting' : ($day === $today ? 'today' : 'broken');
    }

    /** What is still missing of the promised amount, never more than the debt. */
    public static function promiseLeft(array $d): float {
        return max(0.0, min((float)$d['total_debt'], (float)($d['promised_amount'] ?? 0) - (float)($d['paid_since_promise'] ?? 0)));
    }

    /**
     * The money that should have come in by today: what is late or due today on
     * instalments and receipts, or on a promise whose day is here. Never more than
     * the debt, and 0 while the patient has a later day (a promise still waiting).
     * A promise without an amount was about the whole debt.
     */
    public static function dueNow(array $d): float {
        $promise = self::promiseState($d);
        if ($promise === 'waiting') {
            return 0.0;
        }
        $promised = in_array($promise, ['today', 'broken'], true)
            ? ((float)($d['promised_amount'] ?? 0) > 0 ? self::promiseLeft($d) : (float)$d['total_debt']) : 0.0;
        // A promise may be about the instalments, so those two are not added up. A
        // receipt still dated here was sent after the promise: a debt beside it.
        $installments = (float)$d['overdue_installment_amount'] + (float)$d['due_today_installment_amount'];
        $receipts = (float)$d['overdue_receipt_amount'] + (float)$d['due_today_receipt_amount'];
        return min((float)$d['total_debt'], max($installments, $promised) + $receipts);
    }

    private static function promiseOpen(array $d): bool {
        return in_array(self::promiseState($d), ['waiting', 'today', 'broken'], true);
    }

    public static function isActivePromise(array $d) {
        return self::promiseState($d) === 'waiting';
    }

    public static function isBrokenPromise(array $d) {
        return self::promiseState($d) === 'broken';
    }

    // ── Call queue (shared by page + print + API) ──────────────────────

    /** Why a patient is called, the most urgent first: code => [short name, colour]. */
    public const CALL_REASONS = [
        'follow_up' => ['بەدواداچوون', '#c0392b'],
        'broken'    => ['بەڵێنی شکاو', '#d35400'],
        'overdue'   => ['کاتی دانەوە بەسەرچووە', '#b71c1c'],
        'visit'     => ['بەم زووانە دێت', '#1565c0'],
        'never'     => ['هێشتا پەیوەندی نەکراوە', '#8a5a00'],
        'no_answer' => ['وەڵامی نەداوەتەوە', '#546e7a'],
        'month'     => ['زیاتر لە مانگێک پێش ئێستا', '#6d4c41'],
    ];

    /** An appointment this near is a reason to call: the money can come with the patient. */
    private const VISIT_SOON_DAYS = 3;
    /** After a talk, the same reason waits this long before the next call. */
    private const REST_DAYS = 7;

    /**
     * Why this patient is to be called today: a code of CALL_REASONS, or '' when
     * not in the queue. Not in the queue: taken off the list, at the clinic now,
     * waiting on a promise, a follow-up day or an agreed pay-back day that has not
     * come, a wrong number nobody put right yet, or spoken to lately about the
     * same thing.
     */
    public static function callReason(array $d): string {
        $today = date('Y-m-d');
        $day = fn(string $key) => substr((string)($d[$key] ?? ''), 0, 10);
        $daysAgo = fn(int $n) => date('Y-m-d', strtotime("-{$n} days"));

        if ((int)($d['call_optout'] ?? 0) === 1 || !empty($d['in_clinic'])) return '';
        $promise = self::promiseState($d);
        if ($promise === 'waiting') return '';

        $status = (string)($d['last_call_status'] ?? '');
        $last = $day('last_call_date');
        if ($status === 'wrong_number' && (string)($d['patient_updated_at'] ?? '') <= (string)$d['last_call_date']) return '';

        $followUp = $day('next_follow_up');
        if ($followUp > $today) return '';
        // the follow-up set for the day of a promise says nothing more once the promise is kept or broken
        if ($followUp !== '' && !(in_array($promise, ['kept', 'broken'], true) && $followUp === $day('promised_date'))) return 'follow_up';

        $unanswered = in_array($status, ['no_answer', 'busy'], true) ? max(1, (int)($d['unanswered_days'] ?? 1)) : 0;
        $rest = self::daysToNextTry($unanswered);
        // Something that began after the last call is news; the same old thing waits.
        $callable = fn(string $began) => $last === '' || $last < $began || $last <= $daysAgo($rest);

        if ($promise === 'broken' && $callable(date('Y-m-d', strtotime($day('promised_date') . ' +1 day')))) return 'broken';

        $late = max($day('last_overdue_installment'), $day('last_overdue_receipt'));
        if (((int)($d['overdue_installments'] ?? 0) > 0 || (float)($d['overdue_receipt_amount'] ?? 0) > 0)
            && $callable($late !== '' ? date('Y-m-d', strtotime($late . ' +1 day')) : '')) return 'overdue';

        // All of it has an agreed day that has not come: nothing to call about.
        $agreed = (float)($d['installment_debt'] ?? 0) + (float)($d['dated_debt'] ?? 0);
        if ($late === '' && $agreed > 0 && (float)$d['total_debt'] - $agreed < PatientDebt::SMALLEST) return '';

        $visit = $day('next_visit');
        if ($visit !== '' && $visit <= date('Y-m-d', strtotime('+' . self::VISIT_SOON_DAYS . ' days'))
            && $callable(date('Y-m-d', strtotime($visit . ' -' . self::VISIT_SOON_DAYS . ' days')))) return 'visit';

        if (empty($d['total_calls'])) return 'never';
        if ($unanswered && $last <= $daysAgo($rest)) return 'no_answer';
        if ($last !== '' && $last < $daysAgo(30)) return 'month';
        return '';
    }

    /**
     * How many days until the same patient is called again about the same thing.
     * Nobody answered: the next day, then after 3 days, then once a week.
     * @param int $unanswered days in a row on which nobody answered; 0 = they spoke
     */
    public static function daysToNextTry(int $unanswered): int {
        return [1 => 1, 2 => 3][$unanswered] ?? self::REST_DAYS;
    }

    /** The place in the queue: 1 is called first, 0 is not in it. */
    public static function callPriority(array $d): int {
        $reason = self::callReason($d);
        return $reason === '' ? 0 : array_search($reason, array_keys(self::CALL_REASONS), true) + 1;
    }

    /** The reason in one sentence, for whoever makes the call. '' when there is none. */
    public static function callReasonText(array $d): string {
        $date = fn(string $key) => date('Y/m/d', strtotime((string)$d[$key]));
        switch (self::callReason($d)) {
            case 'follow_up':
                return self::promiseState($d) === 'today' ? self::promiseText($d) : 'کاتی بەدواداچوونە: ' . $date('next_follow_up');
            case 'broken':
                return self::promiseText($d);
            case 'overdue':
                return self::overdueText($d);
            case 'visit':
                return ($d['next_visit'] === date('Y-m-d') ? 'مەوعیدی ئەمڕۆی هەیە' : 'مەوعیدی هەیە لە ' . $date('next_visit')) . '، بیری بخەوە پارە بهێنێت'
                    . ((float)($d['visit_promised'] ?? 0) > 0 ? ' (' . number_format((float)$d['visit_promised']) . ' دەهێنێت)' : '');
            case 'never':
                return 'هێشتا کەس پەیوەندی پێوە نەکردووە';
            case 'no_answer':
                return 'لە دوایین پەیوەندیدا وەڵامی نەدایەوە' . ((int)($d['unanswered_days'] ?? 1) > 1 ? ' (' . (int)$d['unanswered_days'] . ' ڕۆژ)' : '');
            case 'month':
                return 'دوایین پەیوەندی ' . $date('last_call_date') . ' بوو';
        }
        return '';
    }

    /** The patient's last promise in one sentence, '' when there is none or it is kept. */
    public static function promiseText(array $d): string {
        $state = self::promiseState($d);
        if ($state === '' || $state === 'kept') {
            return '';
        }
        $amount = (float)($d['promised_amount'] ?? 0);
        $paid = $amount > 0 ? (float)($d['paid_since_promise'] ?? 0) : 0.0;
        $what = $amount > 0 ? number_format($amount) : 'پارە';
        $text = $state === 'today'
            ? "بەڵێنی داوە ئەمڕۆ {$what} بدات"
            : ($state === 'waiting' ? 'بەڵێنی داوە لە ' : 'بەڵێنی دابوو لە ') . date('Y/m/d', strtotime($d['promised_date'])) . " {$what} بدات";
        if ($paid > 0) {
            return $text . '، ' . number_format($paid) . 'ی داوە و ' . number_format(self::promiseLeft($d)) . 'ی ماوە';
        }
        return $text . ($state === 'broken' ? '، نەیداوە' : '');
    }

    /**
     * «کاتی پارەدان» of the list and its print: the first agreed day, what it is
     * and how much. null when no day was ever agreed.
     * @return array|null ['date', 'kind' => promise|installment|receipt, 'label',
     *                     'amount', 'number' (of the instalment), 'late', 'today']
     */
    public static function nextDue(array $d): ?array {
        if (empty($d['next_due_date'])) {
            return null;
        }
        $day = substr($d['next_due_date'], 0, 10);
        $is = fn(string $key) => substr((string)($d[$key] ?? ''), 0, 10) === $day;
        $late = $day < date('Y-m-d');
        $today = $day === date('Y-m-d');
        $pick = fn(string $lateLabel, string $todayLabel, string $label) => $late ? $lateLabel : ($today ? $todayLabel : $label);
        $number = null;
        if ($is('promised_date') && self::promiseOpen($d)) {
            $kind = 'promise';
            $label = $pick('بەڵێنی شکاو', 'بەڵێنی ئەمڕۆ', 'بەڵێن');
            $amount = self::promiseLeft($d);
        } elseif ($is('next_installment_due_date')) {
            $kind = 'installment';
            $label = $pick('قیستی دواکەوتوو', 'قیستی ئەمڕۆ', 'قیستی داهاتوو');
            $amount = (float)$d['overdue_installment_amount'] ?: (float)$d['next_installment_amount'];
            $number = (int)$d['next_installment_number'];
        } else {
            $kind = 'receipt';
            $label = $pick('کاتی دانەوە بەسەرچوو', 'دانەوەی ئەمڕۆ', 'ڕۆژی دانەوە');
            $amount = (float)$d['normal_due_amount'];
        }
        return ['date' => $day, 'kind' => $kind, 'label' => $label, 'amount' => $amount, 'number' => $number, 'late' => $late, 'today' => $today];
    }

    /**
     * Has the follow-up day of this patient come, and is the patient still to be
     * called? The day after an agreed day the reason is «بەڵێنی شکاو», and it
     * still counts until somebody has called.
     */
    public static function followUpCame(array $d): bool {
        $day = substr((string)($d['next_follow_up'] ?? ''), 0, 10);
        return $day !== '' && $day <= date('Y-m-d') && in_array(self::callReason($d), ['follow_up', 'broken'], true);
    }

    /** How many such patients there are: the badge of the side menu, the same as the list's notice. */
    public function followUpsDue(?int $doctorId = null): int {
        $ids = array_column($this->db->fetchAll(
            "SELECT DISTINCT cl.patient_id FROM call_logs cl
             WHERE cl.next_follow_up <= CURDATE()
               AND cl.id = (SELECT l.id FROM call_logs l WHERE l.patient_id = cl.patient_id ORDER BY l.call_date DESC, l.id DESC LIMIT 1)"
        ), 'patient_id');
        if (!$ids) {
            return 0;
        }
        $rows = $this->getDebtors('', '', 'total_debt', 'DESC', '', '', '', '', '', $doctorId, 0, '', $ids);
        return count(array_filter($rows, [self::class, 'followUpCame']));
    }

    /** What is late by an agreed day, in one sentence; '' when nothing is. */
    public static function overdueText(array $d): string {
        $parts = [];
        if ((int)($d['overdue_installments'] ?? 0) > 0) {
            $parts[] = (int)$d['overdue_installments'] . ' قیستی دواکەوتووە: ' . number_format((float)$d['overdue_installment_amount']);
        }
        if ((float)($d['overdue_receipt_amount'] ?? 0) > 0) {
            $parts[] = 'دەبوو تا ' . date('Y/m/d', strtotime($d['next_normal_due_date'])) . ' ' . number_format((float)$d['overdue_receipt_amount']) . ' بدات';
        }
        return implode('، ', $parts);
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
             WHERE cl.call_date >= CURDATE() AND cl.channel = 'phone'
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
     * Money that came in on debts since a day: every approved receipt of the
     * counter, X-ray debts, and instalments of the old kind (without a receipt).
     * patient_debt_payments is only the cover sheet of such receipts, so adding
     * it here would count the same money twice.
     * @return array day (Y-m-d) => amount
     */
    public function collected(string $from, ?int $doctorId = null): array {
        $doctor = $doctorId !== null ? (int)$doctorId : 0;
        $mine = fn(string $case) => $doctor
            ? " AND EXISTS (SELECT 1 FROM cases c JOIN patient_folders pf ON pf.id = c.folder_id WHERE c.id = {$case} AND pf.doctor_id = {$doctor})" : '';
        $out = [];
        foreach ([
            "SELECT DATE(p.payment_date) AS day, SUM(p.amount) AS t FROM payments p
             WHERE p.status = 'approved' AND p.payment_date >= :m" . $mine('p.case_id') . ' GROUP BY day',
            'SELECT DATE(xp.created_at) AS day, SUM(xp.amount) AS t FROM xray_debt_payments xp
             WHERE xp.created_at >= :m' . ($doctor ? " AND EXISTS (SELECT 1 FROM patient_xray_debts d JOIN xray_requests xr ON xr.id = d.request_id
                   WHERE d.id = xp.debt_id AND xr.requested_by = {$doctor})" : '') . ' GROUP BY day',
            'SELECT DATE(ip.paid_at) AS day, SUM(ip.amount) AS t FROM installment_payments ip
             WHERE ip.payment_id IS NULL AND ip.paid_at >= :m'
                . ($doctor ? $mine('(SELECT pl.case_id FROM installment_plans pl WHERE pl.id = ip.plan_id)') : '') . ' GROUP BY day',
        ] as $sql) {
            try {
                foreach ($this->db->fetchAll($sql, ['m' => $from]) as $r) {
                    $out[$r['day']] = ($out[$r['day']] ?? 0.0) + (float)$r['t'];
                }
            } catch (Exception $e) { /* table optional */ }
        }
        ksort($out);
        return $out;
    }

    /**
     * Get statistics for dashboard
     */
    public function getStatistics() {
        $totals = PatientDebt::totals();
        $debtors = 'SELECT pd.patient_id FROM ' . PatientDebt::tableSql() . ' pd WHERE pd.total_debt > 0';
        $count = fn(string $sql) => (int)($this->db->fetch($sql)['n'] ?? 0);

        return [
            'total_debtors' => $totals['patients'],
            'total_debt' => $totals['total'],
            'called_today' => $count('SELECT COUNT(DISTINCT patient_id) AS n FROM call_logs WHERE channel = "phone" AND call_date >= CURDATE()'),
            'never_called' => $count("SELECT COUNT(*) AS n FROM ({$debtors}) d
                WHERE NOT EXISTS (SELECT 1 FROM call_logs cl WHERE cl.patient_id = d.patient_id)"),
            'follow_ups_due' => $this->followUpsDue(),
            'collected_month' => array_sum($this->collected(date('Y-m-01'))),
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
            "SELECT COALESCE(SUM(cl.channel = 'phone'), 0) AS calls,
                    COALESCE(SUM(cl.channel = 'desk'), 0) AS desk,
                    COUNT(DISTINCT cl.patient_id) AS patients,
                    SUM(CASE WHEN cl.channel = 'phone' AND cl.call_status NOT IN ('no_answer', 'busy', 'wrong_number') THEN 1 ELSE 0 END) AS answered,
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
                    SUM(cl.channel = 'phone') AS calls,
                    SUM(CASE WHEN cl.channel = 'phone' AND cl.call_status NOT IN ('no_answer', 'busy', 'wrong_number') THEN 1 ELSE 0 END) AS answered,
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
