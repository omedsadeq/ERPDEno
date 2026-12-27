<?php // tests/cases/DebtDayTest.php
// ڕۆژی دانەوە: every debt can have a day, the patient's last word is the one that
// counts, and the front desk and the call list say the same about it.
require_once __DIR__ . '/../../classes/DebtAlert.php';
require_once __DIR__ . '/../../classes/DebtCollection.php';
require_once __DIR__ . '/../../classes/PatientDebt.php';
require_once __DIR__ . '/../../classes/CaseManager.php';
require_once __DIR__ . '/../../classes/Payment.php';
require_once __DIR__ . '/../../classes/Installment.php';

$db = Database::getInstance();
$dc = new DebtCollection();
$doc = fx_user('doctor');
$other = fx_user('doctor');
$acct = fx_user('accountant');
$desk = fx_user('receptionist');
$today = date('Y-m-d');
$day = fn(int $n) => date('Y-m-d', strtotime(($n >= 0 ? '+' : '') . $n . ' days'));
$at = fn(int $n) => date('Y-m-d H:i:s', strtotime(($n >= 0 ? '+' : '') . $n . ' days'));

/** A patient who owes $total on one receipt, sent 40 days ago: [patient, case, invoice]. */
function ddt_debtor(int $doc, float $total, ?string $payDay = null, ?int $pat = null): array {
    $pat = $pat ?? fx_patient();
    $case = fx_case(fx_folder($pat, $doc));
    $inv = fx_invoice($case, $doc, 'sent', 'approved', $total);
    fx_treatment($case, $total, $inv);
    $old = date('Y-m-d H:i:s', strtotime('-40 days'));
    fx_db()->update('case_invoices', ['promised_date' => $payDay, 'sent_at' => $old, 'work_date' => substr($old, 0, 10)], 'id = :id', ['id' => $inv]);
    (new CaseManager())->updateCaseTotals($case);
    return [$pat, $case, $inv];
}
function ddt_row(int $pat, ?int $doctorId = null): array {
    return (new DebtCollection())->getDebtors('', '', 'total_debt', 'DESC', '', '', '', '', '', $doctorId, 0, '', [$pat])[0] ?? [];
}
function ddt_call(int $pat, int $by, string $status, string $when, ?string $payDay = null, ?float $amount = null, string $channel = 'phone', ?string $next = null): int {
    return (int)fx_db()->insert('call_logs', ['patient_id' => $pat, 'called_by' => $by, 'channel' => $channel, 'call_date' => $when,
        'call_status' => $status, 'promised_date' => $payDay, 'promised_amount' => $amount, 'next_follow_up' => $next]);
}
function ddt_pay(int $case, float $amount, int $by): void {
    $r = (new Payment())->directPayment(['case_id' => $case, 'amount' => $amount, 'payment_type' => 'cash', 'payment_method' => 'cash'], $by);
    if (empty($r['success'])) throw new RuntimeException('directPayment: ' . ($r['message'] ?? ''));
}
$reason = fn(int $pat) => DebtCollection::callReason(ddt_row($pat));
$inList = fn(int $pat, string $from, string $to) => in_array($pat, array_map('intval',
    array_column((new DebtCollection())->getDebtors('', '', 'total_debt', 'DESC', '', '', '', $from, $to), 'patient_id')), true);

// ── 1. The day on a receipt ────────────────────────────────────────────
[$late, $lateCase] = ddt_debtor($doc, 90000, $day(-5));
$r = ddt_row($late);
$t->assertSame($day(-5), $r['next_due_date'], 'the agreed day of the receipt is the patient\'s next day');
$t->assertEqualsMoney(90000, $r['overdue_receipt_amount'], 'and the whole receipt is late');
$t->assertSame('overdue', DebtCollection::callReason($r), 'so the patient is called');
$t->assertTrue($inList($late, $day(-7), $day(-1)), 'the day filter finds the receipt');
$t->assertTrue(!$inList($late, $today, $day(30)), 'and only on its own day');
$t->assertSame('late', DebtAlert::forPatients([$late])[$late]['tone'], 'the front desk sees it red');

[$ahead] = ddt_debtor($doc, 50000, $day(12));
$t->assertSame('', $reason($ahead), 'nobody calls before the agreed day');
$alert = DebtAlert::forPatients([$ahead])[$ahead];
$t->assertSame(['agreed', $day(12)], [$alert['tone'], $alert['day']], 'the front desk sees the day that is agreed');

[$none] = ddt_debtor($doc, 50000);
$t->assertSame('never', $reason($none), 'no day and never called: called');
$t->assertSame('open', DebtAlert::forPatients([$none])[$none]['tone'], 'the front desk is asked to agree a day');

// a part of the debt has a day, the rest has none
ddt_debtor($doc, 30000, null, $ahead);
$t->assertSame('never', $reason($ahead), 'a debt with a part nobody agreed about is still called');

// ── 2. The last word takes the place of the receipt's day ──────────────
$t->assertSame(null, DebtAlert::agreeDay($late, $desk, $day(10), '40000', 'لە پێشوازی گوتی'), 'the front desk writes a new day');
$r = ddt_row($late);
$t->assertSame($day(10), $r['next_due_date'], 'the new day is the only one now');
$t->assertEqualsMoney(0, $r['overdue_receipt_amount'], 'the old day of the receipt says nothing any more');
$t->assertSame('', DebtCollection::callReason($r), 'and nobody calls until then');
$t->assertTrue($inList($late, $day(10), $day(10)), 'the day filter finds the new day');
$t->assertEqualsMoney(90000, $r['total_debt'], 'the debt itself did not change');
$t->assertEqualsMoney(90000, PatientDebt::of($late)['total'], 'anywhere');
$log = $db->fetch('SELECT * FROM call_logs WHERE patient_id = ? ORDER BY id DESC LIMIT 1', [$late]);
$t->assertSame(['desk', 'promised_to_pay', $day(10)], [$log['channel'], $log['call_status'], $log['next_follow_up']], 'kept as the word of the patient, said at the clinic');
$t->assertSame(1, (int)$db->fetch("SELECT COUNT(*) n FROM activity_log WHERE action = 'debt_day_agreed' AND record_id = ?", [$log['id']])['n'], 'and who wrote it is kept');

$before = (new DebtCollection())->getStatistics()['called_today'];
DebtAlert::agreeDay($none, $desk, $day(3), '', '');
$after = (new DebtCollection())->getStatistics()['called_today'];
$t->assertSame($before, $after, 'a day said at the clinic is not counted as a phone call');

foreach ([
    'a day that passed' => [$day(-1), ''], 'a day that does not exist' => ['2027-02-30', ''], 'no day' => ['', ''],
    'a day too far away' => [$day(900), ''], 'more than the debt' => [$day(5), '90001'], 'a word for an amount' => [$day(5), 'abc'], 'zero' => [$day(5), '0'],
] as $what => [$date, $amount]) {
    $t->assertTrue(DebtAlert::agreeDay($late, $desk, $date, $amount, '') !== null, "refused: $what");
}
$t->assertSame($day(10), ddt_row($late)['next_due_date'], 'a refused day changes nothing');
$t->assertTrue(DebtAlert::agreeDay(fx_patient(), $desk, $day(5), '', '') !== null, 'refused: a patient who owes nothing');

// ── 3. A promise is measured by its amount ─────────────────────────────
[$p, $pCase] = ddt_debtor($doc, 100000);
ddt_call($p, $desk, 'promised_to_pay', $at(-10), $day(-2), 60000);
$t->assertSame('broken', $reason($p), 'the day passed with nothing paid');
ddt_pay($pCase, 20000, $acct);
$r = ddt_row($p);
$t->assertEqualsMoney(20000, $r['paid_since_promise'], 'what came in since the promise');
$t->assertSame('broken', DebtCollection::callReason($r), '20,000 does not keep a promise of 60,000');
$t->assertTrue(strpos(DebtCollection::promiseText($r), '60,000') !== false, 'the sentence names the promised amount');
ddt_pay($pCase, 40000, $acct);
$r = ddt_row($p);
$t->assertSame('kept', DebtCollection::promiseState($r), '60,000 in all keeps it');
$t->assertTrue(DebtCollection::callReason($r) !== 'broken', 'and it is no reason to call any more');

[$w, $wCase] = ddt_debtor($doc, 100000);
ddt_call($w, $desk, 'promised_to_pay', $at(-10), $day(-2));
ddt_pay($wCase, 5000, $acct);
$t->assertSame('kept', DebtCollection::promiseState(ddt_row($w)), 'a promise without an amount is kept by any payment');

// the follow-up a day at the clinic sets for itself
[$f, $fCase] = ddt_debtor($doc, 100000);
ddt_call($f, $desk, 'promised_to_pay', $at(-6), $today, 30000, 'desk', $today);
$r = ddt_row($f);
$t->assertSame('follow_up', DebtCollection::callReason($r), 'on the day itself the patient comes to the top');
$t->assertTrue(strpos(DebtCollection::callReasonText($r), '30,000') !== false, 'with what was promised');
$t->assertSame('today', DebtAlert::forPatients([$f])[$f]['tone'], 'and the front desk knows it is today');
$db->query('UPDATE call_logs SET promised_date = ?, next_follow_up = ? WHERE patient_id = ?', [$day(-1), $day(-1), $f]);
$t->assertSame('broken', $reason($f), 'the day after, it is a broken promise');
$t->assertTrue(DebtCollection::followUpCame(ddt_row($f)), 'and it stays in the badge until somebody calls');
$badge = $dc->followUpsDue();
ddt_pay($fCase, 30000, $acct);
$t->assertSame('', $reason($f), 'once paid nobody calls about it');
$t->assertSame($badge - 1, $dc->followUpsDue(), 'and the badge is one less');

// ── 4. Nobody answered: tomorrow, after 3 days, then once a week ───────
[$n] = ddt_debtor($doc, 100000);
ddt_call($n, $desk, 'no_answer', $at(0));
$t->assertSame('', $reason($n), 'not twice on one day');
$db->query('UPDATE call_logs SET call_date = ? WHERE patient_id = ?', [$at(-1), $n]);
$t->assertSame('no_answer', $reason($n), 'one day without an answer: again the next day');
ddt_call($n, $desk, 'busy', $at(0));
$db->query('UPDATE call_logs SET call_date = DATE_SUB(call_date, INTERVAL 2 DAY) WHERE patient_id = ?', [$n]);
$t->assertSame(2, $dc->unansweredDays($n), 'two days in a row');
$t->assertSame('', $reason($n), 'two days after the second try: not yet');
$db->query('UPDATE call_logs SET call_date = DATE_SUB(call_date, INTERVAL 1 DAY) WHERE patient_id = ?', [$n]);
$t->assertSame('no_answer', $reason($n), 'three days after it: again');
ddt_call($n, $desk, 'no_answer', $at(0));
$db->query('UPDATE call_logs SET call_date = DATE_SUB(call_date, INTERVAL 6 DAY) WHERE patient_id = ?', [$n]);
$t->assertSame('', $reason($n), 'after the third try once a week');
$db->query('UPDATE call_logs SET call_date = DATE_SUB(call_date, INTERVAL 1 DAY) WHERE patient_id = ?', [$n]);
$t->assertSame('no_answer', $reason($n), 'the week is over');
ddt_call($n, $desk, 'other', $at(0));
$t->assertSame(0, $dc->unansweredDays($n), 'somebody answered: counted from the beginning');

[$x] = ddt_debtor($doc, 100000);
ddt_call($x, $desk, 'wrong_number', $at(-20));
$db->query('UPDATE patients SET updated_at = ? WHERE id = ?', [$at(-30), $x]);
$t->assertSame('', $reason($x), 'a wrong number is not called');
$t->assertTrue(strpos(implode(' ', array_column(DebtAlert::forPatients([$x])[$x]['lines'], 'text')), 'هەڵەیە') !== false, 'the front desk is told to ask for the right one');
$db->query('UPDATE patients SET phone = "07501112233", updated_at = ? WHERE id = ?', [$at(-1), $x]);
$t->assertTrue(!in_array($reason($x), ['no_answer', 'overdue', 'broken'], true) && ddt_row($x)['patient_updated_at'] > ddt_row($x)['last_call_date'], 'the number was put right after that call');

// ── 5. An appointment and the waiting room ─────────────────────────────
[$v] = ddt_debtor($doc, 100000);
$appt = $db->insert('appointments', ['patient_id' => $v, 'doctor_id' => $doc, 'appointment_date' => $day(2), 'appointment_time' => '10:00:00', 'promised_amount' => 25000]);
$r = ddt_row($v);
$t->assertSame(['visit', $day(2)], [DebtCollection::callReason($r), $r['next_visit']], 'comes in two days: called to bring the money');
$t->assertTrue(strpos(DebtCollection::callReasonText($r), '25,000') !== false, 'with the amount written on the appointment');
$t->assertTrue(DebtCollection::visitMatches($r, 'soon') && DebtCollection::visitMatches($r, 'next') && !DebtCollection::visitMatches($r, 'away'), 'the visit filters agree');
$db->update('appointments', ['appointment_date' => $today], 'id = :id', ['id' => $appt]);
$t->assertSame('today', DebtAlert::forPatients([$v])[$v]['tone'], 'on that day the front desk is told');
$db->insert('waiting_room', ['patient_id' => $v, 'doctor_id' => $doc, 'check_in_time' => $at(0), 'status' => 'waiting', 'created_by' => $desk]);
$r = ddt_row($v);
$t->assertSame([true, ''], [$r['in_clinic'], DebtCollection::callReason($r)], 'who is at the clinic now is not called');

// ── 6. Who sees what ───────────────────────────────────────────────────
ddt_debtor($other, 70000, null, $v);
$t->assertEqualsMoney(170000, DebtAlert::forPatients([$v])[$v]['debt'], 'the front desk sees the whole debt');
$t->assertEqualsMoney(PatientDebt::of($v)['total'], DebtAlert::forPatients([$v])[$v]['debt'], 'the same number as everywhere');
$t->assertEqualsMoney(70000, DebtAlert::forPatients([$v], $other)[$v]['debt'], 'a doctor only the debt on their own work');
$t->assertSame([], DebtAlert::forPatients([fx_patient(), 0]), 'who owes nothing is not in it');
$t->assertSame([], DebtAlert::forPatients([]), 'nobody asked about, nothing answered');
$role = $_SESSION['role'] ?? null;
foreach (['receptionist' => true, 'accountant' => true, 'admin' => true, 'doctor' => false] as $who => $sees) {
    $_SESSION['role'] = $who;
    $t->assertSame($sees, DebtAlert::allowed(), "told when a debtor comes: $who");
}
if ($role === null) unset($_SESSION['role']); else $_SESSION['role'] = $role;

// ── 7. A receipt sent after the promise brings its own day ─────────────
[$m] = ddt_debtor($doc, 40000);
ddt_call($m, $desk, 'promised_to_pay', $at(-3), $day(20), 40000);
[, , $newInv] = ddt_debtor($doc, 60000, $day(8), $m);
$db->update('case_invoices', ['sent_at' => $at(-1)], 'id = :id', ['id' => $newInv]);
$r = ddt_row($m);
$t->assertSame($day(8), $r['next_due_date'], 'the newer receipt keeps its own day beside the promise');
$t->assertEqualsMoney(60000, $r['dated_debt'], 'for its own amount');
