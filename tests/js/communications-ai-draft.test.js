const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../public/js/communications.js'), 'utf8');

function setup(fetchImpl, initialBody = '') {
    const nodes = {};
    function node(id, attributes = {}) {
        return nodes[id] = { value: '', textContent: '', hidden: false, disabled: false, dataset: {}, handlers: {},
            addEventListener(event, handler) { this.handlers[event] = handler; },
            focus() { this.focused = true; }, ...attributes };
    }
    const form=node('comms-compose');
    form.querySelector=()=>({value:'csrf-test'});
    node('comms-reply-id'); node('comms-reply-label');
    node('comms-body',{value:initialBody}); node('comms-subject');
    node('comms-ai',{dataset:{url:'/comunicaciones/conversaciones/1/borrador-ia',defaultId:'42',
        defaultSubject:'Re: Presupuesto COT-2026-000944',defaultQuote:'COT-2026-000944'}});
    node('comms-ai-status'); node('comms-ai-preview',{hidden:true}); node('comms-ai-preview-text');
    node('comms-ai-generate'); node('comms-ai-use'); node('comms-ai-instructions',{value:'Ofrecer una llamada'});
    const reply={dataset:{id:'43',subject:'Re: Otro presupuesto',quote:'COT-OTRO'},handlers:{},
        addEventListener(event,handler){this.handlers[event]=handler;}};
    const document={getElementById:id=>nodes[id]||null,querySelectorAll:selector=>selector==='.comms-reply'?[reply]:[]};
    const window={allowReplace:false,confirm(){return this.allowReplace;}};
    vm.runInNewContext(source,{document,window,fetch:fetchImpl,URL,AbortController,location:{origin:'https://example.test',pathname:'/comunicaciones'},setTimeout,clearTimeout});
    return {nodes,reply,window};
}

test('generates a preview for the selected budget and preserves an existing message until accepted', async () => {
    let request;
    const env=setup(async (url,options)=>{request={url,options};return {ok:true,json:async()=>({
        body:'Gracias por su interés. Nuestro equipo puede aclarar sus dudas.',
        quote_number:'COT-2026-000944',version:1,is_current_version:true,has_opt_out:true,
    })};},'Texto que ya escribió la persona');
    await env.nodes['comms-ai-generate'].handlers.click();
    assert.equal(request.url,'/comunicaciones/conversaciones/1/borrador-ia');
    assert.deepEqual(JSON.parse(request.options.body),{message_id:'42',instructions:'Ofrecer una llamada'});
    assert.equal(env.nodes['comms-reply-id'].value,'42');
    assert.equal(env.nodes['comms-subject'].value,'Re: Presupuesto COT-2026-000944');
    assert.equal(env.nodes['comms-ai-preview'].hidden,false);
    assert.match(env.nodes['comms-ai-status'].textContent,/solicitud de no recibir correos/);
    assert.equal(env.nodes['comms-body'].value,'Texto que ya escribió la persona');
    env.nodes['comms-ai-use'].handlers.click();
    assert.equal(env.nodes['comms-body'].value,'Texto que ya escribió la persona');
    env.window.allowReplace=true;
    env.nodes['comms-ai-use'].handlers.click();
    assert.equal(env.nodes['comms-body'].value,'Gracias por su interés. Nuestro equipo puede aclarar sus dudas.');
});

test('discards a draft if the selected message changes while the AI request is running', async () => {
    let finish;
    const pending=new Promise(resolve=>{finish=resolve;});
    const env=setup(()=>pending);
    const work=env.nodes['comms-ai-generate'].handlers.click();
    env.reply.handlers.click();
    finish({ok:true,json:async()=>({body:'Una respuesta del presupuesto anterior.',quote_number:'COT-2026-000944',version:1,is_current_version:true})});
    await work;
    assert.equal(env.nodes['comms-reply-id'].value,'43');
    assert.equal(env.nodes['comms-ai-preview'].hidden,true);
    assert.match(env.nodes['comms-ai-status'].textContent,/Cambiaste la respuesta/);
    assert.equal(env.nodes['comms-body'].value,'');
});

test('uses the message explicitly chosen by the operator instead of the default', async () => {
    let request;
    const env=setup(async (_url,options)=>{request=JSON.parse(options.body);return {ok:true,json:async()=>({
        body:'Podemos aclarar su consulta.',quote_number:'COT-OTRO',version:1,is_current_version:true,
    })};});
    env.reply.handlers.click();
    await env.nodes['comms-ai-generate'].handlers.click();
    assert.equal(request.message_id,'43');
    assert.equal(env.nodes['comms-subject'].value,'Re: Otro presupuesto');
    assert.match(env.nodes['comms-reply-label'].textContent,/COT-OTRO/);
    assert.equal(env.nodes['comms-ai-preview'].hidden,false);
});

test('shows an error without replacing the message when the AI provider fails', async () => {
    const env=setup(async()=>({ok:false,json:async()=>({message:'IA no disponible'})}),'Texto propio');
    await env.nodes['comms-ai-generate'].handlers.click();
    assert.equal(env.nodes['comms-ai-status'].textContent,'IA no disponible');
    assert.equal(env.nodes['comms-body'].value,'Texto propio');
    assert.equal(env.nodes['comms-ai-generate'].disabled,false);
});

test('generates a general email draft without requiring quote metadata or replacing the message automatically', async () => {
    let request;
    const env=setup(async (_url,options)=>{request=JSON.parse(options.body);return {ok:true,json:async()=>({
        body:'Nuestro equipo le orientará con su consulta.',quote_number:null,version:null,is_current_version:null,has_opt_out:false,
    })};},'Una respuesta que estoy preparando');
    env.nodes['comms-ai'].dataset.defaultQuote='';
    env.nodes['comms-ai'].dataset.defaultSubject='Re: Mi consulta general';
    await env.nodes['comms-ai-generate'].handlers.click();
    assert.equal(request.message_id,'42');
    assert.equal(env.nodes['comms-subject'].value,'Re: Mi consulta general');
    assert.equal(env.nodes['comms-ai-preview'].hidden,false);
    assert.match(env.nodes['comms-ai-status'].textContent,/correo seleccionado y su historial/);
    assert.doesNotMatch(env.nodes['comms-ai-status'].textContent,/null|undefined|versión/);
    assert.equal(env.nodes['comms-body'].value,'Una respuesta que estoy preparando');
    env.window.allowReplace=true;env.nodes['comms-ai-use'].handlers.click();
    assert.equal(env.nodes['comms-body'].value,'Nuestro equipo le orientará con su consulta.');
});
