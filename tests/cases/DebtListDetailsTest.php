<?php // tests/cases/DebtListDetailsTest.php
// قەرز و قیست — what the call list says beside each debt: whose work it is,
// which day it was done, and when the patient last paid.
//
// «دوایین پارەدان» used to read the payments table alone, so a patient who paid
// at the chair (case_invoices.draft_received_amount, which never becomes a
// payments row) showed money under دراوە and an empty date beside it.
//
// Every scenario has its own fresh doctors, so nothing here depends on the
// fixtures other files leave in this database.
require_once __DIR__ . '/../../classes/DebtCollection.php';

$db = Database::getInstance();
$dc = new DebtCollection();

$dldRow = function (int $patientId, ...$args) use ($db, $dc) {
    $code = $db->fetch('SELECT patient_code FROM patients WHERE id = ?', [$patientId])['patient_code'];
    $rows = $dc->getDebtors($code, ...$args);
    return $rows[0] ?? null;
};
$dldInvoice = function (int $caseId, int $doctorId, float $total, array $set = []) use ($db) {
    $id = fx_invoice($caseId, $doctorId, 'sent', $set['accounting_status'] ?? 'approved', $total);
    if ($set) $db->update('case_invoices', $set, 'id = :id', ['id' => $id]);
    return $id;
};
$dldPayment = function (int $caseId, int $invoiceId, float $amount, string $date, string $status = 'approved') use ($db) {
    $id = (int)$db->insert('payments', [
        'case_id' => $caseId, 'payment_number' => 'DLD' . uniqid(), 'payment_type' => 'cash',
        'amount' => $amount, 'status' => $status, 'payment_date' => $date,
    ]);
    $db->insert('payment_allocations', ['payment_id' => $id, 'invoice_id' => $invoiceId, 'allocated_amount' => $amount]);
    return $id;
};

// ── Chair cash is a payment, on the receipt's day ────────────────────────
$docA = fx_user('doctor');
$p1 = fx_patient();
$c1 = fx_case(fx_folder($p1, $docA));
$i1 = $dldInvoice($c1, $docA, 2000000, ['work_date' => '2026-11-10', 'draft_received_amount' => 250000]);
$r = $dldRow($p1);
$t->assertEqualsMoney(1750000, $r['total_debt'], 'DebtListDetails: debt left after chair cash');
$t->assertSame('2026-11-10', substr((string)$r['last_payment_date'], 0, 10), 'DebtListDetails: chair cash dates the last payment');
$t->assertSame('2026/11/10', DebtCollection::lastPaymentText($r)[0], 'DebtListDetails: and is written on the list');
$t->assertSame('2026-11-10', $r['work_date'], 'DebtListDetails: the work date is the receipt\'s');
$t->assertSame([$docA], array_keys($r['doctors']), 'DebtListDetails: the receipt\'s doctor is named');

// a later counter receipt wins; one still waiting for approval does not count
$dldPayment($c1, $i1, 50000, '2026-12-01 10:00:00');
$dldPayment($c1, $i1, 50000, '2026-12-09 10:00:00', 'pending');
$r = $dldRow($p1);
$t->assertSame('2026-12-01', substr((string)$r['last_payment_date'], 0, 10), 'DebtListDetails: the latest APPROVED payment wins');

// ── Nothing paid: empty, not a date ──────────────────────────────────────
$p2 = fx_patient();
$c2 = fx_case(fx_folder($p2, $docA));
$dldInvoice($c2, $docA, 100000, ['work_date' => '2026-10-01']);
$t->assertSame(['', ''], DebtCollection::lastPaymentText($dldRow($p2)), 'DebtListDetails: never paid stays empty');

// ── کەیسی کۆن: the old day of the work, and دراوی پێشوو said in words ──────
$p3 = fx_patient();
$c3 = fx_case(fx_folder($p3, $docA));
$db->update('cases', ['is_historical' => 1, 'historical_date' => '2025-03-04'], 'id = :id', ['id' => $c3]);
$dldInvoice($c3, $docA, 900000, ['work_date' => '2026-10-12', 'prior_paid_amount' => 400000]);
$r = $dldRow($p3);
$t->assertSame('2025-03-04', $r['work_date'], 'DebtListDetails: an old case is as old as its work');
$t->assertSame(true, $r['works'][0]['old'], 'DebtListDetails: and is marked so');
$t->assertSame(null, $r['last_payment_date'], 'DebtListDetails: no day is made up for money paid before the system');
$t->assertSame('پێش سیستەم', DebtCollection::lastPaymentText($r)[0], 'DebtListDetails: it is said in words instead');
// a year typed wrong (0006) falls back to the receipt's day
$db->update('cases', ['historical_date' => '0006-02-02'], 'id = :id', ['id' => $c3]);
$t->assertSame('2026-10-12', $dldRow($p3)['work_date'], 'DebtListDetails: a broken year is not shown as the work date');

// ── Two doctors: both named with their part, the filter finds the debt's own ─
$docB = fx_user('doctor'); $docC = fx_user('doctor'); $docD = fx_user('doctor');
$p4 = fx_patient();
$cB = fx_case(fx_folder($p4, $docB));
$cC = fx_case(fx_folder($p4, $docC));
$cD = fx_case(fx_folder($p4, $docD));
$dldInvoice($cB, $docB, 300000, ['work_date' => '2026-11-20', 'discount_amount' => 50000]);
$dldInvoice($cC, $docC, 700000, ['work_date' => '2026-09-05']);
$dldInvoice($cD, $docD, 80000, ['work_date' => '2026-08-01', 'draft_received_amount' => 80000]); // paid in full
$dldInvoice($cB, $docB, 60000, ['work_date' => '2026-12-02', 'accounting_status' => 'sent']);    // not a debt yet
$r = $dldRow($p4);
$t->assertSame([$docC, $docB], array_keys($r['doctors']), 'DebtListDetails: the owed doctors, largest first; the settled one is left out');
$t->assertEqualsMoney(250000, $r['doctors'][$docB]['debt'], 'DebtListDetails: a doctor\'s part is after the discount');
$t->assertEqualsMoney($r['total_debt'], array_sum(array_column($r['doctors'], 'debt')), 'DebtListDetails: the parts add up to the debt');
$t->assertSame('2026-09-05', $r['work_date'], 'DebtListDetails: the oldest work still owed, not the settled one');
$t->assertSame(2, count($r['works']), 'DebtListDetails: one line for each owed receipt');
$t->assertEqualsMoney(50000, $r['discount'], 'DebtListDetails: the discount that explains the gap');
$t->assertEqualsMoney(60000, $r['unapproved'], 'DebtListDetails: and the receipt not approved yet');

$ids = fn(array $rows) => array_map('intval', array_column($rows, 'patient_id'));
$list = fn(int $doctor, string $sort = 'total_debt', string $dir = 'DESC') => $dc->getDebtors('', '', $sort, $dir, '', '', '', '', '', null, $doctor);
$t->assertSame([$p4], $ids($list($docB)), 'DebtListDetails: filter by the first doctor');
$t->assertSame([$p4], $ids($list($docC)), 'DebtListDetails: filter by the second doctor');
$t->assertSame([], $ids($list($docD)), 'DebtListDetails: a doctor who is owed nothing has no debtors');
$t->assertSame(count($dc->getDebtors()), count($list(0)), 'DebtListDetails: «هەموو» filters nothing');
$t->assertSame([$p2, $p3, $p1], $ids($list($docA, 'work_date', 'ASC')), 'DebtListDetails: sorted by the oldest work');

// ── An X-ray fee is not a payment of the debt: it keeps no promise ─────────
$docX = fx_user('doctor');
$p5 = fx_patient();
$dldInvoice(fx_case(fx_folder($p5, $docX)), $docX, 500000, ['work_date' => '2026-10-01']);
$xray = fn(string $status, float $amount) => (int)$db->insert('xray_requests', [
    'request_number' => 'DLD' . substr(uniqid(), -8) . rand(10, 99), 'patient_id' => $p5, 'requested_by' => $docX,
    'xray_type' => 'panoramic', 'xray_reason' => 'pathology', 'status' => 'completed', 'request_status' => 'completed',
    'payment_status' => $status, 'original_amount' => $amount, 'final_amount' => $amount, 'paid_at' => '2026-11-15 09:00:00',
]);
$xray('paid', 25000);
$r = $dldRow($p5);
$t->assertSame(null, $r['last_payment_date'], 'DebtListDetails: an X-ray fee is not a debt payment');
$t->assertSame(['2026/11/15', 'پارەی ئێکسڕەی'], DebtCollection::lastPaymentText($r), 'DebtListDetails: but it is shown, and called what it is');
$xray('debt_approved', 30000);
$r = $dldRow($p5);
$t->assertEqualsMoney(530000, $r['doctors'][$docX]['debt'], 'DebtListDetails: an X-ray debt belongs to the doctor who asked for it');

$t->assertSame(['ئەمڕۆ', '30 ڕۆژ', '1 مانگ', '1 ساڵ'], array_map(
    fn($d) => DebtCollection::ageText(date('Y-m-d', strtotime("-{$d} days"))), [0, 30, 31, 365]
), 'DebtListDetails: how old a debt is, in one word');
