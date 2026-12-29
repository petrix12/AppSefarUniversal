const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

// Execute the actual inline script, rather than checking that its text is present in the HTML.
const view = fs.readFileSync(path.join(__dirname, '../../resources/views/auth/registerv2.blade.php'), 'utf8');
const source = [...view.matchAll(/<script>([\s\S]*?)<\/script>/g)].at(-1)[1];

function setup() {
    let reloads = 0;
    const windowEvents = {}, documentEvents = {}, formEvents = {}, googleEvents = {};
    const modal = {visible: false, classList: {remove(value) { assert.equal(value, 'hidden'); modal.visible = true; }}};
    const service = {value: 'Italiana', addEventListener() {}};
    const form = {
        querySelector: () => service, querySelectorAll: () => [],
        addEventListener: (name, listener) => { formEvents[name] = listener; },
    };
    const google = {addEventListener: (name, listener) => { googleEvents[name] = listener; }};
    vm.runInNewContext(source, {
        window: {addEventListener: (name, listener) => { windowEvents[name] = listener; }, location: {reload() { reloads++; }}},
        document: {
            addEventListener: (name, listener) => { documentEvents[name] = listener; },
            getElementById: id => ({registerV2Form: form, successModal: modal})[id],
            querySelector: () => google,
        },
    });
    documentEvents.DOMContentLoaded();
    return {windowEvents, formEvents, googleEvents, modal, reloads: () => reloads};
}

test('a normal registration load does not enter a reload loop', () => {
    const page = setup();
    page.windowEvents.pageshow({persisted: false});
    assert.equal(page.reloads(), 0);
    assert.equal(page.modal.visible, false);
});

test('restoring registration from the back-forward cache requests the server again', () => {
    const page = setup();
    page.windowEvents.pageshow({persisted: true});
    assert.equal(page.reloads(), 1);
    const reloadedPage = setup();
    reloadedPage.windowEvents.pageshow({persisted: false});
    assert.equal(reloadedPage.reloads(), 0);
});

test('the cache guard leaves form submission and Google progress indicators working', () => {
    const page = setup();
    page.formEvents.submit();
    assert.equal(page.modal.visible, true);
    const googlePage = setup();
    googlePage.googleEvents.click();
    assert.equal(googlePage.modal.visible, true);
});
