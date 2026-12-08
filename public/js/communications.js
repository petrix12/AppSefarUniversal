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
    document.querySelectorAll('.comms-reply').forEach(button=>button.addEventListener('click',()=>{
        document.getElementById('comms-reply-id').value=button.dataset.id;
        const subject=document.getElementById('comms-subject');if(subject)subject.value=button.dataset.subject;
        document.getElementById('comms-reply-label').textContent='Respondiendo al mensaje seleccionado';
        document.getElementById('comms-body').focus();
    }));
    const timeline=document.getElementById('comms-timeline');if(timeline)timeline.scrollTop=timeline.scrollHeight;
})();
