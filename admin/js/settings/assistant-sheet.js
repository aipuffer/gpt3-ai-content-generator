/** One task per view. Only WordPress supplies account identities, links and effective permissions. */
const __ = window.wp?.i18n?.__ || (s => s);
const esc = value => String(value ?? '').replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;').replaceAll('"', '&quot;');
const icon = name => `<span class="dashicons dashicons-${name}" aria-hidden="true"></span>`;
const button = (op, label, style = 'link') => `<button type="button" data-do="${op}" class="${style}">${label}</button>`;
const primary = (op, label) => button(op, label, 'primary');
const actions = (...parts) => `<div class="actions">${parts.join('')}</div>`;
const group = rows => `<div class="choices">${rows}</div>`;
const title = (label, sub = '') => `<h3>${label}</h3>${sub && `<p>${sub}</p>`}`;
const note = (label, sub = '', action = '', kind = 'warn') => `<div class="note ${kind}"><strong>${label}</strong>${sub && `<p>${sub}</p>`}${action}</div>`;
const copy = text => `<div class="snippet"><span>${esc(text)}</span>${button('copy', __('Copy', 'gpt3-ai-content-generator'), 'small')}</div>`;
const tile = app => app ? `<span class="mark ${['chatgpt','claude','antigravity'].includes(app) ? app : 'other'}">${app === 'other' ? icon('screenoptions') : ''}</span>` : '';
const row = (op, label, sub = '', end = '', app = '', extra = '') => `<button type="button" class="choice" data-do="${op}" ${extra}>${tile(app)}<span><strong>${label}</strong>${sub && `<small>${sub}</small>`}</span>${end ? `<span class="chip">${end}</span>` : icon('arrow-right-alt2')}</button>`;
const help = () => ({
    trusted: __('Can publish, edit plugins and delete content without WordPress approval. Your assistant may still ask you to confirm.', 'gpt3-ai-content-generator'),
    standard: __('Can write drafts and upload new images. Asks before publishing or changing existing content.', 'gpt3-ai-content-generator'),
    read_only: __('Can read your site. Cannot make changes.', 'gpt3-ai-content-generator'),
});
export function setupLink(item) {
    if (!item?.own || !item.link) return '';
    try {
        const url = new URL(item.link);
        if (url.origin !== 'https://mcp.aipuffer.org' || url.pathname !== '/connect' || url.hash || url.username || url.password
            || !url.searchParams.get('ticket') || [...url.searchParams].length !== 1) return '';
        if (['chatgpt','claude','antigravity'].includes(item.app)) url.searchParams.set('launch', '1');
        else url.searchParams.set('surface', 'apps');
        return url.href;
    } catch { return ''; }
}

export function assistantScreen(model, ui, now) {
    const { rows, apps, levels, users, paused, enabled, unavailable, verified, address } = model;
    const { page, id, app, draft, expired, uncertain } = ui;
    const pending = rows.filter(r => r.state === 'pending' && !ui.hidden.has(r.id));
    const current = rows.filter(r => ['active','paused'].includes(r.state));
    const retry = rows.filter(r => r.state === 'revoked');
    const item = rows.find(r => r.id === id);
    const name = esc(item?.name || apps[app]);
    const summary = r => esc(r.label + ' · ' + r.user);
    const more = __('More apps', 'gpt3-ai-content-generator');
    const later = button('back', __('Cancel', 'gpt3-ai-content-generator'), 'quiet');
    const done = button('home', __('Done', 'gpt3-ai-content-generator'), 'quiet');
    const check = primary('check', __('Check status', 'gpt3-ai-content-generator'));
    const expiredLink = r => expired.has(r.id);
    const clock = r => `<span data-until="${r.until}"></span>`;
    const pausedNote = () => note(__('Changes paused for all assistants', 'gpt3-ai-content-generator'), __('They can still read your site.', 'gpt3-ai-content-generator'), unavailable ? '' : button('resume', __('Resume changes', 'gpt3-ai-content-generator')));
    const controls = () => enabled ? group(row('controls', __('Site controls', 'gpt3-ai-content-generator'))) : '';
    const add = () => {
        if (address) return '<div data-insert="address"></div>' + actions(primary('reload', __('Refresh settings', 'gpt3-ai-content-generator')));
        if (!verified) return '';
        const choices = Object.entries({ ...apps, other: more }).map(([key, label]) => {
            const waiting = pending.some(r => r.own && !r.grouped && r.app === key && r.actor === draft.actor && r.level === draft.level && !expiredLink(r));
            const action = waiting || ui.intent === key ? __('Continue', 'gpt3-ai-content-generator') : current.some(r => r.app === key) ? __('Add account', 'gpt3-ai-content-generator')
                : model.previous.includes(key) ? __('Reconnect', 'gpt3-ai-content-generator') : __('Connect', 'gpt3-ai-content-generator');
            return row('start', esc(label), '', key === 'other' ? '' : action, key, `name="client" value="${esc(key)}"`);
        });
        return title(current.length ? __('Add an assistant', 'gpt3-ai-content-generator') : __('Connect an assistant', 'gpt3-ai-content-generator')) +
            `<div data-mcp-connect>${group(choices.join(''))}</div><div class="access">${icon('shield')}<span><strong>${esc(levels[draft.level])}</strong> · ${esc(users[draft.actor])}</span>${button('access', __('Change', 'gpt3-ai-content-generator'))}</div><p class="hint">${help()[draft.level]}</p><div data-insert="terms"></div>`;
    };
    const permission = page === 'level';
    if (page === 'access' || permission) {
        // Saving Trusted again can widen access on installations with the earlier approval policy.
        const previous = permission && item.previous;
        const selected = permission ? (previous ? '' : item.level) : draft.level;
        return title(permission ? __('Change %s access', 'gpt3-ai-content-generator').replace('%s', name) : __('Assistant access', 'gpt3-ai-content-generator'),
            previous ? __('Choose a level. Selecting Trusted removes WordPress approval prompts for supported changes.', 'gpt3-ai-content-generator') :
                permission ? __('Applies only to this connection.', 'gpt3-ai-content-generator') : __('These settings apply to the next connection.', 'gpt3-ai-content-generator')) +
            '<form data-access>' + group(Object.entries(levels).map(([key, label]) => `<label class="choice"><input type="radio" name="level" required value="${esc(key)}" ${selected === key ? 'checked' : ''}><span><strong>${esc(label)}</strong><small>${help()[key]}</small></span></label>`).join('')) +
            (permission ? `<p>${summary(item)}</p>` : `<label class="actor">${__('WordPress user', 'gpt3-ai-content-generator')}<select name="actor">${Object.entries(users).map(([key, label]) => `<option value="${esc(key)}" ${Number(key) === draft.actor ? 'selected' : ''}>${esc(label)}</option>`).join('')}</select></label>`) +
            actions(`<button type="submit" class="primary">${permission ? __('Save access', 'gpt3-ai-content-generator') : __('Use these settings', 'gpt3-ai-content-generator')}</button>`, later) + '</form>';
    }
    if (page === 'manual' || page === 'wait') {
        const other = !Object.hasOwn(apps, item.app);
        const meta = `<p class="hint">${summary(item)}</p>`;
        if (!item.own) return title(name, __('Only the administrator who started this connection can open its link.', 'gpt3-ai-content-generator')) + meta + actions(done);
        if (expiredLink(item)) return title(__('Your setup link expired', 'gpt3-ai-content-generator'), __('Get a new 10-minute link to finish connecting %s.', 'gpt3-ai-content-generator').replace('%s', other ? __('your app', 'gpt3-ai-content-generator') : name)) + meta +
            actions(primary('renew', __('Get new link', 'gpt3-ai-content-generator')), button('dismiss', __('Dismiss', 'gpt3-ai-content-generator'), 'quiet'));
        if (uncertain.has(id) || item.until <= now || !setupLink(item)) return title(__('Did approval go through?', 'gpt3-ai-content-generator'),
            __('Check this setup before starting another. If you need a new link, cancel this setup first.', 'gpt3-ai-content-generator')) + meta + actions(check, button('cancel', __('Cancel setup', 'gpt3-ai-content-generator'), 'quiet'));
        const chatgpt = item.app === 'chatgpt';
        const desktop = item.app === 'antigravity';
        const cancel = button('cancel', __('Cancel setup', 'gpt3-ai-content-generator'), 'quiet');
        if (page === 'manual' && !other && !desktop) return title(__('Set up %s manually', 'gpt3-ai-content-generator').replace('%s', name)) +
            `<ol><li>${chatgpt ? __('Open Plugins → Add → Add custom MCP server in ChatGPT.', 'gpt3-ai-content-generator') : __('Open Customize → Connectors → Add custom connector in Claude.', 'gpt3-ai-content-generator')}</li><li>${__('Enter AI Puffer, paste this server URL and keep OAuth.', 'gpt3-ai-content-generator')}</li></ol>` +
            copy(model.server) + '<p>' + __('Finish in this browser and choose Allow.', 'gpt3-ai-content-generator') + '</p>' + actions(button('wait', __('Back to setup', 'gpt3-ai-content-generator')), cancel);
        const slow = item.until - now <= 300;
        const instruction = other ? __('Choose your app and follow its instructions.', 'gpt3-ai-content-generator') : desktop ?
            __('In Antigravity, choose Add for AI Puffer and sign in.', 'gpt3-ai-content-generator') : chatgpt ?
            __('In ChatGPT, select Install plugin if prompted, then Connect.', 'gpt3-ai-content-generator') : __('Choose Connect in Claude and sign in.', 'gpt3-ai-content-generator');
        return title(other ? __('Connect another app', 'gpt3-ai-content-generator') : __('Connect %s', 'gpt3-ai-content-generator').replace('%s', name)) +
            `<div class="waiting"><strong>${__('Waiting for approval', 'gpt3-ai-content-generator')}</strong>${clock(item)}</div>` +
            (ui.blocked ? note(__('Your browser blocked the new tab. Use the button below to continue.', 'gpt3-ai-content-generator')) : '') +
            `<ol><li>${instruction}</li><li>${__('Choose Allow when AI Puffer asks for access to this site.', 'gpt3-ai-content-generator')}</li>${desktop ? `<li>${__('Copy the code, paste it under Accounts in Antigravity and select Submit.', 'gpt3-ai-content-generator')}</li>` : ''}</ol>` +
            actions(`<a class="primary" href="${esc(setupLink(item))}" target="_blank" rel="noopener noreferrer">${other ? __('Open app guide', 'gpt3-ai-content-generator') : __('Open %s', 'gpt3-ai-content-generator').replace('%s', name)}${icon('external')}</a>`, slow ? check : '') +
            `<p class="hint">${slow && !desktop ? __('Finish approval in this browser, then check here.', 'gpt3-ai-content-generator') : __('We’ll check automatically when you return.', 'gpt3-ai-content-generator')}</p>` +
            `<div class="foot">${other || desktop ? '' : button('manual', __('Set up manually', 'gpt3-ai-content-generator'))}${cancel}</div>`;
    }
    switch (page) {
        case 'checking': return title(__('Checking your website…', 'gpt3-ai-content-generator')) + '<span class="loader"></span>';
        case 'problem': return title(__('Connection needs attention', 'gpt3-ai-content-generator'), esc(ui.problem.message)) + (ui.problem.diagnosticHtml || '') + actions(primary('restart', __('Try again', 'gpt3-ai-content-generator')), later);
        case 'duplicate': return title(__('Add another %s account?', 'gpt3-ai-content-generator').replace('%s', name), __('Switch accounts in %s before choosing Connect. Your current connection stays active.', 'gpt3-ai-content-generator').replace('%s', name)) + actions(primary('restart', __('Continue', 'gpt3-ai-content-generator')), later);
        case 'privacy': return title(__('What we share', 'gpt3-ai-content-generator')) + note(__('Website management', 'gpt3-ai-content-generator'), __('AI Puffer receives your site address, WordPress user and permissions, and records operations and usage. Your assistant receives the content it requests within that access.', 'gpt3-ai-content-generator'), '', 'info') + note(__('Your control', 'gpt3-ai-content-generator'), __('Disconnect access at any time. Your API keys stay private.', 'gpt3-ai-content-generator'), '', 'info') + actions(button('back', __('Back', 'gpt3-ai-content-generator')));
        case 'add': return add();
        case 'manage': return title(name, summary(item)) +
            (item.target ? note(__('Confirming access', 'gpt3-ai-content-generator'), __('Waiting for confirmation of %s. The safer permissions stay in effect.', 'gpt3-ai-content-generator').replace('%s', esc(levels[item.target])), check) :
                item.previous ? note(__('Previous approvals still apply', 'gpt3-ai-content-generator'), __('This earlier Trusted setup still asks before some changes. Saving Trusted again removes those WordPress prompts. Your assistant may still ask you to confirm.', 'gpt3-ai-content-generator')) : '') +
            group((unavailable ? '' : row('level', __('Safety level', 'gpt3-ai-content-generator'), esc(item.label))) +
            row('sample', __('Website activity', 'gpt3-ai-content-generator'), esc(item.used || __('No recent requests recorded', 'gpt3-ai-content-generator')))) +
            `<div class="foot">${button('remove', __('Disconnect %s', 'gpt3-ai-content-generator').replace('%s', name), 'quiet red')}</div>`;
        case 'success':
        case 'sample': return (page === 'success' ? note(__('Access approved for %s', 'gpt3-ai-content-generator').replace('%s', name), esc(item.used || __('Finish setup in your app, then try the request below.', 'gpt3-ai-content-generator')), '', 'good') : title(name, esc(item.used || __('No recent requests recorded', 'gpt3-ai-content-generator')))) +
            title(__('Try a request', 'gpt3-ai-content-generator'), __('Select AI Puffer in %s and send this prompt.', 'gpt3-ai-content-generator').replace('%s', name)) + copy(model.prompt) +
            actions(primary('home', __('Done', 'gpt3-ai-content-generator')), `<a href="${esc(model.usage)}">${__('Website activity', 'gpt3-ai-content-generator')}</a>`);
        case 'controls': return title(__('Site controls', 'gpt3-ai-content-generator'), __('These settings apply to every assistant on this site.', 'gpt3-ai-content-generator')) +
            group(paused ? (unavailable ? '' : row('resume', __('Resume changes', 'gpt3-ai-content-generator'))) : row('pause', __('Pause changes', 'gpt3-ai-content-generator'), __('Assistants can still read the site.', 'gpt3-ai-content-generator'))) +
            '<div data-insert="report"></div>' + actions(button('all', __('Turn off website management', 'gpt3-ai-content-generator'), 'quiet red'));
        case 'pause': return title(__('Pause changes for everyone?', 'gpt3-ai-content-generator'), __('All assistants can still read the site. Their safety levels stay the same.', 'gpt3-ai-content-generator')) + actions(primary('confirmPause', __('Pause changes', 'gpt3-ai-content-generator')), later);
        case 'remove':
        case 'cancel': return title(page === 'cancel' ? __('Cancel this setup?', 'gpt3-ai-content-generator') : __('Disconnect %s?', 'gpt3-ai-content-generator').replace('%s', name),
            __('This affects only the connection for %s. Other assistants won’t change.', 'gpt3-ai-content-generator').replace('%s', esc(item.user))) + actions(button('revoke', page === 'cancel' ? __('Cancel setup', 'gpt3-ai-content-generator') : __('Disconnect account', 'gpt3-ai-content-generator'), 'danger'), later);
        case 'all': return title(__('Turn off website management?', 'gpt3-ai-content-generator'), __('All assistants will lose access and unfinished setups will be canceled. Your chatbot, AI forms and account stay as they are.', 'gpt3-ai-content-generator')) +
            (current.length ? group(current.map(r => `<div class="choice">${tile(r.app)}<span>${esc(r.name)}<small>${summary(r)}</small></span></div>`).join('')) : '') + actions(button('disconnect', __('Turn off for this site', 'gpt3-ai-content-generator'), 'danger'), later);
    }
    const alerts = [
        model.approvals ? `<a class="notice-row" href="${esc(model.requestUrl)}">${__('Requests awaiting approval', 'gpt3-ai-content-generator')} (${model.approvals}) ${icon('arrow-right-alt2')}</a>` : '',
        paused ? pausedNote() : '',
        unavailable || ui.outage ? note(__('Couldn’t refresh connections', 'gpt3-ai-content-generator'), enabled && !paused ? __('You can still pause changes or turn off access in Site controls.', 'gpt3-ai-content-generator') : '', button('refresh', __('Try again', 'gpt3-ai-content-generator'))) : '',
        ...retry.map(r => note(esc(r.name) + ' · ' + __('Access blocked on this site', 'gpt3-ai-content-generator'), __('AI Puffer hasn’t confirmed the disconnect yet.', 'gpt3-ai-content-generator'), button('retry', __('Retry confirmation', 'gpt3-ai-content-generator')).replace('data-do=', `data-id="${esc(r.id)}" data-do=`))),
    ].join('');
    if (!current.length && !pending.length) return alerts + (unavailable ? '' : add()) + controls();
    const full = pending.filter(r => r.until > now).length >= 5;
    const heading = (text, showAdd) => `<div class="section"><h3>${text}</h3>${showAdd && verified && !unavailable && !full ? button('add', __('Add assistant', 'gpt3-ai-content-generator')) : ''}</div>`;
    return alerts + (current.length ? heading(__('Connected assistants', 'gpt3-ai-content-generator'), true) + group(current.map(r => row('manage', esc(r.name),
        summary(r) + (r.state === 'paused' ? ' · ' + __('Paused', 'gpt3-ai-content-generator') : r.used ? ' · ' + esc(r.used) : ''), r.target ? __('Confirm access', 'gpt3-ai-content-generator') : '', r.app, `data-id="${esc(r.id)}"`)).join('')) : '') +
        (pending.length ? heading(__('In progress', 'gpt3-ai-content-generator'), !current.length) + group(pending.map(r => row('wait', esc(r.name),
            !r.own ? __('Another administrator’s setup', 'gpt3-ai-content-generator') : expiredLink(r) ? __('Link expired', 'gpt3-ai-content-generator') : uncertain.has(r.id) || r.until <= now ? __('Check status', 'gpt3-ai-content-generator') :
                __('Waiting for approval', 'gpt3-ai-content-generator') + ' · ' + clock(r), !r.own ? __('Details', 'gpt3-ai-content-generator') : expiredLink(r) ? __('New link', 'gpt3-ai-content-generator') : __('Continue', 'gpt3-ai-content-generator'), r.app, `data-id="${esc(r.id)}"`)).join('')) : '') +
        (full ? note(__('Five setups in progress', 'gpt3-ai-content-generator'), __('Finish or cancel one before starting another.', 'gpt3-ai-content-generator')) : '') + controls();
}
