import { bindAccountEmail } from '../shared/account-email.js';
import { reportConnectionDiagnostic } from '../shared/connection-diagnostics.js';
import { beginCloudConnectionChange, publishCloudConnectionChange, watchCloudConnection } from '../shared/cloud-connection-sync.js';

/**
 * First-run setup (admin/views/onboarding/page.php). Steps are sections toggled by data-step;
 * Setup actions and the shared provider connection check run server-side.
 */
const __ = window.wp?.i18n?.__ || ((text) => text);
const sprintf = window.wp?.i18n?.sprintf || ((text, ...args) => { let next = 0; return text.replace(/%(?:(\d+)\$)?s/g, (_, position) => String(args[position ? position - 1 : next++])); });

const config = window.aipkitSetup || {};
// wp_localize_script serializes top-level booleans as strings.
['cloudConnected', 'resume', 'cloudConsent', 'websiteLater', 'finished', 'finishRetry'].forEach(key => { config[key] = config[key] === true || config[key] === '1'; });
const root = document.getElementById('aipkit-setup');

async function post(action, fields, keepalive = false, signal) {
    const body = new FormData();
    body.append('action', action);
    Object.entries(fields).forEach(([key, value]) => {
        if (Array.isArray(value)) value.forEach((item) => body.append(key + '[]', item));
        else body.append(key, value);
    });
    let json = null;
    try {
        const response = await fetch(config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body, keepalive, signal });
        json = await response.json();
    } catch (error) {
        throw new Error(__('The request failed. Check your connection and try again.', 'gpt3-ai-content-generator'));
    }
    reportConnectionDiagnostic(json?.data);
    if (!json || !json.success) {
        const error = json?.data || json?.error;
        throw Object.assign(new Error(typeof error?.message === 'string' ? error.message : __('Something went wrong. Please try again.', 'gpt3-ai-content-generator')), { data: error });
    }
    return json.data || {};
}

let cloudConnected = config.cloudConnected === true;
let pendingGoals = null;
const outcomeOps = new Set(['goals', 'cloud', 'use_key', 'chat_result', 'publish_bot', 'undo_bot', 'template', 'skip']);
const reportProgress = () => {
    if (cloudConnected) void post('aipkit_onboarding', { _wpnonce: config.nonce, op: 'progress' }, true).catch(() => {});
};
const setup = async (op, fields = {}) => {
    // Show the next step immediately, but keep later writes behind the selected modules.
    if (pendingGoals && op !== 'goals') await pendingGoals;
    const changingCloud = ['cloud', 'cloud_disconnect'].includes(op);
    const finishChange = changingCloud ? beginCloudConnectionChange() : () => {};
    try {
        const data = await post('aipkit_onboarding', { _wpnonce: config.nonce, op, ...fields });
        if (typeof data.connected === 'boolean') cloudConnected = data.connected;
        if (outcomeOps.has(op)) reportProgress();
        if (changingCloud) publishCloudConnectionChange();
        return data;
    } finally { finishChange(); }
};

if (root) {
    reportProgress();
    const $ = (selector) => root.querySelector(selector);
    const $$ = (selector) => [...root.querySelectorAll(selector)];
    const field = (name) => $(`[data-field="${name}"]`);
    const errorBox = $('.aipkit-setup__error');
    const preparation = $('.aipkit-setup__preparing');
    const contentTop = () => parseFloat(getComputedStyle(document.documentElement).scrollPaddingTop);
    // Only unsaved drafts belong in this tab. The saved key never enters the input.
    const keyDrafts = new Map();
    const keyInput = field('api_key');
    const keyProvider = field('provider');
    const keyButton = $('[data-action="key"]');
    const keyMessage = $('[data-key-message]');
    let keyRequest = null;
    let keyError = '';
    if (keyInput.value) keyDrafts.set(keyProvider.value, keyInput.value);

    const state = {
        step: 'goals',
        goals: Array.isArray(config.goals) ? config.goals : [],
        assistants: Array.isArray(config.assistants) ? config.assistants : [],
        assistant: '',
        pendingAccess: '',
        power: ['cloud', 'key', 'later'].includes(config.power) ? config.power : 'cloud',
        connection: typeof config.connection === 'string' ? config.connection : '',
        aiChoice: false,
        // Website setup uses Cloud for the account; retain the separate AI provider preference.
        aiPower: ['cloud', 'key', 'later'].includes(config.power) ? config.power : 'cloud',
        keyReady: false,
        busy: false,
        connectionCheck: 'idle',
        // The connection the chatbot should use, and the one it was last loaded with.
        chatModel: config.chatModel || '',
        chatWidget: '',
        welcome: '',
        publication: null,
        // Website picked with other tools: Do this later moves on to them (saved, so a reload keeps it); the checklist keeps website open.
        websiteLater: config.websiteLater === true,
        // Assistant links started on this screen.
        linkGrants: [],
        allowanceOffer: config.allowanceOffer,
        // What setup already produced, for the checklist: tried, published, created.
        results: new Set(Array.isArray(config.results) ? config.results : []),
        saved: new Set(Array.isArray(config.saved) ? config.saved : []),
    };
    let checkRequest = null;
    let pageGone = false;
    const copyTimers = new Map();
    const clearSetupCopy = button => {
        const previous = copyTimers.get(button);
        if (!previous) return;
        clearTimeout(previous.timer);
        button.textContent = previous.label;
        button.removeAttribute('data-copied');
        copyTimers.delete(button);
    };
    const clearSetupCopies = () => copyTimers.forEach((_, button) => clearSetupCopy(button));
    const copySetupText = (button, text) => buttonProgress(button, async () => {
        showError('');
        try { await navigator.clipboard.writeText(text); }
        catch (_) { clearSetupCopy(button); showError(__('Copying failed. Select the text and copy it yourself.', 'gpt3-ai-content-generator')); return; }
        if (pageGone) return;
        const previous = copyTimers.get(button);
        const label = previous?.label || button.textContent;
        clearTimeout(previous?.timer);
        button.setAttribute('data-copied', '');
        button.textContent = '✓ ' + __('Copied', 'gpt3-ai-content-generator');
        const timer = setTimeout(() => clearSetupCopy(button), 2000);
        copyTimers.set(button, { timer, label });
    });
    const verification = { generation: 0, timer: null, requestTimer: null, controller: null, attempt: '', grant: typeof config.websiteReadGrant === 'string' ? config.websiteReadGrant : '', until: 0, status: config.websiteReadGrant ? 'verified' : 'idle' };
    // A link waiting for Allow: a short automatic check while this screen is visible, then manual checks only.
    const linkWatch = { grant: '', timer: null, until: 0, manualAt: Infinity, turn: 0, request: null, checked: false, error: '' };
    const goalOrder = ['website', 'chatbot', 'forms'];
    const selectedTools = () => goalOrder.slice(1).filter(goal => state.goals.includes(goal));
    const firstSteps = { chatbot: 'try-chat', forms: 'try-forms' };

    function showError(message) {
        errorBox.textContent = message || '';
        errorBox.hidden = !message;
        // The retry button can be several screens below the alert on a phone.
        if (message && errorBox.getBoundingClientRect().top < contentTop()) window.scrollTo(0, 0);
    }

    // Local retries can run while Back remains available. Suppress repeated clicks on the same action.
    async function buttonProgress(button, work) {
        if (button.getAttribute('aria-busy') === 'true') return;
        button.setAttribute('aria-busy', 'true');
        try { return await work(); }
        finally { button.removeAttribute('aria-busy'); }
    }

    async function busy(button, work, onError = showError) {
        if (!button || state.busy) return undefined;
        state.busy = true;
        const pausedChat = state.step === 'try-chat';
        if (pausedChat) pauseChatWidget();
        const pausedChatGeneration = chatLoads;
        // The widget owns its controls, including streaming and consent state.
        const controls = $$('button, input, select, textarea').filter(control => !control.closest('[data-chat-widget]')).map((control) => [control, control.disabled]);
        controls.forEach(([control]) => { control.disabled = true; });
        showError('');
        try {
            return await buttonProgress(button, work);
        } catch (error) {
            onError(error.message, error.data);
            return undefined;
        } finally {
            controls.forEach(([control, disabled]) => { control.disabled = disabled; });
            state.busy = false;
            if (pausedChat && state.step === 'try-chat' && chatLoads === pausedChatGeneration) void loadChatWidget();
            renderGoals();
            renderPower();
            if (state.step === 'try-chat') {
                renderToolNavigation();
                if (button.hidden && button.dataset.action === 'publish-bot') toolNextButton().focus({ preventScroll: true });
                if (button.hidden && button.dataset.action === 'undo-bot') $('[data-action="publish-bot"]').focus({ preventScroll: true });
            } else if (document.activeElement === document.body && (button.hidden || button.isConnected === false)
                && state.power === 'cloud' && root.dataset.cloudReady === 'true') {
                $('[data-action="after-connect"]').focus();
            }
        }
    }

    function beginPreparation(phase) {
        root.dataset.preparing = phase;
        preparation.focus({ preventScroll: true });
        window.scrollTo?.(0, 0);
    }

    function go(step, { prepareUntil = 0 } = {}) {
        if (step !== 'connect') { cancelLaunch(); pauseWebsiteVerification(); watchAssistantLink(null); }
        if (step === 'connect' && state.step !== 'connect' && !checkRequest) { state.connectionCheck = 'idle'; }
        if (state.step === 'try-chat' && step !== 'try-chat') {
            const record = chatRecord();
            // Reuse the conversation, but start the next visit at the launcher.
            if (record?.state.isPopupOpen && !record.config.directVoiceMode) record.instance.closePopup();
            pauseChatWidget();
        }
        if (step === 'try-chat' && state.step !== step) introDone = false;
        if (step !== 'connect') accountEmail.cancel();
        if (step !== 'connect' || websiteFlow()) cancelKeyCheck();
        state.step = step;
        root.dataset.step = step;
        showError('');
        $$('.aipkit-setup__step').forEach((section) => { section.hidden = section.dataset.step !== step; });
        if (step === 'goals' && window.location.hash !== '#start') window.history?.replaceState(null, '', '#start');
        if (step.startsWith('try-')) {
            window.history?.replaceState(null, '', '#' + step);
            renderToolNavigation();
        }
        if (step === 'done') {
            window.history?.replaceState(null, '', '#finish');
            renderSummary(config.finishRetry ? __('Review your choices, then select Go to dashboard to try again.', 'gpt3-ai-content-generator') : '');
        }
        if (step === 'connect') renderPower();
        if (step === 'try-chat') {
            void loadChatWidget({ prepareUntil });
            // Keep keyboard navigation and returning to a conversation immediate.
            const reveal = !!stopPreparation && !preparation.matches(':focus-visible');
            $('.aipkit-setup__chat-step').classList.toggle('is-chat-intro', reveal);
            // Cached previews and exhausted budgets skip prepareChat. Reveal the heading before focusing it.
            if (!stopPreparation) delete root.dataset.preparing;
        }
        const heading = $(`.aipkit-setup__step[data-step="${step}"] h1`);
        if (heading) {
            heading.setAttribute('tabindex', '-1');
            (stopPreparation ? preparation : heading).focus({ preventScroll: true });
        }
        window.scrollTo?.(0, 0);
    }

    function renderGoals() {
        $$('[data-goal]').forEach((card) => card.setAttribute('aria-pressed', state.goals.includes(card.dataset.goal) ? 'true' : 'false'));
        $('[data-action="save-goals"]').disabled = state.busy || !state.goals.length;
    }

    const websiteGoal = () => state.goals.includes('website');
    const deferredWebsite = () => websiteGoal() && (root.dataset.websiteAddressBlocked === 'true' || root.dataset.websiteConnectionBlocked === 'true');
    const otherGoal = () => selectedTools()[0];
    // Website first: a website pick runs its connect steps before any other tool. With other tools picked,
    // Do this later or a site that can't be reached moves on to them; website-only keeps its own blocked screen.
    const websiteFlow = () => websiteGoal() && !state.aiChoice && (!otherGoal() || (!state.websiteLater && !deferredWebsite()));
    const toolGoal = () => Object.keys(firstSteps).find(key => firstSteps[key] === state.step);
    function adjacentTool(offset) {
        const tools = selectedTools();
        const index = tools.indexOf(toolGoal());
        return index < 0 ? undefined : tools[index + offset];
    }

    const toolNextButton = () => $('.aipkit-setup__step[data-step="' + state.step + '"] [data-next-tool]');
    function renderToolNavigation() {
        const saved = state.saved.has(toolGoal());
        const button = toolNextButton();
        button.textContent = saved ? __('Continue', 'gpt3-ai-content-generator') : button.dataset.nextTool;
        button.className = saved ? 'aipkit-setup__btn' : 'aipkit-setup__link';
        if (state.step === 'try-chat') {
            $('[data-action="publish-bot"]').disabled = state.busy || !state.chatWidget || !state.publication;
        }
    }

    // The active row carries the Bridge-confirmed app. Match the attempt by ID,
    // even if its original button was different. Never accept an older active row
    // for a newly started connection with the same name.
    const connectedAssistant = () => {
        const approved = state.assistants.find(item => item.state === 'active' && (item.setup || state.linkGrants.includes(item.grant_id)));
        if (approved) return approved;
        if (state.assistant || state.assistantAwaiting || state.linkGrants.length) return;
        return state.assistants.find(item => item.state === 'active');
    };
    const websiteReadConfirmed = (assistant = connectedAssistant()) => verification.status === 'verified' && verification.grant === assistant?.grant_id;
    const firstRequestAction = () => $(websiteReadConfirmed() ? '[data-action="after-connect"]' : '[data-action="copy-website-prompt"]');

    const assistantNames = { chatgpt: 'ChatGPT', claude: 'Claude', antigravity: 'Antigravity' };
    // A desktop plugin link opens the installer, not a conversation. Copy only for desktop clients.
    const assistantHomes = { chatgpt: ['ChatGPT', 'https://chatgpt.com/'], claude: ['Claude', 'https://claude.ai/new'] };
    function renderWebsiteHint(client) {
        const hint = $('[data-website-hint]');
        if (hint.dataset.client === client) return;
        hint.dataset.client = client;
        const home = assistantHomes[client];
        if (!home) {
            hint.textContent = sprintf(__('In %s, send this prompt.', 'gpt3-ai-content-generator'), assistantNames[client] || __('your assistant', 'gpt3-ai-content-generator'));
            return;
        }
        const link = document.createElement('a');
        link.textContent = home[0];
        link.href = home[1];
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        // Insert only the trusted assistant link. Translated instructions stay plain text.
        const instruction = __('In %s, select AI Puffer and send this prompt.', 'gpt3-ai-content-generator');
        const [before, after] = instruction.split(/%(?:1\$)?s/);
        hint.replaceChildren(before, link, after || '');
    }

    const websiteVerificationVisible = () => state.step === 'connect' && websiteFlow() && root.dataset.websiteReady === 'true' && state.connectionCheck === 'passed' && !deferredWebsite() && !!connectedAssistant();

    function pauseWebsiteVerification() {
        verification.generation++;
        clearTimeout(verification.timer); clearTimeout(verification.requestTimer);
        verification.timer = verification.requestTimer = null;
        verification.controller?.abort(); verification.controller = null;
    }
    function renderWebsiteVerification(assistant = connectedAssistant(), before = 0) {
        const step = $('[data-flow-step="connect"]');
        const prompt = $('[data-website-first-request]');
        const error = $('[data-website-verification]');
        const verified = websiteReadConfirmed(assistant);
        const status = assistant && verification.grant === assistant.grant_id ? verification.status : 'idle';
        const name = assistantNames[assistant?.client_hint];
        const title = verified ? sprintf(__('%s can read your website', 'gpt3-ai-content-generator'), name || __('Your assistant', 'gpt3-ai-content-generator'))
            : !assistant ? __('Connect an assistant', 'gpt3-ai-content-generator')
            : name ? sprintf(__('%s connected', 'gpt3-ai-content-generator'), name) : __('Assistant connected', 'gpt3-ai-content-generator');
        const heading = $('[data-flow-connect-title]');
        const focused = document.activeElement;
        if (verified && !prompt.hidden && !before) before = step.offsetHeight;
        if (heading.textContent !== title) heading.textContent = title;
        prompt.dataset.status = status;
        prompt.hidden = verified || (!assistant && $('[data-assistant-setup]').hidden);
        $('[data-website-hint]').hidden = !assistant;
        if (assistant && !verified) renderWebsiteHint(assistant.client_hint || 'other');
        error.hidden = status !== 'error';
        if (verified && focused && prompt.contains(focused)) $('[data-action="after-connect"]').focus({ preventScroll: true });
        else if (error.hidden && focused && error.contains(focused)) $('[data-action="copy-website-prompt"]').focus({ preventScroll: true });
        animateAssistantRow(step, before);
    }
    async function checkWebsiteRead(mode = 'check') {
        if (pageGone || !websiteVerificationVisible() || document.visibilityState === 'hidden') return;
        const grant = connectedAssistant()?.grant_id;
        if (mode === 'check' && verification.grant === grant && ['verified', 'error'].includes(verification.status)) return;
        pauseWebsiteVerification();
        if (!grant) { verification.status = 'error'; renderWebsiteVerification(); return; }
        if (verification.grant !== grant) { verification.attempt = ''; verification.until = 0; mode = 'start'; }
        if (mode === 'retry') { verification.attempt = ''; verification.until = 0; }
        // On return, check the local receipt once even if timed polling has ended.
        verification.grant = grant;
        verification.status = 'waiting';
        if (mode !== 'retry') renderWebsiteVerification();
        const generation = verification.generation;
        const controller = new AbortController(); verification.controller = controller;
        try {
            // Verification saves its attempt in the same WordPress option as the selection.
            if (pendingGoals) await pendingGoals;
            if (generation !== verification.generation) return;
            verification.requestTimer = setTimeout(() => controller.abort(), 8000);
            const data = await post('aipkit_onboarding', { _wpnonce: config.nonce, op: 'website_verification', mode, grant_id: grant, attempt_id: verification.attempt }, false, controller.signal);
            if (generation !== verification.generation || pageGone || !websiteVerificationVisible()) return;
            if (!['waiting', 'verified', 'timeout'].includes(data.status) || typeof data.attempt_id !== 'string' || !Number.isInteger(data.expires_at)) throw new Error();
            verification.attempt = data.attempt_id; verification.until = data.expires_at * 1000;
            verification.status = data.status;
            if (data.status === 'waiting' && Date.now() >= verification.until) verification.status = 'timeout';
            renderWebsiteVerification();
        } catch (_) {
            if (generation !== verification.generation) return;
            // A transport failure must not keep an unbounded watcher running.
            verification.status = 'error'; renderWebsiteVerification();
        } finally {
            if (generation === verification.generation) {
                clearTimeout(verification.requestTimer); verification.requestTimer = null; verification.controller = null;
                if (verification.status === 'waiting' && !pageGone && websiteVerificationVisible() && document.visibilityState !== 'hidden') {
                    verification.timer = setTimeout(() => { verification.timer = null; void checkWebsiteRead('check'); }, Math.min(5000, Math.max(0, verification.until - Date.now())));
                }
            }
        }
    }

    function renderRoute() {
        if (state.step !== 'connect' || !websiteFlow()) return;
        const site = root.dataset.websiteAddressBlocked !== 'true';
        const siteStep = $('[data-flow-step="site"]');
        const addressState = site ? 'complete' : 'blocked';
        if (siteStep.dataset.state !== addressState) {
            siteStep.dataset.state = addressState;
            $('[data-site-num]').textContent = site ? '✓' : '!';
            $('[data-site-title]').textContent = site ? __('Website address', 'gpt3-ai-content-generator') : __('Public HTTPS address needed', 'gpt3-ai-content-generator');
        }
        const note = $('[data-address-note]');
        if (note) note.hidden = site || state.connectionCheck === 'failed';
    }

    function renderConnectHead(website) {
        $('[data-connect-title]').textContent = website ? __('Connect your assistant', 'gpt3-ai-content-generator')
            : selectedTools().length === 1 ? $('[data-goal="' + otherGoal() + '"]').dataset.setupTitle : __('Choose how to run your AI tools', 'gpt3-ai-content-generator');
    }

    function renderKey() {
        const saved = keyProvider.selectedOptions[0]?.dataset.hasKey === 'true' && !keyInput.value;
        keyInput.placeholder = saved ? '••••••••••••••••' : __('Paste your key', 'gpt3-ai-content-generator');
        if (saved) keyInput.setAttribute('aria-description', __('Saved API key. Type to replace it.', 'gpt3-ai-content-generator'));
        else keyInput.removeAttribute('aria-description');
        keyButton.disabled = state.busy || (!saved && !keyInput.value.trim());
        keyButton.classList.toggle('aipkit-setup__btn--ghost', state.keyReady);
        if (keyRequest) {
            keyButton.setAttribute('aria-busy', 'true');
            keyButton.setAttribute('aria-disabled', 'true');
        } else {
            keyButton.removeAttribute('aria-busy');
            keyButton.removeAttribute('aria-disabled');
        }
        let status = saved ? __('Saved', 'gpt3-ai-content-generator') : '';
        if (keyRequest) status = __('Checking…', 'gpt3-ai-content-generator');
        else if (keyError) status = keyError;
        else if (state.keyReady) status = '✓ ' + __('Verified', 'gpt3-ai-content-generator');
        if (status) status = '(' + status + ')';
        keyMessage.dataset.state = keyError ? 'error' : state.keyReady ? 'verified' : '';
        if (keyMessage.textContent !== status) keyMessage.textContent = status;
    }

    function cancelKeyCheck() {
        if (!keyRequest) return;
        keyRequest.abort();
        keyRequest = null;
        renderKey();
    }

    function keyIssue(code) {
        state.keyReady = false;
        if (code === 'saved_key_missing') keyProvider.selectedOptions[0].dataset.hasKey = 'false';
        if (code === 'key_rejected' || code === 'saved_key_missing') keyInput.setAttribute('aria-invalid', 'true');
        switch (code) {
            case 'saved_key_missing': return __('Paste a new key', 'gpt3-ai-content-generator');
            case 'key_rejected': return __('Key rejected', 'gpt3-ai-content-generator');
            case 'key_changed': return __('Key changed. Check again.', 'gpt3-ai-content-generator');
            case 'key_forbidden': return __('Check key permissions', 'gpt3-ai-content-generator');
            case 'key_rate_limit': return __('Rate limit. Try later.', 'gpt3-ai-content-generator');
            case 'no_models': return __('No models. Try another key.', 'gpt3-ai-content-generator');
            case 'no_default': return __('Select a model in Settings', 'gpt3-ai-content-generator');
            case 'nonce_failure': return __('Session expired. Reload.', 'gpt3-ai-content-generator');
            case 'timeout': return __('Timed out. Try again.', 'gpt3-ai-content-generator');
            default: return __('Check failed. Try again.', 'gpt3-ai-content-generator');
        }
    }

    async function checkKey() {
        if (keyButton.disabled || state.busy || keyRequest) return;
        const provider = keyProvider.value;
        const option = keyProvider.selectedOptions[0];
        const apiKey = keyInput.value.trim();
        const verify = async () => {
            const request = new AbortController();
            keyRequest = request;
            keyError = '';
            keyInput.removeAttribute('aria-invalid');
            state.keyReady = false;
            showError('');
            renderPower();
            const timeout = setTimeout(() => request.abort(), 30000);
            const current = () => keyRequest === request && keyProvider.value === provider && keyInput.value.trim() === apiKey;
            try {
                if (pendingGoals) {
                    await Promise.race([pendingGoals, new Promise((_, reject) => request.signal.addEventListener('abort', reject, { once: true }))]);
                }
                if (!current()) return;
                const check = apiKey ? { operation: 'connect', api_key: apiKey, source: 'onboarding' } : { operation: 'check_saved' };
                const result = await post('aipkit_provider_connection', { _ajax_nonce: config.syncNonce, provider, ...check }, false, request.signal);
                if (!current()) return;
                if (request.signal.aborted) { keyError = keyIssue('timeout'); return; }
                option.dataset.hasKey = 'true';
                keyDrafts.delete(provider);
                keyInput.value = '';
                if (result.modelUnavailable) keyError = keyIssue(result.modelUnavailable);
                else state.keyReady = true;
            } catch (error) {
                if (current()) keyError = keyIssue(request.signal.aborted ? 'timeout' : error.data?.code);
            } finally {
                clearTimeout(timeout);
                if (keyRequest === request) {
                    keyRequest = null;
                    renderPower();
                }
            }
        };
        // A replacement is saved on success. Protect that write, but let users leave a saved-key check.
        if (!apiKey) return verify();
        const focus = document.activeElement;
        await busy(keyButton, verify);
        if (document.activeElement === document.body && (focus === keyInput || focus === keyButton)) {
            (state.keyReady ? keyButton : keyInput).focus({ preventScroll: true });
        }
    }

    function renderPower() {
        const website = websiteFlow();
        root.dataset.website = String(website);
        if (website) state.power = 'cloud';
        $$('[data-power-option="key"], [data-power-option="later"]').forEach(el => { el.hidden = website; });
        const updates = $('[data-updates-optin]');
        if (updates) updates.hidden = website || state.updatesSent || $('[data-cloud-marketing]').hidden || root.dataset.cloudPending === 'true';
        const connectionBlocked = deferredWebsite();
        const ready = root.dataset.cloud === 'connected' && root.dataset.websiteReady === 'true';
        const problem = $('[data-onboarding-connection-check]');
        if (!ready || state.connectionCheck === 'idle') {
            $('[data-check-message]').textContent = '';
            $('[data-check-results]').replaceChildren();
        }
        problem.hidden = !website || !ready || !$('[data-check-message]').textContent;
        $('[data-ai-options]').hidden = website && ready;
        // When the website can't connect, Continue can't work: Do this later becomes the main button instead.
        const later = $('[data-action="website-later"]');
        const laterFirst = website && connectionBlocked;
        const { before, focused } = renderAssistant();
        const active = connectedAssistant();
        // The server already knows this connection. Keep its rows in place during the
        // background check. Continue and new reads still require a successful check.
        const linked = state.step === 'connect' && website && ready && !connectionBlocked && !!active && state.connectionCheck !== 'failed';
        renderConnectHead(website);
        // Once an assistant is connected, Continue replaces Do this later; the first request stays visible, never required.
        later.hidden = !website || linked;
        later.className = laterFirst ? 'aipkit-setup__btn' : 'aipkit-setup__link';
        root.dataset.power = state.power;
        $$('[data-power-option]').forEach((option) => option.classList.toggle('is-on', option.dataset.powerOption === state.power));
        const next = $('[data-action="after-connect"]');
        const aiReady = state.power === 'cloud'
            ? root.dataset.cloud === 'connected' && root.dataset.cloudReady === 'true' : state.keyReady;
        // Website setup shows Continue only once an assistant is connected; never as a disabled button.
        next.hidden = laterFirst || (website && !linked);
        $('[data-cloud-offer]').hidden = website;
        const card = state.allowanceOffer;
        if (card) {
            const combined = websiteGoal() && card.combinedLabel;
            $('.aipkit-setup__offer-label').textContent = combined || card.label;
            $('.aipkit-setup__offer-amount').textContent = combined ? card.combinedAmount : card.amount;
            $('[data-offer-description]').textContent = card.description;
        }
        const editingEmail = !$('[data-cloud-email-editor]').hidden;
        // The account editor already provides Cancel. Only the plain signup field needs Back.
        $('[data-action="inbox-back"]').hidden = editingEmail;
        next.disabled = website ? state.busy || state.connectionCheck !== 'passed' || connectionBlocked || !ready || !active : state.busy || (state.power === 'cloud' && editingEmail) || (state.power !== 'later' && !aiReady);
        $('[data-action="cloud"]').textContent = website || root.dataset.cloudPending === 'true'
            ? __('Send verification link', 'gpt3-ai-content-generator') : __('Connect for free', 'gpt3-ai-content-generator');
        $('[data-action="cloud"]').disabled = state.busy || editingEmail || (!website && !field('consent').checked);
        $('[data-action="retry-cloud"]').disabled = state.busy || editingEmail;
        ['inbox-confirm', 'inbox-resend', 'inbox-change'].forEach(action => { $(`[data-action="${action}"]`).disabled = state.busy; });
        $('[data-action="disconnect-cloud"]').disabled = state.busy || editingEmail;
        renderKey();
        // The optional prompt is available as soon as the assistant choices appear.
        $('[data-flow-step="site"]').hidden = !website;
        $('[data-flow-step="connect"]').hidden = !website;
        // A private website cannot use a new assistant connection. Keep AI-only signup and existing verifications available.
        const waitForAddress = website && root.dataset.websiteAddressBlocked === 'true' && root.dataset.cloud !== 'connected' && root.dataset.cloudPending !== 'true';
        $('[data-flow-email-content]').hidden = (website && ready) || waitForAddress;
        $('[data-flow-email-summary]').hidden = !website || !ready;
        $('[data-flow-email-summary]').textContent = $('[data-cloud-email]').textContent;
        $('[data-email-num]').textContent = ready ? '✓' : '2';
        $('[data-flow-step="email"]').dataset.state = ready ? 'complete' : waitForAddress ? 'locked' : 'current';
        $('[data-flow-email-title]').textContent = ready ? __('Account ready', 'gpt3-ai-content-generator')
            : root.dataset.cloudPending === 'true' ? __('Confirm your email', 'gpt3-ai-content-generator') : __('Verify your email', 'gpt3-ai-content-generator');
        $('[data-flow-step="connect"]').dataset.state = !ready ? 'locked' : linked ? 'complete' : 'current';
        $('[data-connect-num]').textContent = linked ? '✓' : '3';
        $('[data-assistant-setup]').hidden = !website || !ready || connectionBlocked || linked;
        assistantChoices.forEach(pick => {
            pick.disabled = state.busy || !ready || connectionBlocked;
        });
        renderRoute();
        renderWebsiteVerification(linked ? active : null, before);
        if (linked) {
            if (focused) firstRequestAction().focus({ preventScroll: true });
            if (verification.grant !== active.grant_id || verification.status === 'idle') {
                void checkWebsiteRead('start');
            } else if (verification.status === 'waiting' && !verification.controller && !verification.timer) {
                void checkWebsiteRead(verification.attempt ? 'check' : 'start');
            }
        } else if (verification.controller || verification.timer) {
            pauseWebsiteVerification();
        }
        // Check once after verification. Returning focus never repeats this request.
        if (state.step === 'connect' && website && ready && !state.busy && state.connectionCheck === 'idle') {
            void checkConnection();
        }
    }

    // Reuse the AI options as a separate screen, without marking a connected website as deferred.
    function showAIChoice() {
        state.aiChoice = true;
        state.power = state.aiPower;
        pauseWebsiteVerification();
        watchAssistantLink(null);
        window.history?.replaceState(null, '', '#ai');
        go('connect');
    }

    /** A short line inside the inbox card: not confirmed yet, sent again, or what went wrong. */
    function inboxNote(message, tone = 'warn') {
        const note = $('[data-inbox-note]');
        note.textContent = message;
        note.hidden = !message;
        note.dataset.tone = tone;
    }

    function updateCloud(data) {
        const accountChanged = $('[data-cloud-email]').textContent !== (data.email || '');
        if (accountChanged) field('marketing').checked = false;
        if (accountChanged || (root.dataset.cloud === 'connected' && !data.connected && !data.pendingEmail)) {
            config.cloudConsent = field('consent').checked = false;
        }
        if (accountChanged || (root.dataset.websiteReady === 'true') !== (data.websiteReady === true) || (root.dataset.cloud === 'connected') !== (data.connected === true)) {
            cancelLaunch();
            state.connectionCheck = 'idle';
            if (accountChanged || !data.connected) {
                watchAssistantLink(null);
                rememberSetup('');
                Object.assign(state, { assistants: [], assistant: '', assistantChoosing: false, assistantAwaiting: '',
                    pendingAccess: '', linkGrants: [], assistantFailed: '', popupBlocked: false });
            }
        }
        if (data.allowanceOffer) state.allowanceOffer = data.allowanceOffer;
        cloudConnected = data.connected === true;
        root.dataset.cloud = data.connected ? 'connected' : 'none';
        $('[data-action="disconnect-cloud"]').hidden = !data.connected;
        root.dataset.cloudReady = String(data.ready === true);
        root.dataset.cloudPending = String(data.pendingEmail === true);
        if (!data.connected || data.websiteReady !== true) state.connectionCheck = 'idle';
        root.dataset.websiteReady = String(data.websiteReady === true);
        $('[data-assistant-terms]').hidden = data.websiteTermsAccepted === true;
        $('[data-cloud-account-controls]').hidden = !data.registered;
        $('[data-cloud-email-field]').hidden = !!data.registered;
        $('[data-cloud-marketing]').hidden = !!data.registered;
        $('[data-cloud-email]').textContent = data.email || '';
        const avatar = root.querySelector('.aipkit_cloud_account_avatar');
        if (avatar) avatar.textContent = (Array.from(data.email || '')[0] || '').toLocaleUpperCase();
        const caption = root.querySelector('.aipkit_cloud_account_caption');
        if (caption) caption.hidden = !!data.connected;
        const verified = root.querySelector('.aipkit_cloud_account_verified');
        if (verified) verified.hidden = !data.connected || data.emailVerified !== true;
        const accountChange = root.querySelector('[data-cloud-account-change]');
        if (accountChange) {
            accountChange.textContent = data.accountChangeMessage || '';
            accountChange.hidden = !data.accountChangeMessage;
        }
        $('[data-cloud-manage-email]').href = data.manageEmailUrl || '';
        $('[data-cloud-manage-email]').hidden = !!data.emailUpdate || !data.manageEmailUrl;
        $('[data-action="edit-email"]').hidden = !data.emailUpdate;
        const editor = $('[data-cloud-email-editor]');
        editor.dataset.emailAction = data.emailUpdate?.action || '';
        editor.dataset.emailSecurity = data.emailUpdate?.security || '';
        editor.dataset.ownershipSecurity = data.emailUpdate?.ownershipSecurity || '';
        editor.dataset.pendingEmail = data.emailUpdate?.pendingEmail || '';
        editor.dataset.emailModule = data.emailUpdate?.moduleId || '';
        $('[data-cloud-message]').textContent = data.message || '';
        $('[data-cloud-message]').hidden = !data.message || data.pendingEmail === true;
        // Check your inbox: the address, whether a resend exists for this account, and a fresh start once confirmed.
        $('[data-inbox-email]').textContent = data.email || '';
        const resend = $('[data-action="inbox-resend"]');
        resend.dataset.security = data.resendNonce || '';
        resend.hidden = data.connected === true && !data.resendNonce;
        if (!data.pendingEmail) { inboxNote(''); root.dataset.inboxEditing = 'false'; }
        $('[data-action="retry-cloud"]').hidden = !data.retry;
        if (!data.connected && state.chatModel.startsWith('AIPufferCloud:')) {
            resetChatWidget(); state.connection = ''; state.chatModel = '';
        }
        if (data.ready && data.provider && data.model && state.power === 'cloud') useConnection(data);
        renderPower();
    }

    watchCloudConnection('onboarding', () => post('aipkit_onboarding', { _wpnonce: config.nonce, op: 'cloud_state' }), updateCloud);

    const accountEmail = bindAccountEmail(root, {
        busy,
        onEdit: editing => {
            root.dataset.inboxEditing = String(editing && root.dataset.cloudPending === 'true');
            renderPower();
        },
        refresh: async () => {
            if (accountEmail.isEditing()) root.dataset.cloudReady = 'false';
            const data = await setup('cloud_state', { verify_email: 'yes' });
            updateCloud(data);
            publishCloudConnectionChange();
            return data;
        },
    });

    async function connectCloud({ checkEmail = false, selectAI = false, signup = false } = {}) {
        // Continue carries the displayed agreement only on an explicit click. Return checks reuse saved consent.
        const consent = field('consent').checked || (websiteFlow() && (!checkEmail || config.cloudConsent === true));
        const data = await setup('cloud', {
            email: field('cloud_email').value, check_email: checkEmail ? 'yes' : '',
            consent: consent ? 'yes' : 'no', website_only: websiteFlow() && !selectAI ? 'yes' : '',
            website_terms: signup && websiteFlow() ? $('[data-website-terms]').dataset.websiteTerms : '',
            marketing: !websiteFlow() && !$('[data-cloud-marketing]').hidden && field('marketing').checked ? 'yes' : '',
        });
        updateCloud(data);
        if (!checkEmail) root.dataset.inboxEditing = 'false';
        if (data.pendingEmail && consent) config.cloudConsent = true;
        return data;
    }

    async function checkEmailConfirmation(automatic = false) {
        try {
            await connectCloud({ checkEmail: true });
            if (!automatic && root.dataset.cloudPending === 'true') inboxNote(__('No confirmation yet. If you’ve opened the link, try again in a few seconds.', 'gpt3-ai-content-generator'));
        } catch (error) {
            inboxNote(error.message, 'bad');
        }
    }

    const assistantPanel = $('[data-assistant-panel]');
    const assistantChoices = $$('[data-assistant]');
    const choiceFor = client => assistantChoices.some(pick => pick.dataset.assistant === client) ? client : 'other';

    /** The validated hosted-bridge connection page, or an error. */
    function handoff(url, client) {
        let parsed;
        try { parsed = new URL(url); } catch (_) { throw new Error(assistantPanel.dataset.invalid); }
        if (parsed.protocol !== 'https:' || parsed.hostname !== 'mcp.aipuffer.org' || parsed.port || parsed.username || parsed.password || parsed.pathname !== '/connect' || !parsed.searchParams.get('ticket') || parsed.hash) throw new Error(assistantPanel.dataset.invalid);
        if (client === 'other') parsed.searchParams.set('surface', 'apps');
        else {
            parsed.searchParams.set('launch', '1');
            parsed.searchParams.set('surface', 'onboarding');
        }
        return parsed.href;
    }

    const usablePending = item => item.state === 'pending' && item.setup !== false
        && (!item.expires_at || item.expires_at * 1000 > Date.now());
    const pendingFor = client => state.assistants.find(item => usablePending(item) && item.client_hint === client);
    const setupStorage = 'aipkit-setup:' + config.ajaxUrl;
    // Scope the choice to this tab. Store only row IDs. All authority,
    // URLs and the current user/site still come from WordPress on every load.
    function rememberSetup(id) {
        try {
            if (!id) window.sessionStorage?.removeItem(setupStorage);
            else window.sessionStorage?.setItem(setupStorage, JSON.stringify({
                id, ids: state.linkGrants.slice(-5),
            }));
        } catch (_) { /* Storage is optional. */ }
    }

    function resumeSetup() {
        let saved;
        try { saved = JSON.parse(window.sessionStorage?.getItem(setupStorage) || 'null'); }
        catch (_) { /* Fall back to the current user's live rows. */ }
        const ids = Array.isArray(saved?.ids) ? saved.ids.slice(-5) : [];
        const current = state.assistants.filter(item => (usablePending(item) || item.state === 'active')
            && (ids.includes(item.grant_id) || item.setup === true));
        state.linkGrants = current.map(item => item.grant_id);
        const selected = current.find(item => item.grant_id === saved?.id);
        const resumed = selected || current.find(usablePending)
            || state.assistants.find(item => usablePending(item) && item.connect_url)
            || state.assistants.find(item => item.state === 'pending' && item.setup !== false && item.connect_url);
        if (resumed?.state === 'pending') {
            state.assistant = resumed.client_hint;
            state.pendingAccess = resumed.access_level || '';
        }
    }

    // Reveal the last step on short screens, keeping the assistant choices in view.
    function revealAssistant(instant = false) {
        if (assistantPanel.hidden || !assistantPanel.getBoundingClientRect) return;
        const panel = assistantPanel.getBoundingClientRect();
        const anchor = $('.aipkit-setup__picks').getBoundingClientRect();
        const offset = Math.min(anchor.top - contentTop(), panel.bottom + 12 - window.innerHeight);
        if (offset > 0) window.scrollBy({ top: offset, behavior: instant || window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth' });
    }

    // Keep the step number and previous rows anchored while the content below changes height.
    let rowMotion;
    function animateAssistantRow(row, before) {
        if (!before || !row.animate || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
        rowMotion?.cancel();
        const after = row.offsetHeight;
        if (after && before !== after) {
            rowMotion = row.animate([{ height: before + 'px', overflow: 'clip' }, { height: after + 'px', overflow: 'clip' }],
                { duration: 220, easing: 'cubic-bezier(.23, 1, .32, 1)' });
        }
    }

    function approvalFeedback(client, paused) {
        if (linkWatch.request?.manual) return __('Checking connection…', 'gpt3-ai-content-generator');
        if (linkWatch.error) return linkWatch.error;
        if (state.popupBlocked) return linkWatch.checked ? __('Still waiting for approval.', 'gpt3-ai-content-generator') : '';
        if (client === 'antigravity' && linkWatch.checked) return __('Still waiting. Submit the code in Antigravity under Accounts, then check again.', 'gpt3-ai-content-generator');
        if (paused) return linkWatch.checked
            ? __('Still waiting. Choose Allow, then check again.', 'gpt3-ai-content-generator')
            : __('Automatic checks paused. Check again after approval.', 'gpt3-ai-content-generator');
        if (!linkWatch.checked) return __('Waiting for approval. We’ll keep checking.', 'gpt3-ai-content-generator');
        if (!assistantNames[client]) return __('Still waiting. Finish setup in your app and choose Allow.', 'gpt3-ai-content-generator');
        /* translators: %s: assistant name, such as ChatGPT. */
        return sprintf(__('Still waiting. Return to %s and choose Allow when prompted.', 'gpt3-ai-content-generator'), assistantNames[client]);
    }

    function renderAssistant() {
        if (!state.assistant && !state.assistantChoosing) resumeSetup();
        const active = connectedAssistant();
        if (!active && state.assistantAwaiting && !pendingFor(state.assistant) && !launch) {
            const sibling = state.assistants.find(item => usablePending(item) && (item.setup || state.linkGrants.includes(item.grant_id)));
            if (sibling) chooseAssistant(sibling.client_hint);
        }
        const client = state.assistant;
        const pending = client ? pendingFor(client) : null;
        if (!active && pending && !state.assistantChoosing) {
            state.assistantAwaiting = pending.grant_id;
            if (!state.linkGrants.includes(pending.grant_id)) state.linkGrants.push(pending.grant_id);
        }
        if (active) rememberSetup('');
        else if (pending && !state.assistantChoosing && !launch) rememberSetup(pending.grant_id);
        let view = 'form';
        if (active) view = 'connected';
        else if (launch) view = 'opening';
        else if (client && !state.assistantChoosing) {
            if (state.assistantFailed) view = 'failed';
            else if (pending?.connect_url) {
                try {
                    handoff(pending.connect_url, client);
                    view = 'waiting';
                } catch (error) {
                    state.assistantFailed = error.message;
                    view = 'failed';
                }
            } else if (state.assistantAwaiting || state.assistants.some(item => item.client_hint === client && item.state === 'pending')) view = 'expired';
        }
        const opening = view === 'opening';
        const waiting = view === 'waiting';
        const panel = assistantPanel;
        const row = $('[data-flow-step="connect"]');
        const target = choiceFor(client);
        const changed = panel.dataset.client !== client || panel.dataset.state !== view;
        const before = changed && state.step === 'connect' ? row.offsetHeight : 0;
        const focused = changed && document.activeElement && $('[data-assistant-setup]').contains(document.activeElement);
        // A just-closed sibling can disappear one status read before the winner.
        const remaining = state.assistants.find(item => usablePending(item) && (item.setup || state.linkGrants.includes(item.grant_id)));
        watchAssistantLink(websiteFlow() && root.dataset.websiteReady === 'true' && client && !active && !launch && !deferredWebsite()
            ? (waiting ? pending : remaining) : null);
        $('[data-onboarding-assistant]').hidden = view === 'connected';
        panel.hidden = view === 'form' || view === 'connected';
        for (const pick of assistantChoices) {
            pick.setAttribute('aria-expanded', String(!panel.hidden && target === pick.dataset.assistant));
        }
        const again = $('[data-action="assistant-again"]');
        const check = $('[data-action="check-assistant"]');
        const actions = $('[data-assistant-handoff]');
        const notice = $('[data-assistant-notice]');
        const recovery = target === 'other' || view === 'failed' || (waiting && state.popupBlocked);
        const destination = recovery ? $('[data-assistant-recovery]') : $('[data-primary-check]');
        // Share the action row without disturbing focus during background checks.
        if (actions.parentElement !== destination) {
            const messageSlot = recovery ? destination : $('[data-primary-next]');
            messageSlot.appendChild(notice);
            destination.appendChild(actions);
        }
        panel.dataset.state = view;
        panel.dataset.client = client;
        const paused = Date.now() >= linkWatch.until;
        const fallback = state.popupBlocked || paused || Date.now() >= linkWatch.manualAt;
        const checkFocused = document.activeElement === check;
        check.hidden = !waiting || !fallback;
        check.disabled = state.busy;
        // Keep keyboard focus on the button while the shared status request runs.
        if (linkWatch.request?.manual) {
            check.setAttribute('aria-busy', 'true');
            check.setAttribute('aria-disabled', 'true');
        } else {
            check.removeAttribute('aria-busy');
            check.removeAttribute('aria-disabled');
        }
        const status = $('[data-assistant-waiting]');
        status.hidden = !opening && !(waiting && !fallback);
        actions.hidden = panel.hidden;
        again.hidden = view !== 'failed' && view !== 'expired';
        if (!panel.hidden) {
            const title = view === 'expired' ? __('Link expired', 'gpt3-ai-content-generator')
                : view === 'failed' ? __('Connection failed', 'gpt3-ai-content-generator') : '';
            const result = check.hidden ? '' : approvalFeedback(client, paused);
            const message = view === 'failed' ? state.assistantFailed
                : view === 'expired' && target === 'other' ? panel.dataset.expired
                    : waiting && state.popupBlocked ? panel.dataset.popup : '';
            // Do not rewrite live regions or focus on a status poll.
            const update = (node, value) => {
                if (node.textContent !== value) node.textContent = value;
            };
            if (!status.hidden) {
                const label = !opening ? __('Waiting for approval…', 'gpt3-ai-content-generator')
                    : target === 'other' ? __('Opening setup…', 'gpt3-ai-content-generator')
                        : sprintf(__('Opening %s…', 'gpt3-ai-content-generator'), assistantNames[client]);
                update(status, label);
            }
            notice.hidden = !title && !message;
            update($('[data-assistant-title]'), title);
            $('[data-assistant-title]').hidden = !title;
            update($('[data-assistant-text]'), message);
            $('[data-assistant-text]').hidden = !message;
            $('[data-assistant-directions]').hidden = recovery;
            if (changed) {
                $$('[data-client-guide]').forEach(guide => {
                    guide.toggleAttribute('inert', guide.dataset.clientGuide !== target);
                });
            }
            if (!again.hidden) update(again, view === 'expired' ? __('Start again', 'gpt3-ai-content-generator') : __('Try again', 'gpt3-ai-content-generator'));
            update($('[data-assistant-result]'), result);
            if (checkFocused && !again.hidden) again.focus({ preventScroll: true });
        }
        return { before, focused };
    }

    function pauseLinkCheck() {
        clearTimeout(linkWatch.timer);
        linkWatch.timer = null;
        linkWatch.request?.controller.abort();
        linkWatch.request = null;
    }

    /**
     * Setup only: while a link waits for Allow and this screen is visible, ask the bridge every few seconds whether
     * it was approved (one status read, nothing else). Hidden tabs pause and check again on return; it stops once
     * connected, skipped or left, and after five minutes the manual check takes over.
     */
    function watchAssistantLink(pending) {
        const grant = pending && state.step === 'connect' && !pageGone ? pending.grant_id : '';
        if (grant !== linkWatch.grant) {
            pauseLinkCheck();
            Object.assign(linkWatch, { grant, until: Date.now() + 300000, manualAt: Infinity, checked: false, error: '' });
        }
        if (!grant || document.visibilityState === 'hidden' || linkWatch.timer || linkWatch.request) return;
        const remaining = pending.expires_at ? pending.expires_at * 1000 - Date.now() : Infinity;
        // Once polling stops, only the local expiry can change the instructions.
        if (Date.now() >= linkWatch.until) {
            if (pending.expires_at) linkWatch.timer = setTimeout(() => { linkWatch.timer = null; renderPower(); }, remaining);
        } else {
            linkWatch.timer = setTimeout(() => { linkWatch.timer = null; void pollAssistantLink(grant); }, Math.min(4000, remaining, linkWatch.until - Date.now()));
        }
    }

    async function pollAssistantLink(grant, manual = false) {
        if (!grant || grant !== linkWatch.grant || pageGone || state.step !== 'connect' || !websiteFlow() || document.visibilityState === 'hidden') return;
        if (linkWatch.request && (!manual || linkWatch.request.manual)) return;
        if (state.busy || (!manual && Date.now() >= linkWatch.until)) { renderPower(); return; }
        const links = state.assistants.filter(item => usablePending(item) && (item.setup || item.grant_id === grant || state.linkGrants.includes(item.grant_id)));
        if (!links.some(item => item.grant_id === grant)) { renderPower(); return; }
        // Join a poll for this exact link. A click never checks a sibling instead.
        if (linkWatch.request?.id === grant) {
            linkWatch.request.manual = true;
            renderAssistant();
            return;
        }
        pauseLinkCheck();
        const id = manual ? grant : links[linkWatch.turn++ % links.length].grant_id;
        const controller = new AbortController();
        const request = { controller, id, manual };
        linkWatch.request = request;
        if (manual) renderAssistant();
        const timeout = setTimeout(() => controller.abort(), 12000);
        try {
            const data = await post('aipkit_onboarding', { _wpnonce: config.nonce, op: 'assistant_status', grant_id: id }, false, controller.signal);
            if (linkWatch.request !== request) return;
            if (controller.signal.aborted || !Array.isArray(data.assistants)) throw new Error();
            state.assistants = data.assistants;
            if (id === grant) {
                if (data.checkFailed) throw new Error();
                linkWatch.error = '';
                if (request.manual) linkWatch.checked = true;
            }
        } catch (error) {
            if (linkWatch.request === request && id === grant) {
                linkWatch.manualAt = 0;
                linkWatch.error = error.data?.message || __('We couldn’t check the connection. Try again in a moment.', 'gpt3-ai-content-generator');
            }
        } finally {
            clearTimeout(timeout);
            if (linkWatch.request === request) {
                linkWatch.request = null;
                renderPower();
            }
        }
    }

    const connectionContext = () => [root.dataset.cloud, root.dataset.websiteReady, $('[data-cloud-email]').textContent].join('\n');

    async function assistantRequest(action, fields = {}) {
        const account = connectionContext();
        const data = await post('aipkit_mcp_settings', { _wpnonce: config.mcpNonce, surface: 'onboarding', mcp_action: action, ...fields });
        if (account !== connectionContext() || pageGone) return data;
        state.assistants = Array.isArray(data.assistants) ? data.assistants : [];
        if (action === 'connect') {
            publishCloudConnectionChange();
            $('[data-assistant-terms]').hidden = true;
            const created = data.pair?.grant_id || pendingFor(fields.client)?.grant_id;
            if (created && !state.linkGrants.includes(created)) state.linkGrants.push(created);
            return data;
        }
        renderPower();
        return data;
    }

    function checkConnection() {
        if (checkRequest) return checkRequest;
        state.connectionCheck = 'checking';
        checkRequest = runConnectionCheck().finally(() => {
            checkRequest = null;
            const retryFocused = document.activeElement === $('[data-action="check-connection"]');
            renderPower();
            if (retryFocused && state.step === 'connect' && websiteFlow() && state.connectionCheck === 'passed') {
                (connectedAssistant() ? firstRequestAction() : $('[data-assistant="chatgpt"]')).focus({ preventScroll: true });
            }
        });
        return checkRequest;
    }

    async function runConnectionCheck() {
        const message = $('[data-check-message]');
        const results = $('[data-check-results]');
        try {
            const checkedContext = connectionContext();
            const data = await post('aipkit_mcp_settings', { _wpnonce: config.mcpNonce, surface: 'onboarding', mcp_action: 'diagnostics' });
            if (typeof data.websiteBlocked !== 'boolean' || typeof data.addressBlocked !== 'boolean' || typeof data.ready !== 'boolean'
                || (!data.ready && (typeof data.message !== 'string' || !data.message || typeof data.diagnosticHtml !== 'string'))) {
                throw new Error(__('The connection check could not finish. Try again.', 'gpt3-ai-content-generator'));
            }
            if (connectionContext() !== checkedContext) throw new Error(__('The Cloud connection changed. Check again.', 'gpt3-ai-content-generator'));
            root.dataset.websiteAddressBlocked = String(data.addressBlocked);
            root.dataset.websiteConnectionBlocked = String(data.websiteBlocked || !data.ready);
            state.connectionCheck = data.ready ? 'passed' : 'failed';
            message.textContent = data.ready ? '' : data.message;
            results.innerHTML = data.ready ? '' : data.diagnosticHtml;
        } catch (error) {
            state.connectionCheck = 'failed';
            root.dataset.websiteConnectionBlocked = 'true';
            message.textContent = error.message;
            results.replaceChildren();
        }
    }

    function useConnection(data) {
        const model = `${data.provider}:${data.model}`;
        if (state.chatModel && state.chatModel !== model) {
            const previousBot = chatRecord()?.config;
            resetChatWidget();
            if (previousBot?.botId) window.aipkit_regenerateConversationUUID?.(previousBot);
        }
        state.chatModel = model;
        state.connection = data.label;
    }

    function renderSummary(retry = '') {
        const website = websiteGoal();
        const chatbot = state.goals.includes('chatbot');
        const forms = state.goals.includes('forms');
        const single = state.goals.length === 1;
        const active = website && connectedAssistant();
        const home = active && assistantHomes[active.client_hint];
        const assistant = assistantNames[active?.client_hint] || __('Your assistant', 'gpt3-ai-content-generator');
        const site = root.dataset.siteHost || __('your site', 'gpt3-ai-content-generator');
        // Returning to the website step sets power to Cloud, even for tools using a personal key.
        const aiReady = state.aiPower !== 'later' && Boolean(state.connection);
        const needsAI = (chatbot || forms) && !aiReady;
        const needsWebsite = website && !active;
        const pendingEmail = root.dataset.cloudPending === 'true';
        const live = state.saved.has('chatbot');
        const created = state.saved.has('forms');
        const waiting = needsWebsite || needsAI;
        const complete = !waiting && (!chatbot || live) && (!forms || created);
        let heading = __('You’re all set!', 'gpt3-ai-content-generator');
        if (retry) heading = __('We couldn’t finish setup', 'gpt3-ai-content-generator');
        else if (waiting) heading = __('Let’s finish setting up', 'gpt3-ai-content-generator');
        else if (!complete) heading = __('Your progress is saved', 'gpt3-ai-content-generator');
        else if (single && website) heading = sprintf(__('%s is connected!', 'gpt3-ai-content-generator'), assistant);
        else if (single && chatbot) heading = __('Your chatbot is live!', 'gpt3-ai-content-generator');
        else if (single && forms) heading = __('Your first AI form is ready!', 'gpt3-ai-content-generator');
        $('[data-done-heading]').textContent = heading;
        $('[data-done-spark]').hidden = !complete || !!retry;
        const note = $('[data-done-note]');
        note.hidden = complete && !retry;
        if (retry) note.setAttribute('role', 'alert');
        else note.removeAttribute('role');
        note.textContent = retry || (waiting
            ? __('You can pick this up again from your AI Puffer dashboard.', 'gpt3-ai-content-generator')
            : __('Come back to these tools anytime in AI Puffer.', 'gpt3-ai-content-generator'));

        function row(goal, visible, title, detail, ready = true) {
            const item = $(`[data-done-row="${goal}"]`);
            item.hidden = !visible;
            if (!visible) return;
            item.dataset.ready = String(ready);
            item.querySelector('[data-done-title]').textContent = title;
            item.querySelector('[data-done-status]').textContent = detail;
        }
        const pending = state.assistants.find(usablePending);
        const expired = !pending && state.assistants.some(item => item.state === 'pending' && item.setup !== false);
        const blocked = deferredWebsite();
        const connect = $('[data-done-connect]');
        connect.hidden = !needsWebsite;
        let title = single ? __('Website management', 'gpt3-ai-content-generator') : sprintf(__('%s is connected', 'gpt3-ai-content-generator'), assistant);
        let detail = active?.access_level === 'read_only' ? sprintf(__('Read-only access to %s.', 'gpt3-ai-content-generator'), site)
            : sprintf(__('Manage %s from your chats.', 'gpt3-ai-content-generator'), site);
        if (needsWebsite) {
            if (blocked) {
                title = __('Your site needs a check', 'gpt3-ai-content-generator');
                detail = sprintf(__('Review the connection issue for %s.', 'gpt3-ai-content-generator'), site);
                connect.textContent = __('Review connection', 'gpt3-ai-content-generator');
            } else if (pendingEmail) {
                title = __('Check your inbox', 'gpt3-ai-content-generator');
                detail = needsAI ? __('Follow the link in your email to continue setting up your tools.', 'gpt3-ai-content-generator')
                    : sprintf(__('Follow the link in your email to connect %s.', 'gpt3-ai-content-generator'), site);
                connect.textContent = __('Review email setup', 'gpt3-ai-content-generator');
            } else if (pending) {
                title = __('Waiting for approval', 'gpt3-ai-content-generator');
                detail = pending.client_hint === 'antigravity'
                    ? __('After approval, paste the code under Accounts in Antigravity and select Submit.', 'gpt3-ai-content-generator')
                    : sprintf(__('Approve access in %s, then check the connection.', 'gpt3-ai-content-generator'), assistantNames[pending.client_hint] || __('your app', 'gpt3-ai-content-generator'));
                connect.textContent = __('Check approval', 'gpt3-ai-content-generator');
            } else if (expired) {
                title = __('Your setup link expired', 'gpt3-ai-content-generator');
                detail = sprintf(__('Start again to approve access to %s.', 'gpt3-ai-content-generator'), site);
                connect.textContent = __('Get a new link', 'gpt3-ai-content-generator');
            } else {
                title = __('No assistant connected', 'gpt3-ai-content-generator');
                detail = sprintf(__('Choose which assistant can access %s.', 'gpt3-ai-content-generator'), site);
                connect.textContent = __('Connect an assistant', 'gpt3-ai-content-generator');
            }
        }
        row('website', website, title, detail, !!active);
        const activity = $('[data-done-activity]');
        activity.hidden = !active;
        activity.textContent = home ? __('View activity', 'gpt3-ai-content-generator') : __('View website activity', 'gpt3-ai-content-generator');
        const finish = $('[data-action="finish"]');
        finish.hidden = !home;
        finish.dataset.url = home ? home[1] : '';
        if (home) $('[data-finish-label]').textContent = sprintf(__('Open %s', 'gpt3-ai-content-generator'), home[0]);

        $('[data-done-ai]').classList.toggle('aipkit-setup__btn--ghost', needsWebsite);
        row('ai', needsAI && !(needsWebsite && pendingEmail && !blocked),
            chatbot && forms ? __('Connect AI for your chatbot and AI forms', 'gpt3-ai-content-generator')
                : chatbot ? __('Connect AI for your chatbot', 'gpt3-ai-content-generator') : __('Connect AI for your AI forms', 'gpt3-ai-content-generator'),
            __('Use AI Puffer credits or your own API key.', 'gpt3-ai-content-generator'), false);
        row('chatbot', chatbot && aiReady, live ? (single ? __('Chatbot', 'gpt3-ai-content-generator') : __('Your chatbot is live', 'gpt3-ai-content-generator'))
            : state.results.has('chatbot') ? __('You tested your chatbot', 'gpt3-ai-content-generator') : __('Your chatbot is private', 'gpt3-ai-content-generator'),
            live ? sprintf(__('Visitors can ask questions on %s.', 'gpt3-ai-content-generator'), site) : __('Visitors can’t see it until you add it to your site.', 'gpt3-ai-content-generator'));
        $('[data-done-site]').hidden = !live;
        $('[data-done-chatbot]').textContent = live ? __('Customize chatbot', 'gpt3-ai-content-generator') : __('Edit chatbot', 'gpt3-ai-content-generator');

        const draft = created && state.formPreview?.primary;
        row('forms', forms && aiReady, created ? state.formPreview?.title || __('AI form created', 'gpt3-ai-content-generator') : __('Choose your first form', 'gpt3-ai-content-generator'),
            draft ? __('Saved on a draft page. Visitors can’t see it yet.', 'gpt3-ai-content-generator')
                : created ? __('Find your form in AI Forms.', 'gpt3-ai-content-generator') : __('You haven’t created a form yet.', 'gpt3-ai-content-generator'));
        const manage = $('[data-done-forms]');
        manage.textContent = created ? __('Manage forms', 'gpt3-ai-content-generator') : __('Browse form templates', 'gpt3-ai-content-generator');
        const preview = $('[data-done-preview]');
        preview.hidden = !draft;
        if (draft) preview.href = draft;
        else preview.removeAttribute('href');

        $('[data-done-next]').hidden = !(active && websiteReadConfirmed(active));
        $('[data-done-next-title]').textContent = sprintf(__('Try next in %s', 'gpt3-ai-content-generator'), assistantNames[active?.client_hint] || __('your assistant', 'gpt3-ai-content-generator'));
        $('[data-next-prompt]').textContent = ['standard', 'trusted'].includes(active?.access_level)
            ? __('Write a welcome post for my site. Save it as a draft for review.', 'gpt3-ai-content-generator')
            : __('Read my three most recent posts and suggest a topic for my next one.', 'gpt3-ai-content-generator');
        const key = $('[data-done-key]');
        key.hidden = !(aiReady && state.aiPower === 'key' && (chatbot || forms));
        if (!key.hidden) key.textContent = sprintf(__('Your %s API key', 'gpt3-ai-content-generator'), keyProvider.selectedOptions[0].textContent.trim());
        $('[data-action="add-tool"]').hidden = goalOrder.every(goal => state.goals.includes(goal));
        $('[data-action="dashboard"]').classList.toggle('aipkit-setup__btn--ghost', waiting);
    }

    function firstResultStep() {
        if (state.power === 'later') return 'done';
        return firstSteps[otherGoal()] || 'done';
    }

    // Lazy-load each dependency once, allowing a failed request to be retried.
    const previewFiles = new Map();
    function previewFile(url, css = false) {
        if (previewFiles.has(url)) return previewFiles.get(url);
        const promise = new Promise((resolve, reject) => {
            const el = document.createElement(css ? 'link' : 'script');
            if (css) { el.rel = 'stylesheet'; el.href = url; }
            else el.src = url;
            el.onload = resolve;
            el.onerror = () => {
                el.remove();
                previewFiles.delete(url);
                reject(new Error(__('The chatbot preview could not load. Try again.', 'gpt3-ai-content-generator')));
            };
            document.head.appendChild(el);
        });
        previewFiles.set(url, promise);
        return promise;
    }

    async function previewRuntime() {
        if (!config.chatAssets) return;
        const { css, markdown, js } = config.chatAssets;
        await Promise.all([previewFile(css, true), window.markdownit || previewFile(markdown)]);
        if (!window.aipkit_initializeChatInstance) await previewFile(js);
    }

    // The real chatbot (the Chatbot module's widget), loaded for the connection chosen in this setup.
    let chatLoads = 0, chatNode = null;
    const chatRecord = () => chatNode && window.aipkitChatInstances?.[chatNode.id];
    let introTimer, stopPreparation, introDone = false;

    function endChatIntro() {
        clearTimeout(introTimer);
        introDone = true;
    }
    function scheduleChatIntro() {
        clearTimeout(introTimer);
        const record = chatRecord();
        if (introDone || !state.chatWidget || state.step !== 'try-chat' || !record || record.config.directVoiceMode
            || pageGone || document.visibilityState === 'hidden') return;
        // A cached widget resumes before Continue finishes. Check busy state when the timer fires.
        introTimer = setTimeout(() => {
            if (!introDone && !state.busy && record === chatRecord() && !record.state.isPopupOpen) record.instance.openPopup();
        }, window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 0 : 1200);
    }
    function pauseChatWidget() {
        chatLoads++;
        stopPreparation?.();
        clearTimeout(introTimer);
        chatRecord()?.lifecycle?.suspend();
        // A load still in flight must not initialize a hidden chatbot after leaving the step.
        if (!state.chatWidget) { $('[data-chat-widget]').innerHTML = ''; chatNode = null; }
    }
    function renderChatDetails(details = {}) {
        const rows = $$('[data-chat-detail]');
        rows.forEach(row => {
            const html = details[row.dataset.chatDetail] || '';
            row.querySelector('span').innerHTML = html;
            row.hidden = !html;
        });
        $('.aipkit-setup__chat-details').hidden = !rows.some(row => !row.hidden);
    }
    function resetChatWidget() {
        pauseChatWidget();
        state.chatWidget = '';
        state.welcome = '';
        state.publication = null;
        botError('');
        $('[data-action="publish-bot"]').disabled = true;
        chatNode = null;
        $('[data-chat-widget]').innerHTML = '';
        renderChatDetails();
    }
    function chatStatus(message, failed = false) {
        $('[data-chat-message]').textContent = message;
        $('[data-chat-status]').hidden = !message;
        renderPublication(failed);
        $('[data-action="load-chat"]').hidden = !failed;
    }

    // The header spans the WordPress content area. Keep the panel below it and
    // translate viewport coordinates back to the widget's reserved column.
    function beginChatDrag({ width, height }) {
        if (!window.matchMedia('(min-width: 901px) and (pointer: fine)').matches) return null;
        const header = $('.aipkit-setup__brand').getBoundingClientRect();
        const origin = $('[data-chat-widget]').getBoundingClientRect();
        const minTop = header.bottom + 8;
        const maxTop = Math.max(minTop, origin.top, window.innerHeight - height - 8);
        return (top, left) => ({
            top: Math.min(Math.max(top, minTop), maxTop) - origin.top,
            left: Math.min(Math.max(left, header.left + 8), header.right - width - 8) - origin.left,
        });
    }

    // One deadline from Continue. If the widget itself is slow, return to its normal loading state.
    function prepareChat(deadline) {
        const step = $('.aipkit-setup__chat-step');
        step.inert = true;
        root.dataset.preparing = 'reading';
        return new Promise(resolve => {
            const timer = setTimeout(() => stopPreparation(), deadline - Date.now());
            stopPreparation = () => {
                clearTimeout(timer);
                stopPreparation = null;
                delete root.dataset.preparing;
                step.inert = false;
                if (document.activeElement === preparation) $('[data-chat-title]').focus({ preventScroll: true });
                resolve(null);
            };
        });
    }

    function applyWelcome(widget, settings, copy) {
        // The shortcode renders the header and launcher before the chat runtime starts.
        if (copy.title) {
            settings.headerName = copy.title;
            const title = widget.querySelector('.aipkit_header_name');
            if (title) title.textContent = copy.title;
        }
        if (copy.hint) {
            settings.popupLabelText = copy.hint;
            const hint = widget.querySelector('.aipkit_popup_hint_text');
            if (hint) hint.textContent = copy.hint;
        }
        settings.text.initialGreeting = copy.greeting;
        settings.text.initialSubgreeting = copy.intro;
        settings.starters = copy.questions;
        state.welcome = copy.id;
    }

    async function loadChatWidget({ force = false, prepareUntil = 0 } = {}) {
        const box = $('[data-chat-widget]');
        if (!force && state.chatWidget && state.chatWidget === state.chatModel) {
            const record = chatRecord();
            if (!introDone && record) record.config.popupLabelEnabled = !!box.querySelector('.aipkit_popup_hint');
            record?.lifecycle?.resume();
            scheduleChatIntro();
            return;
        }
        resetChatWidget();
        const fallback = prepareUntil > Date.now() ? prepareChat(prepareUntil) : null;
        const load = ++chatLoads;
        const model = state.chatModel;
        const current = () => load === chatLoads && state.step === 'try-chat' && state.chatModel === model;
        if (!force) chatStatus(__('Loading your chatbot…', 'gpt3-ai-content-generator'));
        try {
            const [data] = await Promise.all([setup('chat_widget'), previewRuntime()]);
            if (!current()) return;
            // Choose once before initializing. No response can replace a visible conversation or starter.
            let welcome = data.welcome;
            const budget = prepareUntil - Date.now();
            if (fallback && stopPreparation && budget >= 1000 && welcome?.canGenerate) {
                root.dataset.preparing = 'writing';
                const refined = await Promise.race([
                    fallback,
                    setup('chat_welcome', { version: welcome.id, budget_ms: budget }).catch(() => null),
                ]);
                if (!current()) return;
                if (refined?.id && Date.now() < prepareUntil && stopPreparation) welcome = refined;
            }
            box.innerHTML = data.html || '';
            const widget = box.querySelector('.aipkit_popup_wrapper');
            const chat = widget?.querySelector('.aipkit_chat_container');
            if (!chat || typeof window.aipkit_initializeChatInstance !== 'function') throw new Error(__('Your chatbot could not be shown. Open it in Chatbots instead.', 'gpt3-ai-content-generator'));
            const settings = JSON.parse(widget.getAttribute('data-config') || '{}');
            // Use the bot's own welcome text without reading or consuming visitor dismissal history.
            settings.popupLabelFrequency = 'always';
            settings.popupLabelMode = 'always';
            settings.popupLabelAutoHideSeconds = 0;
            if (welcome?.id) applyWelcome(widget, settings, welcome);
            widget.setAttribute('data-config', JSON.stringify(settings));
            chatNode = chat;
            widget.addEventListener('focusin', endChatIntro);
            // Fade in place. A quick reopen can interrupt the fade and skip popupClosed.
            const resetPosition = () => chat._aipkitPopupDrag?.resetPosition();
            chat.addEventListener('aipkit:popupClosed', resetPosition);
            chat.addEventListener('aipkit:popupOpened', () => { resetPosition(); endChatIntro(); });
            chat._aipkitPopupHost = {
                beginDrag: beginChatDrag,
                focusAfterClick(event, target) {
                    if (event.detail === 0) target?.focus({ preventScroll: true });
                },
                dismissHint() {
                    endChatIntro();
                    chatRecord().config.popupLabelEnabled = false;
                },
            };
            // Keep the first-result metric tied to a completed reply, never a failed submission.
            chat.addEventListener('aipkit:messageReceived', () => { state.results.add('chatbot'); void setup('chat_result').catch(() => {}); }, { once: true });
            await window.aipkit_initializeChatInstance(widget);
            if (!current()) return;
            if (!widget.classList.contains('aipkit-initialized')) throw new Error(__('Your chatbot could not be shown. Try again or open it in Chatbots.', 'gpt3-ai-content-generator'));
            state.chatWidget = model;
            state.publication = data.publication;
            if (data.publication?.enabled) state.saved.add('chatbot');
            else state.saved.delete('chatbot');
            renderChatDetails(data.details);
            chatStatus('');
            renderToolNavigation();
            stopPreparation?.();
            scheduleChatIntro();
        } catch (error) {
            if (!current()) return;
            $('.aipkit-setup__chat-step').classList.remove('is-chat-intro');
            resetChatWidget();
            chatStatus(error.message, true);
        }
    }

    let finishRequest = null;
    let navigating = false;
    // A regular page request carries the save. Never send the nonce to an external destination.
    function openDashboard(destination) {
        if (navigating) return;
        const url = new URL(destination, window.location.href);
        if (url.origin !== new URL(config.dashboardUrl).origin) return;
        navigating = true;
        showError('');
        // Escape/Stop can cancel a navigation without firing pagehide.
        setTimeout(() => { navigating = false; }, 1500);
        if (config.finished) {
            window.location.assign(destination);
            return;
        }
        const form = $('[data-finish-form]');
        form.action = destination;
        form.elements.aipkit_finish.value = config.finishNonce;
        form.submit();
    }

    function openAssistant(button) {
        if (button.hidden || navigating || state.busy || finishRequest) return;
        let tab;
        try { tab = window.open(button.dataset.url, '_blank'); } catch (_) { /* Handled below. */ }
        if (!tab) {
            showError(__('Your browser blocked the assistant tab. Allow popups and try again, or choose View activity.', 'gpt3-ai-content-generator'));
            return;
        }
        tab.opener = null;
        showError('');
        if (config.finished) return;
        const nonce = config.finishNonce;
        finishRequest = post('aipkit_onboarding', { _wpnonce: config.nonce, op: 'finish', aipkit_finish: nonce }, true)
            .then(data => {
                if (nonce === config.finishNonce) {
                    config.finished = true;
                    if (state.step === 'done' && $('[data-done-note]').getAttribute('role') === 'alert') renderSummary();
                }
                if (data.changed) reportProgress();
            })
            .catch(() => {
                if (state.step === 'done' && nonce === config.finishNonce) {
                    renderSummary(__('Your assistant opened. Choose Go to dashboard to try saving again.', 'gpt3-ai-content-generator'));
                    window.scrollTo?.(0, 0);
                }
            })
            .finally(() => { finishRequest = null; });
        return finishRequest;
    }

    function showTemplate(section, data, focus = false) {
        state.formPreview = data;
        section.querySelector('[data-templates]').hidden = true;
        const result = section.querySelector('[data-template-result]');
        result.querySelector('[data-result-message]').textContent = data.message;
        [['primary', data.primary, data.primaryLabel], ['secondary', data.secondary, data.secondaryLabel]].forEach(([key, url, label]) => {
            const link = result.querySelector(`[data-result-${key}]`);
            link.hidden = !url;
            if (url) { link.href = url; link.textContent = label; }
        });
        result.hidden = false;
        section.querySelector('h1').textContent = __('Form created', 'gpt3-ai-content-generator');
        if (focus) (result.querySelector('[data-result-primary]:not([hidden])') || section.querySelector('[data-next-tool]')).focus();
    }

    async function createTemplate(trigger) {
        const section = trigger.closest('.aipkit-setup__step');
        const data = await busy(trigger, async () => {
            $('[data-form-name]').textContent = trigger.querySelector('strong').textContent;
            beginPreparation('form');
            try {
                return await setup('template', { template: trigger.dataset.template });
            } finally {
                delete root.dataset.preparing;
            }
        });
        if (!data) {
            trigger.focus({ preventScroll: true });
            return;
        }
        state.saved.add('forms');
        renderToolNavigation();
        showTemplate(section, data, true);
    }

    // Only one launch owns the progress indicator and the reserved browser tab.
    // A replacement may reuse an in-flight pairing, but never navigate the previous tab.
    let launch = null;
    let pairing = null;
    let assistantView = null;

    function cancelLaunch() {
        if (!launch) return;
        launch.button.removeAttribute('aria-busy');
        launch.tab?.close();
        launch = null;
    }

    function chooseAssistant(client) {
        cancelLaunch();
        clearSetupCopies();
        showError('');
        Object.assign(state, {
            assistant: client, assistantChoosing: !client, assistantFailed: '',
            assistantAwaiting: '', popupBlocked: false,
        });
    }

    function loadAssistants() {
        if (!websiteFlow() || root.dataset.websiteReady !== 'true' || deferredWebsite()) return;
        const request = assistantRequest('view').catch(error => {
            if (assistantView === request && state.step === 'connect' && websiteFlow()) showError(error.message);
        }).finally(() => {
            if (assistantView === request) assistantView = null;
        });
        assistantView = request;
    }

    async function startAssistant(client, button, retry = false) {
        if (state.busy || !websiteFlow() || state.step !== 'connect' || deferredWebsite()
            || root.dataset.cloud !== 'connected' || root.dataset.websiteReady !== 'true'
            || connectedAssistant() || launch?.client === client) return;
        if (!retry) chooseAssistant(client);

        const attempt = { client, button, tab: null };
        launch = attempt;
        button.setAttribute('aria-busy', 'true');
        try {
            attempt.tab = window.open('', '_blank');
            if (attempt.tab) attempt.tab.opener = null;
        } catch (_) { /* Keep the signed link available on the selected button. */ }
        renderPower();
        // A new tab can interrupt smooth scrolling. Leave the status in view before focus returns.
        revealAssistant(Boolean(attempt.tab));
        try {
            // An early click joins the existing checks; it cannot authorize a blocked site.
            if (pendingGoals || checkRequest || assistantView) await Promise.all([pendingGoals, checkRequest, assistantView]);
            // Finish any earlier write before consulting its updated list of pending links.
            if (pairing) await pairing.catch(() => { /* Its error belongs to the previous choice. */ });
            if (launch !== attempt || state.connectionCheck !== 'passed' || deferredWebsite() || connectedAssistant()) return;

            // Reopening a pending assistant is local. Only an explicit retry replaces a bad ticket.
            const pending = pendingFor(client);
            let url = pending?.connect_url;
            if (!url || retry) {
                const fields = { client };
                if (state.pendingAccess) fields.access_level = state.pendingAccess;
                pairing = assistantRequest('connect', fields).finally(() => { pairing = null; });
                const data = await pairing;
                if (launch !== attempt || state.connectionCheck !== 'passed' || deferredWebsite() || connectedAssistant()) return;
                url = data.pair?.connect_url || pendingFor(client)?.connect_url;
            }
            const link = handoff(url, client);
            rememberSetup(pendingFor(client)?.grant_id);
            if (attempt.tab && !attempt.tab.closed) {
                attempt.tab.location.replace(link);
                attempt.tab = null;
            } else {
                state.popupBlocked = true;
            }
            state.assistantFailed = '';
        } catch (error) {
            if (launch === attempt && state.connectionCheck === 'passed') {
                state.assistantFailed = error.message || __('Something went wrong. Try again.', 'gpt3-ai-content-generator');
            }
        } finally {
            if (launch === attempt) {
                cancelLaunch();
                state.assistantChoosing = false;
                renderPower();
                if (retry && button.hidden) $('[data-assistant="' + choiceFor(client) + '"]').focus({ preventScroll: true });
            }
        }
    }

    const actions = {
        'add-tool': () => {
            state.goals = [];
            renderGoals();
            go('goals');
        },
        'next-prompt': (button) => copySetupText(button, $('[data-next-prompt]').textContent.trim()),
        back: (button) => {
            if (state.step === 'connect' && state.aiChoice && !deferredWebsite()) {
                return busy(button, async () => {
                    if (state.websiteLater) await setup('website_later', { later: '' });
                    state.aiPower = state.power;
                    state.aiChoice = false;
                    state.websiteLater = false;
                    window.history?.replaceState(null, '', '#connect');
                    go('connect');
                });
            }
            if (state.step.startsWith('try-')) {
                const previous = adjacentTool(-1);
                if (previous) { go(firstSteps[previous]); return; }
                window.history?.replaceState(null, '', state.aiChoice ? '#ai' : '#connect');
                go('connect');
                return;
            }
            go(state.websiteReturn ? 'done' : 'goals');
        },
        skip: button => busy(button, async () => {
            cancelLaunch();
            const data = await setup('skip');
            window.location.assign(data.url || config.dashboardUrl);
        }),
        dashboard: () => openDashboard(config.dashboardUrl),
        finish: openAssistant,
        'done-open': button => openDashboard(button.href),
        done: (button) => {
            const next = () => go(firstSteps[adjacentTool(1)] || 'done');
            if (state.step === 'try-chat' && state.chatWidget && state.welcome && !state.saved.has('chatbot')) {
                return changeBot(button, 'defer_bot', next);
            }
            next();
        },
        'save-goals': async () => {
            if (state.busy || state.step !== 'goals' || !state.goals.length) return;
            const goals = goalOrder.filter(goal => state.goals.includes(goal));
            Object.assign(state, {
                goals, websiteLater: false, websiteReturn: false, aiChoice: false, power: state.aiPower,
                assistant: '', pendingAccess: '', assistantChoosing: false, assistantAwaiting: '', assistantFailed: '',
                popupBlocked: false, linkGrants: [],
            });
            window.history?.replaceState(null, '', '#connect');
            go('connect');
            // Back can change the selection during a save. Serialize writes and ignore superseded requests.
            const current = () => state.goals === goals && state.step === 'connect';
            const save = async () => {
                if (finishRequest) await finishRequest;
                const saved = await setup('goals', { goals });
                config.finished = false;
                config.finishNonce = saved.finishNonce;
            };
            const request = (pendingGoals ? pendingGoals.then(() => current() && save()) : save()).catch(error => {
                if (current()) throw error;
            });
            pendingGoals = request;
            loadAssistants();
            try {
                await request;
            } catch (error) {
                go('goals');
                showError(error.message);
            } finally {
                if (pendingGoals === request) pendingGoals = null;
            }
        },
        power: (button) => {
            accountEmail.cancel();
            if (button.dataset.power !== 'key') cancelKeyCheck();
            state.power = button.dataset.power;
            state.aiPower = state.power;
            renderPower();
        },
        cloud: (button) => {
            // Disabled inputs skip browser validation, so check before busy() locks the controls.
            if (!$('[data-cloud-email-field]').hidden && !field('cloud_email').reportValidity()) return;
            return busy(button, () => connectCloud({ signup: true }));
        },
        // Pending activation uses SDK signup. A connected account has a separate, owner-bound resend.
        'inbox-confirm': (button) => busy(button, checkEmailConfirmation),
        'inbox-resend': (button) => {
            inboxNote('');
            if (root.dataset.cloud === 'connected') {
                return accountEmail.resendEmail(button, $('[data-inbox-note]'), button.dataset.security);
            }
            return busy(button, async () => {
                try { if (!(await connectCloud()).pendingEmail) return; } catch (error) { inboxNote(error.message, 'bad'); return; }
                inboxNote(__('Confirmation requested. Check your inbox.', 'gpt3-ai-content-generator'), 'ok');
            });
        },
        'inbox-change': async (button) => {
            if (state.busy) return;
            inboxNote('');
            const edit = $('[data-action="edit-email"]');
            // A fresh SDK signup can return its pre-registration account controls. Refresh on
            // this explicit action so Change works immediately without a page reload or polling.
            if (root.dataset.cloud === 'connected' && edit?.hidden) {
                const data = await busy(button, () => setup('cloud_state'));
                if (!data) return;
                updateCloud(data);
            }
            root.dataset.inboxEditing = 'true';
            if (edit && !edit.hidden && !$('[data-cloud-account-controls]').hidden) edit.click();
            else if (!$('[data-cloud-email-field]').hidden) field('cloud_email').focus();
            else $('[data-cloud-manage-email]').focus();
        },
        'inbox-back': () => {
            field('cloud_email').value = $('[data-inbox-email]').textContent;
            root.dataset.inboxEditing = 'false';
            $('[data-action="inbox-change"]').focus();
        },
        'retry-cloud': (button) => busy(button, () => connectCloud()),
        'disconnect-cloud': (button) => busy(button, async () => {
            const data = await setup('cloud_disconnect');
            updateCloud(data);
        }),
        key: checkKey,
        // A deferred website stays on the checklist. Other tools share one AI choice.
        'website-later': (button) => busy(button, async () => {
            cancelLaunch();
            pauseLinkCheck();
            await setup('website_later', { later: 'yes' });
            state.websiteLater = true;
            if (!otherGoal() || state.websiteReturn) { go('done'); return; }
            accountEmail.cancel();
            showAIChoice();
        }),
        // Done checklist: Connect now returns to the website step; a site that can't connect from here opens Settings.
        'website-connect': async (button) => {
            if (deferredWebsite()) return openDashboard(button.href);
            // Keep a quick second "Do this later" behind the write it reverses.
            const clearLater = state.websiteLater && setup('website_later', { later: '' });
            if (clearLater) pendingGoals = clearLater;
            state.websiteLater = false;
            state.aiChoice = false;
            window.history?.replaceState(null, '', '#website');
            state.websiteReturn = Boolean(otherGoal());
            go('connect');
            loadAssistants();
            if (clearLater) {
                try { await clearLater; }
                catch (error) { if (state.step === 'connect') showError(error.message); }
                finally { if (pendingGoals === clearLater) pendingGoals = null; }
            }
        },
        'check-connection': button => buttonProgress(button, async () => {
            showError('');
            await checkConnection();
        }),
        'check-assistant': button => !button.hidden && pollAssistantLink(linkWatch.grant, true),
        'assistant-add': button => startAssistant(button.dataset.assistant, button),
        'assistant-again': button => startAssistant(state.assistant, button, true),
        'copy-website-prompt': (button) => {
            if (verification.status === 'timeout' && verification.grant === connectedAssistant()?.grant_id) void checkWebsiteRead('retry');
            return copySetupText(button, $('[data-website-prompt]').textContent.trim());
        },
        'after-connect': (button) => busy(button, async () => {
            const website = websiteFlow();
            if (website) {
                if (deferredWebsite() || !websiteVerificationVisible()) return;
                if (pendingGoals) await pendingGoals;
                // Back from Done, the other tools are already set up: never redo their AI connection.
                if (!otherGoal() || state.websiteReturn) { go('done'); return; }
                showAIChoice();
                return;
            }
            const prepareUntil = firstResultStep() === 'try-chat' && !state.saved.has('chatbot') ? Date.now() + 3000 : 0;
            // Show the same panel from the click through widget setup. Keep the provider form intact for retries.
            if (prepareUntil) beginPreparation('connecting');
            try {
                if (state.power === 'cloud') {
                    const data = await connectCloud({ selectAI: true });
                    // The website is connected but Cloud can't run AI yet (credits or models): show the AI choices and why.
                    if (!data.ready) return;
                }
                else if (state.power === 'key') {
                    if (!state.keyReady) throw new Error(__('Check your API key before continuing.', 'gpt3-ai-content-generator'));
                    try {
                        useConnection(await setup('use_key', { provider: keyProvider.value }));
                    } catch (error) {
                        // Another tab can change the stored credential or model after verification.
                        if (!['saved_key_missing', 'key_changed', 'no_default', 'no_models'].includes(error.data?.code)) throw error;
                        keyError = keyIssue(error.data.code);
                        return;
                    }
                }
                else if (state.power === 'later') {
                    // Remember this choice on reload without changing the site's provider.
                    await setup('ai_later');
                }
                // Cloud connect already registers the site; the optional updates box covers the other paths.
                if (state.power !== 'cloud' && !state.updatesSent && field('updates')?.checked && !$('[data-updates-optin]').hidden) {
                    const result = await setup('updates', { marketing: 'yes' });
                    if (!['confirmed', 'pending'].includes(result.status)) {
                        throw new Error(__('We couldn’t confirm your email signup. Try again or uncheck the email option to continue.', 'gpt3-ai-content-generator'));
                    }
                    state.updatesSent = true;
                    $('[data-updates-pending]').hidden = result.status !== 'pending';
                }
                // Only Continue starts personalization. Restoring a preview or navigating Back never does.
                go(firstResultStep(), { prepareUntil });
            } finally {
                // Connection failed or needs attention. Return to the existing provider form.
                if (root.dataset.preparing === 'connecting') {
                    const restoreFocus = document.activeElement === preparation;
                    delete root.dataset.preparing;
                    if (restoreFocus) $('[data-connect-title]').focus({ preventScroll: true });
                }
            }
        }),
        'retry-website-verification': (button) => buttonProgress(button, () => checkWebsiteRead('retry')),

        'load-chat': (button) => buttonProgress(button, () => loadChatWidget({ force: true })),
        'publish-bot': (button) => changeBot(button, 'publish_bot'),
        'undo-bot': (button) => changeBot(button, 'undo_bot'),
    };

    function botError(message, data) {
        if (data?.welcomeSaved) state.welcome = '';
        const error = $('[data-bot-error]');
        error.textContent = message;
        error.hidden = !message;
        if (message) error.scrollIntoView?.({ block: 'nearest' });
    }

    function changeBot(button, op, next) {
        const current = state.publication;
        if (!current || !state.chatWidget || (op === 'undo_bot' ? !current.undo : current.enabled)) return;
        botError('');
        return busy(button, async () => {
            const result = await setup(op, { bot: current.bot, model: state.chatWidget, welcome: state.welcome,
                replace: current.replace, undo: current.undo });
            state.welcome = '';
            if (next) { next(); return; }
            state.publication = result;
            if (result.enabled) state.saved.add('chatbot');
            else state.saved.delete('chatbot');
            renderPublication();
            $('[data-bot-status]').textContent = result.enabled ? $('[data-chat-success]').textContent.trim()
                : result.replace ? __('Previous chatbot restored.', 'gpt3-ai-content-generator') : __('Chatbot removed from your site.', 'gpt3-ai-content-generator');
        }, botError);
    }

    function renderPublication(failed = false) {
        const enabled = state.saved.has('chatbot');
        const publish = $('[data-action="publish-bot"]');
        const notice = $('#aipkit-setup-replacement');
        const replace = state.publication?.replace;
        $('[data-chat-title]').classList.toggle('is-preview', !failed && !enabled);
        $('[data-chat-title]').classList.toggle('is-enabled', enabled);
        $('[data-chat-intro]').hidden = enabled;
        publish.hidden = enabled;
        $('.aipkit-setup__published').hidden = !enabled;
        $('[data-action="undo-bot"]').hidden = !enabled || !state.publication?.undo;
        notice.hidden = !replace;
        if (replace) {
            notice.textContent = sprintf(__('This will replace “%s” as the chat bubble across your site.', 'gpt3-ai-content-generator'), state.publication.name || __('Untitled chatbot', 'gpt3-ai-content-generator'));
            publish.setAttribute('aria-describedby', notice.id);
        } else publish.removeAttribute('aria-describedby');
        publish.textContent = replace ? __('Replace chatbot', 'gpt3-ai-content-generator') : __('Add to my site', 'gpt3-ai-content-generator');
    }

    root.addEventListener('click', (event) => {
        if (state.busy) { event.preventDefault(); return; }
        const goal = event.target.closest('[data-goal]');
        if (goal) {
            const id = goal.dataset.goal;
            state.goals = state.goals.includes(id) ? state.goals.filter((item) => item !== id) : state.goals.concat(id);
            renderGoals();
            return;
        }
        const template = event.target.closest('[data-template]');
        if (template) { createTemplate(template); return; }
        const button = event.target.closest('[data-action]');
        if (button && actions[button.dataset.action]) {
            event.preventDefault();
            actions[button.dataset.action](button);
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || event.defaultPrevented || event.isComposing) return;
        const record = chatRecord();
        if (state.step === 'try-chat') {
            // Leave Escape to the widget for closing the panel or dismissing its welcome hint.
            if (record?.state?.isFullscreen) {
                event.preventDefault();
                record.actions.toggleFullscreenAction();
            }
            return;
        }
        // Keep the current setup request intact while it is in flight.
        if (state.busy) return;
        if (state.step === 'connect' && websiteFlow() && !assistantPanel.hidden) {
            event.preventDefault();
            const choice = $('[data-assistant="' + choiceFor(state.assistant) + '"]');
            chooseAssistant('');
            renderPower();
            choice.focus({ preventScroll: true });
            return;
        }
        // Never skip a saved setup from a screen where the skip action is hidden.
        if (state.step !== 'goals') return;
        event.preventDefault();
        actions.skip(root.querySelector('[data-action="skip"]'));
    });

    field('consent').addEventListener('change', renderPower);
    field('cloud_email').addEventListener('input', () => { field('marketing').checked = false; });
    const invalidateKey = () => {
        state.keyReady = false;
        keyError = '';
        cancelKeyCheck();
        keyInput.removeAttribute('aria-invalid');
        showError('');
        renderPower();
    };
    keyProvider.addEventListener('change', () => {
        keyInput.value = keyDrafts.get(keyProvider.value) || '';
        invalidateKey();
    });
    keyInput.addEventListener('input', () => {
        if (keyInput.value) keyDrafts.set(keyProvider.value, keyInput.value);
        else keyDrafts.delete(keyProvider.value);
        invalidateKey();
    });
    keyInput.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter' || event.isComposing) return;
        event.preventDefault();
        if (!event.repeat) void checkKey();
    });

    // Restore saved results without stealing focus or repeating setup.
    if (state.saved.has('chatbot')) renderPublication();
    if (config.previews?.forms) showTemplate($('.aipkit-setup__step[data-step="try-forms"]'), config.previews.forms);
    renderGoals();
    field('consent').checked = config.cloudConsent === true;
    const requested = window.location.hash.slice(1);
    if (requested === 'website') { state.websiteLater = false; state.websiteReturn = Boolean(otherGoal()); }
    const resume = state.goals.length && (['connect', 'website', 'ai'].includes(requested) || config.resume === true);
    const resumeTool = config.resume && state.chatModel && state.power !== 'later' && selectedTools().some(goal => firstSteps[goal] === requested);
    const resumeFinish = (config.resume || config.finished) && requested === 'finish';
    state.aiChoice = Boolean(websiteGoal() && otherGoal() && (resumeTool || resumeFinish || requested === 'ai'));
    renderPower();
    go(resumeTool ? requested : resumeFinish ? 'done'
        : requested === 'start' ? 'goals' : resume ? 'connect' : 'goals');
    if (config.finishRetry) {
        window.history?.replaceState(null, '', window.location.href.replace('&aipkit_finish_retry=1', ''));
        config.finishRetry = false;
    }
    // A return checks the same lightweight status as the bounded watcher, without usage or safety-level refreshes.
    let returning = false;
    async function resumeConnection(returned = true) {
        if (state.step !== 'connect' || state.busy || launch || returning || document.visibilityState === 'hidden') return;
        returning = true;
        try {
            if (accountEmail.isPending()) {
                if (returned) await accountEmail.checkPending();
            } else if (root.dataset.cloudPending === 'true' && root.dataset.inboxEditing !== 'true' && (config.cloudConsent === true || field('consent').checked || root.dataset.cloud === 'connected')) {
                await busy($('[data-action="inbox-confirm"]'), () => checkEmailConfirmation(true));
            }
            if (websiteFlow() && root.dataset.websiteReady === 'true' && !deferredWebsite() && linkWatch.grant) {
                // Give approval two polling intervals to arrive after returning from the app.
                if (returned && linkWatch.manualAt === Infinity) linkWatch.manualAt = Date.now() + 8000;
                await pollAssistantLink(linkWatch.grant);
            }
        } finally { returning = false; }
    }
    window.addEventListener('focus', () => resumeConnection());
    document.addEventListener('visibilitychange', () => {
        if (state.step === 'try-chat') scheduleChatIntro();
        if (document.visibilityState === 'hidden') {
            pauseWebsiteVerification();
            const checking = linkWatch.request?.manual;
            pauseLinkCheck();
            if (checking) renderAssistant();
        }
        else {
            void resumeConnection();
            if (websiteVerificationVisible() && ['waiting', 'timeout'].includes(verification.status)) {
                void checkWebsiteRead(verification.attempt ? 'check' : 'start');
            }
        }
    });
    window.addEventListener('pagehide', () => { pageGone = true; cancelKeyCheck(); stopPreparation?.(); clearTimeout(introTimer); cancelLaunch(); clearSetupCopies(); pauseWebsiteVerification(); watchAssistantLink(null); });
    window.addEventListener('pageshow', () => { pageGone = navigating = false; renderPower(); if (state.step === 'try-chat') scheduleChatIntro(); });
    // The SDK may have verified before this tab loaded, without a JS write to notify the original tab.
    if (window.location.search?.includes('aipkit_email_return=1')) {
        const url = new URL(window.location.href);
        url.searchParams.delete('aipkit_email_return');
        window.history.replaceState(window.history.state, '', url.toString());
        if (root.dataset.cloudPending !== 'true') publishCloudConnectionChange();
    }
    if (state.step === 'connect') void resumeConnection(false);
}
