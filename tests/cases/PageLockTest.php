<?php // tests/cases/PageLockTest.php
// پاسوۆردی پەڕەکان (classes/PageLock.php): every page found in the folders, a
// page's PDF/print/detail scripts belonging to it, a password of its own set
// and removed by the admin, checked on the way in, and the unlock clock.
$db = Database::getInstance();
require_once __DIR__ . '/../../classes/PageLock.php';

$pages = PageLock::pages();
$t->assertTrue(count($pages) > 120, count($pages) . ' pages found in the folders');
$t->assertTrue(isset($pages['doctors/daily-summary.php']) && isset($pages['xray/report.php']) && isset($pages['appointments.php']) && isset($pages['erp2/pos.php']) && isset($pages['hr/payroll.php']), 'pages of every section are there');
$t->assertTrue(!isset($pages['login.php']) && !isset($pages['logout.php']) && !isset($pages['admin/settings.php']) && !isset($pages['admin/page-locks.php']), 'the login, the settings page and this feature\'s own page are never lockable');
$t->assertTrue(!isset($pages['setup.php']) && !isset($pages['run_skip_migration.php']) && !isset($pages['test_pdf.php']) && !isset($pages['admin/ajax_invoices_search.php']), 'tools and ajax helpers are not pages');
$t->assertTrue(!isset($pages['doctors/daily-summary-pdf.php']) && in_array('doctors/daily-summary-pdf.php', $pages['doctors/daily-summary.php']['children'], true), 'a page\'s PDF belongs to it');
$t->assertTrue(in_array('doctors/daily-summary-detail.php', $pages['doctors/daily-summary.php']['json'], true), 'its JSON script is marked so');
$t->assertTrue(!isset($pages['admin/backup-download.php']) && in_array('admin/backup-download.php', $pages['admin/backups.php']['children'], true), '«backup-download» belongs to «backups»');
$t->assertTrue(!isset($pages['today-appointments-pdf.php']) && in_array('today-appointments-pdf.php', $pages['today-appointments.php']['children'], true), 'a root page\'s PDF belongs to it');
$t->assertSame('xray', $pages['xray/report.php']['section'], 'a page knows its section');
$t->assertSame('.', $pages['appointments.php']['section'], 'a root page is of سەرەکی');
foreach ($pages as $path => $page) {
    if (preg_match('/^(.+)-(pdf|print)\.php$/', $path, $m) && isset($pages[$m[1] . '.php'])) {
        $t->assertTrue(false, "$path should belong to {$m[1]}.php");
    }
}
$labels = PageLock::labels();
$t->assertSame('ڕاپۆرتی ئێکسڕەی', $labels['xray/report.php'], 'a page\'s own title is its name');
$t->assertSame('مەوعیدەکان', $labels['appointments.php'], 'a root page\'s title');
$t->assertSame('کاشێر (POS)', $labels['erp2/pos.php'], 'a pharmacy page is named from its menu');
$t->assertSame('پەنجەمۆرەکان', $labels['hr/punches.php'], 'an HR page is named from its menu');
$t->assertTrue($labels['waiting-room.php'] === 'ژووری چاوەڕوانی' || mb_strlen($labels['waiting-room.php']) > 2, 'the waiting room is named: ' . $labels['waiting-room.php']);
$missing = array_filter($pages, fn($p, $path) => ($labels[$path] ?? '') === '', ARRAY_FILTER_USE_BOTH);
$t->assertSame(0, count($missing), 'every page has a name');

// the scripts of a page
$t->assertSame(['xray/report.php', false], PageLock::pageKeyFor('/xray/report.php'), 'the sheet itself');
$t->assertSame(['doctors/daily-summary.php', false], PageLock::pageKeyFor('/doctors/daily-summary-pdf.php'), 'its PDF is the page');
$t->assertSame(['doctors/daily-summary.php', true], PageLock::pageKeyFor('/doctors/daily-summary-detail.php'), 'its JSON script, marked so');
$t->assertSame(null, PageLock::pageKeyFor('/admin/settings.php'), 'the settings page: nothing');
$t->assertSame(null, PageLock::pageKeyFor('/login.php'), 'the login: nothing');
$t->assertSame(null, PageLock::pageKeyFor('/api/search.php'), 'an API script: nothing');
$base = rtrim((string)parse_url(APP_URL, PHP_URL_PATH), '/');
$t->assertSame(['xray/report.php', false], PageLock::pageKeyFor($base . '/xray/report.php'), 'the app\'s own path is taken off (' . ($base ?: '/') . ')');

// the password
$path = 'xray/report.php';
$sk = PageLock::settingKey($path);
$t->assertTrue(strlen($sk) <= 50, 'the settings key fits the column (' . strlen($sk) . ')');
$was = $db->fetch("SELECT setting_value FROM settings WHERE setting_key = ?", [$sk]);
$minutesWas = $db->fetch("SELECT setting_value FROM settings WHERE setting_key = ?", [PageLock::MINUTES_KEY]);
PageLock::removePassword($path);
$_SESSION = [];
$t->assertTrue(!PageLock::hasPassword($path) && !PageLock::verify($path, 'anything'), 'no password: open, nothing verifies');
PageLock::setPassword($path, 'xr-2026');
$t->assertTrue(PageLock::hasPassword($path), 'a password set');
$stored = (string)$db->fetch("SELECT setting_value FROM settings WHERE setting_key = ?", [$sk])['setting_value'];
$t->assertTrue(strpos($stored, 'xr-2026') === false && strlen($stored) > 30, 'only its hash is kept');
$t->assertTrue(PageLock::verify($path, 'xr-2026') && !PageLock::verify($path, 'xr-2027') && !PageLock::verify($path, ''), 'the right one verifies, a wrong or empty one not');
$t->assertTrue(isset(PageLock::lockedPages()[$path]), 'listed among the locked pages');
$t->assertTrue(isset(PageLock::setAt()[$path]), 'and the day it was set is known');
$threw = false;
try { PageLock::setPassword($path, '12'); } catch (InvalidArgumentException $e) { $threw = true; }
$t->assertTrue($threw, 'too short: refused');
$threw = false;
try { PageLock::setPassword('admin/settings.php', 'abcd'); } catch (InvalidArgumentException $e) { $threw = true; }
$t->assertTrue($threw, 'the settings page: refused');
PageLock::setPassword($path, 'xr-2027');
$t->assertTrue(PageLock::verify($path, 'xr-2027') && !PageLock::verify($path, 'xr-2026'), 'changed: the new one works, the old one not');

// the clock
$t->assertTrue(!PageLock::isUnlocked($path), 'not typed yet: locked');
PageLock::unlock($path);
$t->assertTrue(PageLock::isUnlocked($path), 'typed: open');
$_SESSION['page_unlock'][$path] = time() - PageLock::minutes() * 60 - 5;
$t->assertTrue(!PageLock::isUnlocked($path), 'idle past the minutes: locked again');
PageLock::unlock($path);
PageLock::lock($path);
$t->assertTrue(!PageLock::isUnlocked($path), 'locked on purpose');
PageLock::setMinutes(3);
$t->assertSame(3, PageLock::minutes(), 'the minutes can be set');
PageLock::setMinutes(0);
$t->assertSame(1, PageLock::minutes(), 'never below one minute');

// removed: open again
PageLock::removePassword($path);
$t->assertTrue(!PageLock::hasPassword($path) && !PageLock::verify($path, 'xr-2027'), 'removed: open, nothing verifies');

// back as it was
if ($was) { $db->query("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)", [$sk, $was['setting_value']]); }
if ($minutesWas) { PageLock::setMinutes((int)$minutesWas['setting_value']); } else { $db->query("DELETE FROM settings WHERE setting_key = ?", [PageLock::MINUTES_KEY]); }
Settings::invalidate();
$_SESSION = [];
