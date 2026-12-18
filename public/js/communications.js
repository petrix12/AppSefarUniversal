(() => {
    const search=document.getElementById('comms-contact-search');
    const results=document.getElementById('comms-contact-results');
    let timer,controller;
    if(search&&results){
        search.addEventListener('input',()=>{
            clearTimeout(timer); controller?.abort(); results.replaceChildren();
            if(search.value.trim().length<2)return;
            timer=setTimeout(async()=>{
                controller=new AbortController();
                try{
                    const url=new URL(search.dataset.url,location.origin);url.searchParams.set('q',search.value.trim());
                    const response=await fetch(url,{headers:{Accept:'application/json'},signal:controller.signal});
                    if(!response.ok)throw new Error('search');
                    const payload=await response.json();results.replaceChildren();
                    for(const contact of payload.data||[]){
                        const item=document.createElement('a');
                        const target=new URL(location.pathname,location.origin);target.searchParams.set(contact.kind==='client'?'client':'lead',contact.id);
                        item.href=target.toString();item.textContent=contact.name;
                        const hint=document.createElement('small');hint.textContent=contact.email||'Sin correo';item.append(hint);
                        if(document.getElementById('comms-associate-button'))item.addEventListener('click',event=>{
                            event.preventDefault();document.getElementById('comms-associate-kind').value=contact.kind;
                            document.getElementById('comms-associate-id').value=contact.id;
                            const button=document.getElementById('comms-associate-button');button.disabled=false;button.textContent='Vincular a '+contact.name;
                            search.value=contact.name;results.replaceChildren();
                        });
                        results.append(item);
                    }
                    if(!results.childElementCount){const empty=document.createElement('p');empty.textContent='No se encontraron contactos.';empty.className='p-3 text-muted';results.append(empty);}
                }catch(error){if(error.name!=='AbortError'){const note=document.createElement('p');note.textContent='No se pudo completar la búsqueda.';note.className='p-3 text-muted';results.replaceChildren(note);}}
            },250);
        });
    }
    const form=document.getElementById('comms-compose');
    const replyId=document.getElementById('comms-reply-id');
    const replyLabel=document.getElementById('comms-reply-label');
    const body=document.getElementById('comms-body');
    const subject=document.getElementById('comms-subject');
    const ai=document.getElementById('comms-ai');
    const aiStatus=document.getElementById('comms-ai-status');
    const aiPreview=document.getElementById('comms-ai-preview');
    const aiPreviewText=document.getElementById('comms-ai-preview-text');
    let draftFor='';
    function selectReply(id,replySubject,quote){
        if(!replyId)return;
        replyId.value=id;
        if(subject)subject.value=replySubject||'Re: Su consulta';
        if(replyLabel)replyLabel.textContent=quote?'Respondiendo al presupuesto '+quote:'Respondiendo al mensaje seleccionado';
        if(aiPreview)aiPreview.hidden=true;
        if(aiStatus)aiStatus.textContent='';
        draftFor='';
    }
    document.querySelectorAll('.comms-reply').forEach(button=>button.addEventListener('click',()=>{
        selectReply(button.dataset.id,button.dataset.subject,button.dataset.quote);
        body?.focus();
    }));
    if(ai&&form&&replyId&&body){
        const generate=document.getElementById('comms-ai-generate');
        const use=document.getElementById('comms-ai-use');
        const instructions=document.getElementById('comms-ai-instructions');
        generate.addEventListener('click',async()=>{
            if(!replyId.value&&ai.dataset.defaultId)selectReply(ai.dataset.defaultId,ai.dataset.defaultSubject,ai.dataset.defaultQuote);
            if(!replyId.value){aiStatus.textContent='Selecciona «Responder» en el correo que quieres contestar.';return;}
            const selectedId=replyId.value;
            aiPreview.hidden=true;draftFor='';generate.disabled=true;
            aiStatus.textContent='Preparando el borrador con el prompt general y el historial…';
            try{
                const response=await fetch(ai.dataset.url,{
                    method:'POST',
                    headers:{'Accept':'application/json','Content-Type':'application/json','X-CSRF-TOKEN':form.querySelector('input[name="_token"]').value},
                    body:JSON.stringify({message_id:selectedId,instructions:instructions.value.trim()}),
                });
                let payload={};try{payload=await response.json();}catch(_){}
                if(!response.ok)throw new Error(payload.message||'No se pudo generar el borrador. Inténtalo de nuevo.');
                if(replyId.value!==selectedId){aiStatus.textContent='Cambiaste la respuesta seleccionada. Genera un nuevo borrador.';return;}
                if(typeof payload.body!=='string'||!payload.body.trim())throw new Error('La IA no devolvió un borrador. Inténtalo de nuevo.');
                aiPreviewText.textContent=payload.body;draftFor=selectedId;aiPreview.hidden=false;
                aiStatus.textContent=(payload.quote_number ? 'Borrador basado en '+payload.quote_number+' · versión '+payload.version+
                    (payload.is_current_version?'':'. Corresponde a una versión anterior; revisa sus condiciones.') : 'Borrador basado en el correo seleccionado y su historial.')+
                    (payload.has_opt_out?' Hay una solicitud de no recibir correos en esta conversación.':'');
            }catch(error){aiStatus.textContent=error.message||'No se pudo generar el borrador. Inténtalo de nuevo.';}
            finally{generate.disabled=false;}
        });
        use.addEventListener('click',()=>{
            if(!draftFor||draftFor!==replyId.value){aiStatus.textContent='Selecciona la respuesta y genera un nuevo borrador.';return;}
            if(body.value.trim()&&!window.confirm('Ya escribiste un mensaje. ¿Quieres reemplazarlo por el borrador de IA?'))return;
            body.value=aiPreviewText.textContent;body.focus();
            aiStatus.textContent='Borrador copiado. Puedes editarlo antes de enviar.';
        });
    }
    const timeline=document.getElementById('comms-timeline');if(timeline)timeline.scrollTop=timeline.scrollHeight;
})();
