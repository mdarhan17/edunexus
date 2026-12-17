/* EduNexus — interface behaviour (no framework, Bootstrap 5 bundle only) */
(function () {
    'use strict';

    const EDX = window.EDX || { base: '', csrf: '', flashes: [] };
    const $ = (s, el = document) => el.querySelector(s);
    const $$ = (s, el = document) => Array.from(el.querySelectorAll(s));
    const root = document.documentElement;
    const api = (p) => EDX.base + '/' + p.replace(/^\//, '');
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    /* ------------------------------------------------------------ toasts */
    const ICONS = { success: 'check2-circle', error: 'x-octagon', warning: 'exclamation-triangle', info: 'info-circle' };
    const TITLES = { success: '', error: 'That didn’t work', warning: 'Heads up', info: '' };
    function toast(type, message, timeout = 5000) {
        type = ICONS[type] ? type : 'info';
        const stack = $('#toastStack');
        if (!stack) return;
        const el = document.createElement('div');
        el.className = 'toast-x ' + type;
        el.setAttribute('role', type === 'error' ? 'alert' : 'status');
        el.innerHTML = `<div class="t-icon"><i class="bi bi-${ICONS[type]}"></i></div>
            <div class="t-body">${TITLES[type] ? `<strong>${TITLES[type]}</strong>` : ''}${esc(message)}</div>
            <button class="t-close" type="button" aria-label="Dismiss"><i class="bi bi-x-lg"></i></button>
            <div class="t-bar" style="animation-duration:${timeout}ms"></div>`;
        stack.appendChild(el);
        const close = () => { el.classList.add('hide'); setTimeout(() => el.remove(), 200); };
        el.querySelector('.t-close').addEventListener('click', close);
        setTimeout(close, timeout);
    }
    window.toast = toast;
    (EDX.flashes || []).forEach((f, i) => setTimeout(() => toast(f.type, f.message, f.type === 'error' ? 7000 : 5000), 120 + i * 150));

    /* ------------------------------------------------------------ theme */
    function setTheme(t) {
        root.setAttribute('data-theme', t);
        root.setAttribute('data-bs-theme', t);
        try { localStorage.setItem('edx-theme', t); } catch (e) { }
        document.dispatchEvent(new CustomEvent('edx:theme', { detail: t }));
    }
    $$('[data-theme-toggle]').forEach((b) => b.addEventListener('click', () => setTheme(root.getAttribute('data-theme') === 'dark' ? 'light' : 'dark')));

    /* ------------------------------------------------------------ sidebar */
    $$('[data-sidebar-open]').forEach((b) => b.addEventListener('click', () => document.body.classList.add('sidebar-open')));
    $$('[data-sidebar-close]').forEach((b) => b.addEventListener('click', () => document.body.classList.remove('sidebar-open')));
    $$('[data-sidebar-collapse]').forEach((b) => b.addEventListener('click', () => {
        const c = root.classList.toggle('sidebar-collapsed');
        try { localStorage.setItem('edx-sidebar', c ? 'collapsed' : 'open'); } catch (e) { }
    }));
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') document.body.classList.remove('sidebar-open'); });
    const activeNav = $('.nav-item.active');
    if (activeNav) activeNav.scrollIntoView({ block: 'nearest' });

    /* ------------------------------------------------------------ confirm dialogs */
    const confirmEl = $('#confirmModal');
    let pendingForm = null;
    if (confirmEl && window.bootstrap) {
        const modal = bootstrap.Modal.getOrCreateInstance(confirmEl);
        document.addEventListener('submit', (e) => {
            const form = e.target;
            if (!form.matches('form[data-confirm]') || form.dataset.confirmed === '1') return;
            e.preventDefault();
            pendingForm = form;
            $('#confirmTitle').textContent = form.dataset.confirm || 'Are you sure?';
            $('#confirmText').textContent = form.dataset.confirmText || 'This action cannot be undone.';
            const ok = $('#confirmOk');
            ok.textContent = form.dataset.confirmButton || 'Delete';
            ok.className = 'btn ' + (form.dataset.confirmTone === 'primary' ? 'btn-primary' : 'btn-danger');
            modal.show();
        }, true);
        $('#confirmOk').addEventListener('click', () => {
            if (!pendingForm) return;
            pendingForm.dataset.confirmed = '1';
            modal.hide();
            if (pendingForm.requestSubmit) pendingForm.requestSubmit(); else pendingForm.submit();
        });
    }

    /* ------------------------------------------------------------ CRUD modals
       <div class="modal crud-modal" data-title-add="Add X" data-title-edit="Edit X">
       Trigger: <button data-bs-toggle="modal" data-bs-target="#m" data-record='{"id":1,...}'>          */
    $$('.crud-modal').forEach((modal) => {
        modal.addEventListener('show.bs.modal', (ev) => {
            const trigger = ev.relatedTarget;
            const form = modal.querySelector('form');
            let rec = null;
            if (trigger && trigger.dataset.record) {
                try { rec = JSON.parse(trigger.dataset.record); } catch (e) { rec = null; }
            }
            if (form && !(trigger && trigger.dataset.keep === '1')) {
                form.reset();
                $$('input[type=hidden][data-reset]', form).forEach((i) => (i.value = i.dataset.reset));
            }
            const title = modal.querySelector('.modal-title');
            const isEdit = !!(rec && rec.id);
            if (title) title.textContent = isEdit ? (modal.dataset.titleEdit || title.textContent) : (modal.dataset.titleAdd || title.textContent);
            $$('[data-show-on]', modal).forEach((el) => { el.hidden = el.dataset.showOn !== (isEdit ? 'edit' : 'add'); });
            $$('[data-required-on-add]', modal).forEach((el) => { el.required = !isEdit; });
            if (!rec || !form) return;
            Object.entries(rec).forEach(([k, v]) => {
                $$(`[name="${CSS.escape(k)}"]`, form).forEach((field) => {
                    if (field.type === 'file' || field.type === 'password' || field.name === '_csrf' || field.name === 'action') return;
                    if (field.type === 'checkbox') field.checked = String(v) === '1' || v === true;
                    else if (field.type === 'radio') field.checked = String(field.value) === String(v);
                    else if (field.type === 'datetime-local' && v) field.value = String(v).replace(' ', 'T').slice(0, 16);
                    else if (field.type === 'time' && v) field.value = String(v).slice(0, 5);
                    else field.value = v ?? '';
                    field.dispatchEvent(new Event('change', { bubbles: true }));
                });
            });
            $$('[data-max-from]', form).forEach((f) => { if (rec[f.dataset.maxFrom] !== undefined) f.max = rec[f.dataset.maxFrom]; });
            $$('[data-text-from]', modal).forEach((el) => { el.textContent = rec[el.dataset.textFrom] ?? ''; });
        });
        modal.addEventListener('shown.bs.modal', () => {
            const first = modal.querySelector('input:not([type=hidden]):not([readonly]), select, textarea');
            if (first) first.focus();
        });
    });

    // Open a modal from the URL: ?open=modalId
    const openParam = new URLSearchParams(location.search).get('open');
    if (openParam && window.bootstrap) {
        const m = document.getElementById(openParam);
        if (m && m.classList.contains('modal')) bootstrap.Modal.getOrCreateInstance(m).show();
    }

    // Prevent double submits and show progress
    document.addEventListener('submit', (e) => {
        const form = e.target;
        if (e.defaultPrevented || form.matches('[data-confirm]:not([data-confirmed="1"])')) return;
        if (form.method.toLowerCase() !== 'post') return;
        const btn = e.submitter || form.querySelector('[type=submit]');
        if (btn && !btn.dataset.noSpin) {
            setTimeout(() => {
                btn.disabled = true;
                btn.dataset.label = btn.innerHTML;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span> ' + (btn.dataset.loading || 'Saving…');
            }, 0);
        }
    });

    // Auto-submit filter forms when a select changes
    $$('form.auto-submit').forEach((f) => {
        $$('select, input[type=date], input[type=month]', f).forEach((s) => s.addEventListener('change', () => f.requestSubmit ? f.requestSubmit() : f.submit()));
    });

    /* ------------------------------------------------------------ password helpers */
    $$('[data-toggle-password]').forEach((btn) => btn.addEventListener('click', () => {
        const input = document.getElementById(btn.dataset.togglePassword);
        if (!input) return;
        const show = input.type === 'password';
        input.type = show ? 'text' : 'password';
        btn.innerHTML = `<i class="bi bi-${show ? 'eye-slash' : 'eye'}"></i>`;
        btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
    }));
    $$('[data-strength]').forEach((input) => {
        const bar = document.getElementById(input.dataset.strength);
        const hint = document.getElementById(input.dataset.strength + 'Text');
        input.addEventListener('input', () => {
            const v = input.value;
            let s = 0;
            if (v.length >= 8) s++;
            if (/[A-Z]/.test(v) && /[a-z]/.test(v)) s++;
            if (/\d/.test(v)) s++;
            if (/[^A-Za-z0-9]/.test(v)) s++;
            if (v.length >= 12) s++;
            const levels = [['0%', 'transparent', ''], ['25%', '#dc3c3d', 'Weak'], ['45%', '#f18a59', 'Fair'], ['65%', '#d48b12', 'Good'], ['85%', '#13864a', 'Strong'], ['100%', '#13864a', 'Very strong']];
            const [w, c, t] = levels[v ? Math.max(1, s) : 0];
            if (bar) { bar.firstElementChild.style.width = w; bar.firstElementChild.style.background = c; }
            if (hint) hint.textContent = t;
        });
    });

    /* ------------------------------------------------------------ global search */
    const search = $('#globalSearch');
    const panel = $('#searchPanel');
    if (search && panel) {
        let timer = null, ctrl = null, idx = -1;
        const close = () => { panel.classList.remove('show'); idx = -1; };
        const render = (items, q) => {
            if (!items.length) { panel.innerHTML = `<div class="search-empty">No matches for “${esc(q)}”</div>`; return; }
            let html = '', group = '';
            items.forEach((it) => {
                if (it.group !== group) { group = it.group; html += `<div class="search-group">${esc(group)}</div>`; }
                html += `<a class="search-item" href="${esc(it.url)}"><span class="si-icon"><i class="bi bi-${esc(it.icon)}"></i></span>
                         <span class="mw-0"><span class="d-block truncate">${esc(it.title)}</span><small class="truncate">${esc(it.sub || '')}</small></span></a>`;
            });
            panel.innerHTML = html;
        };
        search.addEventListener('input', () => {
            const q = search.value.trim();
            clearTimeout(timer);
            if (q.length < 2) { close(); return; }
            timer = setTimeout(async () => {
                if (ctrl) ctrl.abort();
                ctrl = new AbortController();
                panel.innerHTML = '<div class="search-empty">Searching…</div>';
                panel.classList.add('show');
                try {
                    const r = await fetch(api('api/search.php?q=' + encodeURIComponent(q)), { signal: ctrl.signal, headers: { Accept: 'application/json' } });
                    const data = await r.json();
                    render(data.results || [], q);
                } catch (err) { if (err.name !== 'AbortError') panel.innerHTML = '<div class="search-empty">Search is unavailable right now.</div>'; }
            }, 220);
        });
        search.addEventListener('keydown', (e) => {
            const items = $$('.search-item', panel);
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                if (!items.length) return;
                e.preventDefault();
                idx = (idx + (e.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length;
                items.forEach((it, i) => it.classList.toggle('focus', i === idx));
                items[idx].scrollIntoView({ block: 'nearest' });
            } else if (e.key === 'Enter' && idx >= 0 && items[idx]) {
                e.preventDefault(); location.href = items[idx].href;
            } else if (e.key === 'Escape') { close(); search.blur(); }
        });
        document.addEventListener('click', (e) => { if (!e.target.closest('.global-search')) close(); });
        document.addEventListener('keydown', (e) => {
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); search.focus(); search.select(); }
        });
    }

    /* ------------------------------------------------------------ notifications */
    const notifToggle = $('#notifToggle');
    const notifList = $('#notifList');
    const notifCount = $('#notifCount');
    const setCount = (n) => {
        if (!notifCount) return;
        notifCount.hidden = !n;
        notifCount.textContent = n > 9 ? '9+' : n;
    };
    async function loadNotifications() {
        try {
            const r = await fetch(api('api/notifications.php'), { headers: { Accept: 'application/json' } });
            if (!r.ok) return;
            const data = await r.json();
            setCount(data.unread);
            if (!notifList) return;
            if (!data.items.length) { notifList.innerHTML = '<div class="notif-empty"><i class="bi bi-bell-slash d-block fs-4 mb-2"></i>You are all caught up.</div>'; return; }
            notifList.innerHTML = data.items.map((n) => `
                <a class="notif-item${n.is_read ? '' : ' unread'}" href="${esc(api('notifications.php?open=' + n.id))}">
                    <span class="icon-chip"><i class="bi bi-${esc(n.icon)}"></i></span>
                    <span class="mw-0"><strong>${esc(n.title)}</strong><p>${esc(n.message)}</p><time>${esc(n.ago)}</time></span>
                </a>`).join('');
        } catch (e) { /* offline: keep the server-rendered count */ }
    }
    if (notifToggle) {
        notifToggle.addEventListener('show.bs.dropdown', loadNotifications);
        setInterval(() => { if (!document.hidden) loadNotifications(); }, 60000);
    }
    const readAll = $('#notifReadAll');
    if (readAll) readAll.addEventListener('click', async () => {
        const body = new URLSearchParams({ action: 'read_all', _csrf: EDX.csrf });
        const r = await fetch(api('api/notifications.php'), { method: 'POST', body, headers: { 'X-CSRF-Token': EDX.csrf } });
        if (r.ok) { setCount(0); $$('.notif-item.unread').forEach((i) => i.classList.remove('unread')); toast('success', 'All notifications marked as read.'); }
    });

    /* ------------------------------------------------------------ attendance helpers */
    const attForm = $('#attendanceForm');
    if (attForm) {
        const recount = () => {
            const c = { present: 0, absent: 0, late: 0, excused: 0 };
            $$('input[type=radio]:checked', attForm).forEach((r) => c[r.value]++);
            Object.keys(c).forEach((k) => { const el = $('#cnt-' + k); if (el) el.textContent = c[k]; });
        };
        attForm.addEventListener('change', recount);
        $$('[data-mark-all]').forEach((b) => b.addEventListener('click', () => {
            $$(`input[type=radio][value="${b.dataset.markAll}"]`, attForm).forEach((r) => (r.checked = true));
            recount();
        }));
        recount();
    }

    /* ------------------------------------------------------------ misc */
    if (window.bootstrap) $$('[data-bs-toggle="tooltip"]').forEach((el) => new bootstrap.Tooltip(el));
    $$('[data-print]').forEach((b) => b.addEventListener('click', () => window.print()));
    $$('select[data-faculty-from]').forEach((sel) => {
        // subject select fills the faculty select with the subject's assigned teacher
        const target = document.getElementById(sel.dataset.facultyFrom);
        sel.addEventListener('change', () => {
            const opt = sel.selectedOptions[0];
            if (target && opt && opt.dataset.faculty && !target.dataset.touched) target.value = opt.dataset.faculty;
        });
        if (target) target.addEventListener('input', () => (target.dataset.touched = '1'));
    });

    /* ------------------------------------------------------------ charts */
    window.EDXCharts = {
        css: (v) => getComputedStyle(root).getPropertyValue(v).trim(),
        money(v) { v = +v || 0; if (v >= 1e7) return '₹' + (v / 1e7).toFixed(1) + 'Cr'; if (v >= 1e5) return '₹' + (v / 1e5).toFixed(1) + 'L'; if (v >= 1e3) return '₹' + Math.round(v / 1e3) + 'K'; return '₹' + v; },
        moneyFull(v) { return '₹' + Math.round(+v || 0).toLocaleString('en-IN'); },
        alpha(hex, a) { const h = hex.replace('#', ''); const n = parseInt(h.length === 3 ? h.split('').map((c) => c + c).join('') : h, 16); return `rgba(${(n >> 16) & 255},${(n >> 8) & 255},${n & 255},${a})`; },
        series() { return [1, 2, 3, 4, 5, 6, 7, 8].map((i) => this.css('--series-' + i)); },
        status() { return { good: this.css('--status-good'), warn: this.css('--status-warn'), serious: this.css('--status-serious'), critical: this.css('--status-critical') }; },
        applyDefaults() {
            if (!window.Chart) return;
            const C = window.Chart;
            C.defaults.font.family = getComputedStyle(document.body).fontFamily;
            C.defaults.font.size = 12;
            C.defaults.color = this.css('--muted');
            C.defaults.borderColor = this.css('--border');
            C.defaults.maintainAspectRatio = false;
            C.defaults.plugins.legend.display = false;
            C.defaults.plugins.tooltip.backgroundColor = this.css('--navy-950') || '#061231';
            C.defaults.plugins.tooltip.titleColor = '#fff';
            C.defaults.plugins.tooltip.bodyColor = '#dbe3f5';
            C.defaults.plugins.tooltip.padding = 10;
            C.defaults.plugins.tooltip.cornerRadius = 8;
            C.defaults.plugins.tooltip.boxPadding = 4;
            C.defaults.plugins.tooltip.usePointStyle = true;
            C.defaults.interaction = { mode: 'index', intersect: false };
            C.defaults.elements.bar.borderRadius = 4;
            C.defaults.elements.bar.borderSkipped = 'start';
            C.defaults.elements.line.borderWidth = 2;
            C.defaults.elements.line.tension = 0.35;
            C.defaults.elements.point.radius = 0;
            C.defaults.elements.point.hoverRadius = 5;
            C.defaults.elements.point.hitRadius = 12;
            C.defaults.elements.arc.borderWidth = 2;
            C.defaults.elements.arc.borderColor = this.css('--surface');
        },
        axes(opts = {}) {
            const grid = { color: this.css('--border'), drawTicks: false };
            return {
                x: Object.assign({ grid: { display: false }, border: { display: false }, ticks: { padding: 8, maxRotation: 0, autoSkipPadding: 14 } }, opts.x || {}),
                y: Object.assign({ grid, border: { display: false }, ticks: { padding: 8 }, beginAtZero: true }, opts.y || {}),
            };
        },
        /** Create a chart from a builder; the builder re-runs on theme change so colours follow the theme. */
        make(id, build) {
            const el = document.getElementById(id);
            if (!el || !window.Chart) return null;
            const chart = new window.Chart(el, build());
            chart.$build = build;
            return chart;
        },
        refresh() {
            if (!window.Chart) return;
            this.applyDefaults();
            Object.values(window.Chart.instances).forEach((ch) => {
                if (!ch.$build) { ch.update('none'); return; }
                const el = ch.canvas, build = ch.$build;
                ch.destroy();
                const n = new window.Chart(el, build());
                n.$build = build;
            });
        },
    };
    if (window.Chart) window.EDXCharts.applyDefaults();
    document.addEventListener('edx:theme', () => window.EDXCharts.refresh());
})();
