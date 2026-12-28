<?php
/**
 * پوختەی قەرز — the clinic's debts on one page: how much and how old, what came
 * in, who is late, who pays today, who is here today, and whom to remind.
 * The figures are classes/DebtOverview.php's and DebtReminder's.
 */

$pageTitle = 'پوختەی قەرز';
$breadcrumb = [['title' => 'پوختەی قەرز']];

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/classes/Auth.php';
require_once __DIR__ . '/classes/Permission.php';
require_once __DIR__ . '/classes/DebtOverview.php';
require_once __DIR__ . '/classes/DebtReminder.php';

$gate = new Auth();
$gate->requireLogin();
if (!Permission::getInstance()->can('page.debts')) {
    header('Location: ' . APP_URL . '/403.php');
    exit;
}

require_once __DIR__ . '/includes/header.php';

// A restricted doctor sees the debt on their own work, as on debts.php.
$scope = $auth->isRestrictedDoctor() ? (int)$currentUser['id'] : null;
(new Installment())->refreshStale(); // older plans are lined up once with what is really owed
$o = DebtOverview::build($scope);
$reminders = DebtReminder::allowed() ? DebtReminder::due($scope) : null;
$undecided = $canSeeAccounting ? DebtOverview::undecided() : null;

$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$n = fn($v) => number_format((float)$v);
$short = function (float $v): string {
    return $v >= 1e6 ? rtrim(rtrim(number_format($v / 1e6, 1), '0'), '.') . ' ملیۆن' : ($v >= 1e3 ? number_format($v / 1e3) . ' هەزار' : number_format($v));
};
$shown = 8; // rows of a list before «هەمووی»
$patientUrl = APP_URL . '/patients/view.php?id=';
$monthTop = max(1, max($o['collected']['months']));
$c = $o['collected'];

/** The rows of the late and today lists: who, why, how much, and the debt window. */
$debtRows = function (array $lines) use ($e, $n, $patientUrl, $shown) {
    foreach ($lines as $i => $line):
        $a = $line['alert']; ?>
        <div class="dls-row<?= $i >= $shown ? ' more' : '' ?>">
            <div class="who">
                <a href="<?= $patientUrl . $a['id'] ?>"><?= $e($a['name']) ?></a>
                <small><?= $e($a['lines'][0]['text']) ?></small>
                <?php if ($a['phone'] !== ''): ?><small><a href="tel:<?= $e($a['phone']) ?>" style="font-size:12px;font-weight:400;color:inherit"><bdi><?= $e($a['phone']) ?></bdi></a></small><?php endif; ?>
            </div>
            <div class="sum"><?= $n($line['due']) ?><?php if ($a['debt'] - $line['due'] > 0.5): ?><small>لە <?= $n($a['debt']) ?></small><?php endif; ?></div>
            <button type="button" class="dbtn" onclick="openDebtWindow(<?= $a['id'] ?>)">کردنەوە</button>
        </div>
    <?php endforeach;
};
$moreButton = function (int $count) use ($shown) {
    if ($count > $shown): ?>
        <button type="button" class="link" style="padding-top:10px" onclick="this.closest('.dov-card').classList.add('all');this.remove()">هەموو <?= $count ?>ەکە پیشان بدە</button>
    <?php endif;
};
?>
<link rel="stylesheet" href="<?= APP_URL ?>/assets/css/debt-pages.css?v=<?= filemtime(__DIR__ . '/assets/css/debt-pages.css') ?>">

<div class="dov">
    <div class="dov-top">
        <section class="dov-card">
            <div class="dov-head">
                <h3>هەموو قەرزەکە<?= $scope !== null ? '، تەنها ئیشی خۆت' : '' ?></h3>
                <a class="link end" href="<?= APP_URL ?>/debts.php">لیستی قەرزداران</a>
            </div>
            <div class="dov-total"><b class="num"><?= $n($o['total']) ?></b><span>دینار لەسەر <?= $n($o['patients']) ?> نەخۆش</span></div>
            <?php if ($o['total'] > 0): ?>
            <div class="dag-bar" role="group" aria-label="تەمەنی قەرز">
                <?php foreach (DebtAgeing::BUCKETS as $code => [$label, , , $color]):
                    $part = $o['ageing'][$code];
                    if ($part['amount'] <= 0) continue;
                    $share = $part['amount'] / $o['total'] * 100;
                    $tip = $label . ': ' . $n($part['amount']) . ' دینار، ' . round($share, 1) . '%'; ?>
                <a href="<?= APP_URL ?>/debt-ageing.php?bucket=<?= $code ?>" class="<?= in_array($code, ['d30', 'd60'], true) ? 'dark-text' : '' ?><?= $share < 7 ? ' no-label' : '' ?>"
                   style="--c:<?= $color ?>;flex:<?= round($share, 3) ?> 1 0" title="<?= $e($tip) ?>" aria-label="<?= $e($tip) ?>"><?= $share >= 7 ? round($share) . '%' : '' ?></a>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <div class="dag-legend">
                <?php foreach (DebtAgeing::BUCKETS as $code => [$label, , , $color]): ?>
                <a href="<?= APP_URL ?>/debt-ageing.php?bucket=<?= $code ?>">
                    <span class="k"><i style="--c:<?= $color ?>"></i><?= $label ?></span>
                    <b><?= $n($o['ageing'][$code]['amount']) ?></b>
                    <small><?= $n($o['ageing'][$code]['patients']) ?> نەخۆش</small>
                </a>
                <?php endforeach; ?>
            </div>
        </section>

        <section class="dov-card">
            <div class="dov-head"><h3>پارەی وەرگیراو لە قەرز</h3></div>
            <div class="dcl-figs">
                <div><span>ئەمڕۆ</span><b><?= $n($c['today']) ?></b></div>
                <div><span>ئەم مانگە</span><b><?= $n($c['month']) ?></b></div>
                <div><span>مانگی پێشوو تا هەمان ڕۆژ</span><b><?= $n($c['last_so_far']) ?></b></div>
            </div>
            <div class="dcl-plot" role="group" aria-label="پارەی وەرگیراو لە قەرز، شەش مانگی دوایی">
                <?php foreach ($c['months'] as $month => $amount):
                    $tip = str_replace('-', '/', $month) . ': ' . $n($amount) . ' دینار';
                    $label = $amount > 0 && ($month === date('Y-m') || $amount === (float)$monthTop); ?>
                <div class="dcl-col" tabindex="0" style="--h:<?= round($amount / $monthTop * 100, 1) ?>%" data-tip="<?= $e($tip) ?>" aria-label="<?= $e($tip) ?>"><?= $label ? '<em>' . $short($amount) . '</em>' : '' ?><i></i></div>
                <?php endforeach; ?>
            </div>
            <div class="dcl-months"><?php foreach (array_keys($c['months']) as $month): ?><bdi><span class="y"><?= substr($month, 0, 4) ?>/</span><?= substr($month, 5) ?></bdi><?php endforeach; ?></div>
        </section>
    </div>

    <div class="dst">
        <?php foreach (DebtOverview::STATES as $code => [$label, $icon]):
            $state = $o['states'][$code];
            $isDue = in_array($code, ['late', 'today'], true); ?>
        <<?= $isDue ? 'a href="#' . $code . '"' : 'div' ?> class="dov-card <?= $code ?>">
            <span class="t"><i class="fas <?= $icon ?>"></i> <?= $label ?></span>
            <b><?= $n($isDue ? $state['due'] : $state['debt']) ?></b>
            <small><?= $n($state['patients']) ?> نەخۆش<?= $isDue && $state['debt'] - $state['due'] > 0.5 ? '، لە کۆی قەرزی ' . $n($state['debt']) : '' ?></small>
        </<?= $isDue ? 'a' : 'div' ?>>
        <?php endforeach; ?>
    </div>

    <div class="dls">
        <div class="dls-col">
        <section class="dov-card" id="today">
            <div class="dov-head"><h3>ئەمڕۆ دەبێت بیدەن</h3><span class="n"><?= count($o['states']['today']['lines']) ?></span></div>
            <?php $debtRows($o['states']['today']['lines']); ?>
            <?php if (!$o['states']['today']['lines']): ?><div class="dls-empty">ئەمڕۆ کاتی دانەوەی هیچ نەخۆشێک نییە.</div><?php endif; ?>
            <?php $moreButton(count($o['states']['today']['lines'])); ?>
        </section>

        <section class="dov-card" id="late">
            <div class="dov-head"><h3>دواکەوتوون</h3><span class="n"><?= count($o['states']['late']['lines']) ?></span>
                <?php if (DebtReminder::allowed()): ?><a class="link end" href="<?= APP_URL ?>/accountant/debt-collection.php?queue=today">لیستی پەیوەندی ئەمڕۆ</a><?php endif; ?></div>
            <?php $debtRows($o['states']['late']['lines']); ?>
            <?php if (!$o['states']['late']['lines']): ?><div class="dls-empty">هیچ نەخۆشێک لە ڕۆژی دیاریکراوی دوا نەکەوتووە.</div><?php endif; ?>
            <?php $moreButton(count($o['states']['late']['lines'])); ?>
        </section>
        </div>
        <div class="dls-col">
        <section class="dov-card">
            <div class="dov-head"><h3>قەرزدارن و ئەمڕۆ دێن</h3><span class="n"><?= count($o['coming']) ?></span></div>
            <?php foreach ($o['coming'] as $i => $line): $a = $line['alert']; ?>
            <div class="dls-row<?= $i >= $shown ? ' more' : '' ?>">
                <div class="who">
                    <a href="<?= $patientUrl . $a['id'] ?>"><?= $e($a['name']) ?></a>
                    <small><?php if ($line['here']): ?><span class="dls-tag">ئێستا لە کلینیکە</span> <?php endif; ?>
                        <?= $line['time'] !== '' ? 'مەوعید: <bdi>' . $e($line['time']) . '</bdi>' . ($line['doctor'] !== '' ? '، ' . $e($line['doctor']) : '') : '' ?></small>
                    <small><?= $e($a['lines'][0]['text']) ?></small>
                </div>
                <div class="sum"><?= $n($a['debt']) ?></div>
                <button type="button" class="dbtn" onclick="openDebtWindow(<?= $a['id'] ?>)">کردنەوە</button>
            </div>
            <?php endforeach; ?>
            <?php if (!$o['coming']): ?><div class="dls-empty">لە مەوعیدەکانی ئەمڕۆ و ژووری چاوەڕوانیدا هیچ قەرزدارێک نییە.</div><?php endif; ?>
            <?php $moreButton(count($o['coming'])); ?>
        </section>

        <?php if ($reminders !== null): ?>
        <section class="dov-card" id="reminders">
            <div class="dov-head"><h3>بیرخستنەوە بە واتساپ</h3><span class="n"><?= count($reminders) ?></span><span class="end quiet">تا <?= DebtReminder::days() ?> ڕۆژی تر</span></div>
            <?php foreach ($reminders as $i => $r): ?>
            <div class="dls-row<?= $i >= $shown ? ' more' : '' ?><?= $r['sent'] ? ' is-sent' : '' ?>" data-patient="<?= $r['patient_id'] ?>" data-date="<?= $r['date'] ?>">
                <div class="who">
                    <a href="<?= $patientUrl . $r['patient_id'] ?>"><?= $e($r['name']) ?></a>
                    <small><?= $e($r['kind']) ?>: <?= $r['days'] === 0 ? 'ئەمڕۆ' : ($r['days'] === 1 ? 'سبەی' : $r['days'] . ' ڕۆژی تر') ?>، <bdi><?= date('Y/m/d', strtotime($r['date'])) ?></bdi></small>
                    <small class="dls-sent" <?= $r['sent'] ? '' : 'hidden' ?>><span class="txt"><?= $r['sent'] ? 'نێردرا: ' . $e($r['sent']['by']) . '، ' . $r['sent']['at'] : '' ?></span>
                        <button type="button" class="link not-sent">نەنێردرا</button></small>
                </div>
                <div class="sum"><?= $r['amount'] > 0 ? $n($r['amount']) : $n($r['debt']) ?></div>
                <?php if ($r['number'] !== ''): ?>
                <a class="dbtn wa" target="_blank" rel="noopener" href="<?= $e(WhatsApp::link($r['number'], $r['text'])) ?>"><i class="fab fa-whatsapp"></i> ناردن</a>
                <?php else: ?>
                <span class="quiet" style="font-size:12px" title="<?= $e($r['phone']) ?>">ژمارەی مۆبایلی دروستی نییە</span>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
            <?php if (!$reminders): ?><div class="dls-empty">تا <?= DebtReminder::days() ?> ڕۆژی تر کاتی هیچ قیستێک نایەت.</div><?php endif; ?>
            <?php $moreButton(count($reminders)); ?>
        </section>
        <?php endif; ?>
        </div>
    </div>

    <?php if ($undecided && ($undecided['plans'] || $undecided['payments'][0] || $undecided['receipts'][0])): ?>
    <section class="dov-card">
        <div class="dov-head"><h3>هێشتا بڕیاری لەسەر نەدراوە</h3><span class="n">لەم ژمارانەی سەرەوەدا نین</span></div>
        <div class="dun">
            <?php if ($undecided['plans']): ?><span><a class="link" href="<?= APP_URL ?>/installments.php?status=pending"><?= $undecided['plans'] ?> پلانی قیست</a> چاوەڕێی پەسەندکردنن</span><?php endif; ?>
            <?php if ($undecided['payments'][0]): ?><span><a class="link" href="<?= APP_URL ?>/accountant/approval-center.php"><?= (int)$undecided['payments'][0] ?> داواکاری پارەدان</a> (<?= $n($undecided['payments'][1]) ?>) چاوەڕێی پەسەندکردنن، بۆیە لە قەرزەکە کەم نەکراونەتەوە</span><?php endif; ?>
            <?php if ($undecided['receipts'][0]): ?><span><?= (int)$undecided['receipts'][0] ?> وەسڵ (<?= $n($undecided['receipts'][1]) ?>) نەنێردراون یان گەڕێنراونەتەوە، بۆیە هێشتا قەرز نین</span><?php endif; ?>
        </div>
    </section>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/includes/debt_window.php'; ?>
<?php if ($reminders): ?>
<script>
(function () {
    const list = document.getElementById('reminders');
    const post = (row, action) => {
        const body = new FormData();
        body.append('action', action);
        body.append('patient_id', row.dataset.patient);
        body.append('date', row.dataset.date);
        return fetch(<?= json_encode(APP_URL . '/api/debt-reminder.php') ?>, { method: 'POST', body }).then(r => r.json())
            .then(d => { if (!d.success) throw new Error(d.message); return d; })
            .catch(e => { showToast('error', e.message || 'تۆمار نەکرا'); });
    };
    list.addEventListener('click', event => {
        const row = event.target.closest('.dls-row');
        const sent = row && row.querySelector('.dls-sent');
        if (event.target.closest('.wa')) { // the link itself opens WhatsApp
            post(row, 'sent').then(d => {
                if (!d) return;
                sent.querySelector('.txt').textContent = 'نێردرا: ' + d.sent.by + '، ' + d.sent.at;
                sent.hidden = false;
                row.classList.add('is-sent');
            });
        } else if (event.target.closest('.not-sent')) {
            post(row, 'not_sent').then(d => { if (d) { sent.hidden = true; row.classList.remove('is-sent'); } });
        }
    });
})();
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
