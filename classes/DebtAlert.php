<?php
/**
 * DebtAlert
 * ئاگادارکردنەوەی قەرز — who owes money, said at the moment the patient is here.
 *
 * The waiting room, the new-visit window, the appointments and the debt window
 * (includes/debt_window.php) all read it. It works nothing out by itself: the debt
 * is PatientDebt's and the promises, instalments and agreed days are
 * DebtCollection's, so the front desk and the call list say the same thing.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/DebtCollection.php';
require_once __DIR__ . '/Permission.php';

class DebtAlert {

    /** Is this user told about debts when a patient comes? The admin decides it per role (action.debt_alert). */
    public static function allowed(): bool
    {
        return Permission::getInstance()->can('action.debt_alert');
    }

    /** May this user open the debt window of a patient and write the agreed day? */
    public static function mayOpen(): bool
    {
        $permission = Permission::getInstance();
        return $permission->can('action.debt_alert') || $permission->can('page.debts') || $permission->can('page.debt_collection');
    }

    /** Taking money is the front desk's job (api/debt_payment.php refuses the others). */
    public static function canTakeMoney(Auth $auth): bool
    {
        return $auth->isAdmin() || $auth->isAccountant() || $auth->isReceptionist();
    }

    /**
     * The debtors among these patients. Who owes nothing is not in the result.
     *
     * patient id => ['id', 'name', 'code', 'phone', 'debt', 'parts',
     *   'tone'  => 'late'   an agreed day passed, a promise was broken
     *              'today'  the money is due today, or was said to be brought today
     *              'agreed' a day is agreed and has not come: nothing to ask for yet
     *              'open'   no day was ever agreed
     *   'lines' => [['icon', 'tone', 'text']], what the front desk has to know
     *   'day'   => the next agreed day, or null]
     * $doctorId: a restricted doctor sees the debt on their own work only.
     */
    public static function forPatients(array $patientIds, ?int $doctorId = null): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $patientIds))));
        if (!$ids) return [];
        $out = [];
        foreach ((new DebtCollection())->getDebtors('', '', 'total_debt', 'DESC', '', '', '', '', '', $doctorId, 0, '', $ids) as $row) {
            $out[(int)$row['patient_id']] = self::fromRow($row);
        }
        return $out;
    }

    /** The same for one row of DebtCollection::getDebtors(). */
    public static function fromRow(array $d): array
    {
        $today = date('Y-m-d');
        $day = fn($date) => date('Y/m/d', strtotime((string)$date));
        $lines = [];
        $late = $due = $agreed = false;

        $promise = DebtCollection::promiseState($d);
        if (($text = DebtCollection::promiseText($d)) !== '') {
            $late = $promise === 'broken';
            $due = $promise === 'today';
            $agreed = $promise === 'waiting';
            $lines[] = ['icon' => $late ? 'fa-handshake-slash' : 'fa-handshake', 'tone' => $late ? 'late' : ($due ? 'today' : 'agreed'), 'text' => $text];
        }
        if (($text = DebtCollection::overdueText($d)) !== '') {
            // a promise for a later day was accepted: what is late waits for it
            $waits = $promise === 'waiting' || $promise === 'today';
            $late = $late || !$waits;
            $lines[] = ['icon' => 'fa-exclamation-circle', 'tone' => $waits ? 'agreed' : 'late', 'text' => $text];
        } else {
            foreach ([
                ['next_installment_due_date', 'next_installment_amount', 'قیستی داهاتوو', 'قیستی ئەمڕۆ'],
                ['next_normal_due_date', 'normal_due_amount', 'ڕۆژی دانەوەی دیاریکراو', 'ئەمڕۆ ڕۆژی دانەوەیەتی'],
            ] as [$dateKey, $amountKey, $label, $todayLabel]) {
                if (empty($d[$dateKey])) continue;
                $isToday = substr($d[$dateKey], 0, 10) === $today;
                $due = $due || $isToday;
                $agreed = true;
                $lines[] = ['icon' => 'fa-calendar-check', 'tone' => $isToday ? 'today' : 'agreed',
                    'text' => ($isToday ? $todayLabel : $label) . ': ' . number_format((float)$d[$amountKey]) . ($isToday ? '' : ' لە ' . $day($d[$dateKey]))];
            }
        }
        if (!empty($d['visit_promised']) && $d['next_visit'] === $today) {
            $due = true;
            $lines[] = ['icon' => 'fa-hand-holding-usd', 'tone' => 'today',
                'text' => 'لە مەوعیدەکەدا نووسراوە ئەمڕۆ ' . number_format($d['visit_promised']) . ' دەهێنێت'];
        }
        if (!$lines) {
            $lines[] = ['icon' => 'fa-calendar-plus', 'tone' => 'open', 'text' => 'هێشتا ڕۆژی دانەوەی دیاری نەکراوە'];
        }

        [$lastPay, $hint] = DebtCollection::lastPaymentText($d);
        $lines[] = ['icon' => 'fa-receipt', 'tone' => '',
            'text' => $lastPay !== '' ? 'دوایین پارەدان: ' . $lastPay . ($hint !== '' && empty($d['last_payment_prior']) ? " ({$hint})" : '') : 'هێشتا هیچ پارەیەکی نەداوە'];
        if (($d['last_call_status'] ?? '') === 'wrong_number') {
            $lines[] = ['icon' => 'fa-phone-slash', 'tone' => 'today', 'text' => 'ژمارەی مۆبایلەکەی هەڵەیە، ژمارەی دروستی لێ وەربگرە'];
        }

        return [
            'id' => (int)$d['patient_id'],
            'name' => (string)$d['patient_name'],
            'code' => (string)$d['patient_code'],
            'phone' => (string)$d['phone'],
            'debt' => (float)$d['total_debt'],
            'parts' => PatientDebt::partsText($d),
            'tone' => $late ? 'late' : ($due ? 'today' : ($agreed ? 'agreed' : 'open')),
            'lines' => $lines,
            'day' => $d['next_due_date'],
        ];
    }

    /** The debt as a small button beside a name; it opens the debt window. '' for no debt. */
    public static function chip(?array $alert): string
    {
        if (!$alert) return '';
        return '<button type="button" class="debt-chip is-' . $alert['tone'] . '" onclick="event.stopPropagation(); openDebtWindow(' . $alert['id'] . ')"'
            . ' title="' . htmlspecialchars(implode("\n", array_column($alert['lines'], 'text'))) . '">'
            . '<i class="fas fa-hand-holding-usd"></i> قەرز ' . number_format($alert['debt']) . '</button>';
    }

    /**
     * The patient said at the clinic when the debt will be paid. Kept as the
     * patient's last word (call_logs, channel 'desk'), so it takes the place of
     * every day agreed before it, and the call list follows it.
     *
     * @return string|null what is wrong, or null when it was written
     */
    public static function agreeDay(int $patientId, int $userId, string $date, string $amount, string $note, ?int $doctorId = null): ?string
    {
        $debt = PatientDebt::of($patientId, $doctorId)['total'];
        if ($debt <= 0) {
            return 'ئەم نەخۆشە هیچ قەرزێکی نییە';
        }
        $parts = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) ? $m : null;
        if (!$parts || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            return 'ڕۆژی دانەوە هەڵبژێرە';
        }
        if ($date < date('Y-m-d') || $date > date('Y-m-d', strtotime('+2 years'))) {
            return 'ڕۆژی دانەوە دەبێت لە ئەمڕۆوە بێت تا دوو ساڵی تر';
        }
        $amount = str_replace(',', '', trim($amount));
        if ($amount !== '' && (!is_numeric($amount) || (float)$amount <= 0)) {
            return 'بڕی پارە نادروستە';
        }
        if ($amount !== '' && (float)$amount > $debt + 0.009) {
            return 'بڕەکە لە قەرزەکە زیاترە. قەرزی ئێستا ' . number_format($debt) . 'ە';
        }

        $logId = (new DebtCollection())->logCall($patientId, $userId, 'promised_to_pay', mb_substr(trim($note), 0, 1000),
            $date, $amount !== '' ? $amount : null, $date, 'desk');
        AuditLog::log('debt_day_agreed', 'call_logs', $logId, null,
            ['patient_id' => $patientId, 'promised_date' => $date, 'promised_amount' => $amount !== '' ? (float)$amount : null, 'debt' => $debt], $userId);
        return null;
    }
}
