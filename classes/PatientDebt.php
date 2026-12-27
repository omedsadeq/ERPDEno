<?php
/**
 * PatientDebt — قەرزی نەخۆش: the ONE place a debt is worked out.
 *
 *   قەرز = کەیسەکان + ئێکسڕەی + قەرزی کۆن (پێش سیستەم) − باڵانسی نەخۆش   (never below 0)
 *
 *   case     v_case_financial_summary.balance: each approved receipt after its
 *            discount, less everything paid on it.
 *   xray     what is left of X-ray debts the accountant agreed to (XrayManager).
 *   opening  patient_opening_balances: the debt from before this system.
 *   credit   patient_credits: money of the patient's the clinic still holds.
 *
 * What is left over below one dinar (a discount typed as 39,999.99) is no debt:
 * nobody can pay it, and it would keep the patient on the call list with «0».
 *
 * Every page, print, export and API that says what a patient owes reads it here,
 * so no two of them can say different numbers. Do NOT subtract the paid_amount
 * and discount_amount columns of cases / patient_folders from total_amount to
 * get a debt: they carry work that is not approved yet and miss the discount
 * written on a receipt.
 *
 * $doctorId limits the case and X-ray parts to that doctor's own work (what a
 * doctor may see). قەرزی کۆن and the credit belong to the patient, not to one
 * doctor, so they count in both.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/XrayManager.php';

class PatientDebt
{
    /** The smallest amount that is a debt, in dinars. */
    public const SMALLEST = 1;

    private const NOTHING = ['case' => 0.0, 'xray' => 0.0, 'opening' => 0.0, 'credit' => 0.0, 'gross' => 0.0, 'total' => 0.0];

    /**
     * A derived table with one row for each patient who has any of the parts:
     * (patient_id, case_debt, xray_debt, opening_debt, credit_balance, gross_debt, total_debt).
     *
     *     LEFT JOIN PatientDebt::tableSql() pd ON pd.patient_id = p.id
     *
     * It carries its own parentheses and takes no bound parameters.
     */
    public static function tableSql(?int $doctorId = null): string
    {
        $db = Database::getInstance();
        $caseScope = $doctorId !== null ? ' AND pdf.doctor_id = ' . (int)$doctorId : '';
        $xrayScope = $doctorId !== null ? ' AND pdx.requested_by = ' . (int)$doctorId : '';

        $parts = [
            "SELECT pdf.patient_id, pdv.balance AS c, 0 AS x, 0 AS o, 0 AS k
             FROM v_case_financial_summary pdv
             JOIN cases pdc ON pdc.id = pdv.case_id
             JOIN patient_folders pdf ON pdf.id = pdc.folder_id
             WHERE pdv.balance > 0{$caseScope}",
        ];
        $xrayLeft = 'pdx.final_amount';
        $xrayJoin = '';
        if ($db->tableExists('patient_xray_debts')) {
            $xrayLeft = XrayManager::remainingAmountSql('pdx', 'pdr');
            $xrayJoin = XrayManager::remainingAmountJoinSql('pdx', 'pdr');
        }
        $parts[] = "SELECT pdx.patient_id, 0, {$xrayLeft}, 0, 0
             FROM xray_requests pdx {$xrayJoin}
             WHERE " . XrayManager::debtWhereSql('pdx') . $xrayScope;
        // The patient's own parts, but only of the patients this doctor has.
        $mine = $doctorId === null ? '' : ' AND ' . self::doctorPatientSql('%s', (int)$doctorId);
        if ($db->tableExists('patient_opening_balances')) {
            $parts[] = 'SELECT pdo.patient_id, 0, 0, pdo.amount, 0 FROM patient_opening_balances pdo
                WHERE pdo.amount > 0' . sprintf($mine, 'pdo.patient_id');
        }
        if ($db->tableExists('patient_credits')) {
            $parts[] = 'SELECT pdk.patient_id, 0, 0, 0, pdk.balance FROM patient_credits pdk
                WHERE pdk.balance > 0' . sprintf($mine, 'pdk.patient_id');
        }

        return "(SELECT pdu.patient_id,
                    SUM(pdu.c) AS case_debt, SUM(pdu.x) AS xray_debt,
                    SUM(pdu.o) AS opening_debt, SUM(pdu.k) AS credit_balance,
                    SUM(pdu.c + pdu.x + pdu.o) AS gross_debt,
                    CASE WHEN SUM(pdu.c + pdu.x + pdu.o - pdu.k) < " . self::SMALLEST . " THEN 0
                         ELSE SUM(pdu.c + pdu.x + pdu.o - pdu.k) END AS total_debt
                 FROM (" . implode("\nUNION ALL\n", $parts) . ") pdu
                 GROUP BY pdu.patient_id)";
    }

    /** A doctor's patients: a folder with him, an X-ray he asked for, or one he registered. */
    private static function doctorPatientSql(string $patientCol, int $doctorId): string
    {
        return "$patientCol IN (SELECT patient_id FROM patient_folders WHERE doctor_id = $doctorId
                UNION SELECT patient_id FROM xray_requests WHERE requested_by = $doctorId
                UNION SELECT id FROM patients WHERE registered_by = $doctorId)";
    }

    /** One patient: ['case','xray','opening','credit','gross','total']. */
    public static function of(int $patientId, ?int $doctorId = null): array
    {
        return self::forPatients([$patientId], $doctorId)[$patientId];
    }

    /** Many patients in one query: patient id => the same array (zeros when nothing is owed). */
    public static function forPatients(array $patientIds, ?int $doctorId = null): array
    {
        $ids = array_values(array_unique(array_map('intval', $patientIds)));
        $out = array_fill_keys($ids, self::NOTHING);
        if (!$ids) {
            return $out;
        }
        $rows = Database::getInstance()->fetchAll(
            'SELECT * FROM ' . self::tableSql($doctorId) . ' pd WHERE pd.patient_id IN (' . implode(',', $ids) . ')'
        );
        foreach ($rows as $row) {
            $out[(int)$row['patient_id']] = self::shape($row);
        }
        return $out;
    }

    /**
     * Everybody's debt added up. Each patient is floored at 0 first, so one
     * patient's spare credit never hides another patient's debt.
     * @return array ['patients','case','xray','opening','credit','total']
     */
    public static function totals(?int $doctorId = null, ?array $patientIds = null): array
    {
        $in = '';
        if ($patientIds !== null) {
            $ids = array_map('intval', $patientIds);
            $in = ' AND pd.patient_id IN (' . ($ids ? implode(',', $ids) : '0') . ')';
        }
        $row = Database::getInstance()->fetch(
            'SELECT COUNT(*) AS patients, COALESCE(SUM(pd.case_debt),0) AS c, COALESCE(SUM(pd.xray_debt),0) AS x,
                    COALESCE(SUM(pd.opening_debt),0) AS o, COALESCE(SUM(pd.credit_balance),0) AS k,
                    COALESCE(SUM(pd.total_debt),0) AS t
             FROM ' . self::tableSql($doctorId) . " pd WHERE pd.total_debt > 0{$in}"
        );
        return [
            'patients' => (int)$row['patients'], 'case' => (float)$row['c'], 'xray' => (float)$row['x'],
            'opening' => (float)$row['o'], 'credit' => (float)$row['k'], 'total' => (float)$row['t'],
        ];
    }

    /**
     * What was charged and what was paid, so that  total − paid = gross debt:
     * approved receipts after their discount, X-rays that are paid or a debt,
     * and قەرزی کۆن. patient id => ['total', 'paid'].
     */
    public static function billed(array $patientIds, ?int $doctorId = null): array
    {
        $ids = array_values(array_unique(array_map('intval', $patientIds)));
        $out = array_fill_keys($ids, ['total' => 0.0, 'paid' => 0.0]);
        if (!$ids) {
            return $out;
        }
        $db = Database::getInstance();
        $in = implode(',', $ids);
        $add = function (array $rows) use (&$out) {
            foreach ($rows as $row) {
                $out[(int)$row['patient_id']]['total'] += (float)$row['total'];
                $out[(int)$row['patient_id']]['paid'] += (float)$row['total'] - (float)$row['owed'];
            }
        };
        $add($db->fetchAll(
            "SELECT pf.patient_id, SUM(v.approved_amount) AS total, SUM(v.balance) AS owed
             FROM v_case_financial_summary v
             JOIN cases c ON c.id = v.case_id
             JOIN patient_folders pf ON pf.id = c.folder_id
             WHERE pf.patient_id IN ($in)" . ($doctorId !== null ? ' AND pf.doctor_id = ' . (int)$doctorId : '') . '
             GROUP BY pf.patient_id'
        ));
        $debts = $db->tableExists('patient_xray_debts');
        $left = $debts ? XrayManager::remainingAmountSql('xr', 'pxd') : 'xr.final_amount';
        $add($db->fetchAll(
            "SELECT xr.patient_id, SUM(xr.final_amount) AS total,
                    SUM(CASE WHEN xr.payment_status = 'paid' THEN 0 ELSE {$left} END) AS owed
             FROM xray_requests xr " . ($debts ? XrayManager::remainingAmountJoinSql('xr', 'pxd') : '') . "
             WHERE xr.patient_id IN ($in) AND xr.status <> 'cancelled'
               AND xr.payment_status IN ('paid'," . XrayManager::debtStatusSqlList() . ')'
               . ($doctorId !== null ? ' AND xr.requested_by = ' . (int)$doctorId : '') . '
             GROUP BY xr.patient_id'
        ));
        if ($db->tableExists('patient_opening_balances')) {
            $add($db->fetchAll(
                "SELECT patient_id, amount AS total, amount AS owed
                 FROM patient_opening_balances WHERE amount > 0 AND patient_id IN ($in)"
            ));
        }
        return $out;
    }

    /**
     * What is left on each case: case id => ['approved','paid','discount','balance'],
     * the figures v_case_financial_summary (and so the debt) is made of.
     */
    public static function byCase(array $caseIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $caseIds)));
        $out = array_fill_keys($ids, ['approved' => 0.0, 'paid' => 0.0, 'discount' => 0.0, 'balance' => 0.0]);
        if (!$ids) {
            return $out;
        }
        foreach (Database::getInstance()->fetchAll(
            'SELECT case_id, approved_amount, paid_amount, total_discount, balance
             FROM v_case_financial_summary WHERE case_id IN (' . implode(',', $ids) . ')'
        ) as $row) {
            $out[(int)$row['case_id']] = [
                'approved' => (float)$row['approved_amount'], 'paid' => (float)$row['paid_amount'],
                'discount' => (float)$row['total_discount'], 'balance' => (float)$row['balance'],
            ];
        }
        return $out;
    }

    /** What is left on each folder: folder id => debt (the sum of its cases). */
    public static function byFolder(array $folderIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $folderIds)));
        $out = array_fill_keys($ids, 0.0);
        if (!$ids) {
            return $out;
        }
        foreach (Database::getInstance()->fetchAll(
            'SELECT c.folder_id, SUM(v.balance) AS debt
             FROM cases c JOIN v_case_financial_summary v ON v.case_id = c.id
             WHERE c.folder_id IN (' . implode(',', $ids) . ') GROUP BY c.folder_id'
        ) as $row) {
            $out[(int)$row['folder_id']] = (float)$row['debt'];
        }
        return $out;
    }

    /**
     * Everybody who owes something, biggest debt first — the rows of the debt list
     * and its Excel / PDF. On top of the debt and its parts each row has:
     *   billed_total, billed_paid        see billed()
     *   plans, plan_left                 running installment plans and what is left on them
     *   overdue_count, overdue_amount    instalments whose day has passed
     *   works, works_done                see workState()
     */
    public static function debtorList(?int $doctorId = null): array
    {
        require_once __DIR__ . '/Installment.php';
        $db = Database::getInstance();
        $rows = $db->fetchAll(
            'SELECT p.id, p.patient_code, p.full_name, p.phone, p.phone2, pd.*
             FROM ' . self::tableSql($doctorId) . ' pd
             JOIN patients p ON p.id = pd.patient_id
             WHERE pd.total_debt > 0
             ORDER BY pd.total_debt DESC, p.id'
        );
        $ids = array_column($rows, 'id');
        $billed = self::billed($ids, $doctorId);
        $works = self::workState($ids, $doctorId);

        $due = Installment::rowDueSql('isch');
        $plans = [];
        foreach ($db->fetchAll(
            "SELECT pf.patient_id, COUNT(DISTINCT ip.id) AS plans, COALESCE(SUM({$due}), 0) AS plan_left,
                    COALESCE(SUM(isch.due_date < CURDATE() AND {$due} > 0.009), 0) AS overdue_count,
                    COALESCE(SUM(CASE WHEN isch.due_date < CURDATE() THEN {$due} ELSE 0 END), 0) AS overdue_amount
             FROM installment_plans ip
             JOIN cases c ON c.id = ip.case_id
             JOIN patient_folders pf ON pf.id = c.folder_id
             LEFT JOIN installment_schedule isch ON isch.plan_id = ip.id
             WHERE ip.status = 'active'" . ($doctorId !== null ? ' AND pf.doctor_id = ' . (int)$doctorId : '') . '
             GROUP BY pf.patient_id'
        ) as $plan) {
            $plans[(int)$plan['patient_id']] = $plan;
        }

        foreach ($rows as &$row) {
            $id = (int)$row['id'];
            $plan = $plans[$id] ?? null;
            $row += [
                'billed_total' => $billed[$id]['total'], 'billed_paid' => $billed[$id]['paid'],
                'plans' => (int)($plan['plans'] ?? 0), 'plan_left' => (float)($plan['plan_left'] ?? 0),
                'overdue_count' => (int)($plan['overdue_count'] ?? 0), 'overdue_amount' => (float)($plan['overdue_amount'] ?? 0),
                'works' => $works[$id]['works'], 'works_done' => $works[$id]['done'],
            ];
        }
        return $rows;
    }

    /**
     * How much of the work behind a patient's case debt has the ✓ of «ئیشی
     * تەواوبوو»: patient id => ['works', 'done']. Only to filter a list by — it
     * never changes what is owed. Work without a ✓ may be unfinished or just not
     * marked, so call it «✓ی بۆ نەکراوە», not «نەکراو».
     */
    public static function workState(array $patientIds, ?int $doctorId = null): array
    {
        $ids = array_values(array_unique(array_map('intval', $patientIds)));
        $out = array_fill_keys($ids, ['works' => 0, 'done' => 0]);
        if (!$ids) {
            return $out;
        }
        foreach (Database::getInstance()->fetchAll(
            "SELECT pf.patient_id, COUNT(*) AS works, SUM(ct.done_at IS NOT NULL OR ct.status = 'completed') AS done
             FROM case_treatments ct
             JOIN v_case_financial_summary v ON v.case_id = ct.case_id AND v.balance > 0
             JOIN cases c ON c.id = ct.case_id
             JOIN patient_folders pf ON pf.id = c.folder_id
             WHERE ct.status <> 'cancelled' AND pf.patient_id IN (" . implode(',', $ids) . ')'
               . ($doctorId !== null ? ' AND pf.doctor_id = ' . (int)$doctorId : '') . '
             GROUP BY pf.patient_id'
        ) as $row) {
            $out[(int)$row['patient_id']] = ['works' => (int)$row['works'], 'done' => (int)$row['done']];
        }
        return $out;
    }

    /**
     * What a debt is made of, in words («کەیس: 40,000 + ئێکسڕەی: 5,000»); '' when
     * it is all case work and there is nothing to explain. Takes of() or a list row.
     */
    public static function partsText(array $debt): string
    {
        $parts = [];
        foreach ([['case', 'case_debt', 'کەیس'], ['xray', 'xray_debt', 'ئێکسڕەی'], ['opening', 'opening_debt', 'قەرزی کۆن']] as [$k, $col, $label]) {
            $amount = (float)($debt[$k] ?? $debt[$col] ?? 0);
            if ($amount > 0.009) {
                $parts[] = $label . ': ' . number_format($amount);
            }
        }
        $credit = (float)($debt['credit'] ?? $debt['credit_balance'] ?? 0);
        if (count($parts) < 2 && $credit <= 0.009 && (float)($debt['case'] ?? $debt['case_debt'] ?? 0) > 0.009) {
            return '';
        }
        return implode(' + ', $parts) . ($credit > 0.009 ? ' − باڵانس: ' . number_format($credit) : '');
    }

    private static function shape(array $row): array
    {
        return [
            'case' => (float)$row['case_debt'], 'xray' => (float)$row['xray_debt'],
            'opening' => (float)$row['opening_debt'], 'credit' => (float)$row['credit_balance'],
            'gross' => (float)$row['gross_debt'], 'total' => (float)$row['total_debt'],
        ];
    }
}
