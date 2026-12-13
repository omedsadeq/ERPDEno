<?php
/**
 * گرێبەستی کارکردن — the document, laid out as the clinic's paper contract:
 * the title in the middle, the two parties side by side (the first on the
 * right) with their mobile and ID number, the opening line, the numbered
 * clauses, and the two signatures at the end — each party's box carries the
 * signature drawn on the screen, the name and the day it was signed.
 *
 * Navy ink, a teal accent; tables only, so the same markup prints through
 * mPDF (hr/contract-pdf.php, which adds the page footer and the faint logo)
 * and shows as the live preview while a contract is written
 * (hr/contract-edit.php).
 *
 * $c is a contract row (classes/HrContract.php) or a template made to look
 * like one (a blank contract to fill by hand).
 */

require_once __DIR__ . '/../classes/HrContract.php';

const GK_NAVY = '#1f3864';
const GK_TEAL = '#0f766e';
const GK_LINE = '#c9d4e5';
const GK_TINT = '#f3f6fb';

/** The document's style. $forPdf: mPDF's units; else the screen preview's, scoped to .gk-doc. */
function hr_contract_doc_css(bool $forPdf): string
{
    $n = GK_NAVY;
    $t = GK_TEAL;
    $l = GK_LINE;
    $g = GK_TINT;
    if ($forPdf) {
        // NRT has no bold face: a thin outline in the ink colour draws the
        // heavy letters of the paper contract; a table cell does not inherit it
        return "<style>
body { font-family: nrt; direction: rtl; color: $n; font-size: 12pt; text-outline: 0.14mm $n; }
.gk-title { text-align: center; font-size: 17pt; margin: 0; text-outline: 0.22mm $n; }
.gk-orn { width: 34mm; margin: 2.2mm auto 6mm; border-bottom: 0.8mm solid $t; }
.gk-meta { text-align: center; font-size: 8.5pt; color: #5b6b85; margin: -3mm 0 5mm; text-outline: 0; }
.gk-pbox { background: $g; border: 0.3mm solid $l; border-radius: 3mm; padding: 2.5mm 4mm 0.5mm; margin-bottom: 4.5mm; }
.gk-parties { width: 100%; border-collapse: collapse; }
.gk-parties td { width: 50%; padding: 0 0 2.6mm; vertical-align: top; font-size: 12pt; text-outline: 0.14mm $n; }
.gk-parties td.p1 { border-left: 0.3mm solid $l; }
.gk-parties td.p2 { padding-right: 5mm; }
.gk-parties .lbl { color: $t; text-outline: 0.14mm $t; }
.gk-intro { margin: 0 0 4mm; color: $t; text-outline: 0.14mm $t; }
/* a clause is never cut in two by the page, as on the paper contract */
.gk-clause { text-align: right; line-height: 1.9; margin: 0 0 2.6mm; page-break-inside: avoid; }
.gk-clause .n { color: $t; text-outline: 0.16mm $t; }
.gk-sign { width: 100%; border-collapse: separate; border-spacing: 0; margin-top: 9mm; page-break-inside: avoid; }
.gk-sign td { text-align: center; vertical-align: middle; text-outline: 0.14mm $n; }
.gk-sign td.gap { width: 8%; border: 0; }
.gk-sign td.h { width: 46%; background: #e8eef7; border: 0.3mm solid $l; padding: 2mm 0; font-size: 12pt; }
.gk-sign td.h small { color: #5b6b85; font-size: 9pt; text-outline: 0; }
.gk-sign td.s { height: 25mm; border-left: 0.3mm solid $l; border-right: 0.3mm solid $l; padding: 1mm 3mm 0; }
.gk-sign td.w { border-left: 0.3mm solid $l; border-right: 0.3mm solid $l; padding: 1.5mm 3mm 0.5mm; }
.gk-sign .ln { border-top: 0.3mm dotted #7b8aa5; margin: 0 7mm 1.5mm; height: 0.1mm; }
.gk-sign td.d { border: 0.3mm solid $l; border-top: 0; padding: 0.5mm 0 2.5mm; font-size: 9pt; color: #5b6b85; text-outline: 0; }
</style>";
    }
    return "<style>
.gk-doc{background:#fff;color:$n;direction:rtl;font-family:var(--app-font-family,NRT,Tahoma,sans-serif);font-weight:700;
    padding:42px 46px 46px;box-shadow:0 6px 24px rgba(15,23,42,.10);border:1px solid #e2e8f0;border-radius:6px;font-size:15px;line-height:1.95;
    background-image:linear-gradient(to bottom,$n 0,$n 5px,#fff 5px,#fff 8px,$t 8px,$t 10px,transparent 10px)}
.gk-doc .gk-title{text-align:center;font-size:22px;font-weight:800;margin:0}
.gk-doc .gk-orn{width:120px;margin:6px auto 20px;border-bottom:3px solid $t;border-radius:3px}
.gk-doc .gk-meta{text-align:center;font-size:11.5px;color:#5b6b85;font-weight:600;margin:-10px 0 16px}
.gk-doc .gk-pbox{background:$g;border:1px solid $l;border-radius:12px;padding:10px 16px 2px;margin-bottom:16px}
.gk-doc .gk-parties{width:100%;border-collapse:collapse}
.gk-doc .gk-parties td{width:50%;padding:0 0 8px;vertical-align:top}
.gk-doc .gk-parties td.p1{border-left:1px solid $l}
.gk-doc .gk-parties td.p2{padding-right:18px}
.gk-doc .gk-parties .lbl{color:$t}
.gk-doc .gk-intro{margin:0 0 12px;color:$t}
.gk-doc .gk-clause{text-align:right;margin:0 0 9px}
.gk-doc .gk-clause .n{color:$t}
.gk-doc .gk-clause .v{color:#0b5cad;background:#eef6ff;border-radius:4px;padding:0 3px}
.gk-doc .gk-sign{width:100%;border-collapse:separate;border-spacing:0;margin-top:30px}
.gk-doc .gk-sign td{text-align:center;vertical-align:middle}
.gk-doc .gk-sign td.gap{width:8%}
.gk-doc .gk-sign td.h{width:46%;background:#e8eef7;border:1px solid $l;border-radius:10px 10px 0 0;padding:7px 0}
.gk-doc .gk-sign td.h small{color:#5b6b85;font-weight:600;font-size:12px}
.gk-doc .gk-sign td.s{height:96px;border-left:1px solid $l;border-right:1px solid $l;padding:4px 10px 0}
.gk-doc .gk-sign td.s img{max-height:88px;max-width:100%;mix-blend-mode:multiply}
.gk-doc .gk-sign td.w{border-left:1px solid $l;border-right:1px solid $l;padding:4px 10px 0}
.gk-doc .gk-sign .ln{border-top:1px dotted #7b8aa5;margin:0 14% 4px}
.gk-doc .gk-sign td.d{border:1px solid $l;border-top:0;border-radius:0 0 10px 10px;padding:0 0 8px;font-size:12px;color:#5b6b85;font-weight:600}
@media(max-width:640px){.gk-doc{padding:22px 18px 28px;font-size:13.5px}}
</style>";
}

/** The document's body. */
function hr_contract_doc_html(array $c, bool $forPdf): string
{
    $e = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $ltr = static fn($v) => '<bdi dir="ltr">' . $e($v) . '</bdi>';
    $p = static fn($v) => trim((string)$v) === '' ? '' : $e($v);
    $clauses = HrContract::renderClauses($c, '<b class="v">', '</b>');

    $html = '<div class="gk-title">' . $e($c['title'] ?: HrContract::DEFAULT_TITLE) . '</div><div class="gk-orn"></div>';
    if (!empty($c['show_meta']) && !empty($c['contract_no'])) {
        $html .= '<div class="gk-meta">ژمارە: ' . $ltr($c['contract_no']) . ' &nbsp;·&nbsp; لە ' . $ltr($c['start_date']) . ' بۆ ' . $ltr($c['end_date']) . '</div>';
    }
    $cell = static fn(string $label, string $value) => '<span class="lbl">' . $label . '/</span> ' . $value;
    $phone = static fn($v) => trim((string)$v) !== '' ? $ltr($v) : '';
    $html .= '<div class="gk-pbox"><table class="gk-parties">'
        . '<tr><td class="p1">' . $cell('لایەنی یەکەم', $p($c['party1_name'])) . '</td><td class="p2">' . $cell('لایەنی دووەم', $p($c['party2_name'])) . '</td></tr>'
        . '<tr><td class="p1">' . $cell('موبایل', $phone($c['party1_mobile'])) . '</td><td class="p2">' . $cell('موبایل', $phone($c['party2_mobile'])) . '</td></tr>'
        . '<tr><td class="p1">' . $cell('ژمارەی ناسنامە', $phone($c['party1_id_no'])) . '</td><td class="p2">' . $cell('ژمارەی ناسنامە', $phone($c['party2_id_no'])) . '</td></tr>'
        . '</table></div>';
    if (trim((string)($c['intro'] ?? '')) !== '') {
        $html .= '<div class="gk-intro">' . $e($c['intro']) . '</div>';
    }
    foreach ($clauses as $i => $clause) {
        $html .= '<div class="gk-clause"><span class="n">' . ($i + 1) . '-</span> ' . $clause . '</div>';
    }

    // the first party signs as on the paper: «دکتۆر / هێرش حسن شێروانی»
    $signName = static function (string $name) use ($e): string {
        $name = trim($name);
        return $name === '' ? '&nbsp;' : (preg_match('/^(دکتۆر|د\.)\s*(.+)$/u', $name, $m) ? 'دکتۆر / ' . $e(trim($m[2])) : $e($name));
    };
    $sig = static function (int $n) use ($c, $e, $forPdf): string {
        $img = (string)($c['party' . $n . '_signature'] ?? '');
        return $img === '' ? '' : '<img src="' . $e($img) . '" alt="واژوو"' . ($forPdf ? ' style="height:21mm;"' : '') . '>';
    };
    $date = static function (int $n) use ($c, $ltr): string {
        $at = (string)($c['party' . $n . '_signed_at'] ?? '');
        return 'ڕێکەوت: ' . ($at !== '' ? $ltr(substr($at, 0, 10)) : '..... / ..... / ..........');
    };
    $html .= '<table class="gk-sign">'
        . '<tr><td class="h">لایەنی یەکەم <small>(خاوەنکار)</small></td><td class="gap"></td><td class="h">لایەنی دووەم <small>(کارمەند)</small></td></tr>'
        . '<tr><td class="s">' . $sig(1) . '</td><td class="gap"></td><td class="s">' . $sig(2) . '</td></tr>'
        . '<tr><td class="w"><div class="ln"></div>' . $signName((string)$c['party1_name']) . '</td><td class="gap"></td><td class="w"><div class="ln"></div>' . ($p($c['party2_name']) ?: '&nbsp;') . '</td></tr>'
        . '<tr><td class="d">' . $date(1) . '</td><td class="gap"></td><td class="d">' . $date(2) . '</td></tr>'
        . '</table>';
    return $html;
}

/** The PDF's footer on every page: the contract and its page of the whole. */
function hr_contract_doc_footer(array $c): string
{
    $e = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $what = $e($c['title'] ?: HrContract::DEFAULT_TITLE)
        . (!empty($c['contract_no']) ? ' &nbsp;·&nbsp; <bdi dir="ltr">' . $e($c['contract_no']) . '</bdi>' : '')
        . (!empty($c['party2_name']) ? ' &nbsp;·&nbsp; ' . $e($c['party2_name']) : '');
    return '<table width="100%" dir="rtl" style="border-top:0.3mm solid ' . GK_LINE . ';font-family:nrt;font-size:8.5pt;color:#5b6b85;padding-top:1.5mm"><tr>'
        . '<td style="text-align:right">' . $what . '</td>'
        . '<td style="text-align:left;width:30%">لاپەڕە {PAGENO} لە {nbpg}</td></tr></table>';
}

/** A blank contract from the template, to print and fill by hand. */
function hr_contract_blank(array $t): array
{
    return [
        'title' => $t['title'], 'contract_no' => '', 'show_meta' => 0,
        'party1_name' => $t['party1_name'], 'party1_mobile' => $t['party1_mobile'], 'party1_id_no' => $t['party1_id_no'],
        'party2_name' => '', 'party2_mobile' => '', 'party2_id_no' => '',
        'position' => '', 'salary' => null, 'hours' => null, 'hourly_rate' => null, 'percent' => null,
        'notice_months' => 3, 'renewal_notice_months' => 2, 'duration_type' => 'annual', 'duration_months' => 12,
        'start_date' => date('Y-m-d'), 'end_date' => HrContract::endFor(date('Y-m-d'), 12),
        'intro' => $t['intro'], 'clauses' => $t['clauses'],
    ];
}
