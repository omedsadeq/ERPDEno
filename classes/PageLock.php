<?php
/**
 * پاسوۆردی پەڕەکان — a page the admin gave a password of its own opens only
 * after that password is typed, for everyone (the admin too). It is a page's
 * password, not the user's login one: the admin sets, changes or removes it
 * on admin/settings.php (tab «پاسوۆردی پەڕەکان»), and nobody's account is
 * involved. Once typed, the page stays open while it is in use; minutes()
 * without opening it (10 by default) lock it again, and logging out does too.
 *
 * Enforced from config/config.php (PageLock::enforce()) — before any page
 * runs a line of its own, so a locked page neither shows nor acts. The pages
 * that can be locked are PAGES, each with the scripts that belong to it (the
 * sheet, its PDF, its lists). A JSON script of a locked page answers 423.
 * The settings page itself is never lockable, so the admin can always reach
 * the place where passwords are removed.
 *
 * Wrong passwords go to login_attempts under their own identifier (five in
 * fifteen minutes, then a wait), and every unlock or refusal is logged.
 * The stored value is a password_hash(); the password itself is never kept.
 */

require_once __DIR__ . '/Settings.php';

class PageLock
{
    /** The pages that can be locked: key => label, the scripts of the page, its JSON scripts. */
    public const PAGES = [
        'doctor_daily_summary' => [
            'label' => 'پوختەی ڕۆژانەی دکتۆر',
            'paths' => ['doctors/daily-summary.php', 'doctors/daily-summary-pdf.php'],
            'json'  => ['doctors/daily-summary-detail.php'],
        ],
        'doctors_overview' => [
            'label' => 'هەموو دکتۆرەکان (پوختەی مانگانە)',
            'paths' => ['doctors/index.php'],
        ],
        'income' => [
            'label' => 'داهات (پووختەی داهات، بەراورد، دابەشکردن)',
            'paths' => ['accountant/income.php', 'accountant/income-pdf.php', 'accountant/income-compare.php', 'accountant/income-detail.php',
                        'accountant/income-distribution.php', 'accountant/income-archive.php', 'accountant/income-manual.php',
                        'accountant/income-settlement-print.php', 'accountant/income-refund-print.php', 'accountant/income-columns.php',
                        'accountant/income-sheet-columns.php'],
            'json'  => ['accountant/income-formula.php'],
        ],
        'financial_summary' => [
            'label' => 'پوختەی دارایی',
            'paths' => ['accountant/financial-summary.php', 'accountant/report-detail.php', 'accountant/dashboard.php'],
        ],
        'approval_center' => [
            'label' => 'ناوەندی پەسەندکردن',
            'paths' => ['accountant/approval-center.php'],
            'json'  => ['api/finance-actions.php', 'api/approval-center.php'],
        ],
        'cashboxes' => [
            'label' => 'سندوقەکان',
            'paths' => ['admin/cashboxes.php', 'xray/cashbox.php'],
        ],
        'debts' => [
            'label' => 'قەرز و قیست',
            'paths' => ['accountant/debts.php', 'accountant/debt-collection.php', 'accountant/debt-collection-pdf.php', 'accountant/installments.php'],
        ],
        'expenses' => [
            'label' => 'خەرجییەکان',
            'paths' => ['admin/expenses-general.php', 'admin/expenses-lab.php', 'admin/expenses-inventory.php', 'admin/expense-reports.php',
                        'admin/print-expense-report.php', 'admin/print-expenses.php', 'admin/expense-groups.php', 'accountant/expenses.php'],
        ],
        'month_close' => [
            'label' => 'داخستنی مانگ',
            'paths' => ['accountant/month-close.php'],
        ],
        'doctor_ledger' => [
            'label' => 'حساباتی مانگانەی دکتۆر',
            'paths' => ['admin/doctor-ledger.php', 'admin/doctor-ledger-print.php'],
        ],
        'xray_report' => [
            'label' => 'ڕاپۆرتی ئێکسڕەی',
            'paths' => ['xray/report.php'],
        ],
        'reports' => [
            'label' => 'ڕاپۆرتەکان',
            'paths' => ['admin/reports.php'],
        ],
        'hr' => [
            'label' => 'سەرچاوە مرۆییەکان (مووچە و دەوام)',
            'paths' => ['hr/index.php', 'hr/payroll.php', 'hr/payroll-pdf.php', 'hr/salary-receipts.php', 'hr/salary-receipt.php',
                        'hr/reports.php', 'hr/report-pdf.php', 'hr/employees.php', 'hr/employee.php', 'hr/employee-edit.php',
                        'hr/employee-doc.php', 'hr/adjustments.php', 'hr/punches.php', 'hr/live.php', 'hr/settings.php',
                        'hr/device-users.php', 'hr/sort-order.php'],
        ],
        'users' => [
            'label' => 'بەکارهێنەران و مۆڵەتەکان',
            'paths' => ['admin/users.php', 'admin/role-permissions.php', 'admin/doctor-permissions.php'],
        ],
        'backups' => [
            'label' => 'باکئەپی داتابەیس',
            'paths' => ['admin/backups.php', 'admin/backup-download.php'],
        ],
    ];

    public const MINUTES_KEY = 'page_lock_minutes';
    public const DEFAULT_MINUTES = 10;
    public const MAX_FAILS = 5;
    public const MIN_LENGTH = 4;

    public static function settingKey(string $key): string
    {
        return 'page_lock_' . $key;
    }

    public static function label(string $key): string
    {
        return self::PAGES[$key]['label'] ?? $key;
    }

    /** Does this page have a password? */
    public static function hasPassword(string $key): bool
    {
        return isset(self::PAGES[$key]) && (string)Settings::get(self::settingKey($key), '') !== '';
    }

    /** The pages that have one, key => label. */
    public static function lockedPages(): array
    {
        $out = [];
        foreach (self::PAGES as $key => $page) {
            if (self::hasPassword($key)) {
                $out[$key] = $page['label'];
            }
        }
        return $out;
    }

    /** Set (or change) a page's password; only its hash is kept. */
    public static function setPassword(string $key, string $password): void
    {
        if (!isset(self::PAGES[$key])) {
            throw new InvalidArgumentException('پەڕەیەکی نەناسراو');
        }
        if (mb_strlen($password) < self::MIN_LENGTH) {
            throw new InvalidArgumentException('پاسوۆردەکە دەبێت لانیکەم ' . self::MIN_LENGTH . ' پیت بێت');
        }
        Settings::set(self::settingKey($key), password_hash($password, PASSWORD_DEFAULT), 'text', 'پاسوۆردی پەڕە: ' . self::label($key));
    }

    public static function removePassword(string $key): void
    {
        $db = Database::getInstance();
        $db->query("DELETE FROM settings WHERE setting_key = ?", [self::settingKey($key)]);
        Settings::invalidate();
    }

    public static function verify(string $key, string $password): bool
    {
        $hash = (string)Settings::get(self::settingKey($key), '');
        return $hash !== '' && $password !== '' && password_verify($password, $hash);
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

    /**
     * The page a script belongs to: [key, isJson], or null for a script that
     * is no page of PAGES. $scriptName is $_SERVER['SCRIPT_NAME']; the app's
     * own path (APP_URL's, «/lezan» on the clinic's server) is taken off.
     */
    public static function pageKeyFor(string $scriptName): ?array
    {
        $script = str_replace('\\', '/', $scriptName);
        $base = defined('APP_URL') ? rtrim((string)parse_url(APP_URL, PHP_URL_PATH), '/') : '';
        if ($base !== '' && strpos($script, $base . '/') === 0) {
            $script = substr($script, strlen($base));
        }
        $script = ltrim($script, '/');
        foreach (self::PAGES as $key => $page) {
            if (in_array($script, $page['paths'], true)) {
                return [$key, false];
            }
            if (in_array($script, $page['json'] ?? [], true)) {
                return [$key, true];
            }
        }
        return null;
    }

    /** Typed and still in use? (Each visit refreshes the clock.) */
    public static function isUnlocked(string $key): bool
    {
        $at = (int)($_SESSION['page_unlock'][$key] ?? 0);
        if ($at <= 0 || time() - $at > self::minutes() * 60) {
            unset($_SESSION['page_unlock'][$key]);
            return false;
        }
        $_SESSION['page_unlock'][$key] = time();
        return true;
    }

    public static function unlock(string $key): void
    {
        $_SESSION['page_unlock'][$key] = time();
    }

    public static function lock(string $key): void
    {
        unset($_SESSION['page_unlock'][$key]);
    }

    /**
     * The gate, run from config/config.php for every request: nothing for a
     * visitor not logged in, for a script that is no locked page, or for a
     * page already typed. Otherwise the password form (or 423 for a JSON
     * script) — and the page's own code never runs.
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
        [$key, $json] = $found;
        if (!self::hasPassword($key) || self::isUnlocked($key)) {
            return;
        }
        if ($json || strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest') {
            http_response_code(423);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'success' => false, 'locked' => true,
                'message' => 'ئەم پەڕەیە پاسوۆردی هەیە — پەڕەکە نوێ بکەرەوە و پاسوۆردەکەی بنووسە',
                'error' => 'ئەم پەڕەیە پاسوۆردی هەیە — پەڕەکە نوێ بکەرەوە و پاسوۆردەکەی بنووسە'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        require_once __DIR__ . '/Csrf.php';
        require_once __DIR__ . '/AuditLog.php';
        $db = Database::getInstance();
        $userId = (int)$_SESSION['user_id'];
        $ident = 'page_lock|' . $key . '|' . $userId;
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
            } elseif (self::verify($key, (string)$_POST['page_lock_password'])) {
                if ($hasLog) {
                    $db->delete('login_attempts', 'identifier = :i', ['i' => $ident]);
                }
                self::unlock($key);
                AuditLog::log('page_unlocked', 'settings', null, null, ['page' => $key], $userId);
                header('Location: ' . self::selfUrl());
                exit;
            } else {
                if ($hasLog) {
                    $db->insert('login_attempts', ['identifier' => $ident, 'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null]);
                }
                AuditLog::log('page_unlock_denied', 'settings', null, null, ['page' => $key], $userId);
                $error = 'پاسوۆردی پەڕەکە هەڵەیە.';
            }
        }
        self::renderForm($key, $error);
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

    private static function renderForm(string $key, string $error): void
    {
        $label = self::label($key);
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
