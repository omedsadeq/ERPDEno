<?php // tests/cases/IncomeExpenseRatioTest.php
// داهات: «کۆی خەرجییەکان» and «ڕێژەی خەرجی» on the income sheet. A row's total
// is every expense column of it together (general + lab + store + the sheet's
// own columns), and its percentage is that of the money received (بڕی): 10
// million spent of 20 million is 50%. Nothing received → no percentage, shown
// «—». Under the table the same for the whole sheet, and once more with the
// centre's own expenses, which are on no row. Only the ticked kinds count.
// ڕاپۆرتی دکتۆرەکان (doctors/index.php and its PDF) shows the same two figures
// on every doctor's card and over all of them.
require_once __DIR__ . '/../../classes/CashboxLedger.php';
require_once __DIR__ . '/../../classes/CaseInvoice.php';
require_once __DIR__ . '/../../classes/IncomeColumn.php';
require_once __DIR__ . '/../../classes/IncomeSheetColumns.php';

(function () use ($t) {
    $pct = fn($e, $i) => IncomeSheetColumns::expensePercent((float)$e, (float)$i);
    $text = fn($p) => IncomeSheetColumns::percentText($p);
    $t->assertSame('50%', $text($pct(10000000, 20000000)), 'the owner\'s example: 10 million of 20 million');
    $t->assertSame('34.5%', $text($pct(345200, 1000000)), 'one digit after the point');
    $t->assertSame('0%', $text($pct(0, 1000000)), 'income and no expense');
    $t->assertSame('150%', $text($pct(1500, 1000)), 'more spent than taken');
    $t->assertSame([null, '—'], [$pct(5000, 0), $text($pct(5000, 0))], 'nothing received: no division by zero');
    $t->assertSame(null, $pct(5000, -1000), 'a negative income has no percentage either');

    $savedSession = $_SESSION;
    $savedGet = $_GET;
    $savedCookie = $_COOKIE;
    $db = fx_db();
    $admin = fx_user('admin');
    $_SESSION = ['user_id' => $admin, 'role' => 'admin', 'logged_in' => true];

    // The sheet reads `doctors` and `visits`, which no migration creates (see
    // bootstrap.php): stand-ins for this test, dropped again at its end. Asked
    // for first, so the known-tables list is made without them, as for the others.
    $made = array_filter(['doctors', 'visits'], fn($table) => !$db->tableExists($table));
    foreach (['doctors' => 'id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NULL',
              'visits' => 'id INT AUTO_INCREMENT PRIMARY KEY, visit_date DATE NULL, price DECIMAL(12,2) NOT NULL DEFAULT 0'] as $table => $cols) {
        if (in_array($table, $made, true)) {
            $db->getConnection()->exec("CREATE TABLE IF NOT EXISTS `$table` ($cols)");
        }
    }

    // and the old `expenses` table has had a status on the live database only
    $noStatus = !$db->fetch("SHOW COLUMNS FROM expenses LIKE 'status'");
    if ($noStatus) {
        $db->getConnection()->exec('ALTER TABLE expenses ADD COLUMN status VARCHAR(20) NULL');
    }

    // A month no other test writes in.
    [$from, $to, $day] = ['2026-02-01', '2026-02-28', '2026-02-10'];
    $doctor = function (string $name, int $received) use ($db, $admin, $day, $t) {
        $doc = fx_user('doctor');
        $db->update('users', ['commission_rate' => 40, 'full_name' => $name], 'id = ?', [$doc]);
        if ($received > 0) {
            $case = fx_case(fx_folder(fx_patient(), $doc));
            $inv = fx_invoice($case, $doc, 'sent', 'sent', $received);
            fx_treatment($case, $received, $inv);
            $db->update('case_invoices', ['work_date' => $day, 'draft_received_amount' => $received, 'payment_intent' => 'cash'], 'id = ?', [$inv]);
            $t->assertTrue((new CaseInvoice())->approve($case, $inv, $admin)['success'], 'invoice approved');
        }
        return $doc;
    };
    $spend = fn(string $kind, ?int $doc, int $amount) => $db->insert('expenses_' . $kind,
        ['doctor_id' => $doc, 'description' => 'ratio test', 'amount' => $amount, 'expense_date' => $day]);
    $sheet = function (string $chips) use ($from, $to) {
        $_GET = ['from' => $from, 'to' => $to];
        $_COOKIE = $chips === '' ? [] : ['inc_x' => $chips];
        include __DIR__ . '/../../accountant/_income_data.php';
        return compact('rows', 'totals', 'columnExpenses', 'expensesAll', 'allExpenses', 'allExpensesPct', 'sheetTotal');
    };
    $row = fn(array $s, int $id) => array_values(array_filter($s['rows'], fn($r) => $r['kind'] === 'doctor' && (int)$r['id'] === $id))[0];

    $a = $doctor('د. نموونەی یەکەم', 20000000);
    $spend('general', $a, 2000000);
    $spend('lab', $a, 5000000);
    $spend('store', $a, 3000000);
    $b = $doctor('د. نموونەی دووەم', 5000000);
    $spend('lab', $b, 600000);
    $columns = new IncomeColumn();
    $own = $columns->saveColumn(0, ['name' => 'خەرجی ڕێژە', 'cash_out' => 0, 'on_doctor' => 0], $admin);
    $columns->createEntry($columns->entryFromInput(['column_id' => $own, 'doctor_id' => $b, 'entry_date' => $day, 'amount' => 400000, 'note' => '']), $admin);
    $c = $doctor('د. نموونەی سێیەم', 0);
    $spend('lab', $c, 100000);
    $spend('general', null, 2500000);   // rent: the centre's, on no row

    $s = $sheet('');
    $t->assertEqualsMoney(10000000, $row($s, $a)['expTotal'], 'general + lab + store');
    $t->assertSame('50%', $text($row($s, $a)['expPct']), 'half of what he took in');
    $t->assertEqualsMoney(1000000, $row($s, $b)['expTotal'], 'the sheet\'s own column counts too');
    $t->assertSame('20%', $text($row($s, $b)['expPct']), '1 million of 5 million');
    $t->assertEqualsMoney(100000, $row($s, $c)['expTotal'], 'an expense with no income is still totalled');
    $t->assertSame('—', $text($row($s, $c)['expPct']), 'and has no percentage');
    foreach ($s['rows'] as $r) {
        $t->assertEqualsMoney($r['amount'] - $r['net'], $r['expTotal'], $r['label'] . ': بڕی − کۆی خەرجی = ماوە');
    }

    $t->assertEqualsMoney(25000000, $s['totals']['amount'], 'the month is this test\'s alone');
    $t->assertEqualsMoney(11100000, $s['totals']['expTotal'], 'the کۆ row adds the rows up');
    $t->assertEqualsMoney($s['totals']['expTotal'], $s['columnExpenses'], 'the box under the table is the same figure');
    $t->assertSame('44.4%', $text($s['totals']['expPct']), 'of all the income, not the average of the rows');
    $t->assertEqualsMoney(13600000, $s['allExpenses'], 'with the centre\'s rent');
    $t->assertSame('54.4%', $text($s['allExpensesPct']), 'the whole clinic\'s percentage');

    // ڕاپۆرتی دکتۆرەکان, the same month: the same doctors, the same figures
    $report = (function () use ($from, $to) {
        $_GET = ['from' => $from, 'to' => $to];
        include __DIR__ . '/../../doctors/_doctors_data.php';
        return compact('cards', 'totals');
    })();
    $cards = array_column($report['cards'], null, 'id');
    $line = function (int $id, string $label) use ($cards) {
        foreach (dcMoneyList($cards[$id]) as $l) {
            if ($l[0] === $label) {
                return [$l[1], $l[3], $l[4]];
            }
        }
        return null;
    };
    $t->assertSame(['10,000,000', 'neg', "تاقیگە\u{00A0}5,000,000 · کۆگا\u{00A0}3,000,000 · گشتی\u{00A0}2,000,000"], $line($a, 'کۆی خەرجییەکان'), 'the card totals his expenses and says what they are');
    $t->assertSame(['50%', 'neg', 'لە کۆی پارەی وەرگیراو: 20,000,000'], $line($a, 'ڕێژەی خەرجی'), 'and what part of his income they are');
    $t->assertSame(['1,000,000', 'neg', "تاقیگە\u{00A0}600,000 · خەرجی ڕێژە\u{00A0}400,000"], $line($b, 'کۆی خەرجییەکان'), 'the income sheet\'s own column by its name');
    $t->assertSame('—', $line($c, 'ڕێژەی خەرجی')[0], 'no income, no percentage');
    foreach ($s['rows'] as $r) {
        if ($r['kind'] === 'doctor') {
            $t->assertEqualsMoney($r['expTotal'], $cards[$r['id']]['m']['doctorExpenses'], $r['label'] . ': the same expenses on both pages');
            $t->assertSame($text($r['expPct']), $line((int)$r['id'], 'ڕێژەی خەرجی')[0], $r['label'] . ': the same percentage on both pages');
        }
    }
    $t->assertEqualsMoney(11100000, $report['totals']['expenses'], 'all the doctors\' expenses');
    $t->assertSame('44.4%', $text($report['totals']['expPct']), 'of all the money they took in');

    // only «تاقیگە» ticked
    $s = $sheet('lab');
    $t->assertEqualsMoney(5000000, $row($s, $a)['expTotal'], 'only the ticked kind');
    $t->assertSame('25%', $text($row($s, $a)['expPct']), 'and the percentage follows');

    if ($noStatus) {
        $db->getConnection()->exec('ALTER TABLE expenses DROP COLUMN status');
    }
    foreach ($made as $table) {
        $db->getConnection()->exec("DROP TABLE IF EXISTS `$table`");
    }
    $_SESSION = $savedSession;
    $_GET = $savedGet;
    $_COOKIE = $savedCookie;
})();
