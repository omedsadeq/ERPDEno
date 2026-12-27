<?php
/**
 * گرێبەستەکان — every employee's contract on one page, and the actions the
 * profile tab posts here: activate (signed on paper), sign on the screen
 * (one party at a time; JSON back to the signing dialog), take a signature
 * off, renew, end, delete a draft.
 *
 * The cards count what needs attention (ending soon, ended, drafts); the
 * list filters by state and by post (ناونیشانی کار, the ready list of
 * hr/job-titles.php) and searches by name or number; active employees
 * without a contract in force are listed so none is forgotten.
 *
 * hr.contracts.view to read, hr.contracts.manage to act.
 */

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/_contract_ui.php';
hr_require('hr.contracts.view');
$hrNavPage = 'contracts';

$model = new HrContract();
$canManage = hr_can('hr.contracts.manage');

// ── the actions ──
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::require();
    hr_require('hr.contracts.manage');
    $return = (string)($_POST['return'] ?? '');
    $back = strpos($return, APP_URL . '/hr/') === 0 ? $return : APP_URL . '/hr/contracts.php';
    $id = (int)($_POST['id'] ?? 0);
    $c = $model->get($id);
    $party = (int)($_POST['party'] ?? 0);
    // the signing dialog posts with fetch and wants a word back, not a page
    $asJson = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';
    try {
        if (!$c) {
            throw new RuntimeException('گرێبەست نەدۆزرایەوە');
        }
        switch ($_POST['action'] ?? '') {
            case 'activate':
                $model->activate($id, $hrUserId);
                AuditLog::log('hr_contract_activated', 'hr_contracts', $id, ['status' => 'draft'], ['status' => 'active']);
                hr_flash('success', 'گرێبەستی ' . $c['contract_no'] . ' چالاک کرا');
                break;
            case 'renew':
                $newId = $model->renew($id, $hrUserId, $_POST);
                $new = $model->get($newId);
                AuditLog::log('hr_contract_renewed', 'hr_contracts', $newId, ['from' => $c['contract_no']], ['contract_no' => $new['contract_no'], 'start' => $new['start_date'], 'end' => $new['end_date']]);
                hr_flash('success', 'گرێبەستی ' . $c['contract_no'] . ' نوێ کرایەوە: ' . $new['contract_no'] . ' (' . $new['start_date'] . ' بۆ ' . $new['end_date'] . ')');
                break;
            case 'terminate':
                $model->terminate($id, $hrUserId, $_POST['terminated_at'] ?? null, (string)($_POST['reason'] ?? ''));
                AuditLog::log('hr_contract_terminated', 'hr_contracts', $id, ['status' => $c['status']], ['status' => 'terminated', 'at' => $_POST['terminated_at'] ?? null]);
                hr_flash('success', 'گرێبەستی ' . $c['contract_no'] . ' هەڵوەشێنرایەوە');
                break;
            case 'sign':
                $activated = $model->sign($id, $party, (string)($_POST['signature'] ?? ''), $hrUserId);
                AuditLog::log('hr_contract_signed', 'hr_contracts', $id, null, ['party' => $party, 'activated' => $activated]);
                $msg = 'واژووی ' . HrContract::PARTIES[$party][0] . ' بۆ گرێبەستی ' . $c['contract_no'] . ' پاشەکەوت کرا'
                    . ($activated ? ' — هەردوو لا واژوویان کرد و گرێبەستەکە چالاک بوو' : '');
                if ($asJson) {
                    hr_flash('success', $msg);
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode(['ok' => true, 'activated' => $activated, 'message' => $msg], JSON_UNESCAPED_UNICODE);
                    exit;
                }
                hr_flash('success', $msg);
                break;
            case 'unsign':
                $model->unsign($id, $party, $hrUserId);
                AuditLog::log('hr_contract_unsigned', 'hr_contracts', $id, ['party' => $party], null);
                hr_flash('success', 'واژووی ' . (HrContract::PARTIES[$party][0] ?? '') . ' لابرا — دەتوانێت دووبارە واژوو بکات');
                break;
            case 'delete':
                $model->delete($id);
                AuditLog::log('hr_contract_deleted', 'hr_contracts', $id, ['contract_no' => $c['contract_no']], null);
                hr_flash('success', 'ڕەشنووسی ' . $c['contract_no'] . ' سڕایەوە');
                break;
            default:
                throw new RuntimeException('کردارێکی نەناسراو');
        }
    } catch (Throwable $e) {
        $msg = $e instanceof PDOException ? 'هەڵەیەک ڕوویدا' : $e->getMessage();
        if ($asJson) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
            exit;
        }
        hr_flash('error', $msg);
    }
    hr_redirect($back);
}

// ── the list ──
$rows = $model->all();
$today = date('Y-m-d');
$counts = array_fill_keys(array_keys(HrContract::STATES), 0);
foreach ($rows as &$r) {
    $r['_state'] = HrContract::state($r, $today);
    $counts[$r['_state']]++;
}
unset($r);
$filter = (string)($_GET['state'] ?? '');
$q = trim((string)($_GET['q'] ?? ''));
// by post: a title of the list, or «none» for contracts whose post is not on it
$titles = array_column((new HrJobTitle())->all(), null, 'id');
$untitled = count(array_filter($rows, fn($r) => empty($r['job_title_id'])));
$title = (string)($_GET['title'] ?? '');
$title = $title === 'none' || isset($titles[(int)$title]) ? $title : '';
$shown = array_values(array_filter($rows, function ($r) use ($filter, $q, $title, $titles) {
    if ($filter === 'attention' && !in_array($r['_state'], ['expiring', 'expired'], true)) return false;
    if ($filter !== '' && $filter !== 'attention' && $r['_state'] !== $filter) return false;
    if ($title !== '' && ($title === 'none' ? !empty($r['job_title_id']) : (int)$r['job_title_id'] !== (int)$title)) return false;
    if ($q !== '' && mb_stripos($r['employee_name'] . ' ' . $r['contract_no'] . ' ' . $r['position'] . ' ' . ($titles[(int)$r['job_title_id']]['title'] ?? ''), $q) === false) return false;
    return true;
}));
// attention first, then by the end of the term
$order = ['expired' => 0, 'expiring' => 1, 'draft' => 2, 'upcoming' => 3, 'active' => 4, 'renewed' => 5, 'terminated' => 6];
usort($shown, fn($a, $b) => [$order[$a['_state']], $a['end_date']] <=> [$order[$b['_state']], $b['end_date']]);

// active employees with no contract in force
$inForce = [];
foreach ($rows as $r) {
    if (in_array($r['_state'], ['active', 'expiring', 'upcoming', 'draft'], true) || ($r['_state'] === 'renewed' && $r['end_date'] >= $today)) {
        $inForce[(int)$r['employee_id']] = true;
    }
}
$without = array_values(array_filter((new HrAttendance())->employees(['status' => 'active']), fn($e) => !isset($inForce[(int)$e['id']])));

$self = APP_URL . '/hr/contracts.php' . ($_GET ? '?' . http_build_query($_GET) : '');
$pageTitle = 'گرێبەستەکان';
$pageActions = ($canManage ? '<a class="btn btn-secondary" href="' . APP_URL . '/hr/job-titles.php"><i class="fas fa-briefcase"></i> ناونیشانەکانی کار</a>'
    . '<a class="btn btn-secondary" href="' . APP_URL . '/hr/contract-template.php"><i class="fas fa-file-pen"></i> دەقی گرێبەست</a>' : '')
    . '<a class="btn btn-subtle" href="' . APP_URL . '/hr/contract-pdf.php?blank=1" target="_blank"><i class="fas fa-file-pdf"></i> گرێبەستی بەتاڵ</a>';
$customCSS = $hrBaseCss . $gkCss . <<<CSS
.gk-ov-cards{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:10px;margin-bottom:14px}
.gk-ov-card{background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:12px 14px;border-top:4px solid var(--c);text-decoration:none;color:inherit;display:block}
.gk-ov-card:hover{box-shadow:0 6px 18px rgba(15,23,42,.08)}
.gk-ov-card.on{box-shadow:0 0 0 2px var(--c) inset}
.gk-ov-card b{display:block;font-size:24px;color:var(--c);line-height:1.1}
.gk-ov-card span{font-size:12.5px;color:#475569;font-weight:700}
.gk-ov-bar{display:flex;gap:8px;flex-wrap:wrap;align-items:center;background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:10px 12px;margin-bottom:12px}
.gk-ov-bar input{flex:1 1 240px;height:38px;border:1.5px solid #e2e8f0;border-radius:10px;padding:0 12px;font:inherit}
.gk-ov-bar select{height:38px;border:1.5px solid #e2e8f0;border-radius:10px;padding:0 10px;font:inherit;background:#fff;max-width:240px}
.gk-ov-bar select.on{border-color:#1f3864;color:#1f3864;font-weight:700}
.gk-ov-bar .seg{display:inline-flex;background:#eef2f7;border-radius:10px;padding:3px;gap:2px;flex-wrap:wrap}
.gk-ov-bar .seg a{padding:6px 11px;border-radius:8px;font-size:12.5px;font-weight:700;color:#475569;text-decoration:none}
.gk-ov-bar .seg a.on{background:#1f3864;color:#fff}
.gk-ov-emp{display:flex;align-items:center;gap:8px}
.gk-ov-emp a{font-weight:800;color:#1f3864;text-decoration:none}
.gk-ov-emp small{color:#94a3b8}
.gk-without{background:#fffbeb;border:1px solid #fde68a;border-radius:12px;padding:12px 14px;margin-top:14px}
.gk-without h3{margin:0 0 10px;font-size:14px;color:#92400e;display:flex;align-items:center;gap:8px}
.gk-without .list{display:flex;flex-wrap:wrap;gap:8px}
.gk-without .list a{display:inline-flex;align-items:center;gap:6px;background:#fff;border:1px solid #fde68a;border-radius:999px;padding:5px 12px;font-size:12.5px;font-weight:700;color:#92400e;text-decoration:none}
.gk-without .list a:hover{background:#fef3c7}
CSS;
require_once __DIR__ . '/../includes/header.php';
hr_flash_render();
$card = function (string $key, string $label, int $n, string $col) use ($filter) {
    return '<a class="gk-ov-card' . ($filter === $key ? ' on' : '') . '" style="--c:' . $col . '" href="?' . ($filter === $key ? '' : 'state=' . $key) . '"><b>' . $n . '</b><span>' . $label . '</span></a>';
};
?>
<div class="gk-ov-cards">
    <?= $card('active', 'چالاک', $counts['active'], '#15803d') ?>
    <?= $card('expiring', 'نزیکە لە کۆتایی', $counts['expiring'], '#b45309') ?>
    <?= $card('expired', 'بەسەرچووە', $counts['expired'], '#b91c1c') ?>
    <?= $card('draft', 'ڕەشنووس', $counts['draft'], '#64748b') ?>
    <?= $card('renewed', 'نوێکراوەتەوە', $counts['renewed'], '#6d28d9') ?>
    <a class="gk-ov-card" style="--c:#0369a1" href="#without"><b><?= count($without) ?></b><span>کارمەندی بێ گرێبەست</span></a>
</div>

<form class="gk-ov-bar" method="get">
    <input type="search" name="q" value="<?= hr_esc($q) ?>" placeholder="گەڕان بە ناوی کارمەند، ژمارەی گرێبەست یان پۆست…">
    <select name="title" class="<?= $title !== '' ? 'on' : '' ?>" onchange="this.form.submit()" aria-label="فلتەر بە ناونیشانی کار">
        <option value="">هەموو ناونیشانەکان</option>
        <?php foreach ($titles as $t): if (!(int)$t['is_active'] && !(int)$t['used']) continue; ?>
        <option value="<?= (int)$t['id'] ?>" <?= $title === (string)$t['id'] ? 'selected' : '' ?>><?= hr_esc($t['title']) ?> (<?= (int)$t['used'] ?>)</option>
        <?php endforeach; ?>
        <?php if ($untitled): ?><option value="none" <?= $title === 'none' ? 'selected' : '' ?>>بێ ناونیشانی لیست (<?= $untitled ?>)</option><?php endif; ?>
    </select>
    <?php if ($filter !== ''): ?><input type="hidden" name="state" value="<?= hr_esc($filter) ?>"><?php endif; ?>
    <div class="seg">
        <?php foreach (['' => 'هەموو', 'attention' => 'پێویستی بە سەرنجە', 'active' => 'چالاک', 'expiring' => 'نزیکە لە کۆتایی', 'expired' => 'بەسەرچووە', 'draft' => 'ڕەشنووس', 'renewed' => 'نوێکراوەتەوە', 'terminated' => 'هەڵوەشێنراوە'] as $k => $l): ?>
        <a class="<?= $filter === $k ? 'on' : '' ?>" href="?<?= hr_esc(http_build_query(array_filter(['state' => $k, 'title' => $title, 'q' => $q]))) ?>"><?= $l ?></a>
        <?php endforeach; ?>
    </div>
</form>

<div class="hr-table-wrap">
    <?php if (!$shown): ?>
    <div class="hr-empty"><i class="fas fa-file-signature" style="font-size:26px;opacity:.5"></i><br><?= $rows ? 'هیچ گرێبەستێک بەم پاڵاوتنە نییە' : 'هێشتا هیچ گرێبەستێک نەنووسراوە — لە پڕۆفایلی کارمەندێک «گرێبەستی نوێ» دابگرە' ?></div>
    <?php else: ?>
    <table class="hr-table">
        <thead><tr><th>ژمارە</th><th>کارمەند</th><th>ناونیشانی کار</th><th>ماوە</th><th>دۆخ</th><th>واژوو</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($shown as $r): ?>
            <tr>
                <td class="num"><?= hr_esc($r['contract_no']) ?></td>
                <td><div class="gk-ov-emp"><a href="<?= APP_URL ?>/hr/employee.php?id=<?= (int)$r['employee_id'] ?>#contracts"><?= hr_esc($r['employee_name']) ?></a><?= $r['employee_status'] === 'inactive' ? '<small>(ناچالاک)</small>' : '' ?></div></td>
                <td><?= hr_esc($r['position'] ?: '—') ?></td>
                <td style="white-space:nowrap"><?= gk_term($r) ?></td>
                <td><?= gk_state_chip($r) ?></td>
                <td><?= gk_sig_marks($r) ?></td>
                <td><?= gk_actions($r, $canManage, $self, true) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php endif; ?>
</div>

<?php if ($without): ?>
<div class="gk-without" id="without">
    <h3><i class="fas fa-user-clock"></i> کارمەندانی چالاک کە گرێبەستیان نییە (<?= count($without) ?>)</h3>
    <div class="list">
        <?php foreach ($without as $e): ?>
        <a href="<?= $canManage ? APP_URL . '/hr/contract-edit.php?employee_id=' . (int)$e['id'] : APP_URL . '/hr/employee.php?id=' . (int)$e['id'] . '#contracts' ?>">
            <i class="fas <?= $canManage ? 'fa-plus' : 'fa-user' ?>"></i> <?= hr_esc($e['full_name']) ?>
        </a>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<?php gk_dialogs($self); ?>
<?php require_once __DIR__ . '/../includes/footer.php';
