<?php
/**
 * HrContract — employment contracts (hr_contracts, hr_contract_templates).
 *
 * A template is the contract's wording: the first party, the opening line and
 * the numbered clauses, with placeholders ({position}, {salary} …) that each
 * contract fills from its own fields. The default template is the clinic's
 * own «گرێبەستی کارکردن», clause for clause, made the first time it is needed.
 *
 * A contract copies the template's wording when it is written and may then be
 * edited on its own; the template stays as it was. Its term is annual, a
 * number of months, or two dates; a renewal is a new contract that starts the
 * day after the old one ends (renewed_from_id), so the history reads in order.
 *
 * The post is picked from the ready list (HrJobTitle): job_title_id says which,
 * for the filter; position is the contract's own copy of the words, printed.
 *
 * Stored status: draft | active | terminated | renewed. What a person reads
 * (state()) also knows the dates: upcoming, active, expiring, expired.
 */

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/HrJobTitle.php';

class HrContract
{
    /** The clinic's contract, word for word; the blanks are placeholders. */
    public const DEFAULT_TITLE = 'گرێبەستی کارکردن';
    public const DEFAULT_INTRO = 'هەردووک لا ڕێکەوتن لەسەر ئەم خاڵانەی خوارەوە:';
    public const DEFAULT_PARTY1 = ['name' => 'دکتۆر هێرش حسن شێروانی', 'mobile' => '07504474412', 'id_no' => ''];
    public const DEFAULT_CLAUSES = [
        'لایەنی دووەم کاردەکات لای لایەنی یەکەم بە ناونیشانی ( {position} )',
        'مووچەی مانگانەی لایەنی دووەم بڕی ( {salary} ) دەبێت بە مەرجێک ( {hours} ) سەعات کاربکات واتە بۆ هەر سەعاتێک بڕی ( {hourly_rate} )',
        'بڕی مووچەی لایەنی دووەم کەم یان زیاد دەبێت بە پێی کەم یان زیاد بوونی کاتژمێرەکانی کارکردن کە لە خاڵی ( 2 ) ئاماژەی پێکراوە.',
        'بڕی مووچەی دیاریکراو گۆڕانکاری بەسەردا دەکرێت بە ڕەزامەندی هەردوو لا ئەگەر پێویست بوو.',
        'جگە لەو ناونیشانەی کە بۆ لایەنی دووەم دیاریکراوە لە خاڵی ( 1 ) لایەنی یەکەم بۆی هەیە بە کاری تری ڕابسپێرێت لەکاتی پێویست ئەگەر پێویست بوو.',
        'پێویستە لایەنی دووەم پابەندی خشتەی کارکردن و ڕێنمایی و مەرجەکانی لایەنی یەکەم بێت کە لە کاتی کارکردن بۆی دیاریکراوە.',
        'پێویستە لایەنی دووەم پابەند بێت بە پاراستنی نهێنییەکانی شوێنی کارکردن لە کاتی کارکردن و دوای بەجێهێشتنی کارەکەشی, بە پێچەوانەوە لایەنی یەکەم بۆی هەیە سکاڵای یاسایی لەسەر تۆمار بکات و داوای قەرەبووی مادی و مەعنەوی بکات',
        'لایەنی دووەم خۆی بەرپرسە لە وەرگرتنی مۆڵەتی کارکردن لە لایەنە پەیوەندارەکان ئەگەر پێویست بوو',
        'لایەنی دووەم خۆی بەرپرسە بەرامبەر یاسا لە هەر کێشەیەک کە بەهۆی پیشەکەیەوە ڕووبەڕووی دەبێتەوە لەکاتی کارکردن یان خراپ بەکارهێنانی پیشەکەی',
        'لایەنی دووەم خۆی بەرپرسە بەرامبەر ئەو ئەرکانەی کە لە ئێستا و داهاتوو دا بەهۆی پیشەکەی دەکەوێتە سەری وەک باجی دەرامەت یان هەر ئەرکێکی داهاتوو',
        'لە کاتی پابەند نەبوون بە خاڵەکانی کە لەم گرێبەستەدا ئاماژەیان پێکراوە یان لە کاتی ڕازینەبوونی دکتۆرەکان یان سەردانیکەرانی عیادە لە کارو و هەڵسوکەوتەکانی لایەنی دووەم , لایەنی یەکەم بۆی هەیە گرێبەستەکە تاک لایەنە هەڵبوەشێنێتەوە',
        'ئەگەر لایەنی دووەم ویستی دەست لە کار هەڵبگرێت بە هەر هۆکارێک ئەوا پێویستە ( {notice_months} ) مانگ پێشتر لایەنی یەکەم ئاگادار بکاتەوە بۆ دۆزینەوەی شوێنگرەوە',
        'ئەگەر لایەنی دووەم نەیتوانی پابەند بێت بە دەوام بە هەر هۆکارێک ئەوا لایەنی یەکەم بۆی هەیە گرێبەستەکە هەڵبوەشێنێتەوە و کەسێکیتر لە شوێنی ئەو دابنێت',
        'ئەگەر لایەنی دووەم لەکاتی کارکردن دووچاری حاڵەتێکی نەخوازراو بوو ئەوا لایەنی یەکەم هاوکاری دەکات',
        'ئەگەر لایەنی دووەم کەیسی تایبەتی خۆی کە پێویستی بە چارەسەرکردنی دەم و ددانی بێت لای لایەنی یەکەم ئەوا لایەنی یەکەم هاوکاری تایبەتی بۆ دەکات',
        'ئەو ڕێژە ( {percent} ٪ ) کە لە دکتۆرەکان وەردەگیرێت بۆ پێداویستیەکانی ددان دەخرێتە خزمەت هاوکارانی دکتۆرەکان',
        'ئەم گرێبەستە بۆماوەی {duration} کاری پێ دەکرێت لە ڕێکەوتی واژوو کردنی ساڵانە گۆڕین و نوێکردنەوەی بۆ دەکرێت بە پێی پێویست بە ڕەزامەندی هەردوو لا ( {renewal_notice_months} ) مانگ پێش کۆتایی هاتنی ماوەکەی',
    ];

    /** The placeholders a clause may carry: token => label. */
    public const PLACEHOLDERS = [
        'position'              => 'پۆست / ناونیشانی کار',
        'salary'                => 'مووچەی مانگانە',
        'hours'                 => 'کاتژمێری کار',
        'hourly_rate'           => 'نرخی کاتژمێرێک',
        'percent'               => 'ڕێژە (٪)',
        'notice_months'         => 'مانگی ئاگادارکردنەوەی دەستلەکارکێشانەوە',
        'renewal_notice_months' => 'مانگی ئاگادارکردنەوەی نوێکردنەوە',
        'duration'              => 'ماوەی گرێبەست',
        'start_date'            => 'ڕێکەوتی دەستپێک',
        'end_date'              => 'ڕێکەوتی کۆتایی',
        'party1_name'           => 'ناوی لایەنی یەکەم',
        'party2_name'           => 'ناوی لایەنی دووەم',
    ];

    public const DURATION_TYPES = ['annual' => 'ساڵانە', 'monthly' => 'مانگانە', 'custom' => 'ماوەی تایبەت'];

    /** What a person reads: state => [label, colour, tint]. */
    public const STATES = [
        'draft'      => ['ڕەشنووس',             '#64748b', '#f1f5f9'],
        'upcoming'   => ['هێشتا دەستی پێنەکردووە', '#0369a1', '#e0f2fe'],
        'active'     => ['چالاک',               '#15803d', '#dcfce7'],
        'expiring'   => ['نزیکە لە کۆتایی',      '#b45309', '#fef3c7'],
        'expired'    => ['بەسەرچووە',            '#b91c1c', '#fee2e2'],
        'renewed'    => ['نوێکرایەوە',           '#6d28d9', '#ede9fe'],
        'terminated' => ['هەڵوەشێنرایەوە',       '#475569', '#e2e8f0'],
    ];

    /** Days before the end at which an active contract reads «نزیکە لە کۆتایی». */
    public const WARN_DAYS = 30;

    /** A drawn signature is a few tens of KB; this only stops abuse. */
    private const SIGNATURE_MAX_BYTES = 400000;

    /** The two parties: number => [label, role]. */
    public const PARTIES = [1 => ['لایەنی یەکەم', 'خاوەنکار'], 2 => ['لایەنی دووەم', 'کارمەند']];

    /** Set by save(): the printed wording changed under signatures, so they were cleared. */
    public bool $signaturesCleared = false;

    private Database $db;

    public function __construct()
    {
        $this->db = Database::getInstance();
    }

    // ── the template ───────────────────────────────────────────────────

    /** The default template, made from the clinic's contract the first time it is asked for. */
    public function template(): array
    {
        $t = $this->db->fetch("SELECT * FROM hr_contract_templates WHERE is_default = 1 ORDER BY id LIMIT 1")
            ?: $this->db->fetch("SELECT * FROM hr_contract_templates ORDER BY id LIMIT 1");
        if (!$t) {
            $this->db->insert('hr_contract_templates', [
                'name' => 'گرێبەستی کارکردنی کارمەندان', 'title' => self::DEFAULT_TITLE,
                'party1_name' => self::DEFAULT_PARTY1['name'], 'party1_mobile' => self::DEFAULT_PARTY1['mobile'],
                'party1_id_no' => self::DEFAULT_PARTY1['id_no'], 'intro' => self::DEFAULT_INTRO,
                'clauses' => json_encode(self::DEFAULT_CLAUSES, JSON_UNESCAPED_UNICODE), 'show_meta' => 0, 'is_default' => 1,
            ]);
            $t = $this->db->fetch("SELECT * FROM hr_contract_templates WHERE is_default = 1 ORDER BY id LIMIT 1");
        }
        $t['clauses'] = self::decodeClauses($t['clauses']);
        return $t;
    }

    /** Save the default template's wording. */
    public function saveTemplate(array $in, int $userId): void
    {
        $t = $this->template();
        $clauses = self::cleanClauses($in['clauses'] ?? []);
        if (!$clauses) {
            throw new InvalidArgumentException('گرێبەست دەبێت لانیکەم یەک خاڵی هەبێت');
        }
        $this->db->update('hr_contract_templates', [
            'title'         => self::text($in['title'] ?? '', 150) ?: self::DEFAULT_TITLE,
            'party1_name'   => self::text($in['party1_name'] ?? '', 150),
            'party1_mobile' => self::text($in['party1_mobile'] ?? '', 30),
            'party1_id_no'  => self::text($in['party1_id_no'] ?? '', 50),
            'intro'         => self::text($in['intro'] ?? '', 255),
            'clauses'       => json_encode($clauses, JSON_UNESCAPED_UNICODE),
            'show_meta'     => !empty($in['show_meta']) ? 1 : 0,
            'updated_by'    => $userId ?: null,
        ], 'id = :id', ['id' => (int)$t['id']]);
    }

    /** Back to the clinic's contract as it came. */
    public function resetTemplate(int $userId): void
    {
        $t = $this->template();
        $this->db->update('hr_contract_templates', [
            'title' => self::DEFAULT_TITLE, 'intro' => self::DEFAULT_INTRO,
            'clauses' => json_encode(self::DEFAULT_CLAUSES, JSON_UNESCAPED_UNICODE), 'updated_by' => $userId ?: null,
        ], 'id = :id', ['id' => (int)$t['id']]);
    }

    // ── reading ────────────────────────────────────────────────────────

    public function get(int $id): ?array
    {
        $c = $this->db->fetch(
            "SELECT c.*, e.full_name AS employee_name, e.status AS employee_status
             FROM hr_contracts c JOIN hr_employees e ON e.id = c.employee_id WHERE c.id = :id",
            ['id' => $id]
        );
        if (!$c) {
            return null;
        }
        $c['clauses'] = self::decodeClauses($c['clauses']);
        return $c;
    }

    /** An employee's contracts, newest first. */
    public function forEmployee(int $employeeId): array
    {
        $rows = $this->db->fetchAll(
            "SELECT * FROM hr_contracts WHERE employee_id = :e ORDER BY start_date DESC, id DESC",
            ['e' => $employeeId]
        );
        foreach ($rows as &$r) {
            $r['clauses'] = self::decodeClauses($r['clauses']);
        }
        return $rows;
    }

    /**
     * The contract an employee works under now: the one whose term holds
     * today (signed, or already renewed for the next term), else the latest
     * active or draft one.
     */
    public static function current(array $contracts): ?array
    {
        $today = date('Y-m-d');
        foreach (['active', 'renewed'] as $status) {
            foreach ($contracts as $c) {
                if ($c['status'] === $status && $c['start_date'] <= $today && $c['end_date'] >= $today) {
                    return $c;
                }
            }
        }
        foreach ($contracts as $c) {
            if (in_array($c['status'], ['active', 'draft'], true)) {
                return $c;
            }
        }
        return null;
    }

    /** Every contract with its employee, for the overview; newest first. */
    public function all(): array
    {
        return $this->db->fetchAll(
            "SELECT c.id, c.contract_no, c.employee_id, c.status, c.position, c.job_title_id, c.salary, c.duration_type, c.duration_months,
                    c.start_date, c.end_date, c.renewal_notice_months, c.terminated_at, c.renewed_from_id,
                    (c.party1_signature IS NOT NULL) AS p1_signed, (c.party2_signature IS NOT NULL) AS p2_signed,
                    e.full_name AS employee_name, e.status AS employee_status, e.employee_type
             FROM hr_contracts c JOIN hr_employees e ON e.id = c.employee_id
             ORDER BY c.end_date DESC, c.id DESC"
        );
    }

    /** Each employee's contract in force (current()), for the employee list: employee_id => row. */
    public function currentByEmployee(): array
    {
        $by = [];
        foreach ($this->all() as $r) {
            $by[(int)$r['employee_id']][] = $r;
        }
        $out = [];
        foreach ($by as $employeeId => $list) {
            usort($list, fn($a, $b) => [$b['start_date'], $b['id']] <=> [$a['start_date'], $a['id']]);
            if ($c = self::current($list)) {
                $out[$employeeId] = $c;
            }
        }
        return $out;
    }

    // ── the state ──────────────────────────────────────────────────────

    /** What a person reads: draft, upcoming, active, expiring, expired, renewed, terminated. */
    public static function state(array $c, ?string $today = null): string
    {
        $today = $today ?? date('Y-m-d');
        if (in_array($c['status'], ['draft', 'renewed', 'terminated'], true)) {
            return $c['status'];
        }
        if ($c['start_date'] > $today) {
            return 'upcoming';
        }
        if ($c['end_date'] < $today) {
            return 'expired';
        }
        return self::daysLeft($c, $today) <= self::warnDays($c) ? 'expiring' : 'active';
    }

    /** Days from today to the last day of the term (0 on the last day, negative once past). */
    public static function daysLeft(array $c, ?string $today = null): int
    {
        $today = $today ?? date('Y-m-d');
        return (int)round((strtotime($c['end_date']) - strtotime($today)) / 86400);
    }

    /** The warning window: the renewal notice it asks for, at least WARN_DAYS. */
    public static function warnDays(array $c): int
    {
        return max(self::WARN_DAYS, (int)($c['renewal_notice_months'] ?? 0) * 30);
    }

    /** How far through its term a contract is, 0 … 100. */
    public static function progress(array $c, ?string $today = null): int
    {
        $today = $today ?? date('Y-m-d');
        $total = max(1, strtotime($c['end_date']) - strtotime($c['start_date']));
        $done = strtotime($today) - strtotime($c['start_date']);
        return (int)max(0, min(100, round($done / $total * 100)));
    }

    // ── the term ───────────────────────────────────────────────────────

    /** The last day of a term that starts on $start and lasts $months (12 → the day before the same date a year on). */
    public static function endFor(string $start, int $months): string
    {
        $d = new DateTime($start);
        $d->modify('+' . max(1, $months) . ' months')->modify('-1 day');
        return $d->format('Y-m-d');
    }

    /** The term in words for clause 17: «یەک ساڵ», «شەش مانگ», «٤٥ ڕۆژ». */
    public static function durationText(array $c): string
    {
        $words = [1 => 'یەک', 'دوو', 'سێ', 'چوار', 'پێنج', 'شەش', 'حەوت', 'هەشت', 'نۆ', 'دە', 'یازدە', 'دوازدە'];
        $months = (int)($c['duration_months'] ?? 0);
        if (($c['duration_type'] ?? '') === 'custom' || $months <= 0) {
            $months = self::wholeMonths($c['start_date'] ?? '', $c['end_date'] ?? '');
        }
        if ($months > 0) {
            if ($months % 12 === 0) {
                $y = intdiv($months, 12);
                return ($words[$y] ?? (string)$y) . ' ساڵ';
            }
            return ($words[$months] ?? (string)$months) . ' مانگ';
        }
        $days = (int)round((strtotime((string)($c['end_date'] ?? '')) - strtotime((string)($c['start_date'] ?? ''))) / 86400) + 1;
        return $days > 0 ? $days . ' ڕۆژ' : '';
    }

    /** Whole months from $start to $end inclusive, 0 when the dates are not a whole number of months. */
    public static function wholeMonths(string $start, string $end): int
    {
        if (!$start || !$end || $end < $start) {
            return 0;
        }
        for ($m = 1; $m <= 120; $m++) {
            $e = self::endFor($start, $m);
            if ($e === $end) {
                return $m;
            }
            if ($e > $end) {
                break;
            }
        }
        return 0;
    }

    // ── writing ────────────────────────────────────────────────────────

    /**
     * A new contract's fields, filled from the employee, the template and its
     * shift: the post, the pay, the hours of a month, the two parties.
     */
    public function defaultsFor(array $emp, ?string $start = null): array
    {
        $t = $this->template();
        $start = $start ?: (($emp['hire_date'] ?? '') && $emp['hire_date'] > date('Y-m-d') ? $emp['hire_date'] : date('Y-m-d'));
        $hours = self::monthlyHours($emp);
        $salary = (float)($emp['basic_salary'] ?? 0);
        $rate = (float)($emp['hourly_rate'] ?? 0);
        if ($salary <= 0 && $rate > 0 && $hours > 0) {
            $salary = $rate * $hours;
        }
        if ($rate <= 0 && $salary > 0 && $hours > 0) {
            $rate = round($salary / $hours);
        }
        return [
            'title'                 => $t['title'],
            'party1_name'           => $t['party1_name'],
            'party1_mobile'         => $t['party1_mobile'],
            'party1_id_no'          => $t['party1_id_no'],
            'party2_name'           => $emp['full_name'] ?? '',
            'party2_mobile'         => $emp['phone'] ?? '',
            'party2_id_no'          => $emp['national_id'] ?? '',
            'position'              => ($emp['position'] ?? '') ?: (($emp['employee_type'] ?? '') === 'doctor' ? 'دکتۆر' : ''),
            'salary'                => $salary > 0 ? $salary : null,
            'hours'                 => $hours > 0 ? $hours : null,
            'hourly_rate'           => $rate > 0 ? $rate : null,
            'percent'               => (float)($emp['salary_percentage'] ?? 0) > 0 ? (float)$emp['salary_percentage'] : null,
            'notice_months'         => 3,
            'renewal_notice_months' => 2,
            'duration_type'         => 'annual',
            'duration_months'       => 12,
            'start_date'            => $start,
            'end_date'              => self::endFor($start, 12),
            'intro'                 => $t['intro'],
            'clauses'               => $t['clauses'],
            'show_meta'             => (int)$t['show_meta'],
            'signed_at'             => null,
            'notes'                 => '',
        ];
    }

    /** The hours of a month by the employee's shift: a day's hours × work days a week × 52 ÷ 12. */
    public static function monthlyHours(array $emp): float
    {
        $start = (string)($emp['shift_start'] ?? '');
        $end = (string)($emp['shift_end'] ?? '');
        if ($start === '' || $end === '') {
            return 0.0;
        }
        $h = (strtotime('2000-01-01 ' . $end) - strtotime('2000-01-01 ' . $start)) / 3600;
        if ($h <= 0) {
            $h += 24;
        }
        $days = count(array_filter(explode(',', (string)($emp['work_days'] ?? '0,1,2,3,4,6')), fn($d) => trim($d) !== ''));
        return (float)round($h * max(1, $days) * 52 / 12);
    }

    /**
     * Write a contract (new when $id is null). $in carries the form's fields;
     * the term comes from the duration type: annual and monthly from the
     * start and the months, custom from the two dates. $activate makes a
     * draft active at once.
     */
    public function save(?int $id, int $employeeId, array $in, int $userId, bool $activate = false): int
    {
        $old = $id ? $this->get($id) : null;
        if ($id && (!$old || (int)$old['employee_id'] !== $employeeId)) {
            throw new InvalidArgumentException('گرێبەست نەدۆزرایەوە');
        }
        $row = $this->fieldsFrom($in);
        $row['employee_id'] = $employeeId;
        $row['updated_by'] = $userId ?: null;
        if ($activate && (!$old || $old['status'] === 'draft')) {
            $row['status'] = 'active';
            $row['signed_at'] = $row['signed_at'] ?: date('Y-m-d');
        }
        $row['job_title_id'] = $this->jobTitleFor($row['position'], $old ?: (!empty($in['renewed_from_id']) ? $this->get((int)$in['renewed_from_id']) : null));
        $this->signaturesCleared = false;
        if ($old) {
            unset($row['employee_id']);
            // they signed the old wording: a changed one needs signing again
            if ((!empty($old['party1_signature']) || !empty($old['party2_signature'])) && self::printedKey($old) !== self::printedKey($row)) {
                $row += ['party1_signature' => null, 'party1_signed_at' => null, 'party2_signature' => null, 'party2_signed_at' => null];
                $this->signaturesCleared = true;
            }
            $this->db->update('hr_contracts', $row, 'id = :id', ['id' => $id]);
            return $id;
        }
        $t = $this->template();
        $row += [
            'contract_no' => $this->nextNumber($row['start_date']),
            'template_id' => (int)$t['id'],
            'status'      => $row['status'] ?? 'draft',
            'created_by'  => $userId ?: null,
        ];
        if (!empty($in['renewed_from_id'])) {
            $row['renewed_from_id'] = (int)$in['renewed_from_id'];
        }
        return (int)$this->db->insert('hr_contracts', $row);
    }

    /**
     * The list's title a contract's post belongs to. While the words stay as they
     * were (saved again, or renewed) so does the title, though it may have been
     * renamed since; other words are looked up, null when they are not on the list.
     */
    private function jobTitleFor(string $position, ?array $before): ?int
    {
        if ($before && !empty($before['job_title_id']) && $position !== '' && $position === trim((string)$before['position'])) {
            return (int)$before['job_title_id'];
        }
        return (new HrJobTitle())->idOf($position);
    }

    /** The form's fields as a contract to show, not saved: the editor's live preview. */
    public function preview(array $in, string $contractNo = ''): array
    {
        $row = $this->fieldsFrom($in);
        $row['clauses'] = self::decodeClauses($row['clauses']);
        $row['contract_no'] = $contractNo;
        return $row;
    }

    /** The form's fields, checked: what save() writes. */
    private function fieldsFrom(array $in): array
    {
        $type = isset(self::DURATION_TYPES[$in['duration_type'] ?? '']) ? $in['duration_type'] : 'annual';
        $start = self::date($in['start_date'] ?? '');
        if (!$start) {
            throw new InvalidArgumentException('ڕێکەوتی دەستپێکی گرێبەست بنووسە');
        }
        $months = null;
        if ($type === 'annual') {
            $years = max(1, min(10, (int)($in['duration_years'] ?? 1)));
            $months = $years * 12;
            $end = self::endFor($start, $months);
        } elseif ($type === 'monthly') {
            $months = max(1, min(120, (int)($in['duration_months'] ?? 1)));
            $end = self::endFor($start, $months);
        } else {
            $end = self::date($in['end_date'] ?? '');
            if (!$end || $end < $start) {
                throw new InvalidArgumentException('ڕێکەوتی کۆتایی دەبێت دوای ڕێکەوتی دەستپێک بێت');
            }
            $months = self::wholeMonths($start, $end) ?: null;
        }
        $clauses = self::cleanClauses($in['clauses'] ?? []);
        if (!$clauses) {
            throw new InvalidArgumentException('گرێبەست دەبێت لانیکەم یەک خاڵی هەبێت');
        }
        $num = static function ($v, int $dp = 2): ?float {
            $v = str_replace([',', '٬', ' '], '', (string)$v);
            $v = strtr($v, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '٫' => '.']);
            return $v === '' || !is_numeric($v) ? null : round(max(0, (float)$v), $dp);
        };
        $int = static fn($v): ?int => ($n = $num($v, 0)) === null ? null : (int)$n;
        return [
            'title'                 => self::text($in['title'] ?? '', 150) ?: self::DEFAULT_TITLE,
            'party1_name'           => self::text($in['party1_name'] ?? '', 150),
            'party1_mobile'         => self::text($in['party1_mobile'] ?? '', 30),
            'party1_id_no'          => self::text($in['party1_id_no'] ?? '', 50),
            'party2_name'           => self::text($in['party2_name'] ?? '', 150),
            'party2_mobile'         => self::text($in['party2_mobile'] ?? '', 30),
            'party2_id_no'          => self::text($in['party2_id_no'] ?? '', 50),
            'position'              => self::text($in['position'] ?? '', 150),
            'salary'                => $num($in['salary'] ?? ''),
            'hours'                 => $num($in['hours'] ?? ''),
            'hourly_rate'           => $num($in['hourly_rate'] ?? ''),
            'percent'               => ($p = $num($in['percent'] ?? '')) === null ? null : min(100, $p),
            'notice_months'         => $int($in['notice_months'] ?? ''),
            'renewal_notice_months' => $int($in['renewal_notice_months'] ?? ''),
            'duration_type'         => $type,
            'duration_months'       => $months,
            'start_date'            => $start,
            'end_date'              => $end,
            'intro'                 => self::text($in['intro'] ?? '', 255),
            'clauses'               => json_encode($clauses, JSON_UNESCAPED_UNICODE),
            'show_meta'             => !empty($in['show_meta']) ? 1 : 0,
            'signed_at'             => self::date($in['signed_at'] ?? ''),
            'notes'                 => trim((string)($in['notes'] ?? '')) ?: null,
        ];
    }

    /** «GK-2026-0007»: the year of the start, then the next number of that year. */
    private function nextNumber(string $start): string
    {
        $year = substr($start, 0, 4);
        $last = $this->db->fetch(
            "SELECT contract_no FROM hr_contracts WHERE contract_no LIKE :p ORDER BY contract_no DESC LIMIT 1",
            ['p' => 'GK-' . $year . '-%']
        );
        $n = $last ? (int)substr($last['contract_no'], -4) + 1 : 1;
        return sprintf('GK-%s-%04d', $year, $n);
    }

    /** A draft becomes the contract in force. */
    public function activate(int $id, int $userId, ?string $signedAt = null): void
    {
        $c = $this->get($id);
        if (!$c || $c['status'] !== 'draft') {
            throw new RuntimeException('تەنها گرێبەستی ڕەشنووس چالاک دەکرێت');
        }
        $this->db->update('hr_contracts', ['status' => 'active', 'signed_at' => self::date($signedAt ?? '') ?: date('Y-m-d'), 'updated_by' => $userId ?: null],
            'id = :id', ['id' => $id]);
    }

    /**
     * A party signs on the screen. When both have signed, a draft becomes
     * the contract in force, signed today. Returns whether that happened.
     */
    public function sign(int $id, int $party, ?string $signature, int $userId): bool
    {
        $c = $this->get($id);
        if (!$c || !in_array($c['status'], ['draft', 'active'], true)) {
            throw new RuntimeException('ئەم گرێبەستە واژوو ناکرێت');
        }
        if (!isset(self::PARTIES[$party])) {
            throw new InvalidArgumentException('لایەنێکی نەناسراو');
        }
        $signature = self::cleanSignature($signature);
        if ($signature === null) {
            throw new InvalidArgumentException('سەرەتا واژوو بکە');
        }
        $row = ['party' . $party . '_signature' => $signature, 'party' . $party . '_signed_at' => date('Y-m-d H:i:s'), 'updated_by' => $userId ?: null];
        $other = $party === 1 ? 2 : 1;
        $activated = $c['status'] === 'draft' && !empty($c['party' . $other . '_signature']);
        if ($activated) {
            $row += ['status' => 'active', 'signed_at' => $c['signed_at'] ?: date('Y-m-d')];
        }
        $this->db->update('hr_contracts', $row, 'id = :id', ['id' => $id]);
        return $activated;
    }

    /** Take a party's signature off (to sign again). */
    public function unsign(int $id, int $party, int $userId): void
    {
        $c = $this->get($id);
        if (!$c || !in_array($c['status'], ['draft', 'active'], true) || !isset(self::PARTIES[$party])) {
            throw new RuntimeException('ئەم واژووە لانابرێت');
        }
        $this->db->update('hr_contracts', ['party' . $party . '_signature' => null, 'party' . $party . '_signed_at' => null, 'updated_by' => $userId ?: null],
            'id = :id', ['id' => $id]);
    }

    /**
     * A signature as the pad sends it: a JPEG (or PNG) data URL, or ''/null
     * for none. Returns it or null; throws when it is not a real image.
     */
    public static function cleanSignature(?string $data): ?string
    {
        $data = trim((string)$data);
        if ($data === '') {
            return null;
        }
        $bin = preg_match('#^data:image/(jpeg|png);base64,([A-Za-z0-9+/=]+)$#', $data, $m) ? base64_decode($m[2], true) : false;
        if ($bin === false || strlen($bin) > self::SIGNATURE_MAX_BYTES || !@getimagesizefromstring($bin)) {
            throw new InvalidArgumentException('واژووەکە دروست نییە، دووبارە واژوو بکە');
        }
        return $data;
    }

    /** What the paper says, to tell whether a signed contract's wording changed. */
    public static function printedKey(array $c): string
    {
        $n = static fn($v) => $v === null || $v === '' ? null : (string)(float)$v;
        $out = [];
        foreach (['title', 'party1_name', 'party1_mobile', 'party1_id_no', 'party2_name', 'party2_mobile', 'party2_id_no', 'position', 'intro', 'start_date', 'end_date'] as $k) {
            $out[$k] = trim((string)($c[$k] ?? ''));
        }
        foreach (['salary', 'hours', 'hourly_rate', 'percent', 'notice_months', 'renewal_notice_months', 'duration_months'] as $k) {
            $out[$k] = $n($c[$k] ?? null);
        }
        $out['clauses'] = self::decodeClauses($c['clauses'] ?? []);
        return json_encode($out, JSON_UNESCAPED_UNICODE);
    }

    /**
     * Renew: a new contract with the same wording and terms, from the day
     * after this one ends, for the same length (or $months / an end date when
     * given); this one is marked renewed. The new one is a draft unless
     * $activate, so the pay can be changed first.
     */
    public function renew(int $id, int $userId, array $opts = []): int
    {
        $c = $this->get($id);
        if (!$c || !in_array($c['status'], ['active', 'draft'], true)) {
            throw new RuntimeException('تەنها گرێبەستی چالاک نوێ دەکرێتەوە');
        }
        $start = self::date($opts['start_date'] ?? '') ?: date('Y-m-d', strtotime($c['end_date'] . ' +1 day'));
        $in = $c;
        $in['clauses'] = $c['clauses'];
        $in['start_date'] = $start;
        $type = isset(self::DURATION_TYPES[$opts['duration_type'] ?? '']) ? $opts['duration_type'] : $c['duration_type'];
        $in['duration_type'] = $type;
        $months = (int)($opts['duration_months'] ?? 0) ?: (int)($c['duration_months'] ?? 0) ?: 12;
        $in['duration_years'] = max(1, intdiv($months, 12));
        $in['duration_months'] = $months;
        if ($type === 'custom') {
            $len = (int)round((strtotime($c['end_date']) - strtotime($c['start_date'])) / 86400);
            $in['end_date'] = self::date($opts['end_date'] ?? '') ?: date('Y-m-d', strtotime($start . ' +' . $len . ' days'));
        }
        foreach (['salary', 'hours', 'hourly_rate', 'percent'] as $k) {
            if (isset($opts[$k]) && $opts[$k] !== '') {
                $in[$k] = $opts[$k];
            }
        }
        $in['signed_at'] = null;
        $in['notes'] = '';
        $in['renewed_from_id'] = $id;
        $this->db->beginTransaction();
        try {
            $newId = $this->save(null, (int)$c['employee_id'], $in, $userId, !empty($opts['activate']));
            $this->db->update('hr_contracts', ['status' => 'renewed', 'updated_by' => $userId ?: null], 'id = :id', ['id' => $id]);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
        return $newId;
    }

    /** End a contract before its term. */
    public function terminate(int $id, int $userId, ?string $date, string $reason): void
    {
        $c = $this->get($id);
        if (!$c || !in_array($c['status'], ['active', 'draft'], true)) {
            throw new RuntimeException('ئەم گرێبەستە هەڵناوەشێنرێتەوە');
        }
        $this->db->update('hr_contracts', [
            'status' => 'terminated', 'terminated_at' => self::date($date ?? '') ?: date('Y-m-d'),
            'termination_reason' => self::text($reason, 255) ?: null, 'updated_by' => $userId ?: null,
        ], 'id = :id', ['id' => $id]);
        $this->reopenSource($c, $userId);
    }

    /** Only a draft may be deleted; a signed contract stays in the history. */
    public function delete(int $id): void
    {
        $c = $this->get($id);
        if (!$c || $c['status'] !== 'draft') {
            throw new RuntimeException('تەنها گرێبەستی ڕەشنووس دەسڕدرێتەوە');
        }
        $this->db->query("DELETE FROM hr_contracts WHERE id = ?", [$id]);
        $this->reopenSource($c, 0);
    }

    /** A renewal that was never signed is gone: the contract it renewed is the one in force again. */
    private function reopenSource(array $c, int $userId): void
    {
        if ($c['status'] === 'draft' && !empty($c['renewed_from_id'])) {
            $this->db->update('hr_contracts', ['status' => 'active', 'updated_by' => $userId ?: null],
                "id = :id AND status = 'renewed'", ['id' => (int)$c['renewed_from_id']]);
        }
    }

    // ── the wording, filled ────────────────────────────────────────────

    /**
     * The values the placeholders take, as they are printed; a value not
     * given is a blank to fill by hand, as on the paper contract.
     */
    public static function values(array $c): array
    {
        $blank = str_repeat("\u{00A0}", 10);
        $money = static fn($v) => $v === null || $v === '' || (float)$v <= 0 ? $blank : number_format((float)$v, 0);
        $plain = static fn($v) => trim((string)$v) === '' ? $blank : trim((string)$v);
        $number = static fn($v) => $v === null || $v === '' ? $blank : rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.');
        return [
            'position'              => $plain($c['position'] ?? ''),
            'salary'                => $money($c['salary'] ?? null),
            'hours'                 => $number($c['hours'] ?? null),
            'hourly_rate'           => $money($c['hourly_rate'] ?? null),
            'percent'               => $number($c['percent'] ?? null),
            'notice_months'         => $number($c['notice_months'] ?? null),
            'renewal_notice_months' => $number($c['renewal_notice_months'] ?? null),
            'duration'              => ($d = self::durationText($c)) !== '' ? $d : $blank,
            'start_date'            => $plain($c['start_date'] ?? ''),
            'end_date'              => $plain($c['end_date'] ?? ''),
            'party1_name'           => $plain($c['party1_name'] ?? ''),
            'party2_name'           => $plain($c['party2_name'] ?? ''),
        ];
    }

    /**
     * The clauses with their placeholders filled, HTML-escaped; each value
     * wrapped in $open/$close (the page bolds it, the PDF too).
     */
    public static function renderClauses(array $c, string $open = '<b class="v">', string $close = '</b>'): array
    {
        $values = self::values($c);
        $out = [];
        foreach ((array)$c['clauses'] as $clause) {
            $html = htmlspecialchars((string)$clause, ENT_QUOTES, 'UTF-8');
            $html = preg_replace_callback('/\{([a-z0-9_]+)\}/', function ($m) use ($values, $open, $close) {
                if (!array_key_exists($m[1], $values)) {
                    return $m[0];
                }
                $v = htmlspecialchars($values[$m[1]], ENT_QUOTES, 'UTF-8');
                // a blank stays a plain gap inside the brackets, to fill by hand
                if (trim($values[$m[1]], "\u{00A0} ") === '') {
                    return $v;
                }
                // numbers and dates read left to right inside the Kurdish line
                return preg_match('/^[\d\s.,\-\/\x{00A0}]+$/u', $values[$m[1]]) ? $open . '<bdi dir="ltr">' . $v . '</bdi>' . $close : $open . $v . $close;
            }, $html);
            $out[] = $html;
        }
        return $out;
    }

    // ── helpers ────────────────────────────────────────────────────────

    public static function decodeClauses($raw): array
    {
        if (is_array($raw)) {
            return array_values($raw);
        }
        $a = json_decode((string)$raw, true);
        return is_array($a) ? array_values(array_filter(array_map('strval', $a), fn($s) => trim($s) !== '')) : [];
    }

    private static function cleanClauses($in): array
    {
        $out = [];
        foreach ((array)$in as $c) {
            $c = trim(preg_replace('/\s+/u', ' ', (string)$c));
            // a number typed at the start is the printed numbering's, not the clause's
            $c = preg_replace('/^[\d٠-٩]+\s*[\-_.)]\s*/u', '', $c);
            if ($c !== '') {
                $out[] = mb_substr($c, 0, 2000);
            }
        }
        return $out;
    }

    private static function text($v, int $max): string
    {
        return mb_substr(trim((string)$v), 0, $max);
    }

    private static function date($v): ?string
    {
        $v = trim((string)$v);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            return null;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $v));
        return checkdate($m, $d, $y) ? $v : null;
    }
}
