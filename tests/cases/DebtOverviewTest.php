<?php // tests/cases/DebtOverviewTest.php
// پوختەی قەرز: how old the debt is, what is due now, who is reminded on WhatsApp and
// the instalment contract. None of it may show another debt than PatientDebt does.
require_once __DIR__ . '/../../classes/DebtOverview.php';
require_once __DIR__ . '/../../classes/DebtReminder.php';
require_once __DIR__ . '/../../classes/InstallmentContract.php';
require_once __DIR__ . '/../../classes/PatientDebt.php';
require_once __DIR__ . '/../../classes/CaseManager.php';
require_once __DIR__ . '/../../classes/Payment.php';

$db = Database::getInstance();
$doc = fx_user('doctor');
$other = fx_user('doctor');
$acct = fx_user('accountant');
$today = date('Y-m-d');
$day = fn(int $n) => date('Y-m-d', strtotime(($n >= 0 ? '+' : '') . $n . ' days'));

/** Approved work of $total done $ago days ago: [patient, case, invoice]. */
function dot_work(int $doc, float $total, int $ago, ?string $payDay = null, ?int $pat = null): array {
    $pat = $pat ?? fx_patient();
    $case = fx_case(fx_folder($pat, $doc));
    $inv = fx_invoice($case, $doc, 'sent', 'approved', $total);
    fx_treatment($case, $total, $inv);
    $on = date('Y-m-d', strtotime("-$ago days"));
    fx_db()->update('case_invoices', ['promised_date' => $payDay, 'sent_at' => $on . ' 10:00:00', 'work_date' => $on], 'id = :id', ['id' => $inv]);
    (new CaseManager())->updateCaseTotals($case);
    return [$pat, $case, $inv];
}
function dot_rows(array $patients, ?int $doctorId = null): array {
    return (new DebtCollection())->getDebtors('', '', 'total_debt', 'DESC', '', '', '', '', '', $doctorId, 0, '', $patients);
}
/** A running plan whose first instalment is on $first. */
function dot_plan(int $case, int $inv, float $total, int $n, string $first, int $by): int {
    $r = (new Installment())->createPlan(['case_id' => $case, 'invoice_id' => $inv, 'total_amount' => $total,
        'number_of_installments' => $n, 'start_date' => $first, 'down_payment' => 0, 'created_by' => $by]);
    $id = (int)(is_array($r) ? ($r['plan_id'] ?? 0) : $r);
    if (!$id) throw new RuntimeException('createPlan: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
    foreach (fx_db()->fetchAll('SELECT id, installment_number AS no FROM installment_schedule WHERE plan_id = ?', [$id]) as $row) {
        fx_db()->update('installment_schedule', ['due_date' => Installment::monthsLater($first, $row['no'] - 1)], 'id = :id', ['id' => $row['id']]);
    }
    return $id;
}
function dot_cash(int $case, float $amount, int $by): int {
    $r = (new Payment())->directPayment(['case_id' => $case, 'amount' => $amount, 'payment_type' => 'cash', 'payment_method' => 'cash'], $by);
    if (empty($r['success'])) throw new RuntimeException('directPayment: ' . ($r['message'] ?? ''));
    return (int)$r['payment_id'];
}
function dot_call(int $pat, int $by, string $status, ?string $payDay = null, ?float $amount = null, int $ago = 1): void {
    fx_db()->insert('call_logs', ['patient_id' => $pat, 'called_by' => $by, 'channel' => 'phone', 'call_status' => $status,
        'call_date' => date('Y-m-d H:i:s', strtotime("-$ago days")), 'promised_date' => $payDay, 'promised_amount' => $amount]);
}
$ages = fn(array $row) => array_filter(array_map(fn($a) => round($a), $row['ageing']));

// ── 1. How old: the limits of the groups ───────────────────────────────
foreach ([0 => 'd30', 30 => 'd30', 31 => 'd60', 60 => 'd60', 61 => 'd90', 90 => 'd90', 91 => 'year', 365 => 'year', 366 => 'old', 2000 => 'old'] as $ago => $code) {
    $t->assertSame($code, DebtAgeing::bucket($day(-$ago)), "$ago days: $code");
}

// ── 2. One patient, work of three ages and two doctors ─────────────────
[$pat] = dot_work($doc, 100000, 10);
[, $midCase] = dot_work($other, 60000, 75, null, $pat);
dot_work($doc, 40000, 400, null, $pat);
[$row] = DebtAgeing::split(dot_rows([$pat]));
$t->assertSame(['d30' => 100000.0, 'd90' => 60000.0, 'old' => 40000.0], $ages($row), 'each piece of work in the group of its own day');
$t->assertSame($day(-400), $row['aged_since'], 'the oldest day still owed for');
$t->assertEqualsMoney(PatientDebt::of($pat)['total'], array_sum($row['ageing']), 'the groups add up to the debt');
dot_cash($midCase, 25000, $acct);
[$row] = DebtAgeing::split(dot_rows([$pat]));
$t->assertEqualsMoney(35000, $row['ageing']['d90'], 'money paid comes off the work it was paid for');

// an opening debt has its own day; the balance the clinic holds comes off the oldest
$db->insert('patient_opening_balances', ['patient_id' => $pat, 'amount' => 20000, 'as_of_date' => $day(-500)]);
$db->insert('patient_credits', ['patient_id' => $pat, 'balance' => 30000]);
[$row] = DebtAgeing::split(dot_rows([$pat]));
$t->assertSame(['d30' => 100000.0, 'd90' => 35000.0, 'old' => 30000.0], $ages($row), 'credit: قەرزی کۆن first, then 10,000 of the oldest work');
$t->assertSame($day(-400), $row['aged_since'], 'nothing is owed for قەرزی کۆن any more');
$t->assertEqualsMoney(PatientDebt::of($pat)['total'], array_sum($row['ageing']), 'and it is still the same debt');

// by doctor
$lines = DebtAgeing::byDoctor([$row]);
$t->assertSame([$doc, $other, DebtAgeing::OPENING, DebtAgeing::CREDIT], array_keys($lines), 'doctors by size, then what is nobody\'s');
$t->assertEqualsMoney(140000, $lines[$doc]['total'], 'the first doctor');
$t->assertEqualsMoney(-30000, $lines[DebtAgeing::CREDIT]['total'], 'the balance is a minus');
$t->assertEqualsMoney($row['total_debt'], array_sum(array_column($lines, 'total')), 'the lines add up to the debt');
[$mine] = DebtAgeing::split(dot_rows([$pat]), $other);
$t->assertEqualsMoney(35000, $mine['total_debt'], 'only the second doctor: the debt on their work');
$t->assertEqualsMoney(35000, array_sum($mine['ageing']), 'in one group');
$t->assertSame([], DebtAgeing::split(dot_rows([$pat]), $acct), 'nobody owes for a doctor without work');
[$own] = DebtAgeing::split(dot_rows([$pat], $other));
$t->assertEqualsMoney(PatientDebt::of($pat, $other)['total'], array_sum($own['ageing']), 'a restricted doctor: their own figure, split the same way');

// the whole clinic
$o = DebtOverview::build();
$t->assertEqualsMoney(PatientDebt::totals()['total'], $o['total'], 'the page shows the clinic\'s debt');
$t->assertEqualsMoney($o['total'], array_sum(array_column($o['ageing'], 'amount')), 'its age groups add up to it');
$t->assertEqualsMoney($o['total'], array_sum(array_column($o['states'], 'debt')), 'and so do what is late, for today, agreed and open');
$t->assertSame($o['patients'], array_sum(array_column($o['states'], 'patients')), 'every debtor is in one of the four');

// ── 3. What should be in by now ────────────────────────────────────────
$due = fn(int $p) => DebtCollection::dueNow(dot_rows([$p])[0]);
[$a] = dot_work($doc, 80000, 40, $day(-2));
$t->assertEqualsMoney(80000, $due($a), 'a receipt whose day passed');
[$b, $bCase, $bInv] = dot_work($doc, 90000, 40);
$t->assertEqualsMoney(0, $due($b), 'no day agreed: nothing is due yet');
$bPlan = dot_plan($bCase, $bInv, 90000, 3, $today, $acct);
$t->assertEqualsMoney(30000, $due($b), 'the instalment of today');
dot_call($b, $acct, 'promised_to_pay', $day(6), 30000);
$t->assertEqualsMoney(0, $due($b), 'a promise for a later day: wait for it');
dot_call($b, $acct, 'promised_to_pay', $today, 50000, 0);
$t->assertEqualsMoney(50000, $due($b), 'promised today, the instalment is a part of it');
[$c] = dot_work($doc, 70000, 40);
dot_call($c, $acct, 'promised_to_pay', $day(-1), null, 5);
$t->assertEqualsMoney(70000, $due($c), 'a broken promise without an amount: the whole debt');
$states = DebtOverview::build()['states'];
$find = fn(string $state, int $p) => array_values(array_filter($states[$state]['lines'], fn($l) => $l['alert']['id'] === $p))[0]['due'] ?? null;
$t->assertSame([80000.0, 50000.0, 70000.0], [$find('late', $a), $find('today', $b), $find('late', $c)], 'each on its own list');

// here today
$db->insert('waiting_room', ['patient_id' => $a, 'doctor_id' => $doc, 'visit_type' => 'treatment', 'check_in_time' => date('Y-m-d H:i:s'), 'status' => 'waiting', 'created_by' => $acct]);
$db->insert('appointments', ['patient_id' => $c, 'doctor_id' => $doc, 'appointment_date' => $today, 'appointment_time' => '11:30:00',
    'duration' => 30, 'type' => 'treatment', 'status' => 'scheduled', 'created_by' => $acct]);
$coming = array_column(array_map(fn($l) => ['id' => $l['alert']['id'], 'here' => $l['here'], 'time' => $l['time']], DebtOverview::build()['coming']), null, 'id');
$t->assertSame([true, false, '11:30'], [$coming[$a]['here'], $coming[$c]['here'], substr($coming[$c]['time'], 0, 5)], 'who is here, and who comes and when');
$t->assertTrue(!isset($coming[$b]), 'and nobody else');

// ── 4. Money that came in ──────────────────────────────────────────────
$sum = fn(?int $d = null) => array_sum((new DebtCollection())->collected($today, $d));
[$all, $docs, $others] = [$sum(), $sum($doc), $sum($other)];
dot_cash($bCase, 12000, $acct);
$t->assertEqualsMoney($all + 12000, $sum(), 'a receipt of the counter is counted once');
$t->assertEqualsMoney($docs + 12000, $sum($doc), 'for the doctor of the case');
$t->assertEqualsMoney($others, $sum($other), 'and for nobody else');
$t->assertEqualsMoney($sum(), DebtOverview::build()['collected']['today'], 'the page says the same');
$t->assertEqualsMoney((new DebtCollection())->getStatistics()['collected_month'], DebtOverview::build()['collected']['month'], 'as the call list does for the month');

// ── 5. The WhatsApp reminder ───────────────────────────────────────────
$for = fn(int $p, ?int $d = null) => DebtReminder::due($d, $p);
[$r1, $r1Case, $r1Inv] = dot_work($doc, 90000, 5);
$r1Plan = dot_plan($r1Case, $r1Inv, 90000, 3, $day(3), $acct);
$line = $for($r1)[0] ?? [];
$t->assertSame([$day(3), 'قیستی 1', 30000.0, 3], [$line['date'] ?? null, $line['kind'] ?? null, $line['amount'] ?? null, $line['days'] ?? null], 'three days before the instalment');
$t->assertTrue(count($for($r1)) === 1, 'only the one that is near');
$t->assertTrue(strpos($line['text'], '30,000') !== false && strpos($line['text'], date('Y/m/d', strtotime($day(3)))) !== false, 'the message says how much and when');
$t->assertTrue(!preg_match('/\{[^}]+\}/u', $line['text']), 'and no token is left in it');
$t->assertTrue(strncmp($line['number'], '9647', 4) === 0 && strlen($line['number']) === 13, 'the number as WhatsApp wants it');
[$r2] = dot_work($doc, 50000, 5, $day(4));
$t->assertSame([], $for($r2), 'four days before: not yet');
Settings::set(DebtReminder::DAYS_KEY, '5', 'number', '');
$t->assertSame('ڕۆژی دانەوە', $for($r2)[0]['kind'] ?? null, 'the clinic may choose more days');
Settings::set(DebtReminder::DAYS_KEY, '3', 'number', '');
$t->assertSame([], $for($r1, $other), 'a restricted doctor writes to their own patients only');

// a promise is the last word: the instalment before it waits
dot_call($r1, $acct, 'promised_to_pay', $day(8), 30000);
$t->assertSame([], $for($r1), 'promised for later: not reminded of the instalment');
dot_call($r1, $acct, 'promised_to_pay', $day(3), 20000, 0);
$t->assertSame([1, 30000.0], [count($for($r1)), $for($r1)[0]['amount']], 'promised for the day of the instalment: one message, the larger sum');

// sent, undone, sent again
$before = DebtReminder::unsent();
$sent = DebtReminder::markSent($r1, $day(3), $acct);
$t->assertSame('Test accountant', substr($sent['by'] ?? '', 0, 15), 'it is written who sent it');
$t->assertTrue($for($r1)[0]['sent'] !== null, 'and the list shows it');
$t->assertSame($before - 1, DebtReminder::unsent(), 'the badge goes down');
DebtReminder::markNotSent($r1, $day(3));
$t->assertSame(null, $for($r1)[0]['sent'], '«نەنێردرا» opens it again');
$t->assertSame(1, (int)$db->fetch('SELECT COUNT(*) n FROM debt_reminders WHERE patient_id = ? AND cancelled_at IS NOT NULL', [$r1])['n'], 'the line itself is kept');
$t->assertSame(null, DebtReminder::markSent($r1, $day(1), $acct), 'a day nothing was agreed for cannot be marked');
$t->assertEqualsMoney(90000, PatientDebt::of($r1)['total'], 'a message changes no debt');

// who is not written to
$db->update('patients', ['debt_call_optout' => 1], 'id = :id', ['id' => $r1]);
$t->assertSame([], $for($r1), 'who is off the call list');
[$r3] = dot_work($doc, 50000, 5, $day(1));
$db->update('patients', ['phone' => '4602086'], 'id = :id', ['id' => $r3]);
$t->assertSame('', $for($r3)[0]['number'], 'a number without WhatsApp is shown, not written to');
$t->assertSame(null, DebtReminder::markSent($r3, $day(1), $acct), 'nor marked as sent');
$db->update('patients', ['phone2' => '٠٧٥٠١٢٣٤٥٦٧'], 'id = :id', ['id' => $r3]);
$t->assertSame('9647501234567', $for($r3)[0]['number'], 'the second number is used');
[$r4, $r4Case] = dot_work($doc, 50000, 5, $day(1));
dot_cash($r4Case, 50000, $acct);
$t->assertSame([], $for($r4), 'who has paid');

foreach (['0750 123 4567' => '9647501234567', '+964 750 123 4567' => '9647501234567', '7501234567' => '9647501234567', '0662512345' => '', '0750' => '', '' => ''] as $phone => $number) {
    $t->assertSame($number, WhatsApp::number((string)$phone), 'WhatsApp number of «' . $phone . '»');
}

// ── 6. The contract ────────────────────────────────────────────────────
[$k, $kCase, $kInv] = dot_work($doc, 100000, 1);
$db->update('patients', ['full_name' => 'نەخۆشی گرێبەست'], 'id = :id', ['id' => $k]);
$kPlan = dot_plan($kCase, $kInv, 100000, 4, $day(10), $acct);
$sheet = InstallmentContract::forPlan($kPlan);
$t->assertSame(['نەخۆشی گرێبەست', 100000.0, 4, 100000.0], [$sheet['patient']['name'], $sheet['on_plan'], count($sheet['rows']), array_sum(array_column($sheet['rows'], 'amount'))], 'whose, how much and the rows');
$t->assertSame($day(10), $sheet['rows'][0]['date'], 'the days of the plan');
$t->assertTrue(strpos($sheet['clauses'][0], '100,000') !== false && strpos($sheet['clauses'][0], ' 4 ') !== false, 'the points carry the figures');
$t->assertTrue(!preg_match('/\{[^}]+\}/u', implode(' ', $sheet['clauses'])), 'no token is left');
$t->assertSame(false, $sheet['started'], 'nothing paid yet');
dot_cash($kCase, 35000, $acct);
$sheet = InstallmentContract::forPlan($kPlan);
$t->assertSame(['paid', 'partial', '', ''], array_column($sheet['rows'], 'state'), 'printed later: what is paid is marked');
$t->assertEqualsMoney(PatientDebt::of($k)['total'], $sheet['left'], 'and what is left is the debt');
(new Installment())->skipMonth((int)$db->fetch('SELECT id FROM installment_schedule WHERE plan_id = ? ORDER BY installment_number LIMIT 1 OFFSET 2', [$kPlan])['id']);
$sheet = InstallmentContract::forPlan($kPlan);
$t->assertSame('moved', $sheet['rows'][2]['state'], 'a month put off');
$t->assertEqualsMoney(100000, array_sum(array_column($sheet['rows'], 'amount')), 'the sheet still adds up');
$t->assertTrue(strpos($sheet['clauses'][0], ' 3 ') !== false, 'and says three instalments, the third is on the fourth now');
$db->update('installment_plans', ['status' => 'pending'], 'id = :id', ['id' => $kPlan]);
$t->assertSame(null, InstallmentContract::forPlan($kPlan), 'not approved: nothing to sign');
$t->assertSame(null, InstallmentContract::forPlan(99999999), 'nor for a plan that is not there');
$t->assertSame(['یەک', 'دوو 2', 'سێ'], InstallmentContract::lines("1- یەک\r\n\r\n٢) دوو 2\n - سێ \n"), 'the points as they were typed');
Settings::set(InstallmentContract::CLAUSES_KEY, "تەنها ئەم خاڵە بۆ {نەخۆش}", 'text', '');
$t->assertSame(['تەنها ئەم خاڵە بۆ ناوی نەخۆش'], InstallmentContract::sample()['clauses'], 'the clinic\'s own points');
Settings::set(InstallmentContract::CLAUSES_KEY, '', 'text', '');
$t->assertSame(InstallmentContract::DEFAULT_CLAUSES, InstallmentContract::clauses(), 'left empty: the first ones again');
