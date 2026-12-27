<?php // tests/cases/WorkDoneTest.php — ئیشی تەواوبوو: the ✓ on done work (CaseManager::setTreatmentsDone)
require_once __DIR__ . '/../../classes/CaseManager.php';
require_once __DIR__ . '/../../classes/CaseInvoice.php';
require_once __DIR__ . '/../../classes/AccountingLedger.php';
require_once __DIR__ . '/../../classes/TreatmentPlan.php';

$db = fx_db();
$wdDoctor = fx_user('doctor');
$wdAdmin = fx_user('admin');
$wdPatient = fx_patient();
$wdFolder = fx_folder($wdPatient, $wdDoctor);
$wdCase = fx_case($wdFolder);
$wdInvoice = fx_invoice($wdCase, $wdDoctor, 'processed', 'approved', 300);
$wdA = fx_treatment($wdCase, 100, $wdInvoice);
$wdB = fx_treatment($wdCase, 200, $wdInvoice);
$cm = new CaseManager();
$wdRow = fn($id) => $db->fetch('SELECT * FROM case_treatments WHERE id = ?', [$id]);

// ── new work, and work from before the column, is simply not marked ──
$t->assertSame(null, $wdRow($wdA)['done_at'], 'work starts unmarked');

// ── marking, on a receipt the accountant already approved, moves no money ──
$moneyOf = fn() => [
    (new AccountingLedger())->getSummary($wdCase),
    $db->fetch('SELECT total_amount, paid_amount, discount_amount FROM cases WHERE id = ?', [$wdCase]),
    $db->fetch('SELECT total_amount, discount_amount, status, accounting_status FROM case_invoices WHERE id = ?', [$wdInvoice]),
];
$cm->updateCaseTotals($wdCase);
$before = $moneyOf();
$wasRow = $wdRow($wdA);
$r = $cm->setTreatmentsDone($wdCase, [$wdA], true, $wdDoctor);
$t->assertSame(true, $r['success'], 'work on an approved receipt can be marked');
$t->assertSame(1, $r['changed'], 'one row marked');
$t->assertSame($wdDoctor, (int)$wdRow($wdA)['done_by'], 'who marked it');
$t->assertSame(date('Y-m-d'), substr((string)$wdRow($wdA)['done_at'], 0, 10), 'when it was marked');
$t->assertSame(null, $wdRow($wdB)['done_at'], 'the other work is untouched');
$t->assertSame($before, $moneyOf(), 'no total, payment or receipt changes');
$t->assertSame(
    array_diff_key($wasRow, ['done_at' => 1, 'done_by' => 1]),
    array_diff_key($wdRow($wdA), ['done_at' => 1, 'done_by' => 1]),
    'nothing else on the row changes'
);

// ── marking again keeps the first mark; a closed case still takes one ──
$db->update('cases', ['status' => 'closed'], 'id = ?', [$wdCase]);
$first = $wdRow($wdA);
$r = $cm->setTreatmentsDone($wdCase, [$wdA, $wdB], true, $wdAdmin);
$t->assertSame(1, $r['changed'], 'only the unmarked row changes');
$t->assertSame($wdDoctor, (int)$wdRow($wdA)['done_by'], 'the first mark keeps its doctor');
$t->assertSame($first['done_at'], $wdRow($wdA)['done_at'], 'and its time');
$t->assertSame('closed', $db->fetch('SELECT status FROM cases WHERE id = ?', [$wdCase])['status'], 'the case stays as the doctor left it');
$db->update('cases', ['status' => 'open'], 'id = ?', [$wdCase]);
$names = array_column($cm->getTreatments($wdCase), 'done_by_name', 'id');
$t->assertSame($db->fetch('SELECT full_name FROM users WHERE id = ?', [$wdAdmin])['full_name'], $names[$wdB], 'the page gets the name');
$t->assertSame('open', $db->fetch('SELECT status FROM cases WHERE id = ?', [$wdCase])['status'], 'all work done does not close the case');

// ── taking it off, and the log of both ──
$r = $cm->setTreatmentsDone($wdCase, [$wdA], false, $wdDoctor);
$t->assertSame(1, $r['changed'], 'one mark removed');
$t->assertSame([null, null], [$wdRow($wdA)['done_at'], $wdRow($wdA)['done_by']], 'both columns cleared');
$log = $db->fetchAll("SELECT action FROM activity_log WHERE table_name = 'case_treatments' AND record_id = ? AND action LIKE 'case_treatment_%done' ORDER BY id", [$wdA]);
$t->assertSame(['case_treatment_done', 'case_treatment_undone'], array_column($log, 'action'), 'both are in the activity log');

// ── what is refused, all or nothing ──
$otherCase = fx_case($wdFolder);
$foreign = fx_treatment($otherCase, 50);
$t->assertSame(false, $cm->setTreatmentsDone($wdCase, [$wdA, $foreign], true, $wdDoctor)['success'], 'another case\'s work is refused');
$t->assertSame([null, null], [$wdRow($wdA)['done_at'], $wdRow($foreign)['done_at']], 'and nothing is marked with it');
$t->assertSame(false, $cm->setTreatmentsDone($wdCase, [], true, $wdDoctor)['success'], 'no work, no mark');
$db->update('case_treatments', ['status' => 'cancelled'], 'id = ?', [$wdA]);
$t->assertSame(false, $cm->setTreatmentsDone($wdCase, [$wdA], true, $wdDoctor)['success'], 'cancelled work is refused');

// ── an edited group is written anew: every tooth keeps its own ✓ ──
$old = [
    ['tooth_number' => 14, 'done_at' => '2026-12-01 10:00:00', 'done_by' => 5],
    ['tooth_number' => 15, 'done_at' => null, 'done_by' => null],
];
$none = ['done_at' => null, 'done_by' => null];
$t->assertSame(['done_at' => '2026-12-01 10:00:00', 'done_by' => 5], CaseManager::carriedDone($old, 14), 'the done tooth stays done');
$t->assertSame($none, CaseManager::carriedDone($old, 15), 'the other stays unmarked');
$t->assertSame($none, CaseManager::carriedDone($old, 16), 'a tooth added by the edit is unmarked');
$t->assertSame($none, CaseManager::carriedDone($old, null), 'teeth dropped: not done unless all were');
$t->assertSame(['done_at' => '2026-12-01 10:00:00', 'done_by' => 5], CaseManager::carriedDone([$old[0]], null), 'teeth dropped, all were done');
$service = [['tooth_number' => null, 'done_at' => '2026-12-02 09:00:00', 'done_by' => 6]];
$t->assertSame(['done_at' => '2026-12-02 09:00:00', 'done_by' => 6], CaseManager::carriedDone($service, 21), 'work given its tooth later keeps the mark');
$t->assertSame($none, CaseManager::carriedDone([], 14), 'nothing replaced, nothing carried');

// ── the plan shows the ✓ of its moved work, also after an edit on the case ──
$plans = new TreatmentPlan();
$plan = $plans->create(['patient_id' => $wdPatient, 'doctor_id' => $wdDoctor, 'created_by' => $wdDoctor]);
$planId = (int)($plan['plan_id'] ?? $plan['id'] ?? 0);
foreach ([14, 15] as $tooth) {
    $plans->addItem($planId, ['treatment_name' => 'پڕکردنەوە', 'tooth_number' => $tooth, 'unit_price' => 100, 'quantity' => 1]);
}
$db->update('treatment_plans', ['treating_mode' => 'self', 'treating_doctor_id' => $wdDoctor], 'id = ?', [$planId]);
$itemIds = array_map('intval', array_column($plans->getItems($planId), 'id'));
$t->assertSame(2, count($itemIds), 'two planned jobs');
$t->assertSame([null, null], array_column($plans->getItems($planId), 'done_at'), 'planned work has no mark');
$planCase = fx_case($wdFolder);
$moved = $plans->transferItems($planId, $itemIds, ['case_id' => $planCase], $wdDoctor);
$t->assertSame(true, $moved['success'], 'moved to a case');
$byTooth = fn() => array_map(fn($d) => $d !== null, array_column($plans->getItems($planId), 'done_at', 'tooth_number'));
$rowOn = fn($tooth) => (int)$db->fetch('SELECT id FROM case_treatments WHERE case_id = ? AND tooth_number = ?', [$planCase, $tooth])['id'];
$cm->setTreatmentsDone($planCase, [$rowOn(14)], true, $wdDoctor);
$t->assertSame([14 => true, 15 => false], $byTooth(), 'the plan shows which tooth is done');
$gone = $wdRow($rowOn(14));
$cm->deleteTreatment($planCase, (int)$gone['id']);
$cm->addTreatment($planCase, [
    'treatment_name' => $gone['treatment_name'], 'tooth_number' => 14, 'unit_price' => 120, 'quantity' => 1, 'arch_type' => 'none',
] + CaseManager::carriedDone([$gone], 14));
$t->assertSame([14 => true, 15 => false], $byTooth(), 'and still does after the row was rewritten');
$t->assertSame(2, count($plans->getItems($planId)), 'no plan row is doubled');

// ── the reports' state of a row: the ✓ is «completed», the rest as it was ──
$repCase = fx_case($wdFolder);
$repDone = fx_treatment($repCase, 70);
$repOpen = fx_treatment($repCase, 80);
$repGone = fx_treatment($repCase, 90);
$db->update('case_treatments', ['created_at' => date('Y-m-d H:i:s', strtotime('-70 days'))], 'id = ?', [$repDone]);
$cm->setTreatmentsDone($repCase, [$repDone, $repGone], true, $wdDoctor);
$db->update('case_treatments', ['status' => 'cancelled'], 'id = ?', [$repGone]);
$states = array_column($db->fetchAll('SELECT ct.id, ' . CaseManager::WORK_STATUS_SQL . ' AS st FROM case_treatments ct WHERE ct.case_id = ?', [$repCase]), 'st', 'id');
$t->assertSame([$repDone => 'completed', $repOpen => 'pending', $repGone => 'cancelled'], $states, 'done, not done, cancelled');

// ── the plan's own ✓: on work still planned, and it moves to the case with it ──
$ownPlan = (int)$plans->create(['patient_id' => $wdPatient, 'doctor_id' => $wdDoctor, 'created_by' => $wdDoctor])['plan_id'];
foreach ([[24, 'پڕکردنەوە'], [25, 'پڕکردنەوە'], [null, 'پاککردنەوە']] as [$tooth, $name]) {
    $plans->addItem($ownPlan, ['treatment_name' => $name, 'tooth_number' => $tooth, 'unit_price' => 100, 'quantity' => 1]);
}
[$own24, $own25, $ownClean] = array_map('intval', array_column($plans->getItems($ownPlan), 'id'));
$ownMark = fn($id) => (array_column($plans->getItems($ownPlan), null, 'id')[$id])['done_at'] !== null;
$planTotal = fn() => (float)$plans->getById($ownPlan)['total_final'];
$t->assertSame(['success' => true, 'changed' => 2], $plans->setItemsDone($ownPlan, [$own24, $ownClean], true, $wdDoctor), 'planned work is marked');
$t->assertSame([true, false, true], [$ownMark($own24), $ownMark($own25), $ownMark($ownClean)], 'only the work asked for');
$first = array_column($plans->getItems($ownPlan), null, 'id')[$own24];
$t->assertSame($wdDoctor, (int)$first['done_by'], 'who marked it');
$t->assertTrue(($first['done_by_name'] ?? '') !== '', 'and the name');
$t->assertSame([300.0, 'open'], [$planTotal(), $plans->getById($ownPlan)['status']], 'the estimate and the plan\'s state do not move');
$t->assertSame(['success' => true, 'changed' => 0], $plans->setItemsDone($ownPlan, [$own24], true, $wdDoctor), 'a second ✓ keeps the first one\'s day');
$plans->updateItem($own24, ['unit_price' => 150]);
$t->assertSame(true, $ownMark($own24), 'an edited price keeps the mark');
$plans->setItemsDone($ownPlan, [$ownClean], false, $wdDoctor);
$t->assertSame(false, $ownMark($ownClean), 'a mark can be taken off');
$t->assertSame(false, $plans->setItemsDone($ownPlan, [$own25, $itemIds[0]], true, $wdDoctor)['success'], 'another plan\'s work is refused');
$t->assertSame(false, $ownMark($own25), 'and nothing is marked with it');
$t->assertSame(false, $plans->setItemsDone($ownPlan, [], true, $wdDoctor)['success'], 'no work, no mark');

$db->update('treatment_plan_items', ['done_at' => '2026-11-30 10:00:00'], 'id = ?', [$own24]);
$ownCase = fx_case($wdFolder);
$plans->transferItems($ownPlan, [$own24, $own25], ['case_id' => $ownCase], $wdDoctor);
$onCase = fn() => array_column($db->fetchAll('SELECT tooth_number, done_at, done_by FROM case_treatments WHERE case_id = ? ORDER BY tooth_number', [$ownCase]), null, 'tooth_number');
$t->assertSame(['2026-11-30 10:00:00', $wdDoctor, null], [$onCase()[24]['done_at'], (int)$onCase()[24]['done_by'], $onCase()[25]['done_at']], 'the move carries the ✓, its day and its doctor');
$t->assertSame(['success' => true, 'changed' => 1], $plans->setItemsDone($ownPlan, [$own25, $own24], true, $wdDoctor), 'moved work is marked from the plan');
$t->assertTrue($onCase()[25]['done_at'] !== null, 'on its case');
$cm->setTreatmentsDone($ownCase, [(int)$db->fetch('SELECT id FROM case_treatments WHERE case_id = ? AND tooth_number = 24', [$ownCase])['id']], false, $wdDoctor);
$t->assertSame([false, true], [$ownMark($own24), $ownMark($own25)], 'a mark taken off on the case is off on the plan too');
$cm->deleteTreatment($ownCase, (int)$db->fetch('SELECT id FROM case_treatments WHERE case_id = ? AND tooth_number = 24', [$ownCase])['id']);
$t->assertSame(false, $plans->setItemsDone($ownPlan, [$ownClean, $own24], true, $wdDoctor)['success'], 'work gone from the case is refused');
$t->assertSame(false, $ownMark($ownClean), 'all or nothing');
$db->update('treatment_plans', ['status' => 'cancelled'], 'id = ?', [$ownPlan]);
$t->assertSame(false, $plans->setItemsDone($ownPlan, [$ownClean], true, $wdDoctor)['success'], 'a cancelled plan is refused');
