<?php // tests/cases/DailySummaryWorkTypesTest.php
// پوختەی ڕۆژانە «جۆری ئیشەکان»: a receipt's discount and its period's cash are
// shared over its lines by the lines' prices (ds_work_type_lines), so the
// table's columns add up to the top figures — نرخ, داشکاندن, صافی, وەرگیراو,
// چاوەڕوانی پەسەندکردن, ماوە — and a receipt without lines keeps its money.
$db = Database::getInstance();
require_once __DIR__ . '/../../doctors/_daily_summary_lib.php';

$doc = fx_user('doctor');
$pat = fx_patient();
$fold = fx_folder($pat, $doc);
$case = fx_case($fold);
$today = date('Y-m-d');
$named = function (int $caseId, int $invoiceId, string $name, float $price) use ($db) {
    return (int)$db->insert('case_treatments', [
        'case_id' => $caseId, 'invoice_id' => $invoiceId, 'treatment_name' => $name,
        'unit_price' => $price, 'total_price' => $price, 'final_price' => $price,
    ]);
};
$pay = function (int $caseId, int $invoiceId, float $amount, string $status = 'approved') use ($db, $doc) {
    $id = (int)$db->insert('payments', [
        'case_id' => $caseId, 'payment_number' => 'TWT' . $caseId . '_' . substr(uniqid(), -6),
        'payment_type' => 'cash', 'amount' => $amount, 'payment_method' => 'cash',
        'status' => $status, 'received_by' => $doc, 'payment_date' => date('Y-m-d H:i:s'),
    ]);
    $db->insert('payment_allocations', ['payment_id' => $id, 'invoice_id' => $invoiceId, 'allocated_amount' => $amount]);
    return $id;
};
$byName = function (array $ds, string $name): ?array {
    foreach ($ds['topTreatments'] as $r) {
        if ($r['treatment_name'] === $name) return $r;
    }
    return null;
};

// ── the worked example: 25,000 + 15,000 + 10,000, a 10,000 discount, 12,000 paid ──
$inv = fx_invoice($case, $doc, 'sent', 'approved', 50000);
$db->update('case_invoices', ['discount_amount' => 10000, 'draft_received_amount' => 0], 'id = ?', [$inv]);
$named($case, $inv, 'WT crown', 25000);
$named($case, $inv, 'WT implant', 15000);
$named($case, $inv, 'WT filling', 10000);
$pay($case, $inv, 12000);
$pay($case, $inv, 99999, 'pending');            // not approved: no money

$ds = ds_compute_range($db, $doc, $today, $today);
$crown = $byName($ds, 'WT crown'); $implant = $byName($ds, 'WT implant'); $filling = $byName($ds, 'WT filling');
$t->assertTrue($crown && $implant && $filling, 'the three works are rows');
$t->assertEqualsMoney(5000, $crown['discount'], 'crown: half of the discount');
$t->assertEqualsMoney(3000, $implant['discount'], 'implant: 30% of the discount');
$t->assertEqualsMoney(2000, $filling['discount'], 'filling: 20% of the discount');
$t->assertEqualsMoney(20000, $crown['net'], 'crown: net 20,000');
$t->assertEqualsMoney(12000, $implant['net'], 'implant: net 12,000');
$t->assertEqualsMoney(8000, $filling['net'], 'filling: net 8,000');
$t->assertEqualsMoney(6000, $crown['received'], 'crown: half of the 12,000 paid');
$t->assertEqualsMoney(3600, $implant['received'], 'implant: 30% of it');
$t->assertEqualsMoney(2400, $filling['received'], 'filling: 20% of it');
$t->assertEqualsMoney(14000, $crown['remaining'], 'crown: 20,000 − 6,000 left');
$t->assertEqualsMoney(5600, $filling['remaining'], 'filling: 8,000 − 2,400 left');
$t->assertSame(1, $crown['cnt'], 'one crown');

// ── the golden rule: every column adds up to the top ──
$t->assertEqualsMoney($ds['grossBilled'], $ds['treatmentAmount'], 'Σ نرخ = کۆی گشتی پارە');
$t->assertEqualsMoney($ds['invoiceDisc'], $ds['treatmentDiscount'], 'Σ داشکاندن = بڕی داشکێنراو');
$t->assertEqualsMoney($ds['invoiceNet'], $ds['treatmentNet'], 'Σ صافی = ماوەی دوای داشکێنراو');
$t->assertEqualsMoney($ds['treatmentCash'], $ds['treatmentReceived'], 'Σ وەرگیراو = بڕی وەرگیراو');
$t->assertEqualsMoney($ds['newDebtToday'], $ds['treatmentRemaining'], 'Σ ماوە = بڕی ماوە');
$t->assertEqualsMoney(12000, $ds['treatmentReceived'], 'and that is the 12,000 that came in');

// ── a receipt without lines keeps its money; chair money counts once approved ──
$case2 = fx_case($fold);
$inv2 = fx_invoice($case2, $doc, 'sent', 'approved', 7000);
$db->update('case_invoices', ['draft_received_amount' => 7000], 'id = ?', [$inv2]);
$case3 = fx_case($fold);
$inv3 = fx_invoice($case3, $doc, 'sent', 'sent', 9000);          // not approved yet: chair money pending
$db->update('case_invoices', ['draft_received_amount' => 4000], 'id = ?', [$inv3]);
$named($case3, $inv3, 'WT pending work', 9000);
$ds = ds_compute_range($db, $doc, $today, $today);
$blank = $byName($ds, DS_NO_WORK_LABEL);
$t->assertTrue($blank !== null && $blank['cnt'] === 0, 'a receipt without lines: its own row, no count');
$t->assertEqualsMoney(7000, $blank['amt'], 'with its price');
$t->assertEqualsMoney(7000, $blank['received'], 'and its chair money');
$pend = $byName($ds, 'WT pending work');
$t->assertEqualsMoney(0, $pend['received'], 'chair money not approved: not received');
$t->assertEqualsMoney(4000, $pend['pending'], 'but waiting for approval');
$t->assertEqualsMoney(5000, $pend['remaining'], 'and 9,000 − 4,000 is what is left');
$t->assertEqualsMoney($ds['chairPending'], $ds['treatmentPending'], 'Σ چاوەڕوان = وەرگیراوی چاوەڕوانی پەسەندکردن');
$t->assertEqualsMoney($ds['treatmentCash'], $ds['treatmentReceived'], 'Σ وەرگیراو still = بڕی وەرگیراو');
$t->assertEqualsMoney($ds['newDebtToday'], $ds['treatmentRemaining'], 'Σ ماوە still = بڕی ماوە');
$t->assertEqualsMoney(19000, $ds['treatmentReceived'], '12,000 + 7,000');

// ── rounding: three equal lines and 100 paid add up to 100 exactly ──
$case4 = fx_case($fold);
$inv4 = fx_invoice($case4, $doc, 'sent', 'approved', 300);
$db->update('case_invoices', ['draft_received_amount' => 100], 'id = ?', [$inv4]);
$named($case4, $inv4, 'WT third', 100);
$named($case4, $inv4, 'WT third', 100);
$named($case4, $inv4, 'WT third', 100);
$lines = array_values(array_filter(ds_work_type_lines($db, $doc, $today, $today), fn($l) => $l['invoice_id'] === $inv4));
$t->assertSame(3, count($lines), 'three lines');
$t->assertEqualsMoney(100, array_sum(array_column($lines, 'paid')), 'their paid shares add up to 100 exactly');
$t->assertTrue(max(array_column($lines, 'paid')) - min(array_column($lines, 'paid')) <= 0.011, 'and differ by a cent at most');
$ds = ds_compute_range($db, $doc, $today, $today);
$t->assertSame(3, $byName($ds, 'WT third')['cnt'], 'counted three times');
$t->assertEqualsMoney(100, $byName($ds, 'WT third')['received'], 'the row shows 100');

// ── a cancelled receipt and a cancelled line are nothing ──
$case5 = fx_case($fold);
$inv5 = fx_invoice($case5, $doc, 'sent', 'cancelled', 50000);
$named($case5, $inv5, 'WT cancelled', 50000);
$gone = $named($case4, $inv4, 'WT third', 100);
$db->update('case_treatments', ['status' => 'cancelled'], 'id = ?', [$gone]);
$ds = ds_compute_range($db, $doc, $today, $today);
$t->assertTrue($byName($ds, 'WT cancelled') === null, 'a cancelled receipt is not a row');
$t->assertSame(3, $byName($ds, 'WT third')['cnt'], 'a cancelled line is not counted');
$t->assertEqualsMoney($ds['treatmentCash'], $ds['treatmentReceived'], 'Σ وەرگیراو = بڕی وەرگیراو, still');

// ── the view percentage: rounded like cash, and the sheet still adds up ──
$t->assertEqualsMoney(5320000, ds_round_view(5318775), '5,318,775 → 5,320,000');
$t->assertEqualsMoney(10000, ds_round_view(9550), '9,550 → 10,000 (below 25,000: the nearest 1,000)');
$t->assertEqualsMoney(1000, ds_round_view(300), '300 → 1,000 (a figure that is there never becomes 0)');
$t->assertEqualsMoney(0, ds_round_view(0), '0 stays 0');
$t->assertEqualsMoney(-5320000, ds_round_view(-5318775), 'a loss rounds the same way');
$third = ds_scale_money($ds, 0.3);
foreach (['grossBilled', 'invoiceNet', 'treatmentCash', 'cashIn', 'netAfterExpenses', 'treatmentReceived'] as $k) {
    $t->assertTrue(abs(fmod($third[$k], 1000)) < 0.01, "30%: $k is a round figure (" . $third[$k] . ')');
}
$t->assertEqualsMoney($third['invoiceNet'] + $third['invoiceDisc'], $third['grossBilled'], '30%: کۆی گشتی = صافی + داشکاندن');
$t->assertEqualsMoney($third['treatmentCash'] + $third['oldDebtCollected'], $third['cashIn'], '30%: کۆی نەقدی = وەرگیراو + قەرزی کۆن');
$t->assertEqualsMoney($third['cashIn'] - $third['doctorExpenses'], $third['netAfterExpenses'], '30%: ماوەی دوای خەرجی = نەقدی − خەرجی');
$t->assertEqualsMoney($third['grossBilled'], $third['treatmentAmount'], '30%: Σ نرخ of the work types = کۆی گشتی');
$t->assertEqualsMoney($third['treatmentCash'], $third['treatmentReceived'], '30%: Σ وەرگیراو of the work types = بڕی وەرگیراو');
$t->assertEqualsMoney($third['treatmentReceived'], array_sum(array_column($third['topTreatments'], 'received')), '30%: the rows add up to their total');
foreach ($third['topTreatments'] as $row) {
    $t->assertEqualsMoney($row['amt'] - $row['discount'], $row['net'], '30%: a row\'s net = amt − discount (' . $row['treatment_name'] . ')');
}
$t->assertTrue($byName($third, 'WT crown')['received'] > 0, '30%: a small paid share is still shown, not rounded away');
