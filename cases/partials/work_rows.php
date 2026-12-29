<?php
/**
 * How the case page groups work rows and draws them — one source for the
 * receipt pane (invoice_pane.php) and for the table of every receipt's work
 * (all_work_pane.php), so the two can never drift.
 */

if (!function_exists('case_work_groups')) {
    /**
     * Group by treatment + price + clinical location. Whole-arch and service
     * work intentionally stays outside the tooth quadrants: it is one billable
     * job, not a hidden list of synthetic teeth.
     *
     * Returns [$groups, $done]; $done[key] is ئیشی تەواوبوو of that group:
     * how many of its rows carry the ✓, and the latest one.
     */
    function case_work_groups(array $rows, $dentalChart, array $palmerNumbers): array
    {
        $quadKeys = ['UR' => 'upper_right', 'UL' => 'upper_left', 'LR' => 'lower_right', 'LL' => 'lower_left'];
        $groups = [];
        $groupDone = [];
        foreach ($rows as $ct) {
            if (($ct['status'] ?? '') === 'cancelled') continue;
            $archType = in_array(($ct['arch_type'] ?? 'none'), ['upper', 'lower'], true)
                ? $ct['arch_type'] : 'none';
            // Any treatment may be saved with or without a tooth; the row decides.
            $requiresTooth = $archType === 'none' && !empty($ct['tooth_number']);
            $key = ($ct['treatment_id'] ?? 0) . '_' . $ct['treatment_name'] . '_' . $ct['unit_price']
                . '_' . $archType . '_' . ($requiresTooth ? 'tooth' : 'service');
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'group_uid' => 'tg-' . (int)$ct['id'],
                    'treatment_id' => (int)($ct['treatment_id'] ?? 0),
                    'treatment_name' => $ct['treatment_name'],
                    'unit_price'     => $ct['unit_price'],
                    'arch_type' => $archType,
                    'requires_tooth' => $requiresTooth,
                    'upper_left' => [], 'upper_right' => [], 'lower_left' => [], 'lower_right' => [],
                    'upper_left_fdi' => [], 'upper_right_fdi' => [], 'lower_left_fdi' => [], 'lower_right_fdi' => [],
                    'total_quantity' => 0, 'total_price' => 0, 'discount' => 0, 'treatment_ids' => [],
                ];
                $groupDone[$key] = ['n' => 0, 'last' => null];
            }
            if (!empty($ct['done_at'])) {
                $groupDone[$key]['n']++;
                if ($groupDone[$key]['last'] === null || $ct['done_at'] > $groupDone[$key]['last']['done_at']) {
                    $groupDone[$key]['last'] = ['done_at' => $ct['done_at'], 'by' => $ct['done_by_name'] ?? ''];
                }
            }
            if ($requiresTooth && $ct['tooth_number']) {
                $q = $dentalChart->getQuadrant($ct['tooth_number']);
                if (isset($quadKeys[$q])) {
                    $groups[$key][$quadKeys[$q]][] = $palmerNumbers[$ct['tooth_number']] ?? $ct['tooth_number'];
                    $groups[$key][$quadKeys[$q] . '_fdi'][] = $ct['tooth_number'];
                }
            }
            $groups[$key]['total_quantity'] += $ct['quantity'];
            $groups[$key]['total_price']    += $ct['final_price'];
            $groups[$key]['discount']       += $ct['discount'];
            $groups[$key]['treatment_ids'][] = $ct['id'];
        }
        return [$groups, $groupDone];
    }

    /**
     * The «ناوەڕۆک» cell of a grouped row: the work's name and its ✓ pill.
     *
     * ئیشی تەواوبوو is apart from the money, so it does not ask whether the
     * receipt is a draft. The day it was marked is written beside «تەواو بوو»;
     * who marked it is in the hint. assets/js/work-done.js repaints the pill
     * with the same words. Without $canMark a row already marked only says so.
     */
    function case_work_desc_cell(array $gt, array $done, bool $canMark): string
    {
        $name = htmlspecialchars($gt['treatment_name']);
        $of = count($gt['treatment_ids']);
        $n = (int)$done['n'];
        if (!$canMark && !$n) {
            return $name;
        }
        $all = $n === $of;
        $last = $done['last'];
        $day = $last ? str_replace('-', '/', substr($last['done_at'], 0, 10)) : '';
        $title = $last ? 'تەواو بوو — ' . $day . ($last['by'] ? ' · ' . $last['by'] : '') : 'ئەم ئیشە تەواو بوو';
        $label = $all
            ? 'تەواو بوو' . ($day !== '' ? ' <bdi class="wd-day">' . $day . '</bdi>' : '')
            : ($n ? "<bdi>{$n}/{$of}</bdi> تەواو" : 'تەواو بوو؟');
        $class = 'wd-pill' . ($all ? ' is-done' : ($n ? ' is-part' : '')) . ($canMark ? '' : ' is-static');
        $open = $canMark
            ? '<button type="button" onclick="WorkDone.pill(this)" aria-pressed="' . ($all ? 'true' : ($n ? 'mixed' : 'false'))
                . '" data-work-done="' . implode(',', array_map('intval', $gt['treatment_ids'])) . '"'
            : '<span';
        return '<div class="rt-desc-line"><span>' . $name . '</span>'
            . $open . ' class="' . $class . '" title="' . htmlspecialchars($title) . '">'
            . '<i class="fas fa-check"></i><span class="wd-label">' . $label . '</span>'
            . ($canMark ? '</button>' : '</span>') . '</div>';
    }

    /** The «چارتی ددان» cell: the arch, «بێ ژمارەی ددان», or the teeth in their four quadrants. */
    function case_work_teeth_cell(array $gt): string
    {
        if ($gt['arch_type'] === 'upper') {
            return '<span class="rt-location-badge is-upper"><i class="fas fa-teeth-open"></i> ماکزیلا / سەرەوە</span>';
        }
        if ($gt['arch_type'] === 'lower') {
            return '<span class="rt-location-badge is-lower"><i class="fas fa-teeth-open"></i> ماندیبل / خوارەوە</span>';
        }
        if (!$gt['requires_tooth']) {
            return '<span class="rt-location-badge is-service"><i class="fas fa-briefcase-medical"></i> بێ ژمارەی ددان</span>';
        }
        if (!($gt['upper_right'] || $gt['upper_left'] || $gt['lower_right'] || $gt['lower_left'])) {
            return '';
        }
        $cell = fn($k) => htmlspecialchars(implode(',', $gt[$k]));
        return '<div class="tooth-cross">'
            . '<span class="tc-ur">' . $cell('upper_right') . '</span>'
            . '<span class="tc-ul">' . $cell('upper_left') . '</span>'
            . '<span class="tc-lr">' . $cell('lower_right') . '</span>'
            . '<span class="tc-ll">' . $cell('lower_left') . '</span>'
            . '</div>';
    }
}
