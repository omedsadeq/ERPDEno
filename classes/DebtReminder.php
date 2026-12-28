<?php
/**
 * DebtReminder — بیرخستنەوەی قیست: the WhatsApp message some days before the
 * patient is to pay.
 *
 * Who is reminded, of what and of how much comes from DebtCollection (the same
 * instalments, pay-back days and promises the call list knows). The message opens
 * ready in WhatsApp (classes/WhatsApp.php) and a person sends it; debt_reminders
 * keeps who did, so nobody writes to the same patient twice.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Branding.php';
require_once __DIR__ . '/DebtCollection.php';
require_once __DIR__ . '/Permission.php';
require_once __DIR__ . '/Settings.php';
require_once __DIR__ . '/WhatsApp.php';

class DebtReminder
{
    public const DAYS_KEY = 'debt_reminder_days';
    public const TEXT_KEY = 'debt_reminder_text';
    public const DEFAULT_DAYS = 3;
    public const MAX_DAYS = 14;

    public const DEFAULT_TEXT = "سڵاو {ناو}،\nبیرت دەخەینەوە کە {چی} ڕۆژی {بەروار}ـە.\nبڕ: {بڕ} دینار.\nئەگەر پێشتر داوتە، ئەم نامەیە پشتگوێ بخە.\nسوپاس، {کلینیک}\n{تەلەفۆن}";

    /** What may stand in the message: token => what it becomes. */
    public const TOKENS = [
        '{ناو}'     => 'ناوی نەخۆش',
        '{چی}'      => 'کاتی قیستەکە یان کاتی دانەوەی پارەکە',
        '{بڕ}'      => 'بڕی پارە',
        '{بەروار}'  => 'ڕۆژی دانەوە',
        '{کلینیک}'  => 'ناوی کلینیک',
        '{تەلەفۆن}' => 'تەلەفۆنی کلینیک',
    ];

    /** Who writes to patients about a debt: the people of the call list. */
    public static function allowed(): bool
    {
        return Permission::getInstance()->can('page.debt_collection');
    }

    /** How many days before the agreed day a patient is reminded. */
    public static function days(): int
    {
        return max(1, min(self::MAX_DAYS, Settings::getInt(self::DAYS_KEY, self::DEFAULT_DAYS)));
    }

    public static function text(): string
    {
        return trim((string)Settings::get(self::TEXT_KEY)) ?: self::DEFAULT_TEXT;
    }

    /**
     * Everybody who is to pay from today until days() from now, the nearest first;
     * one line for a patient and a day.
     *
     * A promise is the patient's last word: an instalment before the promised day
     * waits for it and is not reminded of. Who was taken off the call list is not
     * written to either.
     *
     * [['patient_id', 'name', 'code', 'date', 'what', 'amount' (0: not agreed), 'debt',
     *   'kind' ('قیستی 3', 'بەڵێن', 'ڕۆژی دانەوە'), 'days' (0 = today), 'number' ('' = no WhatsApp), 'phone', 'text',
     *   'sent' => null | ['id', 'at', 'by']]]
     */
    public static function due(?int $doctorId = null, ?int $onlyPatient = null): array
    {
        $dc = new DebtCollection();
        $from = date('Y-m-d');
        $to = date('Y-m-d', strtotime('+' . self::days() . ' days'));
        $agreed = $dc->agreedDays($from, $to, $doctorId);
        $ids = array_unique(array_merge(array_map('intval', array_column($agreed, 'patient_id')), $dc->promisedBetween($from, $to)));
        if ($onlyPatient !== null) {
            $ids = array_intersect($ids, [$onlyPatient]);
        }
        if (!$ids) {
            return [];
        }
        $rows = array_column(array_filter(
            $dc->getDebtors('', '', 'total_debt', 'DESC', '', '', '', '', '', $doctorId, 0, '', $ids),
            fn($d) => (int)$d['call_optout'] !== 1
        ), null, 'patient_id');

        $items = [];
        $promises = [];
        foreach ($rows as $id => $d) {
            if (!in_array(DebtCollection::promiseState($d), ['waiting', 'today'], true)) {
                continue;
            }
            $promises[$id] = $day = substr($d['promised_date'], 0, 10);
            if ($day <= $to) {
                $items[$day . '|' . $id] = ['amount' => (float)$d['promised_amount'] > 0 ? DebtCollection::promiseLeft($d) : 0.0,
                    'promise' => true, 'numbers' => []];
            }
        }
        foreach ($agreed as $a) {
            $id = (int)$a['patient_id'];
            if (!isset($rows[$id]) || ($a['kind'] === 'installment' && $a['due_date'] < ($promises[$id] ?? ''))) {
                continue;
            }
            $key = $a['due_date'] . '|' . $id;
            $items[$key] = $items[$key] ?? ['amount' => 0.0, 'promise' => false, 'numbers' => []];
            if ($a['kind'] === 'installment') {
                $items[$key]['numbers'][] = (int)$a['number'];
            }
            // what was promised for that day covers the instalment of the same day
            $items[$key]['amount'] = $items[$key]['promise'] && $a['kind'] === 'installment'
                ? max($items[$key]['amount'], (float)$a['amount']) : $items[$key]['amount'] + (float)$a['amount'];
        }
        ksort($items);

        $sent = self::sentFor(array_keys($rows), $from);
        $out = [];
        foreach ($items as $key => $item) {
            [$day, $id] = explode('|', $key);
            $d = $rows[(int)$id];
            $wrong = $d['last_call_status'] === 'wrong_number' && (string)$d['patient_updated_at'] <= (string)$d['last_call_date'];
            $line = [
                'patient_id' => (int)$id, 'name' => (string)$d['patient_name'], 'code' => (string)$d['patient_code'], 'date' => $day,
                'what' => !$item['numbers'] ? 'کاتی دانەوەی پارەکەت'
                    : (count($item['numbers']) > 1 ? 'کاتی قیستەکانت' : 'کاتی قیستی ژمارە ' . $item['numbers'][0]),
                'kind' => $item['numbers'] ? 'قیستی ' . implode('، ', $item['numbers']) : ($item['promise'] ? 'بەڵێن' : 'ڕۆژی دانەوە'),
                'amount' => min($item['amount'], (float)$d['total_debt']), 'debt' => (float)$d['total_debt'],
                'days' => (int)round((strtotime($day) - strtotime($from)) / 86400),
                'phone' => (string)$d['phone'],
                'number' => $wrong ? '' : WhatsApp::firstNumber($d['phone'], $d['phone2']),
                'sent' => $sent[$key] ?? null,
            ];
            $line['text'] = self::message($line);
            $out[] = $line;
        }
        return $out;
    }

    /** How many of them can be sent and were not yet: the badge of the side menu. */
    public static function unsent(?int $doctorId = null): int
    {
        try {
            return count(array_filter(self::due($doctorId), fn($line) => $line['number'] !== '' && $line['sent'] === null));
        } catch (Throwable $e) { // a badge never stops a page (an update still running its migration)
            error_log('DebtReminder::unsent: ' . $e->getMessage());
            return 0;
        }
    }

    /** The message for one line of due(), or with another wording (the settings page's preview). */
    public static function message(array $line, ?string $text = null): string
    {
        return trim(strtr($text ?? self::text(), [
            '{ناو}' => $line['name'],
            '{چی}' => $line['what'],
            '{بڕ}' => number_format($line['amount'] > 0 ? $line['amount'] : $line['debt']),
            '{بەروار}' => date('Y/m/d', strtotime($line['date'])),
            '{کلینیک}' => Branding::name(),
            '{تەلەفۆن}' => Branding::phone(1),
        ]));
    }

    /**
     * The message to this patient about this day was opened: it counts as sent.
     * @return array|null ['id', 'at', 'by'], or null when there is nothing to remind of
     */
    public static function markSent(int $patientId, string $date, int $userId, ?int $doctorId = null): ?array
    {
        foreach (self::due($doctorId, $patientId) as $line) {
            if ($line['date'] !== $date || $line['number'] === '') {
                continue;
            }
            Database::getInstance()->insert('debt_reminders', [
                'patient_id' => $patientId, 'due_date' => $date, 'amount' => $line['amount'], 'phone' => $line['number'],
                'sent_by' => $userId, 'sent_at' => date('Y-m-d H:i:s'),
            ]);
            return self::sentFor([$patientId], $date)[$date . '|' . $patientId] ?? null;
        }
        return null;
    }

    /** «نەنێردرا»: the message was opened but never sent. The line stays, marked. */
    public static function markNotSent(int $patientId, string $date): void
    {
        Database::getInstance()->query(
            'UPDATE debt_reminders SET cancelled_at = NOW() WHERE patient_id = :p AND due_date = :d AND cancelled_at IS NULL',
            ['p' => $patientId, 'd' => $date]
        );
    }

    /** The last message about each day: «day|patient» => ['id', 'at', 'by']. */
    private static function sentFor(array $patientIds, string $from): array
    {
        if (!$patientIds) {
            return [];
        }
        $out = [];
        foreach (Database::getInstance()->fetchAll(
            'SELECT r.id, r.patient_id, r.due_date, r.sent_at, u.full_name FROM debt_reminders r
             LEFT JOIN users u ON u.id = r.sent_by
             WHERE r.patient_id IN (' . implode(',', array_map('intval', $patientIds)) . ') AND r.due_date >= :d AND r.cancelled_at IS NULL
             ORDER BY r.id',
            ['d' => $from]
        ) as $r) {
            $out[$r['due_date'] . '|' . $r['patient_id']] = ['id' => (int)$r['id'], 'at' => date('Y/m/d H:i', strtotime($r['sent_at'])), 'by' => (string)$r['full_name']];
        }
        return $out;
    }
}
