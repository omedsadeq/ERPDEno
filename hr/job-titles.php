<?php
/**
 * ناونیشانەکانی کار — the ready list a contract's post is picked from
 * (classes/HrJobTitle.php): add, rename, switch off, delete one not used yet.
 * Each shows how many contracts carry it, a link to them.
 *
 * The contract form's «+» adds here too (fetch: JSON back).
 *
 * hr.contracts.manage.
 */

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../classes/HrJobTitle.php';
hr_require('hr.contracts.manage');
$hrNavPage = 'contracts';

$model = new HrJobTitle();
$self = APP_URL . '/hr/job-titles.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::require();
    $asJson = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';
    $id = (int)($_POST['id'] ?? 0);
    $old = $id ? $model->get($id) : null;
    $reply = ['ok' => true];
    try {
        switch ($_POST['action'] ?? '') {
            case 'save':
                $id = $model->save($id ?: null, (string)($_POST['title'] ?? ''));
                $new = $model->get($id);
                AuditLog::log('hr_job_title_save', 'hr_job_titles', $id, $old ? ['title' => $old['title']] : null, ['title' => $new['title']]);
                $reply['title'] = $new['title'];
                $message = 'ناونیشانی «' . $new['title'] . '» پاشەکەوت کرا'
                    . ($old && $old['title'] !== $new['title'] ? ' — گرێبەستە نووسراوەکان دەقی خۆیان دەهێڵنەوە' : '');
                break;
            case 'active':
                $on = !empty($_POST['on']);
                $model->setActive($id, $on);
                AuditLog::log('hr_job_title_active', 'hr_job_titles', $id, ['is_active' => (int)$old['is_active']], ['is_active' => (int)$on]);
                $message = 'ناونیشانی «' . $old['title'] . '» ' . ($on ? 'چالاک کرا' : 'ناچالاک کرا — بۆ گرێبەستی نوێ پیشان نادرێت');
                break;
            case 'delete':
                $model->delete($id);
                AuditLog::log('hr_job_title_delete', 'hr_job_titles', $id, ['title' => $old['title']], null);
                $message = 'ناونیشانی «' . $old['title'] . '» سڕایەوە';
                break;
            default:
                throw new InvalidArgumentException('کردارێکی نەناسراو');
        }
        if (!$asJson) {
            hr_flash('success', $message);
        }
    } catch (InvalidArgumentException $e) {
        $reply = ['ok' => false, 'error' => $e->getMessage()];
        if (!$asJson) {
            hr_flash('error', $e->getMessage());
        }
    }
    if ($asJson) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($reply, JSON_UNESCAPED_UNICODE);
        exit;
    }
    hr_redirect($self);
}

$titles = $model->all();
$pageTitle = 'ناونیشانەکانی کار';
$pageActions = '<a class="btn btn-subtle" href="' . APP_URL . '/hr/contracts.php"><i class="fas fa-arrow-right"></i> گرێبەستەکان</a>';
$customCSS = $hrBaseCss . <<<CSS
.jt-wrap{max-width:820px}
.jt-add{display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap;padding:14px 16px;border-bottom:1px solid #e5e7eb}
.jt-add .form-group{flex:1 1 260px;margin:0}
.jt-name{display:flex;gap:6px;align-items:center}
.jt-name .form-control{min-width:180px}
.jt-acts{display:flex;gap:6px;justify-content:flex-end}
.jt-acts form{margin:0}
CSS;
require_once __DIR__ . '/../includes/header.php';
hr_flash_render();
?>
<div class="jt-wrap">
<div class="alert alert-info" style="margin-bottom:14px">
    <i class="fas fa-circle-info alert-icon"></i>
    <div>ئەم ناونیشانانە لە کاتی نووسینی گرێبەستدا هەڵدەبژێردرێن و دەچنە ناو خاڵی ١. گۆڕینی ناوێک لێرە گرێبەستە نووسراوەکان ناگۆڕێت.</div>
</div>
<div class="panel">
    <div class="panel-header"><h3 class="panel-title" style="margin:0"><i class="fas fa-briefcase"></i> ناونیشانەکانی کار</h3></div>
    <div class="panel-body" style="padding:0">
        <form method="POST" class="jt-add" autocomplete="off">
            <?= Csrf::field() ?>
            <input type="hidden" name="action" value="save">
            <div class="form-group"><label class="form-label" for="jtNew">ناونیشانی نوێ</label><input type="text" id="jtNew" name="title" class="form-control" required maxlength="<?= HrJobTitle::MAX ?>" placeholder="نموونە: پەرستار"></div>
            <button type="submit" class="btn btn-primary"><i class="fas fa-plus"></i> زیادکردن</button>
        </form>
        <table class="hr-table">
            <thead><tr><th>ناونیشان</th><th>گرێبەست</th><th>دۆخ</th><th></th></tr></thead>
            <tbody>
            <?php if (!$titles): ?><tr><td colspan="4" class="hr-empty">هێشتا هیچ ناونیشانێک نییە</td></tr><?php endif; ?>
            <?php foreach ($titles as $t): $on = (bool)(int)$t['is_active']; $used = (int)$t['used']; ?>
                <tr class="<?= $on ? '' : 'is-off' ?>">
                    <td>
                        <form method="POST" class="jt-name" autocomplete="off">
                            <?= Csrf::field() ?>
                            <input type="hidden" name="action" value="save">
                            <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                            <input type="text" name="title" class="form-control" required maxlength="<?= HrJobTitle::MAX ?>" value="<?= hr_esc($t['title']) ?>" aria-label="ناوی ناونیشان">
                            <button type="submit" class="btn btn-sm btn-secondary" title="پاشەکەوتکردنی ناو"><i class="fas fa-floppy-disk"></i></button>
                        </form>
                    </td>
                    <td class="num"><?= $used ? '<a href="' . APP_URL . '/hr/contracts.php?title=' . (int)$t['id'] . '">' . $used . '</a>' : '0' ?></td>
                    <td><?= $on ? '<span class="hr-badge in">چالاک</span>' : '<span class="hr-badge off">ناچالاک</span>' ?></td>
                    <td><div class="jt-acts">
                        <form method="POST">
                            <?= Csrf::field() ?>
                            <input type="hidden" name="action" value="active">
                            <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                            <input type="hidden" name="on" value="<?= $on ? '' : '1' ?>">
                            <button type="submit" class="btn btn-sm btn-secondary" title="<?= $on ? 'ناچالاککردن' : 'چالاککردن' ?>"><i class="fas <?= $on ? 'fa-toggle-on' : 'fa-toggle-off' ?>"></i></button>
                        </form>
                        <?php if (!$used): ?>
                        <form method="POST" onsubmit="return confirm('ئەم ناونیشانە بسڕدرێتەوە؟')">
                            <?= Csrf::field() ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-danger" title="سڕینەوە"><i class="fas fa-trash"></i></button>
                        </form>
                        <?php endif; ?>
                    </div></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
</div>
<?php require_once __DIR__ . '/../includes/footer.php';
