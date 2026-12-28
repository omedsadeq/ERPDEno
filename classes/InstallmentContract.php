<?php
/**
 * InstallmentContract — گرێبەستی قیست: what the patient signs when a debt is put on
 * instalments. Read-only: the plan, its days and its figures are Installment's.
 * The sheet itself is cases/installment-contract.php.
 *
 * Its points are the clinic's own words (debt-settings.php), one on each line, and
 * may carry the TOKENS below.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Branding.php';
require_once __DIR__ . '/Installment.php';
require_once __DIR__ . '/Settings.php';

class InstallmentContract
{
    public const CLAUSES_KEY = 'installment_contract_clauses';
    public const MAX_CLAUSES = 20;

    public const DEFAULT_CLAUSES = [
        'نەخۆش ڕازییە بڕی {بڕ} دینار بە {ژمارە} قیست بداتەوە، هەر قیستێک لەو ڕۆژەی کە لە خشتەی سەرەوەدا نووسراوە.',
        'ئەگەر نەخۆش نەیتوانی قیستێک لە ڕۆژی خۆیدا بدات، پێش ئەو ڕۆژە ئاگاداری کلینیک دەکاتەوە بۆ ئەوەی ڕۆژێکی تر دیاری بکرێت.',
        'نەخۆش دەتوانێت پێش کاتی خۆی قیستێک یان هەموو پارەی ماوە بداتەوە.',
        'بۆ هەر پارەیەک کە دەدرێت کلینیک قەبزی فەرمی دەدات، و نەخۆش قەبزەکان لای خۆی دەپارێزێت.',
        'ئەم گرێبەستە دوو دانەی لێ چاپ دەکرێت: یەکێک بۆ نەخۆش و یەکێک بۆ کلینیک.',
    ];

    /** token => what it becomes on the sheet. */
    public const TOKENS = [
        '{نەخۆش}'  => 'ناوی نەخۆش',
        '{بڕ}'     => 'ئەو بڕەی دەکەوێتە سەر قیست',
        '{ژمارە}'  => 'ژمارەی قیستەکان',
        '{یەکەم}'  => 'ڕۆژی قیستی یەکەم',
        '{دوایین}' => 'ڕۆژی دوایین قیست',
        '{کلینیک}' => 'ناوی کلینیک',
    ];

    /** The points as the clinic wrote them. @return string[] */
    public static function clauses(): array
    {
        return self::lines((string)Settings::get(self::CLAUSES_KEY)) ?: self::DEFAULT_CLAUSES;
    }

    /** One point on each line; empty lines and a number typed before a point are dropped. @return string[] */
    public static function lines(string $text): array
    {
        $lines = array_map(fn($l) => trim(preg_replace('/^\s*(?:[0-9٠-٩]{1,2}\s*[-.)ـ]|[-•*])\s*/u', '', $l)), preg_split('/\R/u', $text) ?: []);
        return array_slice(array_values(array_filter($lines, 'strlen')), 0, self::MAX_CLAUSES);
    }

    /**
     * Everything the sheet says about a plan, or null when it has no schedule to
     * sign yet: a proposal the accountant did not approve, a cancelled plan.
     *
     * ['plan_id', 'date', 'patient' => [name, code, phone, phone2, address], 'doctor', 'case_no', 'invoice_no',
     *  'total', 'down', 'on_plan' (total − down), 'left' (now), 'paid', 'waived', 'started' (money or a change since),
     *  'rows' => [['no', 'date', 'amount', 'state' => ''|paid|partial|skipped|moved, 'paid', 'paid_on']], 'clauses']
     */
    public static function forPlan(int $planId): ?array
    {
        $db = Database::getInstance();
        $p = $db->fetch(
            "SELECT ip.id, ip.case_id, ip.status, ip.approved_at, ip.created_at, c.case_number, ci.invoice_no,
                    pt.full_name, pt.patient_code, pt.phone, pt.phone2, pt.address, pt.city, u.full_name AS doctor
             FROM installment_plans ip
             JOIN cases c ON c.id = ip.case_id
             JOIN patient_folders pf ON pf.id = c.folder_id
             JOIN patients pt ON pt.id = pf.patient_id
             LEFT JOIN users u ON u.id = pf.doctor_id
             LEFT JOIN case_invoices ci ON ci.id = ip.invoice_id
             WHERE ip.id = ?",
            [$planId]
        );
        if (!$p || !in_array($p['status'], ['active', 'completed'], true)) {
            return null;
        }
        $s = (new Installment())->getPlanSummary($planId);
        $rows = array_map(fn($r) => [
            'no' => (int)$r['installment_number'], 'date' => $r['due_date'], 'amount' => (float)$r['amount'],
            // a month put off (skipMonth) stays in the list with nothing left to pay on it
            'state' => (float)$r['amount'] <= 0.009 ? 'moved' : (in_array($r['dynamic_status'], ['paid', 'partial', 'skipped'], true) ? $r['dynamic_status'] : ''),
            'paid' => (float)$r['dynamic_paid'], 'paid_on' => $r['dynamic_paid_date'],
        ], $s['schedule']);
        if (!$rows) {
            return null;
        }
        $sheet = [
            'plan_id' => (int)$p['id'],
            'date' => substr((string)($p['approved_at'] ?: $p['created_at']), 0, 10),
            'patient' => ['name' => (string)$p['full_name'], 'code' => (string)$p['patient_code'], 'phone' => (string)$p['phone'],
                'phone2' => (string)$p['phone2'], 'address' => implode('، ', array_filter([trim((string)$p['city']), trim((string)$p['address'])], 'strlen'))],
            'doctor' => (string)$p['doctor'], 'case_no' => (string)$p['case_number'], 'invoice_no' => (string)$p['invoice_no'],
            'total' => (float)$s['total_amount'], 'down' => (float)$s['down_payment'],
            'on_plan' => max(0.0, (float)$s['total_amount'] - (float)$s['down_payment']),
            'left' => (float)$s['remaining_balance'], 'paid' => (float)$s['total_paid_installments'], 'waived' => (float)$s['waived_amount'],
            'rows' => $rows,
        ];
        $sheet['started'] = $sheet['paid'] > 0.009 || $sheet['waived'] > 0.009;
        return $sheet + ['clauses' => self::fill(self::clauses(), $sheet)];
    }

    /** A made-up plan, to see the sheet from the settings page. */
    public static function sample(): array
    {
        $rows = [];
        for ($i = 1; $i <= 6; $i++) {
            $rows[] = ['no' => $i, 'date' => Installment::monthsLater(date('Y-m-d'), $i), 'amount' => 150000.0, 'state' => '', 'paid' => 0.0, 'paid_on' => null];
        }
        $sheet = [
            'plan_id' => 0, 'date' => date('Y-m-d'),
            'patient' => ['name' => 'ناوی نەخۆش', 'code' => 'P000000', 'phone' => '0750 000 0000', 'phone2' => '', 'address' => ''],
            'doctor' => 'ناوی دکتۆر', 'case_no' => '', 'invoice_no' => '',
            'total' => 1000000.0, 'down' => 100000.0, 'on_plan' => 900000.0, 'left' => 900000.0, 'paid' => 0.0, 'waived' => 0.0,
            'started' => false, 'rows' => $rows,
        ];
        return $sheet + ['clauses' => self::fill(self::clauses(), $sheet)];
    }

    private static function fill(array $clauses, array $sheet): array
    {
        $day = fn($d) => date('Y/m/d', strtotime($d));
        $agreed = array_values(array_filter($sheet['rows'], fn($r) => $r['state'] !== 'moved')) ?: $sheet['rows'];
        $with = [
            '{نەخۆش}' => $sheet['patient']['name'], '{بڕ}' => number_format($sheet['on_plan']), '{ژمارە}' => (string)count($agreed),
            '{یەکەم}' => $day($agreed[0]['date']), '{دوایین}' => $day(end($agreed)['date']), '{کلینیک}' => Branding::printName(),
        ];
        return array_map(fn($c) => strtr($c, $with), $clauses);
    }
}
