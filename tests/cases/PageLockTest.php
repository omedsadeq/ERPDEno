<?php // tests/cases/PageLockTest.php
// پاسوۆردی پەڕەکان (classes/PageLock.php): a page's own password, set and removed
// by the admin, checked on the way in; the scripts of a page; the unlock clock.
$db = Database::getInstance();
require_once __DIR__ . '/../../classes/PageLock.php';

$key = 'xray_report';
$sk = PageLock::settingKey($key);
$was = $db->fetch("SELECT setting_value FROM settings WHERE setting_key = ?", [$sk]);
$minutesWas = $db->fetch("SELECT setting_value FROM settings WHERE setting_key = ?", [PageLock::MINUTES_KEY]);
PageLock::removePassword($key);
$_SESSION = [];

$t->assertTrue(!PageLock::hasPassword($key), 'no password: the page is open');
$t->assertTrue(!PageLock::verify($key, 'anything'), 'and nothing verifies');
PageLock::setPassword($key, 'xr-2026');
$t->assertTrue(PageLock::hasPassword($key), 'a password set');
$stored = (string)$db->fetch("SELECT setting_value FROM settings WHERE setting_key = ?", [$sk])['setting_value'];
$t->assertTrue(strpos($stored, 'xr-2026') === false && strlen($stored) > 30, 'only its hash is kept');
$t->assertTrue(PageLock::verify($key, 'xr-2026'), 'the right password verifies');
$t->assertTrue(!PageLock::verify($key, 'xr-2027'), 'a wrong one does not');
$t->assertTrue(!PageLock::verify($key, ''), 'an empty one does not');
$t->assertSame($key, array_search('ڕاپۆرتی ئێکسڕەی', PageLock::lockedPages(), true), 'listed among the locked pages');
$threw = false;
try { PageLock::setPassword($key, '12'); } catch (InvalidArgumentException $e) { $threw = true; }
$t->assertTrue($threw, 'too short: refused');
$threw = false;
try { PageLock::setPassword('admin_settings', 'abcd'); } catch (InvalidArgumentException $e) { $threw = true; }
$t->assertTrue($threw, 'a page that is not lockable: refused');
PageLock::setPassword($key, 'xr-2027');
$t->assertTrue(PageLock::verify($key, 'xr-2027') && !PageLock::verify($key, 'xr-2026'), 'changed: the new one works, the old one not');

// the scripts of a page
$t->assertSame([$key, false], PageLock::pageKeyFor('/xray/report.php'), 'the sheet itself');
$t->assertSame(['doctor_daily_summary', false], PageLock::pageKeyFor('/doctors/daily-summary-pdf.php'), 'a page\'s PDF belongs to it');
$t->assertSame(['doctor_daily_summary', true], PageLock::pageKeyFor('/doctors/daily-summary-detail.php'), 'its JSON script is marked so');
$t->assertSame(null, PageLock::pageKeyFor('/admin/settings.php'), 'the settings page is never lockable');
$t->assertSame(null, PageLock::pageKeyFor('/login.php'), 'nor the login');
$base = rtrim((string)parse_url(APP_URL, PHP_URL_PATH), '/');
$t->assertSame([$key, false], PageLock::pageKeyFor($base . '/xray/report.php'), 'the app\'s own path is taken off (' . ($base ?: '/') . ')');

// the clock
$t->assertTrue(!PageLock::isUnlocked($key), 'not typed yet: locked');
PageLock::unlock($key);
$t->assertTrue(PageLock::isUnlocked($key), 'typed: open');
$_SESSION['page_unlock'][$key] = time() - PageLock::minutes() * 60 - 5;
$t->assertTrue(!PageLock::isUnlocked($key), 'idle past the minutes: locked again');
PageLock::unlock($key);
PageLock::lock($key);
$t->assertTrue(!PageLock::isUnlocked($key), 'locked on purpose');
PageLock::setMinutes(3);
$t->assertSame(3, PageLock::minutes(), 'the minutes can be set');
PageLock::setMinutes(0);
$t->assertSame(1, PageLock::minutes(), 'never below one minute');

// removed: open again
PageLock::removePassword($key);
$t->assertTrue(!PageLock::hasPassword($key) && !PageLock::verify($key, 'xr-2027'), 'removed: the page is open and nothing verifies');

// back as it was
if ($was) { $db->query("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)", [$sk, $was['setting_value']]); }
if ($minutesWas) { PageLock::setMinutes((int)$minutesWas['setting_value']); } else { $db->query("DELETE FROM settings WHERE setting_key = ?", [PageLock::MINUTES_KEY]); }
Settings::invalidate();
$_SESSION = [];
