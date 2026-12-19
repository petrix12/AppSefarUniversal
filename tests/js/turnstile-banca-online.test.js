const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const renderer = fs.readFileSync(path.join(__dirname, '../../public/js/sefar-turnstile.js'), 'utf8');
const banking = fs.readFileSync(path.join(__dirname, '../../public/js/banca-online-2026.js'), 'utf8');

test('renders challenges loaded after the SDK, adapts narrow forms and renews and removes the correct widget', () => {
    const handlers = {};
    let elements = [];
    const document = { querySelectorAll: () => elements, addEventListener: (name, fn) => { handlers[name] = fn; } };
    const window = {};
    vm.runInNewContext(renderer, { window, document });
    handlers.DOMContentLoaded({ type: 'DOMContentLoaded' });
    const calls = { render: [], reset: [], remove: [] };
    window.turnstile = {
        render(element, options) { calls.render.push({ element, options }); return calls.render.length - 1; },
        reset(id) { calls.reset.push(id); }, remove(id) { calls.remove.push(id); },
        getResponse(id) { return 'token-' + id; },
    };
    const node = width => ({ dataset: { sitekey: 'public-key', action: 'bank_payment' }, getBoundingClientRect: () => ({ width }) });
    const narrow = node(260), wide = node(420);
    narrow.dataset.responseField = 'false';
    elements = [narrow, wide];
    window.sefarTurnstileReady(); window.sefarTurnstileReady();
    assert.equal(calls.render.length, 2);
    assert.equal(calls.render[0].options.size, 'compact'); assert.equal(calls.render[1].options.size, 'flexible');
    assert.equal(calls.render[0].options['response-field'], false);
    assert.equal(calls.render[1].options['response-field'], true);
    const form = { querySelectorAll: () => [narrow] };
    assert.equal(window.SefarTurnstile.response(form), 'token-0');
    window.SefarTurnstile.reset(form); window.SefarTurnstile.remove(form);
    assert.equal(window.SefarTurnstile.response(form), '');
    assert.deepEqual(calls.reset, [0]); assert.deepEqual(calls.remove, [0]);
    window.SefarTurnstile.render(form);
    assert.equal(calls.render.length, 3);
    assert.equal(calls.render[2].options.action, 'bank_payment');
});

async function screen({ stage = 'card', token = 'verified-token', response = { ok: false, success: false }, networkError = false } = {}) {
    const values = { first_name: 'Persona', last_name: 'Prueba', email: 'payer@example.test', country: 'ES',
        address_line1: 'Dirección', city: 'Ciudad', postal_code: '12345', 'cf-turnstile-response': token };
    const calls = { fetch: [], stripe: 0, resets: 0, removed: [], rendered: [] };
    const node = () => ({ dataset: {}, handlers: {}, textContent: '', disabled: false, classList: { toggle() {}, contains: () => false },
        addEventListener(name, fn) { this.handlers[name] = fn; }, querySelector: () => null, querySelectorAll: () => [],
        setAttribute() {}, prepend(child) { this.alert = child; } });
    const button = node(), errors = node(), widget = node(), main = node(), form = node();
    form.values = values; form.reportValidity = () => true;
    form.dataset = { stripeKey: 'pk_test_stub', processUrl: '/banca-online-2026-anterior/pago/opaque/stripe', successUrl: '/gracias' };
    form.action = 'https://sefar.test/banca-online-2026-anterior/espana/demo';
    form.querySelector = selector => ({ '#submit-button': button, '#card-errors': errors, 'button[type="submit"]': button,
        '[data-sefar-turnstile]': widget, '[name="cf-turnstile-response"]': { get value() { return values['cf-turnstile-response']; } } }[selector] || null);
    const document = { readyState: 'complete', querySelector(selector) {
        return ({ '#payment-form': stage === 'card' ? form : null, '#bancaCheckoutForm': stage === 'configuration' ? form : null,
            main, 'meta[name="csrf-token"]': { content: 'csrf-stub' } })[selector] || null;
    }, querySelectorAll: () => [], addEventListener() {}, createElement: () => node() };
    const window = { location: { origin: 'https://sefar.test', href: form.action }, history: { pushState() {} }, scrollTo() {}, addEventListener() {},
        SefarTurnstile: {
            render(root) { calls.rendered.push(root); }, remove(root) { calls.removed.push(root); },
            reset() { calls.resets++; values['cf-turnstile-response'] = ''; },
        }, Stripe() { return { elements: () => ({ create: () => ({ mount() {}, on() {} }) }),
            async createPaymentMethod() { calls.stripe++; return { paymentMethod: { id: 'pm_stub' } }; } }; } };
    class FormData {
        constructor() { this.values = new Map(Object.entries(values)); }
        get(key) { return this.values.get(key); }
        append(key, value) { this.values.set(key, value); }
    }
    const fetch = async (url, options) => {
        calls.fetch.push({ url, options });
        if (networkError) throw new Error('offline');
        return { ok: response.ok, json: async () => response };
    };
    vm.runInNewContext(banking, { window, document, fetch, FormData, URL, AbortController });
    await new Promise(resolve => setImmediate(resolve));
    const submit = () => form.handlers.submit({ preventDefault() {} });
    return { calls, form, values, errors, main, submit };
}

test('requires verification before tokenizing a card or creating a checkout', async () => {
    for (const stage of ['card', 'configuration']) {
        const env = await screen({ stage, token: '' });
        await env.submit();
        assert.equal(env.calls.stripe, 0); assert.equal(env.calls.fetch.length, 0);
        assert.match(stage === 'card' ? env.errors.textContent : env.form.alert.textContent, /verificación de seguridad/);
    }
});

test('failed and uncertain payment submissions renew the challenge while preserving billing details', async () => {
    for (const networkError of [false, true]) {
        const env = await screen({ networkError, response: { ok: false, success: false, message: 'Verifica de nuevo.' } });
        await env.submit();
        assert.equal(env.calls.resets, 1); assert.equal(env.calls.stripe, 1);
        assert.equal(env.calls.fetch[0].options.body.get('cf-turnstile-response'), 'verified-token');
        assert.equal(env.calls.fetch[0].options.body.get('payment_method_id'), 'pm_stub');
        assert.equal(env.values.email, 'payer@example.test'); assert.equal(env.values['cf-turnstile-response'], '');
        env.values['cf-turnstile-response'] = 'fresh-token';
        await env.submit();
        assert.equal(env.calls.fetch[1].options.body.get('cf-turnstile-response'), 'fresh-token');
    }
});

test('configuration errors renew the one-use token and the next card step mounts its own challenge', async () => {
    const failed = await screen({ stage: 'configuration' });
    await failed.submit();
    assert.equal(failed.calls.resets, 1); assert.equal(failed.values.email, 'payer@example.test');
    const checkout = { plan_title: 'España', items: [], stripe_key: '', billing: { email: 'payer@example.test' },
        payment_url: '/banca-online-2026-anterior/pago/opaque', captcha_html: '<div data-sefar-turnstile data-action="bank_payment"></div>' };
    const next = await screen({ stage: 'configuration', response: { ok: true, success: true, checkout } });
    await next.submit();
    assert.match(next.main.innerHTML, /data-action="bank_payment"/);
    assert.equal(next.calls.removed[0], next.main);
    assert.equal(next.calls.rendered.at(-1), next.main);
});
