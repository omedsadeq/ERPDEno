<?php // tests/cases/HrJobTitleTest.php
// ناونیشانەکانی کار: the ready list a contract's post is picked from. Pinned: a
// contract knows which title it was given and keeps its own words — a title
// renamed later neither changes them nor takes the signatures off, and the
// contract is still found under it; a used title is never deleted.
require_once __DIR__ . '/../../classes/HrContract.php';

(function () use ($t) {
    $db = fx_db();
    $admin = fx_user('admin');
    $titles = new HrJobTitle();
    $m = new HrContract();
    $throws = function (callable $fn) { try { $fn(); return false; } catch (RuntimeException | InvalidArgumentException $e) { return true; } };

    foreach (['کارمەند', 'یاریدەدەری دکتۆر', 'سکرتێر', 'ژمێریار', 'پاککەرەوە'] as $name) {
        $t->assertTrue(in_array($name, $titles->names(), true), 'ready from the start: ' . $name);
    }

    // ── the list ──
    $tag = 'ZZ' . substr(uniqid(), -5);
    $id = $titles->save(null, "  {$tag}   پەرستار ");
    $t->assertSame("{$tag} پەرستار", $titles->get($id)['title'], 'one space between words, none around');
    $t->assertTrue($throws(fn() => $titles->save(null, "{$tag} پەرستار")), 'the same title twice is refused');
    $t->assertTrue($throws(fn() => $titles->save(null, '   ')), 'an empty one too');
    $t->assertSame($id, $titles->save($id, "{$tag} پەرستار"), 'saved again as it is');
    $t->assertSame($id, $titles->idOf("{$tag} پەرستار"), 'found by its words');
    $t->assertSame(null, $titles->idOf("{$tag} نەبوو"), 'words not on the list');

    // ── on a contract ──
    $emp = random_int(900000, 999999);
    $db->insert('hr_employees', ['id' => $emp, 'full_name' => 'ZZ ' . $tag, 'employee_type' => 'staff', 'status' => 'active']);
    $in = array_merge($m->defaultsFor(['id' => $emp, 'full_name' => 'ZZ کارمەند'], '2099-01-01'), ['duration_years' => 1, 'position' => "{$tag} پەرستار"]);
    $cid = $m->save(null, $emp, $in, $admin);
    $c = $m->get($cid);
    $t->assertSame($id, (int)$c['job_title_id'], 'the contract knows its title');
    $t->assertTrue(strpos(HrContract::renderClauses($c)[0], "{$tag} پەرستار") !== false, 'clause 1 names it');
    $listed = array_column($m->all(), null, 'id')[$cid];
    $t->assertSame($id, (int)$listed['job_title_id'], 'and the overview can filter by it');
    $t->assertSame(1, (int)array_column($titles->all(), null, 'id')[$id]['used'], 'counted on the list');
    $t->assertTrue($throws(fn() => $titles->delete($id)), 'a used title is not deleted');

    // ── renamed after it was signed ──
    $jpeg = 'data:image/jpeg;base64,/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';
    $m->sign($cid, 1, $jpeg, $admin);
    $m->sign($cid, 2, $jpeg, $admin);
    $titles->save($id, "{$tag} پەرستاری باڵا");
    $c = $m->get($cid);
    $t->assertSame("{$tag} پەرستار", $c['position'], 'a signed contract keeps the words it was signed with');
    $m->save($cid, $emp, array_merge($in, ['notes' => 'ZZ']), $admin);
    $c = $m->get($cid);
    $t->assertTrue(!$m->signaturesCleared && (bool)$c['party1_signature'], 'saved again: the signatures stay');
    $t->assertSame($id, (int)$c['job_title_id'], 'and it is still under its title');
    $new = $m->get($m->renew($cid, $admin));
    $t->assertSame([$id, "{$tag} پەرستار"], [(int)$new['job_title_id'], $new['position']], 'renewed: the same title and words');
    $m->save((int)$new['id'], $emp, array_merge($in, ['position' => 'سکرتێر']), $admin);
    $t->assertSame($titles->idOf('سکرتێر'), (int)$m->get((int)$new['id'])['job_title_id'], 'another title picked');
    $m->save((int)$new['id'], $emp, array_merge($in, ['position' => '']), $admin);
    $t->assertSame(null, $m->get((int)$new['id'])['job_title_id'], 'none picked: the gap stays, no title');
    $t->assertTrue(strpos(HrContract::renderClauses($m->get((int)$new['id']))[0], "( \u{00A0}\u{00A0}") !== false, 'to fill by hand');

    // ── off, and gone ──
    $titles->setActive($id, false);
    $t->assertTrue(!in_array("{$tag} پەرستاری باڵا", $titles->names(), true), 'switched off: not offered any more');
    $t->assertSame($id, (int)$m->get($cid)['job_title_id'], 'the contract keeps it');
    $db->query('DELETE FROM hr_contracts WHERE employee_id = ?', [$emp]);
    $db->query('DELETE FROM hr_employees WHERE id = ?', [$emp]);
    $titles->delete($id);
    $t->assertSame(null, $titles->get($id), 'not used: deleted');
})();
