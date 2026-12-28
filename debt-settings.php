<?php
/**
 * ڕێکخستنی قەرز — the words the clinic says to a patient about instalments: the
 * WhatsApp reminder (classes/DebtReminder.php) and the points of the contract
 * (classes/InstallmentContract.php). Admin only.
 */

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/classes/Auth.php';
require_once __DIR__ . '/classes/AuditLog.php';
require_once __DIR__ . '/classes/DebtReminder.php';
require_once __DIR__ . '/classes/InstallmentContract.php';

$gate = new Auth();
$gate->requireLogin();
if (!$gate->isAdmin()) {
    header('Location: ' . APP_URL . '/403.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::require();
    $was = ['days' => DebtReminder::days(), 'text' => DebtReminder::text(), 'clauses' => InstallmentContract::clauses()];
    if (($_POST['action'] ?? '') === 'reminder') {
        Settings::set(DebtReminder::DAYS_KEY, (string)max(1, min(DebtReminder::MAX_DAYS, (int)($_POST['days'] ?? DebtReminder::DEFAULT_DAYS))),
            'number', 'بیرخستنەوەی قیست: چەند ڕۆژ پێشتر');
        // left empty = the wording the system came with
        Settings::set(DebtReminder::TEXT_KEY, mb_substr(trim(str_replace("\r\n", "\n", (string)($_POST['text'] ?? ''))), 0, 1000), 'text', 'بیرخستنەوەی قیست: دەقی نامەی واتساپ');
    } elseif (($_POST['action'] ?? '') === 'contract') {
        $lines = InstallmentContract::lines(mb_substr((string)($_POST['clauses'] ?? ''), 0, 6000));
        Settings::set(InstallmentContract::CLAUSES_KEY, implode("\n", $lines), 'text', 'گرێبەستی قیست: خاڵەکان');
    }
    $now = ['days' => DebtReminder::days(), 'text' => DebtReminder::text(), 'clauses' => InstallmentContract::clauses()];
    if ($now !== $was) {
        AuditLog::log('debt_settings_changed', 'settings', 0, $was, $now, (int)$gate->getCurrentUser()['id']);
    }
    header('Location: ' . APP_URL . '/debt-settings.php?saved=1');
    exit;
}

$pageTitle = 'ڕێکخستنی قەرز';
$breadcrumb = [['title' => 'پوختەی قەرز', 'url' => APP_URL . '/debt-overview.php'], ['title' => 'ڕێکخستن']];
require_once __DIR__ . '/includes/header.php';

$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$sample = ['name' => 'ئازاد ئەحمەد', 'what' => 'کاتی قیستی ژمارە 3', 'amount' => 150000, 'debt' => 600000, 'date' => date('Y-m-d', strtotime('+' . DebtReminder::days() . ' days'))];
$with = []; // the sample's words, for the preview while typing
foreach (array_keys(DebtReminder::TOKENS) as $token) {
    $with[$token] = DebtReminder::message($sample, $token);
}
?>
<link rel="stylesheet" href="<?= APP_URL ?>/assets/css/debt-pages.css?v=<?= filemtime(__DIR__ . '/assets/css/debt-pages.css') ?>">

<div class="dov">
    <?php if (isset($_GET['saved'])): ?><div class="alert alert-success" style="margin-bottom:14px"><i class="fas fa-check-circle"></i> پاشەکەوت کرا</div><?php endif; ?>
    <div class="dse">
        <form class="dov-card" method="post">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="reminder">
            <div class="dov-head"><h3>نامەی بیرخستنەوە بە واتساپ</h3></div>
            <label for="dseDays">چەند ڕۆژ پێش کاتی دانەوە</label>
            <input type="number" id="dseDays" name="days" min="1" max="<?= DebtReminder::MAX_DAYS ?>" value="<?= DebtReminder::days() ?>" style="margin-bottom:14px">
            <label for="dseText">دەقی نامەکە</label>
            <textarea id="dseText" name="text" rows="8" maxlength="1000"><?= $e(DebtReminder::text()) ?></textarea>
            <div class="dse-tokens" data-for="dseText">
                <?php foreach (DebtReminder::TOKENS as $token => $means): ?><button type="button" title="<?= $e($means) ?>"><?= $token ?></button><?php endforeach; ?>
            </div>
            <label>نەخۆش ئەمە دەبینێت</label>
            <div class="dse-bubble" id="dseBubble" style="margin-top:0"></div>
            <div class="dse-foot">
                <button type="submit" class="dbtn main">پاشەکەوتکردن</button>
                <button type="button" class="dbtn" data-default="dseText">دەقی سەرەتایی</button>
            </div>
        </form>

        <form class="dov-card" method="post">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="contract">
            <div class="dov-head"><h3>خاڵەکانی گرێبەستی قیست</h3><a class="link end" target="_blank" href="<?= APP_URL ?>/cases/installment-contract.php?sample=1">نموونەی گرێبەست</a></div>
            <label for="dseClauses">هەر دێڕێک خاڵێکە. ژمارەکان خۆی دایدەنێت.</label>
            <textarea id="dseClauses" name="clauses" rows="13" maxlength="6000"><?= $e(implode("\n", InstallmentContract::clauses())) ?></textarea>
            <div class="dse-tokens" data-for="dseClauses">
                <?php foreach (InstallmentContract::TOKENS as $token => $means): ?><button type="button" title="<?= $e($means) ?>"><?= $token ?></button><?php endforeach; ?>
            </div>
            <div class="dse-foot">
                <button type="submit" class="dbtn main">پاشەکەوتکردن</button>
                <button type="button" class="dbtn" data-default="dseClauses">خاڵە سەرەتاییەکان</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    const defaults = <?= json_encode(['dseText' => DebtReminder::DEFAULT_TEXT, 'dseClauses' => implode("\n", InstallmentContract::DEFAULT_CLAUSES)], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
    const words = <?= json_encode($with, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
    const text = document.getElementById('dseText');
    const show = () => {
        let message = text.value.trim() || defaults.dseText;
        for (const token in words) message = message.split(token).join(words[token]);
        document.getElementById('dseBubble').textContent = message;
    };
    text.addEventListener('input', show);
    show();
    document.querySelectorAll('.dse-tokens').forEach(box => box.addEventListener('click', event => {
        const button = event.target.closest('button');
        if (!button) return;
        const field = document.getElementById(box.dataset.for);
        field.setRangeText(button.textContent, field.selectionStart, field.selectionEnd, 'end');
        field.focus();
        show();
    }));
    document.querySelectorAll('[data-default]').forEach(button => button.addEventListener('click', () => {
        document.getElementById(button.dataset.default).value = defaults[button.dataset.default];
        show();
    }));
})();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
