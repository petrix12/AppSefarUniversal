(() => {
    const form=document.querySelector('[data-quote-editor]');
    if (!form) return;
    const presets=JSON.parse(document.getElementById('quote-editor-presets').textContent);
    const cards=[...form.querySelectorAll('.qw-service-card')];
    const field=name=>form.querySelector('[name="'+name+'"]');
    const money=value=>{
        const amount=Math.round(Number(value)*100)/100;
        return amount.toLocaleString('es-ES',{minimumFractionDigits:Number.isInteger(amount)?0:2,maximumFractionDigits:2,useGrouping:'always'})+' '+field('currency').value;
    };
    const recalc=()=>{
        const rows=[...form.querySelectorAll('.quote-item')];
        const subtotal=rows.length?rows.reduce((sum,row)=>sum+Math.round(Number(row.querySelector('.quote-quantity').value||0)*Number(row.querySelector('.quote-price').value||0)*100),0)/100:Number(field('content[unit_price]').value||0);
        const tax=Math.round(subtotal*Number(field('tax_percent').value||0))/100;
        document.getElementById('quote-subtotal').textContent=money(subtotal);
        document.getElementById('quote-tax').textContent=money(tax);
        document.getElementById('quote-total').textContent=money(subtotal+tax);
        const chosen=form.querySelector('[name="servicio_id"]:checked');
        const preset=chosen?presets[chosen.value]:null;
        document.getElementById('quote-summary-service').textContent=preset?(preset.name||preset.content.service_name||preset.content.headline):'Seleccione un servicio';
        const until=field('valid_until')?.value;
        const days=Number(field('content[validity_days]')?.value||0);
        document.getElementById('quote-summary-validity').textContent=until?'Vigencia: '+until.split('-').reverse().join('/'):days?'Vigencia: '+days+' días desde el envío':'Vigencia según las condiciones de la propuesta';
    };
    const choose=id=>{
        const preset=presets[id]; if (!preset) return;
        field('template_id').value=preset.template_id||'';
        Object.entries(preset.content).forEach(([key,value])=>{const input=field('content['+key+']');if(input)input.value=value??'';});
        if(field('title'))field('title').value=preset.content.headline;
        if (['EUR','USD','GBP'].includes(preset.currency))field('currency').value=preset.currency;
        form.querySelectorAll('.quote-price').forEach(input=>input.value=preset.content.unit_price);
        form.querySelectorAll('.quote-item-service').forEach(input=>input.value=preset.name||preset.content.service_name||preset.content.headline);
        cards.forEach(card=>card.classList.toggle('is-selected',card.querySelector('input').checked));
        recalc();
    };
    cards.forEach(card=>card.querySelector('input').addEventListener('change',event=>choose(event.target.value)));
    document.getElementById('quote-reload-template')?.addEventListener('click',()=>{const selected=form.querySelector('[name="servicio_id"]:checked');if(selected)choose(selected.value);});
    form.addEventListener('invalid',event=>{if(event.target.name==='servicio_id'){document.getElementById('quote-service-search').value='';cards.forEach(card=>card.hidden=false);}},true);
    const search=document.getElementById('quote-service-search');
    const normalize=text=>text.normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLowerCase();
    search.addEventListener('input',()=>{
        let count=0;cards.forEach(card=>{card.hidden=!normalize(card.dataset.serviceName).includes(normalize(search.value));if(!card.hidden)count++;});
        document.getElementById('quote-service-empty').hidden=count>0;
    });
    form.addEventListener('input',recalc);
    const drop=document.getElementById('quote-file-drop'),file=document.getElementById('quote-recipient-file');
    if(drop && file){
        const status=document.getElementById('quote-file-status');
        const paste=field('recipient_text');
        const changed=()=>{const picked=file.files[0];status.textContent=picked?picked.name+' · '+(picked.size/1024).toFixed(0)+' KB':'CSV o Excel · hasta 2.000 filas';if(picked && paste)paste.value='';drop.classList.toggle('has-file',!!picked);};
        file.addEventListener('change',changed);
        ['dragenter','dragover'].forEach(type=>drop.addEventListener(type,event=>{event.preventDefault();drop.classList.add('is-dragging');}));
        ['dragleave','drop'].forEach(type=>drop.addEventListener(type,event=>{event.preventDefault();drop.classList.remove('is-dragging');}));
        drop.addEventListener('drop',event=>{if(event.dataTransfer.files.length!==1){file.value='';status.textContent='Seleccione un solo archivo.';return;}file.files=event.dataTransfer.files;changed();});
        paste?.addEventListener('input',()=>{if(paste.value.trim()){file.value='';changed();}});
    }
    recalc();
})();
