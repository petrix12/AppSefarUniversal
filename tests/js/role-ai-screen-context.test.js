const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const bladePath = path.resolve(__dirname, '../../resources/views/components/chat-bubble.blade.php');
const blade = fs.readFileSync(bladePath, 'utf8');
const start = blade.indexOf('function normalizeVisibleText(');
const end = blade.indexOf('\n        function updateHeader()', start);
assert.ok(start >= 0 && end > start, 'screen collector functions should remain present in the Blade component');
const collectorSource = blade.slice(start, end);

function element(tagName, options = {}) {
    const node = {
        nodeType: 1,
        tagName: tagName.toUpperCase(),
        parentElement: options.parent || null,
        attrs: options.attrs || {},
        rect: options.rect || { width: 20, height: 10, top: 1, right: 20, bottom: 11, left: 1 },
        style: options.style || {},
        closest(selector) {
            const selectors = selector.split(',').map(item => item.trim());
            for (let current = this; current; current = current.parentElement) {
                for (const candidate of selectors) {
                    if (candidate === '#role-ai-chat' && current.attrs.id === 'role-ai-chat') return current;
                    if (candidate === '[hidden]' && current.attrs.hidden) return current;
                    if (candidate === '[aria-hidden="true"]' && current.attrs['aria-hidden'] === 'true') return current;
                    if (candidate === '[data-role-ai-private]' && current.attrs['data-role-ai-private'] !== undefined) return current;
                    if (candidate === '[data-sensitive]' && current.attrs['data-sensitive'] !== undefined) return current;
                    if (candidate === 'input' && current.tagName === 'INPUT') return current;
                    if (candidate === 'textarea' && current.tagName === 'TEXTAREA') return current;
                    if (candidate === 'select' && current.tagName === 'SELECT') return current;
                    if (candidate === '[contenteditable="true"]' && current.attrs.contenteditable === 'true') return current;
                }
            }
            return null;
        },
        getBoundingClientRect() { return this.rect; },
        getAttribute(name) { return this.attrs[name] ?? null; },
    };
    return node;
}

function text(value, parent) {
    return { nodeType: 3, nodeValue: value, parentElement: parent };
}

function collect({ texts, fields = [], pathname = '/tasks' }) {
    const body = element('body');
    let cursor = 0;
    const document = {
        body,
        documentElement: { clientWidth: 1200, clientHeight: 800 },
        createTreeWalker(_root, _whatToShow, filter) {
            return {
                currentNode: null,
                nextNode() {
                    while (cursor < texts.length) {
                        const candidate = texts[cursor++];
                        if (filter.acceptNode(candidate) === 1) {
                            this.currentNode = candidate;
                            return true;
                        }
                    }
                    return false;
                },
            };
        },
        querySelectorAll() { return fields; },
    };
    const window = {
        innerWidth: 1200,
        innerHeight: 800,
        getComputedStyle(node) {
            return { display: node.style.display || 'block', visibility: node.style.visibility || 'visible', opacity: node.style.opacity ?? '1' };
        },
    };
    const Node = { ELEMENT_NODE: 1 };
    const NodeFilter = { SHOW_TEXT: 4, FILTER_REJECT: 2, FILTER_ACCEPT: 1 };
    return new Function('document', 'window', 'Node', 'NodeFilter', 'location', `${collectorSource}; return collectVisibleScreenContext();`)(
        document, window, Node, NodeFilter, { pathname }
    );
}

const main = element('main');
const privateRegion = element('section', { parent: main, attrs: { 'data-role-ai-private': '' } });
const hiddenRegion = element('section', { parent: main, attrs: { 'aria-hidden': 'true' } });
const transparentRegion = element('section', { parent: main, style: { opacity: '0' } });
const secretInput = element('input', { parent: main, attrs: { type: 'text', name: 'recovery_code' } });
secretInput.value = 'RECOVERY-CODE-DO-NOT-SEND';

const result = collect({
    texts: [
        text('Tarea: revisar presupuesto', main),
        text('RECOVERY-CODE-DO-NOT-SEND', privateRegion),
        text('TOKEN-VISIBLE-BUT-HIDDEN', hiddenRegion),
        text('RECOVERY-CODE-UNDER-TRANSPARENT-ANCESTOR', element('span', { parent: transparentRegion })),
        text('Contenido editable', element('div', { parent: main, attrs: { contenteditable: 'true' } })),
    ],
    fields: [secretInput],
});

assert.match(result, /Tarea: revisar presupuesto/);
assert.doesNotMatch(result, /RECOVERY-CODE-DO-NOT-SEND/);
assert.doesNotMatch(result, /TOKEN-VISIBLE-BUT-HIDDEN/);
assert.doesNotMatch(result, /RECOVERY-CODE-UNDER-TRANSPARENT-ANCESTOR/);
assert.doesNotMatch(result, /Contenido editable/);
assert.equal(collect({ texts: [text('API token: secret-value', main)], pathname: '/admin/integrations/api-tokens' }), '');
assert.equal(collect({ texts: [text('Instrucciones del asistente', main)], pathname: '/admin/role-ai-assistants/1' }), '');
assert.equal(collect({ texts: [text('Instrucciones del asistente', main)], pathname: '/%61dmin/role-ai-assistants/1' }), '');
assert.equal(collect({ texts: [text('Códigos de recuperación', main)], pathname: '/%75ser/profile' }), '');
assert.equal(collect({ texts: [text('Ruta ilegible', main)], pathname: '/%E0%A4%A' }), '');

assert.equal(collect({ texts: [text('ONE-TIME-WEBHOOK-SECRET', main)], pathname: '/admin/automation-webhooks/create' }), '');
assert.equal(collect({ texts: [text('ONE-TIME-WEBHOOK-SECRET', main)], pathname: '/%61dmin/automation-webhooks/1/edit' }), '');

console.log('Screen context collector fixture checks passed.');
