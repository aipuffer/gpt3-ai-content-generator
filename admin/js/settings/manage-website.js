/** Settings and dashboard share the same scoped assistant sheet. */
import { assistantScreen, setupLink } from './assistant-sheet.js';
import { watchPendingAssistant } from './pending-assistant.js';
import { cloudConnectionRevision, watchCloudConnection, publishCloudConnectionChange } from '../shared/cloud-connection-sync.js';
import { refreshWebsiteActions } from './cloud-connection.js';
const __ = window.wp?.i18n?.__ || (s => s);
const live = item => ['active', 'paused'].includes(item?.state);

window.aipkit_initManageWebsite = function () {
    const settings = document.getElementById('aipkit_settings_container');
    const pane = settings?.querySelector('#aipkit_cloud_website');
    if (!pane || settings.dataset.mcpBound) return;
    settings.dataset.mcpBound = 'true';
    window.aipkitMcpSettingsController?.dispose.abort();
    const dispose = new AbortController();
    const { signal } = dispose;
    const shell = settings.querySelector('#aipkit_cloud_panel');
    const back = shell.querySelector('[data-mcp-back]');
    const surface = () => pane.querySelector('[data-mcp-model]');
    const sheetOpen = () => settings.isConnected && !signal.aborted && !pageHidden
        && shell.dataset.cloudTab === 'website' && shell.classList.contains('aipkit-active') && Boolean(pane.getClientRects().length);
    const visible = () => document.visibilityState !== 'hidden' && sheetOpen();
    let model, busy = false, pageHidden = false, showing = false, revision = 0, clock, copied, reserved;
    const ui = { page: 'home', id: '', expired: new Set(), uncertain: new Set(), hidden: new Set() };
    const now = () => Math.floor(Date.now() / 1000);
    const find = id => model.rows.find(r => r.id === id);
    const feedback = (text = '', error = false) => {
        const message = pane.querySelector('[data-mcp-feedback]');
        message.textContent = text;
        message.hidden = !text;
        message.classList.toggle('is-error', error);
    };
    const load = () => {
        model = JSON.parse(surface().dataset.mcpModel);
        surface().removeAttribute('data-mcp-model');
        surfaceNode = pane.querySelector('.aipkit_mcp_focus');
        const offset = now() - model.now;
        const ordinal = new Map();
        for (const r of model.rows) {
            if (r.until) r.until += offset;
            if (!live(r)) continue;
            const n = (ordinal.get(r.name) || 0) + 1;
            ordinal.set(r.name, n);
            if (n > 1) r.name += __(' · account %s', 'gpt3-ai-content-generator').replace('%s', n);
        }
        if (!ui.draft || ui.owner !== model.actor || !model.users[ui.draft.actor]) ui.draft = { level: model.defaultLevel, actor: model.actor };
        ui.owner = model.actor;
    };
    let surfaceNode;
    const draw = (focus = false) => {
        clearTimeout(copied);
        const active = pane.contains(document.activeElement) ? document.activeElement : null;
        const deep = ui.page !== 'home';
        if (deep) pane.dataset.deep = '1'; else delete pane.dataset.deep;
        if (back) back.hidden = !deep || shell.dataset.cloudTab !== 'website';
        surfaceNode.classList.toggle('is-entering', focus);
        ui.intent = shell.dataset.websiteIntent;
        surfaceNode.innerHTML = assistantScreen(model, ui, now());
        for (const host of surfaceNode.querySelectorAll('[data-insert]')) {
            const key = host.dataset.insert;
            const template = pane.querySelector(`template[data-mcp-${key}]`);
            if (template) host.append(template.content.cloneNode(true));
            if (key === 'terms') {
                const share = document.createElement('button');
                share.type = 'button'; share.dataset.do = 'privacy'; share.className = 'link';
                share.textContent = __('What we share', 'gpt3-ai-content-generator');
                host.querySelector('p')?.append(' ', share);
            }
        }
        if (visible()) {
            if (focus) {
                const body = shell.querySelector('#aipkit_cloud_panel_body');
                if (body) body.scrollTop = 0;
                const heading = surfaceNode.querySelector('h3') || surfaceNode;
                heading.tabIndex = -1;
                heading.focus({ preventScroll: true });
            } else if (active?.dataset.do) {
                [...surfaceNode.querySelectorAll('[data-do]')].find(b => b.dataset.do === active.dataset.do &&
                    b.dataset.id === active.dataset.id && b.value === active.value)?.focus({ preventScroll: true });
            }
        }
        tick();
    };
    const go = (page, id = ui.id) => {
        ui.page = page;
        ui.id = page === 'home' || page === 'add' ? '' : id;
        ui.blocked = false;
        feedback();
        draw(true);
    };
    const home = () => go('home');
    const backTo = () => {
        const parent = { level: 'manage', remove: 'manage', sample: 'manage', cancel: 'wait', manual: 'wait', pause: 'controls', all: 'controls' };
        go(parent[ui.page] || (['access','privacy','duplicate','problem'].includes(ui.page) ? ui.from : 'home'));
    };
    const apply = (data, action = 'view', fields = {}) => {
        const template = document.createElement('template');
        template.innerHTML = data.html || '';
        const next = template.content.querySelector('#aipkit_cloud_website');
        if (!next?.querySelector('[data-mcp-model]')) throw new Error(__('Refresh Settings and try again.', 'gpt3-ai-content-generator'));
        const card = settings.querySelector('#aipkit_manage_website [data-mcp-card]');
        const replacement = template.content.querySelector('[data-mcp-card]');
        if (card && replacement) {
            card.querySelector('.aipkit_settings_provider_card_main').replaceChildren(...replacement.querySelector('.aipkit_settings_provider_card_main').childNodes);
            card.dataset.aipkitProviderConnected = replacement.dataset.aipkitProviderConnected;
        }
        const previous = find(ui.id);
        const draft = pane.querySelector('[data-access]');
        const selected = draft && new FormData(draft);
        const was = ui.page;
        const oldLevel = previous?.level;
        const wasEnabled = model.enabled;
        pane.replaceChildren(...next.childNodes);
        load();
        const enabled = model.enabled;
        if (wasEnabled !== enabled) {
            window.dispatchEvent(new CustomEvent('aipkit:website-management-changed', { detail: { enabled } }));
            if (!enabled) {
                document.querySelectorAll('[data-aipkit-website-usage="usage"]').forEach(host => {
                    host.dataset.mcpEnabled = '0';
                    if (!host.hasAttribute('data-website-invite')) host.hidden = true;
                });
                window.dispatchEvent(new CustomEvent('aipkit:website-usage-changed'));
            }
        }
        if (wasEnabled !== enabled || ['revoke', 'connect', 'disconnect'].includes(action)) void refreshWebsiteActions(document, true);
        if ('refreshed' in data) ui.outage = !data.refreshed;
        const item = find(ui.id);
        const preview = ['wait', 'manual', 'cancel'].includes(was);
        let message = '';
        if (action === 'connect' && data.pair) {
            ui.id = data.pair.grant_id;
            const pair = find(ui.id);
            if (!pair || !pair.own || pair.app !== fields.client) throw new Error(__('Reopen Settings to check this connection.', 'gpt3-ai-content-generator'));
            if (!pair.link) pair.link = data.pair.connect_url;
            for (const old of model.rows) {
                if (ui.expired.has(old.id) && old.actor === pair.actor && old.app === pair.app && old.level === pair.level) dismiss(old.id);
            }
            ui.page = 'wait';
        } else if (['revoke','disconnect','pause','resume'].includes(action)) {
            ui.page = 'home';
            ui.outage = false;
            if (action === 'disconnect') message = __('Website management is off.', 'gpt3-ai-content-generator');
            if (action === 'revoke' && !find(fields.grant_id)) message = previous?.state === 'pending' ?
                __('Setup canceled.', 'gpt3-ai-content-generator') : __('Connection removed.', 'gpt3-ai-content-generator');
        } else if (preview && live(item)) {
            ui.page = 'success';
            publishCloudConnectionChange();
        } else if ((ui.id && (!item || item.state === 'revoked')) || (!enabled && ['pause','controls','all'].includes(was))) {
            ui.page = 'home';
            message = previous?.state === 'pending' ? __('Setup ended. Choose an assistant to try again.', 'gpt3-ai-content-generator') : '';
        } else if (action === 'level' || action === 'recheck') {
            ui.page = 'manage';
            if (item && !item.target) message = __('Access updated.', 'gpt3-ai-content-generator');
        }
        if (ui.page === 'home') ui.id = '';
        if (unavailableForSetup() && ['add','access','duplicate'].includes(ui.page)) ui.page = 'home';
        draw(was !== ui.page && visible());
        if (selected && was === ui.page && oldLevel === item?.level) {
            for (const input of pane.querySelectorAll('[data-access] input')) input.checked = input.value === selected.get('level');
            const select = pane.querySelector('[data-access] select');
            if (select && model.users[selected.get('actor')]) select.value = selected.get('actor');
        }
        feedback(message);
    };
    const unavailableForSetup = () => model.unavailable || !model.verified || model.address;
    const api = (action, fields = {}, options = {}) => window.aipkit_apiRequest('aipkit_mcp_settings', {
        _wpnonce: pane.querySelector('[data-mcp-nonce]').value, surface: 'website', mcp_action: action, ...fields,
    }, options);
    const status = (id, abort) => api('assistant_status', { grant_id: id }, { signal: abort, timeout: 12000 });
    const valid = (seq, cloud) => !signal.aborted && settings.isConnected && seq === revision && cloud === cloudConnectionRevision();
    const dismiss = id => { ui.hidden.add(id); ui.expired.delete(id); };
    // A deadline only disables the link. Ask WordPress for the original grant before showing a retry.
    const reconcile = async (id, manual = false) => {
        // A tab reserved for a replacement link can immediately take focus on mobile.
        if (busy || !(manual ? sheetOpen() : visible()) || !find(id)) return;
        const seq = ++revision, cloud = cloudConnectionRevision();
        busy = true;
        watch.invalidate();
        if (manual) {
            pane.setAttribute('aria-busy', 'true');
            feedback(__('Checking approval…', 'gpt3-ai-content-generator'));
        }
        try {
            const result = await status(id, signal);
            if (!valid(seq, cloud)) return;
            if (manual) feedback();
            ui.uncertain.delete(id);
            ui.expired.delete(id);
            if (result.state === 'expired') {
                ui.expired.add(id);
                if (!find(id).own) dismiss(id);
                draw();
            } else if (result.state === 'pending') {
                draw();
                if (manual) feedback(__('Still waiting. Choose Allow in your assistant, then return here.', 'gpt3-ai-content-generator'));
            } else {
                const data = await api('view', { surface: '' });
                if (valid(seq, cloud)) apply(data);
            }
        } catch {
            if (valid(seq, cloud)) {
                ui.expired.delete(id);
                ui.uncertain.add(id);
                draw();
                feedback(__('Couldn’t confirm approval. Check your connection and try again.', 'gpt3-ai-content-generator'), true);
            }
        } finally {
            if (manual) pane.removeAttribute('aria-busy');
            busy = false;
            watch.sync();
            tick();
        }
    };
    let slow = false;
    function tick() {
        clearTimeout(clock);
        if (!visible()) return;
        const time = now();
        const items = model.rows.filter(r => r.state === 'pending' && !ui.hidden.has(r.id) && !ui.expired.has(r.id));
        const due = items.find(r => r.until <= time && !ui.uncertain.has(r.id));
        const item = find(ui.id);
        const threshold = item && ui.page === 'wait' && item.until - time <= 300;
        if (Boolean(threshold) !== slow) {
            slow = Boolean(threshold);
            if (threshold) { draw(); return; }
        }
        if (due && !busy) {
            ui.uncertain.add(due.id);
            void reconcile(due.id);
            draw();
            return;
        }
        for (const node of surfaceNode.querySelectorAll('[data-until]')) {
            const left = Math.max(0, Number(node.dataset.until) - time);
            node.textContent = Math.floor(left / 60) + ':' + String(left % 60).padStart(2, '0');
        }
        if (items.some(r => r.until > time)) clock = setTimeout(tick, 1000);
    }
    const refresh = async (remote = false) => {
        if (busy) return;
        const seq = ++revision, cloud = cloudConnectionRevision();
        try {
            const data = await api('view', { surface: remote ? 'website' : '' }, { signal });
            if (valid(seq, cloud) && !busy && (!remote || visible())) {
                ui.outage = false;
                apply(data);
            }
        } catch {
            if (valid(seq, cloud) && visible()) { ui.outage = true; draw(); }
        }
    };
    const watch = watchPendingAssistant({
        pending: () => model.rows.filter(r => r.state === 'pending' && r.own && !ui.hidden.has(r.id)).map(r => ({ id: r.id, expires: r.until * 1000 })),
        visible, busy: () => busy, signal, check: status, changed: () => refresh(),
    });
    const reserve = () => {
        try {
            reserved = window.open('', '_blank');
            if (reserved) reserved.opener = null;
        } catch { reserved?.close(); reserved = null; }
    };
    const release = () => { reserved?.close(); reserved = null; };
    const request = async (action, fields = {}) => {
        if (busy) return;
        const seq = ++revision, cloud = cloudConnectionRevision();
        const start = action === 'connect';
        const original = ui.page;
        const current = () => valid(seq, cloud);
        busy = true;
        watch.invalidate();
        feedback();
        if (start) { if (!reserved) reserve(); go('checking'); }
        pane.setAttribute('aria-busy', 'true');
        const controls = [...pane.querySelectorAll('button:not(:disabled),input:not(:disabled),select:not(:disabled)')];
        controls.forEach(b => { b.disabled = true; });
        try {
            if (start) {
                const report = await api('diagnostics', {}, { timeout: 35000 });
                if (!current() || ui.page !== 'checking' || !shell.classList.contains('aipkit-active')) return;
                if (!report.ready) { ui.problem = report; go('problem'); return; }
            }
            const data = await api(action, action === 'diagnostics' ? { surface: '' } : fields);
            if (!current()) return;
            apply(data, action, fields);
            if (start) {
                const href = setupLink(find(ui.id));
                if (href && reserved && !reserved.closed) {
                    reserved.location.replace(href);
                    reserved = null;
                } else { ui.blocked = true; draw(); }
            }
            if (action !== 'diagnostics') publishCloudConnectionChange();
        } catch (error) {
            if (!current()) return;
            if (start && ui.page === 'checking') go(original === 'duplicate' ? 'add' : ui.from || 'home');
            feedback(error.message || __('Connection unavailable. Try again.', 'gpt3-ai-content-generator'), true);
            if (error.status === 403 || error.code === 'invalid_nonce') {
                const reload = document.createElement('button');
                reload.type = 'button'; reload.dataset.do = 'reload'; reload.textContent = __('Refresh settings', 'gpt3-ai-content-generator');
                pane.querySelector('[data-mcp-feedback]').append(' ', reload);
            }
        } finally {
            release();
            pane.removeAttribute('aria-busy');
            controls.forEach(b => { b.disabled = false; });
            busy = false;
            if (cloud !== cloudConnectionRevision()) void refresh();
            watch.sync();
            tick();
        }
    };
    const start = (app, draft) => {
        const existing = model.rows.find(r => r.state === 'pending' && r.own && !r.grouped && r.app === app && r.level === draft.level && r.actor === draft.actor && !ui.hidden.has(r.id) && !ui.expired.has(r.id));
        if (existing) { release(); go('wait', existing.id); return; }
        void request('connect', { client: app, access_level: draft.level, act_as: draft.actor });
    };
    settings.addEventListener('submit', event => {
        const form = event.target.closest('[data-access]');
        if (!form || !pane.contains(form)) return;
        event.preventDefault();
        const data = new FormData(form);
        const level = data.get('level');
        if (busy || !Object.hasOwn(model.levels, level)) return;
        if (ui.page === 'level') void request('level', { grant_id: ui.id, access_level: level });
        else { ui.draft = { level, actor: Number(data.get('actor')) }; backTo(); }
    }, { signal });
    settings.addEventListener('click', async event => {
        const target = event.target.closest('[data-do], [data-mcp-back], [data-mcp-action]');
        if (!target || (!pane.contains(target) && target !== back)) return;
        event.preventDefault();
        if (busy) return;
        const id = target.dataset.id || ui.id;
        const item = find(id);
        const op = target.dataset.do || target.dataset.mcpAction || 'back';
        switch (op) {
            case 'back': return backTo();
            case 'reload': return window.location.reload();
            case 'refresh': return refresh(true);
            case 'access': case 'privacy': ui.from = ui.page; return go(op);
            case 'start':
                delete shell.dataset.websiteIntent;
                ui.from = ui.page;
                ui.app = target.value;
                if (ui.app !== 'other' && model.rows.some(r => live(r) && r.app === ui.app)) return go('duplicate');
                return start(ui.app, ui.draft);
            case 'restart': return start(ui.app, ui.draft);
            case 'renew':
                if (!item?.own || !ui.expired.has(id)) return;
                reserve();
                await reconcile(id, true);
                if (!ui.expired.has(id) || ui.uncertain.has(id) || ui.id !== id || !['wait', 'manual'].includes(ui.page) || !sheetOpen()) return release();
                ui.app = item.app;
                ui.from = 'home';
                ui.draft = { actor: item.actor, level: item.level };
                return start(ui.app, ui.draft);
            case 'dismiss': dismiss(id); return home();
            case 'check': return live(item) ? request('recheck', { grant_id: id }) : reconcile(id, true);
            case 'revoke': case 'retry': return request('revoke', { grant_id: id });
            case 'confirmPause': return request('pause');
            case 'disconnect': case 'resume': case 'diagnostics': return request(op);
            case 'copy': {
                const text = target.previousElementSibling;
                try {
                    await navigator.clipboard.writeText(text.textContent);
                    target.textContent = __('Copied', 'gpt3-ai-content-generator');
                    clearTimeout(copied);
                    copied = setTimeout(() => { target.textContent = __('Copy', 'gpt3-ai-content-generator'); }, 1800);
                } catch {
                    const range = document.createRange();
                    range.selectNodeContents(text);
                    window.getSelection()?.removeAllRanges();
                    window.getSelection()?.addRange(range);
                    feedback(__('Select the text and copy it.', 'gpt3-ai-content-generator'));
                }
                return;
            }
            default: go(op, id);
        }
    }, { signal });
    const reset = () => {
        delete shell.dataset.websiteIntent;
        ui.expired.forEach(dismiss); ui.uncertain.clear();
        ui.page = 'home'; ui.id = ''; ui.blocked = false; ui.outage = false;
        ui.draft = { level: model.defaultLevel, actor: model.actor };
        feedback();
        draw();
    };
    const sync = () => {
        if (!settings.isConnected) { dispose.abort(); return; }
        const open = visible();
        if (open !== showing) {
            showing = open;
            if (open && model.rows.length) void refresh(model.rows.some(live));
            watch.sync(open);
            tick();
        }
    };
    const observer = new MutationObserver(sync);
    observer.observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['class','hidden','data-cloud-tab'] });
    window.addEventListener('aipkit:provider-modal-closed', e => { if (e.detail?.modal === shell) { revision++; release(); reset(); } }, { signal });
    signal.addEventListener('abort', () => { observer.disconnect(); release(); clearTimeout(clock); clearTimeout(copied); }, { once: true });
    window.addEventListener('pagehide', () => { pageHidden = true; sync(); }, { signal });
    window.addEventListener('pageshow', () => { pageHidden = false; sync(); }, { signal });
    document.addEventListener('visibilitychange', sync, { signal });
    window.addEventListener('aipkit:cloud-connection-changed', () => { revision++; watch.invalidate(); home(); void refresh(); }, { signal });
    window.addEventListener('focus', () => {
        if (visible()) { sync(); watch.sync(true); }
        else if (settings.querySelector('[data-aipkit-settings-section="connections"]')?.hidden === false) void refresh();
    }, { signal });
    window.aipkitMcpSettingsController = { dispose, read: () => api('view', { surface: '' }), apply: data => {
        if (data && !busy && !signal.aborted) { revision++; apply(data); }
    } };
    watchCloudConnection('mcp-settings', () => window.aipkitMcpSettingsController.read(), data => window.aipkitMcpSettingsController.apply(data));
    load();
    reset();
    sync();
};
