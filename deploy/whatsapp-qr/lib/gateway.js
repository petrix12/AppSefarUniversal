import { createHmac, timingSafeEqual, randomUUID, createHash } from 'node:crypto';
import { createServer } from 'node:http';
import { initAuthCreds, BufferJSON, proto } from 'baileys';
import { BaileysAdapter } from './baileys-adapter.js';

export const MAX_BODY_BYTES = 64 * 1024;
export const MAX_EVENTS_PER_ACCOUNT = 10_000;
const ACCOUNT_UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
const REQUEST_UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
const JID = /^[^@\s]{1,80}@(s\.whatsapp\.net|lid)$/;

class HttpError extends Error {
  constructor(status, message) { super(message); this.status = status; }
}

const clone = (value) => JSON.parse(JSON.stringify(value, BufferJSON.replacer), BufferJSON.reviver);
const emptyAccount = () => ({
  status: 'disconnected', paused: false, qr_data_url: null, phone: null, bound_phone: null,
  auth: { creds: null, keys: {} }, events: [], next_cursor: 0, peers: {}, sends: {}, provider_requests: {},
});
const ensureAccount = (state, id) => (state.accounts[id] ??= emptyAccount());
const accountPath = (id, suffix = '') => `/v1/accounts/${id}${suffix}`;

function hmacFor(secret, method, pathAndQuery, timestamp, nonce, rawBody) {
  const signed = Buffer.concat([
    Buffer.from(`${method}\n${pathAndQuery}\n${timestamp}\n${nonce}\n`, 'utf8'), rawBody,
  ]);
  return createHmac('sha256', secret).update(signed).digest();
}

function bodyObject(raw) {
  if (!raw.length) return {};
  let body;
  try { body = JSON.parse(raw.toString('utf8')); } catch { throw new HttpError(400, 'invalid_json'); }
  if (!body || Array.isArray(body) || typeof body !== 'object') throw new HttpError(400, 'object_required');
  return body;
}

async function readBody(request) {
  const contentLength = request.headers['content-length'];
  if (contentLength && (!/^\d+$/.test(contentLength) || Number(contentLength) > MAX_BODY_BYTES)) {
    request.resume();
    throw new HttpError(413, 'body_too_large');
  }
  const parts = [];
  let length = 0;
  for await (const part of request) {
    length += part.length;
    if (length > MAX_BODY_BYTES) {
      request.resume();
      throw new HttpError(413, 'body_too_large');
    }
    parts.push(part);
  }
  return Buffer.concat(parts, length);
}

function validateConfig(config) {
  if (typeof config.sharedSecret !== 'string' || Buffer.byteLength(config.sharedSecret) < 32) {
    throw new Error('SEFAR_QR_SHARED_SECRET must contain at least 32 bytes');
  }
  if (!Number.isInteger(config.port) || config.port < 0 || config.port > 65535) throw new Error('invalid gateway port');
  if (!Number.isInteger(config.maxEvents) || config.maxEvents < 1 || config.maxEvents > MAX_EVENTS_PER_ACCOUNT) throw new Error('invalid event limit');
  return config;
}

function exactFields(body, fields) {
  if (Object.keys(body).some((field) => !fields.includes(field))) throw new HttpError(400, 'unexpected_field');
  if (fields.some((field) => !Object.hasOwn(body, field))) throw new HttpError(400, 'missing_field');
}

function newAuthState(accountId, store) {
  return store.read((state) => {
    const account = state.accounts[accountId];
    const creds = account?.auth?.creds ? clone(account.auth.creds) : initAuthCreds();
    const keys = {
      async get(type, ids) {
        return store.read((latest) => {
          const bucket = latest.accounts[accountId]?.auth?.keys?.[type] ?? {};
          const result = {};
          for (const id of ids) {
            if (!Object.hasOwn(bucket, id)) continue;
            const value = clone(bucket[id]);
            result[id] = type === 'app-state-sync-key' && value
              ? proto.Message.AppStateSyncKeyData.fromObject(value)
              : value;
          }
          return result;
        });
      },
      async *list(type) {
        const values = await store.read((latest) => clone(latest.accounts[accountId]?.auth?.keys?.[type] ?? {}));
        for (const [id, raw] of Object.entries(values)) {
          const value = type === 'app-state-sync-key' && raw
            ? proto.Message.AppStateSyncKeyData.fromObject(raw)
            : raw;
          yield [id, value];
        }
      },
      async *listIds(type) {
        const ids = await store.read((latest) => Object.keys(latest.accounts[accountId]?.auth?.keys?.[type] ?? {}));
        for (const id of ids) yield id;
      },
      async set(data) {
        await store.mutate((latest) => {
          const target = ensureAccount(latest, accountId).auth.keys;
          for (const [type, values] of Object.entries(data)) {
            target[type] ??= {};
            for (const [id, value] of Object.entries(values ?? {})) {
              if (value === null) delete target[type][id];
              else target[type][id] = clone(value);
            }
            if (!Object.keys(target[type]).length) delete target[type];
          }
        });
      },
      async clear() {
        await store.mutate((latest) => { ensureAccount(latest, accountId).auth.keys = {}; });
      },
    };
    return { state: { creds, keys }, creds };
  });
}

function contactPhone(event) {
  if (typeof event.phone !== 'string') return null;
  const phone = event.phone.replace(/\D/g, '');
  return /^\d{5,20}$/.test(phone) ? phone : null;
}

export function createGateway({
  config: providedConfig,
  store,
  adapter = new BaileysAdapter(),
  qrEncoder = async (qr) => (await import('qrcode')).toDataURL(qr, { errorCorrectionLevel: 'M', margin: 2, width: 320 }),
  clock = () => Date.now(),
  logger = null,
}) {
  void logger; // Request, protocol, and QR payloads are intentionally never logged.
  const config = validateConfig({ port: 8791, maxEvents: MAX_EVENTS_PER_ACCOUNT, ...providedConfig });
  const sockets = new Map();
  const generations = new Map();
  const accountTails = new Map();

  const queueAccount = (id, work) => {
    const previous = accountTails.get(id) ?? Promise.resolve();
    const pending = previous.then(work, work);
    accountTails.set(id, pending.catch(() => {}));
    return pending;
  };

  const saveAccount = (id, update) => store.mutate((state) => update(ensureAccount(state, id)));
  const accountSnapshot = (id) => store.read((state) => state.accounts[id] ? clone(state.accounts[id]) : null);

  async function startAccount(id) {
    return queueAccount(id, async () => {
      const current = await accountSnapshot(id);
      const active = sockets.get(id);
      if (active && current && !current.paused && ['connecting', 'qr', 'connected'].includes(current.status)) {
        return current;
      }

      const generation = (generations.get(id) ?? 0) + 1;
      generations.set(id, generation);
      if (active) {
        try { await active.stop(); } catch { throw new HttpError(503, 'account_stop_failed'); }
      }
      sockets.delete(id);
      await saveAccount(id, (account) => {
        const wasLoggedOut = account.status === 'logged_out';
        account.paused = false;
        account.status = 'connecting';
        account.qr_data_url = null;
        account.phone = null;
        if (wasLoggedOut || current?.status === 'logged_out') account.auth = { creds: null, keys: {} };
      });
      const auth = await newAuthState(id, store);
      await saveAccount(id, (account) => { account.auth.creds = clone(auth.creds); });

      const activeGeneration = () => generations.get(id) === generation;
      const callback = (work) => queueAccount(id, async () => {
        if (!activeGeneration()) return;
        const account = await accountSnapshot(id);
        if (!account || account.paused) return;
        return work(account);
      });
      try {
        const socket = await adapter.start(id, auth, {
          onQR: async (qr) => callback(async () => {
            const dataUrl = await qrEncoder(qr);
            await saveAccount(id, (account) => { account.status = 'qr'; account.qr_data_url = dataUrl; account.phone = null; });
          }),
          onConnected: async (phone) => callback(async (previous) => {
            const verified=contactPhone({phone});
            if (!verified || (previous.bound_phone && previous.bound_phone!==verified)) {
              generations.set(id,generation+1);
              const runtime=sockets.get(id); sockets.delete(id);
              await saveAccount(id,account=>{
                account.paused=true; account.status='identity_mismatch'; account.qr_data_url=null; account.phone=null;
              });
              await runtime?.stop().catch(()=>{});
              return;
            }
            await saveAccount(id, (account) => {
              account.bound_phone ??= verified;
              account.status = 'connected'; account.qr_data_url = null; account.phone = verified;
            });
          }),
          onClosed: async (loggedOut) => callback(async () => {
            await saveAccount(id, (account) => {
              account.status = loggedOut ? 'logged_out' : 'disconnected';
              account.paused = loggedOut;
              account.qr_data_url = null;
              account.phone = null;
              if (loggedOut) account.auth = { creds: null, keys: {} };
            });
            sockets.delete(id);
          }),
          onCreds: async (update) => callback(async () => {
            await saveAccount(id, (account) => { account.auth.creds = { ...account.auth.creds, ...clone(update) }; });
          }),
          onMessage: async (event) => callback(async () => {
            try { await thisRecordEvent(id, event); }
            catch {
              generations.set(id, generation + 1);
              const runtime = sockets.get(id);
              sockets.delete(id);
              await saveAccount(id, (account) => {
                account.paused = true; account.status = 'disconnected'; account.qr_data_url = null;
              }).catch(() => {});
              await runtime?.stop().catch(() => {});
            }
          }),
        });
        sockets.set(id, socket);
      } catch {
        await saveAccount(id, (account) => { account.status = 'disconnected'; account.qr_data_url = null; }).catch(() => {});
        throw new HttpError(503, 'account_start_failed');
      }
      return accountSnapshot(id);
    });
  }

  async function thisRecordEvent(id, received) {
    if (typeof received.external_message_id !== 'string' || !received.external_message_id
      || received.external_message_id.length > 100 || typeof received.remote_jid !== 'string'
      || !JID.test(received.remote_jid) || typeof received.body !== 'string' || Array.from(received.body).length > 20_000
      || !['in', 'out'].includes(received.direction)) throw new Error('invalid live event');
    const occurred = new Date(received.occurred_at);
    if (Number.isNaN(occurred.getTime())) throw new Error('invalid event timestamp');
    const eventId = createHash('sha256').update(`${id}\0${received.remote_jid}\0${received.direction}\0${received.external_message_id}`).digest('hex');
    const normalizedBody = received.body.trim() ? received.body : '[Contenido multimedia o mensaje sin texto]';
    const normalized = {
      cursor: null, event_id: eventId, remote_jid: received.remote_jid,
      phone: contactPhone(received), body: normalizedBody, occurred_at: occurred.toISOString(),
      direction: received.direction, external_message_id: received.external_message_id,
      request_id: null,
    };
    await store.mutate((state) => {
      const account = ensureAccount(state, id);
      if (account.paused || account.status!=='connected' || !account.bound_phone) return;
      if (account.events.length >= config.maxEvents) throw new Error('event_storage_capacity');
      const duplicate = account.events.some((event) => event.external_message_id === normalized.external_message_id
        && event.remote_jid === normalized.remote_jid && event.direction === normalized.direction);
      if (duplicate) return;
      if (normalized.direction === 'out') normalized.request_id = account.provider_requests[normalized.external_message_id] ?? null;
      account.next_cursor += 1;
      normalized.cursor = account.next_cursor;
      account.events.push(normalized);
      if (normalized.direction === 'in') account.peers[normalized.remote_jid] = { phone: normalized.phone };
    });
  }

  async function pauseAccount(id) {
    return queueAccount(id, async () => {
      const generation = (generations.get(id) ?? 0) + 1;
      generations.set(id, generation);
      const socket = sockets.get(id);
      await saveAccount(id, (account) => {
        account.paused = true; account.status = 'disconnected'; account.qr_data_url = null; account.phone = null;
      });
      try { await socket?.stop(); } catch { throw new HttpError(503, 'account_pause_failed'); }
      sockets.delete(id);
      return accountSnapshot(id);
    });
  }

  async function logoutAccount(id) {
    return queueAccount(id, async () => {
      const socket = sockets.get(id);
      const current = await accountSnapshot(id);
      if (socket && current?.status === 'connected') {
        try { await socket.logout(); } catch { throw new HttpError(503, 'account_logout_failed'); }
      }
      generations.set(id, (generations.get(id) ?? 0) + 1);
      sockets.delete(id);
      await saveAccount(id, (account) => {
        account.auth = { creds: null, keys: {} };
        account.status = 'logged_out'; account.paused = true; account.qr_data_url = null; account.phone = null;
      });
      if (socket && current?.status !== 'connected') await socket.stop().catch(() => {});
      return accountSnapshot(id);
    });
  }

  async function sendMessage(id, body) {
    exactFields(body, ['request_id', 'remote_jid', 'text']);
    if (typeof body.request_id !== 'string' || !REQUEST_UUID.test(body.request_id)
      || typeof body.remote_jid !== 'string' || body.remote_jid.length > 100 || !JID.test(body.remote_jid)
      || typeof body.text !== 'string' || !body.text.trim() || Array.from(body.text).length > 4000) {
      throw new HttpError(400, 'invalid_message');
    }
    return queueAccount(id, async () => {
      const payloadHash = createHash('sha256').update(JSON.stringify({ remote_jid: body.remote_jid, text: body.text })).digest('hex');
      const account = await accountSnapshot(id);
      const runtime = sockets.get(id);
      if (!account) throw new HttpError(409, 'account_not_connected');
      const previous = account.sends[body.request_id];
      if (previous) {
        if (previous.payload_hash !== payloadHash) throw new HttpError(409, 'request_id_payload_conflict');
        if (previous.status === 'reserved') {
          await saveAccount(id, (state) => { state.sends[body.request_id].status = 'uncertain'; });
          return { id: body.request_id, status: 'uncertain' };
        }
        return { id: previous.id, status: previous.status };
      }
      if (account.paused || account.status !== 'connected' || !runtime?.sendMessage) throw new HttpError(409, 'account_not_connected');
      if (!Object.hasOwn(account.peers, body.remote_jid)) throw new HttpError(422, 'unknown_peer');

      await saveAccount(id, (state) => {
        state.sends[body.request_id] = { id: body.request_id, status: 'reserved', payload_hash: payloadHash };
      });
      let result;
      try { result = await runtime.sendMessage(body.remote_jid, { text: body.text }); }
      catch {
        await saveAccount(id, (state) => { state.sends[body.request_id].status = 'uncertain'; }).catch(() => {});
        return { id: body.request_id, status: 'uncertain' };
      }
      const waMessageId = result?.key?.id;
      if (typeof waMessageId !== 'string' || !waMessageId || waMessageId.length > 100) {
        await saveAccount(id, (state) => { state.sends[body.request_id].status = 'uncertain'; }).catch(() => {});
        return { id: body.request_id, status: 'uncertain' };
      }
      try {
        await saveAccount(id, (state) => {
          state.sends[body.request_id] = { id: waMessageId, status: 'sent', payload_hash: payloadHash };
          state.provider_requests[waMessageId] = body.request_id;
        });
        return { id: waMessageId, status: 'sent' };
      } catch {
        return { id: body.request_id, status: 'uncertain' };
      }
    });
  }

  async function authenticated(request, rawBody) {
    const timestamp = request.headers['x-sefar-timestamp'];
    const nonce = request.headers['x-sefar-nonce'];
    const signature = request.headers['x-sefar-signature'];
    if (typeof timestamp !== 'string' || !/^\d{10}$/.test(timestamp)
      || typeof nonce !== 'string' || !REQUEST_UUID.test(nonce)
      || typeof signature !== 'string' || !/^[a-f0-9]{64}$/i.test(signature)) {
      throw new HttpError(401, 'invalid_auth_headers');
    }
    const nowSeconds = Math.floor(clock() / 1000);
    if (Math.abs(nowSeconds - Number(timestamp)) > 300) throw new HttpError(401, 'expired_request');
    const expected = hmacFor(config.sharedSecret, request.method, request.url, timestamp, nonce, rawBody);
    const actual = Buffer.from(signature, 'hex');
    if (actual.length !== expected.length || !timingSafeEqual(actual, expected)) throw new HttpError(401, 'invalid_signature');
    const expiresAt = Math.max(nowSeconds, Number(timestamp)) + 301;
    const reserved = await store.reserveNonce(nonce, expiresAt, nowSeconds, config.maxNonces ?? 100_000);
    if (reserved === 'duplicate') throw new HttpError(409, 'replayed_request');
    if (reserved === 'full') throw new HttpError(503, 'nonce_capacity');
  }

  async function route(request, response) {
    try {
      const rawBody = await readBody(request);
      await authenticated(request, rawBody);
      const url = new URL(request.url, 'http://127.0.0.1');
      const match = /^\/v1\/accounts\/([0-9a-f-]{36})\/(start|pause|logout|messages|events)$/.exec(url.pathname);
      const statusMatch = /^\/v1\/accounts\/([0-9a-f-]{36})$/.exec(url.pathname);
      const id = (match?.[1] ?? statusMatch?.[1] ?? '').toLowerCase();
      if ((!match && !statusMatch) || !ACCOUNT_UUID.test(id)) throw new HttpError(404, 'not_found');

      let result;
      if (statusMatch) {
        if (request.method !== 'GET' || url.search) throw new HttpError(404, 'not_found');
        const account = await accountSnapshot(id);
        result = {
          status: account?.status ?? 'disconnected',
          qr_data_url: account?.status === 'qr' ? account.qr_data_url : null,
          phone: account?.status === 'connected' ? account.phone : null,
        };
      } else {
        const action = match[2];
        if (action === 'events') {
          if (request.method !== 'GET') throw new HttpError(405, 'method_not_allowed');
          const keys = [...url.searchParams.keys()];
          if (keys.some((key) => !['after', 'limit'].includes(key))
            || url.searchParams.getAll('after').length > 1 || url.searchParams.getAll('limit').length > 1) throw new HttpError(400, 'invalid_pagination');
          const afterValue = url.searchParams.get('after') ?? '0';
          const limitValue = url.searchParams.get('limit') ?? '50';
          if (!/^\d{1,15}$/.test(afterValue) || !/^\d{1,3}$/.test(limitValue)) throw new HttpError(400, 'invalid_pagination');
          const after = Number(afterValue); const limit = Number(limitValue);
          if (!Number.isSafeInteger(after) || limit < 1 || limit > 100) throw new HttpError(400, 'invalid_pagination');
          result = await store.mutate((state) => {
            const account = state.accounts[id] ?? null;
            const highest = account?.next_cursor ?? 0;
            if (after > highest) throw new HttpError(409, 'cursor_ahead_of_gateway');
            if (!account) return { events: [], next_cursor: after };
            account.events = account.events.filter((event) => event.cursor > after);
            const events = account.events.slice(0, limit);
            return { events: clone(events), next_cursor: events.length ? events.at(-1).cursor : after };
          });
        } else {
          if (request.method !== 'POST' || url.search) throw new HttpError(404, 'not_found');
          const body = bodyObject(rawBody);
          if (action === 'messages') result = await sendMessage(id, body);
          else {
            if (Object.keys(body).length) throw new HttpError(400, 'empty_object_required');
            if (action === 'start') await startAccount(id);
            if (action === 'pause') await pauseAccount(id);
            if (action === 'logout') await logoutAccount(id);
            const account = await accountSnapshot(id);
            result = {
              status: account?.status ?? 'disconnected',
              qr_data_url: account?.status === 'qr' ? account.qr_data_url : null,
              phone: account?.status === 'connected' ? account.phone : null,
            };
          }
        }
      }
      sendJson(response, 200, result);
    } catch (error) {
      sendJson(response, error instanceof HttpError ? error.status : 503,
        { error: error instanceof HttpError ? error.message : 'gateway_unavailable' });
    }
  }

  const server = createServer((request, response) => { void route(request, response); });
  server.requestTimeout = 15_000;
  server.headersTimeout = 10_000;
  server.on('clientError', (_error, socket) => socket.end('HTTP/1.1 400 Bad Request\r\nConnection: close\r\n\r\n'));

  return {
    server,
    async initialize() {
      await store.mutate((state) => {
        for (const account of Object.values(state.accounts)) {
          if (['connecting', 'qr', 'connected'].includes(account.status)) {
            account.status = 'disconnected'; account.paused = true; account.qr_data_url = null; account.phone = null;
          }
        }
      });
    },
    async listen() {
      await new Promise((resolve, reject) => {
        server.once('error', reject);
        server.listen(config.port, '127.0.0.1', () => { server.off('error', reject); resolve(); });
      });
      return server.address();
    },
    async close() {
      for (const [id, socket] of sockets) {
        generations.set(id, (generations.get(id) ?? 0) + 1);
        await socket.stop().catch(() => {});
        await saveAccount(id, (account) => {
          account.paused = true; account.status = 'disconnected'; account.qr_data_url = null; account.phone = null;
        }).catch(() => {});
      }
      sockets.clear();
      await new Promise((resolve) => server.close(() => resolve()));
      await store.close?.();
    },
    async startAccount(id) { if (!ACCOUNT_UUID.test(id)) throw new HttpError(404, 'not_found'); return startAccount(id); },
  };
}

function sendJson(response, status, payload) {
  if (response.headersSent) return;
  const body = Buffer.from(JSON.stringify(payload));
  response.writeHead(status, {
    'Content-Type': 'application/json; charset=utf-8',
    'Content-Length': body.length,
    'Cache-Control': 'no-store, private',
    'X-Content-Type-Options': 'nosniff',
    'Connection': 'close',
  });
  response.end(body);
}

export function signatureHeaders({ secret, method, pathAndQuery, body = Buffer.alloc(0), timestamp, nonce }) {
  const time = timestamp ?? String(Math.floor(Date.now() / 1000));
  const id = nonce ?? randomUUID();
  return {
    'content-type': 'application/json',
    'x-sefar-timestamp': time,
    'x-sefar-nonce': id,
    'x-sefar-signature': hmacFor(secret, method, pathAndQuery, time, id, Buffer.isBuffer(body) ? body : Buffer.from(body)).toString('hex'),
  };
}
