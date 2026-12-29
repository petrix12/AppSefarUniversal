(() => {
    'use strict';
    const form = document.getElementById('quick-payment-form');
    if (!form) return;
    const byId = id => document.getElementById(id);
    const fields = byId('payment-details-fields');
    const prepare = byId('prepare-card-payment');
    const section = byId('card-payment-section');
    const confirm = byId('confirm-card-payment');
    const edit = byId('edit-card-payment');
    const check = byId('check-card-payment');
    const errors = byId('payment-errors');
    const message = byId('card-payment-message');
    const beneficiaryType = byId('beneficiary_type');
    const recipients = byId('payment-recipients');
    const csrf = form.querySelector('[name="_token"]').value;
    let data = null;
    let paymentElement = null;
    let billingAddressElement = null;
    let actions = null;
    let busy = false;
    let paid = false;
    let polling = false;
    const money = (minor, currency = 'EUR') => new Intl.NumberFormat('es-ES', {style: 'currency', currency}).format(minor / 100);
    const minor = value => {
        if (!/^\d+(?:\.\d{1,2})?$/.test(value)) return null;
        const [whole, fraction = ''] = value.split('.');
        const result = Number(whole) * 100 + Number(fraction.padEnd(2, '0'));
        return Number.isSafeInteger(result) ? result : null;
    };
    function showError(text) {
        errors.textContent = text;
        errors.hidden = false;
        errors.focus();
    }
    function url(value) {
        const target = new URL(value, window.location.origin);
        if (target.origin !== window.location.origin) throw new Error('No se pudo validar el enlace del pago.');
        return target.href;
    }
    async function request(target, options = {}) {
        const response = await fetch(url(target), {
            credentials: 'same-origin', cache: 'no-store', ...options,
            headers: {'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, ...(options.headers || {})},
        });
        let result;
        try { result = await response.json(); } catch (_) { throw new Error('No se pudo consultar el pago. Comprueba tu conexión e inténtalo de nuevo.'); }
        if (!response.ok) {
            const details = result.errors ? Object.values(result.errors).flat().join(' ') : '';
            const error = new Error(details || result.message || 'No se pudo preparar el pago.');
            error.status = response.status;
            throw error;
        }
        return result;
    }
    function updateTotal() {
        const amounts = [...recipients.querySelectorAll('[data-recipient-amount]')].map(input => minor(input.value));
        const sum = amounts.reduce((total, amount) => total + (amount || 0), 0);
        byId('allocation-total').textContent = `Importe repartido: ${money(sum)}`;
    }
    function renumber() {
        [...recipients.children].forEach((row, index) => {
            row.querySelector('h3').textContent = `Persona ${index + 1}`;
            row.querySelectorAll('[data-field]').forEach(input => {
                input.name = `beneficiaries[${index}][${input.dataset.field}]`;
                input.id = `recipient-${index}-${input.dataset.field}`;
                input.closest('label').htmlFor = input.id;
                input.required = beneficiaryType.value === 'group' && input.dataset.field !== 'process_phase';
                input.disabled = beneficiaryType.value !== 'group';
            });
            row.querySelector('button').disabled = recipients.children.length <= 2;
        });
        byId('add-payment-recipient').disabled = recipients.children.length >= 10;
        updateTotal();
    }
    function addPerson() {
        if (recipients.children.length >= 10) return;
        const row = document.createElement('div');
        row.className = 'payment-recipient';
        const heading = document.createElement('h3');
        heading.className = 'h6';
        row.append(heading);
        for (const [field, title, type, max] of [
            ['name', 'Nombre y apellidos', 'text', 150], ['email', 'Correo del beneficiario', 'email', 254],
            ['passport', 'Pasaporte o documento del beneficiario', 'text', 100], ['amount', 'Importe para esta persona (EUR)', 'number', 20],
            ['process_phase', 'Fase del proceso (si corresponde)', 'text', 100],
        ]) {
            const label = document.createElement('label');
            const text = document.createElement('span');
            text.textContent = title;
            const input = document.createElement('input');
            input.className = 'form-control'; input.type = type; input.maxLength = max; input.dataset.field = field;
            if (field === 'amount') {
                input.min = '0.01'; input.max = '100000'; input.step = '0.01'; input.inputMode = 'decimal';
                input.dataset.recipientAmount = '1'; input.addEventListener('input', updateTotal);
            }
            label.append(text, input); row.append(label);
        }
        const remove = document.createElement('button');
        remove.type = 'button'; remove.className = 'btn btn-outline-secondary btn-sm'; remove.textContent = 'Quitar persona';
        remove.addEventListener('click', () => { row.remove(); renumber(); });
        row.append(remove); recipients.append(row); renumber();
    }
    function updateBeneficiary() {
        const other = beneficiaryType.value === 'other';
        const group = beneficiaryType.value === 'group';
        byId('beneficiary-other-fields').hidden = !other;
        byId('beneficiary-other-fields').querySelectorAll('input').forEach(input => { input.required = other; input.disabled = !other; });
        byId('beneficiary-single-document').hidden = group;
        byId('beneficiary_passport').disabled = group;
        byId('beneficiary_passport').required = !group;
        byId('process_phase').disabled = group;
        byId('beneficiary-group-fields').hidden = !group;
        if (group) while (recipients.children.length < 2) addPerson();
        renumber();
    }
    function clearCapability() {
        const current = new URL(window.location.href);
        if (/^#pago=[a-f0-9]{64}$/.test(current.hash)) {
            current.hash = ''; window.history.replaceState(null, '', current.pathname + current.search);
        }
    }
    function showPaid(result) {
        paid = true; busy = false;
        section.hidden = true; form.hidden = true; errors.hidden = true;
        byId('card-payment-success').hidden = false;
        byId('confirmed-payment-summary').textContent = `${money(result.amount_minor, result.currency)} · Referencia: ${result.reference}. Tu pago quedó confirmado. Los comprobantes se registran según los datos de cada beneficiario.`;
        clearCapability();
        paymentElement?.destroy(); paymentElement = null; actions = null; data = null;
        billingAddressElement?.destroy(); billingAddressElement = null;
    }
    async function checkState() {
        if (!data || polling || paid) return;
        polling = true; check.disabled = true;
        try {
            for (let attempt = 0; attempt < 20; attempt++) {
                if (paid) return;
                let result;
                try { result = await request(data.status_url); }
                catch (error) {
                    if (error.status !== 503 && error.status !== 429) throw error;
                }
                if (result?.status === 'paid') { showPaid(result); return; }
                if (result?.status === 'expired') {
                    message.textContent = 'Este intento venció. Puedes cambiar los datos y preparar un nuevo intento.';
                    confirm.disabled = true; return;
                }
                message.textContent = 'Estamos comprobando el pago con Stripe. Conserva esta ventana abierta.';
                await new Promise(resolve => setTimeout(resolve, 3000));
            }
            message.textContent = 'La confirmación sigue pendiente. Comprueba su estado antes de volver a pagar.';
        } catch (error) { showError(error.message); }
        finally { polling = false; check.disabled = false; check.hidden = paid; }
    }
    async function mount(result) {
        data = result;
        if (!/^[a-f0-9]{64}$/.test(result.token)) throw new Error('La referencia del intento no es válida.');
        window.history.replaceState(null, '', window.location.pathname + window.location.search + '#pago=' + result.token);
        fields.disabled = true; fields.hidden = true; prepare.hidden = true;
        section.hidden = false;
        byId('card-payment-summary').textContent = `${result.description} · ${money(result.amount_minor, result.currency)}. Pagador: ${result.payer.name} (${result.payer.email}).`;
        if (Array.isArray(result.beneficiaries) && result.beneficiaries.length) {
            const list = document.createElement('ul');
            list.className = 'mt-2 mb-0';
            result.beneficiaries.forEach(person => {
                const row = document.createElement('li');
                row.textContent = `${person.name} · ${money(person.amount_minor, result.currency)}`;
                list.append(row);
            });
            byId('card-payment-summary').append(list);
        }
        if (result.status === 'paid') { showPaid(result); return; }
        if (result.status === 'expired') {
            message.textContent = 'Este intento venció. Puedes cambiar los datos y preparar un nuevo intento.';
            confirm.disabled = true; return;
        }
        if (!result.client_secret) throw new Error('No se pudo abrir el formulario seguro de Stripe.');
        const stripe = window.Stripe(form.dataset.stripeKey, {locale: 'es'});
        const checkout = stripe.initCheckoutElementsSdk({
            clientSecret: result.client_secret,
            adaptivePricing: {allowed: false},
            // The server sets customer_email on the session; Stripe rejects another email update here.
            elementsOptions: {appearance: {theme: 'stripe', variables: {colorPrimary: '#093143', borderRadius: '8px'}}},
        });
        const loaded = await checkout.loadActions();
        if (loaded.type !== 'success') throw new Error(loaded.error?.message || 'No se pudo cargar el pago seguro.');
        actions = loaded.actions;
        billingAddressElement = checkout.createBillingAddressElement();
        billingAddressElement.mount('#stripe-billing-address-element');
        paymentElement = checkout.createPaymentElement({layout: 'accordion', fields: {billingDetails: {name: 'never', address: 'never', email: 'never', phone: 'never'}}});
        paymentElement.mount('#stripe-payment-element');
        confirm.textContent = `Pagar ${money(result.amount_minor, result.currency)}`;
        confirm.disabled = false;
        check.hidden = false;
        section.scrollIntoView({behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start'});
    }
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy || data || !form.reportValidity()) return;
        errors.hidden = true;
        if (beneficiaryType.value === 'group') {
            const total = minor(byId('amount').value);
            const shares = [...recipients.querySelectorAll('[data-recipient-amount]')].map(input => minor(input.value));
            if (shares.some(amount => amount === null || amount <= 0) || shares.reduce((a, b) => a + b, 0) !== total) {
                showError('La suma de los importes por persona debe coincidir con el importe total.'); return;
            }
        }
        busy = true; prepare.disabled = true;
        try { await mount(await request(form.action, {method: 'POST', body: new FormData(form)})); }
        catch (error) {
            showError(error.message);
            if (!data) window.turnstile?.reset();
        } finally { busy = false; prepare.disabled = false; }
    });
    confirm.addEventListener('click', async () => {
        if (busy || !actions || !data || paid) return;
        busy = true; confirm.disabled = true; edit.disabled = true; errors.hidden = true;
        message.textContent = 'Procesando el pago de forma segura…';
        try {
            const result = await actions.confirm({redirect: 'if_required'});
            if (result.type === 'error') throw new Error(result.error?.message || 'Revisa los datos de la tarjeta.');
            message.textContent = 'Comprobando la confirmación del pago…';
            await checkState();
        } catch (error) { showError(error.message); message.textContent = 'Comprueba el estado si tu banco ya muestra el cargo.'; }
        finally { busy = false; if (!paid) { confirm.disabled = false; edit.disabled = false; check.hidden = false; } }
    });
    edit.addEventListener('click', async () => {
        if (busy || polling || !data || paid) return;
        busy = true; edit.disabled = true; confirm.disabled = true;
        try {
            const result = await request(data.cancel_url, {method: 'POST'});
            if (result.status === 'paid') { await checkState(); return; }
            if (result.status !== 'expired' || !/^[a-f0-9]{64}$/.test(result.request_key)) throw new Error('Comprueba el estado del pago antes de preparar otro intento.');
            paymentElement?.destroy(); paymentElement = null; actions = null; data = null;
            billingAddressElement?.destroy(); billingAddressElement = null;
            byId('stripe-payment-element').replaceChildren();
            byId('stripe-billing-address-element').replaceChildren();
            form.querySelector('[name="request_key"]').value = result.request_key;
            clearCapability();
            fields.hidden = false; fields.disabled = false; prepare.hidden = false; section.hidden = true;
            errors.hidden = true; message.textContent = ''; updateBeneficiary(); window.turnstile?.reset();
        } catch (error) { showError(error.message); }
        finally { busy = false; edit.disabled = false; if (!paid && actions) confirm.disabled = false; }
    });
    check.addEventListener('click', checkState);
    beneficiaryType.addEventListener('change', updateBeneficiary);
    byId('add-payment-recipient').addEventListener('click', addPerson);
    updateBeneficiary();
    const configured = form.dataset.configured === '1';
    prepare.disabled = !configured || typeof window.Stripe !== 'function';
    const token = window.location.hash.match(/^#pago=([a-f0-9]{64})$/)?.[1];
    if (token && configured && typeof window.Stripe === 'function') {
        busy = true; prepare.disabled = true;
        request(`/pago-rapido/${token}/sesion`).then(mount).catch(error => {
            fields.disabled = true; showError(error.message + ' No inicies otro pago hasta comprobar el anterior.');
        }).finally(() => { busy = false; });
    } else if (configured && typeof window.Stripe !== 'function') showError('No se pudo cargar Stripe. Revisa tu conexión y recarga esta página.');
})();
