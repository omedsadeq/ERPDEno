<?php
/**
 * ئیشی دووبارە (classes/WorkRepeat.php): the same work on another receipt of
 * the case is found, asked about and listed — never decided here.
 * «هەموو ئیشەکان» (cases/partials/all_work_pane.php): the work of the receipts
 * that are with the accountant, in one table.
 * کەیسی کۆن after a receipt was sent (CaseManager::setHistorical).
 */

require_once __DIR__ . '/../../classes/WorkRepeat.php';
require_once __DIR__ . '/../../classes/CaseManager.php';
require_once __DIR__ . '/../../classes/CaseInvoice.php';
require_once __DIR__ . '/../../classes/DentalChart.php';

$db = fx_db();
$cm = new CaseManager();
$ci = new CaseInvoice();
$wrDoctor = fx_user('doctor');
$wrOther = fx_user('doctor');
$wrAdmin = fx_user('admin');
$wrCase = fx_case(fx_folder(fx_patient(), $wrDoctor));
$wrCat = fn($name, $price) => (int)$db->insert('treatments', ['treatment_code' => 'WR' . substr(uniqid(), -9),
    'treatment_name' => $name, 'category' => 'other', 'default_price' => $price, 'is_active' => 1]);
$wrOrtho = $wrCat('ڕاستکردنەوەی ددان', 2750000);
$wrImplant = $wrCat('چاندنی ددان', 550000);
$wrAdd = function ($case, $invoice, $tid, $name, $tooth, $price, $arch = 'none', $qty = 1) use ($cm, $wrDoctor) {
    $r = $cm->addTreatment($case, ['treatment_id' => $tid, 'treatment_name' => $name, 'tooth_number' => $tooth,
        'arch_type' => $arch, 'quantity' => $qty, 'unit_price' => $price, 'invoice_id' => $invoice, 'performed_by' => $wrDoctor]);
    return (int)$r['treatment_id'];
};
$wrDay = fn($invoice, $day) => $db->update('case_invoices', ['work_date' => $day], 'id = :id', ['id' => $invoice]);

// ── the first receipt: approved in September ────────────────────────────────
$wrFirst = fx_invoice($wrCase, $wrDoctor, 'sent', 'approved', 3300000);
$wrDay($wrFirst, '2026-09-22');
$wrA = $wrAdd($wrCase, $wrFirst, $wrOrtho, 'ڕاستکردنەوەی ددان', null, 2750000);
$wrB = $wrAdd($wrCase, $wrFirst, $wrImplant, 'چاندنی ددان', 16, 550000);
$wrC = $wrAdd($wrCase, $wrFirst, null, 'كیفی میته‌ڵ', null, 125000, 'upper');   // typed by hand, Arabic ك and a half-space

$item = fn($tid, $name, $tooth, $arch = 'none') => ['treatment_id' => $tid, 'treatment_name' => $name, 'tooth_number' => $tooth, 'arch_type' => $arch];

$found = WorkRepeat::earlier($wrCase, [$item($wrOrtho, 'ڕاستکردنەوەی ددان', null)]);
$t->assertSame(1, count($found), 'work without a tooth is found on the earlier receipt');
$t->assertSame('2026-09-22', $found[0]['work_date'], 'with the day of that receipt');
$t->assertSame('پەسەندکراو', $found[0]['state'], 'and its state in words');
$t->assertSame([$wrA], $found[0]['ids'], 'the row it is');
$t->assertEqualsMoney(2750000, $found[0]['price'], 'and what it cost');

$t->assertSame(1, count(WorkRepeat::earlier($wrCase, [$item($wrImplant, 'چاندنی ددان', 16)])), 'the same work on the same tooth is found');
$t->assertSame([], WorkRepeat::earlier($wrCase, [$item($wrImplant, 'چاندنی ددان', 15)]), 'the same work on another tooth is new work');
$t->assertSame([], WorkRepeat::earlier($wrCase, [$item($wrOrtho, 'ڕاستکردنەوەی ددان', 16)]), 'another work on that tooth is new work');
$t->assertSame([], WorkRepeat::earlier($wrCase, [$item($wrImplant, 'چاندنی ددان', null)]), 'with a tooth and without one are not the same place');
$t->assertSame(1, count(WorkRepeat::earlier($wrCase, [$item(null, 'کیفی میتەڵ', null, 'upper')])), 'a typed name matches whatever the keyboard wrote ك and the half-space as');
$t->assertSame([], WorkRepeat::earlier($wrCase, [$item(null, 'کیفی میتەڵ', null, 'lower')]), 'the other arch is another place');
$t->assertSame(1, count(WorkRepeat::earlier($wrCase, [$item(null, 'ڕاستکردنەوەی  ددان ', null)])), 'a name alone finds the catalog work too');
$t->assertSame([], WorkRepeat::earlier($wrCase, [$item($wrOrtho, 'ڕاستکردنەوەی ددان', null)], $wrFirst), 'the receipt the work goes onto is not asked about');
$t->assertSame(2, count(WorkRepeat::earlier($wrCase, [$item($wrOrtho, '', null), $item($wrImplant, '', 16), $item($wrImplant, '', 17)])), 'several works at once: each one found is a line');

// a cancelled row, and a cancelled receipt, are not work the case holds
$wrGone = fx_invoice($wrCase, $wrDoctor, 'sent', 'cancelled', 0);
$wrAdd($wrCase, $wrGone, $wrImplant, 'چاندنی ددان', 26, 550000);
$t->assertSame([], WorkRepeat::earlier($wrCase, [$item($wrImplant, 'چاندنی ددان', 26)]), 'work on a cancelled receipt is not found');
$wrDead = $wrAdd($wrCase, $wrFirst, $wrImplant, 'چاندنی ددان', 36, 550000);
$db->update('case_treatments', ['status' => 'cancelled'], 'id = :id', ['id' => $wrDead]);
$t->assertSame([], WorkRepeat::earlier($wrCase, [$item($wrImplant, 'چاندنی ددان', 36)]), 'a cancelled row is not found');

// another case of the same patient is another case
$wrCase2 = fx_case(fx_folder(fx_patient(), $wrDoctor));
$t->assertSame([], WorkRepeat::earlier($wrCase2, [$item($wrOrtho, 'ڕاستکردنەوەی ددان', null)]), 'another case is not looked at');

// ── looking for the open receipt makes none ─────────────────────────────────
$receipts = fn($case) => (int)$db->fetch('SELECT COUNT(*) n FROM case_invoices WHERE case_id = ?', [$case])['n'];
$n = $receipts($wrCase);
$t->assertSame(0, $ci->activeDraftId($wrCase), 'no receipt is open for today');
$t->assertSame($n, $receipts($wrCase), 'and asking did not make one');
$wrToday = (int)$ci->getOrCreateActiveDraft($wrCase, $wrDoctor);
$t->assertSame($wrToday, $ci->activeDraftId($wrCase), 'once it exists it is the one found');
$t->assertSame($wrToday, (int)$ci->getOrCreateActiveDraft($wrCase, $wrDoctor), 'and the one new work goes onto');

// ── the doctor typed the earlier work again, and one new work ───────────────
$wrA2 = $wrAdd($wrCase, $wrToday, $wrOrtho, 'ڕاستکردنەوەی ددان', null, 2750000);
$wrB2 = $wrAdd($wrCase, $wrToday, $wrImplant, 'چاندنی ددان', 16, 550000);
$wrNew = $wrAdd($wrCase, $wrToday, $wrImplant, 'چاندنی ددان', 17, 550000);
$ok = fn($id) => $db->fetch('SELECT repeat_ok_at, repeat_ok_by FROM case_treatments WHERE id = ?', [$id]);
$t->assertSame(null, $ok($wrA2)['repeat_ok_at'], 'nobody has answered for a repeat until somebody does');

$mine = fn($groups, $case) => array_values(array_filter($groups, fn($g) => $g['case_id'] === $case));
$open = $mine(WorkRepeat::groups(), $wrCase);
$t->assertSame(2, count($open), 'the report lists the two works that sit on two receipts');
$t->assertEqualsMoney(3300000, array_sum(array_column($open, 'extra')), 'and the money on the repeats');
$t->assertSame([false, true], array_column($open[0]['receipts'], 'is_repeat'), 'the first receipt is the work, the later one the repeat');
$t->assertSame('2026-09-22', $open[0]['receipts'][0]['work_date'], 'oldest receipt first');
$t->assertSame([], $mine(WorkRepeat::groups(null, true), $wrCase), 'nothing is answered yet');
$t->assertSame(2, count($mine(WorkRepeat::groups($wrDoctor), $wrCase)), 'a doctor sees the repeats on their own receipts');
$t->assertSame([], $mine(WorkRepeat::groups($wrOther), $wrCase), 'and not another doctor\'s');

// «ئیشێکی نوێیە»: only the rows that do repeat are stamped
$t->assertSame(1, WorkRepeat::confirm($wrCase, [$wrB2, $wrNew], $wrDoctor), 'of the two rows just added, one repeats earlier work');
$t->assertSame($wrDoctor, (int)$ok($wrB2)['repeat_ok_by'], 'it says who answered');
$t->assertSame(null, $ok($wrNew)['repeat_ok_at'], 'work that repeats nothing carries no answer');
$t->assertSame(0, WorkRepeat::confirm($wrCase, [$wrB2], $wrDoctor), 'answering twice changes nothing');
$open = $mine(WorkRepeat::groups(), $wrCase);
$t->assertSame(1, count($open), 'the answered one has left the open list');
$t->assertSame('ڕاستکردنەوەی ددان', $open[0]['treatment_name'], 'the other is still to be looked at');
$t->assertSame([$wrA2], $open[0]['open_ids'], 'by its repeat row');
$answered = $mine(WorkRepeat::groups(null, true), $wrCase);
$t->assertSame(1, count($answered), 'and is among the answered');
$t->assertSame('Test doctor', substr($answered[0]['ok_by'], 0, 11), 'with who said so');

// the accountant looked at the other one, then took it back
$t->assertSame(1, WorkRepeat::setOk($wrCase, [$wrA2], $wrAdmin, true), 'the report can say a repeat is real work');
$t->assertSame([], $mine(WorkRepeat::groups(), $wrCase), 'then nothing of the case is open');
$t->assertSame(0, WorkRepeat::setOk($wrCase2, [$wrA2], $wrAdmin, false), 'a row is only answered for through its own case');
$t->assertSame(1, WorkRepeat::setOk($wrCase, [$wrA2], $wrAdmin, false), 'and the answer can be taken back');
$t->assertSame(1, count($mine(WorkRepeat::groups(), $wrCase)), 'which puts it back on the list');

// no money moved through any of it
$t->assertEqualsMoney(2750000, $db->fetch('SELECT final_price FROM case_treatments WHERE id = ?', [$wrA2])['final_price'], 'answering for a row never touches its price');

// ── every add on the case page asks first, before a receipt is made ─────────
$page = file_get_contents(__DIR__ . '/../../cases/view.php');
$t->assertSame(4, substr_count($page, 'case_view_repeat_guard('), 'the three ways of adding work ask (and the one definition)');
foreach (["'add_treatment'", "'add_treatment_bulk'", "'add_arch_treatment'"] as $act) {
    $from = strpos($page, '$action === ' . $act);
    $guard = strpos($page, 'case_view_repeat_guard(', $from);
    $resolve = strpos($page, '$resolve_target_draft()', $from);
    $t->assertTrue($guard !== false && $guard < $resolve, "$act asks before the receipt is resolved, so a «no» leaves no empty receipt");
}

// ── «هەموو ئیشەکان»: the receipts that are with the accountant, in one table ─
require_once __DIR__ . '/../../cases/partials/work_rows.php';
$dentalChart = new DentalChart();
$palmerNumbers = [];
$draw = function ($case, $canMark) use ($cm, $ci, $dentalChart, $palmerNumbers) {
    $case = $cm->getById($case);
    $allWorkTabs = $ci->getByCase($case['id']);
    $allWorkRows = $cm->getTreatments($case['id']);
    $allWorkPayments = [];
    $allWorkHidden = false;
    $canMarkWorkDone = $canMark;
    $isDoctor = true;
    ob_start();
    include __DIR__ . '/../../cases/partials/all_work_pane.php';
    return ob_get_clean();
};
$html = $draw($wrCase, true);
$t->assertTrue(strpos($html, 'data-invoice-pane="-1"') !== false, 'it is the pane of tab -1');
$t->assertTrue(strpos($html, '2026/9/22') !== false, 'the approved receipt is listed under its day');
$t->assertSame(3, substr_count($html, 'rt-desc-line'), 'with its three works');
$t->assertSame(1, substr_count($html, 'aw-receipt"'), 'the receipt still open is not listed — it shows whole under the table');
$t->assertTrue(strpos($html, 'data-treatment-group') === false, 'no row is editable here');
$t->assertTrue(strpos($html, 'data-work-done="' . $wrA . '"') !== false, 'each work carries its ✓');
$t->assertTrue(strpos($html, 'دووبارە مەنووسەوە') !== false, 'and the doctor is told not to type the work again');
$empty = $draw($wrCase2, true);
$t->assertTrue(strpos($empty, 'is-empty') !== false && strpos($empty, '<table') === false, 'a case with nothing at the accountant has no table yet');

// the day a work was marked done is written beside «تەواو بوو»
$cm->setTreatmentsDone($wrCase, [$wrA], true, $wrDoctor);
$t->assertTrue(strpos($draw($wrCase, true), 'تەواو بوو <bdi class="wd-day">' . date('Y/m/d') . '</bdi>') !== false, 'the ✓ says which day');
$static = $draw($wrCase, false);
$t->assertTrue(strpos($static, 'wd-pill is-done is-static') !== false && strpos($static, 'WorkDone.pill') === false, 'who may not mark still reads it');

// ── کەیسی کۆن after a receipt was sent ──────────────────────────────────────
$wrOld = fx_case(fx_folder(fx_patient(), $wrDoctor));
$wrSent = fx_invoice($wrOld, $wrDoctor, 'sent', 'approved', 500000);
$wrDay($wrSent, '2026-11-03');
$wrAdd($wrOld, $wrSent, $wrImplant, 'چاندنی ددان', 46, 500000);
$wrOpen = fx_invoice($wrOld, $wrDoctor, 'draft', 'draft', 100000);
$wrDay($wrOpen, date('Y-m-d'));
$wrAdd($wrOld, $wrOpen, $wrImplant, 'چاندنی ددان', 47, 100000);
$row = fn($id) => $db->fetch('SELECT work_date, prior_paid_amount, total_amount FROM case_invoices WHERE id = ?', [$id]);
$kase = fn($id) => $db->fetch('SELECT is_historical, historical_date FROM cases WHERE id = ?', [$id]);

$r = $cm->setHistorical($wrOld, true, '2026-06-01', $wrDoctor, false);
$t->assertSame(false, $r['success'], 'once a receipt is with the accountant, not everybody may switch the case');
$t->assertSame(0, (int)$kase($wrOld)['is_historical'], 'and nothing changed');
$t->assertSame(false, $cm->setHistorical($wrOld, true, '', $wrAdmin, true)['success'], 'the old day is asked for');
$t->assertSame(false, $cm->setHistorical($wrOld, true, date('Y-m-d', strtotime('+1 day')), $wrAdmin, true)['success'], 'and is not in the future');

$r = $cm->setHistorical($wrOld, true, '2026-06-01', $wrAdmin, true);
$t->assertSame(true, $r['success'], 'the accountant or the admin may');
$t->assertSame(1, (int)$kase($wrOld)['is_historical'], 'the case is کۆن');
$t->assertSame('2026-11-03', $row($wrSent)['work_date'], 'the approved receipt keeps its day');
$t->assertSame(date('Y-m-d'), $row($wrOpen)['work_date'], 'and the open one beside it is today\'s work, not moved');

$ci->recomputeTotal($wrSent);
$saved = $ci->setPriorPaid($wrOld, $wrSent, 200000, $wrAdmin, true);
$t->assertSame(true, $saved['success'], 'دراوی پێشوو can now be written on the approved receipt');
$t->assertEqualsMoney(200000, $row($wrSent)['prior_paid_amount'], 'and is saved');
$r = $cm->setHistorical($wrOld, false, '', $wrAdmin, true);
$t->assertSame(false, $r['success'], 'the case cannot go back to نوێ while that receipt holds دراوی پێشوو');
$t->assertSame(1, (int)$kase($wrOld)['is_historical'], 'it stays کۆن');
$ci->setPriorPaid($wrOld, $wrSent, 0, $wrAdmin, true);
$t->assertSame(true, $cm->setHistorical($wrOld, false, '', $wrAdmin, true)['success'], 'with it back at zero the case can');
$t->assertSame(null, $kase($wrOld)['historical_date'], 'and has no old day any more');

// before any receipt is sent it is as it always was: the open receipts are the old work
$wrFresh = fx_case(fx_folder(fx_patient(), $wrDoctor));
$wrDraft = fx_invoice($wrFresh, $wrDoctor, 'draft', 'draft', 0);
$t->assertSame(true, $cm->setHistorical($wrFresh, true, '2026-05-05', $wrDoctor, false)['success'], 'a case with nothing sent is switched by its doctor');
$t->assertSame('2026-05-05', $row($wrDraft)['work_date'], 'and its open receipt moves to the old day');
