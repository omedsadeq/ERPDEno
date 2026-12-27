<?php // tests/cases/InstallmentTruthTest.php
// The instalments must agree with the debt. What used to go wrong:
//   * a plan asked for more than the patient owed (money that came by an ordinary
//     receipt, or a discount, stayed on the instalments);
//   * an instalment whose day passed was not «overdue» once a part of it was paid;
//   * a plan made on the 31st skipped a month;
//   * a doctor's proposal waited while its receipt was already approved, and was
//     then started with the old figures.
require_once __DIR__ . '/../../classes/Installment.php';
require_once __DIR__ . '/../../classes/PatientDebt.php';
require_once __DIR__ . '/../../classes/PatientFinance.php';
require_once __DIR__ . '/../../classes/DebtCollection.php';
require_once __DIR__ . '/../../classes/DebtPayment.php';
require_once __DIR__ . '/../../classes/ApprovalReversal.php';
require_once __DIR__ . '/../../classes/CaseManager.php';
require_once __DIR__ . '/../../classes/Payment.php';

$db = Database::getInstance();
$inst = new Installment();
$payment = new Payment();
$doc = fx_user('doctor');
$acct = fx_user('accountant');

/** A patient with one approved receipt: [patient, case, invoice]. */
function itt_work(int $doc, float $total, string $approval = 'approved', array $invoice = []): array {
    $pat = fx_patient();
    $case = fx_case(fx_folder($pat, $doc));
    $inv = fx_invoice($case, $doc, 'sent', $approval, $total);
    fx_treatment($case, $total, $inv);
    if ($invoice) fx_db()->update('case_invoices', $invoice, 'id = :id', ['id' => $inv]);
    (new CaseManager())->updateCaseTotals($case);
    return [$pat, $case, $inv];
}
/** A running plan on that receipt. */
function itt_plan(int $case, ?int $inv, float $total, int $n, string $start, int $by, float $down = 0): int {
    $r = (new Installment())->createPlan(['case_id' => $case, 'invoice_id' => $inv, 'total_amount' => $total,
        'number_of_installments' => $n, 'start_date' => $start, 'down_payment' => $down, 'created_by' => $by]);
    $id = (int)(is_array($r) ? ($r['plan_id'] ?? 0) : $r);
    if (!$id) throw new RuntimeException('createPlan: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
    return $id;
}
function itt_cash(int $case, float $amount, int $by): int {
    $r = (new Payment())->directPayment(['case_id' => $case, 'amount' => $amount, 'payment_type' => 'cash', 'payment_method' => 'cash'], $by);
    if (empty($r['success'])) throw new RuntimeException('directPayment: ' . ($r['message'] ?? ''));
    return (int)$r['payment_id'];
}
$rows = fn(int $plan) => fx_db()->fetchAll('SELECT * FROM installment_schedule WHERE plan_id = ? ORDER BY installment_number', [$plan]);
$today = date('Y-m-d');

// ── 1. Money by an ordinary receipt pays the instalments too ───────────
[$pat, $case, $inv] = itt_work($doc, 90000);
$plan = itt_plan($case, $inv, 90000, 3, $today, $acct);
$t->assertEqualsMoney(90000, $inst->getPlanSummary($plan)['remaining_balance'], 'a new plan has the whole receipt left');
$cashId = itt_cash($case, 40000, $acct);
$sum = $inst->getPlanSummary($plan);
$t->assertEqualsMoney(50000, $sum['remaining_balance'], '40,000 paid at the desk: 50,000 left on the plan, not 90,000');
$t->assertEqualsMoney(PatientDebt::of($pat)['total'], $sum['remaining_balance'], 'the plan has left exactly what the patient owes');
$s = $rows($plan);
$t->assertSame(['paid', 'partial', 'pending'], array_column($s, 'status'), 'it fills the first instalment, then a part of the second');
$t->assertEqualsMoney(10000, $s[1]['paid_amount'], 'the part of the second is 10,000');
$t->assertSame($today, $s[0]['paid_date'], 'and the first says which day it was paid');
$t->assertEqualsMoney(30000, $s[1]['amount'], 'what was agreed for a month is not rewritten');

// ── 2. The money is taken back: the instalments open again ─────────────
$r = $payment->refund($cashId, 'تاقیکردنەوە', $acct);
$t->assertTrue(!empty($r['success']), 'the receipt is refunded: ' . ($r['message'] ?? ''));
$t->assertEqualsMoney(90000, $inst->getPlanSummary($plan)['remaining_balance'], 'all of it is owed again');
$s = $rows($plan);
$t->assertSame(['pending', 'pending', 'pending'], array_column($s, 'status'), 'and no instalment says it is paid');
$t->assertSame(null, $s[0]['paid_date'], 'nor a day it was paid on');

// ── 3. A discount: nobody has to pay it, and nobody paid it ────────────
$db->update('case_invoices', ['discount_amount' => 25000], 'id = :id', ['id' => $inv]);
(new CaseManager())->updateCaseTotals($case);
$owes = PatientDebt::of($pat)['total'];
$sum = $inst->getPlanSummary($plan);
$t->assertEqualsMoney(65000, $owes, 'fixture: a 25,000 discount leaves a debt of 65,000');
$t->assertEqualsMoney($owes, $sum['remaining_balance'], 'the plan follows the discount');
$t->assertEqualsMoney(25000, $sum['waived_amount'], 'it is shown as let off, not as paid');
$t->assertEqualsMoney(0, $sum['total_paid'], 'nothing was paid');
$s = $rows($plan);
$t->assertEqualsMoney(25000, $s[2]['waived_amount'], 'it comes off the last instalment');
$t->assertEqualsMoney(0, $s[0]['waived_amount'], 'the next one to pay stays as agreed');

// ── 4. Paying an instalment ────────────────────────────────────────────
$r = $inst->makeFlexiblePayment($plan, ['amount' => 70000, 'payment_method' => 'cash'], $acct);
$t->assertTrue(empty($r['success']), 'more than what is left is not taken as an instalment');
$t->assertTrue(mb_strpos($r['message'] ?? '', '65,000') !== false, 'the message says how much is left');
$t->assertEqualsMoney($owes, PatientDebt::of($pat)['total'], 'and nothing was booked');
$r = $inst->payInstallment((int)$s[0]['id'], 30000, $acct);
$t->assertTrue(!empty($r['success']), 'one instalment is paid: ' . ($r['message'] ?? ''));
$t->assertEqualsMoney(35000, PatientDebt::of($pat)['total'], 'the debt goes down by it');
$t->assertEqualsMoney(35000, $inst->getPlanSummary($plan)['remaining_balance'], 'and the plan with it');
$t->assertSame(1, (int)$db->fetch('SELECT COUNT(*) c FROM payments WHERE case_id = ? AND amount = 30000 AND status = "approved"', [$case])['c'], 'one receipt, once');
$r = $inst->makeFlexiblePayment($plan, ['amount' => 35000, 'payment_method' => 'cash'], $acct);
$t->assertTrue(!empty($r['success']), 'the rest is paid: ' . ($r['message'] ?? ''));
$t->assertSame('completed', $inst->getPlanById($plan)['status'], 'the plan is finished');
$t->assertEqualsMoney(0, PatientDebt::of($pat)['total'], 'and the patient owes nothing');

// ── 5. A finished plan is taken back in the Approval Center ────────────
// Giving its receipts back opens the plan by itself first; that used to be read
// as «somebody else changed it» and the whole thing was refused.
$rev = new ApprovalReversal();
$apply = new ReflectionMethod($rev, 'applyInstallment');
$r = $apply->invoke($rev, ApprovalReversal::MODE_REOPEN, $plan, $acct, 'تاقیکردنەوە');
$t->assertTrue(!empty($r['success']), 'a finished plan can be reopened');
$p = $inst->getPlanById($plan);
$t->assertSame('pending', $p['status'], 'it waits for a decision again');
$t->assertEqualsMoney(0, $p['total_paid'], 'with no money on it');
$t->assertEqualsMoney(65000, PatientDebt::of($pat)['total'], 'and its receipts are owed again');

// ── 6. Overdue: whatever has something left and its day has passed ─────
$twoAgo = date('Y-m-d', strtotime('first day of -2 month'));
[$pat6, $case6, $inv6] = itt_work($doc, 60000);
$plan6 = itt_plan($case6, $inv6, 60000, 3, $twoAgo, $acct); // due: last month, this month, next month
$mine = fn(array $list) => array_values(array_filter($list, fn($x) => (int)$x['plan_id'] === $plan6));
$late = $mine($inst->getOverdue());
$first = $late[0] ?? [];
$t->assertEqualsMoney(20000, $first['due_left'] ?? -1, 'last month\'s instalment is overdue');
$inst->makeFlexiblePayment($plan6, ['amount' => 5000, 'payment_method' => 'cash'], $acct);
$late = $mine($inst->getOverdue());
$t->assertEqualsMoney(15000, $late[0]['due_left'] ?? -1, 'a part of it is paid: it stays overdue, with what is left');
$row6 = array_values(array_filter((new DebtCollection())->getDebtors(), fn($d) => (int)$d['patient_id'] === $pat6))[0] ?? [];
$t->assertTrue((int)($row6['overdue_installments'] ?? 0) >= 1, 'the call list knows about it');
$t->assertEqualsMoney(55000, $row6['total_debt'] ?? -1, 'with the right debt');
$t->assertEqualsMoney(55000, $row6['installment_debt'] ?? -1, 'all of it on instalments');
$t->assertEqualsMoney(0, $row6['normal_debt'] ?? -1, 'and nothing beside them');
$t->assertTrue(count(array_filter($inst->listFor('overdue', '', $doc), fn($x) => (int)$x['plan_id'] === $plan6)) >= 1, 'the overdue tab of the installments page shows it');
$other = fx_user('doctor');
$t->assertSame(0, count($mine($inst->getOverdue($other))), 'another doctor does not see it');

// ── 7. A plan that starts on the 31st ──────────────────────────────────
$t->assertSame(['2027-02-28', '2027-03-31', '2027-04-30'], array_map(fn($m) => Installment::monthsLater('2027-01-31', $m), [1, 2, 3]),
    'every month gets one instalment: 28 February, 31 March, 30 April');
[, $case7, $inv7] = itt_work($doc, 40000);
$plan7 = itt_plan($case7, $inv7, 40000, 2, '2030-12-31', $acct);
$t->assertSame(['2031-01-31', '2031-02-28'], array_column($rows($plan7), 'due_date'), 'the schedule follows it');
$last = $rows($plan7)[1];
$r = $inst->skipMonth((int)$last['id']);
$t->assertTrue(!empty($r['success']), 'the last month is put off: ' . ($r['message'] ?? ''));
$t->assertSame('2031-03-31', $rows($plan7)[2]['due_date'], 'the new last month is the 31st again');
$t->assertEqualsMoney(40000, $inst->getPlanSummary($plan7)['remaining_balance'], 'putting a month off changes no money');

// ── 8. The terms fit the debt when the plan starts ─────────────────────
[$pat8, $case8, $inv8] = itt_work($doc, 100000);
$plan8 = $inst->proposePlan(['case_id' => $case8, 'invoice_id' => $inv8, 'total_amount' => 100000,
    'number_of_installments' => 4, 'start_date' => $today, 'down_payment' => 0], $doc);
itt_cash($case8, 60000, $acct); // comes in while the proposal waits
$fit = $inst->suggestTerms($plan8);
$t->assertTrue($fit['changed'], 'the waiting plan says its figures are old');
$t->assertEqualsMoney(40000, $fit['total_amount'] - $fit['down_payment'], 'and proposes 40,000 on instalments');
$t->assertThrows(fn() => $inst->activatePlan($plan8, ['total_amount' => 90000, 'down_payment' => 0], $acct), 'typed terms above the debt are refused');
$inst->activatePlan($plan8, [], $acct);
$t->assertEqualsMoney(40000, $inst->getPlanSummary($plan8)['remaining_balance'], 'started as it is, it holds what is really owed');
$t->assertEqualsMoney(40000, PatientDebt::of($pat8)['total'], 'the debt is the same');
$t->assertEqualsMoney(60000, $db->fetch('SELECT SUM(amount) s FROM payments WHERE case_id = ? AND status = "approved"', [$case8])['s'], 'and no money was booked twice');

// ── 9. A receipt sent «بە قیست»: one approval for both ─────────────────
[$pat9, $case9, $inv9] = itt_work($doc, 80000, 'sent', ['payment_intent' => 'installment']);
$plan9 = $inst->proposePlan(['case_id' => $case9, 'invoice_id' => $inv9, 'total_amount' => 80000,
    'number_of_installments' => 4, 'start_date' => $today, 'down_payment' => 0], $doc);
$t->assertSame(null, $inst->activateWithInvoice($inv9, $acct), 'the plan does not start before its receipt is approved');
$t->assertSame('pending', $inst->getPlanById($plan9)['status'], 'it keeps waiting');
$db->update('case_invoices', ['accounting_status' => 'approved'], 'id = :id', ['id' => $inv9]);
(new CaseManager())->updateCaseTotals($case9);
$t->assertSame($plan9, $inst->activateWithInvoice($inv9, $acct), 'approving the receipt starts it');
$t->assertEqualsMoney(80000, $inst->getPlanSummary($plan9)['remaining_balance'], 'with the receipt\'s debt');
$t->assertSame(null, $inst->activateWithInvoice($inv9, $acct), 'only once');

[, $case10, $inv10] = itt_work($doc, 80000, 'approved', ['payment_intent' => 'installment']);
$plan10 = $inst->proposePlan(['case_id' => $case10, 'invoice_id' => $inv10, 'total_amount' => 80000,
    'number_of_installments' => 4, 'start_date' => $today, 'down_payment' => 20000], $doc);
$t->assertSame(null, $inst->activateWithInvoice($inv10, $acct), 'a down payment nobody received yet is left for the accountant');
$t->assertEqualsMoney(0, $db->fetch('SELECT COALESCE(SUM(amount),0) s FROM payments WHERE case_id = ?', [$case10])['s'], 'no money is made up');

// ── 10. Paying the debt list pays the instalments ──────────────────────
$pay = new DebtPayment();
$r = $pay->distributePayment($pat9, 30000, 'cash', $acct, '');
$t->assertTrue(!empty($r['success']), 'fixture: 30,000 paid on the debt: ' . ($r['message'] ?? ''));
$t->assertEqualsMoney(50000, $inst->getPlanSummary($plan9)['remaining_balance'], 'the plan goes down with it');
$t->assertEqualsMoney(50000, PatientDebt::of($pat9)['total'], 'the debt says the same');

// ── 11. A plan from before all this is lined up once, and remembered ───
$db->update('installment_plans', ['synced_at' => null, 'total_paid' => 0], 'id = :id', ['id' => $plan9]);
$db->query('UPDATE installment_schedule SET paid_amount = 0, waived_amount = 0, status = "pending", paid_date = NULL WHERE plan_id = ' . $plan9);
$inst->refreshStale();
$t->assertEqualsMoney(30000, $db->fetch('SELECT SUM(paid_amount) s FROM installment_schedule WHERE plan_id = ?', [$plan9])['s'], 'an old plan shows the money it really got');
$t->assertTrue(!empty($inst->getPlanById($plan9)['synced_at']), 'and is not looked at again');

// ── 12. Promises and the call queue ────────────────────────────────────
$base = ['total_debt' => 1000, 'call_optout' => 0, 'next_follow_up' => null, 'overdue_installments' => 0, 'total_calls' => 1,
    'last_call_date' => date('Y-m-d H:i:s'), 'last_call_status' => 'answered', 'promised_date' => null, 'promised_on' => null, 'last_payment_date' => null];
$ago = fn(int $days) => date('Y-m-d H:i:s', strtotime("-$days days"));
$q = fn(array $d) => DebtCollection::callReason($d + $base);
$t->assertSame('', $q([]), 'spoken to today: not called again');
$t->assertSame('broken', $q(['promised_date' => substr($ago(3), 0, 10), 'promised_on' => $ago(10), 'last_call_date' => $ago(10)]), 'a promise whose day passed with no money');
$t->assertSame('', $q(['promised_date' => substr($ago(3), 0, 10), 'promised_on' => $ago(10), 'last_call_date' => $ago(10), 'last_payment_date' => $ago(5)]), 'who paid earlier than promised did not break it');
$t->assertSame('no_answer', $q(['last_call_date' => $ago(1), 'last_call_status' => 'no_answer']), 'nobody answered yesterday: call again');
$t->assertSame('month', $q(['last_call_date' => $ago(31)]), 'more than a month without a call');
$t->assertSame('', $q(['next_follow_up' => date('Y-m-d', strtotime('+3 days')), 'last_call_date' => $ago(40)]), 'a follow-up day that has not come yet');
