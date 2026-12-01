(() => {
    const form = document.getElementById('quote-payment-form');
    if (!form) return;
    const message = document.getElementById('quote-payment-message'), submit = document.getElementById('quote-payment-submit');
    const stripe = Stripe(form.dataset.key);
    let elements, preparing = false, checking = false;
    const check = async () => {
        if (checking) return;
        checking = true;
        try {
            const response = await fetch(form.dataset.returnUrl, {headers:{Accept:'application/json'}});
            const result = await response.json();
            if (result.paid) { window.location.reload(); return; }
            message.textContent = result.message || 'El pago todavía no está confirmado. Compruebe este mismo pago antes de volver a pagar.';
        } catch { message.textContent = 'No pudimos comprobar el pago. Puede consultar esta misma pantalla más tarde.'; }
        finally { checking = false; }
    };
    document.getElementById('quote-pay-now').addEventListener('click', async () => {
        $('#quote-payment-modal').modal('show');
        if (elements || preparing) return;
        preparing = true; message.textContent = 'Preparando su pago…';
        try {
            const response = await fetch(form.dataset.intentUrl, {method:'POST',headers:{Accept:'application/json','X-CSRF-TOKEN':form.querySelector('[name="_token"]').value}});
            const result = await response.json();
            if (!response.ok) throw new Error(Object.values(result.errors || {}).flat()[0] || result.message || 'No se pudo preparar el pago.');
            if (result.paid) { window.location.reload(); return; }
            if (!result.client_secret) throw new Error('Estamos comprobando el pago. No inicie otro pago.');
            const dark=document.body.classList.contains('dark-mode');
            elements = stripe.elements({clientSecret:result.client_secret,appearance:{theme:dark?'night':'stripe',variables:{colorPrimary:dark?'#dbba72':'#093143',borderRadius:'8px',fontFamily:'Lato, Arial, sans-serif'}}});
            const payment = elements.create('payment'); payment.mount('#quote-payment-element');
            payment.on('ready',()=>{submit.disabled=false;message.textContent='';});
        } catch(error) {message.textContent=error.message;}
        finally {preparing=false;}
    });
    form.addEventListener('submit', async event => {
        event.preventDefault(); if (!elements || submit.disabled) return;
        submit.disabled = true; message.textContent = 'Confirmando el pago…';
        try {
            const result = await stripe.confirmPayment({elements,confirmParams:{return_url:new URL(form.dataset.returnUrl,window.location.origin).href},redirect:'if_required'});
            if (result.error) {message.textContent=result.error.message;submit.disabled=false;return;}
            await check();
        } catch {message.textContent='Estamos comprobando el pago. No vuelva a pagar. Use Comprobar mi pago.';}
    });
    document.getElementById('quote-payment-check').addEventListener('click',check);
})();
