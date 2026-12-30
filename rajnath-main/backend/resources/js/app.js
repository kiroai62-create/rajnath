// CSP-safe Alpine build: no eval. Behaviour lives in named components, not inline expressions.
import Alpine from '@alpinejs/csp';
import { callRoom } from './call';

// Puja request form: show "other puja" and the home address only when they apply.
Alpine.data('pujaForm', () => ({
    puja: '', mode: 'online',
    init() { this.puja = this.$el.dataset.puja || ''; this.mode = this.$el.dataset.mode || 'online'; },
    setPuja(e) { this.puja = e.target.value; },
    setMode(e) { this.mode = e.target.value; },
    get isOther() { return this.puja === 'other'; },
    get isHome() { return this.mode === 'home'; },
}));

// Show/hide panel (mobile nav). Escape closes it and returns focus to the button (x-ref="opener").
Alpine.data('disclosure', () => ({
    open: false,
    toggle() { this.open = !this.open; },
    close() { this.open = false; },
    escape() {
        if (!this.open) { return; }
        this.open = false;
        if (this.$refs.opener) { this.$refs.opener.focus(); }
    },
    get expanded() { return this.open ? 'true' : 'false'; },
}));

// Admin off-canvas drawer (below lg). While closed on small screens its links are inert, so they
// are out of the Tab order and hidden from screen readers; on lg and up the sidebar is always shown.
Alpine.data('drawer', () => ({
    open: false, desktop: false, mq: null,
    init() {
        this.mq = window.matchMedia('(min-width: 1024px)');
        this.desktop = this.mq.matches;
        this.mq.addEventListener('change', (e) => { this.desktop = e.matches; if (e.matches) { this.open = false; } });
    },
    toggle() {
        this.open = !this.open;
        if (this.open) { this.$nextTick(() => { const f = this.$refs.drawer && this.$refs.drawer.querySelector('input, a'); if (f) { f.focus(); } }); }
    },
    close() { this.open = false; },
    escape() {
        if (!this.open) { return; }
        this.open = false;
        if (this.$refs.opener) { this.$refs.opener.focus(); }
    },
    get expanded() { return this.open ? 'true' : 'false'; },
    get drawerClass() { return this.open ? 'translate-x-0' : ''; },
    get drawerInert() { return !this.open && !this.desktop; },
}));

// Dropdown (disclosure navigation pattern): a button with aria-expanded that shows a panel of links
// or buttons. Click or Enter/Space toggles; ArrowDown/ArrowUp open it and move through the items;
// Home/End jump; Escape closes and returns focus to the button; clicking outside or tabbing away
// closes it. Only one dropdown or mega panel is open at a time.
let dropSeq = 0;
Alpine.data('dropdown', () => ({
    open: false, id: 0,
    init() { this.id = ++dropSeq; },
    get expanded() { return this.open ? 'true' : 'false'; },
    get chevron() { return this.open ? 'rotate-180' : ''; },
    items() { return this.$refs.panel ? [...this.$refs.panel.querySelectorAll('a[href], button:not([disabled])')] : []; },
    show(focus) {
        this.open = true;
        window.dispatchEvent(new CustomEvent('menu-open', { detail: 'd' + this.id }));
        if (focus) {
            this.$nextTick(() => {
                const list = this.items();
                if (!list.length) { return; }
                const current = list.find((el) => el.getAttribute('aria-current'));
                const target = focus === 'last' ? list[list.length - 1] : (focus === 'current' && current ? current : list[0]);
                target.focus();
            });
        }
    },
    toggle() { if (this.open) { this.open = false; } else { this.show(null); } },
    close() { this.open = false; },
    onOther(e) { if (e.detail !== 'd' + this.id) { this.open = false; } },
    escape() {
        if (!this.open) { return; }
        this.open = false;
        if (this.$refs.trigger) { this.$refs.trigger.focus(); }
    },
    focusOut(e) { if (this.open && e.relatedTarget && !this.$root.contains(e.relatedTarget)) { this.open = false; } },
    triggerKey(e) {
        if (e.key === 'ArrowDown') { e.preventDefault(); this.show('current'); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); this.show('last'); }
    },
    panelKey(e) {
        const list = this.items();
        const i = list.indexOf(document.activeElement);
        let next = null;
        if (e.key === 'ArrowDown') { next = list[(i + 1) % list.length]; }
        else if (e.key === 'ArrowUp') { next = list[(i - 1 + list.length) % list.length]; }
        else if (e.key === 'Home') { next = list[0]; }
        else if (e.key === 'End') { next = list[list.length - 1]; }
        if (next) { e.preventDefault(); next.focus(); }
    },
}));

// Shows only the settings of the SMS provider currently selected in the dropdown.
Alpine.data('smsPicker', () => ({
    driver: 'none',
    init() { this.driver = this.$el.dataset.driver || 'none'; },
    pick(e) { this.driver = e.target.value; },
    get isTwilio() { return this.driver === 'twilio'; },
    get isFast2sms() { return this.driver === 'fast2sms'; },
    get hasProvider() { return this.driver !== 'none'; },
}));

// Birth-place combobox (WAI-ARIA combobox pattern) backed by /places/search.
Alpine.data('placePicker', () => ({
    query: '', results: [], active: -1, open: false, placeId: '', status: '', timer: null, controller: null,
    init() {
        this.query = this.$el.dataset.label || '';
        this.placeId = this.$el.dataset.id || '';
    },
    get expanded() { return this.open ? 'true' : 'false'; },
    get activeId() { return this.active >= 0 ? 'place-opt-' + this.active : ''; },
    get hasResults() { return this.results.length > 0; },
    onInput() {
        this.placeId = '';
        clearTimeout(this.timer);
        if (this.query.trim().length < 2) { this.results = []; this.open = false; this.status = ''; return; }
        this.timer = setTimeout(() => this.fetch(), 220);
    },
    async fetch() {
        if (this.controller) this.controller.abort();
        this.controller = new AbortController();
        this.status = 'Searching…';
        try {
            const r = await fetch('/places/search?q=' + encodeURIComponent(this.query), { headers: { Accept: 'application/json' }, signal: this.controller.signal });
            if (!r.ok) throw new Error(String(r.status));
            const j = await r.json();
            this.results = j.data; this.active = -1; this.open = true;
            this.status = this.results.length ? this.results.length + ' places found. Use up and down arrows to choose.' : 'No matching place. Try the nearest larger town.';
        } catch (e) {
            if (e.name !== 'AbortError') { this.status = 'Could not search right now. Check your connection and try again.'; this.open = false; }
        }
    },
    onKey(e) {
        if (!this.open || !this.results.length) return;
        if (e.key === 'ArrowDown') { e.preventDefault(); this.active = (this.active + 1) % this.results.length; }
        else if (e.key === 'ArrowUp') { e.preventDefault(); this.active = (this.active - 1 + this.results.length) % this.results.length; }
        else if (e.key === 'Enter' && this.active >= 0) { e.preventDefault(); this.select(this.active); }
        else if (e.key === 'Escape') { this.open = false; }
    },
    choose(e) { this.select(Number(e.currentTarget.dataset.index)); },
    select(i) {
        const p = this.results[i]; if (!p) return;
        this.query = p.label; this.placeId = String(p.id); this.open = false;
        this.status = 'Selected ' + p.label + ', time zone ' + p.tz + '.';
    },
    close() { setTimeout(() => { this.open = false; }, 150); },
}));

// Admin › WhatsApp automation (QR mode): polls the connection state and shows the QR code to scan.
Alpine.data('waQr', () => ({
    state: 'loading', qr: '', me: '', error: '', link: '', linkBad: false, timer: null,
    init() { this.poll(); this.timer = setInterval(() => this.poll(), 4000); },
    destroy() { clearInterval(this.timer); },
    async poll() {
        try {
            const r = await fetch(this.$el.dataset.url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            const d = await r.json();
            this.state = d.state || 'unreachable'; this.qr = d.qr || ''; this.me = d.me || ''; this.error = d.error || '';
            const w = d.webhook || {};
            this.linkBad = w.ok === false;
            this.link = w.ok === null || w.ok === undefined ? 'No message received yet since the service started.'
                : (w.ok ? 'Website receives messages ✓ · ' : 'Website did NOT accept the last message (' + (w.status || 'no answer') + '): ' + (w.error || '') + ' · ')
                  + 'received ' + (w.received || 0) + ', replied ' + (w.replied || 0) + (w.failed ? ', failed ' + w.failed : '');
        } catch (e) { this.state = 'unreachable'; this.qr = ''; }
    },
    get hasQr() { return this.qr !== '' && this.state === 'qr'; },
    get linkClass() { return this.linkBad ? 'text-danger-700' : 'text-ink-600'; },
    get isOpen() { return this.state === 'open'; },
    get hasError() { return this.error !== ''; },
    get label() {
        return ({ open: 'Connected', qr: 'Scan this QR code: WhatsApp › Linked devices › Link a device', connecting: 'Connecting…', closed: 'Disconnected — restart to get a new QR code', unreachable: 'WhatsApp service not reachable', loading: 'Checking…' })[this.state] || this.state;
    },
}));

// Admin › WhatsApp inbox conversation: starts at the newest message, quick replies, Enter to send,
// and refreshes every 25 s unless the team member is typing or reading older messages.
// WhatsApp conversation: reloads every 25 s for new messages, but never while the team is typing in any field of
// the page (reply box, customer notes, name) or has an input focused, so nothing typed is lost.
Alpine.data('waChat', () => ({
    editing: false, dirty: false, timer: null, onInput: null,
    init() {
        const log = this.$refs.log; if (log) log.scrollTop = log.scrollHeight;
        this.onInput = (e) => { if (e.target !== this.$refs.text && e.target.closest && e.target.closest('form')) this.dirty = true; };
        document.addEventListener('input', this.onInput);
        this.timer = setInterval(() => {
            const l = this.$refs.log;
            const reading = l && l.scrollHeight - l.clientHeight - l.scrollTop > 60;
            const a = document.activeElement;
            const focused = a && a !== this.$refs.text && a.matches('input:not([type=hidden]), textarea, select');
            if (!this.editing && !this.dirty && !focused && !reading && !String(window.getSelection())) window.location.reload();
        }, 25000);
    },
    destroy() { clearInterval(this.timer); document.removeEventListener('input', this.onInput); },
    typing() { this.editing = this.$refs.text.value.trim() !== ''; },
    useQuick(e) { this.$refs.text.value = e.currentTarget.dataset.t; this.editing = true; this.$refs.text.focus(); },
    onKey(e) {
        if (e.key !== 'Enter' || e.shiftKey) return;
        e.preventDefault();
        const send = this.$refs.form.querySelector('button');
        if (this.$refs.text.value.trim() && !(send && send.disabled)) this.$refs.form.requestSubmit(send || undefined);
    },
}));

// Admin report editor: the "AI to use" menu also applies to every "Rewrite with AI" button.
// "Which AI writes this?" (report and palm editors): copies the chosen AI and model to every other form on the
// page that carries hidden data-ai-mirror="provider" / "model" inputs, so "Rewrite this section" uses the same AI.
Alpine.data('aiMirror', () => ({
    init() { this.$el.querySelectorAll('[data-ai-source]').forEach((el) => this.copy(el)); },
    copy(el) { document.querySelectorAll('[data-ai-mirror="' + el.dataset.aiSource + '"]').forEach((m) => { m.value = el.value; }); },
    mirror(e) { this.copy(e.target); },
}));

// Confirmation before destructive actions. The CSP blocks inline onsubmit/onclick handlers, so forms and submit
// buttons carry data-confirm="question" instead. data-confirm-if="field=value" asks only when that field of the form
// has that value (e.g. the bulk action "delete"). A form is also guarded against a second submit while it is sending.
document.addEventListener('submit', (e) => {
    const form = e.target;
    if (!(form instanceof HTMLFormElement)) { return; }
    const from = e.submitter && e.submitter.dataset.confirm ? e.submitter : form;
    const msg = from.dataset.confirm;
    if (msg) {
        const cond = from.dataset.confirmIf;
        let ask = true;
        if (cond) {
            const [field, value] = cond.split('=');
            const el = form.elements.namedItem(field);
            ask = !!el && el.value === value;
        }
        if (ask && !window.confirm(msg)) { e.preventDefault(); e.stopImmediatePropagation(); return; }
    }
}, true);
// Second press while a normal (page-loading) POST form is still sending is ignored; forms handled by script are left alone.
document.addEventListener('submit', (e) => {
    const form = e.target;
    if (!(form instanceof HTMLFormElement) || e.defaultPrevented || form.method.toLowerCase() !== 'post' || form.target === '_blank') { return; }
    if (form.dataset.sending === '1') { e.preventDefault(); return; }
    form.dataset.sending = '1';
    setTimeout(() => { delete form.dataset.sending; }, 8000);   // allows a retry if the page did not change
});
window.addEventListener('pageshow', () => document.querySelectorAll('form[data-sending]').forEach((f) => { delete f.dataset.sending; }));

// Reloads the page after data-seconds (an AI draft is being written in the background). Once anything was typed
// or changed in a form on the page, it never reloads (that would throw the unsaved text away); it says so instead.
Alpine.data('autoRefresh', () => ({
    dirty: false,
    init() {
        const s = Math.max(5, Number(this.$el.dataset.seconds || 15));
        const mark = (e) => { if (e.target && e.target.closest && e.target.closest('form')) { this.dirty = true; } };
        document.addEventListener('input', mark, true);
        document.addEventListener('change', mark, true);
        const tick = () => {
            if (this.dirty) {
                this.$el.textContent = 'You have unsaved changes, so this page is no longer refreshed by itself. Save your text, then reload the page to see the AI draft.';
                return;
            }
            if (document.querySelector('textarea:focus, input:focus, select:focus')) { setTimeout(tick, s * 1000); return; }
            window.location.reload();
        };
        setTimeout(tick, s * 1000);
    },
}));

// Tabs (Admin › AI): buttons [data-tab="x"] show the panel [data-panel="x"]; the open tab is kept in the address
// (#x) so a save returns to it. Without JavaScript every panel is shown.
Alpine.data('tabs', () => ({
    init() {
        const root = this.$el;
        const tabs = [...root.querySelectorAll('[data-tab]')];
        const panels = [...root.querySelectorAll('[data-panel]')];
        if (!tabs.length) { return; }
        const show = (name, focus) => {
            if (!panels.some((p) => p.dataset.panel === name)) { name = tabs[0].dataset.tab; }
            tabs.forEach((t) => {
                const on = t.dataset.tab === name;
                t.setAttribute('aria-selected', on ? 'true' : 'false');
                t.tabIndex = on ? 0 : -1;
                t.classList.toggle('tab-on', on);
                if (on && focus) { t.focus(); }
            });
            panels.forEach((p) => { p.hidden = p.dataset.panel !== name; });
        };
        tabs.forEach((t, i) => {
            t.addEventListener('click', (e) => { e.preventDefault(); show(t.dataset.tab); history.replaceState(null, '', '#' + t.dataset.tab); });
            t.addEventListener('keydown', (e) => {
                const step = e.key === 'ArrowRight' ? 1 : (e.key === 'ArrowLeft' ? -1 : 0);
                if (!step) { return; }
                e.preventDefault();
                const next = tabs[(i + step + tabs.length) % tabs.length];
                show(next.dataset.tab, true);
                history.replaceState(null, '', '#' + next.dataset.tab);
            });
        });
        // A field with an error opens its tab.
        const bad = root.querySelector('[aria-invalid="true"], .field-error');
        const hash = window.location.hash.slice(1);
        show(bad && bad.closest('[data-panel]') ? bad.closest('[data-panel]').dataset.panel : hash);
        window.addEventListener('hashchange', () => show(window.location.hash.slice(1)));
    },
}));

// Model box with suggestions (Admin › AI): "List models" asks the provider which models this key can use and
// fills the box's <datalist>.
Alpine.data('modelList', () => ({
    busy: false, note: '',
    async load() {
        const url = this.$el.dataset.url;
        const list = document.getElementById(this.$el.dataset.list);
        if (!url || !list) { return; }
        this.busy = true; this.note = 'Asking the provider…';
        try {
            const r = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            const j = await r.json();
            list.replaceChildren(...(j.models || []).map((m) => { const o = document.createElement('option'); o.value = m; return o; }));
            this.note = (j.models || []).length ? (j.models.length + ' models: start typing in the box to pick one.') : (j.message || 'This provider does not list its models.');
        } catch (e) { this.note = 'Could not reach the provider.'; }
        this.busy = false;
    },
}));

// Disables the "resend code" button until the cooldown ends.
Alpine.data('countdown', () => ({
    left: 0,
    init() {
        this.left = Number(this.$el.dataset.seconds || 0);
        const t = setInterval(() => { if (this.left > 0) this.left--; else clearInterval(t); }, 1000);
    },
    get waiting() { return this.left > 0; },
    get label() { return this.left > 0 ? 'Resend code in ' + this.left + 's' : 'Resend code'; },
}));

// Razorpay Checkout: opens the hosted payment sheet; on success posts ids + signature to the
// server, which verifies the signature and confirms the captured amount with Razorpay.
Alpine.data('razorpayCheckout', () => ({
    busy: false, error: '',
    // The Razorpay script loads in the background; a quick tap waits for it (up to 15 s) instead of failing.
    async ready() {
        for (let i = 0; i < 60 && !window.Razorpay; i++) { await new Promise((r) => setTimeout(r, 250)); }
        return !!window.Razorpay;
    },
    async pay() {
        if (this.busy) { return; }
        // Read the card's data (this.$el is the clicked button inside a method).
        const d = this.$root.dataset;
        if (!d.key || !d.order) { this.error = 'Online payment is not ready for this order. Please refresh the page or contact us.'; return; }
        this.busy = true; this.error = '';
        if (!(await this.ready())) { this.busy = false; this.error = 'The payment window could not load. Check your connection (or turn off an ad blocker) and try again.'; return; }
        let rzp;
        try { rzp = new window.Razorpay({
            key: d.key, order_id: d.order, amount: Number(d.amount), currency: 'INR', name: d.name,
            prefill: { name: d.customer, email: d.email || undefined, contact: d.contact || undefined },
            theme: { color: '#141a3c' },
            handler: (res) => {
                this.$refs.pid.value = res.razorpay_payment_id; this.$refs.oid.value = res.razorpay_order_id; this.$refs.sig.value = res.razorpay_signature;
                this.$refs.verify.submit();
            },
            modal: { ondismiss: () => { this.busy = false; } },
        }); } catch (e) { this.busy = false; this.error = 'The payment window could not open. Please refresh and try again.'; return; }
        rzp.on('payment.failed', (r) => { this.busy = false; this.error = (r.error && r.error.description) || 'Payment failed. You have not been charged; please try again.'; });
        rzp.open();
    },
}));

// Assistant chat. Text is always rendered with x-text (never HTML).
// AI chat (assistant page and the floating "Ask AI" widget). The conversation is kept in
// sessionStorage, so it carries on from page to page during the visit.
const CHAT_KEY = 'arj-chat-v1';
const loadChat = () => { try { return JSON.parse(sessionStorage.getItem(CHAT_KEY)) || {}; } catch (e) { return {}; } };
Alpine.data('assistant', () => ({
    messages: [], draft: '', busy: false, error: '', conversation: null, handoff: false, limited: false, notice: '',
    init() {
        const saved = loadChat();
        if (Array.isArray(saved.messages)) { this.messages = saved.messages.slice(-30); }
        this.conversation = saved.conversation || null;
        this.handoff = !!saved.handoff;
        this.notice = saved.notice || this.$root.dataset.notice || '';
        // "Ask AI about this" buttons: only the floating widget's chat answers them.
        if (this.$root.id === 'ai-panel') { window.addEventListener('arj-ask', (e) => { this.draft = e.detail.q; this.send(); }); }
        window.addEventListener('arj-chat-sync', () => { const s = loadChat(); if (Array.isArray(s.messages)) { this.messages = s.messages; this.conversation = s.conversation || null; } });
        this.$nextTick(() => this.scroll());
    },
    get empty() { return this.messages.length === 0; },
    get hasNotice() { return this.notice !== ''; },
    get cannotSend() { return this.busy || this.limited || this.draft.trim().length < 2; },
    save() {
        try { sessionStorage.setItem(CHAT_KEY, JSON.stringify({ messages: this.messages.slice(-30), conversation: this.conversation, handoff: this.handoff, notice: this.notice })); } catch (e) { /* private mode */ }
    },
    scroll() { const l = this.$refs.log; if (l) { l.scrollTop = l.scrollHeight; } },
    ask() { const q = this.$el.dataset.q; if (q) { this.draft = q; this.send(); } },
    clear() { this.messages = []; this.conversation = null; this.handoff = false; this.save(); },
    onKey(e) { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); this.send(); } },
    async send() {
        const text = this.draft.trim();
        if (text.length < 2 || this.busy) return;
        this.messages.push({ id: Date.now(), role: 'user', content: text, cls: 'chat-user', actions: [], hasActions: false });
        this.draft = ''; this.busy = true; this.error = '';
        this.$nextTick(() => this.scroll());
        try {
            const r = await fetch(this.$root.dataset.endpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
                body: JSON.stringify({ message: text, conversation: this.conversation, page: (document.querySelector('meta[name="arj-page"]') || {}).content || null }),
            });
            const data = await r.json().catch(() => ({}));
            if (r.status === 429) { this.limited = true; this.error = (data.error && data.error.message) || 'Daily limit reached. Please try again tomorrow.'; return; }
            if (r.status === 419) { this.error = 'Your session expired. Please refresh the page and ask again.'; return; }
            if (r.status === 503) { this.error = 'Just a moment, please. The assistant is busy right now; try again in a minute or contact our team.'; this.handoff = true; return; }
            if (!r.ok) { this.error = (data.errors && data.errors.message && data.errors.message[0]) || 'Something went wrong. Please try again.'; return; }
            this.conversation = data.conversation;
            this.handoff = this.handoff || data.handoff;
            this.notice = data.notice || '';
            const actions = (data.actions || []).filter((a) => typeof a.url === 'string' && (a.url.startsWith(location.origin + '/') || a.url.startsWith('/')))
                .map((a, i) => ({ key: i, url: a.url, label: a.label, cls: a.type === 'pay' ? 'btn-gold' : 'btn-outline' }));
            this.messages.push({ id: Date.now() + 1, role: 'assistant', content: data.reply, cls: 'chat-bot', actions, hasActions: actions.length > 0 });
            this.save();
            window.dispatchEvent(new CustomEvent('arj-chat-sync'));
            this.$nextTick(() => this.scroll());
        } catch (e) {
            this.error = 'No connection. Please check your internet and try again.';
        } finally {
            this.busy = false;
        }
    },
}));

// Floating "Ask AI" button + chat panel, on every public and account page.
Alpine.data('aiWidget', () => ({
    open: false,
    toggle() { this.open = !this.open; if (this.open) { this.$nextTick(() => { const t = this.$root.querySelector('textarea'); if (t) { t.focus(); } }); } },
    close() { this.open = false; },
    escape() { if (this.open) { this.open = false; if (this.$refs.opener) { this.$refs.opener.focus(); } } },
    get expanded() { return this.open ? 'true' : 'false'; },
    get openerLabel() { return this.open ? 'Close the AI assistant' : 'Ask AI'; },
    init() { window.addEventListener('arj-ask', () => { this.open = true; }); },
}));

// "Ask AI about this" button (<x-ask-ai>): opens the chat and asks the button's question
// with the current page as context.
Alpine.data('askAi', () => ({
    go() { window.dispatchEvent(new CustomEvent('arj-ask', { detail: { q: this.$el.dataset.q } })); },
}));

// Scroll reveal for sections below the fold, and number counters (data-count="1,00,000+").
const motionOk = !window.matchMedia('(prefers-reduced-motion: reduce)').matches;
if (motionOk && 'IntersectionObserver' in window) {
    const io = new IntersectionObserver((entries) => {
        entries.forEach((e) => {
            if (!e.isIntersecting) { return; }
            e.target.classList.remove('reveal-pending');
            e.target.querySelectorAll('[data-count]').forEach((el) => {
                const raw = el.dataset.count; const m = raw.match(/[\d,.]+/);
                if (!m) { return; }
                const target = parseFloat(m[0].replace(/,/g, '')); const dec = (m[0].split('.')[1] || '').length;
                const t0 = performance.now();
                const step = (t) => {
                    const p = Math.min(1, (t - t0) / 1400); const v = target * (1 - Math.pow(1 - p, 3));
                    el.textContent = raw.replace(m[0], dec ? v.toFixed(dec) : Math.round(v).toLocaleString('en-IN'));
                    if (p < 1) { requestAnimationFrame(step); } else { el.textContent = raw; }
                };
                requestAnimationFrame(step);
            });
            io.unobserve(e.target);
        });
    }, { rootMargin: '0px 0px -8% 0px' });
    document.querySelectorAll('.reveal').forEach((el) => {
        if (el.getBoundingClientRect().top > window.innerHeight * 0.92) { el.classList.add('reveal-pending'); }
        io.observe(el);
    });
}

// Consultation call (LiveKit): see call.js. The SDK itself is loaded only when someone joins.
Alpine.data('callRoom', callRoom);

// Cookie choice for Google Analytics and ads (Google Consent Mode v2). Remembered on this device;
// a "Cookie settings" link (data-consent-open) shows it again.
Alpine.data('consentBar', () => ({
    open: false,
    init() {
        let saved = null;
        try { saved = localStorage.getItem('arj_consent'); } catch { /* private mode */ }
        this.open = !saved;
        document.querySelectorAll('[data-consent-open]').forEach((el) => el.addEventListener('click', (e) => { e.preventDefault(); this.open = true; }));
    },
    save(choice) {
        try { localStorage.setItem('arj_consent', choice); } catch { /* private mode */ }
        const v = choice === 'all' ? 'granted' : 'denied';
        if (typeof window.gtag === 'function') { window.gtag('consent', 'update', { ad_storage: v, ad_user_data: v, ad_personalization: v, analytics_storage: v }); }
        this.open = false;
    },
    accept() { this.save('all'); },
    necessary() { this.save('necessary'); },
}));

// Admin › Google & ads: each ad place shows the fields its network needs.
Alpine.data('adUnit', () => ({
    network: 'adsense',
    init() { this.network = this.$el.dataset.network || 'adsense'; },
    pick(e) { this.network = e.target.value; },
    get needsSlot() { return this.network !== 'custom'; },
    get needsSize() { return ['gam', 'medianet', 'adsterra'].includes(this.network); },
    get isCustom() { return this.network === 'custom'; },
    get isAdsense() { return this.network === 'adsense'; },
    get isGam() { return this.network === 'gam'; },
    get isMedianet() { return this.network === 'medianet'; },
    get isAdsterra() { return this.network === 'adsterra'; },
}));

Alpine.data('printer', () => ({ print() { window.print(); } }));

// Admin sidebar filter: hides sections whose name does not contain the typed text. While a
// search is typed every group is expanded; clearing the box puts the groups back as they were.
Alpine.data('navFilter', () => ({
    filter(e) {
        const q = e.target.value.trim().toLowerCase();
        const nav = document.querySelector('[data-nav]');
        if (!nav) { return; }
        nav.querySelectorAll('[data-nav-item]').forEach((li) => { li.hidden = q !== '' && !li.dataset.label.includes(q); });
        nav.querySelectorAll('[data-nav-group]').forEach((g) => {
            g.hidden = [...g.querySelectorAll('[data-nav-item]')].every((li) => li.hidden);
            if (g.tagName !== 'DETAILS') { return; }
            if (q !== '') {
                if (g.dataset.wasOpen === undefined) { g.dataset.wasOpen = g.open ? '1' : '0'; }
                g.open = true;
            } else if (g.dataset.wasOpen !== undefined) {
                g.open = g.dataset.wasOpen === '1';
                delete g.dataset.wasOpen;
            }
        });
    },
}));

// Admin sidebar groups (<details>): remembers which groups the user expanded or collapsed in this
// browser. The group holding the current page is always expanded.
Alpine.data('navGroups', () => ({
    init() {
        const key = 'arj.admin.nav';
        let saved = {};
        try { saved = JSON.parse(localStorage.getItem(key) || '{}') || {}; } catch (e) { saved = {}; }
        this.$el.querySelectorAll('details[data-nav-group]').forEach((d) => {
            const name = d.dataset.group;
            if (d.dataset.active !== '1' && Object.prototype.hasOwnProperty.call(saved, name)) { d.open = saved[name] === true; }
            d.addEventListener('toggle', () => {
                if (d.dataset.wasOpen !== undefined) { return; }       // opened by the filter, not by the user
                saved[name] = d.open;
                try { localStorage.setItem(key, JSON.stringify(saved)); } catch (e) { /* private mode */ }
            });
        });
    },
}));

// Mega-menu item: opens on click, or on hover with a mouse; one panel open at a time;
// Escape closes and returns focus to the button; clicking outside or tabbing out closes.
let megaSeq = 0;
Alpine.data('megaItem', () => ({
    open: false, id: 0, timer: null, hoveredAt: 0,
    init() { this.id = ++megaSeq; },
    get expanded() { return this.open ? 'true' : 'false'; },
    get chevron() { return this.open ? 'rotate-180' : ''; },
    show() {
        clearTimeout(this.timer);
        this.open = true;
        window.dispatchEvent(new CustomEvent('menu-open', { detail: 'm' + this.id }));
    },
    // A click that lands just after hover opened the panel keeps it open instead of closing it.
    toggle() { if (this.open && Date.now() - this.hoveredAt > 400) { this.open = false; } else { this.show(); } },
    close() { clearTimeout(this.timer); this.open = false; },
    canHover() { return window.matchMedia('(hover: hover) and (pointer: fine)').matches; },
    hoverIn() { if (!this.canHover()) { return; } clearTimeout(this.timer); this.timer = setTimeout(() => { if (!this.open) { this.hoveredAt = Date.now(); } this.show(); }, 90); },
    hoverOut() { if (!this.canHover()) { return; } clearTimeout(this.timer); this.timer = setTimeout(() => { this.open = false; }, 160); },
    onOther(e) { if (e.detail !== 'm' + this.id) { this.close(); } },
    escape() { if (this.open) { this.close(); this.$refs.trigger.focus(); } },
    focusOut(e) { if (this.open && e.relatedTarget && !this.$root.contains(e.relatedTarget)) { this.close(); } },
}));

// Gallery viewer: thumbnails carry data-lb attributes; arrows, Escape and swipe navigate.
// YouTube loads (youtube-nocookie.com) only after the visitor presses play.
Alpine.data('lightbox', () => ({
    items: [], index: -1, playing: false, opener: null, touchX: null,
    init() {
        this.items = [...this.$el.querySelectorAll('[data-lb]')].map((el) => ({
            kind: el.dataset.kind, src: el.dataset.src, caption: el.dataset.caption || '', video: el.dataset.video || '',
        }));
    },
    get isOpen() { return this.index >= 0; },
    get current() { return this.items[this.index] || {}; },
    get isPhoto() { return this.isOpen && this.current.kind === 'photo'; },
    get isVideo() { return this.isOpen && this.current.kind === 'video'; },
    get showPlay() { return this.isVideo && !this.playing; },
    get showFrame() { return this.isVideo && this.playing; },
    get src() { return this.current.src || ''; },
    get caption() { return this.current.caption || ''; },
    get counter() { return this.isOpen ? `${this.index + 1} / ${this.items.length}` : ''; },
    get embed() { return this.showFrame && /^[A-Za-z0-9_-]{11}$/.test(this.current.video) ? `https://www.youtube-nocookie.com/embed/${this.current.video}?autoplay=1&rel=0` : ''; },
    openAt(e) {
        this.opener = e.currentTarget;
        this.index = Number(e.currentTarget.dataset.index);
        this.playing = false;
        document.documentElement.classList.add('overflow-hidden');
        this.$nextTick(() => this.$refs.close && this.$refs.close.focus());
    },
    close() {
        this.index = -1;
        this.playing = false;
        document.documentElement.classList.remove('overflow-hidden');
        if (this.opener) { this.opener.focus(); }
    },
    go(step) {
        if (!this.items.length) { return; }
        this.index = (this.index + step + this.items.length) % this.items.length;
        this.playing = false;
    },
    next() { this.go(1); },
    prev() { this.go(-1); },
    play() { this.playing = true; },
    key(e) {
        if (!this.isOpen) { return; }
        if (e.key === 'Escape') { this.close(); } else if (e.key === 'ArrowRight') { this.next(); } else if (e.key === 'ArrowLeft') { this.prev(); }
    },
    touchStart(e) { this.touchX = e.changedTouches[0].clientX; },
    touchEnd(e) {
        if (this.touchX === null) { return; }
        const dx = e.changedTouches[0].clientX - this.touchX;
        this.touchX = null;
        if (Math.abs(dx) > 50) { if (dx < 0) { this.next(); } else { this.prev(); } }
    },
}));

window.Alpine = Alpine;
Alpine.start();

// PWA: offline fallback page + static asset caching (never caches account/admin/API responses).
if ('serviceWorker' in navigator && (location.protocol === 'https:' || location.hostname === '127.0.0.1' || location.hostname === 'localhost')) {
    window.addEventListener('load', () => navigator.serviceWorker.register('/sw.js').catch(() => {}));
}


// Admin: a small "✨ AI" bar under every text box (write, improve, shorten, expand, Hindi,
// English, reply). It calls /admin/ai/assist and only fills the box; staff still press Save.
// Skip a box with data-no-ai. Secrets and passwords are never sent.
const aiBox = document.querySelector('meta[name="arj-admin-ai"]');
if (aiBox) {
    const endpoint = aiBox.content;
    const csrf = () => document.querySelector('meta[name="csrf-token"]').content;
    const skip = /secret|password|service_account|token|key$/i;
    const contextFor = (ta) => {
        const form = ta.closest('form');
        const parts = [`Page: ${document.title}`];
        if (form) {
            form.querySelectorAll('input[type=text], input:not([type]), textarea, select').forEach((el) => {
                if (el === ta || !el.name || skip.test(el.name) || !el.value) { return; }
                const label = (form.querySelector(`label[for="${el.id}"]`) || {}).textContent || el.name;
                parts.push(`${label.trim()}: ${String(el.value).slice(0, 600)}`);
            });
        }
        return parts.join('\n').slice(0, 5800);
    };
    const actions = [['write', '✨ Write'], ['improve', 'Improve'], ['shorten', 'Shorter'], ['expand', 'More detail'], ['hindi', 'हिन्दी'], ['english', 'English']];
    document.querySelectorAll('textarea').forEach((ta) => {
        if (ta.dataset.noAi !== undefined || skip.test(ta.name || '') || ta.readOnly || ta.disabled) { return; }
        const bar = document.createElement('div');
        bar.className = 'mt-1.5 flex flex-wrap items-center gap-1.5 text-xs print:hidden';
        const status = document.createElement('span');
        status.className = 'text-ink-600';
        status.setAttribute('role', 'status');
        let previous = null;
        const undo = document.createElement('button');
        undo.type = 'button'; undo.textContent = 'Undo AI'; undo.hidden = true;
        undo.className = 'rounded-full border border-ink-200 bg-white px-2.5 py-1 font-medium text-ink-700 hover:bg-ivory-100';
        undo.addEventListener('click', () => { if (previous !== null) { ta.value = previous; previous = null; undo.hidden = true; status.textContent = ''; } });
        const list = /reply|note|body/.test(ta.name) && /ticket|enquir|review/.test(location.pathname) ? [['reply', '✨ Draft reply'], ...actions.slice(1)] : actions;
        list.forEach(([action, label]) => {
            const b = document.createElement('button');
            b.type = 'button'; b.textContent = label;
            b.className = 'rounded-full border border-gold-300 bg-gold-50 px-2.5 py-1 font-medium text-gold-700 hover:bg-gold-100 disabled:opacity-50';
            b.addEventListener('click', async () => {
                if (action !== 'write' && action !== 'reply' && ta.value.trim().length < 3) { status.textContent = 'Type some text first, or use Write.'; return; }
                bar.querySelectorAll('button').forEach((x) => { x.disabled = true; });
                status.textContent = 'AI is writing…';
                try {
                    const r = await fetch(endpoint, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() },
                        body: JSON.stringify({ action, field: ta.name || ta.id || 'text', text: ta.value, context: contextFor(ta) }),
                    });
                    const data = await r.json().catch(() => ({}));
                    if (!r.ok || !data.text) { status.textContent = (data.error && data.error.message) || (r.status === 429 ? 'Too many requests. Wait a minute.' : 'AI could not answer. Try again.'); return; }
                    previous = ta.value; ta.value = data.text; undo.hidden = false;
                    ta.dispatchEvent(new Event('input', { bubbles: true }));
                    status.textContent = 'Draft added. Check it, then Save.';
                } catch (e) {
                    status.textContent = 'No connection.';
                } finally {
                    bar.querySelectorAll('button').forEach((x) => { x.disabled = false; });
                }
            });
            bar.appendChild(b);
        });
        bar.appendChild(undo); bar.appendChild(status);
        ta.insertAdjacentElement('afterend', bar);
    });
}

// First-party analytics (Admin › Analytics), counted like Google Analytics: a page view is sent only by a real
// browser that shows the page (never by crawlers, link previews or automated browsers), then which links and
// buttons are clicked, how long the page is actually read and how far it is scrolled. Sent with
// navigator.sendBeacon; nothing is sent from the control centre, and only a link's path is kept (never its query).
(() => {
    const token = document.querySelector('meta[name="csrf-token"]')?.content;
    if (!token || !navigator.sendBeacon || /^\/(admin|staff)(\/|$)/.test(location.pathname)) { return; }
    if (navigator.webdriver || /HeadlessChrome|PhantomJS|Lighthouse/i.test(navigator.userAgent)) { return; }
    const send = (data) => {
        const f = new FormData();
        f.append('_token', token);
        f.append('path', location.pathname);
        Object.entries(data).forEach(([k, v]) => { if (v !== null && v !== undefined) { f.append(k, String(v).slice(0, 300)); } });
        navigator.sendBeacon('/analytics/event', f);
    };
    const pv = document.querySelector('meta[name="arj-pv"]')?.content;
    let counted = false;
    const countView = () => {
        if (counted || !pv || document.visibilityState !== 'visible') { return; }
        counted = true;
        send({ type: 'pageview', pv });
    };
    // A tab opened in the background or prerendered counts only when the person actually looks at it.
    if (document.prerendering) { document.addEventListener('prerenderingchange', countView, { once: true }); } else { countView(); }
    document.addEventListener('click', (e) => {
        const el = e.target.closest('a[href], button, [data-track]');
        if (!el || el.closest('[data-no-track]')) { return; }
        const label = (el.dataset.track || el.getAttribute('aria-label') || el.textContent || '').replace(/\s+/g, ' ').trim();
        if (el.matches('input[type=password], [type=password]')) { return; }
        send({ type: 'click', label: label.slice(0, 200), target: el.tagName === 'A' ? el.getAttribute('href') : (el.form ? el.form.getAttribute('action') : null) });
    }, { capture: true, passive: true });
    let depth = 0;
    const measure = () => {
        const doc = document.documentElement;
        const seen = (window.scrollY + window.innerHeight) / Math.max(1, doc.scrollHeight);
        depth = Math.max(depth, Math.min(100, Math.round(seen * 100)));
    };
    window.addEventListener('scroll', measure, { passive: true });
    window.addEventListener('load', measure);
    let visibleSince = document.visibilityState === 'visible' ? Date.now() : null;
    let total = 0;
    let sent = false;
    const flush = () => {
        if (visibleSince) { total += Date.now() - visibleSince; visibleSince = null; }
        if (!sent && counted && total > 1000) { sent = true; measure(); send({ type: 'engage', seconds: Math.min(3600, Math.round(total / 1000)), depth }); }
    };
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'hidden') { flush(); } else { countView(); visibleSince = Date.now(); sent = false; total = 0; }
    });
    window.addEventListener('pagehide', flush);
})();

// Ads on free tool pages (Admin › Google & ads): Google AdSense, Ad Manager and Media.net units are filled only
// when they come near the screen, so ads never slow the page down. Units hidden on this screen size are skipped.
// Adsterra and custom code run where they are placed.
(() => {
    const units = [...document.querySelectorAll('ins.adsbygoogle:not([data-adsbygoogle-status]), .arj-gpt, .arj-mnet')];
    if (!units.length) { return; }
    let gptReady = false;
    const fill = (el) => {
        if (el.dataset.arjFilled || el.offsetParent === null) { return; }
        el.dataset.arjFilled = '1';
        try {
            if (el.matches('ins.adsbygoogle')) { (window.adsbygoogle = window.adsbygoogle || []).push({}); return; }
            if (el.classList.contains('arj-gpt')) {
                window.googletag = window.googletag || { cmd: [] };
                window.googletag.cmd.push(() => {
                    const g = window.googletag;
                    const slot = g.defineSlot(el.dataset.gptUnit, JSON.parse(el.dataset.gptSizes || '[]'), el.id);
                    if (!slot) { return; }
                    slot.addService(g.pubads());
                    if (!gptReady) { gptReady = true; g.pubads().enableLazyLoad({ fetchMarginPercent: 100, renderMarginPercent: 50 }); g.pubads().collapseEmptyDivs(); g.enableServices(); }
                    g.display(el.id);
                });
                return;
            }
            if (el.classList.contains('arj-mnet')) {
                window._mNHandle = window._mNHandle || { queue: [] };
                window._mNHandle.queue.push(() => window._mNDetails.loadTag(el.id, el.dataset.mnetSize, el.id));
            }
        } catch { /* blocked by an ad blocker */ }
    };
    if (!('IntersectionObserver' in window)) { units.forEach(fill); return; }
    const io = new IntersectionObserver((entries) => entries.forEach((e) => { if (e.isIntersecting) { io.unobserve(e.target); fill(e.target); } }), { rootMargin: '300px 0px' });
    units.forEach((u) => io.observe(u));
})();
