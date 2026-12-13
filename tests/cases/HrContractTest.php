<?php // tests/cases/HrContractTest.php
// Employment contracts (HrContract): the term worked out from its kind, the
// length in words for clause 17, the clinic's wording filled from the
// contract's own fields, and a contract's life — draft, active, renewed into
// the next term, ended. Pinned: a renewal starts the day after the old end and
// keeps the history in order; a signed contract is never deleted.
require_once __DIR__ . '/../../classes/HrContract.php';

(function () use ($t) {
    $db = fx_db();
    $admin = fx_user('admin');
    $m = new HrContract();
    $throws = function (callable $fn) { try { $fn(); return false; } catch (RuntimeException | InvalidArgumentException $e) { return true; } };

    // ── the term ──
    $t->assertSame('2027-12-12', HrContract::endFor('2026-12-13', 12), 'a year ends the day before the same date');
    $t->assertSame('2026-06-30', HrContract::endFor('2026-01-01', 6), 'six months from the first');
    $t->assertSame(12, HrContract::wholeMonths('2026-12-13', '2027-12-12'), 'a year is twelve whole months');
    $t->assertSame(0, HrContract::wholeMonths('2026-12-13', '2027-01-20'), 'not a whole number of months');
    $t->assertSame('یەک ساڵ', HrContract::durationText(['duration_type' => 'annual', 'duration_months' => 12]), 'one year');
    $t->assertSame('دوو ساڵ', HrContract::durationText(['duration_type' => 'annual', 'duration_months' => 24]), 'two years');
    $t->assertSame('شەش مانگ', HrContract::durationText(['duration_type' => 'monthly', 'duration_months' => 6]), 'six months');
    $t->assertSame('سێ مانگ', HrContract::durationText(['duration_type' => 'custom', 'start_date' => '2026-01-01', 'end_date' => '2026-03-31']), 'custom dates that are whole months read as months');
    $t->assertSame('45 ڕۆژ', HrContract::durationText(['duration_type' => 'custom', 'start_date' => '2026-01-01', 'end_date' => '2026-02-14']), 'otherwise as days');

    // ── the state ──
    $c = ['status' => 'active', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'renewal_notice_months' => 0];
    $t->assertSame('active', HrContract::state($c, '2026-06-01'), 'in its term');
    $t->assertSame('expiring', HrContract::state($c, '2026-12-10'), 'within 30 days of the end');
    $t->assertSame('expired', HrContract::state($c, '2027-01-01'), 'past the end');
    $t->assertSame('upcoming', HrContract::state($c, '2025-12-31'), 'before the start');
    $t->assertSame('expiring', HrContract::state(array_merge($c, ['renewal_notice_months' => 2]), '2026-11-05'), 'two months of renewal notice warn sixty days ahead');
    $t->assertSame('active', HrContract::state($c, '2026-11-05'), 'without it, 56 days out is still active');
    $t->assertSame('draft', HrContract::state(['status' => 'draft'] + $c, '2026-06-01'), 'a draft is a draft whatever the dates');

    // ── the wording ──
    $filled = HrContract::renderClauses(['clauses' => HrContract::DEFAULT_CLAUSES, 'position' => 'ZZ پەرستار', 'salary' => 750000, 'hours' => 200,
        'hourly_rate' => 3750, 'percent' => 10, 'notice_months' => 3, 'renewal_notice_months' => 2, 'duration_type' => 'annual', 'duration_months' => 12], '<b>', '</b>');
    $t->assertSame(17, count($filled), 'the clinic\'s seventeen clauses');
    $t->assertTrue(strpos($filled[0], '<b>ZZ پەرستار</b>') !== false, 'clause 1 names the post');
    $t->assertTrue(strpos($filled[1], '<bdi dir="ltr">750,000</bdi>') !== false, 'clause 2: the salary with separators, left to right');
    $t->assertTrue(strpos($filled[16], '<b>یەک ساڵ</b>') !== false, 'clause 17: the term in words');
    $blank = HrContract::renderClauses(['clauses' => HrContract::DEFAULT_CLAUSES], '<b>', '</b>');
    $t->assertTrue(strpos($blank[1], '<b>') === false && strpos($blank[1], "( \u{00A0}\u{00A0}") !== false, 'a value not given is a gap to fill by hand');
    $t->assertTrue(strpos(HrContract::renderClauses(['clauses' => ['<script>{nope}']])[0], '&lt;script&gt;{nope}') !== false, 'escaped; an unknown token stays as typed');

    // ── a contract's life ──
    $emp = random_int(900000, 999999);
    $db->insert('hr_employees', ['id' => $emp, 'full_name' => 'ZZ ' . uniqid(), 'employee_type' => 'staff', 'basic_salary' => 600000, 'phone' => '07500000000', 'status' => 'active']);
    $in = $m->defaultsFor(['id' => $emp, 'full_name' => 'ZZ کارمەند', 'phone' => '07500000000', 'basic_salary' => 600000, 'shift_start' => '08:00:00', 'shift_end' => '16:00:00', 'work_days' => '0,1,2,3,4,6'], '2099-01-01');
    $t->assertSame(208.0, $in['hours'], 'a month of an 8-hour, 6-day shift: 8 × 6 × 52 ÷ 12');
    $t->assertEqualsMoney(2885, $in['hourly_rate'], 'the hour from the salary');
    $t->assertSame('07500000000', $in['party2_mobile'], 'the second party from the profile');
    $t->assertSame(17, count($in['clauses']), 'the template\'s wording');

    $id = $m->save(null, $emp, $in + ['duration_years' => 1], $admin);
    $c = $m->get($id);
    $t->assertSame('draft', $c['status'], 'written as a draft');
    $t->assertTrue((bool)preg_match('/^GK-2099-\d{4}$/', $c['contract_no']), 'numbered by the year of its start');
    $t->assertSame('2099-12-31', $c['end_date'], 'a year from 1 January');
    $t->assertSame(12, (int)$c['duration_months'], 'twelve months');
    $t->assertTrue($throws(fn() => $m->save($id, $emp, array_merge($in, ['duration_type' => 'custom', 'end_date' => '2098-12-31']), $admin)), 'an end before the start is refused');
    $t->assertTrue($throws(fn() => $m->save($id, $emp, array_merge($in, ['clauses' => ['', '  ']]), $admin)), 'a contract with no clause is refused');
    $m->save($id, $emp, array_merge($in, ['duration_type' => 'monthly', 'duration_months' => 6, 'salary' => '٧٥٠,٠٠٠', 'clauses' => array_merge(['1- ZZ خاڵی یەکەم'], $in['clauses'])]), $admin);
    $c = $m->get($id);
    $t->assertSame('2099-06-30', $c['end_date'], 'six months');
    $t->assertEqualsMoney(750000, $c['salary'], 'Kurdish digits and separators are read');
    $t->assertSame('ZZ خاڵی یەکەم', $c['clauses'][0], 'a typed number is the printing\'s, not the clause\'s');

    $m->activate($id, $admin, '2098-12-20');
    $c = $m->get($id);
    $t->assertSame('active', $c['status'], 'signed: active');
    $t->assertSame('2098-12-20', $c['signed_at'], 'on the day it was signed');
    $t->assertTrue($throws(fn() => $m->delete($id)), 'a signed contract is never deleted');

    $newId = $m->renew($id, $admin, ['salary' => '800000', 'activate' => 1]);
    $old = $m->get($id);
    $new = $m->get($newId);
    $t->assertSame('renewed', $old['status'], 'the old one reads «renewed»');
    $t->assertSame('2099-07-01', $new['start_date'], 'the new one starts the day after');
    $t->assertSame('2099-12-31', $new['end_date'], 'for the same six months');
    $t->assertSame($id, (int)$new['renewed_from_id'], 'and remembers where it came from');
    $t->assertEqualsMoney(800000, $new['salary'], 'with the new salary');
    $t->assertSame('active', $new['status'], 'signed at once');
    $t->assertSame($old['clauses'], $new['clauses'], 'the same wording');
    $t->assertSame($newId, (int)HrContract::current($m->forEmployee($emp))['id'], 'the new one is the contract the profile shows');
    $t->assertTrue($throws(fn() => $m->renew($id, $admin)), 'a renewed contract is not renewed twice');

    $draftId = $m->renew($newId, $admin);
    $t->assertSame('renewed', $m->get($newId)['status'], 'renewed into a draft');
    $m->delete($draftId);
    $t->assertSame('active', $m->get($newId)['status'], 'the unsigned renewal deleted: the contract is in force again');

    $yearId = $m->renew($newId, $admin, ['duration_type' => 'annual', 'duration_months' => 12]);
    $t->assertSame('2100-12-31', $m->get($yearId)['end_date'], 'renewed for a year instead');
    $t->assertSame('draft', $m->get($yearId)['status'], 'unsigned: a draft until it is');
    $m->terminate($yearId, $admin, '2100-03-31', 'ZZ دەستلەکارکێشانەوە');
    $end = $m->get($yearId);
    $t->assertSame('terminated', $end['status'], 'ended');
    $t->assertSame('ZZ دەستلەکارکێشانەوە', $end['termination_reason'], 'with its reason');
    $t->assertSame('active', $m->get($newId)['status'], 'an unsigned renewal ended: the old contract is in force again');
    $today = date('Y-m-d');
    $t->assertSame(7, (int)HrContract::current([
        ['id' => 8, 'status' => 'active', 'start_date' => date('Y-m-d', strtotime('+1 year')), 'end_date' => date('Y-m-d', strtotime('+2 years'))],
        ['id' => 7, 'status' => 'renewed', 'start_date' => date('Y-m-d', strtotime('-1 month')), 'end_date' => date('Y-m-d', strtotime('+11 months'))],
    ])['id'], 'renewed but still in its term: that is the one in force today');
    $t->assertSame(3, count($m->forEmployee($emp)), 'the whole history is kept');

    // ── signed on the screen ──
    $jpeg = 'data:image/jpeg;base64,/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';
    $t->assertTrue($throws(fn() => HrContract::cleanSignature('data:image/png;base64,bm90IGFuIGltYWdl')), 'something that is not an image is refused');
    $t->assertSame(null, HrContract::cleanSignature(''), 'nothing drawn: no signature');
    $sid = $m->save(null, $emp, $in + ['duration_years' => 1], $admin);
    $t->assertSame(false, $m->sign($sid, 2, $jpeg, $admin), 'the employee signs first: still a draft');
    $s = $m->get($sid);
    $t->assertSame($jpeg, $s['party2_signature'], 'the drawing is kept');
    $t->assertTrue((bool)$s['party2_signed_at'], 'with the moment');
    $t->assertSame('draft', $s['status'], 'one signature is not enough');
    $t->assertTrue($throws(fn() => $m->sign($sid, 3, $jpeg, $admin)), 'there are two parties');
    $t->assertSame(true, $m->sign($sid, 1, $jpeg, $admin), 'the second signature makes it active');
    $s = $m->get($sid);
    $t->assertSame('active', $s['status'], 'active');
    $t->assertSame(date('Y-m-d'), $s['signed_at'], 'signed today');
    $m->save($sid, $emp, array_merge($in, ['duration_years' => 1, 'notes' => 'ZZ تێبینی']), $admin);
    $t->assertTrue(!$m->signaturesCleared && (bool)$m->get($sid)['party1_signature'], 'an internal note leaves the signatures');
    $m->save($sid, $emp, array_merge($in, ['duration_years' => 1, 'salary' => 999000]), $admin);
    $s = $m->get($sid);
    $t->assertTrue($m->signaturesCleared && !$s['party1_signature'] && !$s['party2_signature'], 'a new salary clears both signatures');
    $t->assertSame('active', $s['status'], 'the contract stays active, waiting for its signatures');
    $m->sign($sid, 1, $jpeg, $admin);
    $m->unsign($sid, 1, $admin);
    $t->assertSame(null, $m->get($sid)['party1_signature'], 'a signature can be taken off to sign again');
    $t->assertSame($newId, (int)($m->currentByEmployee()[$emp]['id'] ?? 0), 'the employee list shows the latest active one (none holds today in 2099)');

    $db->query('DELETE FROM hr_contracts WHERE employee_id = ?', [$emp]);
    $db->query('DELETE FROM hr_employees WHERE id = ?', [$emp]);
})();
