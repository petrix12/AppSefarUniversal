const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const source = fs.readFileSync(path.resolve(__dirname, '../../resources/views/automations/partials/guided-builder.blade.php'), 'utf8');
const start = source.indexOf('function serialize()');
const end = source.indexOf('\n        addButton.addEventListener', start);
assert.ok(start >= 0 && end > start);
const rows = [
    { type: 'create_task', title: 'Seguimiento <sin HTML>', description: 'Revisar {{client.name}}', assignee: 'owner', delay_minutes: '10' },
    { type: 'notify_user', title: 'Aviso', body: 'Mensaje de prueba', recipient: 'user', user_id: '17', delay_minutes: '-9' },
    { type: 'notify_user', title: 'Aviso futuro', body: 'Pendiente', recipient: 'owner', delay_minutes: '9999999' },
];
const list = { querySelectorAll: () => rows.map(row => ({ querySelector(selector) { const key = selector.match(/data-field="([^"]+)"/)[1]; return key in row ? { value: row[key] } : null; } })) };
const result = new Function('list', source.slice(start, end) + '; return serialize();')(list);
assert.deepEqual(result[0], { type: 'create_task', config: { title: 'Seguimiento <sin HTML>', description: 'Revisar {{client.name}}', assignee: 'owner' }, delay_minutes: 10 });
assert.deepEqual(result[1], { type: 'notify_user', config: { title: 'Aviso', body: 'Mensaje de prueba', recipient: 'user', user_id: 17 }, delay_minutes: 0 });
assert.equal(result[2].delay_minutes, 525600);
assert.ok(!('send_email' in result[1].config));
console.log('Guided automation builder fixture checks passed.');
