<?php // tests/cases/OneDebtNumberTest.php
// One patient, one debt. The clinic saw the same patient owe one amount on the
// debt list and another on their own page, because each page added the debt up by
// itself. Now classes/PatientDebt.php is the only place that does it:
//
//     debt = cases + X-ray + قەرزی کۆن − balance held for the patient
//
// This test builds a patient who has every one of those parts and asks every
// reader the same question. All of them must answer with the same number.
require_once __DIR__ . '/../../classes/PatientDebt.php';
require_once __DIR__ . '/../../classes/Patient.php';
require_once __DIR__ . '/../../classes/PatientFinance.php';
require_once __DIR__ . '/../../classes/PatientLedger.php';
require_once __DIR__ . '/../../classes/DebtCollection.php';
require_once __DIR__ . '/../../classes/DebtPayment.php';
require_once __DIR__ . '/../../classes/Appointment.php';
require_once __DIR__ . '/../../classes/CaseManager.php';
require_once __DIR__ . '/../../classes/Payment.php';

$db = Database::getInstance();

function odn_case(int $pat, int $doc, float $total, string $approval = 'approved'): int {
    $case = fx_case(fx_folder($pat, $doc));
    $inv = fx_invoice($case, $doc, 'sent', $approval, $total);
    fx_treatment($case, $total, $inv);
    (new CaseManager())->updateCaseTotals($case);
    return $case;
}
function odn_xray(int $pat, int $doc, float $amount, string $status, string $payment, ?float $left = null): int {
    $db = fx_db();
    $id = (int)$db->insert('xray_requests', [
        'request_number' => 'ODN' . substr(uniqid(), -8) . rand(10, 99), 'patient_id' => $pat, 'requested_by' => $doc,
        'xray_type' => 'panoramic', 'xray_reason' => 'pathology', 'status' => $status,
        'payment_status' => $payment, 'original_amount' => $amount, 'final_amount' => $amount,
    ]);
    if ($left !== null) {
        $debt = $db->insert('patient_xray_debts', ['patient_id' => $pat, 'request_id' => $id, 'amount' => $amount,
            'remaining_amount' => $left, 'status' => 'partial']);
        $db->insert('xray_debt_payments', ['debt_id' => $debt, 'amount' => $amount - $left, 'received_by' => $doc]);
    }
    return $id;
}

$acct = fx_user('accountant');
$docA = fx_user('doctor');
$docB = fx_user('doctor');
$pat = fx_patient();
$code = $db->fetch('SELECT patient_code FROM patients WHERE id = ?', [$pat])['patient_code'];
$before = PatientDebt::totals();
$listBefore = (new DebtCollection())->getStatistics();

// Doctor A: 100,000 approved, 60,000 paid → 40,000. Doctor B: 30,000 approved.
$caseA = odn_case($pat, $docA, 100000);
$paid = (new Payment())->directPayment(['case_id' => $caseA, 'amount' => 60000, 'payment_type' => 'cash', 'payment_method' => 'cash'], $acct);
$t->assertTrue(!empty($paid['success']), 'fixture: 60,000 paid on case A');
$caseB = odn_case($pat, $docB, 30000);
// Not a debt: a receipt nobody approved yet.
odn_case($pat, $docA, 50000, 'sent');
// X-rays: agreed as a debt while the picture is still to be taken (this one used
// to be missing from half of the pages), one partly paid, one waiting for the
// accountant, one cancelled, one paid. Only the first two are owed.
odn_xray($pat, $docA, 20000, 'pending', 'debt_approved');
odn_xray($pat, $docB, 10000, 'completed', 'debt', 7000);
odn_xray($pat, $docA, 11000, 'pending', 'debt_pending');
odn_xray($pat, $docA, 12000, 'cancelled', 'debt_approved');
odn_xray($pat, $docA, 13000, 'completed', 'paid');
(new PatientLedger())->setOpeningBalance($pat, 25000, date('Y-m-d', strtotime('-1 year')), null, $acct);
$db->insert('patient_credits', ['patient_id' => $pat, 'balance' => 10000]);

$all = 40000 + 30000 + 20000 + 7000 + 25000 - 10000; // 112,000
$one = PatientDebt::of($pat);
$t->assertEqualsMoney($all, $one['total'], 'the debt itself: cases + X-ray + قەرزی کۆن − balance');
$t->assertEqualsMoney(70000, $one['case'], 'its case part');
$t->assertEqualsMoney(27000, $one['xray'], 'its X-ray part: not taken yet still owed, part-paid by what is left, waiting / cancelled / paid not at all');
$t->assertEqualsMoney(25000, $one['opening'], 'its قەرزی کۆن part');
$t->assertEqualsMoney(10000, $one['credit'], 'the balance the clinic holds for the patient');

// ── Every reader ───────────────────────────────────────────────────────
$patients = new Patient();
$db->insert('appointments', ['patient_id' => $pat, 'doctor_id' => $docA, 'appointment_date' => '2031-03-03', 'appointment_time' => '10:00:00']);
$day = array_values(array_filter((new Appointment())->getByDate('2031-03-03'), fn($a) => (int)$a['patient_id'] === $pat));
$mine = fn(array $rows, string $key = 'patient_id') => array_values(array_filter($rows, fn($r) => (int)$r[$key] === $pat))[0] ?? [];
$pay = new DebtPayment();
$summary = $pay->getDebtSummary($pat);
$listRow = $mine(PatientDebt::debtorList());
$callRow = $mine((new DebtCollection())->getDebtors($code));
$readers = [
    'the debt list (debts.php) and its Excel / PDF' => $listRow['total_debt'] ?? null,
    'the call list (accountant/debt-collection.php)' => $callRow['total_debt'] ?? null,
    'the patient page' => $patients->getById($pat)['total_debt'],
    'the patient page statistics' => $patients->getStatistics($pat)['total_debt'],
    'the patients list' => $patients->getAll(1, 50, $code)[0]['total_debt'] ?? null,
    'the statement and api/patient-debt.php' => (new PatientFinance())->summary($pat)['net_debt'],
    'the appointments page' => $day[0]['total_debt'] ?? null,
    'the pay window' => $pay->previewDistribution($pat, 0)['total_debt'] ?? null,
    'the pay window summary' => $summary['net_debt'],
];
foreach ($readers as $where => $said) {
    $t->assertEqualsMoney($all, $said ?? -1, "same number on: $where");
}
$t->assertEqualsMoney($all, (new PatientLedger())->statement($pat)['closing'] - $one['credit'],
    'the last line of the statement, less the balance held, is the same number');
$t->assertEqualsMoney($one['case'] + $one['xray'], array_sum(array_column($pay->getPatientDebtItems($pat), 'remaining')),
    'the lines of the pay window add up to the cases and X-rays of the debt');
$t->assertEqualsMoney($one['gross'], $listRow['billed_total'] - $listRow['billed_paid'], 'on the debt list, total − paid is the debt before the balance');
$t->assertEqualsMoney($one['case'], array_sum(PatientDebt::byFolder(array_column(
    $db->fetchAll('SELECT id FROM patient_folders WHERE patient_id = ?', [$pat]), 'id'))), 'the folders of the patient add up to the case part');
$t->assertEqualsMoney(40000, PatientDebt::byCase([$caseA])[$caseA]['balance'], 'and one case says what is left on it');

// The clinic's totals move by exactly this patient.
$t->assertEqualsMoney($before['total'] + $all, PatientDebt::totals()['total'], 'the total of all debts grew by this debt');
$t->assertEqualsMoney($before['total'] + $all, $patients->getTotalDebtAmount(), 'the patients page total is the same total');
$after = (new DebtCollection())->getStatistics();
$t->assertEqualsMoney($listBefore['total_debt'] + $all, $after['total_debt'], 'and so is the call list total');
$t->assertSame($before['patients'] + 1, PatientDebt::totals()['patients'], 'one more patient owes');

// ── What a doctor sees: their own work, plus what belongs to the patient ──
$forA = 40000 + 20000 + 25000 - 10000;
$t->assertEqualsMoney($forA, PatientDebt::of($pat, $docA)['total'], 'doctor A: own case and X-ray, قەرزی کۆن and the balance');
$t->assertEqualsMoney(30000 + 7000 + 25000 - 10000, PatientDebt::of($pat, $docB)['total'], 'doctor B: the same rule on their own work');
$t->assertEqualsMoney($forA, $patients->getStatisticsForDoctor($pat, $docA)['total_debt'], 'the patient page of doctor A agrees');
$t->assertEqualsMoney($forA, $patients->getDoctorPatients($docA, 1, 50, $code)[0]['total_debt'] ?? -1, 'the patients list of doctor A agrees');
$t->assertEqualsMoney($forA, $mine(PatientDebt::debtorList($docA))['total_debt'] ?? -1, 'the debt list of doctor A agrees');
$t->assertEqualsMoney($forA, $mine((new DebtCollection())->getDebtors($code, '', 'total_debt', 'DESC', '', '', '', '', '', $docA))['total_debt'] ?? -1, 'the call list of doctor A agrees');
$t->assertEqualsMoney($forA, (new PatientFinance())->summary($pat, $docA)['net_debt'], 'the statement of doctor A agrees');
$t->assertEqualsMoney($forA, $pay->getDebtSummary($pat, $docA)['net_debt'], 'the pay window of doctor A agrees');
$t->assertEqualsMoney(0, PatientDebt::of($pat, fx_user('doctor'))['total'], 'a doctor who does not have this patient sees nothing of it');

// ── The work-finished option is only a way to look: no debt changes ────
$dc = new DebtCollection();
$t->assertSame(0, (int)$listRow['works_done'], 'no work of this patient is marked as finished');
$t->assertEqualsMoney($all, $mine($dc->getDebtors($code, '', 'total_debt', 'DESC', '', '', '', '', '', null, 0, 'open'))['total_debt'] ?? -1, 'the unfinished-work filter keeps the full debt');
$t->assertSame(0, count($dc->getDebtors($code, '', 'total_debt', 'DESC', '', '', '', '', '', null, 0, 'done')), 'and the finished-work filter leaves the patient out');
$db->query('UPDATE case_treatments SET done_at = NOW() WHERE case_id IN (' . $caseA . ',' . $caseB . ')');
$row = $mine($dc->getDebtors($code, '', 'total_debt', 'DESC', '', '', '', '', '', null, 0, 'done'));
$t->assertEqualsMoney($all, $row['total_debt'] ?? -1, 'when the work is marked ✓ the patient moves to the other filter with the same debt');
$t->assertEqualsMoney($all, PatientDebt::of($pat)['total'], 'marking work as finished does not touch the debt');

// ── A balance bigger than the debt ─────────────────────────────────────
$rich = fx_patient();
odn_case($rich, $docA, 20000);
$db->insert('patient_credits', ['patient_id' => $rich, 'balance' => 25000]);
$t->assertEqualsMoney(0, PatientDebt::of($rich)['total'], 'a balance that covers the debt leaves nothing, never a minus');
$t->assertTrue(!in_array($rich, array_map('intval', array_column(PatientDebt::debtorList(), 'patient_id')), true), 'and the patient is not on the debt list');
$t->assertEqualsMoney($before['total'] + $all, PatientDebt::totals()['total'], 'their spare balance does not hide anybody else\'s debt');

// ── Less than a dinar left over ────────────────────────────────────────
// A discount typed as 39,999.99 left 0.01 behind, and the patient stayed on the
// debt list and the call list owing «0».
$fils = fx_patient();
$filsCase = odn_case($fils, $docA, 120000);
$db->query('UPDATE case_invoices SET discount_amount = 39999.99 WHERE case_id = ' . $filsCase);
(new Payment())->directPayment(['case_id' => $filsCase, 'amount' => 80000, 'payment_type' => 'cash', 'payment_method' => 'cash'], $acct);
$t->assertTrue(PatientDebt::byCase([$filsCase])[$filsCase]['balance'] > 0, 'fixture: 0.01 is left on the case');
$t->assertEqualsMoney(0, PatientDebt::of($fils)['total'], 'it is no debt');
$filsCode = $db->fetch('SELECT patient_code FROM patients WHERE id = ?', [$fils])['patient_code'];
$t->assertSame(0, count((new DebtCollection())->getDebtors($filsCode)), 'nobody is called for it');
$t->assertSame(0, count($pay->getPatientDebtItems($fils)), 'and the pay window asks for nothing');

// ── Paying ─────────────────────────────────────────────────────────────
$res = $pay->distributePayment($pat, 50000, 'cash', $acct, '');
$t->assertTrue(!empty($res['success']), 'fixture: 50,000 paid on the debt: ' . ($res['message'] ?? ''));
$t->assertEqualsMoney($all - 50000, PatientDebt::of($pat)['total'], 'paying 50,000 takes 50,000 off the debt');
$t->assertEqualsMoney($all - 50000, (new PatientFinance())->summary($pat)['net_debt'], 'on the statement');
$t->assertEqualsMoney($all - 50000, $mine($dc->getDebtors($code))['total_debt'] ?? -1, 'and on the call list');

// ── Nobody goes back to adding it up by hand ───────────────────────────
// total − paid of the old columns counts work that is not approved and misses the
// discount written on a receipt; every such sum in a page was a second number.
$root = dirname(__DIR__, 2);
$byHand = [];
$files = array_merge(glob("$root/*.php"), ...array_map(fn($d) => glob("$root/$d/*.php"),
    ['accountant', 'admin', 'ajax', 'api', 'cases', 'classes', 'cron', 'doctors', 'erp', 'folders', 'includes', 'patients', 'treatment-plans', 'xray']));
$col = '[$a-z_>\[\]\'".0-9]*';
foreach ($files as $file) {
    $code = preg_replace('~^\s*(//|\*|/\*|--).*$~m', '', file_get_contents($file));
    if (stripos($code, 'paid_amount') !== false
        && preg_match("/total_amount['\"\\]]*\\s*(,\\s*0\\s*\\))?\\s*-\\s*(\\(?COALESCE\\()?({$col}discount_amount['\"\\]]*\\s*(,\\s*0\\s*\\))?\\s*-\\s*(COALESCE\\()?)?{$col}(?<!prior_)paid_amount/i", $code)) {
        $byHand[] = substr($file, strlen($root) + 1);
    }
}
$t->assertTrue(count($files) > 200, 'fixture: the pages are really read (' . count($files) . ')');
$t->assertSame([], $byHand, 'no page subtracts paid from total by itself; it asks PatientDebt');
