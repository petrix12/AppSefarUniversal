import { randomBytes, createCipheriv, createDecipheriv } from 'node:crypto';
import { constants } from 'node:fs';
import { chmod, lstat, mkdir, open, readFile, realpath, rename, rm, stat } from 'node:fs/promises';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { BufferJSON } from 'baileys';

const EMPTY = () => ({ version: 1, accounts: {}, nonces: [] });
const here = path.dirname(fileURLToPath(import.meta.url));

export function decodeStorageKey(value) {
  if (typeof value !== 'string' || !/^[A-Za-z0-9+/]{43}=$/.test(value)) throw new Error('SEFAR_QR_STORAGE_KEY must be base64 for 32 bytes');
  const key = Buffer.from(value, 'base64');
  if (key.length !== 32 || key.toString('base64') !== value) throw new Error('SEFAR_QR_STORAGE_KEY must be base64 for 32 bytes');
  return key;
}

function serialize(value) {
  return JSON.stringify(value, BufferJSON.replacer);
}

function deserialize(value) {
  return JSON.parse(value, BufferJSON.reviver);
}

function findGitRoot(start) {
  let cursor = path.resolve(start);
  while (true) {
    try { requireStat(path.join(cursor, '.git')); return cursor; } catch {}
    const parent = path.dirname(cursor);
    if (parent === cursor) return null;
    cursor = parent;
  }
}

import { statSync as requireStat } from 'node:fs';

function within(parent, child) {
  const rel = path.relative(parent, child);
  return rel === '' || (!rel.startsWith(`..${path.sep}`) && rel !== '..' && !path.isAbsolute(rel));
}

export class EncryptedFileStore {
  #key;
  #dir;
  #file;
  #lockPath;
  #lockHandle;
  #tail = Promise.resolve();

  constructor({ directory, key }) {
    if (!path.isAbsolute(directory)) throw new Error('SEFAR_QR_DATA_DIR must be absolute');
    this.#dir = path.resolve(directory);
    this.#file = path.join(this.#dir, 'gateway.enc');
    this.#lockPath = path.join(this.#dir, 'gateway.lock');
    this.#key = Buffer.from(key);
    if (this.#key.length !== 32) throw new Error('storage key must be 32 bytes');
  }

  async init() {
    await mkdir(this.#dir, { recursive: true, mode: 0o700 });
    const canonicalDir = await realpath(this.#dir);
    const gitRoot = findGitRoot(here);
    if (gitRoot && within(await realpath(gitRoot), canonicalDir)) throw new Error('SEFAR_QR_DATA_DIR must be outside the Git worktree');
    if (within(await realpath(here), canonicalDir)) throw new Error('SEFAR_QR_DATA_DIR must be outside deploy/whatsapp-qr');
    await chmod(canonicalDir, 0o700);
    const lock = await this.#acquireLock();
    this.#lockHandle = lock;
    try {
      const info = await stat(this.#file).catch((error) => error.code === 'ENOENT' ? null : Promise.reject(error));
      if (info) {
        const linkInfo = await lstat(this.#file);
        if (!linkInfo.isFile() || linkInfo.isSymbolicLink()) throw new Error('encrypted gateway store must be a regular file');
        await chmod(this.#file, 0o600);
      }
      else await this.#save(EMPTY());
    } catch (error) {
      await this.close();
      throw error;
    }
    return this;
  }

  async #acquireLock() {
    for (let attempt = 0; attempt < 2; attempt++) {
      try {
        const handle = await open(this.#lockPath, constants.O_CREAT | constants.O_EXCL | constants.O_WRONLY, 0o600);
        await handle.writeFile(`${process.pid}\n`);
        await handle.sync();
        return handle;
      } catch (error) {
        if (error.code !== 'EEXIST') throw error;
        const pid = Number((await readFile(this.#lockPath, 'utf8').catch(() => '')).trim());
        let alive = Number.isInteger(pid) && pid > 0;
        if (alive) {
          try { process.kill(pid, 0); } catch (checkError) { alive = checkError.code === 'EPERM'; }
        }
        if (alive) throw new Error('another WhatsApp QR gateway process owns the data directory');
        await rm(this.#lockPath, { force: true });
      }
    }
    throw new Error('could not acquire gateway data lock');
  }

  async close() {
    if (this.#lockHandle) {
      await this.#lockHandle.close().catch(() => {});
      this.#lockHandle = null;
      await rm(this.#lockPath, { force: true }).catch(() => {});
    }
  }

  #exclusive(work) {
    const pending = this.#tail.then(work, work);
    this.#tail = pending.catch(() => {});
    return pending;
  }

  async read(work = (state) => state) {
    return this.#exclusive(async () => work(await this.#load()));
  }

  async mutate(work) {
    return this.#exclusive(async () => {
      const state = await this.#load();
      const result = await work(state);
      await this.#save(state);
      return result;
    });
  }

  async reserveNonce(nonce, expiresAt, nowSeconds, limit = 100_000) {
    return this.mutate((state) => {
      if (!Array.isArray(state.nonces)) state.nonces = Object.entries(state.nonces ?? {});
      state.nonces = state.nonces.filter(([, expiry]) => expiry > nowSeconds);
      if (state.nonces.some(([known]) => known === nonce)) return 'duplicate';
      if (state.nonces.length >= limit) return 'full';
      state.nonces.push([nonce, expiresAt]);
      return 'reserved';
    });
  }

  async #load() {
    const text = await readFile(this.#file, 'utf8');
    const envelope = JSON.parse(text);
    if (envelope.version !== 1 || typeof envelope.iv !== 'string' || typeof envelope.tag !== 'string' || typeof envelope.ciphertext !== 'string') {
      throw new Error('encrypted gateway store format is invalid');
    }
    const decipher = createDecipheriv('aes-256-gcm', this.#key, Buffer.from(envelope.iv, 'base64'));
    decipher.setAuthTag(Buffer.from(envelope.tag, 'base64'));
    const plaintext = Buffer.concat([decipher.update(Buffer.from(envelope.ciphertext, 'base64')), decipher.final()]);
    const state = deserialize(plaintext.toString('utf8'));
    if (state.version !== 1 || !state.accounts || !Array.isArray(state.nonces)) throw new Error('decrypted gateway store format is invalid');
    return state;
  }

  async #save(state) {
    const iv = randomBytes(12);
    const cipher = createCipheriv('aes-256-gcm', this.#key, iv);
    const ciphertext = Buffer.concat([cipher.update(serialize(state), 'utf8'), cipher.final()]);
    const envelope = JSON.stringify({ version: 1, iv: iv.toString('base64'), tag: cipher.getAuthTag().toString('base64'), ciphertext: ciphertext.toString('base64') });
    const temp = path.join(this.#dir, `.gateway-${process.pid}-${randomBytes(8).toString('hex')}.tmp`);
    let handle;
    try {
      handle = await open(temp, 'wx', 0o600);
      await handle.writeFile(envelope, 'utf8');
      await handle.sync();
      await handle.close();
      handle = null;
      await rename(temp, this.#file);
      await chmod(this.#file, 0o600);
      const dirHandle = await open(this.#dir, 'r');
      try { await dirHandle.sync(); } finally { await dirHandle.close(); }
    } catch (error) {
      await handle?.close().catch(() => {});
      await rm(temp, { force: true }).catch(() => {});
      throw error;
    }
  }
}

export function makeMemoryStore(initial = EMPTY()) {
  let state = deserialize(serialize(initial));
  let tail = Promise.resolve();
  const exclusive = (work) => {
    const pending = tail.then(work, work);
    tail = pending.catch(() => {});
    return pending;
  };
  return {
    async init() { return this; },
    async close() {},
    read(work = (value) => value) { return exclusive(() => work(deserialize(serialize(state)))); },
    mutate(work) {
      return exclusive(async () => {
        const next = deserialize(serialize(state));
        const result = await work(next);
        state = next;
        return result;
      });
    },
    reserveNonce(nonce, expiresAt, nowSeconds, limit = 100_000) {
      return this.mutate((value) => {
        if (!Array.isArray(value.nonces)) value.nonces = Object.entries(value.nonces ?? {});
        value.nonces = value.nonces.filter(([, expiry]) => expiry > nowSeconds);
        if (value.nonces.some(([known]) => known === nonce)) return 'duplicate';
        if (value.nonces.length >= limit) return 'full';
        value.nonces.push([nonce, expiresAt]);
        return 'reserved';
      });
    },
    async inspect() { return deserialize(serialize(state)); },
  };
}
