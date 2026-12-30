const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const script = fs.readFileSync(require('node:path').join(__dirname, '../../public/js/quick-payment-elements.js'), 'utf8');
const flush = () => new Promise(setImmediate);

function setup({resume = false, payerEmail = 'payer@sefarvzla.com', stripe = true, stripeScript = true, transfer = true, googlePay = true, selectedMethod, responses = {}} = {}) {
    const nodes = new Map();
    const element = (tagName = 'div') => ({
        tagName, value: '', dataset: {}, children: [], hidden: false, disabled: false, textContent: '',
        listeners: {}, addEventListener(name, fn) { this.listeners[name] = fn; },
        append(...children) { children.forEach(child => { child.parent = this; this.children.push(child); }); },
        replaceChildren(...children) { this.children = children; },
        remove() { this.parent.children.splice(this.parent.children.indexOf(this), 1); },
        closest(tag) { return this.tagName === tag ? this : this.parent?.closest(tag); },
        querySelectorAll(selector) {
            const descendants = this.children.flatMap(child => [child, ...child.querySelectorAll('*')]);
            if (selector === '*') return descendants;
            if (selector === '[data-field]') return descendants.filter(child => child.dataset.field);
            if (selector === '[data-recipient-amount]') return descendants.filter(child => child.dataset.recipientAmount);
            return descendants.filter(child => child.tagName === selector);
        },
        querySelector(selector) {
            if (selector.includes('_token')) return {value: 'csrf'};
            if (selector.includes('request_key')) return requestKey;
            if (selector.includes('data-stripe-only')) return checkoutUi;
            return this.querySelectorAll(selector)[0];
        },
        focus() {}, scrollIntoView() {}, reportValidity: () => true,
    });
    const node = id => {
        if (!nodes.has(id)) nodes.set(id, element());
        return nodes.get(id);
    };
    const form = node('quick-payment-form');
    form.dataset = {configured: stripe ? '1' : '0', bankTransferConfigured: transfer ? '1' : '0', stripeKey: 'pk_test'};
    form.action = '/prepare';
    form.addEventListener = element().addEventListener;
    const checkoutUi = {disabled: false};
    const requestKey = {value: 'b'.repeat(64)};
    const method = node('payment_method');
    method.value = selectedMethod || (stripe ? 'stripe' : 'bank_transfer');
    node('beneficiary_type').value = 'self';
    const session = {token: 'a'.repeat(64), status: 'pending', client_secret: 'cs_secret', cancel_url: '/cancel',
        payer: {name: 'Persona', email: payerEmail}, amount_minor: 100, currency: 'EUR', description: 'Análisis', status_url: '/status'};
    let mounts = 0, destroyed = 0, addressMounts = 0, addressDestroyed = 0, expressMounts = 0, expressDestroyed = 0;
    const confirmations = [], initializations = [], fetches = [], navigations = [];
    let expressHandlers = {};
    const sdk = {
        loadActions: async () => ({type: 'success', actions: {confirm: async options => {
            assert.equal(Object.hasOwn(options, 'email'), false);
            confirmations.push(options); return {type: 'success'};
        }}}),
        createPaymentElement: options => {
            assert.equal(options.fields.billingDetails.address, 'never');
            assert.equal(options.fields.billingDetails.name, 'never');
            return {mount() { mounts++; }, destroy() { destroyed++; }};
        },
        createBillingAddressElement: () => ({mount(target) {
            assert.equal(target, '#stripe-billing-address-element'); addressMounts++;
        }, destroy() { addressDestroyed++; }}),
        createExpressCheckoutElement: options => {
            assert.equal(options.paymentMethods.googlePay, 'auto');
            expressHandlers = {};
            return {
                on(name, handler) { expressHandlers[name] = handler; },
                off(name) { delete expressHandlers[name]; },
                mount() { expressMounts++; expressHandlers.ready?.({availablePaymentMethods: googlePay ? {googlePay: true} : {}}); },
                destroy() { expressDestroyed++; },
            };
        },
    };
    const stripeClient = {initCheckoutElementsSdk: options => {
        assert.equal(Object.hasOwn(options.defaultValues || {}, 'email'), false);
        initializations.push(options); return sdk;
    }};
    vm.runInNewContext(script, {
        document: {getElementById: node, createElement: element}, URL, Intl,
        FormData: class {
            constructor() { this.values = method.disabled ? {} : {payment_method: method.value}; }
            get(name) { return this.values[name]; }
        },
        window: {Stripe: stripe && stripeScript ? () => stripeClient : undefined, matchMedia: () => ({matches: true}), turnstile: {reset() {}},
            location: {origin: 'https://app.test', href: 'https://app.test/banca', pathname: '/banca', search: '', hash: resume ? '#pago=' + session.token : '', assign: value => navigations.push(value)},
            history: {replaceState() {}}},
        fetch: async (target, options = {}) => {
            fetches.push({target, options});
            const path = new URL(target, 'https://app.test').pathname;
            const result = responses[path] || (path.endsWith('/status')
                ? {status: 'paid', amount_minor: 100, currency: 'EUR', reference: 'paid'}
                : path.endsWith('/cancel') ? {status: 'expired', request_key: 'c'.repeat(64)} : session);
            return {ok: true, json: async () => result};
        },
    });
    return {node, method, session, confirmations, initializations, mounts: () => mounts, destroyed: () => destroyed,
        addressMounts: () => addressMounts, addressDestroyed: () => addressDestroyed,
        expressMounts: () => expressMounts, expressDestroyed: () => expressDestroyed, expressHandlers: () => expressHandlers,
        fetches, navigations, requestKey, checkoutUi};
}

test('group phases stay optional and follow their beneficiary when rows are removed', () => {
    const page = setup();
    const type = page.node('beneficiary_type');
    type.value = 'group'; type.listeners.change();
    const recipients = page.node('payment-recipients');
    assert.equal(recipients.children.length, 2);
    assert.equal(page.node('process_phase').disabled, true);
    for (const row of recipients.children) {
        for (const input of row.querySelectorAll('[data-field]')) {
            assert.equal(input.required, input.dataset.field !== 'process_phase');
            assert.equal(input.disabled, false);
        }
    }
    const retainedPhase = recipients.children[1].querySelectorAll('[data-field]').find(input => input.dataset.field === 'process_phase');
    retainedPhase.value = 'Investigación';
    page.node('add-payment-recipient').listeners.click();
    recipients.children[0].querySelector('button').listeners.click();
    assert.equal(retainedPhase.name, 'beneficiaries[0][process_phase]');
    assert.equal(retainedPhase.value, 'Investigación');
    type.value = 'self'; type.listeners.change();
    assert.equal(page.node('process_phase').disabled, false);
    assert.equal(retainedPhase.disabled, true);
    assert.equal(retainedPhase.required, false);
});

for (const resume of [false, true]) {
    for (const email of ['payer@gmail.com', 'payer@outlook.com', 'payer@sefarvzla.com', 'payer@empresa.com']) {
        test(`fixed ${email} permits mounting and confirming (${resume ? 'resumed' : 'new'} payment)`, async () => {
            const page = setup({resume, payerEmail: email});
            if (resume) await flush();
            else await page.node('quick-payment-form').listeners.submit({preventDefault() {}});
            assert.equal(page.mounts(), 1);
            assert.equal(page.addressMounts(), 1);
            assert.equal(page.expressMounts(), 1);
            assert.equal(page.node('stripe-express-checkout-element').hidden, false);
            assert.equal(page.node('confirm-card-payment').disabled, false);
            await page.node('confirm-card-payment').listeners.click();
            assert.equal(page.confirmations.length, 1);
            assert.equal(page.confirmations[0].redirect, 'if_required');
            assert.equal(page.node('card-payment-success').hidden, false);
            assert.equal(page.destroyed(), 1);
            assert.equal(page.addressDestroyed(), 1);
            assert.equal(page.expressDestroyed(), 1);
            await page.node('confirm-card-payment').listeners.click();
            assert.equal(page.confirmations.length, 1);
            assert.equal(page.node('payment-errors').textContent, '');
        });
    }
}

test('switching from a pending card session cancels authoritatively, destroys every element, then remounts fresh on return', async () => {
    const page = setup();
    await page.node('quick-payment-form').listeners.submit({preventDefault() {}});
    page.method.value = 'bank_transfer';
    await page.method.listeners.change();
    assert.equal(new URL(page.fetches.at(-1).target).pathname, '/cancel');
    assert.equal(page.method.value, 'bank_transfer');
    assert.equal(page.node('transfer-details-fields').hidden, false);
    assert.equal(page.destroyed(), 1);
    assert.equal(page.addressDestroyed(), 1);
    assert.equal(page.expressDestroyed(), 1);
    assert.equal(page.requestKey.value, 'c'.repeat(64));
    page.method.value = 'stripe';
    page.method.listeners.change();
    assert.equal(page.node('transfer-details-fields').hidden, true);
    assert.equal(page.node('card-details-fields').disabled, false);
    await page.node('quick-payment-form').listeners.submit({preventDefault() {}});
    assert.equal(page.mounts(), 2);
    assert.equal(page.addressMounts(), 2);
    assert.equal(page.expressMounts(), 2);
});

test('failed cancellation keeps the pending card session and blocks an unsafe method switch', async () => {
    const page = setup({responses: {'/cancel': {status: 'pending'}}});
    await page.node('quick-payment-form').listeners.submit({preventDefault() {}});
    page.method.value = 'bank_transfer';
    await page.method.listeners.change();
    assert.equal(page.method.value, 'stripe');
    assert.equal(page.node('card-payment-section').hidden, false);
    assert.equal(page.destroyed(), 0);
    assert.match(page.node('payment-errors').textContent, /Comprueba el estado/);
});

test('a delayed cancellation response cannot trigger a second cancellation or lose the requested transfer method', async () => {
    let resolveCancellation;
    const cancellation = new Promise(resolve => { resolveCancellation = resolve; });
    const page = setup({responses: {'/cancel': cancellation}});
    await page.node('quick-payment-form').listeners.submit({preventDefault() {}});
    page.method.value = 'bank_transfer';
    const firstChange = page.method.listeners.change();
    assert.equal(page.method.disabled, true);
    page.method.value = 'stripe';
    await page.method.listeners.change();
    assert.equal(page.fetches.filter(fetch => new URL(fetch.target).pathname === '/cancel').length, 1);
    resolveCancellation({status: 'expired', request_key: 'd'.repeat(64)});
    await firstChange;
    assert.equal(page.method.value, 'bank_transfer');
    assert.equal(page.node('transfer-details-fields').hidden, false);
});

test('paid cancellation shows confirmation and never enters transfer mode', async () => {
    const page = setup({responses: {'/cancel': {status: 'paid'}, '/status': {status: 'paid', amount_minor: 100, currency: 'EUR', reference: 'paid'}}});
    await page.node('quick-payment-form').listeners.submit({preventDefault() {}});
    page.method.value = 'bank_transfer';
    await page.method.listeners.change();
    assert.equal(page.node('card-payment-success').hidden, false);
    assert.equal(page.node('transfer-details-fields').hidden, true);
    assert.equal(page.node('quick-payment-form').hidden, true);
});

test('transfer declaration works without Stripe and redirects only to same-origin status URL', async () => {
    const page = setup({stripe: false, transfer: true, responses: {'/prepare': {status: 'declared', status_url: '/declaracion/abc'}}});
    await page.node('quick-payment-form').listeners.submit({preventDefault() {}});
    assert.equal(new URL(page.fetches[0].target).pathname, '/prepare');
    assert.equal(page.fetches[0].options.method, 'POST');
    assert.equal(page.navigations[0], 'https://app.test/declaracion/abc');
});

test('wallet confirmation passes the Stripe event into Checkout actions', async () => {
    const page = setup();
    await page.node('quick-payment-form').listeners.submit({preventDefault() {}});
    const event = {paymentMethod: {id: 'pm_google_pay'}};
    await page.expressHandlers().confirm(event);
    assert.equal(page.confirmations.length, 1);
    assert.equal(page.confirmations[0].expressCheckoutConfirmEvent, event);
    assert.equal(page.node('card-payment-success').hidden, false);
});

test('card payment remains available when Stripe reports Google Pay is not eligible', async () => {
    const page = setup({googlePay: false});
    await page.node('quick-payment-form').listeners.submit({preventDefault() {}});
    assert.equal(page.node('stripe-express-checkout-element').hidden, true);
    assert.equal(page.node('confirm-card-payment').disabled, false);
    await page.node('confirm-card-payment').listeners.click();
    assert.equal(page.confirmations.length, 1);
});

test('a delayed card preparation freezes the selected method and includes it in the submitted form', async () => {
    let resolvePreparation;
    const pending = new Promise(resolve => { resolvePreparation = resolve; });
    const page = setup({responses: {'/prepare': pending}});
    const submission = page.node('quick-payment-form').listeners.submit({preventDefault() {}});
    assert.equal(page.method.disabled, true);
    assert.equal(page.fetches[0].options.body.get('payment_method'), 'stripe');
    page.method.value = 'bank_transfer';
    await page.method.listeners.change();
    assert.equal(page.method.value, 'stripe');
    resolvePreparation(page.session);
    await submission;
    assert.equal(page.method.disabled, false);
    assert.equal(page.mounts(), 1);
    assert.equal(page.method.value, 'stripe');
    page.method.value = 'bank_transfer';
    await page.method.listeners.change();
    assert.equal(page.destroyed(), 1);
    assert.equal(page.expressDestroyed(), 1);
    assert.equal(page.addressDestroyed(), 1);
    assert.equal(page.fetches.filter(fetch => new URL(fetch.target).pathname === '/cancel').length, 1);
});

test('a delayed transfer declaration cannot switch to card while the declaration is being saved', async () => {
    let resolveDeclaration;
    const pending = new Promise(resolve => { resolveDeclaration = resolve; });
    const page = setup({stripe: false, responses: {'/prepare': pending}});
    const submission = page.node('quick-payment-form').listeners.submit({preventDefault() {}});
    assert.equal(page.method.disabled, true);
    assert.equal(page.fetches[0].options.body.get('payment_method'), 'bank_transfer');
    page.method.value = 'stripe';
    await page.method.listeners.change();
    assert.equal(page.method.value, 'bank_transfer');
    resolveDeclaration({status: 'declared', status_url: '/declaracion/abc'});
    await submission;
    assert.equal(page.mounts(), 0);
    assert.equal(page.fetches.length, 1);
    assert.equal(page.navigations[0], 'https://app.test/declaracion/abc');
});

test('a pending status check cannot race a method switch', async () => {
    let resolveStatus;
    const pending = new Promise(resolve => { resolveStatus = resolve; });
    const page = setup({responses: {'/status': pending}});
    await page.node('quick-payment-form').listeners.submit({preventDefault() {}});
    const check = page.node('check-card-payment').listeners.click();
    assert.equal(page.method.disabled, true);
    page.method.value = 'bank_transfer';
    await page.method.listeners.change();
    assert.equal(page.method.value, 'stripe');
    assert.equal(page.fetches.filter(fetch => new URL(fetch.target).pathname === '/cancel').length, 0);
    resolveStatus({status: 'paid', amount_minor: 100, currency: 'EUR', reference: 'paid'});
    await check;
    assert.equal(page.node('card-payment-success').hidden, false);
});

test('callbacks from a destroyed wallet cannot alter or charge a newly mounted session', async () => {
    const page = setup();
    await page.node('quick-payment-form').listeners.submit({preventDefault() {}});
    const staleHandlers = {...page.expressHandlers()};
    page.method.value = 'bank_transfer';
    await page.method.listeners.change();
    page.method.value = 'stripe';
    await page.method.listeners.change();
    await page.node('quick-payment-form').listeners.submit({preventDefault() {}});
    staleHandlers.ready({availablePaymentMethods: {}});
    await staleHandlers.confirm({paymentMethod: {id: 'pm_stale'}});
    assert.equal(page.confirmations.length, 0);
    assert.equal(page.node('stripe-express-checkout-element').hidden, false);
    await page.expressHandlers().confirm({paymentMethod: {id: 'pm_current'}});
    assert.equal(page.confirmations.length, 1);
});

test('transfers remain available when the configured Stripe script fails to load', async () => {
    const page = setup({stripe: true, stripeScript: false,
        responses: {'/prepare': {status: 'declared', status_url: '/declaracion/abc'}}});
    assert.equal(page.method.value, 'bank_transfer');
    assert.equal(page.node('transfer-details-fields').disabled, false);
    await page.node('quick-payment-form').listeners.submit({preventDefault() {}});
    assert.equal(page.fetches[0].options.body.get('payment_method'), 'bank_transfer');
    assert.equal(page.navigations.length, 1);
    assert.equal(page.mounts(), 0);
});

test('a resumed card attempt is recovered before allowing transfer even without the Stripe script', async () => {
    const page = setup({resume: true, stripeScript: false});
    await flush();
    assert.equal(page.method.value, 'stripe');
    assert.equal(page.method.disabled, false);
    page.method.value = 'bank_transfer';
    await page.method.listeners.change();
    assert.equal(page.fetches.filter(fetch => new URL(fetch.target).pathname === '/cancel').length, 1);
    assert.equal(page.node('transfer-details-fields').disabled, false);
});

test('a transfer restored after validation shows only its own submit action', () => {
    const page = setup({selectedMethod: 'bank_transfer'});
    assert.equal(page.node('prepare-card-payment').hidden, true);
    assert.equal(page.node('declare-bank-transfer').hidden, false);
    assert.equal(page.node('transfer-details-fields').disabled, false);
});
