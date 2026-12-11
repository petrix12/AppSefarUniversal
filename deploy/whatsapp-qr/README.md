# Sefar WhatsApp QR gateway

This local Node service keeps WhatsApp Web sessions and message history outside Laravel. It uses the open source Baileys package (7.2.0, MIT) and only connects after an authenticated `POST /v1/accounts/{uuid}/start`. It binds to `127.0.0.1` and does not expose CORS or a public listener.

## Runtime requirements

- Node.js 22.16 or newer.
- A private, persistent directory outside the Git worktree.
- `SEFAR_QR_SHARED_SECRET`: at least 32 random bytes, shared with the Laravel gateway client.
- `SEFAR_QR_STORAGE_KEY`: canonical base64 encoding of exactly 32 random bytes for AES-256-GCM storage encryption.
- `SEFAR_QR_DATA_DIR`: absolute private directory outside the Git worktree.
- Optional `SEFAR_QR_PORT`, default `8791`.

The service refuses an in-worktree data directory and takes an exclusive process lock on its data directory. Files are mode `0600`; the directory is mode `0700`. Do not put secrets in `.env` files under this repository. Provision secrets through the host's secret manager or a root-readable environment file.

Install and run:

```sh
cd deploy/whatsapp-qr
npm ci --ignore-scripts --omit=dev
node server.js
```

## Loopback systemd example

Install this project directory at `/opt/sefar-whatsapp-qr`, create a dedicated `sefar-whatsapp-qr` account, and provision an environment file outside the repository at `/etc/sefar-whatsapp-qr.env` with the required variables. Create `/var/lib/sefar-whatsapp-qr` owned by that account with mode `0700`.

```ini
[Unit]
Description=Sefar WhatsApp QR gateway
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
User=sefar-whatsapp-qr
Group=sefar-whatsapp-qr
WorkingDirectory=/opt/sefar-whatsapp-qr
EnvironmentFile=/etc/sefar-whatsapp-qr.env
Environment=SEFAR_QR_DATA_DIR=/var/lib/sefar-whatsapp-qr
Environment=SEFAR_QR_PORT=8791
ExecStart=/usr/bin/node /opt/sefar-whatsapp-qr/server.js
Restart=on-failure
RestartSec=5
NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=strict
ProtectHome=true
ReadWritePaths=/var/lib/sefar-whatsapp-qr

[Install]
WantedBy=multi-user.target
```

No QR code is printed to terminal or logs. A paired socket is not started automatically after a process restart. The operator must issue the authenticated `start` action explicitly. Pausing stops the socket and preserves its encrypted auth; logout asks WhatsApp to revoke a connected session, then clears local auth.

An account UUID remains bound to its first verified phone number across pause, restart and logout. Pairing another phone into that slot returns `identity_mismatch` and pauses its socket without accepting new messages. Create a new account UUID for another number. A connection without a verifiable phone number is not allowed to become sendable.

## Request authentication

Every request is HMAC-SHA256 signed over the exact bytes:

```text
METHOD + "\n" + pathIncludingQuery + "\n" + timestamp + "\n" + nonce + "\n" + rawBody
```

Headers are `X-Sefar-Timestamp` (10 digit epoch seconds), `X-Sefar-Nonce` (UUID), and `X-Sefar-Signature` (hex SHA-256). Timestamps outside ±300 seconds and reused nonces are rejected. Nonces are persisted encrypted for the replay window. The body limit is 64 KiB. All HTTP replies use `Cache-Control: no-store, private`.

The host Laravel application should keep its own HMAC client secret in its configured secret store. Never reuse the storage encryption key as the HMAC secret.

## API

All paths are under `/v1/accounts/{uuid}`. `start`, `pause`, `logout`, and `messages` use POST with JSON; `start`, `pause`, and `logout` require `{}`. Account UUIDs identify isolated WhatsApp sessions.

| Request | Behavior |
| --- | --- |
| `POST /start` | Explicitly create or resume one account; returns `connecting`, `qr`, or `connected` state. |
| `GET /` | Returns `{status, qr_data_url, phone}` for the authenticated caller. The QR is a PNG data URL only while pairing. |
| `POST /pause` | Ends the socket without logout, preserves auth and prevents automatic reconnection. |
| `POST /logout` | Revokes an active session and clears local auth credentials and Signal keys. |
| `GET /events?after=0&limit=50` | Returns pending persisted live direct-message events after a cursor. Sending `after` acknowledges that every event through that cursor has committed in the application database; the gateway then prunes only its local event cache through that cursor. Limits are 1–100; `after` may not exceed the gateway's monotonic cursor. |
| `POST /messages` | Sends one text to a previously received direct-message peer. Request fields: `request_id` (UUID), `remote_jid`, and `text` (max 4,000 chars). |

Event records have `cursor`, deterministic `event_id`, `remote_jid`, `phone`, `body`, `occurred_at`, `direction`, `external_message_id`, and `request_id`. A repeat of the same account/peer/direction/WhatsApp message ID retains its `event_id` even if it is emitted again after cache pruning, allowing application-side idempotency. `request_id` is a UUID for messages sent through the gateway and null for other outbound messages. A phone is returned only for a verified phone JID or Baileys' verified `remoteJidAlt` on an LID message; the service does not infer one from names or message content. Groups, status broadcasts, newsletters, and non-live history are ignored. Media is never downloaded; messages without text/caption use a media placeholder.

The application must pass only its committed cursor. An events GET acknowledges and prunes that prefix from the gateway's encrypted pending-event cache; it does not delete the application's imported history or WhatsApp messages. A cursor ahead of the gateway is rejected with 409. The gateway's 10,000-event limit applies to unacknowledged events; acknowledged prefixes free capacity while the cursor remains monotonic.

Sending is limited to a known 1:1 peer and a single text request. A durable idempotency reservation is written before sending. A repeated identical request returns the saved result; changing its payload returns 409. A request left reserved by a crash becomes `uncertain` and is never retried automatically. `sent` means the WhatsApp socket returned a message ID; it does not claim delivery or read receipt.

The encrypted store uses one AES-256-GCM envelope and atomic rename for credentials, Signal keys, replay nonces, idempotency records, known peers, and message history. When an account reaches 10,000 stored events, the socket is paused instead of silently discarding the next event. No message contents, session keys, or QR values are logged.

## Offline tests

```sh
npm test
```

The tests inject a fake socket adapter and do not contact WhatsApp or create an account session.
