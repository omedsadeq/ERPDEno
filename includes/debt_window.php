<?php
/**
 * قەرزی نەخۆش — one window for whoever meets a patient who owes money: how much,
 * what was agreed, «وەرگرتنی پارە» and «ڕۆژی دانەوە».
 *
 * Include it once on a page, then openDebtWindow(patientId). DebtAlert::chip()
 * prints the small button that does so. When something was written, closing the
 * window calls debtWindowDone(): the page reloads, unless it set its own
 * window.debtWindowDone (a page with a half-filled form must not reload).
 *
 * Needs $auth (every page with includes/header.php has it).
 */
require_once __DIR__ . '/../classes/DebtAlert.php';
$debtWindowTakesMoney = DebtAlert::canTakeMoney($auth);
?>
<style>
.debt-chip {
    display: inline-flex; align-items: center; gap: 5px; vertical-align: middle;
    padding: 2px 9px; border: 1px solid transparent; border-radius: 999px;
    font: inherit; font-size: 11.5px; font-weight: 700; line-height: 1.7; white-space: nowrap; cursor: pointer;
}
.debt-chip.is-late { background: #fdecea; border-color: #f1a9a0; color: #a61b1b; }
.debt-chip.is-today { background: #fff3e0; border-color: #ffb74d; color: #8a4500; }
.debt-chip.is-open { background: #fff8e1; border-color: #e6cf8b; color: #6b5200; }
.debt-chip.is-agreed { background: #eef4fb; border-color: #b7cfe8; color: #24507d; }
.debt-chip:hover { filter: brightness(.96); }
.debt-chip:focus-visible { outline: 2px solid #0078d4; outline-offset: 1px; }

.dw-overlay {
    position: fixed; inset: 0; z-index: 9998; display: none;
    align-items: center; justify-content: center; padding: 12px; background: rgba(0,0,0,.5);
}
.dw-overlay.show { display: flex; }
.dw-box {
    width: 100%; max-width: 460px; max-height: calc(100vh - 24px); display: flex; flex-direction: column;
    background: #fff; border-radius: 12px; overflow: hidden; direction: rtl; text-align: right;
    box-shadow: 0 20px 60px rgba(0,0,0,.3); color: #24313d;
}
.dw-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 12px 16px; border-bottom: 1px solid #e6eaee; }
.dw-head h4 { margin: 0; font-size: 15px; font-weight: 700; color: #24313d; }
.dw-head small { display: block; font-size: 12px; font-weight: 400; color: #5b6874; }
.dw-close { width: 32px; height: 32px; border: 0; border-radius: 6px; background: #f1f4f7; color: #44525f; cursor: pointer; font-size: 14px; }
.dw-close:hover { background: #e3e8ed; }
.dw-body { padding: 14px 16px; overflow-y: auto; }
.dw-debt { display: flex; align-items: baseline; justify-content: space-between; gap: 10px; }
.dw-debt span { font-size: 13px; color: #5b6874; }
.dw-debt b { font-size: 24px; color: #a61b1b; direction: ltr; }
.dw-parts { font-size: 12px; color: #5b6874; }
.dw-lines { list-style: none; margin: 10px 0 0; padding: 0; }
.dw-lines li { display: flex; gap: 9px; padding: 7px 0; border-top: 1px solid #eef1f4; font-size: 13px; line-height: 1.7; }
.dw-lines i { width: 18px; margin-top: 4px; text-align: center; color: #7b8894; }
.dw-lines .is-late { color: #a61b1b; font-weight: 600; } .dw-lines .is-late i { color: #c0392b; }
.dw-lines .is-today { color: #8a4500; font-weight: 600; } .dw-lines .is-today i { color: #e67e22; }
.dw-lines .is-agreed i { color: #2f6fae; }
.dw-agree { margin-top: 12px; padding: 12px; border: 1px solid #dfe5ea; border-radius: 10px; }
.dw-agree h5 { margin: 0 0 8px; font-size: 13px; font-weight: 700; }
.dw-days { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 10px; }
.dw-days button { padding: 5px 11px; border: 1px solid #cfd8df; border-radius: 999px; background: #fff; font: inherit; font-size: 12px; color: #34424e; cursor: pointer; }
.dw-days button:hover { border-color: #0078d4; }
.dw-days button.on { background: #0078d4; border-color: #0078d4; color: #fff; }
.dw-fields { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
.dw-fields label { display: block; font-size: 12px; font-weight: 600; color: #44525f; }
.dw-fields .wide { grid-column: 1 / -1; }
.dw-fields input { width: 100%; box-sizing: border-box; margin-top: 4px; padding: 8px 10px; border: 1px solid #cfd8df; border-radius: 7px; font: inherit; font-size: 13px; background: #fff; color: #24313d; }
.dw-fields input:focus { outline: 2px solid #9cc7ec; border-color: #0078d4; }
.dw-hint { margin: 6px 0 0; font-size: 11.5px; color: #5b6874; line-height: 1.7; }
.dw-foot { display: flex; flex-wrap: wrap; gap: 8px; padding: 12px 16px; border-top: 1px solid #e6eaee; background: #fafbfc; }
.dw-btn { display: inline-flex; align-items: center; justify-content: center; gap: 6px; padding: 9px 14px; border: 1px solid #cfd8df; border-radius: 8px; background: #fff; color: #34424e; font: inherit; font-size: 13px; font-weight: 700; text-decoration: none; cursor: pointer; }
.dw-btn:hover { background: #f1f4f7; }
.dw-btn.pay { flex: 1; background: #1e7e34; border-color: #1e7e34; color: #fff; }
.dw-btn.pay:hover { background: #186a2b; }
.dw-btn.save { width: 100%; margin-top: 10px; background: #0078d4; border-color: #0078d4; color: #fff; }
.dw-btn.save:hover { background: #0068b8; }
.dw-btn:disabled { opacity: .6; cursor: default; }
@media (max-width: 420px) { .dw-fields { grid-template-columns: 1fr; } }
</style>

<div class="dw-overlay" id="debtWindow" role="dialog" aria-modal="true" aria-labelledby="dwName">
    <div class="dw-box">
        <div class="dw-head">
            <h4><span id="dwName"></span><small id="dwCode"></small></h4>
            <button type="button" class="dw-close" onclick="closeDebtWindow()" aria-label="داخستن"><i class="fas fa-times"></i></button>
        </div>
        <div class="dw-body">
            <div class="dw-debt"><span>قەرزی ئێستا</span><b id="dwDebt"></b></div>
            <div class="dw-parts" id="dwParts"></div>
            <ul class="dw-lines" id="dwLines"></ul>
            <form class="dw-agree" id="dwAgree" onsubmit="saveDebtDay(event)">
                <h5>ڕۆژی دانەوە: کەی دەیدات؟</h5>
                <div class="dw-days" id="dwDays">
                    <button type="button" data-days="1">سبەی</button>
                    <button type="button" data-days="7">1 هەفتە</button>
                    <button type="button" data-days="14">2 هەفتە</button>
                    <button type="button" data-months="1">1 مانگ</button>
                    <button type="button" data-months="2">2 مانگ</button>
                </div>
                <div class="dw-fields">
                    <label>بەروار
                        <input type="date" name="day" id="dwDay" required min="<?= date('Y-m-d') ?>">
                    </label>
                    <label>چەند دەدات
                        <input type="text" name="amount" id="dwAmount" inputmode="numeric" autocomplete="off">
                    </label>
                    <label class="wide">تێبینی (ئارەزوومەندانە)
                        <input type="text" name="note" id="dwNote" maxlength="500" autocomplete="off">
                    </label>
                </div>
                <p class="dw-hint">ئەم ڕۆژە جێگەی ڕۆژەکانی پێشوو دەگرێتەوە. تا ئەو ڕۆژە پەیوەندی پێوە ناکرێت، و ئەگەر نەیدا دەچێتە سەرەوەی لیستی پەیوەندی.</p>
                <button type="submit" class="dw-btn save" id="dwSave"><i class="fas fa-calendar-check"></i> تۆمارکردنی ڕۆژەکە</button>
            </form>
        </div>
        <div class="dw-foot">
            <?php if ($debtWindowTakesMoney): ?>
            <button type="button" class="dw-btn pay" id="dwPay"><i class="fas fa-money-bill-wave"></i> وەرگرتنی پارە</button>
            <?php endif; ?>
            <a class="dw-btn" id="dwPatient" target="_top"><i class="fas fa-user"></i> لاپەڕەی نەخۆش</a>
        </div>
    </div>
</div>

<?php if ($debtWindowTakesMoney) include __DIR__ . '/debt_pay_window.php'; ?>

<script>
(function () {
    const API = <?= json_encode(APP_URL . '/api/debt-alert.php') ?>;
    const PATIENT = <?= json_encode(APP_URL . '/patients/view.php?id=') ?>;
    const $ = id => document.getElementById(id);
    const box = $('debtWindow');
    let current = null, changed = false;

    window.debtWindowDone = window.debtWindowDone || function () { location.reload(); };

    const say = (type, text) => typeof showToast === 'function' ? showToast(type, text) : alert(text);
    const money = n => Math.round(Number(n) || 0).toLocaleString('en-US');
    const isoDay = d => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');

    function dayFrom(button) {
        const d = new Date();
        if (button.dataset.months) {
            const day = d.getDate();
            d.setMonth(d.getMonth() + Number(button.dataset.months));
            if (d.getDate() !== day) d.setDate(0); // 31ی مانگ → the last day of a shorter month
        } else {
            d.setDate(d.getDate() + Number(button.dataset.days));
        }
        return isoDay(d);
    }
    // Other forms (the receipt's send window) offer the same days.
    window.debtDayFrom = dayFrom;

    function markDay() {
        $('dwDays').querySelectorAll('button').forEach(b => b.classList.toggle('on', dayFrom(b) === $('dwDay').value));
    }

    function show(alert) {
        current = alert;
        $('dwName').textContent = alert.name;
        $('dwCode').textContent = [alert.code, alert.phone].filter(Boolean).join(' · ');
        $('dwDebt').textContent = money(alert.debt);
        $('dwParts').textContent = alert.parts;
        $('dwLines').replaceChildren(...alert.lines.map(line => {
            const li = document.createElement('li');
            if (line.tone) li.className = 'is-' + line.tone;
            const icon = document.createElement('i');
            icon.className = 'fas ' + line.icon;
            const text = document.createElement('span');
            text.textContent = line.text;
            li.append(icon, text);
            return li;
        }));
        $('dwPatient').href = PATIENT + alert.id;
        $('dwAgree').reset();
        $('dwAmount').value = money(alert.debt);
        markDay();
        box.classList.add('show');
    }

    window.openDebtWindow = function (patientId) {
        changed = false;
        fetch(API + '?action=get&patient_id=' + Number(patientId))
            .then(r => r.json())
            .then(d => {
                if (!d.success) { say('error', d.message || 'هەڵەیەک ڕوویدا'); return; }
                if (!d.alert) { say('success', 'ئەم نەخۆشە هیچ قەرزێکی نییە'); return; }
                show(d.alert);
            })
            .catch(() => say('error', 'هەڵەیەک ڕوویدا لە پەیوەندیکردن'));
    };

    window.closeDebtWindow = function () {
        box.classList.remove('show');
        if (changed) debtWindowDone();
    };

    window.saveDebtDay = function (event) {
        event.preventDefault();
        const save = $('dwSave');
        const body = new FormData($('dwAgree'));
        body.append('action', 'agree_day');
        body.append('patient_id', current.id);
        save.disabled = true;
        fetch(API, { method: 'POST', body })
            .then(r => r.json())
            .then(d => {
                if (!d.success) { say('error', d.message || 'تۆمار نەکرا'); return; }
                changed = true;
                say('success', 'ڕۆژی دانەوە تۆمارکرا');
                closeDebtWindow();
            })
            .catch(() => say('error', 'هەڵەیەک ڕوویدا لە پەیوەندیکردن'))
            .finally(() => { save.disabled = false; });
    };

    $('dwDays').addEventListener('click', e => {
        const button = e.target.closest('button');
        if (!button) return;
        $('dwDay').value = dayFrom(button);
        markDay();
    });
    $('dwDay').addEventListener('change', markDay);
    if ($('dwPay')) $('dwPay').addEventListener('click', () => {
        box.classList.remove('show');
        openPaymentModal(current.id, current.name, current.debt, current.code);
    });
    box.addEventListener('click', e => { if (e.target === box) closeDebtWindow(); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && box.classList.contains('show')) closeDebtWindow(); });
})();
</script>
