<?php
/**
 * The X-ray pages' own money windows — پەسەندکردن، داشکاندن و هەڵوەشاندنەوە
 *
 * Shared by xray/index.php (a button on each row) and xray/view.php. What a
 * person sees follows the switches in «ڕێکخستنەکان ← ئێکسڕەی»; what they may
 * really do is decided again by api/xray-actions.php.
 */
require_once __DIR__ . '/../classes/Auth.php';
require_once __DIR__ . '/../classes/Settings.php';
require_once __DIR__ . '/../classes/XrayManager.php';

/**
 * What this user is offered on the X-ray pages. The accountant is not offered
 * anything here (they work in the Approval Center), and the admin sees the
 * same buttons as the department, once the department has them.
 */
function xray_money_rights(Auth $auth): array
{
    $here = $auth->isXrayDepartment() || $auth->isAdmin();
    $settle = $here && Settings::getBool(Settings::XRAY_STAFF_SETTLE);
    return [
        'settle'   => $settle,
        // on its own only where approving stays with the accountant
        'discount' => $here && !$settle && Settings::getBool(Settings::XRAY_DISCOUNT_STAFF_ONLY),
        'remove'   => $here && Settings::getBool(Settings::XRAY_STAFF_REMOVE),
    ];
}

/** The figures the windows start from, as a data-xr attribute. $collected: XrayManager::collectedOnDebts(). */
function xray_money_data(array $r, array $collected): string
{
    global $XRAY_TYPES;
    $amount = (float)$r['amount'];
    $discount = (float)($r['discount_amount'] ?? 0);
    $final = round((float)($r['final_amount'] ?: max(0, $amount - $discount)), 2);
    $onDebt = $collected[(int)$r['id']] ?? null;
    $unsettled = in_array($r['request_status'], XrayManager::UNSETTLED, true);
    $data = [
        'id'       => (int)$r['id'],
        'number'   => (string)$r['request_number'],
        'patient'  => (string)($r['patient_name'] ?? ''),
        'type'     => (string)($XRAY_TYPES[$r['xray_type']] ?? $r['xray_type']),
        'amount'   => $amount,
        'discount' => $discount,
        'reason'   => (string)($r['discount_reason'] ?? ''),
        'debt'     => ($r['payment_type'] ?? '') === 'debt',
        // cash already taken on a request that was sent back
        'before'   => $onDebt ?? 0,
        'paid_at'  => !empty($r['paid_at']) ? date('Y-m-d\TH:i', strtotime($r['paid_at'])) : '',
        'returned' => $r['request_status'] === 'returned_to_accountant' ? (string)($r['return_reason'] ?? '') : '',
        // what سڕینەوە would take back
        'booked'   => $onDebt ?? (!$unsettled && $r['payment_status'] === 'paid' ? $final : 0),
        'owes'     => in_array($r['payment_status'], XrayManager::DEBT_STATUSES, true) ? max(0, $final - ($onDebt ?? 0)) : 0,
        'done'     => in_array($r['request_status'], ['in_xray', 'in_progress', 'completed'], true),
    ];
    return 'data-xr="' . htmlspecialchars(json_encode($data, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') . '"';
}

/** The two windows and their script; call once, near the end of the page. */
function xray_money_dialogs(array $rights): void
{
    if (!$rights['settle'] && !$rights['discount'] && !$rights['remove']) {
        return;
    }
    $settle = $rights['settle'];
    ?>
<style>
.xm-who { display:flex; flex-wrap:wrap; gap:4px 12px; align-items:baseline; margin-bottom:12px; font-size:13px; color:#5c6b7a; }
.xm-who b { font-size:15px; color:#1f2c38; }
.xm-back { margin-bottom:12px; padding:8px 12px; border-radius:8px; background:#fde7e9; color:#a80000; font-size:12.5px; }
.xm-quick { display:flex; gap:8px; margin-bottom:12px; }
.xm-quick button { flex:1; padding:9px 10px; border:1.5px solid #d6dde4; border-radius:9px; background:#fff; font:inherit; font-size:13px; font-weight:700; color:#455a64; cursor:pointer; }
.xm-quick button.on.is-cash { border-color:#107c10; background:#e9f6e9; color:#0b5a0b; }
.xm-quick button.on.is-debt { border-color:#c62828; background:#fdecec; color:#a31515; }
.xm-grid { display:grid; grid-template-columns:1fr 1fr; gap:10px 12px; }
.xm-grid .wide { grid-column:1 / -1; }
.xm-grid label { display:block; margin-bottom:4px; font-size:12px; font-weight:700; color:#546e7a; }
.xm-grid input, .xm-grid textarea, .xm-why { width:100%; }
.xm-grid input[readonly] { background:#f3f5f8; font-weight:700; color:#243447; }
.xm-grid small { display:block; margin-top:4px; font-size:11.5px; color:#78909c; }
.xm-hint { margin-top:12px; padding:9px 12px; border-radius:8px; font-size:13px; font-weight:700; background:#eef3f7; color:#37474f; }
.xm-hint.is-cash { background:#e9f6e9; color:#0b5a0b; }
.xm-hint.is-debt { background:#fdecec; color:#a31515; }
.xm-hint.is-part { background:#fff4e0; color:#8a4b00; }
.xm-err { margin-top:10px; padding:8px 12px; border-radius:8px; background:#fde7e9; color:#a80000; font-size:12.5px; font-weight:600; }
.xm-err[hidden], .xm-back[hidden], .xm-grid [hidden] { display:none !important; }
.xm-says { margin:0 0 12px; padding:10px 28px 10px 12px; border-radius:8px; background:#fff8e6; color:#6b4a00; font-size:12.5px; line-height:1.9; }
/* the buttons stay in sight on a phone: the body scrolls, not the window */
@media (max-width:768px) {
    #xmSettle .dialog-body, #xmRemove .dialog-body { max-height:calc(100svh - 200px); overflow:auto; }
    .xm-foot { flex-direction:row; flex-wrap:wrap; }
    .xm-foot .btn { width:auto; flex:1 1 auto; justify-content:center; }
}
</style>

<?php if ($settle || $rights['discount']): ?>
<div class="dialog-overlay" id="xmSettle">
    <div class="dialog" role="dialog" aria-modal="true" aria-labelledby="xmSettleTitle">
        <div class="dialog-header">
            <h4 class="dialog-title" id="xmSettleTitle"><i class="fas fa-<?= $settle ? 'cash-register' : 'percentage' ?>" style="color:#107c10;"></i> <?= $settle ? 'پەسەندکردنی پارەی ئێکسڕەی' : 'داشکاندنی ئێکسڕەی' ?></h4>
            <button type="button" class="dialog-close" data-xm-close aria-label="داخستن"><i class="fas fa-times"></i></button>
        </div>
        <form id="xmSettleForm">
            <div class="dialog-body">
                <div class="xm-who"><b data-xm="patient"></b><span data-xm="type"></span><span dir="ltr" data-xm="number"></span></div>
                <div class="xm-back" data-xm="returned" hidden></div>
                <?php if ($settle): ?>
                <div class="xm-quick">
                    <button type="button" class="is-cash" data-xm-all="cash"><i class="fas fa-money-bill-wave"></i> هەمووی وەرگیراوە</button>
                    <button type="button" class="is-debt" data-xm-all="debt"><i class="fas fa-hand-holding-usd"></i> قەرزە</button>
                </div>
                <?php endif; ?>
                <div class="xm-grid">
                    <div><label for="xmAmount">نرخ</label><input type="number" id="xmAmount" class="form-control" readonly tabindex="-1"></div>
                    <div><label for="xmDiscount">داشکاندن</label><input type="number" id="xmDiscount" class="form-control" min="0" step="500" placeholder="0"></div>
                    <div class="wide" id="xmReasonBox" hidden><label for="xmReason">هۆکاری داشکاندن (ئارەزوومەندانە)</label><input type="text" id="xmReason" class="form-control" maxlength="255"></div>
                    <?php if ($settle): ?>
                    <div><label for="xmReceived">بڕی وەرگیراو</label><input type="number" id="xmReceived" class="form-control" min="0" step="500"></div>
                    <div><label for="xmLeft">ماوە</label><input type="number" id="xmLeft" class="form-control" readonly tabindex="-1"></div>
                    <div class="wide"><label for="xmPaidAt">ڕێکەوت و کاتی پارەدان</label><input type="datetime-local" id="xmPaidAt" class="form-control">
                        <small>ئەگەر نەخۆش ڕۆژێکی پێشوو پارەی داوە، ئەو ڕۆژە دابنێ؛ پارەکە دەچێتە سەر ئەو ڕۆژە.</small></div>
                    <div class="wide"><label for="xmNote">تێبینی (ئارەزوومەندانە)</label><textarea id="xmNote" class="form-control" rows="2"></textarea></div>
                    <?php endif; ?>
                </div>
                <div class="xm-hint" id="xmHint" aria-live="polite"></div>
                <div class="xm-err" id="xmSettleErr" role="alert" hidden></div>
            </div>
            <div class="dialog-footer xm-foot">
                <button type="button" class="btn btn-secondary" data-xm-close>داخستن</button>
                <?php if ($settle): ?>
                <button type="submit" class="btn btn-secondary" value="print"><i class="fas fa-print"></i> پەسەندکردن و چاپ</button>
                <button type="submit" class="btn btn-success" value="save"><i class="fas fa-check"></i> پەسەندکردن</button>
                <?php else: ?>
                <button type="submit" class="btn btn-success" value="save"><i class="fas fa-check"></i> پاشەکەوتکردنی داشکاندن</button>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if ($rights['remove']): ?>
<div class="dialog-overlay" id="xmRemove">
    <div class="dialog" role="dialog" aria-modal="true" aria-labelledby="xmRemoveTitle">
        <div class="dialog-header">
            <h4 class="dialog-title" id="xmRemoveTitle" style="color:#c62828;"><i class="fas fa-ban"></i> هەڵوەشاندنەوەی وەسڵی ئێکسڕەی</h4>
            <button type="button" class="dialog-close" data-xm-close aria-label="داخستن"><i class="fas fa-times"></i></button>
        </div>
        <form id="xmRemoveForm">
            <div class="dialog-body">
                <div class="xm-who"><b data-xm="patient"></b><span data-xm="type"></span><span dir="ltr" data-xm="number"></span></div>
                <ul class="xm-says" id="xmSays"></ul>
                <label for="xmWhy" class="form-label required">هۆکار</label>
                <textarea id="xmWhy" class="form-control xm-why" rows="3" required placeholder="بۆ نموونە: دووبارە تۆمارکرابوو، نەخۆش پاشگەز بووەوە..."></textarea>
                <div class="xm-err" id="xmRemoveErr" role="alert" hidden></div>
            </div>
            <div class="dialog-footer xm-foot">
                <button type="button" class="btn btn-secondary" data-xm-close>داخستن</button>
                <button type="submit" class="btn btn-danger"><i class="fas fa-ban"></i> هەڵیبوەشێنەوە</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script>
(function () {
    const API = <?= json_encode(APP_URL . '/api/xray-actions.php') ?>;
    const RECEIPT = <?= json_encode(APP_URL . '/xray/receipt.php') ?>;
    const SETTLE = <?= $settle ? 'true' : 'false' ?>;
    const $ = (id) => document.getElementById(id);
    const nf = (n) => Number(n || 0).toLocaleString('en-US');
    const num = (id) => Math.max(0, parseFloat($(id).value) || 0);
    let row = null, opener = null, busy = false;

    function open(dialog, button) {
        row = JSON.parse(button.dataset.xr);
        opener = button;
        dialog.querySelectorAll('[data-xm]').forEach((el) => { el.textContent = row[el.dataset.xm] || ''; });
        const err = dialog.querySelector('.xm-err');
        err.hidden = true;
        dialog.classList.add('open');
    }
    function close() {
        document.querySelectorAll('#xmSettle.open, #xmRemove.open').forEach((d) => d.classList.remove('open'));
        if (opener) opener.focus();
    }
    async function send(fields, errBox, form) {
        if (busy) return false;
        busy = true;
        form.querySelectorAll('[type=submit]').forEach((b) => { b.disabled = true; });
        let answer;
        try {
            answer = await (await fetch(API, {method: 'POST', body: new URLSearchParams(fields)})).json();
        } catch (e) {
            answer = {ok: false, error: 'پەیوەندی نییە — دووبارە هەوڵبدەرەوە'};
        }
        if (answer.ok) return true;
        busy = false;
        form.querySelectorAll('[type=submit]').forEach((b) => { b.disabled = false; });
        errBox.textContent = (answer.error || 'کردارەکە سەرنەکەوت') + (answer.stale ? ' — پەڕەکە نوێ بکەرەوە' : '');
        errBox.hidden = false;
        return false;
    }

    const settleBox = $('xmSettle');
    if (settleBox) {
        const now = () => new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 16);
        const net = () => Math.max(0, num('xmAmount') - num('xmDiscount'));
        // «وەرگیراو» decides everything: ماوە, the pressed button and the
        // sentence are read from it, as the server reads it too.
        let all = 'cash'; // which button the figure follows, until it is typed
        const sync = () => {
            if (num('xmDiscount') > num('xmAmount')) $('xmDiscount').value = num('xmAmount');
            $('xmReasonBox').hidden = num('xmDiscount') <= 0;
            const hint = $('xmHint'), n = net();
            hint.className = 'xm-hint';
            if (!SETTLE) { hint.textContent = 'کۆی داواکراو: ' + nf(n); return; }
            if (all === 'cash') $('xmReceived').value = n;
            if (all === 'debt') $('xmReceived').value = Math.min(n, row.before);
            if (num('xmReceived') > n) $('xmReceived').value = n;
            const got = num('xmReceived'), left = Math.round((n - got) * 100) / 100;
            $('xmLeft').value = left;
            settleBox.querySelector('[data-xm-all=cash]').classList.toggle('on', n > 0 && left <= 0);
            settleBox.querySelector('[data-xm-all=debt]').classList.toggle('on', left > 0 && got <= row.before);
            const said = row.before > 0 ? 'پێشتر ' + nf(row.before) + ' وەرگیراوە. ' : '';
            if (n <= 0) { hint.textContent = 'بێ بەرامبەر — هیچ پارەیەک وەرناگیرێت'; }
            else if (left <= 0) { hint.classList.add('is-cash'); hint.textContent = said + nf(got) + ' نەقد دەچێتە سندوقی ئێکسڕەی'; }
            else if (got <= 0) { hint.classList.add('is-debt'); hint.textContent = nf(left) + ' دەبێتە قەرز لەسەر نەخۆش'; }
            else { hint.classList.add('is-part'); hint.textContent = said + 'وەرگیراو: ' + nf(got) + ' — ' + nf(left) + ' دەبێتە قەرز لەسەر نەخۆش'; }
        };
        window.xraySettle = (button) => {
            open(settleBox, button);
            const back = settleBox.querySelector('.xm-back');
            back.hidden = !row.returned;
            if (row.returned) back.textContent = 'گەڕێندرابووەوە: ' + row.returned;
            $('xmAmount').value = row.amount;
            $('xmDiscount').value = row.discount || '';
            $('xmReason').value = row.reason;
            all = row.debt ? 'debt' : 'cash';
            if (SETTLE) {
                $('xmPaidAt').max = now();
                $('xmPaidAt').value = row.paid_at || now();
                $('xmNote').value = '';
            }
            sync();
            (SETTLE ? $('xmReceived') : $('xmDiscount')).focus();
        };
        $('xmDiscount').addEventListener('input', sync);
        if (SETTLE) {
            $('xmReceived').addEventListener('input', () => { all = ''; sync(); });
            settleBox.querySelectorAll('[data-xm-all]').forEach((b) => b.addEventListener('click', () => { all = b.dataset.xmAll; sync(); }));
        }
        $('xmSettleForm').addEventListener('submit', async (ev) => {
            ev.preventDefault();
            if (busy) return;
            const fields = {id: row.id, discount_amount: num('xmDiscount'), discount_reason: $('xmReason').value.trim()};
            if (SETTLE) {
                Object.assign(fields, {
                    action: 'settle', received_amount: num('xmReceived'), paid_at: $('xmPaidAt').value, note: $('xmNote').value.trim(),
                    decision: num('xmLeft') > 0 ? 'approve_debt' : 'approve_payment',
                });
            } else {
                fields.action = 'discount';
            }
            // the window for the sheet has to open with the click itself, or the browser blocks it
            const sheet = ev.submitter && ev.submitter.value === 'print' ? window.open('', '_blank') : null;
            if (await send(fields, $('xmSettleErr'), ev.target)) {
                if (sheet) sheet.location = RECEIPT + '?id=' + row.id + '&copies=2&autoprint=1';
                location.reload();
            } else if (sheet) {
                sheet.close();
            }
        });
    }

    const removeBox = $('xmRemove');
    if (removeBox) {
        window.xrayRemove = (button) => {
            open(removeBox, button);
            const lines = ['وەسڵەکە لە سیستەم ون نابێت: دەبێتە «هەڵوەشاوە» و هۆکارەکەی لەگەڵیدا دەمێنێتەوە.'];
            if (row.booked > 0) lines.unshift(nf(row.booked) + ' کە وەرگیراوە لە سندوقی ئێکسڕەی دەردەچێت — پارەکە بدەرەوە بە نەخۆش.');
            if (row.owes > 0) lines.unshift(nf(row.owes) + ' قەرزی ئەم ئێکسڕەیە لەسەر نەخۆش لادەچێت.');
            if (row.done) lines.unshift('کاری ئەم ئێکسڕەیە دەستی پێکردووە یان تەواو بووە.');
            $('xmSays').replaceChildren(...lines.map((t) => { const li = document.createElement('li'); li.textContent = t; return li; }));
            $('xmWhy').value = '';
            $('xmWhy').focus();
        };
        $('xmRemoveForm').addEventListener('submit', async (ev) => {
            ev.preventDefault();
            const why = $('xmWhy').value.trim();
            if (!why) { $('xmWhy').focus(); return; }
            if (await send({action: 'remove', id: row.id, reason: why}, $('xmRemoveErr'), ev.target)) location.reload();
        });
    }

    document.addEventListener('click', (ev) => {
        if (ev.target.closest('[data-xm-close]') || ev.target === settleBox || ev.target === removeBox) close();
    });
    document.addEventListener('keydown', (ev) => { if (ev.key === 'Escape') close(); });
})();
</script>
<?php
}
