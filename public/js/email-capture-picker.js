(() => {
    if(window.SefarEmailCapturePicker)return;
    const node=(tag,text,cls)=>{const n=document.createElement(tag);if(text!==undefined)n.textContent=text;if(cls)n.className=cls;return n;};
    let dialog,search,type,status,items,preview,insert,controller,timer,caller,chosen;
    function build(){
        dialog=node('dialog',undefined,'sefar-capture-picker');dialog.setAttribute('aria-labelledby','sefar-capture-picker-title');
        const heading=node('div',undefined,'sefar-capture-picker-heading'),title=node('h2','Formularios y CTAs');title.id='sefar-capture-picker-title';
        const close=node('button','×','sefar-capture-picker-close');close.type='button';close.setAttribute('aria-label','Cerrar selector');close.onclick=()=>dialog.close();heading.append(title,close);
        const controls=node('div',undefined,'sefar-capture-picker-controls');search=node('input');search.type='search';search.placeholder='Buscar por nombre o título';search.setAttribute('aria-label','Buscar formularios y CTAs');type=node('select');type.setAttribute('aria-label','Tipo de recurso');for(const [value,label]of [['','Formularios y CTAs'],['form','Solo formularios'],['cta','Solo CTAs']])type.add(new Option(label,value));controls.append(search,type);
        status=node('p','', 'sefar-capture-picker-status');status.setAttribute('role','status');status.setAttribute('aria-live','polite');
        const body=node('div',undefined,'sefar-capture-picker-body');items=node('div',undefined,'sefar-capture-picker-items');preview=node('div',undefined,'sefar-capture-picker-preview');body.append(items,preview);
        const foot=node('div',undefined,'sefar-capture-picker-foot');foot.append(node('small','Solo aparecen recursos publicados. Los formularios se completan desde su página.'));
        insert=node('button','Insertar en el correo','btn btn-primary');insert.type='button';insert.disabled=true;insert.onclick=choose;foot.append(insert);dialog.append(heading,controls,status,body,foot);document.body.append(dialog);
        search.addEventListener('input',()=>{clearTimeout(timer);timer=setTimeout(load,250);});type.addEventListener('change',load);
        dialog.addEventListener('close',()=>{clearTimeout(timer);controller?.abort();caller?.focus();});
    }
    function show(asset,button){
        chosen=asset;insert.disabled=false;items.querySelectorAll('button').forEach(n=>{n.classList.remove('is-selected');n.setAttribute('aria-pressed','false');});button.classList.add('is-selected');button.setAttribute('aria-pressed','true');preview.replaceChildren();
        preview.append(node('span',asset.type==='form'?'FORMULARIO':'CTA','sefar-capture-kind'),node('h3',asset.title));if(asset.body)preview.append(node('p',asset.body));
        const action=node('span',asset.button,'sefar-capture-preview-button');preview.append(action,node('small','El enlace abrirá el recurso publicado en la app.'));
    }
    async function load(){
        controller?.abort();controller=new AbortController();const current=controller;chosen=null;insert.disabled=true;items.replaceChildren();preview.replaceChildren();status.textContent='Buscando recursos publicados…';
        try{
            const url=new URL(caller.dataset.captureOptionsUrl,location.origin);if(search.value.trim())url.searchParams.set('q',search.value.trim());if(type.value)url.searchParams.set('type',type.value);
            const response=await fetch(url,{credentials:'same-origin',headers:{Accept:'application/json'},signal:current.signal});if(!response.ok)throw new Error();const result=await response.json();if(current!==controller||!dialog.open)return;
            const assets=(result.data||[]).filter(a=>a&&['form','cta'].includes(a.type)&&typeof a.slug==='string');
            status.textContent=assets.length?`${assets.length} recursos disponibles`:'No hay recursos publicados que coincidan. Publica un formulario o CTA desde Formularios y CTAs.';
            for(const asset of assets){const button=node('button',undefined,'sefar-capture-picker-item');button.type='button';button.setAttribute('aria-pressed','false');button.append(node('small',asset.type==='form'?'Formulario':'CTA'),node('strong',asset.name),node('span',asset.title));button.onclick=()=>show(asset,button);items.append(button);}if(assets.length)show(assets[0],items.firstChild);
        }catch(error){if(error.name!=='AbortError')status.textContent='No se pudieron cargar los recursos. Vuelve a intentarlo.';}
    }
    function choose(){
        if(!chosen)return;
        if(['visual','campaign'].includes(caller.dataset.captureMode)) document.dispatchEvent(new CustomEvent('sefar:email-capture-selected',{detail:{asset:chosen,replace:caller.dataset.captureReplace==='1',editor:caller.dataset.captureMode}}));
        else{
            const target=document.querySelector(caller.dataset.captureTarget);if(!target)return;
            const start=target.selectionStart??target.value.length,end=target.selectionEnd??start;
            const before=target.value.slice(0,start),after=target.value.slice(end),content=(before&&!before.endsWith('\n\n')?'\n\n':'')+chosen.token+(after&&!after.startsWith('\n\n')?'\n\n':'');
            if(target.maxLength>0&&target.value.length-(end-start)+content.length>target.maxLength){status.textContent='No queda espacio en el mensaje. Reduce el texto antes de insertar el recurso.';return;}
            target.setRangeText(content,start,end,'end');target.dispatchEvent(new Event('input',{bubbles:true}));target.dispatchEvent(new Event('change',{bubbles:true}));dialog.close();target.focus();return;
        }
        dialog.close();
    }
    window.SefarEmailCapturePicker={};
    document.addEventListener('click',event=>{const button=event.target.closest('[data-email-capture-picker]');if(!button)return;caller=button;if(!dialog)build();search.value='';type.value='';dialog.showModal();search.focus();load();});
})();
