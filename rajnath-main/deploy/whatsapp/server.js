// WhatsApp Web sidecar for Admin › WhatsApp automation (QR-code mode).
//
// Runs Baileys (WhatsApp Web protocol, no browser) and exposes a tiny HTTP API on the internal
// Docker network only. Every request must carry the shared secret (X-Sidecar-Secret); incoming
// WhatsApp messages are forwarded to Laravel's /webhooks/whatsapp/web with the same secret.
//
//   GET  /status   → { state: open|qr|connecting|closed, qr: data-URL|null, me }
//   POST /send     { to: "9198…", text } → { id }
//   POST /logout   unlink the number (a new QR code appears)
//   POST /restart  reconnect
//
// Environment: SIDECAR_SECRET (required), WEBHOOK_URL (required), PORT (3000), AUTH_DIR (/data/auth).
import http from 'node:http';
import crypto from 'node:crypto';
import fs from 'node:fs/promises';
import pino from 'pino';
import QRCode from 'qrcode';
import makeWASocket, { Browsers, DisconnectReason, fetchLatestBaileysVersion, useMultiFileAuthState } from '@whiskeysockets/baileys';

const SECRET = process.env.SIDECAR_SECRET || '';
const WEBHOOK_URL = process.env.WEBHOOK_URL || '';
const PORT = Number(process.env.PORT || 3000);
const AUTH_DIR = process.env.AUTH_DIR || '/data/auth';
const SEND_GAP_MS = 1500; // at most one outgoing message every 1.5 s, like a person typing
const logger = pino({ level: process.env.LOG_LEVEL || 'warn' });

if (SECRET.length < 32 || !WEBHOOK_URL) {
  logger.fatal('SIDECAR_SECRET (32+ characters) and WEBHOOK_URL are required');
  process.exit(1);
}

let sock = null;
let state = 'connecting';
let qrDataUrl = null;
let me = null;
let reconnectTimer = null;
let sendChain = Promise.resolve();

function safeEqual(a, b) {
  const x = Buffer.from(String(a));
  const y = Buffer.from(String(b));
  return x.length === y.length && crypto.timingSafeEqual(x, y);
}

async function notifyLaravel(payload) {
  try {
    const res = await fetch(WEBHOOK_URL, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Sidecar-Secret': SECRET },
      body: JSON.stringify(payload),
      signal: AbortSignal.timeout(15000),
    });
    if (!res.ok) logger.warn({ status: res.status }, 'webhook rejected');
  } catch (e) {
    logger.warn({ err: e.message }, 'webhook failed');
  }
}

/** Text of a message (plain, extended, captions, button replies). */
function textOf(m) {
  const msg = m.message || {};
  const inner = msg.ephemeralMessage?.message || msg.viewOnceMessage?.message || msg;
  return inner.conversation
    || inner.extendedTextMessage?.text
    || inner.imageMessage?.caption && `[image: ${inner.imageMessage.caption}]`
    || inner.videoMessage?.caption && `[video: ${inner.videoMessage.caption}]`
    || inner.buttonsResponseMessage?.selectedDisplayText
    || inner.listResponseMessage?.title
    || (inner.imageMessage && '[image]') || (inner.audioMessage && '[voice note]') || (inner.documentMessage && '[document]')
    || (inner.locationMessage && `[location ${inner.locationMessage.degreesLatitude},${inner.locationMessage.degreesLongitude}]`)
    || '';
}

/** Phone number of the sender, also for the newer "LID" addressing. Groups, channels and status are ignored. */
function senderPhone(key) {
  const jid = key.remoteJid || '';
  if (jid.endsWith('@s.whatsapp.net')) return jid.split('@')[0].split(':')[0];
  if (jid.endsWith('@lid')) {
    const alt = key.senderPn || key.remoteJidAlt || key.participantPn || '';
    if (alt.endsWith('@s.whatsapp.net')) return alt.split('@')[0].split(':')[0];
  }
  return null;
}

async function start() {
  clearTimeout(reconnectTimer);
  state = 'connecting';
  const { state: auth, saveCreds } = await useMultiFileAuthState(AUTH_DIR);
  let version;
  try { ({ version } = await fetchLatestBaileysVersion()); } catch { version = undefined; }
  sock = makeWASocket({
    auth, version, logger, browser: Browsers.ubuntu('Astro Rajnath Jha'),
    printQRInTerminal: false, markOnlineOnConnect: false, syncFullHistory: false,
    generateHighQualityLinkPreview: false,
  });
  sock.ev.on('creds.update', saveCreds);
  sock.ev.on('connection.update', async (u) => {
    if (u.qr) {
      state = 'qr';
      qrDataUrl = await QRCode.toDataURL(u.qr, { margin: 1, width: 320 });
    }
    if (u.connection === 'open') {
      state = 'open'; qrDataUrl = null; me = sock.user?.id?.split(':')[0]?.split('@')[0] || null;
      notifyLaravel({ event: 'status', state });
    }
    if (u.connection === 'close') {
      const code = u.lastDisconnect?.error?.output?.statusCode;
      state = 'closed'; qrDataUrl = null;
      notifyLaravel({ event: 'status', state });
      if (code === DisconnectReason.loggedOut) {
        await fs.rm(AUTH_DIR, { recursive: true, force: true });
      }
      reconnectTimer = setTimeout(() => start().catch((e) => logger.error(e)), code === DisconnectReason.loggedOut ? 1000 : 5000);
    }
  });
  sock.ev.on('messages.upsert', ({ messages, type }) => {
    if (type !== 'notify') return;
    for (const m of messages) {
      if (!m.message || m.key.fromMe) continue;
      const from = senderPhone(m.key);
      const text = textOf(m).slice(0, 6000);
      if (!from || !text) continue;
      notifyLaravel({ event: 'message', from, name: (m.pushName || '').slice(0, 120), id: m.key.id, text });
    }
  });
}

function send(to, text) {
  const run = sendChain.then(async () => {
    if (state !== 'open' || !sock) throw new Error('WhatsApp is not connected');
    const digits = String(to).replace(/\D/g, '');
    if (!/^[1-9]\d{7,14}$/.test(digits)) throw new Error('Invalid number');
    const jid = `${digits}@s.whatsapp.net`;
    const [found] = await sock.onWhatsApp(jid);
    if (!found?.exists) throw new Error('This number is not on WhatsApp');
    const r = await sock.sendMessage(found.jid || jid, { text: String(text).slice(0, 4000) });
    await new Promise((res) => setTimeout(res, SEND_GAP_MS));
    return r?.key?.id || '';
  });
  sendChain = run.catch(() => {});
  return run;
}

function json(res, code, body) {
  res.writeHead(code, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' });
  res.end(JSON.stringify(body));
}

function readBody(req) {
  return new Promise((resolve, reject) => {
    let size = 0; const chunks = [];
    req.on('data', (c) => { size += c.length; if (size > 64 * 1024) { reject(new Error('too large')); req.destroy(); } else chunks.push(c); });
    req.on('end', () => { try { resolve(chunks.length ? JSON.parse(Buffer.concat(chunks).toString('utf8')) : {}); } catch { reject(new Error('bad json')); } });
    req.on('error', reject);
  });
}

http.createServer(async (req, res) => {
  if (!safeEqual(req.headers['x-sidecar-secret'] || '', SECRET)) return json(res, 401, { error: 'unauthorised' });
  try {
    if (req.method === 'GET' && req.url === '/status') return json(res, 200, { state, qr: qrDataUrl, me });
    if (req.method === 'POST' && req.url === '/send') {
      const b = await readBody(req);
      if (!b.to || !b.text) return json(res, 422, { error: 'to and text are required' });
      return json(res, 200, { id: await send(b.to, b.text) });
    }
    if (req.method === 'POST' && req.url === '/logout') {
      try { await sock?.logout(); } catch { /* already gone */ }
      await fs.rm(AUTH_DIR, { recursive: true, force: true });
      start().catch((e) => logger.error(e));
      return json(res, 200, { ok: true });
    }
    if (req.method === 'POST' && req.url === '/restart') {
      try { sock?.end(new Error('restart')); } catch { /* ignore */ }
      start().catch((e) => logger.error(e));
      return json(res, 200, { ok: true });
    }
    return json(res, 404, { error: 'not found' });
  } catch (e) {
    return json(res, 500, { error: e.message });
  }
}).listen(PORT, '0.0.0.0', () => logger.warn(`WhatsApp sidecar listening on ${PORT}`));

start().catch((e) => { logger.error(e); state = 'closed'; });
