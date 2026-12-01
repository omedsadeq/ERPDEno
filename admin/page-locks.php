<?php
/**
 * پاسوۆردی پەڕەکان — the admin's page for it (classes/PageLock.php).
 *
 * Every page of the system, grouped by its section, with a password of its
 * own: set, changed or removed here, one page at a time or a whole section
 * at once. A page with a password opens — for everyone, the admin too — only
 * after it is typed, and so do its PDF, print and detail scripts. The gate
 * itself runs in config/config.php; this page only keeps the passwords.
 * Admin only; this page and the settings page can never be locked.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../classes/Auth.php';
require_once __DIR__ . '/../classes/Csrf.php';
require_once __DIR__ . '/../classes/AuditLog.php';
require_once __DIR__ . '/../classes/PageLock.php';

$auth = new Auth();
$auth->requireLogin();
if (!$auth->isAdmin()) {
    header('Location: ' . APP_URL . '/403.php');
    exit;
}

$pages = PageLock::pages();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::require();
    $errors = [];
    $set = 0;
    $removed = 0;
    $pw = (array)($_POST['pw'] ?? []);
    $rm = (array)($_POST['rm'] ?? []);
    // a whole section with one password
    foreach ((array)($_POST['section_pw'] ?? []) as $dir => $password) {
        $password = (string)$password;
        if ($password === '' || !isset(PageLock::SECTIONS[$dir])) {
            continue;
        }
        // every page of the section that was not given one of its own
        foreach ($pages as $path => $page) {
            if ($page['section'] === $dir && (string)($pw[$path] ?? '') === '') {
                $pw[$path] = $password;
            }
        }
    }
    foreach ($pages as $path => $page) {
        if (!empty($rm[$path])) {
            if (PageLock::hasPassword($path)) {
                PageLock::removePassword($path);
                AuditLog::log('page_lock_removed', 'settings', null, ['page' => $path], null);
                $removed++;
            }
            continue;
        }
        $new = (string)($pw[$path] ?? '');
        if ($new === '') {
            continue;
        }
        try {
            $had = PageLock::hasPassword($path);
            PageLock::setPassword($path, $new);
            AuditLog::log($had ? 'page_lock_changed' : 'page_lock_set', 'settings', null, null, ['page' => $path]);
            $set++;
        } catch (InvalidArgumentException $e) {
            $errors[] = (PageLock::labels()[$path] ?? $path) . ': ' . $e->getMessage();
        }
    }
    if (isset($_POST['minutes']) && (int)$_POST['minutes'] !== PageLock::minutes()) {
        $old = PageLock::minutes();
        PageLock::setMinutes((int)$_POST['minutes']);
        AuditLog::log('page_lock_minutes', 'settings', null, ['minutes' => $old], ['minutes' => PageLock::minutes()]);
    }
    $_SESSION['page_locks_flash'] = ['errors' => $errors, 'set' => $set, 'removed' => $removed];
    header('Location: ' . APP_URL . '/admin/page-locks.php');
    exit;
}

$labels = PageLock::labels();
$locked = PageLock::lockedPages();
$setAt = PageLock::setAt();
$flash = $_SESSION['page_locks_flash'] ?? null;
unset($_SESSION['page_locks_flash']);

// the sections, in SECTIONS' order, each with its pages by name
$sections = [];
foreach (PageLock::SECTIONS as $dir => $name) {
    $sections[$dir] = ['name' => $name, 'pages' => [], 'locked' => 0];
}
foreach ($pages as $path => $page) {
    $sections[$page['section']]['pages'][$path] = $page;
    if (isset($locked[$path])) {
        $sections[$page['section']]['locked']++;
    }
}
foreach ($sections as $dir => &$sec) {
    uksort($sec['pages'], fn($a, $b) => strcmp($labels[$a] ?? $a, $labels[$b] ?? $b));
}
unset($sec);
$sectionIcons = ['.' => 'fa-house', 'patients' => 'fa-user-injured', 'cases' => 'fa-briefcase-medical', 'treatment-plans' => 'fa-clipboard-list',
    'doctors' => 'fa-user-md', 'xray' => 'fa-x-ray', 'accountant' => 'fa-coins', 'erp' => 'fa-warehouse', 'erp2' => 'fa-pills',
    'letters' => 'fa-envelope-open-text', 'hr' => 'fa-users', 'admin' => 'fa-cogs'];
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

$pageTitle = 'پاسوۆردی پەڕەکان';
$breadcrumb = [['title' => 'بەڕێوەبردن'], ['title' => 'پاسوۆردی پەڕەکان']];
require_once __DIR__ . '/../includes/header.php';
?>
<style>
.pl{max-width:1200px;margin:0 auto 90px;direction:rtl;color:#1e293b}
.pl-head{display:flex;align-items:center;gap:14px;flex-wrap:wrap;background:linear-gradient(120deg,var(--win-accent,#0078d4),#0e9f9a);color:#fff;border-radius:16px;padding:14px 18px;margin-bottom:12px}
.pl-head .ic{width:46px;height:46px;border-radius:13px;border:2px solid rgba(255,255,255,.75);display:flex;align-items:center;justify-content:center;font-size:21px;flex:none}
.pl-head h1{margin:0;font-size:20px;font-weight:800}
.pl-head small{display:block;color:#dff4f7;font-size:13px;margin-top:2px}
.pl-stats{margin-inline-start:auto;display:flex;gap:8px;flex-wrap:wrap}
.pl-stat{background:rgba(255,255,255,.16);border:1px solid rgba(255,255,255,.35);border-radius:12px;padding:6px 14px;text-align:center;min-width:92px}
.pl-stat b{display:block;font-size:20px;line-height:1.1}
.pl-stat span{font-size:11.5px;color:#dff4f7}
.pl-intro{background:#eef6ff;border:1px solid #bfdbfe;border-radius:12px;padding:11px 14px;font-size:13px;color:#1e3a8a;line-height:1.8;margin-bottom:12px}
.pl-intro b{color:#0b5f8a}
.pl-msg{border-radius:10px;padding:9px 12px;font-size:13px;margin-bottom:12px}
.pl-msg.ok{background:#f0fdf4;border:1px solid #bbf7d0;color:#15803d}
.pl-msg.err{background:#fef2f2;border:1px solid #fecaca;color:#991b1b}
.pl-bar{display:flex;align-items:center;gap:8px;flex-wrap:wrap;background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:10px 12px;margin-bottom:12px;position:sticky;top:0;z-index:5}
.pl-search{flex:1 1 260px;display:flex;align-items:center;gap:8px;border:1.5px solid #e2e8f0;border-radius:10px;padding:0 10px;height:38px}
.pl-search:focus-within{border-color:var(--win-accent,#0078d4);box-shadow:0 0 0 3px rgba(0,120,212,.12)}
.pl-search i{color:#94a3b8}
.pl-search input{flex:1;border:0;outline:0;background:transparent;font:inherit;font-size:14px;min-width:0}
.pl-seg{display:inline-flex;background:#eef2f7;border-radius:11px;padding:3px;gap:2px}
.pl-seg button{border:0;background:transparent;border-radius:8px;padding:6px 12px;font:inherit;font-size:13px;font-weight:700;color:#475569;cursor:pointer}
.pl-seg button.on{background:var(--win-accent,#0078d4);color:#fff}
.pl-min{display:inline-flex;align-items:center;gap:6px;font-size:13px;color:#334155}
.pl-min input{width:64px;height:34px;border:1.5px solid #cbd5e1;border-radius:9px;font:inherit;text-align:center}
.pl-sec{background:#fff;border:1px solid #e2e8f0;border-radius:14px;margin-bottom:12px;overflow:hidden}
.pl-sec-h{display:flex;align-items:center;gap:10px;padding:10px 14px;background:#f8fafc;border-bottom:1px solid #eef2f5;cursor:pointer;user-select:none}
.pl-sec-h .si{width:34px;height:34px;border-radius:10px;background:#e0f0fb;color:#0b5f8a;display:flex;align-items:center;justify-content:center;font-size:15px}
.pl-sec-h h2{margin:0;font-size:15px;font-weight:800;color:#0f172a}
.pl-sec-h .cnt{font-size:12px;color:#64748b;font-weight:600}
.pl-sec-h .cnt b{color:#15803d}
.pl-sec-h .all{margin-inline-start:auto;display:flex;align-items:center;gap:6px;font-size:12px;color:#475569}
.pl-sec-h .all input{width:170px;height:32px;border:1.5px solid #cbd5e1;border-radius:9px;padding:0 9px;font:inherit;font-size:12.5px;direction:ltr}
.pl-sec-h .chev{color:#94a3b8;transition:transform .15s}
.pl-sec.is-closed .chev{transform:rotate(-90deg)}
.pl-sec.is-closed .pl-rows{display:none}
.pl-row{display:grid;grid-template-columns:minmax(220px,1.4fr) 130px minmax(200px,1fr) 120px 44px;align-items:center;gap:10px;padding:8px 14px;border-bottom:1px solid #f1f5f9}
.pl-row:last-child{border-bottom:0}
.pl-row.is-on{background:#f0fdf4}
.pl-row.is-dirty{background:#fffbeb}
.pl-row.is-hidden{display:none}
.pl-name b{display:block;font-size:13.5px;color:#0f172a}
.pl-name small{display:block;font-size:11px;color:#94a3b8;direction:ltr;text-align:right}
.pl-name .kids{color:#64748b;font-size:11px}
.pl-st{display:inline-flex;align-items:center;gap:5px;border-radius:999px;padding:3px 10px;font-size:11.5px;font-weight:700;white-space:nowrap}
.pl-st.on{background:#dcfce7;color:#15803d}.pl-st.off{background:#f1f5f9;color:#64748b}
.pl-st small{font-weight:600;opacity:.8}
.pl-row input[type=password]{width:100%;height:34px;border:1.5px solid #cbd5e1;border-radius:9px;padding:0 9px;font:inherit;direction:ltr;font-size:13px}
.pl-row input[type=password]:focus{outline:0;border-color:var(--win-accent,#0078d4);box-shadow:0 0 0 3px rgba(0,120,212,.12)}
.pl-rm{display:inline-flex;align-items:center;gap:5px;font-size:12px;color:#b91c1c;cursor:pointer;white-space:nowrap}
.pl-rm.off{color:#cbd5e1;cursor:default}
.pl-open{width:34px;height:34px;border-radius:9px;border:1px solid #e2e8f0;display:inline-flex;align-items:center;justify-content:center;color:#0b5f8a;text-decoration:none}
.pl-open:hover{background:#eef6ff}
.pl-save{position:fixed;bottom:0;inset-inline:0;background:#fff;border-top:1px solid #e2e8f0;box-shadow:0 -6px 20px rgba(15,23,42,.08);padding:10px 16px;display:flex;align-items:center;gap:12px;z-index:20}
.pl-save .n{font-size:13px;color:#475569}
.pl-save .n b{color:#b45309}
.pl-save button{margin-inline-start:auto;height:42px;border:0;border-radius:11px;background:var(--win-accent,#0078d4);color:#fff;font:inherit;font-size:14px;font-weight:800;padding:0 26px;cursor:pointer}
.pl-save button:disabled{background:#cbd5e1;cursor:not-allowed}
.pl-empty{padding:30px;text-align:center;color:#64748b}
@media(max-width:860px){.pl-row{grid-template-columns:1fr 1fr;grid-auto-rows:auto}.pl-row .pl-name{grid-column:1/-1}.pl-sec-h .all{width:100%;margin-inline-start:0}.pl-stats{margin-inline-start:0}}
</style>

<div class="pl">
    <div class="pl-head">
        <span class="ic"><i class="fas fa-key"></i></span>
        <div>
            <h1>پاسوۆردی پەڕەکان</h1>
            <small>هەر پەڕەیەک پاسوۆردێکی تایبەتی خۆی — جیاواز لە پاسوۆردی چوونەژوورەوە</small>
        </div>
        <div class="pl-stats">
            <div class="pl-stat"><b><?= count($pages) ?></b><span>پەڕە</span></div>
            <div class="pl-stat"><b id="plLockedCount"><?= count($locked) ?></b><span>قفڵکراو</span></div>
            <div class="pl-stat"><b><?= (int)PageLock::minutes() ?></b><span>خولەک کراوە دەمێنێتەوە</span></div>
        </div>
    </div>

    <div class="pl-intro">
        <i class="fas fa-shield-alt"></i> پەڕەیەک کە پاسوۆردی هەبێت، بۆ <b>هەموو کەسێک</b> — بەڕێوەبەریش — تەنها دوای نووسینی ئەو پاسوۆردە دەکرێتەوە؛ PDF و چاپ و لیستەکانی لەگەڵیدا قفڵ دەبن.
        یەک جار دەنووسرێت و پەڕەکە ماوەیەک کراوە دەمێنێتەوە، دوای ئەو ماوەیە بێ بەکارهێنان (یان دوای چوونەدەرەوە) دووبارە قفڵ دەبێت.
        پاسوۆردەکان وەک خۆیان ناپارێزرێن؛ ئەگەر بیرت چوو، لێرە بیگۆڕە یان لایبە. ئەم پەڕەیە و ڕێکخستنەکان هەرگیز قفڵ نابن.
        <b>بۆ یەک بەش بە یەک پاسوۆرد:</b> لە سەری هەر بەشێک خانەیەک هەیە — پاسوۆردەکە بۆ هەموو پەڕەکانی ئەو بەشە دادەنرێت.
    </div>

    <?php if ($flash): ?>
        <?php if (!empty($flash['errors'])): ?>
        <div class="pl-msg err"><i class="fas fa-exclamation-circle"></i> <?= $e(implode(' — ', $flash['errors'])) ?></div>
        <?php endif; ?>
        <?php if ($flash['set'] || $flash['removed']): ?>
        <div class="pl-msg ok"><i class="fas fa-check-circle"></i>
            <?= $flash['set'] ? 'پاسوۆرد بۆ ' . (int)$flash['set'] . ' پەڕە دانرا' : '' ?><?= $flash['set'] && $flash['removed'] ? ' · ' : '' ?><?= $flash['removed'] ? 'پاسوۆردی ' . (int)$flash['removed'] . ' پەڕە لابرا' : '' ?></div>
        <?php elseif (empty($flash['errors'])): ?>
        <div class="pl-msg ok"><i class="fas fa-check-circle"></i> پاشەکەوت کرا</div>
        <?php endif; ?>
    <?php endif; ?>

    <form method="POST" action="" id="plForm" autocomplete="off">
        <?= Csrf::field() ?>
        <div class="pl-bar">
            <label class="pl-search"><i class="fas fa-search"></i><input type="search" id="plSearch" placeholder="گەڕان بە ناوی پەڕە یان فایل…"></label>
            <div class="pl-seg" id="plFilter">
                <button type="button" class="on" data-f="all">هەموو</button>
                <button type="button" data-f="on">قفڵکراوەکان</button>
                <button type="button" data-f="off">بێ پاسوۆرد</button>
            </div>
            <label class="pl-min"><i class="fas fa-clock" style="color:#0078d4"></i> دوای <input type="number" name="minutes" min="1" max="720" value="<?= (int)PageLock::minutes() ?>"> خولەک بێ بەکارهێنان قفڵ دەبێتەوە</label>
        </div>

        <?php foreach ($sections as $dir => $sec): if (!$sec['pages']) continue; ?>
        <section class="pl-sec" data-sec="<?= $e($dir) ?>">
            <div class="pl-sec-h">
                <span class="si"><i class="fas <?= $sectionIcons[$dir] ?? 'fa-folder' ?>"></i></span>
                <h2><?= $e($sec['name']) ?></h2>
                <span class="cnt"><?= count($sec['pages']) ?> پەڕە · <b data-sec-locked><?= (int)$sec['locked'] ?></b> قفڵکراو</span>
                <label class="all" onclick="event.stopPropagation()"><i class="fas fa-layer-group"></i> هەموو ئەم بەشە:
                    <input type="password" name="section_pw[<?= $e($dir) ?>]" placeholder="یەک پاسوۆرد بۆ هەمووی" autocomplete="new-password"></label>
                <i class="fas fa-chevron-down chev"></i>
            </div>
            <div class="pl-rows">
                <?php foreach ($sec['pages'] as $path => $page): $on = isset($locked[$path]); $kids = count($page['children']) + count($page['json']); ?>
                <div class="pl-row <?= $on ? 'is-on' : '' ?>" data-on="<?= $on ? 1 : 0 ?>" data-q="<?= $e(mb_strtolower(($labels[$path] ?? '') . ' ' . $path)) ?>">
                    <div class="pl-name">
                        <b><?= $e($labels[$path] ?? $path) ?></b>
                        <small><?= $e($path) ?><?= $kids ? ' <span class="kids">+' . $kids . ' (PDF / چاپ / لیست)</span>' : '' ?></small>
                    </div>
                    <div>
                        <?php if ($on): ?>
                        <span class="pl-st on"><i class="fas fa-lock"></i> پاسوۆردی هەیە<?= isset($setAt[$path]) ? ' <small>' . $e(substr($setAt[$path], 0, 10)) . '</small>' : '' ?></span>
                        <?php else: ?>
                        <span class="pl-st off"><i class="fas fa-lock-open"></i> بێ پاسوۆرد</span>
                        <?php endif; ?>
                    </div>
                    <div><input type="password" name="pw[<?= $e($path) ?>]" autocomplete="new-password" placeholder="<?= $on ? 'بۆ گۆڕین بینووسە' : 'پاسوۆرد دابنێ (٤+ پیت)' ?>"></div>
                    <div>
                        <?php if ($on): ?>
                        <label class="pl-rm"><input type="checkbox" name="rm[<?= $e($path) ?>]" value="1"> لابردن</label>
                        <?php else: ?>
                        <span class="pl-rm off"><i class="fas fa-minus"></i></span>
                        <?php endif; ?>
                    </div>
                    <div><a class="pl-open" href="<?= APP_URL ?>/<?= $e($path) ?>" target="_blank" title="کردنەوەی پەڕەکە"><i class="fas fa-external-link-alt"></i></a></div>
                </div>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endforeach; ?>
        <div class="pl-empty" id="plEmpty" hidden>هیچ پەڕەیەک بەم ناوە نییە</div>

        <div class="pl-save">
            <span class="n"><i class="fas fa-pen"></i> گۆڕانکاری: <b id="plDirty">0</b></span>
            <button type="submit" id="plSaveBtn" disabled><i class="fas fa-save"></i> پاشەکەوتکردن</button>
        </div>
    </form>
</div>

<script>
(function () {
    var form = document.getElementById('plForm');
    var rows = Array.prototype.slice.call(document.querySelectorAll('.pl-row'));
    var filter = 'all', q = '';
    function apply() {
        var shown = 0;
        rows.forEach(function (r) {
            var ok = (filter === 'all' || (filter === 'on') === (r.dataset.on === '1')) && (q === '' || r.dataset.q.indexOf(q) !== -1);
            r.classList.toggle('is-hidden', !ok);
            if (ok) shown++;
        });
        document.querySelectorAll('.pl-sec').forEach(function (s) {
            var any = s.querySelectorAll('.pl-row:not(.is-hidden)').length > 0;
            s.style.display = any ? '' : 'none';
        });
        document.getElementById('plEmpty').hidden = shown > 0;
    }
    document.getElementById('plSearch').addEventListener('input', function () { q = this.value.trim().toLowerCase(); apply(); });
    document.getElementById('plFilter').addEventListener('click', function (e) {
        var b = e.target.closest('button[data-f]'); if (!b) return;
        this.querySelectorAll('button').forEach(function (x) { x.classList.remove('on'); });
        b.classList.add('on'); filter = b.dataset.f; apply();
    });
    document.querySelectorAll('.pl-sec-h').forEach(function (h) {
        h.addEventListener('click', function (e) { if (e.target.closest('input')) return; h.parentElement.classList.toggle('is-closed'); });
    });
    // how many rows carry a change; the save button lights up only then
    function dirty() {
        var n = 0;
        rows.forEach(function (r) {
            var pw = r.querySelector('input[type=password]'), rm = r.querySelector('input[type=checkbox]');
            var d = (pw && pw.value !== '') || (rm && rm.checked);
            r.classList.toggle('is-dirty', d);
            if (d) n++;
        });
        document.querySelectorAll('.pl-sec-h input[type=password]').forEach(function (i) { if (i.value !== '') n++; });
        document.getElementById('plDirty').textContent = n;
        document.getElementById('plSaveBtn').disabled = n === 0 && !minutesChanged();
    }
    var minutes = form.querySelector('input[name=minutes]'), minutes0 = minutes.value;
    function minutesChanged() { return minutes.value !== minutes0; }
    form.addEventListener('input', dirty);
    form.addEventListener('change', dirty);
    form.addEventListener('submit', function (e) {
        var short = rows.filter(function (r) { var pw = r.querySelector('input[type=password]'); return pw && pw.value !== '' && pw.value.length < 4; });
        if (short.length) { e.preventDefault(); alert('پاسوۆرد دەبێت لانیکەم ٤ پیت بێت (' + short.length + ' پەڕە)'); }
    });
    dirty();
})();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
