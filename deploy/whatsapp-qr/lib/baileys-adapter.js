import makeWASocket, {
  Browsers,
  DisconnectReason,
  isJidBroadcast,
  isJidGroup,
  isJidNewsletter,
  isJidStatusBroadcast,
  jidDecode,
  normalizeMessageContent,
} from 'baileys';
import pino from 'pino';

const logger = pino({ level: 'silent' });

function digitsForJid(jid) {
  if (typeof jid !== 'string' || !jid.endsWith('@s.whatsapp.net')) return null;
  const user = jidDecode(jid)?.user?.split(':', 1)[0];
  return user && /^\d{5,20}$/.test(user) ? user : null;
}

function normalizedBody(message) {
  const content = normalizeMessageContent(message.message ?? {});
  const text = content?.conversation
    ?? content?.extendedTextMessage?.text
    ?? content?.imageMessage?.caption
    ?? content?.videoMessage?.caption
    ?? content?.documentMessage?.caption
    ?? content?.documentWithCaptionMessage?.message?.documentMessage?.caption;
  if (typeof text === 'string' && text.trim()) {
    const characters = Array.from(text);
    if (characters.length <= 20_000) return text;
    return `${characters.slice(0, 19_940).join('')}\n[Contenido recortado al límite de 20000 caracteres]`;
  }
  const media = [
    ['imageMessage', 'imagen'], ['videoMessage', 'video'], ['audioMessage', 'audio'],
    ['documentMessage', 'documento'], ['stickerMessage', 'sticker'],
  ].find(([key]) => content?.[key]);
  return media ? `[Contenido multimedia: ${media[1]}]` : '[Contenido multimedia o mensaje sin texto]';
}

function isDirectJid(jid) {
  if (typeof jid !== 'string' || jid.length > 100 || isJidGroup(jid) || isJidBroadcast(jid)
    || isJidNewsletter(jid) || isJidStatusBroadcast(jid)) return false;
  const decoded = jidDecode(jid);
  return Boolean(decoded?.user && ['s.whatsapp.net', 'lid'].includes(decoded.server));
}

function phoneForPeer(remoteJid, remoteJidAlt) {
  return digitsForJid(remoteJid) ?? digitsForJid(remoteJidAlt);
}

function phoneForAccount(jid) {
  return digitsForJid(jid);
}

export class BaileysAdapter {
  async start(_accountId, auth, handlers) {
    const socket = makeWASocket({
      auth: auth.state,
      logger,
      browser: Browsers.ubuntu('Chrome'),
      printQRInTerminal: false,
      markOnlineOnConnect: false,
      syncFullHistory: false,
      shouldSyncHistoryMessage: () => false,
      autoConnect: false,
      reconnect: false,
    });

    socket.ev.on('creds.update', (update) => {
      void handlers.onCreds(update).catch(() => {});
    });
    socket.ev.on('connection.update', (update) => {
      if (update.qr) void handlers.onQR(update.qr).catch(() => {});
      if (update.connection === 'open') void handlers.onConnected(phoneForAccount(socket.user?.id)).catch(() => {});
      if (update.connection === 'close') {
        const code = update.lastDisconnect?.error?.output?.statusCode;
        void handlers.onClosed(code === DisconnectReason.loggedOut).catch(() => {});
      }
    });
    socket.ev.on('messages.upsert', ({ type, messages }) => {
      if (type !== 'notify') return;
      for (const message of messages ?? []) {
        const remoteJid = message?.key?.remoteJid;
        if (!isDirectJid(remoteJid)) continue;
        const remoteJidAlt = message?.key?.remoteJidAlt;
        const timestamp = Number(message.messageTimestamp);
        const occurredAt = Number.isFinite(timestamp) && timestamp > 0
          ? new Date(timestamp * 1000).toISOString()
          : new Date().toISOString();
        void handlers.onMessage({
          remote_jid: remoteJid,
          phone: phoneForPeer(remoteJid, remoteJidAlt),
          external_message_id: String(message?.key?.id ?? ''),
          body: normalizedBody(message),
          occurred_at: occurredAt,
          direction: message?.key?.fromMe ? 'out' : 'in',
        }).catch(() => {});
      }
    });

    // Starting is explicit. This socket never reconnects itself after a close.
    void socket.connect().catch(() => {});
    return {
      sendMessage: (remoteJid, content) => socket.sendMessage(remoteJid, content),
      stop: () => socket.end(new Error('gateway paused')),
      logout: () => socket.logout(),
    };
  }
}

export { isDirectJid, normalizedBody, phoneForPeer };
