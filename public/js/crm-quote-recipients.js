(() => {
    const form=document.getElementById('quote-recipient-selection');if(!form)return;
    const choices=[...form.querySelectorAll('.quote-recipient-choice')],page=document.getElementById('quote-select-page');
    const status=document.getElementById('batch-selection-status'),send=document.getElementById('batch-confirm-send');
    let queue=Promise.resolve(),generation=0;
    const pageState=()=>{const count=choices.filter(choice=>choice.checked).length;page.checked=choices.length>0&&count===choices.length;page.indeterminate=count>0&&count<choices.length;};
    const updateCount=count=>{['batch-selected-stat','batch-selected-label','batch-send-count'].forEach(id=>document.getElementById(id).textContent=count);form.dataset.selectedCount=count;};
    const save=()=>{
        pageState();const current=++generation,data=new FormData(form);data.set('mode','page');
        form.querySelectorAll('button').forEach(button=>button.disabled=true);status.textContent='Guardando selección…';
        queue=queue.catch(()=>{}).then(async()=>{
            const response=await fetch(form.dataset.selectionUrl,{method:'POST',headers:{Accept:'application/json','X-CSRF-TOKEN':data.get('_token')},body:data});
            const result=await response.json();if(!response.ok)throw new Error(Object.values(result.errors||{}).flat()[0]||'No se pudo guardar la selección.');
            if(current===generation){updateCount(result.selected_count);status.textContent='Selección guardada.';form.querySelectorAll('button').forEach(button=>button.disabled=false);send.disabled=!Number(send.dataset.sesReady)||!result.selected_count;}
        }).catch(error=>{if(current===generation){status.textContent=error.message+' Use Guardar selección para reintentarlo.';form.querySelectorAll('button').forEach(button=>button.disabled=false);send.disabled=true;}});
    };
    choices.forEach(choice=>choice.addEventListener('change',save));
    page.addEventListener('change',()=>{choices.forEach(choice=>choice.checked=page.checked);save();});
    pageState();
})();