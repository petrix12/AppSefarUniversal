const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../public/js/registration-email.js'), 'utf8');
const flush = () => new Promise(resolve => setImmediate(resolve));

function fixture(responses, { emailToken = 'email-token', mainToken = 'registration-token', dynamic = false, autoSubmit = false } = {}) {
    const events = {}, formEvents = {}, fieldEvents = {}, buttonEvents = {}, timers = new Map();
    let timerId = 0, now = Date.now();
    const calls = { fetch: [], registered: 0, reset: [] };
    const email = { value: 'maria@correo.invalid', reportValidity: () => true, addEventListener: (name, fn) => { fieldEvents[name] = fn; } };
    const fields = { email, _token: { value: 'csrf' }, nombres: { value: 'María' }, apellidos: { value: 'García' }, password: { value: 'never-send-this-to-preflight' } };
    const button = { disabled: false, textContent: '', isConnected: true, addEventListener: (name, fn) => { buttonEvents[name] = fn; } };
    const message = { textContent: '' }, captcha = {}, mainCaptcha = {};
    const waiting = { hidden: true }, countdown = { textContent: '' };
    let root, observer;
    function submit() {
        const event = { submitter: button, prevented: false, preventDefault() { this.prevented = true; }, stopImmediatePropagation() {} };
        formEvents.submit?.(event);
        if (!event.prevented) calls.registered++;
        return event;
    }
    const form = {
        querySelector(selector) {
            const match = selector.match(/^\[name="([^"]+)"\]$/);
            return match ? fields[match[1]] || null : selector.includes('data-sefar-turnstile') ? mainCaptcha : null;
        },
        addEventListener: (name, fn) => { formEvents[name] = fn; },
        requestSubmit: submit,
    };
    root = {
        dataset: { autoSubmit: String(autoSubmit), sendUrl: '/registro/confirmacion/enviar', statusUrl: '/registro/confirmacion/estado' }, isConnected: true, nodeType: 1,
        closest: () => form, matches: selector => selector === '[data-registration-email]', querySelectorAll: () => [],
        querySelector: selector => selector === '[data-email-send]' ? button : selector === '[data-email-message]' ? message : selector === '[data-sefar-turnstile]' ? captcha
            : autoSubmit && selector === '[data-email-wait]' ? waiting : autoSubmit && selector === '[data-email-countdown]' ? countdown : null,
    };
    const document = { readyState: 'complete', documentElement: {}, querySelectorAll: () => dynamic ? [] : [root] };
    const window = { addEventListener: (name, fn) => { events[name] = fn; }, SefarTurnstile: {
        response: scope => scope === root ? emailToken : mainToken,
        reset: scope => calls.reset.push(scope),
    } };
    const fetch = async (url, options) => {
        calls.fetch.push({ url, options });
        const next = responses.shift();
        if (next instanceof Error) throw next;
        if (!next) throw new Error('Unexpected network request');
        return { ok: (next.http || 200) < 400, status: next.http || 200, json: async () => next.body };
    };
    vm.runInNewContext(source, { window, document, fetch, Date: class extends Date { static now() { return now; } },
        setTimeout: fn => { const id = ++timerId; timers.set(id, fn); return id; }, clearTimeout: id => timers.delete(id),
        MutationObserver: class { constructor(fn) { observer = fn; } observe() {} },
    });
    return { calls, root, form, fields, button, message, waiting, countdown, events, fieldEvents, buttonEvents, submit, timers,
        tickCountdown: seconds => { now += seconds * 1000; const timer = [...timers].find(([, fn]) => fn.name === 'updateCountdown'); if (timer) { timers.delete(timer[0]); timer[1](); } },
        captchaVerified: () => formEvents['sefar:captcha-verified']?.(), setMainToken: value => { mainToken = value; },
        addDynamic: () => observer([{ addedNodes: [root] }]), setEmailToken: value => { emailToken = value; } };
}

test('existing addresses continue immediately without a confirmation wait and preflight sends no password', async () => {
    const app = fixture([{ body: { status: 'ready' } }]);
    assert.equal(app.submit().prevented, true); await flush();
    assert.equal(app.calls.registered, 1); assert.equal(app.calls.fetch.length, 1); assert.equal(app.timers.size, 0);
    const payload = JSON.parse(app.calls.fetch[0].options.body);
    assert.equal(payload['cf-turnstile-response'], 'email-token'); assert.equal(payload.email, 'maria@correo.invalid');
    assert.equal(Object.hasOwn(payload, 'password'), false); assert.equal(app.fields.password.value, 'never-send-this-to-preflight');
});

test('a pending email preserves the form and only resumes after the server confirms the same address', async () => {
    const app = fixture([{ body: { status: 'pending', expires_at: Math.floor(Date.now() / 1000) + 1200 } },
        { body: { status: 'ready', email: 'maria@correo.invalid' } }]);
    app.submit(); await flush();
    assert.equal(app.calls.registered, 0); assert.equal(app.timers.size, 1); assert.match(app.message.textContent, /enlace de confirmación/);
    app.events.storage({ key: 'sefar.registration-email-confirmed' }); await flush();
    assert.equal(app.calls.registered, 1); assert.equal(app.timers.size, 0); assert.equal(app.fields.nombres.value, 'María');
    assert.equal(app.calls.reset.length, 1); assert.equal(app.calls.reset[0], app.root);
});

test('changing the email discards the old browser state and cannot resume a stale confirmation', async () => {
    const app = fixture([{ body: { status: 'pending', expires_at: Math.floor(Date.now() / 1000) + 1200 } }]);
    app.submit(); await flush(); app.fields.email.value = 'otra@correo.invalid'; app.fieldEvents.input();
    app.events.storage({ key: 'sefar.registration-email-confirmed' }); await flush();
    assert.equal(app.calls.registered, 0); assert.equal(app.timers.size, 0); assert.equal(app.calls.fetch.length, 1);
});

test('missing email captcha performs no request and a later completion can continue', async () => {
    const app = fixture([{ body: { status: 'ready' } }], { emailToken: '' });
    app.submit(); await flush(); assert.equal(app.calls.fetch.length, 0); assert.equal(app.calls.registered, 0);
    app.setEmailToken('fresh-token'); app.submit(); await flush(); assert.equal(app.calls.registered, 1);
});

test('delivery failures keep all entered values and make retry available', async () => {
    const app = fixture([{ http: 503, body: { message: 'No pudimos enviar el enlace.' } }]);
    app.submit(); await flush(); assert.equal(app.calls.registered, 0); assert.equal(app.button.disabled, false);
    assert.equal(app.fields.password.value, 'never-send-this-to-preflight'); assert.match(app.message.textContent, /No pudimos enviar/);
});

test('dynamically inserted bank forms are initialized once and use the same confirmation gate', async () => {
    const app = fixture([{ body: { status: 'ready' } }], { dynamic: true });
    app.addDynamic(); app.addDynamic(); app.submit(); await flush();
    assert.equal(app.calls.fetch.length, 1); assert.equal(app.calls.registered, 1);
});


test('the single registerv2 action resumes automatically after email confirmation', async () => {
    const app = fixture([{ body: { status: 'pending', expires_at: Math.floor(Date.now() / 1000) + 1200 } },
        { body: { status: 'ready', email: 'maria@correo.invalid' } }], { autoSubmit: true });
    assert.equal(app.buttonEvents.click, undefined); // Native submit validates every required field before sending.
    app.submit(); await flush();
    assert.equal(app.calls.registered, 0);
    assert.match(app.message.textContent, /enlace de verificación/);
    assert.equal(app.waiting.hidden, false);
    app.events.focus(); await flush();
    assert.equal(app.calls.registered, 1);
    assert.equal(app.waiting.hidden, true);
    assert.equal(app.timers.size, 0);
    app.captchaVerified();
    assert.equal(app.calls.registered, 1);
});

test('a captcha that expires while waiting is renewed and resumes without another click', async () => {
    const app = fixture([{ body: { status: 'pending', expires_at: Math.floor(Date.now() / 1000) + 1200 } },
        { body: { status: 'ready', email: 'maria@correo.invalid' } }], { autoSubmit: true, mainToken: '' });
    app.submit(); await flush();
    app.events.focus(); await flush();
    assert.equal(app.calls.registered, 0);
    assert.equal(app.calls.reset.length, 2);
    app.setMainToken('fresh-registration-token'); app.captchaVerified();
    assert.equal(app.calls.registered, 1);
    assert.equal(app.calls.fetch.length, 2);
});

test('the countdown starts only after sending and uses the actual link expiry after a background pause', async () => {
    const app = fixture([{ body: { status: 'pending', expires_at: Math.floor(Date.now() / 1000) + 1200 } }], { autoSubmit: true });
    assert.equal(app.waiting.hidden, true);
    assert.equal(app.countdown.textContent, '');
    app.submit(); await flush();
    assert.equal(app.waiting.hidden, false);
    assert.equal(app.countdown.textContent, '20:00');
    app.tickCountdown(61);
    assert.equal(app.countdown.textContent, '18:59');
    assert.equal(app.calls.registered, 0);
    app.fields.email.value = 'otra@correo.invalid'; app.fieldEvents.input();
    assert.equal(app.waiting.hidden, true);
    assert.equal(app.timers.size, 0);
    assert.equal(app.message.textContent, '');
});

test('an expired countdown checks the server, stops waiting and never registers automatically', async () => {
    const app = fixture([{ body: { status: 'pending', expires_at: Math.floor(Date.now() / 1000) + 1200 } },
        { body: { status: 'expired', email: 'maria@correo.invalid' } }], { autoSubmit: true });
    app.submit(); await flush(); app.tickCountdown(1201); await flush();
    assert.equal(app.countdown.textContent, '00:00');
    assert.equal(app.waiting.hidden, true);
    assert.equal(app.timers.size, 0);
    assert.match(app.message.textContent, /ha vencido/);
    assert.equal(app.calls.registered, 0);
});

test('failed delivery never displays the countdown', async () => {
    const app = fixture([{ http: 503, body: { message: 'No pudimos enviar el enlace.' } }], { autoSubmit: true });
    app.submit(); await flush();
    assert.equal(app.waiting.hidden, true);
    assert.equal(app.timers.size, 0);
    assert.equal(app.calls.registered, 0);
});
