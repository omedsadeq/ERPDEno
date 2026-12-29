<?php
/**
 * ئیشی دووبارە — the same work on more than one receipt of one case.
 *
 * A receipt is one day's bill. A doctor who comes back to a case on another
 * day used to find an empty receipt and type the earlier work again, so it was
 * billed twice and the patient's debt grew. This class is the one place that
 * says what "the same work" is:
 *
 *   the same treatment (its catalog id, or else its name) at the same place
 *   (the tooth, the arch, or «بێ ژمارەی ددان»), on another receipt of the case.
 *
 * It never decides that a repeat is a mistake — a filling is sometimes redone.
 * The case page asks the doctor (earlier / confirm), and work-repeats.php lists
 * what nobody has answered for yet (groups / setOk). No money is read or
 * changed here.
 */

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/AuditLog.php';

class WorkRepeat
{
    /**
     * One spelling for a typed name: Arabic ك ي ى, and ە typed as ه with a
     * half-space after it, do not make another work.
     */
    public static function name($name): string
    {
        $name = str_replace("\u{0647}\u{200C}", "\u{06D5}", (string)$name);
        $name = str_replace(["\u{200C}", "\u{0640}"], '', $name);
        $name = strtr($name, ["\u{0643}" => "\u{06A9}", "\u{064A}" => "\u{06CC}", "\u{0649}" => "\u{06CC}"]);
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name)));
    }

    /** Where a row is: its tooth, its arch, or nowhere on the chart. */
    public static function place(array $row): string
    {
        $tooth = (int)($row['tooth_number'] ?? 0);
        if ($tooth > 0) {
            return 't' . $tooth;
        }
        return 'a' . (in_array($row['arch_type'] ?? 'none', ['upper', 'lower'], true) ? $row['arch_type'] : 'none');
    }

    /** Every live row of the case that sits on a receipt, oldest receipt first. */
    private static function rows(int $caseId): array
    {
        return Database::getInstance()->fetchAll(
            "SELECT t.id, t.treatment_id, t.treatment_name, t.tooth_number, t.arch_type, t.quantity, t.final_price,
                    t.repeat_ok_at, t.invoice_id, i.invoice_no, i.work_date, i.accounting_status
             FROM case_treatments t
             JOIN case_invoices i ON i.id = t.invoice_id
             WHERE t.case_id = :cid AND t.status <> 'cancelled' AND i.accounting_status <> 'cancelled'
             ORDER BY i.work_date, i.id, t.id",
            ['cid' => $caseId]
        );
    }

    /** Whether $row is the work $item names: the same catalog treatment, or the same name. */
    private static function same(array $row, array $item): bool
    {
        if (self::place($row) !== self::place($item)) {
            return false;
        }
        $a = (int)($row['treatment_id'] ?? 0);
        $b = (int)($item['treatment_id'] ?? 0);
        if ($a > 0 && $a === $b) {
            return true;
        }
        $name = self::name($row['treatment_name'] ?? '');
        return $name !== '' && $name === self::name($item['treatment_name'] ?? '');
    }

    /**
     * What the case already holds of $items on ANOTHER receipt — one line a
     * receipt and work, for the question the case page asks.
     *
     * $items: [['treatment_id' =>, 'treatment_name' =>, 'tooth_number' =>, 'arch_type' =>], …]
     * $exceptInvoiceId: the receipt the new work goes onto. A second row there
     * is in front of the doctor's eyes and is not asked about.
     */
    public static function earlier(int $caseId, array $items, int $exceptInvoiceId = 0): array
    {
        if (!$items) {
            return [];
        }
        $found = [];
        foreach (self::rows($caseId) as $row) {
            if ((int)$row['invoice_id'] === $exceptInvoiceId) {
                continue;
            }
            foreach ($items as $item) {
                if (!self::same($row, $item)) {
                    continue;
                }
                $key = $row['invoice_id'] . '|' . self::name($row['treatment_name']) . '|' . self::place($row);
                if (!isset($found[$key])) {
                    $found[$key] = [
                        'treatment_name' => $row['treatment_name'],
                        'tooth_number' => (int)$row['tooth_number'] ?: null,
                        'arch_type' => in_array($row['arch_type'], ['upper', 'lower'], true) ? $row['arch_type'] : 'none',
                        'quantity' => 0,
                        'price' => 0.0,
                        'invoice_id' => (int)$row['invoice_id'],
                        'invoice_no' => $row['invoice_no'],
                        'work_date' => $row['work_date'],
                        'state' => self::stateLabel($row['accounting_status']),
                        'ids' => [],
                    ];
                }
                $found[$key]['quantity'] += (int)$row['quantity'];
                $found[$key]['price'] += (float)$row['final_price'];
                $found[$key]['ids'][] = (int)$row['id'];
                break;
            }
        }
        return array_values($found);
    }

    /** A receipt's state in the words the case page uses. */
    public static function stateLabel($accountingStatus): string
    {
        return [
            'draft' => 'نەنێردراو',
            'returned' => 'گەڕێندراوەتەوە',
            'sent' => 'لای ژمێریار',
            'approved' => 'پەسەندکراو',
        ][$accountingStatus] ?? (string)$accountingStatus;
    }

    /**
     * The doctor answered «ئیشێکی نوێیە»: those of the new rows that do repeat
     * earlier work carry who said so and when. Returns how many were stamped.
     */
    public static function confirm(int $caseId, array $newIds, int $userId): int
    {
        $newIds = array_values(array_unique(array_filter(array_map('intval', $newIds))));
        if (!$newIds) {
            return 0;
        }
        $rows = self::rows($caseId);
        $stamp = [];
        foreach ($rows as $new) {
            if (!in_array((int)$new['id'], $newIds, true)) {
                continue;
            }
            foreach ($rows as $old) {
                if ((int)$old['invoice_id'] !== (int)$new['invoice_id'] && self::same($old, $new)) {
                    $stamp[] = (int)$new['id'];
                    break;
                }
            }
        }
        return self::setOk($caseId, $stamp, $userId, true);
    }

    /**
     * Say (or take back) that these rows are real, separate work. Only rows of
     * $caseId are touched. Returns how many changed.
     */
    public static function setOk(int $caseId, array $ids, int $userId, bool $ok): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            return 0;
        }
        $db = Database::getInstance();
        $list = implode(',', $ids);
        $rows = $db->fetchAll(
            "SELECT id FROM case_treatments WHERE case_id = :cid AND id IN ({$list})
               AND repeat_ok_at IS " . ($ok ? 'NULL' : 'NOT NULL'),
            ['cid' => $caseId]
        );
        foreach ($rows as $row) {
            $set = $ok
                ? ['repeat_ok_at' => date('Y-m-d H:i:s'), 'repeat_ok_by' => $userId ?: null]
                : ['repeat_ok_at' => null, 'repeat_ok_by' => null];
            $db->update('case_treatments', $set, 'id = :id', ['id' => (int)$row['id']]);
            AuditLog::log($ok ? 'case_treatment_repeat_ok' : 'case_treatment_repeat_ok_cleared',
                'case_treatments', (int)$row['id'], null, $set, $userId ?: null);
        }
        return count($rows);
    }

    /**
     * Every case where the same work sits on two receipts or more.
     *
     * One group a case and work: its first receipt is the work itself, the
     * rows on later receipts are the repeats. A group is open while one of its
     * repeats has no answer (repeat_ok_at). 'extra' is the money on the
     * unanswered repeats — what the debt holds too much if they are mistakes.
     *
     * $doctorId: only receipts that are this doctor's work.
     * $answered: false = the open groups, true = the ones somebody answered.
     */
    public static function groups(?int $doctorId = null, bool $answered = false): array
    {
        $db = Database::getInstance();
        $rows = $db->fetchAll(
            "SELECT t.id, t.case_id, t.treatment_id, t.treatment_name, t.tooth_number, t.arch_type, t.quantity,
                    t.final_price, t.repeat_ok_at, ok.full_name AS repeat_ok_name,
                    t.invoice_id, i.invoice_no, i.work_date, i.accounting_status, i.doctor_id, d.full_name AS doctor_name,
                    c.case_number, p.id AS patient_id, p.full_name AS patient_name, p.patient_code
             FROM case_treatments t
             JOIN case_invoices i ON i.id = t.invoice_id
             JOIN cases c ON c.id = t.case_id
             LEFT JOIN patient_folders f ON f.id = c.folder_id
             LEFT JOIN patients p ON p.id = f.patient_id
             LEFT JOIN users d ON d.id = i.doctor_id
             LEFT JOIN users ok ON ok.id = t.repeat_ok_by
             WHERE t.status <> 'cancelled' AND i.accounting_status <> 'cancelled'
               AND t.case_id IN (
                   SELECT case_id FROM case_invoices WHERE accounting_status <> 'cancelled'
                   GROUP BY case_id HAVING COUNT(*) > 1
               )
             ORDER BY t.case_id, i.work_date, i.id, t.id"
        );

        // case → work → receipt → its rows. A catalog id stands for the name it was first seen with.
        $cases = [];
        $nameOfId = [];
        foreach ($rows as $row) {
            $cid = (int)$row['case_id'];
            $tid = (int)$row['treatment_id'];
            $name = self::name($row['treatment_name']);
            if ($tid > 0) {
                $name = $nameOfId[$cid][$tid] ?? ($nameOfId[$cid][$tid] = $name);
            }
            $cases[$cid][$name . '|' . self::place($row)][(int)$row['invoice_id']][] = $row;
        }

        $groups = [];
        foreach ($cases as $cid => $works) {
            foreach ($works as $receipts) {
                if (count($receipts) < 2) {
                    continue;
                }
                $first = reset($receipts)[0];
                $group = [
                    'case_id' => $cid,
                    'case_number' => $first['case_number'],
                    'patient_id' => (int)$first['patient_id'],
                    'patient_name' => $first['patient_name'],
                    'patient_code' => $first['patient_code'],
                    'treatment_name' => $first['treatment_name'],
                    'tooth_number' => (int)$first['tooth_number'] ?: null,
                    'arch_type' => in_array($first['arch_type'], ['upper', 'lower'], true) ? $first['arch_type'] : 'none',
                    'receipts' => [],
                    'repeat_ids' => [],
                    'open_ids' => [],
                    'extra' => 0.0,
                    'ok_by' => '',
                    'ok_at' => null,
                ];
                $mine = $doctorId === null;
                $n = 0;
                foreach ($receipts as $invoiceId => $list) {
                    $price = array_sum(array_map(fn($r) => (float)$r['final_price'], $list));
                    $group['receipts'][] = [
                        'invoice_id' => $invoiceId,
                        'invoice_no' => $list[0]['invoice_no'],
                        'work_date' => $list[0]['work_date'],
                        'state' => self::stateLabel($list[0]['accounting_status']),
                        'doctor_name' => $list[0]['doctor_name'],
                        'quantity' => array_sum(array_map(fn($r) => (int)$r['quantity'], $list)),
                        'price' => $price,
                        'is_repeat' => $n > 0,
                    ];
                    $mine = $mine || (int)$list[0]['doctor_id'] === $doctorId;
                    if ($n++ === 0) {
                        continue;
                    }
                    foreach ($list as $r) {
                        $group['repeat_ids'][] = (int)$r['id'];
                        if (empty($r['repeat_ok_at'])) {
                            $group['open_ids'][] = (int)$r['id'];
                            $group['extra'] += (float)$r['final_price'];
                        } elseif ($group['ok_at'] === null || $r['repeat_ok_at'] > $group['ok_at']) {
                            $group['ok_at'] = $r['repeat_ok_at'];
                            $group['ok_by'] = (string)$r['repeat_ok_name'];
                        }
                    }
                }
                if ($mine && ($answered ? !$group['open_ids'] : (bool)$group['open_ids'])) {
                    $groups[] = $group;
                }
            }
        }
        usort($groups, fn($a, $b) => [$b['extra'], $a['case_id']] <=> [$a['extra'], $b['case_id']]);
        return $groups;
    }
}
