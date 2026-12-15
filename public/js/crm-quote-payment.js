(() => {
    const form=document.getElementById('quote-payment-form');
    if (!form) return;
    const message=document.getElementById('quote-payment-message'),submit=document.getElementById('quote-payment-submit');
    const prepareButton=document.getElementById('quote-pay-now'),changeButton=document.getElementById('quote-change-amount');
    const radios=[...form.querySelectorAll('[name="payment_option"]')],amount=form.querySelector('[name="installment_amount"]');
    const stripe=Stripe(form.dataset.key);
    let elements,preparing=false,checking=false,reference=form.dataset.reference||'';
    const headers={Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':form.querySelector('[name="_token"]').value};
    const url=()=>{const target=new URL(form.dataset.returnUrl,window.location.origin);if(reference)target.searchParams.set('payment_reference',reference);return target.href;};
    const error=result=>Object.values(result.errors||{}).flat()[0]||result.message||'No se pudo preparar el pago.';
    const money=value=>{
        const amount=Math.round(Number(value)*100)/100;
        return amount.toLocaleString('es-ES',{minimumFractionDigits:Number.isInteger(amount)?0:2,maximumFractionDigits:2,useGrouping:'always'})+' '+form.dataset.currency;
    };
    const chosen=()=>form.querySelector('[name="payment_option"]:checked')?.value||'full';
    radios.forEach(radio=>radio.addEventListener('change',()=>{document.getElementById('quote-installment-fields').hidden=chosen()!=='installment';}));
    const check=async()=>{
        if(checking)return;checking=true;
        try{
            const response=await fetch(url(),{headers:{Accept:'application/json'}}),result=await response.json();
            if(!response.ok)throw new Error(error(result));
            if(result.paid||result.payment_confirmed||result.payment_status==='canceled'){window.location.reload();return;}
            message.textContent='El pago todavía no está confirmado. Puede comprobar este mismo pago nuevamente.';
        }catch{message.textContent='No pudimos comprobar el pago. Puede consultar esta misma pantalla más tarde.';}
        finally{checking=false;}
    };
    const prepare=async()=>{
        if(preparing)return;
        if(chosen()==='installment'&&!amount.reportValidity())return;
        $('#quote-payment-modal').modal('show');
        if(elements)return;
        preparing=true;message.textContent='Preparando su pago…';
        try{
            const selection={payment_option:chosen(),payment_key:form.querySelector('[name="payment_key"]').value};
            if(selection.payment_option==='installment')selection.installment_amount=amount.value;
            const response=await fetch(form.dataset.intentUrl,{method:'POST',headers,body:JSON.stringify(selection)}),result=await response.json();
            if(!response.ok)throw new Error(error(result));
            if(result.paid||result.payment_confirmed||result.payment_status==='canceled'){window.location.reload();return;}
            if(!result.client_secret)throw new Error('Estamos comprobando su pago. Use Comprobar mi pago.');
            reference=result.payment_reference;
            radios.forEach(radio=>radio.disabled=true);amount.readOnly=true;changeButton.hidden=false;
            document.getElementById('quote-payment-amount').textContent='Este pago: '+money(result.amount);
            submit.textContent='Confirmar pago · '+money(result.amount);
            const dark=document.body.classList.contains('dark-mode');
            elements=stripe.elements({clientSecret:result.client_secret,appearance:{theme:dark?'night':'stripe',variables:{colorPrimary:dark?'#dbba72':'#093143',borderRadius:'8px',fontFamily:'Lato, Arial, sans-serif'}}});
            const payment=elements.create('payment');payment.mount('#quote-payment-element');
            payment.on('ready',()=>{submit.disabled=false;message.textContent='';});
        }catch(err){message.textContent=err.message;changeButton.hidden=false;}
        finally{preparing=false;}
    };
    prepareButton.addEventListener('click',prepare);
    form.addEventListener('submit',async event=>{
        event.preventDefault();if(!elements){await prepare();return;}if(submit.disabled)return;
        submit.disabled=true;message.textContent='Confirmando el pago…';
        try{
            const result=await stripe.confirmPayment({elements,confirmParams:{return_url:url()},redirect:'if_required'});
            if(result.error){message.textContent=result.error.message;submit.disabled=false;return;}
            await check();
        }catch{message.textContent='Estamos comprobando el pago. Use Comprobar mi pago antes de volver a pagar.';}
    });
    changeButton.addEventListener('click',async()=>{
        if(preparing)return;
        changeButton.disabled=true;$('#quote-payment-modal').modal('show');message.textContent='Comprobando el pago antes de cambiar el importe…';
        try{
            const response=await fetch(form.dataset.cancelUrl,{method:'POST',headers,body:'{}'}),result=await response.json();
            if(!response.ok)throw new Error(error(result));
            window.location.reload();
        }catch(err){message.textContent=err.message;changeButton.disabled=false;}
    });
    document.getElementById('quote-payment-check').addEventListener('click',check);
})();
