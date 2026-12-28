<?php
/**
 * DebtOverview — پوختەی قەرز: the clinic's debts on one page.
 *
 * Only gathers. The debt is PatientDebt's, the days and promises are
 * DebtCollection's, what is late or agreed is said as the front desk reads it
 * (DebtAlert), and the age of the debt is DebtAgeing's, so a figure here is the
 * figure of the page it opens.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/DebtAgeing.php';
require_once __DIR__ . '/DebtAlert.php';
require_once __DIR__ . '/DebtCollection.php';

class DebtOverview
{
    /** What is agreed with a debtor: code => [name, icon]. The codes are DebtAlert's tones. */
    public const STATES = [
        'late'   => ['دواکەوتوون', 'fa-exclamation-circle'],
        'today'  => ['ئەمڕۆ دەیدەن', 'fa-hand-holding-usd'],
        'agreed' => ['ڕۆژێکی داهاتوویان هەیە', 'fa-calendar-check'],
        'open'   => ['هیچ ڕۆژێکیان نییە', 'fa-calendar-plus'],
    ];

    /**
     * $doctorId: a restricted doctor, only the debt on their own work.
     *
     * [
     *   'patients', 'total'
     *   'ageing'    => DebtAgeing::totals()
     *   'states'    => state => ['patients', 'debt', 'due' (late and today: what should be in by now), 'lines']
     *   'coming'    => lines of the debtors who are here now or have an appointment today
     *   'collected' => collected()
     * ]
     * A line is ['alert' => DebtAlert::fromRow(), 'due', 'here', 'time', 'doctor'].
     */
    public static function build(?int $doctorId = null): array
    {
        $dc = new DebtCollection();
        $rows = $dc->getDebtors('', '', 'total_debt', 'DESC', '', '', '', '', '', $doctorId);
        $states = array_fill_keys(array_keys(self::STATES), ['patients' => 0, 'debt' => 0.0, 'due' => 0.0, 'lines' => []]);
        $coming = [];
        $today = date('Y-m-d');
        foreach ($rows as $d) {
            $alert = DebtAlert::fromRow($d);
            $comesToday = $d['next_visit'] === $today;
            // What an appointment of today says will be brought counts as due too.
            $due = in_array($alert['tone'], ['late', 'today'], true)
                ? max(DebtCollection::dueNow($d), $comesToday ? min((float)$d['visit_promised'], (float)$d['total_debt']) : 0.0) : 0.0;
            $line = ['alert' => $alert, 'due' => $due, 'here' => (bool)$d['in_clinic'],
                'time' => $comesToday ? (string)$d['next_visit_time'] : '', 'doctor' => $comesToday ? (string)$d['next_visit_doctor'] : ''];
            $state = &$states[$alert['tone']];
            $state['patients']++;
            $state['debt'] += (float)$d['total_debt'];
            $state['due'] += $due;
            if ($due > 0) {
                $state['lines'][] = $line;
            }
            unset($state);
            if ($d['in_clinic'] || $comesToday) {
                $coming[] = $line;
            }
        }
        foreach ($states as &$state) {
            usort($state['lines'], fn($a, $b) => $b['due'] <=> $a['due']);
        }
        unset($state);
        usort($coming, fn($a, $b) => [!$a['here'], $a['time']] <=> [!$b['here'], $b['time']]);

        return [
            'patients' => count($rows),
            'total' => array_sum(array_column($rows, 'total_debt')),
            'ageing' => DebtAgeing::totals(DebtAgeing::split($rows)),
            'states' => $states,
            'coming' => $coming,
            'collected' => self::collected($dc, $doctorId),
        ];
    }

    /**
     * Money that came in on debts: ['today', 'month', 'last' (the whole month before),
     * 'last_so_far' (the month before, up to the same day), 'months' => ['YYYY-MM' => amount], six of them].
     */
    private static function collected(DebtCollection $dc, ?int $doctorId): array
    {
        $first = date('Y-m-01');
        $months = [];
        for ($i = 5; $i >= 0; $i--) {
            $months[date('Y-m', strtotime("$first -$i months"))] = 0.0;
        }
        $lastMonth = date('Y-m', strtotime("$first -1 month"));
        $out = ['today' => 0.0, 'month' => 0.0, 'last' => 0.0, 'last_so_far' => 0.0];
        foreach ($dc->collected(array_key_first($months) . '-01', $doctorId) as $day => $amount) {
            $month = substr($day, 0, 7);
            if (!isset($months[$month])) {
                continue; // dated in a month still to come
            }
            $months[$month] += $amount;
            if ($day === date('Y-m-d')) {
                $out['today'] += $amount;
            }
            if ($month === $lastMonth && substr($day, 8) <= date('d')) {
                $out['last_so_far'] += $amount;
            }
        }
        $out['month'] = $months[date('Y-m')];
        $out['last'] = $months[$lastMonth];
        return $out + ['months' => $months];
    }

    /**
     * Money that is written down but not decided yet, so the debt does not know it:
     * ['plans' => n, 'payments' => [n, amount], 'receipts' => [n, amount]].
     *   plans     instalments a doctor sent and the accountant did not approve
     *   payments  money requests not approved: the debt still counts it as unpaid
     *   receipts  work not sent to the accountant, or sent back: not a debt yet
     */
    public static function undecided(): array
    {
        $db = Database::getInstance();
        $pair = fn(string $sql) => array_map('floatval', array_values($db->fetch($sql)));
        return [
            'plans' => (int)$db->fetch("SELECT COUNT(*) AS n FROM installment_plans WHERE status = 'pending'")['n'],
            'payments' => $pair("SELECT COUNT(*), COALESCE(SUM(amount), 0) FROM payments WHERE status = 'pending'"),
            'receipts' => $pair("SELECT COUNT(*), COALESCE(SUM(x.owed), 0) FROM (
                    SELECT GREATEST(0, ci.total_amount - ci.discount_amount) - GREATEST(0, COALESCE(ci.draft_received_amount, 0))
                           - GREATEST(0, COALESCE(ci.prior_paid_amount, 0)) - GREATEST(0, COALESCE(ci.advance_paid_amount, 0)) AS owed
                    FROM case_invoices ci WHERE ci.accounting_status IN ('draft', 'returned')) x
                WHERE x.owed >= " . PatientDebt::SMALLEST),
        ];
    }
}
