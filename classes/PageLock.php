<?php
/**
 * پاسوۆردی پەڕەکان — any page of the system may be given a password of its
 * own by the admin (admin/page-locks.php); it then opens, for everyone — the
 * admin too — only after that password is typed. It is the page's password,
 * not the user's login one. Once typed, the page stays open while in use;
 * minutes() without opening it (10 by default) lock it again, and logging
 * out does too.
 *
 * Enforced from config/config.php (PageLock::enforce()) — before any page
 * runs a line of its own, so a locked page neither shows nor acts. The pages
 * are found in the folders themselves (pages()): every script a person can
 * open, grouped by its folder; a page's PDF, print and detail scripts belong
 * to it and lock with it (a JSON one answers 423). The settings page and
 * this feature's own page are never lockable, so the admin can always reach
 * the place where passwords are removed.
 *
 * Wrong passwords go to login_attempts under their own identifier (five in
 * fifteen minutes, then a wait), and every unlock or refusal is logged. The
 * stored value is a password_hash(); the password itself is never kept.
 */

require_once __DIR__ . '/Settings.php';

class PageLock
{
    public const MINUTES_KEY = 'page_lock_minutes';
    public const DEFAULT_MINUTES = 10;
    public const MAX_FAILS = 5;
    public const MIN_LENGTH = 4;

    /** The folders that hold pages, and their names. */
    public const SECTIONS = [
        '.'               => 'سەرەکی',
        'patients'        => 'نەخۆشەکان',
        'cases'           => 'کەیسەکان',
        'treatment-plans' => 'پلانی چارەسەر',
        'doctors'         => 'دکتۆرەکان',
        'xray'            => 'ئێکسڕەی',
        'accountant'      => 'دارایی',
        'erp'             => 'کۆگا',
        'erp2'            => 'دەرمانخانە',
        'letters'         => 'نووسراوی فەرمی',
        'hr'              => 'سەرچاوە مرۆییەکان',
        'admin'           => 'بەڕێوەبردن',
    ];

    /** Scripts that are no page of their own, never locked: the login, the tools, this feature. */
    private const NEVER = ['login.php', 'logout.php', '403.php', '404.php', 'setup.php', 'recovery.php', 'file.php', 'manifest.php',
                           'admin/settings.php', 'admin/page-locks.php'];
    private const NEVER_PREFIX = ['run_', 'test_', 'fix_', 'debug_', 'reset_', 'create_', 'ajax_'];

    /** JSON scripts of a page (not found by the -pdf / -print rule): they answer 423 while the page is locked. */
    private const JSON_OF = [
        'doctors/daily-summary-detail.php' => 'doctors/daily-summary.php',
        'accountant/income-formula.php'     => 'accountant/income.php',
    ];

    /** Scripts that are part of a page though their names do not say so: receipts, prints, exports. */
    private const CHILD_OF = [
        'cases/receipt.php'                      => 'cases/view.php',
        'cases/voucher.php'                      => 'cases/view.php',
        'cases/arch-work-receipt.php'            => 'cases/view.php',
        'cases/installment-contract.php'         => 'cases/view.php',
        'cases/export_excel.php'                 => 'cases/index.php',
        'cases/export_pdf.php'                   => 'cases/index.php',
        'patients/advance-receipt.php'           => 'patients/view.php',
        'xray/receipt.php'                       => 'xray/view-request.php',
        'hr/salary-receipt.php'                  => 'hr/payroll.php',
        'letters/print.php'                      => 'letters/index.php',
        'letters/pdf.php'                        => 'letters/index.php',
        'letters/preview.php'                    => 'letters/index.php',
        'letters/asset.php'                      => 'letters/index.php',
        'treatment-plans/print.php'              => 'treatment-plans/view.php',
        'admin/print-expenses.php'               => 'admin/expenses-general.php',
        'accountant/income-settlement-print.php' => 'accountant/income-distribution.php',
        'accountant/income-refund-print.php'     => 'accountant/income.php',
    ];

    /** Names for the pages that carry none of their own (no $pageTitle, not on a menu). */
    private const NAMES = [
        'accountant/dashboard.php'            => 'داشبۆردی دارایی',
        'accountant/income-columns.php'       => 'کۆڵۆمە تایبەتەکانی داهات',
        'accountant/income-sheet-columns.php' => 'ستوونەکانی خشتەی داهات',
        'accountant/income-manual.php'        => 'داهاتی دەستی',
        'accountant/pending-reports.php'      => 'ڕاپۆرتە چاوەڕوانەکان',
        'accountant/receiving.php'            => 'وەرگرتنی پارە',
        'accountant/report-detail.php'        => 'وردەکاری ڕاپۆرتی ڕۆژانە',
        'admin/doctor-rx.php'                 => 'ڕەچەتەی دکتۆرەکان',
        'cases/open.php'                      => 'کردنەوەی کەیس',
        'cases/view.php'                      => 'کەیس — چارت، چارەسەر و وەسڵ',
        'doctors/profile.php'                 => 'پڕۆفایلی دکتۆر',
        'hr/employee.php'                     => 'کارمەند',
        'hr/employee-edit.php'                => 'دەستکاری کارمەند',
        'hr/employee-doc.php'                 => 'بەڵگەنامەی کارمەند',
        'patients/edit.php'                   => 'دەستکاری نەخۆش',
        'patients/statement.php'              => 'کەشفی حسابی نەخۆش',
        'patients/view.php'                   => 'پڕۆفایلی نەخۆش',
        'today-appointments.php'              => 'مەوعیدەکانی ئەمڕۆ',
        'treatment-plans/view.php'            => 'پلانی چارەسەر — بینین',
        'waiting-monitor.php'                 => 'شاشەی چاوەڕوانی (TV)',
        'xray/view.php'                       => 'داواکاری ئێکسڕەی — بینین',
        'xray/view-request.php'               => 'وردەکاری داواکاری ئێکسڕەی',
    ];

    private static ?array $pages = null;
    private static ?array $children = null;

    // ── the catalogue ──────────────────────────────────────────────────

    /**
     * Every page, path => ['section' => folder, 'children' => [path…], 'json' => [path…]],
     * from the folders themselves. A «x-pdf.php», «x-print.php», «x-detail.php»
     * or «x-download.php» beside an «x.php» (or «xs.php») is that page's.
     */
    public static function pages(): array
    {
        if (self::$pages !== null) {
            return self::$pages;
        }
        $root = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__);
        $all = [];
        foreach (array_keys(self::SECTIONS) as $dir) {
            $folder = $dir === '.' ? $root : $root . '/' . $dir;
            if (!is_dir($folder)) {
                continue;
            }
            foreach (scandir($folder) ?: [] as $f) {
                if (substr($f, -4) !== '.php' || $f[0] === '_' || substr($f, -9) === '_test.php') {
                    continue;
                }
                $path = $dir === '.' ? $f : $dir . '/' . $f;
                if (in_array($path, self::NEVER, true)) {
                    continue;
                }
                foreach (self::NEVER_PREFIX as $pre) {
                    if (strpos($f, $pre) === 0) {
                        continue 2;
                    }
                }
                $all[$path] = $dir;
            }
        }
        $pages = [];
        $children = [];
        foreach ($all as $path => $dir) {
            $parent = self::JSON_OF[$path] ?? self::CHILD_OF[$path] ?? null;
            $json = isset(self::JSON_OF[$path]);
            if ($parent === null) {
                // «x-pdf.php», «x-print.php», «x-detail.php», «x-download.php» or «print-x.php» beside an «x.php» (or «xs.php»)
                $stem = null;
                if (preg_match('/^(.+)-(pdf|print|detail|download|export)\.php$/', $path, $m)) {
                    $stem = $m[1];
                } elseif (preg_match('/^((?:.*\/)?)print-(.+)\.php$/', $path, $m)) {
                    $stem = $m[1] . $m[2];
                }
                if ($stem !== null) {
                    foreach ([$stem . '.php', $stem . 's.php'] as $base) {
                        if (isset($all[$base]) && $base !== $path) {
                            $parent = $base;
                            break;
                        }
                    }
                }
            }
            if ($parent !== null && isset($all[$parent])) {
                $children[$path] = [$parent, $json];
                continue;
            }
            $pages[$path] = ['section' => $dir, 'children' => [], 'json' => []];
        }
        foreach ($children as $path => [$parent, $json]) {
            $pages[$parent][$json ? 'json' : 'children'][] = $path;
        }
        ksort($pages);
        self::$pages = $pages;
        self::$children = $children;
        return $pages;
    }

    /** The settings key of a page: short, so the longest path fits the column. */
    public static function settingKey(string $path): string
    {
        return 'pl_' . substr(sha1($path), 0, 24);
    }

    /**
     * Every page's name, path => label, for the admin's list: the page's own
     * $pageTitle, else its name on the sidebar or in a section's menu, else
     * the file's name. Reads the files, so only the admin page calls it.
     */
    public static function labels(): array
    {
        static $labels = null;
        if ($labels !== null) {
            return $labels;
        }
        $root = defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__);
        $labels = [];
        // the menus: a page's name beside its url
        foreach (['erp/_nav_map.php' => 'erp/', 'erp2/_nav_map.php' => 'erp2/', 'hr/_nav_map.php' => 'hr/', 'includes/finance_nav_map.php' => ''] as $file => $prefix) {
            $src = @file_get_contents($root . '/' . $file);
            if ($src === false) {
                continue;
            }
            if (preg_match_all("/\\[[^\\[\\]]*?'(?:url|href)'\\s*=>\\s*(?:APP_URL\\s*\\.\\s*)?'\\/?([^'?]+\\.php)[^']*'[^\\[\\]]*?'label'\\s*=>\\s*'([^']+)'/u", $src, $mm, PREG_SET_ORDER)) {
                foreach ($mm as $m) {
                    $path = (strpos($m[1], '/') === false ? $prefix : '') . $m[1];
                    $labels[$path] = $labels[$path] ?? $m[2];
                }
            }
        }
        // the sidebar
        $src = @file_get_contents($root . '/includes/sidebar.php');
        if ($src !== false && preg_match_all('/href="<\?= APP_URL \?>\/([^"?]+\.php)[^>]*>(?:(?!<\/a>).)*?<span class="nav-item-text">([^<]+)<\/span>/su', $src, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $m) {
                $labels[$m[1]] = $labels[$m[1]] ?? trim($m[2]);
            }
        }
        // the page's own title wins
        foreach (self::pages() as $path => $page) {
            $src = @file_get_contents($root . '/' . $path, false, null, 0, 12000);
            if ($src !== false && preg_match('/^\$pageTitle\s*=\s*([\'"])(.+?)\1\s*;/mu', $src, $m) && !str_contains($m[2], '$') && !str_contains($m[2], '<')) {
                $labels[$path] = trim($m[2]);
            }
            if (!isset($labels[$path])) {
                $labels[$path] = self::NAMES[$path] ?? ucfirst(str_replace(['-', '_'], ' ', basename($path, '.php')));
            }
        }
        return $labels;
    }

    // ── the passwords ──────────────────────────────────────────────────

    public static function isPage(string $path): bool
    {
        return isset(self::pages()[$path]);
    }

    /** Does this page have a password? */
    public static function hasPassword(string $path): bool
    {
        return (string)Settings::get(self::settingKey($path), '') !== '';
    }

    /** The pages that have one, path => true. */
    public static function lockedPages(): array
    {
        $out = [];
        foreach (self::pages() as $path => $page) {
            if (self::hasPassword($path)) {
                $out[$path] = true;
            }
        }
        return $out;
    }

    /** Set (or change) a page's password; only its hash is kept. */
    public static function setPassword(string $path, string $password): void
    {
        if (!self::isPage($path)) {
            throw new InvalidArgumentException('پەڕەیەکی نەناسراو');
        }
        if (mb_strlen($password) < self::MIN_LENGTH) {
            throw new InvalidArgumentException('پاسوۆردەکە دەبێت لانیکەم ' . self::MIN_LENGTH . ' پیت بێت');
        }
        Settings::set(self::settingKey($path), password_hash($password, PASSWORD_DEFAULT), 'text', 'پاسوۆردی پەڕە: ' . $path);
    }

    public static function removePassword(string $path): void
    {
        Database::getInstance()->query("DELETE FROM settings WHERE setting_key = ?", [self::settingKey($path)]);
        Settings::invalidate();
    }

    public static function verify(string $path, string $password): bool
    {
        $hash = (string)Settings::get(self::settingKey($path), '');
        return $hash !== '' && $password !== '' && password_verify($password, $hash);
    }

    /** When each locked page's password was last set, path => 'Y-m-d H:i'. */
    public static function setAt(): array
    {
        $db = Database::getInstance();
        $rows = $db->fetchAll("SELECT setting_key, updated_at FROM settings WHERE setting_key LIKE 'pl\\_%'");
        $byKey = [];
        foreach ($rows as $r) {
            $byKey[$r['setting_key']] = $r['updated_at'];
        }
        $out = [];
        foreach (self::pages() as $path => $page) {
            $k = self::settingKey($path);
            if (isset($byKey[$k])) {
                $out[$path] = $byKey[$k];
            }
        }
        return $out;
    }

    /** Minutes without opening a page before it locks again (1 … 720). */
    public static function minutes(): int
    {
        return max(1, min(720, (int)Settings::get(self::MINUTES_KEY, (string)self::DEFAULT_MINUTES) ?: self::DEFAULT_MINUTES));
    }

    public static function setMinutes(int $minutes): void
    {
        Settings::set(self::MINUTES_KEY, (string)max(1, min(720, $minutes)), 'text', 'پاسوۆردی پەڕەکان: دوای چەند خولەک بێ بەکارهێنان دووبارە قفڵ بێت');
    }

    // ── the gate ───────────────────────────────────────────────────────

    /**
     * The page a script belongs to: [path, isJson], or null for a script that
     * is no page. $scriptName is $_SERVER['SCRIPT_NAME']; the app's own path
     * (APP_URL's, «/lezan» on the clinic's server) is taken off.
     */
    public static function pageKeyFor(string $scriptName): ?array
    {
        $script = str_replace('\\', '/', $scriptName);
        $base = defined('APP_URL') ? rtrim((string)parse_url(APP_URL, PHP_URL_PATH), '/') : '';
        if ($base !== '' && strpos($script, $base . '/') === 0) {
            $script = substr($script, strlen($base));
        }
        $script = ltrim($script, '/');
        $pages = self::pages();
        if (isset($pages[$script])) {
            return [$script, false];
        }
        if (isset(self::$children[$script])) {
            return self::$children[$script];
        }
        return null;
    }

    /** Typed and still in use? (Each visit refreshes the clock.) */
    public static function isUnlocked(string $path): bool
    {
        $at = (int)($_SESSION['page_unlock'][$path] ?? 0);
        if ($at <= 0 || time() - $at > self::minutes() * 60) {
            unset($_SESSION['page_unlock'][$path]);
            return false;
        }
        $_SESSION['page_unlock'][$path] = time();
        return true;
    }

    public static function unlock(string $path): void
    {
        $_SESSION['page_unlock'][$path] = time();
    }

    public static function lock(string $path): void
    {
        unset($_SESSION['page_unlock'][$path]);
    }

    /**
     * Run from config/config.php for every request: nothing for a visitor not
     * logged in, for a script that is no locked page, or for a page already
     * typed. Otherwise the password form (or 423 for a JSON script) — and the
     * page's own code never runs.
     */
    public static function enforce(): void
    {
        if (PHP_SAPI === 'cli' || empty($_SESSION['user_id'])) {
            return;
        }
        $found = self::pageKeyFor((string)($_SERVER['SCRIPT_NAME'] ?? ''));
        if ($found === null) {
            return;
        }
        [$path, $json] = $found;
        if (!self::hasPassword($path) || self::isUnlocked($path)) {
            return;
        }
        if ($json || strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest') {
            http_response_code(423);
            header('Content-Type: application/json; charset=utf-8');
            $msg = 'ئەم پەڕەیە پاسوۆردی هەیە — پەڕەکە نوێ بکەرەوە و پاسوۆردەکەی بنووسە';
            echo json_encode(['ok' => false, 'success' => false, 'locked' => true, 'message' => $msg, 'error' => $msg], JSON_UNESCAPED_UNICODE);
            exit;
        }

        require_once __DIR__ . '/Csrf.php';
        require_once __DIR__ . '/AuditLog.php';
        $db = Database::getInstance();
        $userId = (int)$_SESSION['user_id'];
        $ident = 'page_lock|' . substr(sha1($path), 0, 16) . '|' . $userId;
        $hasLog = $db->tableExists('login_attempts');
        $error = '';
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['page_lock_password'])) {
            Csrf::require();
            $fails = $hasLog ? (int)($db->fetch(
                "SELECT COUNT(*) AS c FROM login_attempts WHERE identifier = :i AND attempted_at > (NOW() - INTERVAL 15 MINUTE)",
                ['i' => $ident]
            )['c'] ?? 0) : 0;
            if ($fails >= self::MAX_FAILS) {
                $error = 'هەوڵی هەڵەی زۆر. تکایە چەند خولەکێک چاوەڕێ بکە و دووبارە هەوڵ بدەرەوە.';
            } elseif (self::verify($path, (string)$_POST['page_lock_password'])) {
                if ($hasLog) {
                    $db->delete('login_attempts', 'identifier = :i', ['i' => $ident]);
                }
                self::unlock($path);
                AuditLog::log('page_unlocked', 'settings', null, null, ['page' => $path], $userId);
                header('Location: ' . self::selfUrl());
                exit;
            } else {
                if ($hasLog) {
                    $db->insert('login_attempts', ['identifier' => $ident, 'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null]);
                }
                AuditLog::log('page_unlock_denied', 'settings', null, null, ['page' => $path], $userId);
                $error = 'پاسوۆردی پەڕەکە هەڵەیە.';
            }
        }
        self::renderForm($path, $error);
        exit;
    }

    /** Back to the very page asked for — APP_URL plus the script and its query, never REQUEST_URI. */
    private static function selfUrl(): string
    {
        $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
        $base = rtrim((string)parse_url(APP_URL, PHP_URL_PATH), '/');
        if ($base !== '' && strpos($script, $base . '/') === 0) {
            $script = substr($script, strlen($base));
        }
        return APP_URL . '/' . ltrim($script, '/') . ($_GET ? '?' . http_build_query($_GET) : '');
    }

    private static function renderForm(string $path, string $error): void
    {
        $label = self::labels()[$path] ?? $path;
        $e = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $pageTitle = $label;
        $breadcrumb = [['title' => $label]];
        require_once __DIR__ . '/Auth.php';
        require __DIR__ . '/../includes/header.php';
        ?>
<style>
.pl-lock{max-width:400px;margin:60px auto;border:1px solid #cfe3f7;border-radius:16px;background:#fff;color:#172b3a;direction:rtl;overflow:hidden;box-shadow:0 10px 30px rgba(15,23,42,.08)}
.pl-lock h1{margin:0;padding:12px 16px;background:linear-gradient(120deg,var(--win-accent,#0078d4),#0e9f9a);color:#fff;font-size:15px;font-weight:800;display:flex;align-items:center;gap:8px}
.pl-lock form{padding:16px;display:flex;flex-direction:column;gap:10px}
.pl-lock p{margin:0;font-size:12.5px;color:#445b6c;line-height:1.7}
.pl-lock .who{font-weight:700;color:#18364c}
.pl-lock input[type=password]{height:40px;border:1.5px solid #cbd5e1;border-radius:10px;padding:4px 10px;font:inherit;font-size:15px;direction:ltr}
.pl-lock input[type=password]:focus{outline:0;border-color:var(--win-accent,#0078d4);box-shadow:0 0 0 3px rgba(0,120,212,.15)}
.pl-lock button{height:40px;border:0;border-radius:10px;background:var(--win-accent,#0078d4);color:#fff;font:inherit;font-size:13.5px;font-weight:700;cursor:pointer}
.pl-lock .err{border:1px solid #fecaca;background:#fef2f2;color:#991b1b;border-radius:10px;padding:8px 10px;font-size:12.5px}
.pl-lock small{color:#64748b;font-size:11.5px}
</style>
<div class="pl-lock">
    <h1><i class="fas fa-key"></i> <?= $e($label) ?> — پاسوۆردی پەڕەکە</h1>
    <form method="post" action="<?= $e(self::selfUrl()) ?>" autocomplete="off">
        <?= Csrf::field() ?>
        <p>ئەم پەڕەیە پاسوۆردی تایبەتی خۆی هەیە؛ بۆ کردنەوەی بینووسە. (پاسوۆردی چوونەژوورەوەت نییە.)</p>
        <p>بەکارهێنەر: <span class="who"><?= $e($_SESSION['full_name'] ?? $_SESSION['username'] ?? '') ?></span></p>
        <?php if ($error !== ''): ?>
        <div class="err"><i class="fas fa-exclamation-circle"></i> <?= $e($error) ?></div>
        <?php endif; ?>
        <input type="password" name="page_lock_password" autofocus required aria-label="پاسوۆردی پەڕەکە">
        <button type="submit"><i class="fas fa-lock-open"></i> کردنەوە</button>
        <small><i class="fas fa-clock"></i> دوای <?= (int)self::minutes() ?> خولەک بێ بەکارهێنان دووبارە قفڵ دەبێت.</small>
    </form>
</div>
        <?php
        require __DIR__ . '/../includes/footer.php';
    }
}
