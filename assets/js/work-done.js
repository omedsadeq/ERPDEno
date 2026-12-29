/**
 * ئیشی تەواوبوو — the ✓ on the case page (cases/view.php) and on the treatment
 * plan (treatment-plans/_view_script.php), which says through use() where its
 * own ticks go and how its answer is shown.
 *
 * The doctor (or an admin) marks a piece of work as done: on the receipt's row
 * (.wd-pill, cases/partials/invoice_pane.php) or on the tooth's card
 * (tooth-art.js toothWorkPopover). It says nothing about money, so it works on
 * a receipt already sent and on a closed case.
 *
 * The page's own feeds (toothTreatmentMap, serviceTreatmentRows) are the one
 * truth here: every answer refreshes them, renderSmartChart() redraws the
 * chart, and paint() the pills. The receipt's HTML is never swapped for a ✓ —
 * a half-typed quick-entry row stays as it is.
 */
const WorkDone = (function () {
    let queue = Promise.resolve();
    let page = {
        send(ids, on) {
            const fd = new FormData();
            fd.set('csrf_token', CSRF_TOKEN);
            fd.set('action', 'set_treatment_done');
            fd.set('ajax', '1');
            fd.set('done', on ? '1' : '0');
            ids.forEach(id => fd.append('treatment_ids[]', id));
            return fetch(window.location.href, { method: 'POST', body: fd, headers: { 'X-Requested-With': 'XMLHttpRequest' } }).then(r => r.json());
        },
        apply(d) {
            if (d.revision) currentLiveRevision = d.revision;
            toothTreatmentMap = d.tooth_map;
            serviceTreatmentRows = d.service_treatments;
            renderSmartChart();                   // paints the pills and the open card too
        }
    };

    /** Every live row of the case, whether it sits on a tooth or not. */
    function rows() {
        const all = (serviceTreatmentRows || []).slice();
        Object.values(toothTreatmentMap || {}).forEach(d => all.push(...(d.treatments || [])));
        return all.filter(t => t.status !== 'cancelled');
    }
    function pick(ids) {
        const want = new Set(ids.map(Number));
        return rows().filter(t => want.has(Number(t.id)));
    }
    const idsOf = pill => String(pill.dataset.workDone || '').split(',').map(Number).filter(Boolean);
    const day = t => String(t.done_at || '').slice(0, 10).replace(/-/g, '/');

    /** A pill's look for its rows — the same three states the server draws. */
    function paintPill(pill) {
        const list = pick(idsOf(pill));
        if (!list.length) return;              // the rows changed under it; the pane's own refresh follows
        const d = workDoneCount(list), all = d.n === d.of;
        pill.classList.toggle('is-done', all);
        pill.classList.toggle('is-part', d.n > 0 && !all);
        if (pill.tagName === 'BUTTON') pill.setAttribute('aria-pressed', all ? 'true' : (d.n ? 'mixed' : 'false'));
        const last = list.filter(t => t.done_at).sort((a, b) => (a.done_at < b.done_at ? 1 : -1))[0];
        // the day it was marked is written beside «تەواو بوو» (cases/partials/work_rows.php draws the same)
        pill.querySelector('.wd-label').innerHTML = all
            ? 'تەواو بوو' + (last ? ` <bdi class="wd-day">${day(last)}</bdi>` : '')
            : (d.n ? `<bdi>${d.n}/${d.of}</bdi> تەواو` : 'تەواو بوو؟');
        pill.title = last ? 'تەواو بوو — ' + [day(last), last.done_by_name].filter(Boolean).join(' · ') : 'ئەم ئیشە تەواو بوو';
    }

    /** «3 لە 7 ئیش تەواو بووە» over the chart; nothing until something is marked. */
    function paintProgress() {
        const el = document.getElementById('workDoneProgress');
        if (!el) return;
        const d = workDoneCount(rows());
        el.hidden = !d.n;
        if (!d.n) return;
        el.innerHTML = `<span>${d.n === d.of ? `هەموو ئیشەکان تەواون (${d.of})` : `${d.n} لە ${d.of} ئیش تەواو بووە`}</span>`
            + `<span class="wd-progress-bar" aria-hidden="true"><i style="width:${Math.round(d.n * 100 / d.of)}%"></i></span>`;
    }

    function paint() {
        document.querySelectorAll('.wd-pill[data-work-done]').forEach(paintPill);
        paintProgress();
        refreshToothWorkPopover();
    }

    /** Ticks are saved one after another: a quick second one waits its turn, it is not lost. */
    function toggle(ids, on) {
        if (!CAN_MARK_WORK_DONE || !ids.length) return queue;
        const waiting = [...document.querySelectorAll('.tw-pop .wd-all')].concat(
            [...document.querySelectorAll('.tw-pop [data-tw-done]')].filter(b => ids.includes(Number(b.dataset.twDone))),
            [...document.querySelectorAll('.wd-pill[data-work-done]')].filter(p => idsOf(p).some(id => ids.includes(id))));
        waiting.forEach(el => el.setAttribute('aria-busy', 'true'));
        queue = queue.then(() => save(ids, on)).finally(() => waiting.forEach(el => el.removeAttribute('aria-busy')));
        return queue;
    }

    function save(ids, on) {
        return page.send(ids, on)
            .then(d => {
                if (!d.success) { toast('error', d.message || d.error || 'هەڵەیەک ڕوویدا'); return; }
                holdToothWorkPopover(() => page.apply(d));
            })
            .catch(() => toast('error', 'هەڵەیەک ڕوویدا لە پەیوەندیکردن'));
    }

    /** One job toggles at once; a row of several teeth opens them, tooth by tooth. */
    function pill(btn) {
        const list = pick(idsOf(btn));
        if (list.length === 1) { toggle([Number(list[0].id)], !list[0].done_at); return; }
        if (list.length > 1) openTeeth(btn, idsOf(btn));
    }

    function openTeeth(btn, ids) {
        closeToothWorkPopover();
        const box = document.createElement('div');
        box.className = 'tw-pop';
        box.setAttribute('role', 'dialog');
        const name = pick(ids)[0].treatment_name;
        box.setAttribute('aria-label', name);
        box.innerHTML = `<div class="tw-head"><b>${escapeHtml(name)}</b><span>کام ددان تەواو بوو؟</span>`
            + `<button type="button" class="tw-x" aria-label="داخستن">&times;</button></div><div class="tw-list"></div>`
            + '<button type="button" class="wd-all"></button>';
        box.twRefresh = () => {
            const list = pick(ids);
            if (!list.length) { box.remove(); return; }
            // the table was drawn anew under the card: its button is another one now
            if (!btn.isConnected) box.twAnchor = btn = document.querySelector('.wd-pill[data-work-done="' + ids.join(',') + '"]') || btn;
            const held = box.contains(document.activeElement) ? document.activeElement.dataset.twDone : null;
            box.querySelector('.tw-list').innerHTML = list.map(t => {
                const on = !!t.done_at, fdi = Number(t.tooth_number);
                const label = fdi ? 'ددان ' + (palmerNumbers[fdi] || fdi % 10) : t.treatment_name;
                return `<div class="tw-row" style="--tw:${chartTintOf(t)}"><span class="tw-name">${escapeHtml(label)}`
                    + (fdi ? `<small>${escapeHtml(toothNames[fdi] || '')}</small>` : '')
                    + (on ? `<small class="tw-done-by">تەواو بوو · ${escapeHtml([day(t), t.done_by_name].filter(Boolean).join(' · '))}</small>` : '') + '</span>'
                    + `<button type="button" class="tw-done${on ? ' is-on' : ''}" data-tw-done="${Number(t.id)}" aria-pressed="${on}" aria-label="${escapeHtml(label)} تەواو بوو"><i class="fas fa-check"></i></button></div>`;
            }).join('');
            const d = workDoneCount(list), all = d.n === d.of, foot = box.querySelector('.wd-all');
            foot.classList.toggle('is-off', all);
            foot.textContent = all ? 'لابردنی ✓ لە هەموویان' : 'هەموویان تەواو بوون';
            if (held) { const b = box.querySelector('[data-tw-done="' + held + '"]'); if (b) b.focus({ preventScroll: true }); }
        };
        box.twRefresh();
        box.addEventListener('click', e => {
            const one = e.target.closest('[data-tw-done]');
            if (e.target.closest('.tw-x')) { box.remove(); btn.focus({ preventScroll: true }); return; }
            if (one) { toggle([Number(one.dataset.twDone)], one.getAttribute('aria-pressed') !== 'true'); return; }
            if (e.target.closest('.wd-all')) {
                const list = pick(ids), d = workDoneCount(list), on = d.n !== d.of;
                toggle(list.filter(t => !!t.done_at !== on).map(t => Number(t.id)), on);
            }
        });
        box.twAnchor = btn;
        document.body.appendChild(box);
        // under the button, or over it near the foot of the screen
        const r = btn.getBoundingClientRect(), w = box.offsetWidth, h = box.offsetHeight;
        const top = r.bottom + 6 + h > window.innerHeight - 8 ? Math.max(8, r.top - h - 6) : r.bottom + 6;
        const left = Math.min(Math.max(8, r.right - w), window.innerWidth - w - 8);
        box.style.top = (top + window.scrollY) + 'px';
        box.style.left = (left + window.scrollX) + 'px';
        requestAnimationFrame(() => box.classList.add('is-on'));
    }

    return { paint, pill, toggle, use: p => { page = p; } };
})();
