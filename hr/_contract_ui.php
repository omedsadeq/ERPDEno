<?php
/**
 * گرێبەستەکان — the pieces the profile tab (hr/employee.php) and the overview
 * (hr/contracts.php) share: the state chip, the term in words, a contract's
 * buttons, and the renew / end dialogs (posted to hr/contracts.php).
 */

require_once __DIR__ . '/../classes/HrContract.php';

/** The state chip: «چالاک», «نزیکە لە کۆتایی · ١٢ ڕۆژ ماوە» … */
function gk_state_chip(array $c, bool $withDays = true): string
{
    $s = HrContract::state($c);
    [$label, $col, $tint] = HrContract::STATES[$s];
    $extra = '';
    if ($withDays) {
        $left = HrContract::daysLeft($c);
        if ($s === 'expiring') {
            $extra = ' · ' . $left . ' ڕۆژ ماوە';
        } elseif ($s === 'expired') {
            $extra = ' · ' . abs($left) . ' ڕۆژ لەمەوبەر';
        } elseif ($s === 'upcoming') {
            $extra = ' · لە ' . (int)round((strtotime($c['start_date']) - strtotime(date('Y-m-d'))) / 86400) . ' ڕۆژی تر';
        }
    }
    return '<span class="gk-chip" style="--c:' . $col . ';--t:' . $tint . '">' . hr_esc($label . $extra) . '</span>';
}

/** «٢٠٢٦-١٢-١٣ ← ٢٠٢٧-١٢-١٢ · یەک ساڵ» */
function gk_term(array $c): string
{
    return '<bdi dir="ltr">' . hr_esc($c['start_date']) . '</bdi> ← <bdi dir="ltr">' . hr_esc($c['end_date']) . '</bdi>'
        . ' <span class="gk-dur">· ' . hr_esc(HrContract::durationText($c)) . '</span>';
}

/** «نوێکردنەوە»: opens the renew dialog with the contract's term and pay. */
function gk_renew_button(array $c, bool $compact = false): string
{
    $n = static fn($v) => $v === null || $v === '' ? '' : (string)(float)$v;
    return '<button type="button" class="gk-btn is-renew" data-gk-act="renew" data-id="' . (int)$c['id'] . '" data-no="' . hr_esc($c['contract_no']) . '"'
        . ' data-end="' . hr_esc($c['end_date']) . '" data-type="' . hr_esc($c['duration_type']) . '" data-months="' . (int)$c['duration_months'] . '"'
        . ' data-salary="' . hr_esc($n($c['salary'] ?? null)) . '" data-hours="' . hr_esc($n($c['hours'] ?? null)) . '" data-rate="' . hr_esc($n($c['hourly_rate'] ?? null)) . '"'
        . ' title="نوێکردنەوە"><i class="fas fa-rotate"></i>' . ($compact ? '' : ' نوێکردنەوە') . '</button>';
}

/** A contract's buttons; $return is where an action comes back to. */
function gk_actions(array $c, bool $canManage, string $return, bool $compact = false): string
{
    $id = (int)$c['id'];
    $pdf = APP_URL . '/hr/contract-pdf.php?id=' . $id;
    $h = '<a class="gk-btn" href="' . hr_esc($pdf) . '" target="_blank" title="پیشاندانی PDF"><i class="fas fa-file-pdf"></i>' . ($compact ? '' : ' PDF') . '</a>';
    if ($canManage) {
        if (in_array($c['status'], ['draft', 'active'], true)) {
            $h .= '<a class="gk-btn" href="' . APP_URL . '/hr/contract-edit.php?id=' . $id . '" title="دەستکاری"><i class="fas fa-pen"></i>' . ($compact ? '' : ' دەستکاری') . '</a>';
        }
        if ($c['status'] === 'draft') {
            $h .= '<button type="button" class="gk-btn is-go" data-gk-act="activate" data-id="' . $id . '" title="واژووکرا — چالاککردن"><i class="fas fa-signature"></i>' . ($compact ? '' : ' چالاککردن') . '</button>';
        }
        if ($c['status'] === 'active') {
            $h .= gk_renew_button($c, $compact);
        }
        if (in_array($c['status'], ['draft', 'active'], true)) {
            $h .= '<button type="button" class="gk-btn is-end" data-gk-act="terminate" data-id="' . $id . '" data-no="' . hr_esc($c['contract_no']) . '" title="هەڵوەشاندنەوە"><i class="fas fa-ban"></i>' . ($compact ? '' : ' هەڵوەشاندنەوە') . '</button>';
        }
        if ($c['status'] === 'draft') {
            $h .= '<button type="button" class="gk-btn is-end" data-gk-act="delete" data-id="' . $id . '" data-no="' . hr_esc($c['contract_no']) . '" title="سڕینەوەی ڕەشنووس"><i class="fas fa-trash"></i></button>';
        }
    }
    return '<div class="gk-acts">' . $h . '</div>';
}

/** The renew and end dialogs, and the script that opens them. Once a page. */
function gk_dialogs(string $return): void
{
    ?>
<form method="POST" action="<?= APP_URL ?>/hr/contracts.php" id="gkActForm" hidden>
    <?= Csrf::field() ?>
    <input type="hidden" name="action" value="">
    <input type="hidden" name="id" value="">
    <input type="hidden" name="party" value="">
    <input type="hidden" name="return" value="<?= hr_esc($return) ?>">
</form>

<dialog class="gk-dlg" id="gkRenewDlg">
    <form method="POST" action="<?= APP_URL ?>/hr/contracts.php">
        <?= Csrf::field() ?>
        <input type="hidden" name="action" value="renew">
        <input type="hidden" name="id" value="">
        <input type="hidden" name="return" value="<?= hr_esc($return) ?>">
        <div class="gk-dlg-h"><i class="fas fa-rotate"></i> نوێکردنەوەی گرێبەست <bdi class="no" dir="ltr"></bdi></div>
        <div class="gk-dlg-b">
            <p class="gk-dlg-note">گرێبەستێکی نوێ بە هەمان دەق و مەرج دروست دەکرێت، لە ڕۆژی دوای کۆتایی ئەم گرێبەستەوە. ئەم گرێبەستە دەبێتە «نوێکرایەوە» و لە مێژوودا دەمێنێتەوە.</p>
            <div class="gk-grid2">
                <label>ڕێکەوتی دەستپێک<input type="date" name="start_date" class="form-control" required></label>
                <label>ماوە
                    <select name="duration_type" class="form-control">
                        <?php foreach (HrContract::DURATION_TYPES as $k => $l): ?><option value="<?= $k ?>"><?= $l ?></option><?php endforeach; ?>
                    </select>
                </label>
                <label class="gk-rn-months">چەند مانگ<input type="number" name="duration_months" class="form-control" min="1" max="120" value="12"></label>
                <label class="gk-rn-end" hidden>ڕێکەوتی کۆتایی<input type="date" name="end_date" class="form-control"></label>
                <label>مووچەی مانگانە<input type="text" name="salary" class="form-control" inputmode="decimal" placeholder="وەک پێشوو"></label>
                <label>کاتژمێری کار<input type="text" name="hours" class="form-control" inputmode="decimal" placeholder="وەک پێشوو"></label>
                <label>نرخی کاتژمێرێک<input type="text" name="hourly_rate" class="form-control" inputmode="decimal" placeholder="وەک پێشوو"></label>
            </div>
            <div class="gk-dlg-end">تا: <b class="gk-rn-to" dir="ltr">—</b></div>
            <label class="gk-check"><input type="checkbox" name="activate" value="1" checked> ڕاستەوخۆ چالاک بێت (واژووکراوە)</label>
        </div>
        <div class="gk-dlg-f">
            <button type="button" class="btn btn-subtle" data-gk-close>پاشگەزبوونەوە</button>
            <button type="submit" class="btn btn-primary"><i class="fas fa-rotate"></i> نوێکردنەوە</button>
        </div>
    </form>
</dialog>

<dialog class="gk-dlg" id="gkEndDlg">
    <form method="POST" action="<?= APP_URL ?>/hr/contracts.php">
        <?= Csrf::field() ?>
        <input type="hidden" name="action" value="terminate">
        <input type="hidden" name="id" value="">
        <input type="hidden" name="return" value="<?= hr_esc($return) ?>">
        <div class="gk-dlg-h is-end"><i class="fas fa-ban"></i> هەڵوەشاندنەوەی گرێبەست <bdi class="no" dir="ltr"></bdi></div>
        <div class="gk-dlg-b">
            <label>ڕێکەوتی هەڵوەشاندنەوە<input type="date" name="terminated_at" class="form-control" value="<?= date('Y-m-d') ?>" required></label>
            <label>هۆکار<textarea name="reason" class="form-control" rows="3" maxlength="255" placeholder="نموونە: دەستلەکارکێشانەوە بە ئاگادارکردنەوەی ٣ مانگ پێشتر"></textarea></label>
        </div>
        <div class="gk-dlg-f">
            <button type="button" class="btn btn-subtle" data-gk-close>پاشگەزبوونەوە</button>
            <button type="submit" class="btn btn-danger"><i class="fas fa-ban"></i> هەڵوەشاندنەوە</button>
        </div>
    </form>
</dialog>

<script>
(function () {
    const act = document.getElementById('gkActForm');
    const rn = document.getElementById('gkRenewDlg');
    const end = document.getElementById('gkEndDlg');
    // the same arithmetic as HrContract::endFor(): + months, − one day, local dates
    const iso = d => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    const addMonths = (s, m) => { const d = new Date(s + 'T00:00:00'); d.setMonth(d.getMonth() + m); d.setDate(d.getDate() - 1); return iso(d); };
    const nextDay = s => { const d = new Date(s + 'T00:00:00'); d.setDate(d.getDate() + 1); return iso(d); };
    function syncRenew() {
        const f = rn.querySelector('form');
        const type = f.duration_type.value;
        rn.querySelector('.gk-rn-months').hidden = type === 'custom';
        rn.querySelector('.gk-rn-end').hidden = type !== 'custom';
        let months = type === 'annual' ? Math.max(12, Math.round((+f.duration_months.value || 12) / 12) * 12) : (+f.duration_months.value || 1);
        if (type === 'annual') f.duration_months.value = months;
        const to = type === 'custom' ? (f.end_date.value || '—') : (f.start_date.value ? addMonths(f.start_date.value, months) : '—');
        rn.querySelector('.gk-rn-to').textContent = to;
    }
    rn.addEventListener('input', syncRenew);
    rn.addEventListener('change', syncRenew);
    document.addEventListener('click', function (e) {
        const close = e.target.closest('[data-gk-close]');
        if (close) { close.closest('dialog').close(); return; }
        const b = e.target.closest('[data-gk-act]');
        if (!b) return;
        const a = b.dataset.gkAct, id = b.dataset.id;
        if (a === 'renew') {
            const f = rn.querySelector('form');
            f.id.value = id;
            rn.querySelector('.no').textContent = b.dataset.no || '';
            f.start_date.value = nextDay(b.dataset.end);
            f.duration_type.value = b.dataset.type || 'annual';
            f.duration_months.value = +b.dataset.months || 12;
            f.salary.value = b.dataset.salary || ''; f.hours.value = b.dataset.hours || ''; f.hourly_rate.value = b.dataset.rate || '';
            syncRenew();
            rn.showModal();
        } else if (a === 'terminate') {
            const f = end.querySelector('form');
            f.id.value = id;
            end.querySelector('.no').textContent = b.dataset.no || '';
            end.showModal();
        } else {
            if (a === 'delete' && !confirm('ئەم ڕەشنووسە بسڕدرێتەوە؟ ' + (b.dataset.no || ''))) return;
            if (a === 'activate' && !confirm('گرێبەستەکە بە کاغەز واژوو کراوە و چالاک دەکرێت؟')) return;
            if (a === 'unsign' && !confirm('واژووی ' + (b.dataset.label || '') + ' لادەبرێت بۆ ئەوەی دووبارە واژوو بکات؟')) return;
            act.action.value = a; act.id.value = id; act.party.value = b.dataset.party || ''; act.submit();
        }
    });
})();
</script>
    <?php
    gk_sign_dialog();
}

/**
 * The signing dialog: one for both parties, filled by the button that opens
 * it (data-gk-sign = 1|2). A wide pad on paper with a line to sign on;
 * strokes are kept as points, so they are smoothed, coloured, thickened and
 * undone freely, and drawn once more — cropped to the ink, on white, as a
 * JPEG — when saved (posted to hr/contracts.php as action=sign).
 */
function gk_sign_dialog(): void
{
    ?>
<dialog class="gk-sg" id="gkSignDlg" aria-labelledby="gkSignTitle">
    <div class="gk-sg-h">
        <span class="ic"><i class="fas fa-signature"></i></span>
        <div><b id="gkSignTitle">واژوو</b><small class="sub"></small></div>
        <button type="button" class="x" data-gk-close aria-label="داخستن"><i class="fas fa-xmark"></i></button>
    </div>
    <div class="gk-sg-agree"><i class="fas fa-file-contract"></i> <span class="txt"></span> <a class="pdf" href="#" target="_blank"><i class="fas fa-file-pdf"></i> خوێندنەوەی گرێبەست</a></div>
    <div class="gk-sg-pad" id="gkPad">
        <canvas></canvas>
        <div class="hint"><i class="fas fa-pen-nib"></i> لێرە بە پەنجە، قەڵەم یان ماوس واژوو بکە</div>
        <div class="base"><span>✕</span></div>
        <div class="stamp"><i class="fas fa-circle-check"></i><b>واژوو کرا</b><small></small></div>
    </div>
    <div class="gk-sg-tools">
        <div class="grp" role="radiogroup" aria-label="ڕەنگ">
            <button type="button" class="sw on" data-color="#1f3864" style="--s:#1f3864" title="شینی تۆخ"></button>
            <button type="button" class="sw" data-color="#0f172a" style="--s:#0f172a" title="ڕەش"></button>
            <button type="button" class="sw" data-color="#1d4ed8" style="--s:#1d4ed8" title="شین"></button>
        </div>
        <div class="grp" role="radiogroup" aria-label="ئەستووری">
            <button type="button" class="wd" data-width="1.6" title="باریک"><i style="--d:5px"></i></button>
            <button type="button" class="wd on" data-width="2.6" title="مامناوەند"><i style="--d:8px"></i></button>
            <button type="button" class="wd" data-width="3.8" title="ئەستوور"><i style="--d:11px"></i></button>
        </div>
        <span class="sp"></span>
        <button type="button" class="tb" data-pad="undo" title="گەڕانەوە (Ctrl+Z)"><i class="fas fa-rotate-left"></i> گەڕانەوە</button>
        <button type="button" class="tb" data-pad="clear" title="پاککردنەوە"><i class="fas fa-eraser"></i> پاککردنەوە</button>
    </div>
    <div class="gk-sg-f">
        <span class="when"><i class="far fa-clock"></i> <span class="now"></span></span>
        <span class="err" role="alert"></span>
        <span class="sp"></span>
        <button type="button" class="btn btn-subtle" data-gk-close>پاشگەزبوونەوە</button>
        <button type="button" class="btn btn-primary" data-pad="save" disabled><i class="fas fa-signature"></i> پاشەکەوتکردنی واژوو</button>
    </div>
</dialog>
<script>
(function () {
    const dlg = document.getElementById('gkSignDlg');
    if (!dlg || dlg.dataset.ready) return;
    dlg.dataset.ready = '1';
    const pad = document.getElementById('gkPad'), cv = pad.querySelector('canvas'), ctx = cv.getContext('2d');
    const saveBtn = dlg.querySelector('[data-pad=save]'), err = dlg.querySelector('.err');
    let strokes = [], cur = null, color = '#1f3864', width = 2.6, target = null, busy = false, clock = null;

    function fit() {
        const r = cv.getBoundingClientRect(), d = window.devicePixelRatio || 1;
        if (!r.width) return;
        const old = cv._w || r.width, k = r.width / old;
        if (k !== 1) strokes.forEach(s => s.pts.forEach(p => { p.x *= k; p.y *= k; }));
        cv._w = r.width;
        cv.width = Math.round(r.width * d); cv.height = Math.round(r.height * d);
        ctx.setTransform(d, 0, 0, d, 0, 0);
        redraw();
    }
    // one stroke, smoothed through the midpoints, each piece as thick as the hand was slow (or the pen pressed)
    function drawStroke(c, s, sc, ox, oy) {
        const P = s.pts.map(p => ({ x: (p.x - ox) * sc, y: (p.y - oy) * sc, w: p.w * width * sc }));
        c.strokeStyle = c.fillStyle = color; c.lineCap = 'round'; c.lineJoin = 'round';
        if (P.length === 1) { c.beginPath(); c.arc(P[0].x, P[0].y, P[0].w / 2, 0, Math.PI * 2); c.fill(); return; }
        let mx = P[0].x, my = P[0].y;
        for (let i = 1; i < P.length; i++) {
            const nx = (P[i - 1].x + P[i].x) / 2, ny = (P[i - 1].y + P[i].y) / 2;
            c.beginPath(); c.moveTo(mx, my); c.quadraticCurveTo(P[i - 1].x, P[i - 1].y, nx, ny);
            c.lineWidth = (P[i - 1].w + P[i].w) / 2; c.stroke();
            mx = nx; my = ny;
        }
        const L = P[P.length - 1];
        c.beginPath(); c.moveTo(mx, my); c.lineTo(L.x, L.y); c.lineWidth = L.w; c.stroke();
    }
    function redraw() {
        ctx.clearRect(0, 0, cv.width, cv.height);
        strokes.forEach(s => drawStroke(ctx, s, 1, 0, 0));
        const ink = strokes.length > 0;
        pad.classList.toggle('has-ink', ink);
        saveBtn.disabled = !ink || busy;
    }
    const at = e => { const r = cv.getBoundingClientRect(); return { x: e.clientX - r.left, y: e.clientY - r.top, t: e.timeStamp, pr: e.pointerType === 'pen' && e.pressure > 0 ? e.pressure : null }; };
    cv.addEventListener('pointerdown', e => {
        if (busy) return;
        e.preventDefault(); try { cv.setPointerCapture(e.pointerId); } catch (_) { /* a pointer already gone */ }
        const p = at(e);
        cur = { pts: [{ x: p.x, y: p.y, w: p.pr ? 0.5 + p.pr : 1, t: p.t }] };
        strokes.push(cur); err.textContent = ''; redraw();
    });
    cv.addEventListener('pointermove', e => {
        if (!cur) return;
        const co = e.getCoalescedEvents ? e.getCoalescedEvents() : [], evs = co.length ? co : [e];
        evs.forEach(ev => {
            const p = at(ev), last = cur.pts[cur.pts.length - 1];
            const dist = Math.hypot(p.x - last.x, p.y - last.y);
            if (dist < 1.2) return;
            const v = dist / Math.max(1, p.t - last.t);              // px per ms
            const goal = p.pr ? 0.45 + p.pr * 1.1 : Math.max(0.5, Math.min(1.45, 1.5 - v * 0.42));
            cur.pts.push({ x: p.x, y: p.y, w: last.w * 0.65 + goal * 0.35, t: p.t });
        });
        const n = cur.pts.length;
        if (n >= 2) drawStroke(ctx, { pts: cur.pts.slice(Math.max(0, n - 3)) }, 1, 0, 0);
    });
    ['pointerup', 'pointercancel'].forEach(t => cv.addEventListener(t, () => { if (cur) { cur = null; redraw(); } }));

    dlg.addEventListener('click', e => {
        const t = e.target.closest('button');
        if (!t || busy) return;
        if (t.dataset.pad === 'undo') { strokes.pop(); redraw(); }
        else if (t.dataset.pad === 'clear') { strokes = []; redraw(); }
        else if (t.dataset.pad === 'save') save();
        else if (t.dataset.color) { color = t.dataset.color; dlg.querySelectorAll('.sw').forEach(b => b.classList.toggle('on', b === t)); redraw(); }
        else if (t.dataset.width) { width = +t.dataset.width; dlg.querySelectorAll('.wd').forEach(b => b.classList.toggle('on', b === t)); redraw(); }
    });
    dlg.addEventListener('keydown', e => { if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'z') { e.preventDefault(); strokes.pop(); redraw(); } });
    dlg.addEventListener('close', () => { clearInterval(clock); });
    window.addEventListener('resize', () => { if (dlg.open) fit(); });

    // the ink alone, on white, at most 720 × 280, as a JPEG (mPDF draws it without GD)
    function exportInk() {
        let x0 = Infinity, y0 = Infinity, x1 = -Infinity, y1 = -Infinity;
        strokes.forEach(s => s.pts.forEach(p => { x0 = Math.min(x0, p.x); y0 = Math.min(y0, p.y); x1 = Math.max(x1, p.x); y1 = Math.max(y1, p.y); }));
        const m = 8 + width * 2; x0 -= m; y0 -= m; x1 += m; y1 += m;
        const w = x1 - x0, h = y1 - y0, sc = Math.min(720 / w, 280 / h, 2.5);
        const out = document.createElement('canvas'); out.width = Math.max(1, Math.round(w * sc)); out.height = Math.max(1, Math.round(h * sc));
        const o = out.getContext('2d'); o.fillStyle = '#fff'; o.fillRect(0, 0, out.width, out.height);
        strokes.forEach(s => drawStroke(o, s, sc, x0, y0));
        return out.toDataURL('image/jpeg', 0.92);
    }
    async function save() {
        if (!strokes.length) return;
        busy = true; saveBtn.disabled = true; err.textContent = '';
        const fd = new FormData();
        fd.append('csrf_token', document.querySelector('#gkActForm input[name=csrf_token]').value);
        fd.append('action', 'sign'); fd.append('id', target.id); fd.append('party', target.party);
        fd.append('signature', exportInk());
        try {
            const r = await fetch(document.getElementById('gkActForm').getAttribute('action'), { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } });
            const j = await r.json();
            if (!j.ok) throw new Error(j.error || 'واژووەکە پاشەکەوت نەکرا');
            pad.querySelector('.stamp small').textContent = j.activated ? 'هەردوو لا واژوویان کرد — گرێبەستەکە چالاک بوو' : '';
            pad.classList.add('is-done');
            setTimeout(() => location.reload(), j.activated ? 2000 : 1300);
        } catch (e) {
            busy = false; err.textContent = e.message; redraw();
        }
    }
    document.addEventListener('click', e => {
        const b = e.target.closest('[data-gk-sign]');
        if (!b) return;
        target = { id: b.dataset.id, party: b.dataset.gkSign };
        dlg.querySelector('#gkSignTitle').textContent = 'واژووی ' + b.dataset.label;
        dlg.querySelector('.sub').textContent = b.dataset.name + ' · ' + b.dataset.role + ' · گرێبەستی ' + b.dataset.no;
        dlg.querySelector('.gk-sg-agree .txt').innerHTML = '';
        dlg.querySelector('.gk-sg-agree .txt').append('من، ', Object.assign(document.createElement('b'), { textContent: b.dataset.name }),
            '، خاڵەکانی گرێبەستی ', Object.assign(document.createElement('bdi'), { textContent: b.dataset.no }), ' م خوێندەوە و ڕەزامەندم لەسەریان.');
        dlg.querySelector('.gk-sg-agree .pdf').href = b.dataset.pdf;
        strokes = []; busy = false; err.textContent = ''; pad.classList.remove('is-done');
        const tick = () => { dlg.querySelector('.now').textContent = new Date().toLocaleString('en-GB', { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' }).replace(',', ' ·'); };
        tick(); clearInterval(clock); clock = setInterval(tick, 15000);
        dlg.showModal();
        cv._w = 0; requestAnimationFrame(fit);
    });
})();
</script>
    <?php
}

/** A party's signature box: the drawing, who and when, or the button to sign. */
function gk_signature_box(array $c, int $party, bool $canManage): string
{
    [$label, $role] = HrContract::PARTIES[$party];
    $img = (string)($c['party' . $party . '_signature'] ?? '');
    $at = (string)($c['party' . $party . '_signed_at'] ?? '');
    $name = trim((string)$c['party' . $party . '_name']) ?: $label;
    $open = in_array($c['status'], ['draft', 'active'], true) && $canManage;
    $data = ' data-id="' . (int)$c['id'] . '" data-gk-sign="' . $party . '" data-label="' . hr_esc($label) . '" data-role="' . hr_esc($role) . '"'
        . ' data-name="' . hr_esc($name) . '" data-no="' . hr_esc($c['contract_no']) . '" data-pdf="' . hr_esc(APP_URL . '/hr/contract-pdf.php?id=' . (int)$c['id']) . '"';
    $h = '<div class="gk-sig ' . ($img !== '' ? 'is-done' : 'is-empty') . '">'
        . '<div class="gk-sig-h"><span>' . hr_esc($label) . ' <small>' . hr_esc($role) . '</small></span>'
        . ($img !== '' ? '<span class="st ok"><i class="fas fa-circle-check"></i> واژوو کرا</span>' : '<span class="st">واژوو نەکراوە</span>') . '</div>';
    if ($img !== '') {
        $h .= '<div class="gk-sig-b"><img src="' . hr_esc($img) . '" alt="واژووی ' . hr_esc($name) . '"></div>'
            . '<div class="gk-sig-f"><b>' . hr_esc($name) . '</b><small><bdi dir="ltr">' . hr_esc(substr($at, 0, 16)) . '</bdi></small>'
            . ($open ? '<span class="sp"></span><button type="button" class="gk-mini"' . $data . ' title="دووبارە واژووکردن"><i class="fas fa-pen"></i></button>'
                . '<button type="button" class="gk-mini is-end" data-gk-act="unsign" data-id="' . (int)$c['id'] . '" data-party="' . $party . '" data-label="' . hr_esc($label) . '" title="لابردنی واژوو"><i class="fas fa-eraser"></i></button>' : '')
            . '</div>';
    } elseif ($open) {
        $h .= '<button type="button" class="gk-sig-btn"' . $data . '><i class="fas fa-signature"></i><b>واژوو بکە</b><small>' . hr_esc($name) . '</small></button>';
    } else {
        $h .= '<div class="gk-sig-b none"><i class="fas fa-signature"></i></div><div class="gk-sig-f"><b>' . hr_esc($name) . '</b></div>';
    }
    return $h . '</div>';
}

/** The two signature boxes of a contract, and how far the signing has got. */
function gk_signatures_panel(array $c, bool $canManage): string
{
    $n = (int)!empty($c['party1_signature']) + (int)!empty($c['party2_signature']);
    $note = $n === 2 ? '<span class="ok"><i class="fas fa-circle-check"></i> هەردوو لا واژوویان کردووە</span>'
        : ($c['status'] === 'draft' ? 'کاتێک هەردوو لا واژوو بکەن، گرێبەستەکە خۆکار چالاک دەبێت' : $n . ' لە 2 واژوو');
    return '<div class="gk-sigs-wrap"><div class="gk-sigs-h"><i class="fas fa-signature"></i> واژووەکان <span class="gk-sigs-n">' . $note . '</span></div>'
        . '<div class="gk-sigs">' . gk_signature_box($c, 1, $canManage) . gk_signature_box($c, 2, $canManage) . '</div></div>';
}

/** Two small marks: which party has signed. */
function gk_sig_marks(array $c): string
{
    $one = !empty($c['p1_signed'] ?? $c['party1_signature'] ?? null);
    $two = !empty($c['p2_signed'] ?? $c['party2_signature'] ?? null);
    return '<span class="gk-marks" title="واژووی لایەنی یەکەم: ' . ($one ? 'کراوە' : 'نەکراوە') . ' · لایەنی دووەم: ' . ($two ? 'کراوە' : 'نەکراوە') . '">'
        . '<i class="fas fa-signature ' . ($one ? 'on' : '') . '"></i><i class="fas fa-signature ' . ($two ? 'on' : '') . '"></i></span>';
}

$gkCss = <<<CSS
.gk-chip{display:inline-flex;align-items:center;gap:4px;padding:3px 10px;border-radius:999px;font-size:11.5px;font-weight:800;color:var(--c);background:var(--t);white-space:nowrap}
.gk-dur{color:#64748b;font-weight:600}
.gk-acts{display:flex;gap:6px;flex-wrap:wrap}
.gk-btn{display:inline-flex;align-items:center;gap:6px;height:32px;padding:0 11px;border-radius:9px;border:1px solid #dbe3ec;background:#fff;color:#1f3864;font:inherit;font-size:12.5px;font-weight:700;text-decoration:none;cursor:pointer;white-space:nowrap}
.gk-btn:hover{background:#f1f5f9}
.gk-btn.is-go{border-color:#86efac;color:#15803d;background:#f0fdf4}
.gk-btn.is-renew{border-color:#c4b5fd;color:#6d28d9;background:#f5f3ff}
.gk-btn.is-end{border-color:#fecaca;color:#b91c1c;background:#fff}
.gk-btn.is-end:hover{background:#fef2f2}
.gk-dlg{margin:auto;border:0;border-radius:16px;padding:0;width:min(560px,94vw);box-shadow:0 24px 60px rgba(15,23,42,.3);direction:rtl}
.gk-dlg::backdrop{background:rgba(15,23,42,.45)}
.gk-dlg-h{padding:13px 16px;font-weight:800;font-size:15px;color:#fff;background:linear-gradient(120deg,#1f3864,#0f766e);display:flex;align-items:center;gap:8px}
.gk-dlg-h.is-end{background:linear-gradient(120deg,#7f1d1d,#b91c1c)}
.gk-dlg-h .no{margin-inline-start:auto;font-size:12.5px;opacity:.9}
.gk-dlg-b{padding:14px 16px;display:grid;gap:10px}
.gk-dlg-b label{display:grid;gap:4px;font-size:12.5px;font-weight:700;color:#334155}
.gk-dlg-note{margin:0;font-size:12.5px;color:#475569;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:9px 11px;line-height:1.7}
.gk-grid2{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.gk-dlg-end{font-size:13px;color:#334155}
.gk-check{display:flex!important;align-items:center;gap:8px;grid-template-columns:none!important;font-weight:700}
.gk-dlg-f{display:flex;justify-content:flex-end;gap:8px;padding:12px 16px;border-top:1px solid #eef2f5;background:#f8fafc}
@media(max-width:560px){.gk-grid2{grid-template-columns:1fr}}
CSS;

/**
 * The clause editor: one box per clause, numbered as they print, with
 * up / down / delete, a row of placeholder chips that drop a {token} where
 * the cursor is, and «بۆ دەقی بنەڕەت» to start again from $templateClauses.
 */
function gk_clause_editor(array $clauses, array $templateClauses): void
{
    ?>
<div class="gk-chips" aria-label="خانە گۆڕاوەکان">
    <span class="gk-chips-h"><i class="fas fa-wand-magic-sparkles"></i> خانەی خۆکار — کلیک بکە بۆ دانانی لە شوێنی نووسین:</span>
    <?php foreach (HrContract::PLACEHOLDERS as $tok => $label): ?>
    <button type="button" class="gk-chip-tok" data-tok="<?= hr_esc($tok) ?>" title="{<?= hr_esc($tok) ?>}"><?= hr_esc($label) ?></button>
    <?php endforeach; ?>
</div>
<ol class="gk-cls" id="gkClauses">
    <?php foreach ($clauses as $cl): ?>
    <li class="gk-cl"><span class="n"></span><textarea name="clauses[]" rows="2" class="form-control"><?= hr_esc($cl) ?></textarea>
        <span class="t"><button type="button" data-cl="up" title="بەرزکردنەوە"><i class="fas fa-arrow-up"></i></button><button type="button" data-cl="down" title="نزمکردنەوە"><i class="fas fa-arrow-down"></i></button><button type="button" data-cl="del" class="del" title="سڕینەوە"><i class="fas fa-xmark"></i></button></span></li>
    <?php endforeach; ?>
</ol>
<div class="gk-cl-bar">
    <button type="button" class="btn btn-secondary btn-sm" id="gkAddClause"><i class="fas fa-plus"></i> خاڵی نوێ</button>
    <button type="button" class="btn btn-subtle btn-sm" id="gkResetClauses"><i class="fas fa-rotate-left"></i> گەڕانەوە بۆ دەقی بنەڕەت</button>
    <span class="gk-cl-count"></span>
</div>
<script type="application/json" id="gkTemplateClauses"><?= json_encode(array_values($templateClauses), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
    <?php
}

$gkEdCss = <<<CSS
#gkForm .hr-savebar{flex-wrap:wrap}
.gk-ed{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:18px;align-items:start}
.gk-ed-form .hr-sheet{padding:16px 18px}
.gk-ed-prev{position:sticky;top:12px;max-height:calc(100vh - 24px);display:flex;flex-direction:column;background:#eef2f7;border:1px solid #dbe3ec;border-radius:14px;overflow:hidden}
.gk-ed-prev-h{display:flex;align-items:center;gap:8px;padding:9px 12px;background:#fff;border-bottom:1px solid #e2e8f0;font-weight:800;color:#1f3864;font-size:13px}
.gk-ed-prev-h .sp{flex:1}
.gk-ed-prev-h .st{font-size:11.5px;font-weight:700;color:#94a3b8}
.gk-ed-prev-h .st.err{color:#b91c1c}
.gk-ed-prev-b{overflow:auto;padding:16px}
.gk-ed-prev-b .gk-doc{max-width:760px;margin:0 auto;transition:opacity .15s}
.gk-ed-prev.is-busy .gk-doc{opacity:.6}
.gk-seg{display:inline-flex;background:#eef2f7;border-radius:11px;padding:3px;gap:2px}
.gk-seg label{margin:0;cursor:pointer}
.gk-seg input{position:absolute;opacity:0;pointer-events:none}
.gk-seg span{display:inline-flex;align-items:center;gap:6px;padding:7px 14px;border-radius:9px;font-size:13px;font-weight:700;color:#475569}
.gk-seg input:checked+span{background:#1f3864;color:#fff;box-shadow:0 2px 6px rgba(31,56,100,.25)}
.gk-seg input:focus-visible+span{outline:2px solid #0f766e;outline-offset:1px}
.gk-term-out{margin-top:12px;display:flex;gap:10px;flex-wrap:wrap;align-items:center;background:#f0f7ff;border:1px solid #cfe3fb;border-radius:11px;padding:10px 12px;font-size:13px;color:#1f3864}
.gk-term-out b{font-size:14px}
.gk-term-out .sep{color:#94a3b8}
.gk-quick{display:flex;gap:6px;flex-wrap:wrap;margin-top:6px}
.gk-quick button{border:1px dashed #cbd5e1;background:#fff;border-radius:999px;padding:3px 10px;font:inherit;font-size:12px;font-weight:700;color:#475569;cursor:pointer}
.gk-quick button:hover{border-color:#1f3864;color:#1f3864}
.gk-inline{display:flex;gap:6px;align-items:stretch}
.gk-inline .form-control{flex:1;min-width:0}
.gk-inline .btn{white-space:nowrap}
.gk-chips{display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin:0 0 12px;padding:10px 12px;background:#fafbff;border:1px dashed #c7d2fe;border-radius:11px}
.gk-chips-h{font-size:12px;font-weight:700;color:#4338ca;width:100%}
.gk-chip-tok{border:1px solid #c7d2fe;background:#eef2ff;color:#3730a3;border-radius:999px;padding:3px 10px;font:inherit;font-size:12px;font-weight:700;cursor:pointer}
.gk-chip-tok:hover{background:#e0e7ff}
.gk-cls{list-style:none;margin:0;padding:0;display:grid;gap:8px}
.gk-cl{display:grid;grid-template-columns:30px minmax(0,1fr) auto;gap:8px;align-items:start}
.gk-cl .n{width:30px;height:30px;border-radius:9px;background:#1f3864;color:#fff;display:grid;place-items:center;font-weight:800;font-size:13px;margin-top:3px}
.gk-cl textarea{resize:none;overflow:hidden;line-height:1.8;min-height:44px;font-size:13.5px}
.gk-cl .t{display:flex;flex-direction:column;gap:3px}
.gk-cl .t button{width:28px;height:22px;border:1px solid #e2e8f0;background:#fff;border-radius:6px;color:#64748b;cursor:pointer;font-size:11px;padding:0}
.gk-cl .t button:hover{background:#f1f5f9;color:#1f3864}
.gk-cl .t button.del:hover{background:#fef2f2;color:#b91c1c;border-color:#fecaca}
.gk-cl.is-new textarea{border-color:#86efac;background:#f0fdf4}
.gk-cl-bar{display:flex;gap:8px;align-items:center;margin-top:10px;flex-wrap:wrap}
.gk-cl-count{margin-inline-start:auto;font-size:12px;color:#94a3b8;font-weight:700}
.gk-emp-banner{display:flex;align-items:center;gap:12px;background:linear-gradient(120deg,#1f3864,#0f766e);color:#fff;border-radius:14px;padding:12px 16px;margin-bottom:14px}
.gk-emp-banner .ic{width:42px;height:42px;border-radius:12px;background:rgba(255,255,255,.16);display:grid;place-items:center;font-size:18px}
.gk-emp-banner b{font-size:16px;display:block}
.gk-emp-banner small{opacity:.85}
.gk-emp-banner .sp{flex:1}
.gk-emp-banner a{color:#fff}
.gk-text-state{margin-inline-start:auto;font-size:11.5px;font-weight:700;color:#15803d;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:999px;padding:2px 10px}
.gk-text-state.is-mod{color:#b45309;background:#fffbeb;border-color:#fde68a}
.gk-fold-body{position:relative}
.gk-fold.is-folded .gk-fold-body{max-height:170px;overflow:hidden;cursor:pointer;-webkit-mask-image:linear-gradient(to bottom,#000 35%,transparent);mask-image:linear-gradient(to bottom,#000 35%,transparent)}
.gk-fold.is-folded .gk-fold-body .hr-formgrid,.gk-fold.is-folded .gk-chips,.gk-fold.is-folded .gk-cl-bar,.gk-fold.is-folded .gk-cl .t{display:none}
.gk-fold.is-folded .gk-fold-body textarea{pointer-events:none;background:#fafbfc}
.gk-fold-btn{display:flex;align-items:center;justify-content:center;gap:8px;width:100%;margin-top:8px;padding:9px 12px;border:1px dashed #cbd5e1;border-radius:11px;background:#f8fafc;color:#1f3864;font:inherit;font-size:13px;font-weight:800;cursor:pointer}
.gk-fold-btn:hover{background:#eef2ff;border-color:#a5b4fc}
.gk-fold-btn small{color:#64748b;font-weight:700}
.gk-fold.is-folded .gk-fold-btn{margin-top:-6px;position:relative}
@media(max-width:1200px){.gk-ed{grid-template-columns:1fr}.gk-ed-prev{position:static;max-height:none}}
CSS;

/**
 * The editor's script: clauses (add, move, delete, auto-grow, numbering),
 * placeholder chips, the live preview (posted as action=preview to the
 * form's own page, answered with {ok, html, end, duration, error}), and a
 * warning before leaving with unsaved changes.
 */
$gkEdJs = <<<'JS'
(function () {
    const form = document.getElementById('gkForm');
    if (!form) return;
    const list = document.getElementById('gkClauses');
    const prev = document.getElementById('gkPreview');
    const prevBox = prev ? prev.closest('.gk-ed-prev') : null;
    const status = document.getElementById('gkPrevStatus');
    let lastBox = null, dirty = false, timer = null, seq = 0;

    const grow = t => { t.style.height = 'auto'; t.style.height = (t.scrollHeight + 2) + 'px'; };
    function renumber() {
        const items = list.querySelectorAll('.gk-cl');
        items.forEach((li, i) => { li.querySelector('.n').textContent = i + 1; });
        const cnt = document.querySelector('.gk-cl-count');
        if (cnt) cnt.textContent = items.length + ' خاڵ';
    }
    function clauseItem(text) {
        const li = document.createElement('li');
        li.className = 'gk-cl';
        li.innerHTML = '<span class="n"></span><textarea name="clauses[]" rows="2" class="form-control"></textarea>'
            + '<span class="t"><button type="button" data-cl="up" title="بەرزکردنەوە"><i class="fas fa-arrow-up"></i></button>'
            + '<button type="button" data-cl="down" title="نزمکردنەوە"><i class="fas fa-arrow-down"></i></button>'
            + '<button type="button" data-cl="del" class="del" title="سڕینەوە"><i class="fas fa-xmark"></i></button></span>';
        li.querySelector('textarea').value = text;
        return li;
    }
    function changed() {
        dirty = true;
        if (!prev) return;
        clearTimeout(timer);
        timer = setTimeout(refresh, 380);
    }
    async function refresh() {
        const mine = ++seq;
        const fd = new FormData(form);
        fd.set('action', 'preview');
        prevBox && prevBox.classList.add('is-busy');
        try {
            const r = await fetch(form.dataset.preview || location.href, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } });
            const j = await r.json();
            if (mine !== seq) return;
            if (j.ok) {
                prev.innerHTML = j.html;
                status.textContent = 'نوێکرایەوە'; status.classList.remove('err');
                document.dispatchEvent(new CustomEvent('gk:preview', { detail: j }));
            } else {
                status.textContent = j.error || 'هەڵە'; status.classList.add('err');
            }
        } catch (e) {
            if (mine === seq) { status.textContent = 'پێشبینین نەکرا'; status.classList.add('err'); }
        } finally {
            if (mine === seq && prevBox) prevBox.classList.remove('is-busy');
        }
    }
    window.gkRefreshPreview = changed;

    if (list) {
        list.querySelectorAll('textarea').forEach(grow);
        renumber();
        list.addEventListener('input', e => { if (e.target.tagName === 'TEXTAREA') grow(e.target); });
        list.addEventListener('focusin', e => { if (e.target.tagName === 'TEXTAREA') lastBox = e.target; });
        list.addEventListener('click', e => {
            const b = e.target.closest('[data-cl]');
            if (!b) return;
            const li = b.closest('.gk-cl');
            if (b.dataset.cl === 'up' && li.previousElementSibling) list.insertBefore(li, li.previousElementSibling);
            else if (b.dataset.cl === 'down' && li.nextElementSibling) list.insertBefore(li.nextElementSibling, li);
            else if (b.dataset.cl === 'del') {
                if (list.children.length <= 1) { alert('گرێبەست دەبێت لانیکەم یەک خاڵی هەبێت'); return; }
                const t = li.querySelector('textarea').value.trim();
                if (t && !confirm('ئەم خاڵە بسڕدرێتەوە؟\n\n' + t.slice(0, 120))) return;
                li.remove();
            }
            renumber(); changed();
        });
        document.getElementById('gkAddClause').addEventListener('click', () => {
            if (typeof setFold === 'function') setFold(false);
            const li = clauseItem('');
            li.classList.add('is-new');
            list.appendChild(li);
            renumber();
            const t = li.querySelector('textarea');
            grow(t); t.focus();
            li.scrollIntoView({ block: 'center', behavior: 'smooth' });
        });
        document.getElementById('gkResetClauses').addEventListener('click', () => {
            if (!confirm('هەموو خاڵەکان دەگەڕێنەوە بۆ دەقی بنەڕەت و گۆڕانکارییەکانی ئێرە دەچن. بەردەوام بیت؟')) return;
            const tpl = JSON.parse(document.getElementById('gkTemplateClauses').textContent || '[]');
            list.innerHTML = '';
            tpl.forEach(t => list.appendChild(clauseItem(t)));
            list.querySelectorAll('textarea').forEach(grow);
            renumber(); changed();
        });
    }
    // the folded wording (the editor): a glimpse of the clauses, all of it on a click
    const fold = document.getElementById('gkFold');
    function setFold(on) {
        if (!fold) return;
        fold.classList.toggle('is-folded', on);
        const n = list ? list.querySelectorAll('.gk-cl').length : 0;
        fold.querySelector('[data-fold]').innerHTML = on
            ? '<i class="fas fa-chevron-down"></i> پیشاندانی هەموو دەقەکە <small>(' + n + ' خاڵ)</small>'
            : '<i class="fas fa-chevron-up"></i> شاردنەوەی دەق';
        if (!on && list) list.querySelectorAll('textarea').forEach(grow);
    }
    if (fold) {
        setFold(fold.classList.contains('is-folded'));
        fold.addEventListener('click', e => {
            if (e.target.closest('[data-fold]')) {
                const folding = !fold.classList.contains('is-folded');
                setFold(folding);
                if (folding) fold.closest('.hr-sheet').scrollIntoView({ block: 'nearest', behavior: 'smooth' });
            } else if (fold.classList.contains('is-folded') && e.target.closest('.gk-fold-body')) {
                setFold(false);
            }
        });
        fold.addEventListener('focusin', () => { if (fold.classList.contains('is-folded')) setFold(false); });
    }
    // as the template, or changed for this contract
    const stateEl = document.getElementById('gkTextState');
    const norm = t => String(t).replace(/\s+/g, ' ').trim();
    function textState() {
        if (!stateEl || !list) return;
        const tpl = JSON.parse(document.getElementById('gkTemplateClauses').textContent || '[]').map(norm);
        const cur = Array.from(list.querySelectorAll('textarea')).map(t => norm(t.value)).filter(Boolean);
        const same = cur.length === tpl.length && cur.every((v, i) => v === tpl[i]);
        stateEl.innerHTML = '';
        stateEl.append(cur.length + ' خاڵ · ' + (same ? 'وەک دەقی بنەڕەت' : 'بۆ ئەم گرێبەستە دەستکاری کراوە'));
        stateEl.classList.toggle('is-mod', !same);
        if (fold && fold.classList.contains('is-folded')) setFold(true);
    }
    textState();
    if (list) { list.addEventListener('input', textState); new MutationObserver(textState).observe(list, { childList: true }); }

    // a placeholder goes where the cursor was, in the last clause box (or the intro / title)
    form.addEventListener('focusin', e => { if (e.target.matches('textarea, input[name=intro]')) lastBox = e.target; });
    document.querySelectorAll('.gk-chip-tok').forEach(b => b.addEventListener('mousedown', e => e.preventDefault()));
    document.querySelectorAll('.gk-chip-tok').forEach(b => b.addEventListener('click', () => {
        const t = lastBox && document.body.contains(lastBox) ? lastBox : (list && list.querySelector('textarea:last-of-type'));
        if (!t) return;
        const tok = '{' + b.dataset.tok + '}';
        const s = t.selectionStart ?? t.value.length, en = t.selectionEnd ?? t.value.length;
        t.value = t.value.slice(0, s) + tok + t.value.slice(en);
        t.focus();
        t.selectionStart = t.selectionEnd = s + tok.length;
        if (t.tagName === 'TEXTAREA') grow(t);
        changed();
    }));

    form.addEventListener('input', changed);
    form.addEventListener('change', changed);
    form.addEventListener('submit', () => { dirty = false; });
    window.addEventListener('beforeunload', e => { if (dirty) { e.preventDefault(); e.returnValue = ''; } });
    window.gkMarkClean = () => { dirty = false; };
})();
JS;

/**
 * The «گرێبەستەکان» tab of an employee's profile: the contract in force with
 * its term as a bar, a word when it is ending or has ended, and every
 * contract the employee has had, newest first.
 */
function gk_profile_section(array $emp, array $contracts, bool $canManage, bool $canPay): void
{
    $id = (int)$emp['id'];
    $return = APP_URL . '/hr/employee.php?id=' . $id . '#contracts';
    $cur = HrContract::current($contracts);
    $byId = array_column($contracts, null, 'id');
    $newUrl = APP_URL . '/hr/contract-edit.php?employee_id=' . $id;
    ?>
<div class="gk-pf-bar">
    <div class="gk-pf-title"><i class="fas fa-file-signature"></i> گرێبەستەکانی <?= hr_esc($emp['full_name']) ?> <span class="cnt"><?= count($contracts) ?></span></div>
    <span class="sp"></span>
    <a class="gk-btn" href="<?= APP_URL ?>/hr/contract-pdf.php?blank=1" target="_blank"><i class="fas fa-file"></i> گرێبەستی بەتاڵ</a>
    <?php if ($canManage): ?><a class="btn btn-primary btn-sm" href="<?= hr_esc($newUrl) ?>"><i class="fas fa-plus"></i> گرێبەستی نوێ</a><?php endif; ?>
</div>

<?php if (!$contracts): ?>
<div class="gk-pf-empty">
    <div class="ic"><i class="fas fa-file-signature"></i></div>
    <h3>هێشتا هیچ گرێبەستێک بۆ ئەم کارمەندە نەنووسراوە</h3>
    <p>گرێبەستێکی نوێ بە دەقی گرێبەستی کلینیک دەنووسرێت؛ ناو، موبایل، پۆست، مووچە و کاتژمێرەکانی کار لە پڕۆفایل و شەفتەکەیەوە خۆکار پڕ دەبنەوە.</p>
    <?php if ($canManage): ?><a class="btn btn-primary" href="<?= hr_esc($newUrl) ?>"><i class="fas fa-plus"></i> نووسینی گرێبەستی نوێ</a><?php endif; ?>
</div>
<?php return; endif; ?>

<?php if ($cur):
    $state = HrContract::state($cur);
    $left = HrContract::daysLeft($cur);
    $pct = HrContract::progress($cur);
    [$sl, $sc] = HrContract::STATES[$state];
    if (in_array($state, ['expiring', 'expired'], true)): ?>
<div class="gk-pf-alert <?= $state ?>">
    <i class="fas <?= $state === 'expired' ? 'fa-circle-exclamation' : 'fa-bell' ?>"></i>
    <div><b><?= $state === 'expired' ? 'گرێبەستەکە ' . abs($left) . ' ڕۆژ لەمەوبەر بەسەرچووە' : 'گرێبەستەکە ' . $left . ' ڕۆژی تر کۆتایی دێت' ?></b>
        <small>کۆتایی: <bdi dir="ltr"><?= hr_esc($cur['end_date']) ?></bdi><?= (int)$cur['renewal_notice_months'] > 0 ? ' · بەپێی خاڵی ١٧، نوێکردنەوە ' . (int)$cur['renewal_notice_months'] . ' مانگ پێش کۆتایی ڕێک دەخرێت' : '' ?></small></div>
    <?php if ($canManage && $cur['status'] === 'active'): ?><span class="sp"></span><?= gk_renew_button($cur) ?><?php endif; ?>
</div>
    <?php endif; ?>

<div class="gk-pf-card" style="--c:<?= $sc ?>">
    <div class="gk-pf-card-h">
        <div>
            <div class="no"><bdi dir="ltr"><?= hr_esc($cur['contract_no']) ?></bdi> <?= gk_state_chip($cur) ?></div>
            <div class="ttl"><?= hr_esc($cur['title']) ?> · <?= hr_esc(HrContract::DURATION_TYPES[$cur['duration_type']] ?? '') ?></div>
        </div>
        <span class="sp"></span>
        <?= gk_actions($cur, $canManage, $return) ?>
    </div>
    <?php if ($cur['status'] !== 'draft'): ?>
    <div class="gk-pf-term">
        <div class="ends"><span><bdi dir="ltr"><?= hr_esc($cur['start_date']) ?></bdi></span><span class="mid"><?= $state === 'upcoming' ? 'هێشتا دەستی پێنەکردووە' : ($left >= 0 ? '<b>' . $left . '</b> ڕۆژ ماوە · ' . $pct . '٪ تێپەڕیوە' : 'بەسەرچووە') ?></span><span><bdi dir="ltr"><?= hr_esc($cur['end_date']) ?></bdi></span></div>
        <div class="bar"><i style="width:<?= $pct ?>%"></i></div>
    </div>
    <?php else: ?>
    <div class="gk-pf-draft"><i class="fas fa-pen-ruler"></i> ڕەشنووسە — دوای واژووکردن «چالاککردن» دابگرە. ماوە: <bdi dir="ltr"><?= hr_esc($cur['start_date']) ?></bdi> ← <bdi dir="ltr"><?= hr_esc($cur['end_date']) ?></bdi></div>
    <?php endif; ?>
    <dl class="gk-pf-facts">
        <div><dt>ناونیشانی کار</dt><dd><?= hr_esc($cur['position'] ?: '—') ?></dd></div>
        <div><dt>ماوە</dt><dd><?= hr_esc(HrContract::durationText($cur)) ?></dd></div>
        <?php if ($canPay): ?>
        <div><dt>مووچەی مانگانە</dt><dd dir="ltr"><?= $cur['salary'] !== null ? hr_money($cur['salary']) . ' IQD' : '—' ?></dd></div>
        <div><dt>کاتژمێر / نرخی کاتژمێر</dt><dd dir="ltr"><?= $cur['hours'] !== null ? rtrim(rtrim(number_format((float)$cur['hours'], 2), '0'), '.') : '—' ?> / <?= $cur['hourly_rate'] !== null ? hr_money($cur['hourly_rate']) : '—' ?></dd></div>
        <?php endif; ?>
        <div><dt>ئاگادارکردنەوەی دەستلەکارکێشانەوە</dt><dd><?= $cur['notice_months'] !== null ? (int)$cur['notice_months'] . ' مانگ' : '—' ?></dd></div>
        <div><dt>چالاک بووە لە</dt><dd dir="ltr"><?= hr_esc($cur['signed_at'] ?: '—') ?></dd></div>
    </dl>
    <?= gk_signatures_panel($cur, $canManage) ?>
</div>
<?php elseif ($canManage): ?>
<div class="gk-pf-alert expired">
    <i class="fas fa-circle-exclamation"></i>
    <div><b>ئێستا هیچ گرێبەستێکی چالاکی نییە</b><small>گرێبەستە پێشووەکانی لە خوارەوەن</small></div>
    <span class="sp"></span><a class="gk-btn is-go" href="<?= hr_esc($newUrl) ?>"><i class="fas fa-plus"></i> گرێبەستی نوێ</a>
</div>
<?php endif; ?>

<div class="gk-pf-hist">
    <div class="gk-pf-hist-h"><i class="fas fa-clock-rotate-left"></i> مێژووی گرێبەستەکان</div>
    <ol class="gk-tl">
    <?php foreach ($contracts as $c):
        $s = HrContract::state($c);
        $from = $c['renewed_from_id'] ? ($byId[$c['renewed_from_id']] ?? null) : null; ?>
        <li style="--c:<?= HrContract::STATES[$s][1] ?>" class="<?= $cur && (int)$cur['id'] === (int)$c['id'] ? 'is-cur' : '' ?>">
            <span class="dot"></span>
            <div class="body">
                <div class="row1"><b><bdi dir="ltr"><?= hr_esc($c['contract_no']) ?></bdi></b> <?= gk_state_chip($c) ?> <?= gk_sig_marks($c) ?>
                    <?php if ($from): ?><span class="from"><i class="fas fa-rotate"></i> نوێکردنەوەی <bdi dir="ltr"><?= hr_esc($from['contract_no']) ?></bdi></span><?php endif; ?></div>
                <div class="row2"><?= gk_term($c) ?><?= $c['position'] ? ' · ' . hr_esc($c['position']) : '' ?><?= $canPay && $c['salary'] !== null ? ' · <bdi dir="ltr">' . hr_money($c['salary']) . '</bdi> IQD' : '' ?></div>
                <?php if ($c['status'] === 'terminated'): ?><div class="row3"><i class="fas fa-ban"></i> هەڵوەشێنرایەوە لە <bdi dir="ltr"><?= hr_esc($c['terminated_at']) ?></bdi><?= $c['termination_reason'] ? ' — ' . hr_esc($c['termination_reason']) : '' ?></div><?php endif; ?>
                <?php if ($c['notes']): ?><div class="row3"><i class="fas fa-note-sticky"></i> <?= hr_esc($c['notes']) ?></div><?php endif; ?>
            </div>
            <?= gk_actions($c, $canManage, $return, true) ?>
        </li>
    <?php endforeach; ?>
    </ol>
</div>
<?php
    gk_dialogs($return);
}

$gkCss .= <<<CSS
.gk-pf-bar{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:12px}
.gk-pf-bar .sp,.gk-pf-alert .sp,.gk-pf-card-h .sp{flex:1}
.gk-pf-title{font-weight:800;color:#1f3864;font-size:15px;display:flex;align-items:center;gap:8px}
.gk-pf-title .cnt{background:#e2e8f0;color:#475569;border-radius:9px;padding:0 8px;font-size:12px;line-height:20px}
.gk-pf-empty{background:#fff;border:2px dashed #dbe3ec;border-radius:16px;padding:34px 20px;text-align:center}
.gk-pf-empty .ic{width:64px;height:64px;margin:0 auto 12px;border-radius:18px;background:#eef2ff;color:#4338ca;display:grid;place-items:center;font-size:26px}
.gk-pf-empty h3{margin:0 0 6px;font-size:16px;color:#1f3864}
.gk-pf-empty p{margin:0 auto 16px;max-width:520px;color:#64748b;font-size:13px;line-height:1.8}
.gk-pf-alert{display:flex;align-items:center;gap:12px;flex-wrap:wrap;border-radius:12px;padding:11px 14px;margin-bottom:12px;border:1px solid}
.gk-pf-alert>i{font-size:20px}
.gk-pf-alert b{display:block;font-size:14px}
.gk-pf-alert small{font-size:12px;opacity:.85}
.gk-pf-alert.expiring{background:#fffbeb;border-color:#fde68a;color:#92400e}
.gk-pf-alert.expired{background:#fef2f2;border-color:#fecaca;color:#991b1b}
.gk-pf-card{background:#fff;border:1px solid #e5e7eb;border-radius:14px;padding:16px 18px;margin-bottom:14px;border-top:4px solid var(--c)}
.gk-pf-card-h{display:flex;gap:12px;align-items:flex-start;flex-wrap:wrap}
.gk-pf-card-h .no{font-size:17px;font-weight:800;color:#1f3864;display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.gk-pf-card-h .ttl{font-size:12.5px;color:#64748b;margin-top:2px}
.gk-pf-term{margin:14px 0 4px}
.gk-pf-term .ends{display:flex;justify-content:space-between;align-items:center;font-size:12.5px;color:#475569;font-weight:700;margin-bottom:6px;gap:8px}
.gk-pf-term .mid{color:var(--c)}
.gk-pf-term .bar{height:9px;background:#eef2f7;border-radius:99px;overflow:hidden}
.gk-pf-term .bar i{display:block;height:100%;background:var(--c);border-radius:99px}
.gk-pf-draft{margin:12px 0 2px;background:#f8fafc;border:1px dashed #cbd5e1;border-radius:10px;padding:9px 12px;font-size:13px;color:#475569}
.gk-pf-facts{display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:10px 18px;margin:14px 0 0}
.gk-pf-facts dt{font-size:11.5px;color:#94a3b8;font-weight:700}
.gk-pf-facts dd{margin:2px 0 0;font-weight:800;color:#1e293b;font-size:13.5px;text-align:right}
.gk-pf-hist{background:#fff;border:1px solid #e5e7eb;border-radius:14px;padding:14px 18px}
.gk-pf-hist-h{font-weight:800;color:#0f766e;font-size:13.5px;margin-bottom:10px;display:flex;align-items:center;gap:8px}
.gk-tl{list-style:none;margin:0;padding:0;position:relative}
.gk-tl li{display:flex;gap:12px;align-items:flex-start;padding:10px 0;position:relative;border-bottom:1px solid #f1f5f9}
.gk-tl li:last-child{border-bottom:0}
.gk-tl li::before{content:"";position:absolute;inset-inline-start:7px;top:0;bottom:0;width:2px;background:#e2e8f0}
.gk-tl li:first-child::before{top:18px}
.gk-tl li:last-child::before{bottom:calc(100% - 18px)}
.gk-tl .dot{width:16px;height:16px;border-radius:50%;background:#fff;border:4px solid var(--c);flex:none;margin-top:3px;position:relative;z-index:1}
.gk-tl li.is-cur .dot{box-shadow:0 0 0 4px color-mix(in srgb,var(--c) 22%,transparent)}
.gk-tl .body{flex:1;min-width:0}
.gk-tl .row1{display:flex;align-items:center;gap:8px;flex-wrap:wrap;color:#1f3864}
.gk-tl .row2{font-size:12.5px;color:#475569;margin-top:3px}
.gk-tl .row3{font-size:12px;color:#64748b;margin-top:3px}
.gk-tl .from{font-size:11.5px;color:#6d28d9;font-weight:700}
CSS;

$gkCss .= <<<CSS
/* signing: the dialog */
.gk-sg{margin:auto;inset:0;border:0;padding:0;border-radius:20px;width:min(980px,96vw);max-height:96vh;box-shadow:0 30px 80px rgba(15,23,42,.35);direction:rtl;overflow:hidden;display:none;flex-direction:column}
.gk-sg[open]{display:flex;animation:gkSgIn .22s cubic-bezier(.2,.8,.2,1)}
@keyframes gkSgIn{from{opacity:0;transform:translateY(14px) scale(.98)}to{opacity:1;transform:none}}
.gk-sg::backdrop{background:rgba(15,23,42,.55);backdrop-filter:blur(3px)}
.gk-sg-h{display:flex;align-items:center;gap:12px;padding:14px 18px;color:#fff;background:linear-gradient(120deg,#1f3864,#0f766e)}
.gk-sg-h .ic{width:42px;height:42px;border-radius:12px;background:rgba(255,255,255,.16);display:grid;place-items:center;font-size:19px}
.gk-sg-h b{display:block;font-size:17px}
.gk-sg-h .sub{opacity:.85;font-size:12.5px}
.gk-sg-h .x{margin-inline-start:auto;width:36px;height:36px;border-radius:10px;border:0;background:rgba(255,255,255,.14);color:#fff;cursor:pointer;font-size:16px}
.gk-sg-h .x:hover{background:rgba(255,255,255,.26)}
.gk-sg-agree{display:flex;align-items:center;gap:8px;flex-wrap:wrap;padding:11px 18px;background:#f0f7ff;border-bottom:1px solid #dbe7f6;color:#1f3864;font-size:13.5px;line-height:1.7}
.gk-sg-agree>i{color:#0f766e}
.gk-sg-agree .pdf{margin-inline-start:auto;font-size:12.5px;font-weight:700;color:#0b5cad;text-decoration:none;white-space:nowrap}
.gk-sg-pad{position:relative;margin:16px 18px 0;height:min(46vh,380px);min-height:220px;border-radius:16px;border:1.5px solid #dbe3ec;
    background:#fffdf8 radial-gradient(circle,#e7e2d6 1px,transparent 1.2px) 0 0/22px 22px;box-shadow:inset 0 2px 10px rgba(15,23,42,.05)}
.gk-sg-pad canvas{position:absolute;inset:0;width:100%;height:100%;cursor:crosshair;touch-action:none;border-radius:16px;z-index:2}
.gk-sg-pad .hint{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;gap:10px;color:#b8b2a3;font-size:clamp(15px,2.2vw,22px);font-weight:800;pointer-events:none;transition:opacity .2s}
.gk-sg-pad.has-ink .hint{opacity:0}
.gk-sg-pad .base{position:absolute;right:8%;left:8%;bottom:26%;border-bottom:2px solid #cfc7b5;pointer-events:none}
.gk-sg-pad .base span{position:absolute;right:-4px;bottom:2px;color:#a39a86;font-size:20px;font-weight:800}
.gk-sg-pad .stamp{position:absolute;inset:0;z-index:3;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:6px;background:rgba(240,253,244,.86);border-radius:16px;
    color:#15803d;opacity:0;pointer-events:none;transition:opacity .25s}
.gk-sg-pad .stamp i{font-size:58px;transform:scale(.4);transition:transform .45s cubic-bezier(.2,1.6,.4,1)}
.gk-sg-pad .stamp b{font-size:22px}
.gk-sg-pad .stamp small{font-size:14px;font-weight:700;color:#166534}
.gk-sg-pad.is-done .stamp{opacity:1;pointer-events:auto}
.gk-sg-pad.is-done .stamp i{transform:scale(1)}
.gk-sg-tools{display:flex;align-items:center;gap:12px;flex-wrap:wrap;padding:12px 18px}
.gk-sg-tools .grp{display:inline-flex;gap:6px;background:#f1f5f9;border-radius:12px;padding:4px}
.gk-sg-tools .sw{width:30px;height:30px;border-radius:50%;border:3px solid #fff;background:var(--s);cursor:pointer;box-shadow:0 0 0 1px #cbd5e1}
.gk-sg-tools .sw.on{box-shadow:0 0 0 2px var(--s)}
.gk-sg-tools .wd{width:34px;height:30px;border:0;border-radius:9px;background:transparent;cursor:pointer;display:grid;place-items:center}
.gk-sg-tools .wd i{width:var(--d);height:var(--d);border-radius:50%;background:#334155}
.gk-sg-tools .wd.on{background:#fff;box-shadow:0 1px 4px rgba(15,23,42,.15)}
.gk-sg-tools .sp,.gk-sg-f .sp{flex:1}
.gk-sg-tools .tb{display:inline-flex;align-items:center;gap:6px;height:34px;padding:0 12px;border-radius:10px;border:1px solid #dbe3ec;background:#fff;color:#334155;font:inherit;font-size:13px;font-weight:700;cursor:pointer}
.gk-sg-tools .tb:hover{background:#f8fafc}
.gk-sg-f{display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding:12px 18px;border-top:1px solid #eef2f5;background:#f8fafc}
.gk-sg-f .when{font-size:12.5px;color:#64748b;font-weight:700}
.gk-sg-f .err{color:#b91c1c;font-size:13px;font-weight:700}
@media(max-width:640px){.gk-sg{width:100vw;max-width:100vw;height:100dvh;max-height:100dvh;border-radius:0}.gk-sg-pad{flex:1;height:auto}}
@media(prefers-reduced-motion:reduce){.gk-sg[open],.gk-sg-pad .stamp i{animation:none;transition:none}}
/* signing: the boxes on the profile */
.gk-sigs-wrap{margin-top:16px;border-top:1px dashed #e2e8f0;padding-top:14px}
.gk-sigs-h{display:flex;align-items:center;gap:8px;font-weight:800;color:#1f3864;font-size:13.5px;margin-bottom:10px;flex-wrap:wrap}
.gk-sigs-n{font-size:12px;font-weight:700;color:#64748b;margin-inline-start:4px}
.gk-sigs-n .ok{color:#15803d}
.gk-sigs{display:grid;grid-template-columns:1fr 1fr;gap:12px}
.gk-sig{border:1px solid #e2e8f0;border-radius:14px;overflow:hidden;background:#fff;display:flex;flex-direction:column}
.gk-sig.is-done{border-color:#bbf7d0}
.gk-sig-h{display:flex;align-items:center;justify-content:space-between;gap:8px;padding:8px 12px;background:#f8fafc;font-weight:800;font-size:13px;color:#1f3864}
.gk-sig.is-done .gk-sig-h{background:#f0fdf4}
.gk-sig-h small{color:#94a3b8;font-weight:700}
.gk-sig-h .st{font-size:11.5px;color:#94a3b8}
.gk-sig-h .st.ok{color:#15803d}
.gk-sig-b{height:118px;display:grid;place-items:center;padding:8px;background:#fffdf8}
.gk-sig-b img{max-height:100px;max-width:100%;mix-blend-mode:multiply}
.gk-sig-b.none{color:#e2e8f0;font-size:34px}
.gk-sig-f{display:flex;align-items:center;gap:8px;padding:8px 12px;border-top:1px dotted #cbd5e1;font-size:12.5px}
.gk-sig-f small{color:#64748b}
.gk-sig-f .sp{flex:1}
.gk-mini{width:30px;height:28px;border-radius:8px;border:1px solid #dbe3ec;background:#fff;color:#475569;cursor:pointer;font-size:12px}
.gk-mini:hover{background:#f1f5f9}
.gk-mini.is-end{color:#b91c1c;border-color:#fecaca}
.gk-sig-btn{flex:1;min-height:160px;margin:10px;border:2px dashed #c7d2fe;border-radius:12px;background:#fafbff;color:#4338ca;cursor:pointer;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:4px;font:inherit;transition:background .15s,border-color .15s,transform .15s}
.gk-sig-btn i{font-size:30px}
.gk-sig-btn b{font-size:15px}
.gk-sig-btn small{color:#6366f1;font-weight:600}
.gk-sig-btn:hover{background:#eef2ff;border-color:#818cf8}
.gk-sig-btn:active{transform:scale(.98)}
.gk-marks{display:inline-flex;gap:3px;font-size:12px;color:#e2e8f0}
.gk-marks .on{color:#15803d}
@media(max-width:700px){.gk-sigs{grid-template-columns:1fr}}
CSS;
