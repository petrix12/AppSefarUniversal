import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { mkdtemp, readFile, rm, stat } from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import { randomUUID } from 'node:crypto';
import { createGateway, signatureHeaders, MAX_BODY_BYTES } from '../lib/gateway.js';
import { decodeStorageKey, EncryptedFileStore, makeMemoryStore } from '../lib/secure-store.js';
import { isDirectJid, normalizedBody, phoneForPeer } from '../lib/baileys-adapter.js';

const ACCOUNT = '94c8debb-44d0-49a2-b22d-31f9727ef936';
const SECRET = 'test-only-hmac-secret-with-at-least-32-bytes';
const PHONE = '15551234567';

class FakeAdapter {
  handlers = new Map();
  sendCalls = 0;
  socketAuth = new Map();

  async start(id, auth, handlers) {
    this.handlers.set(id, handlers);
    this.socketAuth.set(id, auth);
    await auth.state.keys.set({ session: { 'signal-test-key': { key: Buffer.from('signal-private-test') } } });
    await auth.state.keys.set({ 'app-state-sync-key': { 'app-state-test-key': { keyData: Buffer.from('app-state-private-test') } } });
    return {
      sendMessage: async (remoteJid, content) => {
        this.sendCalls += 1;
        const number = this.sendCalls;
        void handlers.onMessage({
          remote_jid: remoteJid,
          phone: PHONE,
          external_message_id: `wa-message-${number}`,
          body: content.text,
          occurred_at: new Date().toISOString(),
          direction: 'out',
        });
        return { key: { id: `wa-message-${number}` } };
      },
      async stop() {},
      async logout() {},
    };
  }
}

let tempRoot;
before(async () => { tempRoot = await mkdtemp(path.join(os.tmpdir(), 'sefar-qr-test-')); });
after(async () => { if (tempRoot) await rm(tempRoot, { recursive: true, force: true }); });

function createHarness({ maxEvents = 10_000 } = {}) {
  const adapter = new FakeAdapter();
  const store = makeMemoryStore();
  const clock = { now: 1_800_000_000_000 };
  const app = createGateway({
    config: { sharedSecret: SECRET, port: 0, maxEvents },
    store,
    adapter,
    qrEncoder: async () => 'data:image/png;base64,ZmFrZS1xci1ub3QtYS1yZWFsLXFy',
    clock: () => clock.now,
  });
  return { app, adapter, store, clock };
}

async function running(harness) {
  const address = await harness.app.listen();
  return `http://127.0.0.1:${address.port}`;
}

async function signedFetch(base, method, route, body = '') {
  const raw = Buffer.isBuffer(body) ? body : Buffer.from(body);
  const headers = signatureHeaders({ secret: SECRET, method, pathAndQuery: route, body: raw, timestamp: '1800000000' });
  return fetch(base + route, { method, headers, ...(method === 'GET' ? {} : { body: raw }) });
}

async function json(response) { return response.json(); }

async function waitForStatus(base, expected) {
  for (let attempt = 0; attempt < 30; attempt++) {
    const response = await signedFetch(base, 'GET', `/v1/accounts/${ACCOUNT}`);
    const value = await json(response);
    if (value.status === expected) return value;
    await new Promise((resolve) => setTimeout(resolve, 2));
  }
  assert.fail(`status did not become ${expected}`);
}

async function waitForPendingEvents(store, accountId, count) {
  for (let attempt = 0; attempt < 30; attempt++) {
    const account = await store.read((state) => state.accounts[accountId]);
    if ((account?.events.length ?? 0) >= count) return account.events;
    await new Promise((resolve) => setTimeout(resolve, 2));
  }
  assert.fail(`pending event count did not reach ${count}`);
}

test('HMAC binds exact method/path/query/body, rejects replay and stale timestamps, and caps bodies', async (t) => {
  const harness = createHarness();
  const base = await running(harness);
  t.after(() => harness.app.close());
  const pathName = `/v1/accounts/${ACCOUNT}`;
  const response = await signedFetch(base, 'GET', pathName);
  assert.equal(response.status, 200);
  assert.deepEqual(await json(response), { status: 'disconnected', qr_data_url: null, phone: null });
  assert.match(response.headers.get('cache-control'), /no-store/);

  const nonce = randomUUID();
  const headers = signatureHeaders({ secret: SECRET, method: 'GET', pathAndQuery: pathName, nonce, timestamp: '1800000000' });
  assert.equal((await fetch(base + pathName, { headers })).status, 200);
  assert.equal((await fetch(base + pathName, { headers })).status, 409);

  const expired = signatureHeaders({ secret: SECRET, method: 'GET', pathAndQuery: pathName, timestamp: '1799999699' });
  assert.equal((await fetch(base + pathName, { headers: expired })).status, 401);

  const badQueryPath = `${pathName}?x=1`;
  const wrongPathSignature = signatureHeaders({ secret: SECRET, method: 'GET', pathAndQuery: pathName });
  assert.equal((await fetch(base + badQueryPath, { headers: wrongPathSignature })).status, 401);

  const oversized = Buffer.alloc(MAX_BODY_BYTES + 1, 0x61);
  const oversizedHeaders = signatureHeaders({ secret: SECRET, method: 'POST', pathAndQuery: `/v1/accounts/${ACCOUNT}/start`, body: oversized });
  const rejected = await fetch(base + `/v1/accounts/${ACCOUNT}/start`, { method: 'POST', headers: oversizedHeaders, body: oversized });
  assert.equal(rejected.status, 413);

  const malformedId = 'not-a-uuid';
  const malformedPath = `/v1/accounts/${malformedId}`;
  const malformedHeaders = signatureHeaders({ secret: SECRET, method: 'GET', pathAndQuery: malformedPath, timestamp: '1800000000' });
  assert.equal((await fetch(base + malformedPath, { headers: malformedHeaders })).status, 404);

  const futureNonce = randomUUID();
  const futureHeaders = signatureHeaders({ secret: SECRET, method: 'GET', pathAndQuery: pathName, nonce: futureNonce, timestamp: '1800000240' });
  assert.equal((await fetch(base + pathName, { headers: futureHeaders })).status, 200);
  harness.clock.now += 301_000;
  assert.equal((await fetch(base + pathName, { headers: futureHeaders })).status, 409);
});

test('sessions start only explicitly, expose QR privately, pause without clearing auth, and logout clears it', async (t) => {
  const harness = createHarness();
  const base = await running(harness);
  t.after(() => harness.app.close());
  const route = `/v1/accounts/${ACCOUNT}`;
  const start = await signedFetch(base, 'POST', `${route}/start`, '{}');
  assert.equal(start.status, 200);
  assert.equal((await json(start)).status, 'connecting');
  const handlers = harness.adapter.handlers.get(ACCOUNT);
  assert.ok(handlers);

  await handlers.onQR('fake-qr-data');
  assert.deepEqual(await json(await signedFetch(base, 'GET', route)), {
    status: 'qr', qr_data_url: 'data:image/png;base64,ZmFrZS1xci1ub3QtYS1yZWFsLXFy', phone: null,
  });
  await handlers.onConnected(PHONE);
  assert.deepEqual(await json(await signedFetch(base, 'GET', route)), { status: 'connected', qr_data_url: null, phone: PHONE });

  const beforePause = await harness.store.inspect();
  assert.ok(beforePause.accounts[ACCOUNT].auth.creds);
  assert.ok(beforePause.accounts[ACCOUNT].auth.keys.session['signal-test-key'].key.equals(Buffer.from('signal-private-test')));
  const appStateKey = await harness.adapter.socketAuth.get(ACCOUNT).state.keys.get('app-state-sync-key', ['app-state-test-key']);
  assert.ok(Buffer.isBuffer(appStateKey['app-state-test-key'].keyData));
  const pause = await signedFetch(base, 'POST', `${route}/pause`, '{}');
  assert.equal((await json(pause)).status, 'disconnected');
  const paused = await harness.store.inspect();
  assert.equal(paused.accounts[ACCOUNT].paused, true);
  assert.deepEqual(paused.accounts[ACCOUNT].auth, beforePause.accounts[ACCOUNT].auth);

  await signedFetch(base, 'POST', `${route}/start`, '{}');
  const newHandlers = harness.adapter.handlers.get(ACCOUNT);
  await newHandlers.onConnected(PHONE);
  const logout = await signedFetch(base, 'POST', `${route}/logout`, '{}');
  assert.equal((await json(logout)).status, 'logged_out');
  const loggedOut = await harness.store.inspect();
  assert.deepEqual(loggedOut.accounts[ACCOUNT].auth, { creds: null, keys: {} });
  assert.equal(loggedOut.accounts[ACCOUNT].paused, true);
});

test('a slot remains bound to its original phone after logout and cannot mix another number', async (t) => {
  const harness=createHarness(); const base=await running(harness);
  t.after(()=>harness.app.close());
  const route=`/v1/accounts/${ACCOUNT}`;
  await signedFetch(base,'POST',`${route}/start`,'{}');
  await harness.adapter.handlers.get(ACCOUNT).onConnected(PHONE);
  await signedFetch(base,'POST',`${route}/logout`,'{}');
  await signedFetch(base,'POST',`${route}/start`,'{}');
  const changed=harness.adapter.handlers.get(ACCOUNT);
  await changed.onConnected('15557654321');
  assert.equal((await json(await signedFetch(base,'GET',route))).status,'identity_mismatch');
  await changed.onMessage({external_message_id:'wrong-phone',remote_jid:'15550000000@s.whatsapp.net',phone:'15550000000',body:'wrong account',occurred_at:new Date().toISOString(),direction:'in'});
  const saved=await harness.store.inspect();
  assert.equal(saved.accounts[ACCOUNT].bound_phone,PHONE);
  assert.equal(saved.accounts[ACCOUNT].paused,true);
  assert.equal(saved.accounts[ACCOUNT].events.length,0);
  const other=randomUUID(); const otherRoute=`/v1/accounts/${other}`;
  await signedFetch(base,'POST',`${otherRoute}/start`,'{}');
  await harness.adapter.handlers.get(other).onConnected('15557654321');
  assert.equal((await json(await signedFetch(base,'GET',otherRoute))).status,'connected');
});

test('known peers, durable send idempotency, exact echo correlation and event cursors', async (t) => {
  const harness = createHarness();
  const base = await running(harness);
  t.after(() => harness.app.close());
  const accountPath = `/v1/accounts/${ACCOUNT}`;
  await signedFetch(base, 'POST', `${accountPath}/start`, '{}');
  const handlers = harness.adapter.handlers.get(ACCOUNT);
  await handlers.onConnected(PHONE);

  const requestId = randomUUID();
  const sendPayload = JSON.stringify({ request_id: requestId, remote_jid: `${PHONE}@s.whatsapp.net`, text: 'Hola' });
  const unknownPeer = await signedFetch(base, 'POST', `${accountPath}/messages`, JSON.stringify({
    request_id: randomUUID(), remote_jid: '15550000000@s.whatsapp.net', text: 'No debe salir',
  }));
  assert.equal(unknownPeer.status, 422);
  assert.equal(harness.adapter.sendCalls, 0);

  await handlers.onMessage({
    remote_jid: `${PHONE}@s.whatsapp.net`, phone: PHONE, external_message_id: 'incoming-1',
    body: '', occurred_at: '2026-12-11T12:00:00.000Z', direction: 'in',
  });
  await handlers.onMessage({
    remote_jid: `${PHONE}@s.whatsapp.net`, phone: PHONE, external_message_id: 'incoming-unicode',
    body: '🌿'.repeat(10_001), occurred_at: '2026-12-11T12:01:00.000Z', direction: 'in',
  });
  const sentResponse = await signedFetch(base, 'POST', `${accountPath}/messages`, sendPayload);
  const sent = await json(sentResponse);
  assert.equal(sentResponse.status, 200);
  assert.deepEqual(sent, { id: 'wa-message-1', status: 'sent' });

  const duplicate = await json(await signedFetch(base, 'POST', `${accountPath}/messages`, sendPayload));
  assert.deepEqual(duplicate, sent);
  assert.equal(harness.adapter.sendCalls, 1);
  const mismatch = await signedFetch(base, 'POST', `${accountPath}/messages`, JSON.stringify({
    request_id: requestId, remote_jid: `${PHONE}@s.whatsapp.net`, text: 'Otro texto',
  }));
  assert.equal(mismatch.status, 409);
  const unicodeSend = await signedFetch(base, 'POST', `${accountPath}/messages`, JSON.stringify({
    request_id: randomUUID(), remote_jid: `${PHONE}@s.whatsapp.net`, text: '🌿'.repeat(2_001),
  }));
  assert.equal(unicodeSend.status, 200);
  await waitForPendingEvents(harness.store, ACCOUNT, 4);

  const firstPage = await json(await signedFetch(base, 'GET', `${accountPath}/events?after=0&limit=1`));
  assert.equal(firstPage.events.length, 1);
  assert.equal(firstPage.events[0].external_message_id, 'incoming-1');
  assert.equal(firstPage.events[0].body, '[Contenido multimedia o mensaje sin texto]');
  assert.equal(firstPage.events[0].request_id, null);
  assert.equal(firstPage.next_cursor, firstPage.events[0].cursor);
  const secondPage = await json(await signedFetch(base, 'GET', `${accountPath}/events?after=${firstPage.next_cursor}&limit=1`));
  assert.equal(secondPage.events.length, 1);
  assert.equal(secondPage.events[0].external_message_id, 'incoming-unicode');
  assert.equal(Array.from(secondPage.events[0].body).length, 10_001);
  const thirdPage = await json(await signedFetch(base, 'GET', `${accountPath}/events?after=${secondPage.next_cursor}&limit=1`));
  assert.equal(thirdPage.events[0].external_message_id, 'wa-message-1');
  assert.equal(thirdPage.events[0].request_id, requestId);
  const fourthPage = await json(await signedFetch(base, 'GET', `${accountPath}/events?after=${thirdPage.next_cursor}&limit=1`));
  assert.equal(fourthPage.events[0].external_message_id, 'wa-message-2');
  const emptyPage = await json(await signedFetch(base, 'GET', `${accountPath}/events?after=${fourthPage.next_cursor}&limit=10`));
  assert.deepEqual(emptyPage, { events: [], next_cursor: fourthPage.next_cursor });
  assert.equal((await signedFetch(base, 'GET', `${accountPath}/events?after=9999&limit=10`)).status, 409);
});

test('event capacity stops the socket rather than silently advancing a cursor', async (t) => {
  const harness = createHarness({ maxEvents: 1 });
  const base = await running(harness);
  t.after(() => harness.app.close());
  const accountPath = `/v1/accounts/${ACCOUNT}`;
  await signedFetch(base, 'POST', `${accountPath}/start`, '{}');
  const handlers = harness.adapter.handlers.get(ACCOUNT);
  await handlers.onConnected(PHONE);
  await handlers.onMessage({ remote_jid: `${PHONE}@s.whatsapp.net`, phone: PHONE,
    external_message_id: 'one', body: 'first', occurred_at: new Date().toISOString(), direction: 'in' });
  await handlers.onMessage({ remote_jid: `${PHONE}@s.whatsapp.net`, phone: PHONE,
    external_message_id: 'two', body: 'second', occurred_at: new Date().toISOString(), direction: 'in' });
  const state = await harness.store.inspect();
  assert.equal(state.accounts[ACCOUNT].events.length, 1);
  assert.equal(state.accounts[ACCOUNT].next_cursor, 1);
  assert.equal(state.accounts[ACCOUNT].status, 'disconnected');
  assert.equal(state.accounts[ACCOUNT].paused, true);
  const firstEventId = state.accounts[ACCOUNT].events[0].event_id;
  assert.equal((await signedFetch(base, 'GET', `${accountPath}/events?after=2&limit=10`)).status, 409);
  assert.equal((await harness.store.inspect()).accounts[ACCOUNT].events.length, 1);
  const ack = await json(await signedFetch(base, 'GET', `${accountPath}/events?after=1&limit=10`));
  assert.deepEqual(ack, { events: [], next_cursor: 1 });
  assert.equal((await harness.store.inspect()).accounts[ACCOUNT].next_cursor, 1);

  await signedFetch(base, 'POST', `${accountPath}/start`, '{}');
  const resumed = harness.adapter.handlers.get(ACCOUNT);
  await resumed.onConnected(PHONE);
  await resumed.onMessage({ remote_jid: `${PHONE}@s.whatsapp.net`, phone: PHONE,
    external_message_id: 'two', body: 'second', occurred_at: new Date().toISOString(), direction: 'in' });
  const resumedState = await harness.store.inspect();
  assert.equal(resumedState.accounts[ACCOUNT].events[0].cursor, 2);
  await signedFetch(base, 'GET', `${accountPath}/events?after=2&limit=10`);
  await resumed.onMessage({ remote_jid: `${PHONE}@s.whatsapp.net`, phone: PHONE,
    external_message_id: 'one', body: 'first again', occurred_at: new Date().toISOString(), direction: 'in' });
  const redelivered = await harness.store.inspect();
  assert.equal(redelivered.accounts[ACCOUNT].next_cursor, 3);
  assert.equal(redelivered.accounts[ACCOUNT].events[0].event_id, firstEventId);
});

test('Baileys normalization accepts only direct peers and keeps verified LID phone mapping', () => {
  assert.equal(isDirectJid(`${PHONE}@s.whatsapp.net`), true);
  assert.equal(isDirectJid('group@g.us'), false);
  assert.equal(isDirectJid('status@broadcast'), false);
  assert.equal(isDirectJid('news@newsletter'), false);
  assert.equal(phoneForPeer('abc123@lid', `${PHONE}@s.whatsapp.net`), PHONE);
  assert.equal(phoneForPeer('abc123@lid', null), null);
  assert.equal(normalizedBody({ message: { conversation: 'Mensaje' } }), 'Mensaje');
  assert.equal(normalizedBody({ message: { imageMessage: { caption: '' } } }), '[Contenido multimedia: imagen]');
});

test('encrypted file store persists BufferJSON auth state atomically without plaintext', async () => {
  const directory = path.join(tempRoot, 'private-store');
  const key = Buffer.alloc(32, 9);
  const store = await new EncryptedFileStore({ directory, key }).init();
  await store.mutate((state) => {
    state.accounts[ACCOUNT] = {
      auth: { creds: { secret: Buffer.from('creds-secret-plaintext') }, keys: { session: { item: Buffer.from('signal-secret-plaintext') } } },
      events: [{ body: 'private-event-body' }],
    };
  });
  assert.equal(await store.reserveNonce('12345678-1234-4234-8234-123456789012', 1_800_000_301, 1_800_000_000), 'reserved');
  const filePath = path.join(directory, 'gateway.enc');
  const envelope = await readFile(filePath, 'utf8');
  assert.equal(envelope.includes('creds-secret-plaintext'), false);
  assert.equal(envelope.includes('signal-secret-plaintext'), false);
  assert.equal(envelope.includes('private-event-body'), false);
  assert.equal((await stat(directory)).mode & 0o777, 0o700);
  assert.equal((await stat(filePath)).mode & 0o777, 0o600);
  await store.close();

  const reopened = await new EncryptedFileStore({ directory, key }).init();
  const persisted = await reopened.read((state) => state.accounts[ACCOUNT]);
  assert.deepEqual(persisted.auth.creds.secret, Buffer.from('creds-secret-plaintext'));
  assert.deepEqual(persisted.auth.keys.session.item, Buffer.from('signal-secret-plaintext'));
  assert.equal(await reopened.reserveNonce('12345678-1234-4234-8234-123456789012', 1_800_000_301, 1_800_000_000), 'duplicate');
  await reopened.close();
  assert.throws(() => decodeStorageKey('not-a-key'), /32 bytes/);
});
