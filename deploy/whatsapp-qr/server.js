import { createGateway } from './lib/gateway.js';
import { decodeStorageKey, EncryptedFileStore } from './lib/secure-store.js';

const sharedSecret = process.env.SEFAR_QR_SHARED_SECRET;
const storageKey = decodeStorageKey(process.env.SEFAR_QR_STORAGE_KEY);
const dataDirectory = process.env.SEFAR_QR_DATA_DIR;
if (!dataDirectory) throw new Error('SEFAR_QR_DATA_DIR is required');

const store = await new EncryptedFileStore({ directory: dataDirectory, key: storageKey }).init();
const gateway = createGateway({
  config: {
    sharedSecret,
    port: process.env.SEFAR_QR_PORT ? Number(process.env.SEFAR_QR_PORT) : 8791,
  },
  store,
});

await gateway.initialize();
await gateway.listen();

let stopping = false;
const shutdown = async () => {
  if (stopping) return;
  stopping = true;
  await gateway.close();
};
process.once('SIGTERM', () => { void shutdown(); });
process.once('SIGINT', () => { void shutdown(); });

process.on('uncaughtException', async () => {
  await shutdown();
  process.exitCode = 1;
});
process.on('unhandledRejection', async () => {
  await shutdown();
  process.exitCode = 1;
});
