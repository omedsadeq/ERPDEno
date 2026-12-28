<?php // tests/cases/XrayStaffOptionsTest.php
// «ڕێکخستنەکان ← ئێکسڕەی»: what the X-ray department may do by itself — approve
// the payment, give the discount, cancel a receipt — and a CBCT asked for by
// the machine's five areas. The money must end exactly where the accountant's
// own approval puts it, whoever presses the button.
require_once __DIR__ . '/../../classes/Auth.php';
require_once __DIR__ . '/../../classes/Settings.php';
require_once __DIR__ . '/../../classes/XrayManager.php';
require_once __DIR__ . '/../../classes/CbctAreas.php';
require_once __DIR__ . '/../../classes/PatientDebt.php';

$db = Database::getInstance();
$xm = new XrayManager();
$doc = fx_user('doctor');
$xr = fx_user('xray_department');
$keepSession = $_SESSION ?? [];

$xsoRow = static function (int $id) use ($db) { return $db->fetch('SELECT * FROM xray_requests WHERE id = ?', [$id]); };
$xsoBox = static function () use ($db) {
    return (float)$db->fetch("SELECT COALESCE(SUM(amount),0) s FROM cashbox_entries WHERE account_key='xray'")['s'];
};
$xsoMake = static function (float $amount = 25000, string $type = 'cash', float $discount = 0) use ($xm, $doc) {
    $made = $xm->createRequest([
        'patient_id' => fx_patient(), 'requested_by' => $doc, 'xray_type' => 'panoramic', 'xray_reason' => 'pathology',
        'payment_type' => $type, 'payment_reason' => $type === 'dont_cash' ? 'test' : '',
        'amount' => $amount, 'original_amount' => $amount, 'discount_amount' => $discount, 'final_amount' => $amount - $discount,
        'payment_status' => $type === 'debt' ? 'debt_pending' : 'pending_payment', 'priority' => 'normal',
    ]);
    return (int)$made['request_id'];
};

try {
    // ================================================================
    // 1. The switches: on by the migration, off = the older rules
    // ================================================================
    foreach (Settings::XRAY_SWITCHES as $key) {
        $t->assertSame('1', $db->fetch('SELECT setting_value v FROM settings WHERE setting_key = ?', [$key])['v'] ?? null, "$key arrives switched on");
    }
    $as = static function (string $role) { $_SESSION = ['logged_in' => true, 'role' => $role, 'user_id' => 1]; return new Auth(); };
    foreach (['1' => true, '0' => false] as $value => $on) {
        foreach (Settings::XRAY_SWITCHES as $key) { Settings::set($key, (string)$value); }
        $say = $on ? 'on' : 'off';
        $t->assertSame(!$on, $as('doctor')->canDiscountXray(), "$say: the doctor's discount");
        $t->assertSame(!$on, $as('receptionist')->canDiscountXray(), "$say: anyone else's discount");
        foreach (['xray_department', 'accountant', 'admin'] as $role) {
            $t->assertSame(true, $as($role)->canDiscountXray(), "$say: $role always discounts");
        }
        $t->assertSame($on, $as('xray_department')->canSettleXray(), "$say: the department approves");
        $t->assertSame($on, $as('xray_department')->canRemoveXray(), "$say: the department cancels");
        foreach (['accountant', 'admin'] as $role) {
            $t->assertSame(true, $as($role)->canSettleXray() && $as($role)->canRemoveXray(), "$say: $role is never locked out");
        }
        $t->assertSame(false, $as('doctor')->canSettleXray() || $as('doctor')->canRemoveXray(), "$say: a doctor never approves or cancels money");
    }
    $_SESSION = ['logged_in' => true, 'role' => 'xray_department', 'user_id' => $xr];

    // ================================================================
    // 2. Approving
    // ================================================================
    $box = $xsoBox();
    $a = $xsoMake(25000);
    $ok = $xm->settle($a, ['decision' => 'approve_payment', 'discount_amount' => '5000', 'discount_reason' => 'x', 'received_amount' => '20000', 'paid_at' => date('Y-m-d') . 'T00:00'], $xr, 'xray_department');
    $t->assertSame(true, $ok['success'], 'full cash with a discount: ' . ($ok['message'] ?? ''));
    $r = $xsoRow($a);
    $t->assertSame(['pending_xray', 'paid', 20000.0, 5000.0], [$r['request_status'], $r['payment_status'], (float)$r['final_amount'], (float)$r['discount_amount']], 'paid, queued for the picture');
    $t->assertEqualsMoney($box + 20000, $xsoBox(), 'the cash is in the X-ray cashbox');
    $t->assertSame('xray_department', $db->fetch("SELECT changed_by_role r FROM xray_request_history WHERE request_id=? AND action_type='payment_collected'", [$a])['r'], 'the history names the department');
    $again = $xm->settle($a, ['decision' => 'approve_payment'], $xr, 'xray_department');
    $t->assertSame([false, true], [$again['success'], $again['stale'] ?? false], 'a second press books nothing');
    $t->assertEqualsMoney($box + 20000, $xsoBox(), '… and the box is unchanged');

    $b = $xsoMake(25000);
    $pat = (int)$xsoRow($b)['patient_id'];
    $bad = $xm->settle($b, ['decision' => 'approve_payment', 'discount_amount' => '5000', 'received_amount' => '24000'], $xr, 'xray_department');
    $t->assertSame(false, $bad['success'], 'more than the net is refused');
    $t->assertEqualsMoney(0, $xsoRow($b)['discount_amount'], '… and its discount is not left behind');
    $t->assertSame(false, $xm->settle($b, ['decision' => 'approve_payment', 'paid_at' => date('Y-m-d', strtotime('+2 days'))], $xr, 'xray_department')['success'], 'a payment day in the future is refused');
    $t->assertSame(false, $xm->settle($b, ['decision' => 'whatever'], $xr, 'xray_department')['success'], 'an unknown decision is refused');
    $t->assertSame('pending_accountant', $xsoRow($b)['request_status'], '… and it still waits');
    $t->assertSame(true, $xm->settle($b, ['decision' => 'approve_debt', 'received_amount' => '10000'], $xr, 'xray_department')['success'], 'part cash');
    $t->assertEqualsMoney($box + 30000, $xsoBox(), 'only the part taken is in the box');
    $t->assertEqualsMoney(15000, $xm->getPatientXrayDebt($pat), 'the rest is the patient\'s debt');
    $t->assertSame([$b => 10000.0], $xm->collectedOnDebts([$a, $b]), 'collected per request');

    // sent back after part cash, then approved in full: only the new cash is booked
    $xm->returnToAccounting($b, 'check', $xr, 'xray_department');
    $low = $xm->settle($b, ['decision' => 'approve_debt', 'received_amount' => '4000'], $xr, 'xray_department');
    $t->assertSame(false, $low['success'], 'less than what was already taken is refused');
    $t->assertSame(true, $xm->settle($b, ['decision' => 'approve_payment', 'received_amount' => '25000'], $xr, 'xray_department')['success'], 'approved again in full');
    $t->assertEqualsMoney($box + 45000, $xsoBox(), '10,000 before + 15,000 now, never 35,000');
    $t->assertEqualsMoney(0, $xm->getPatientXrayDebt($pat), 'and no debt is left');
    $t->assertSame('paid', $xsoRow($b)['payment_status'], 'it reads as paid');

    $c = $xsoMake(25000, 'debt');
    $t->assertSame(true, $xm->settle($c, ['decision' => 'approve_debt', 'received_amount' => '0'], $xr, 'xray_department')['success'], 'all debt');
    $t->assertEqualsMoney($box + 45000, $xsoBox(), 'a debt puts nothing in the box');
    $t->assertEqualsMoney(25000, $xm->getPatientXrayDebt((int)$xsoRow($c)['patient_id']), 'the patient owes it');

    // the discount alone, where approving stays with the accountant
    $d = $xsoMake(25000);
    $t->assertSame(true, $xm->discountUnsettled($d, ['discount_amount' => '3000', 'discount_reason' => 'r'], $xr)['success'], 'discount alone');
    $t->assertSame([22000.0, 'pending_accountant'], [(float)$xsoRow($d)['final_amount'], $xsoRow($d)['request_status']], 'still waiting, at the lower figure');
    $t->assertSame(false, $xm->discountUnsettled($d, ['discount_amount' => '26000'], $xr)['success'], 'never more than the price');
    $t->assertSame(false, $xm->discountUnsettled($a, ['discount_amount' => '1'], $xr)['success'], 'not after the approval');

    // ================================================================
    // 3. Cancelling: the row stays, its money goes back
    // ================================================================
    $t->assertSame(false, $xm->removeRequest($a, $xr, 'xray_department', '  ')['success'], 'a reason is required');
    $t->assertSame(true, $xm->removeRequest($a, $xr, 'xray_department', 'written twice')['success'], 'a paid receipt cancelled');
    $r = $xsoRow($a);
    $t->assertSame(['cancelled', 'cancelled', 'pending_payment', 'written twice'], [$r['request_status'], $r['status'], $r['payment_status'], $r['cancel_reason']], 'kept as cancelled, no longer paid');
    $t->assertEqualsMoney($box + 25000, $xsoBox(), 'its 20,000 left the box');
    $t->assertSame(1, $db->count('activity_log', "action='xray_request_deleted' AND record_id=?", [$a]), 'the audit log keeps it as it was');
    $t->assertSame(true, strpos((string)$db->fetch("SELECT action_note n FROM xray_request_history WHERE request_id=? AND new_status='cancelled'", [$a])['n'], 'لە بەشی ئێکسڕەی') !== false, 'the history says where it was done');
    $t->assertSame(false, $xm->removeRequest($a, $xr, 'xray_department', 'again')['success'], 'not twice');

    $xm->returnToAccounting($b, 'wrong', $xr, 'xray_department');
    $t->assertSame(true, $xm->removeRequest($b, $xr, 'xray_department', 'wrong patient')['success'], 'one sent back after its approval');
    $t->assertEqualsMoney($box, $xsoBox(), 'all its cash left the box');
    $t->assertSame(0, $db->count('patient_xray_debts', 'request_id=?', [$b]), 'no debt row is left on it');

    $t->assertSame(true, $xm->removeRequest($c, $xr, 'xray_department', 'x')['success'], 'a debt cancelled');
    $t->assertEqualsMoney(0, $xm->getPatientXrayDebt((int)$xsoRow($c)['patient_id']), 'the patient owes nothing');
    $t->assertSame(true, $xm->removeRequest($d, $xr, 'xray_department', 'x')['success'], 'one still waiting');
    $free = $xsoMake(0, 'dont_cash');
    $t->assertSame(true, $xm->removeRequest($free, $xr, 'xray_department', 'x')['success'], 'a free one');
    $t->assertSame('not_required', $xsoRow($free)['payment_status'], '… still free');
    $t->assertEqualsMoney($box, $xsoBox(), 'and none of these moved the box');

    // ================================================================
    // 4. CBCT by area
    // ================================================================
    $teeth = static function ($jaw, $areas) { return CbctAreas::teeth(CbctAreas::clean($jaw, $areas)); };
    $t->assertSame([14, 15, 44, 45], $teeth('both', ['right']), 'Right = 4, 5 of the right side');
    $t->assertSame([24, 25, 34, 35], $teeth('both', ['left']), 'Left = 4, 5 of the left side');
    $t->assertSame([11, 12, 13, 21, 22, 23], $teeth('upper', ['incisor']), 'Incisor = 1, 2, 3 of both sides');
    $t->assertSame([46, 47, 48], $teeth('lower', ['right_molar']), 'Right Molar = 6, 7, 8 of the right side');
    $t->assertSame([26, 27, 28, 36, 37, 38], $teeth('nonsense', ['left_molar']), 'Left Molar = 6, 7, 8 of the left side; an unknown jaw means both');
    $all = $teeth('both', array_keys(CbctAreas::AREAS));
    $t->assertSame([32, 32], [count($all), count(array_unique($all))], 'the five cover every tooth exactly once');
    $t->assertSame(null, CbctAreas::clean('upper', ['9', '<b>', ['x']]), 'nothing known → no choice');
    $cols = CbctAreas::columns(CbctAreas::clean('upper', ['right_molar', 'incisor']));
    $t->assertSame('Incisor, Right Molar — Upper', $cols['determine_details'], 'named as the machine names them');
    $full = CbctAreas::columns(CbctAreas::clean('both', array_keys(CbctAreas::AREAS)));
    $t->assertSame(true, strlen($full['selected_teeth']) <= 100 && strlen($full['cbct_areas']) <= 100 && mb_strlen($full['determine_details']) <= 255, 'the longest choice fits its columns');
    $made = $xm->createRequest(array_merge([
        'patient_id' => fx_patient(), 'requested_by' => $doc, 'xray_type' => 'cbct', 'cbct_option' => '1seg_report', 'xray_reason' => 'implant',
        'payment_type' => 'cash', 'amount' => 50000, 'final_amount' => 50000, 'priority' => 'normal',
    ], $cols));
    $t->assertSame(true, $made['success'], 'stored');
    $t->assertSame(['jaw' => 'upper', 'areas' => ['incisor', 'right_molar']], CbctAreas::ofRequest($xsoRow((int)$made['request_id'])), 'and read back');
    $t->assertSame(null, CbctAreas::ofRequest($xsoRow($d)), 'any other request has none');
    $t->assertSame(3, substr_count(CbctAreas::html(CbctAreas::clean('upper', ['left', 'incisor', 'right'])), 'is-on'), 'only the chosen jaw is filled');

    // ================================================================
    // 5. The department's own three choices (xray/cbct-options.php)
    // ================================================================
    $db->query("DELETE FROM settings WHERE setting_key LIKE 'xray\\_cbct\\_%' AND setting_key <> 'xray_cbct_areas'");
    Settings::invalidate();
    $names = static function () { return implode(' ', array_keys(CbctAreas::ordered())); };
    $t->assertSame(['left_molar left incisor right right_molar', true, false], [$names(), CbctAreas::asksJaw(), CbctAreas::pricesByAreas()], 'until somebody chooses, nothing changes');
    Settings::set(Settings::XRAY_CBCT_ORDER, 'right');
    Settings::set(Settings::XRAY_CBCT_JAW, 'none');
    Settings::set(Settings::XRAY_CBCT_PRICE, 'areas');
    $t->assertSame(['right_molar right incisor left left_molar', false, true], [$names(), CbctAreas::asksJaw(), CbctAreas::pricesByAreas()], 'the other answers');
    $sheet = CbctAreas::html(CbctAreas::clean('upper', ['right']));
    $t->assertSame(true, strpos($sheet, 'Right Molar') < strpos($sheet, 'Left Molar'), 'the sheet is drawn in the chosen order');
    $t->assertSame([14, 15], $teeth('upper', ['right']), '… and right is still the right side');
    $none = CbctAreas::clean(null, ['incisor', 'right']);
    $t->assertSame(['jaw' => null, 'areas' => ['incisor', 'right']], $none, 'no jaw asked → none kept');
    $cols = CbctAreas::columns($none);
    $t->assertSame([null, 'Incisor, Right'], [$cols['cbct_jaw'], $cols['determine_details']], 'and none written');
    $t->assertSame([1, 2, false], [substr_count(CbctAreas::html($none), '<tr>'), substr_count(CbctAreas::html($none), 'is-on'), strpos(CbctAreas::html($none), 'Upper')], 'one row, no jaw on it');
    $made = $xm->createRequest(array_merge([
        'patient_id' => fx_patient(), 'requested_by' => $doc, 'xray_type' => 'cbct', 'cbct_option' => '2seg_report', 'xray_reason' => 'implant',
        'payment_type' => 'cash', 'amount' => 90000, 'final_amount' => 90000, 'priority' => 'normal',
    ], $cols));
    $t->assertSame($none, CbctAreas::ofRequest($xsoRow((int)$made['request_id'])), 'stored and read back without a jaw');
    $t->assertSame(['1seg', '2seg', 'full', 'full'], array_map([CbctAreas::class, 'segment'], [1, 2, 3, 5]), 'areas → segment');
    Settings::set(Settings::XRAY_CBCT_ORDER, 'sideways');
    $t->assertSame('left', Settings::cbctChoice(Settings::XRAY_CBCT_ORDER), 'an unknown value reads as the first one');
} finally {
    foreach (Settings::XRAY_SWITCHES as $key) { Settings::set($key, '1'); }
    foreach (Settings::XRAY_CBCT_CHOICES as $key => $values) { Settings::set($key, $values[0]); }
    $_SESSION = $keepSession;
}
