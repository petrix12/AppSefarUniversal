const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

class Element {
    constructor(tag = 'div') { this.tagName = tag.toUpperCase(); this.children = []; this.dataset = {}; this.value = ''; }
    append(...children) { this.children.push(...children); }
    replaceChildren(...children) { this.children = children; }
    setAttribute() {}
    addEventListener() {}
}

test('HTML errors keep menu changes and a later save uses the expected form request', async () => {
    const ids = Object.fromEntries(['navigation-editor','navigation-data','navigation-roles','navigation-tree',
        'navigation-preview','navigation-search','navigation-message','navigation-save'].map(id => [id, new Element()]));
    ids['navigation-editor'].dataset = { revision: '2', save: '/admin/navigation' };
    ids['navigation-data'].textContent = JSON.stringify([{ id: 'users', text: 'Usuarios', parent: null, position: 0, roles: null }]);
    ids['navigation-roles'].textContent = '[]';
    const events = {}, requests = [];
    let attempts = 0;
    const document = {
        getElementById: id => ids[id],
        querySelector: () => ({ content: 'csrf-token' }),
        createElement: tag => new Element(tag),
        createTextNode: text => ({ textContent: text }),
    };
    const fetch = async (url, options) => {
        requests.push({ url, options });
        return ++attempts === 1
            ? { ok: false, status: 403, text: async () => '<!DOCTYPE html><html>Blocked</html>' }
            : { ok: true, status: 200, text: async () => JSON.stringify({ revision: 3 }) };
    };
    vm.runInNewContext(fs.readFileSync('public/js/navigation-editor.js', 'utf8'), {
        document, fetch, URLSearchParams, window: { addEventListener: (name, listener) => { events[name] = listener; } },
    });
    const find = (node, predicate) => predicate(node) ? node : (node.children || []).map(child => find(child, predicate)).find(Boolean);
    const input = find(ids['navigation-tree'], node => node.tagName === 'INPUT' && node.value === 'Usuarios');
    input.value = 'Clientes'; input.oninput();
    await ids['navigation-save'].onclick();
    assert.match(ids['navigation-message'].textContent, /servidor rechazó el guardado/i);
    assert.doesNotMatch(ids['navigation-message'].textContent, /DOCTYPE|Unexpected token/);
    let prevented = false;
    events.beforeunload({ preventDefault() { prevented = true; } });
    assert.equal(prevented, true);
    assert.equal(requests[0].options.method, 'POST');
    assert.equal(requests[0].options.body.get('_method'), 'PUT');
    assert.equal(JSON.parse(requests[0].options.body.get('items_json'))[0].text, 'Clientes');
    await ids['navigation-save'].onclick();
    assert.match(ids['navigation-message'].textContent, /Menú guardado/);
    assert.equal(ids['navigation-editor'].dataset.revision, 3);
    prevented = false;
    events.beforeunload({ preventDefault() { prevented = true; } });
    assert.equal(prevented, false);
});
