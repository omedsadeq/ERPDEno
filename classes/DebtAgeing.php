<?php
/**
 * DebtAgeing — تەمەنی قەرز: how old the money is that patients still owe.
 *
 * It works nothing out about the debt itself. It takes the rows of
 * DebtCollection::getDebtors() and puts every unpaid part of a debt in a group by
 * the day of its work, so the groups of a patient add up to PatientDebt's figure.
 *
 *   a receipt or an X-ray  its own work day (کەیسی کۆن: the old day of the case)
 *   قەرزی کۆن              the day it was written down for (as_of_date)
 *   باڵانسی نەخۆش          taken off the oldest work first, as money would be
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/DebtCollection.php';

class DebtAgeing
{
    /** code => [name, first day, last day (null: no end), colour light to dark]. */
    public const BUCKETS = [
        'd30'  => ['0 تا 30 ڕۆژ', 0, 30, '#84b9f3'],
        'd60'  => ['31 تا 60 ڕۆژ', 31, 60, '#519ced'],
        'd90'  => ['61 تا 90 ڕۆژ', 61, 90, '#257de0'],
        'year' => ['91 ڕۆژ تا 1 ساڵ', 91, 365, '#1757ac'],
        'old'  => ['زیاتر لە 1 ساڵ', 366, null, '#0e3d7e'],
    ];

    /** Rows of byDoctor() that are no doctor's. */
    public const NO_DOCTOR = 0;
    public const OPENING = -1;
    public const CREDIT = -2;

    /** The group a day belongs to today. */
    public static function bucket(string $date): string
    {
        $days = (int)round((strtotime(date('Y-m-d')) - strtotime(substr($date, 0, 10))) / 86400);
        foreach (self::BUCKETS as $code => [, , $last]) {
            if ($last === null || $days <= $last) {
                return $code;
            }
        }
        return 'old';
    }

    /**
     * The same rows with
     *   'ageing'     bucket => amount; adds up to total_debt
     *   'aged_since' the oldest day that is still owed for
     *   'aged_parts' [['doctor_id', 'doctor', 'date', 'debt', 'credit']] before and
     *                what the credit took off, for byDoctor()
     *
     * $onlyDoctor: just this doctor's work, as the «دکتۆر» filter of the call list
     * says it. قەرزی کۆن and the credit are nobody's work, so they stay out and the
     * row's 'total_debt' becomes the debt on that work. Who owes nothing for it goes.
     */
    public static function split(array $rows, int $onlyDoctor = 0): array
    {
        $opening = self::openingDays(array_column(array_filter($rows, fn($r) => (float)$r['opening_debt'] > 0), 'patient_id'));
        $out = [];
        foreach ($rows as $row) {
            $parts = array_map(fn($w) => ['doctor_id' => (int)$w['doctor_id'], 'doctor' => $w['doctor'], 'date' => $w['date'],
                'debt' => (float)$w['debt'], 'credit' => 0.0], $row['works']);
            $credit = 0.0;
            if ($onlyDoctor) {
                $parts = array_values(array_filter($parts, fn($p) => $p['doctor_id'] === $onlyDoctor));
                if (!$parts) {
                    continue;
                }
                $row['total_debt'] = array_sum(array_column($parts, 'debt'));
            } else {
                if ((float)$row['opening_debt'] > 0) {
                    $parts[] = ['doctor_id' => self::OPENING, 'doctor' => 'قەرزی کۆن (پێش سیستەم)',
                        'date' => $opening[(int)$row['patient_id']] ?? date('Y-m-d'), 'debt' => (float)$row['opening_debt'], 'credit' => 0.0];
                }
                usort($parts, fn($a, $b) => strcmp($a['date'], $b['date']));
                $credit = (float)$row['credit_balance'];
            }

            $row['ageing'] = array_fill_keys(array_keys(self::BUCKETS), 0.0);
            $row['aged_since'] = null;
            foreach ($parts as &$part) {
                $part['credit'] = min($credit, $part['debt']);
                $credit -= $part['credit'];
                $left = $part['debt'] - $part['credit'];
                if ($left > 0.009) {
                    $row['ageing'][self::bucket($part['date'])] += $left;
                    $row['aged_since'] = $row['aged_since'] ?? $part['date'];
                }
            }
            unset($part);
            $row['aged_parts'] = $parts;
            $out[] = $row;
        }
        return $out;
    }

    /** Rows of split() added up: bucket => ['amount', 'patients'] (a patient may be in more than one). */
    public static function totals(array $rows): array
    {
        $out = [];
        foreach (array_keys(self::BUCKETS) as $code) {
            $amounts = array_filter(array_map(fn($r) => $r['ageing'][$code], $rows), fn($a) => $a > 0.009);
            $out[$code] = ['amount' => array_sum($amounts), 'patients' => count($amounts)];
        }
        return $out;
    }

    /**
     * The same debt by whose work it is, the largest first. What is no doctor's
     * comes last: an X-ray nobody of the clinic asked for, قەرزی کۆن, and the
     * patients' credit as a minus, so the lines add up to the whole debt.
     *
     * @return array id => ['name', 'patients', 'total', 'ageing' => bucket => amount]
     */
    public static function byDoctor(array $rows): array
    {
        $none = array_fill_keys(array_keys(self::BUCKETS), 0.0);
        $out = [];
        $add = function (int $id, string $name, int $patient, string $date, float $amount) use (&$out, $none) {
            $out[$id] = $out[$id] ?? ['name' => $name, 'patients' => [], 'total' => 0.0, 'ageing' => $none];
            $out[$id]['patients'][$patient] = true;
            $out[$id]['total'] += $amount;
            $out[$id]['ageing'][self::bucket($date)] += $amount;
        };
        foreach ($rows as $row) {
            foreach ($row['aged_parts'] as $part) {
                $add($part['doctor_id'], $part['doctor_id'] === self::NO_DOCTOR && $part['doctor'] === '' ? 'بێ دکتۆر' : $part['doctor'],
                    (int)$row['patient_id'], $part['date'], $part['debt']);
                if ($part['credit'] > 0.009) {
                    $add(self::CREDIT, 'باڵانسی نەخۆشەکان', (int)$row['patient_id'], $part['date'], -$part['credit']);
                }
            }
        }
        foreach ($out as &$line) {
            $line['patients'] = count($line['patients']);
        }
        unset($line);
        uksort($out, fn($a, $b) => [$a <= 0, $a <= 0 ? -$a : 0, $a > 0 ? -$out[$a]['total'] : 0] <=> [$b <= 0, $b <= 0 ? -$b : 0, $b > 0 ? -$out[$b]['total'] : 0]);
        return $out;
    }

    private static function openingDays(array $patientIds): array
    {
        if (!$patientIds) {
            return [];
        }
        return array_column(Database::getInstance()->fetchAll(
            'SELECT patient_id, as_of_date FROM patient_opening_balances WHERE patient_id IN (' . implode(',', array_map('intval', $patientIds)) . ')'
        ), 'as_of_date', 'patient_id');
    }
}
