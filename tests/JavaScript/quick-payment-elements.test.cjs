const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const script = fs.readFileSync(require('node:path').join(__dirname, '../../public/js/quick-payment-elements.js'), 'utf8');
const flush = () => new Promise(setImmediate);

function setup(resume = false, payerEmail = 'payer@sefarvzla.com') {
    const nodes = new Map();
    const element = (tagName = 'div') => ({
        tagName, value: '', dataset: {}, children: [], hidden: false, disabled: false, textContent: '',
        listeners: {}, addEventListener(name, fn) { this.listeners[name] = fn; },
        append(...children) { children.forEach(child => { child.parent = this; this.children.push(child); }); },
        remove() { this.parent.children.splice(this.parent.children.indexOf(this), 1); },
        closest(tag) { return this.tagName === tag ? this : this.parent?.closest(tag); },
        querySelectorAll(selector) {
            const descendants = this.children.flatMap(child => [child, ...child.querySelectorAll('*')]);
            if (selector === '*') return descendants;
            if (selector === '[data-field]') return descendants.filter(child => child.dataset.field);
            if (selector === '[data-recipient-amount]') return descendants.filter(child => child.dataset.recipientAmount);
            return descendants.filter(child => child.tagName === selector);
        },
        querySelector(selector) { return selector.includes('_token') ? {value: 'csrf'} : this.querySelectorAll(selector)[0]; },
        focus() {}, scrollIntoView() {}, reportValidity: () => true,
    });
    const node = id => {
        if (!nodes.has(id)) nodes.set(id, element());
        return nodes.get(id);
    };
    const form = node('quick-payment-form');
    form.dataset = {configured: '1', stripeKey: 'pk_test'};
    form.action = '/prepare';
    node('beneficiary_type').value = 'self';
    const session = {token: 'a'.repeat(64), status: 'pending', client_secret: 'cs_secret',
        payer: {name: 'Persona', email: payerEmail}, amount_minor: 100, currency: 'EUR',
        description: 'Análisis', status_url: '/status'};
    let mounts = 0, destroyed = 0, addressMounts = 0, addressDestroyed = 0;
    const confirmations = [], initializations = [];
    const sdk = {
        loadActions: async () => ({type: 'success', actions: {confirm: async options => {
            // Simulate the failure reported by Stripe when an already fixed email is sent again.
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
    };
    const stripe = {initCheckoutElementsSdk: options => {
        assert.equal(Object.hasOwn(options.defaultValues || {}, 'email'), false);
        initializations.push(options); return sdk;
    }};
    vm.runInNewContext(script, {
        document: {getElementById: node, createElement: element}, URL, Intl, FormData: class {},
        window: {Stripe: () => stripe, matchMedia: () => ({matches: true}),
            location: {origin: 'https://app.test', href: 'https://app.test/banca', pathname: '/banca', search: '', hash: resume ? '#pago=' + session.token : ''},
            history: {replaceState() {}}},
        fetch: async target => ({ok: true, json: async () => target.endsWith('/status')
            ? {status: 'paid', amount_minor: 100, currency: 'EUR', reference: 'paid'} : session}),
    });
    return {node, confirmations, initializations, mounts: () => mounts, destroyed: () => destroyed,
        addressMounts: () => addressMounts, addressDestroyed: () => addressDestroyed};
}

test('group phases stay optional and follow their beneficiary when rows are removed', () => {
    const page = setup();
    const type = page.node('beneficiary_type');
    type.value = 'group';
    type.listeners.change();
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
    assert.equal(recipients.children.length, 3);
    recipients.children[0].querySelector('button').listeners.click();
    assert.equal(retainedPhase.name, 'beneficiaries[0][process_phase]');
    assert.equal(retainedPhase.value, 'Investigación');

    type.value = 'self';
    type.listeners.change();
    assert.equal(page.node('process_phase').disabled, false);
    assert.equal(retainedPhase.disabled, true);
    assert.equal(retainedPhase.required, false);
});

for (const resume of [false, true]) {
    for (const email of ['payer@gmail.com', 'payer@outlook.com', 'payer@sefarvzla.com', 'payer@empresa.com']) {
        test(`fixed ${email} permits mounting and confirming (${resume ? 'resumed' : 'new'} payment)`, async () => {
            const page = setup(resume, email);
            if (resume) await flush();
            else await page.node('quick-payment-form').listeners.submit({preventDefault() {}});
            assert.equal(page.mounts(), 1);
            assert.equal(page.addressMounts(), 1);
            assert.equal(page.node('confirm-card-payment').disabled, false);
            await page.node('confirm-card-payment').listeners.click();
            assert.equal(page.confirmations.length, 1);
            assert.equal(page.confirmations[0].redirect, 'if_required');
            assert.equal(page.node('card-payment-success').hidden, false);
            assert.equal(page.destroyed(), 1);
            assert.equal(page.addressDestroyed(), 1);
            await page.node('confirm-card-payment').listeners.click();
            assert.equal(page.confirmations.length, 1);
            assert.equal(page.node('payment-errors').textContent, '');
        });
    }
}
