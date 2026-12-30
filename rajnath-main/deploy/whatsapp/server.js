// WhatsApp Web sidecar for Admin › WhatsApp automation (QR-code mode).
//
// Runs Baileys (WhatsApp Web protocol, no browser) and exposes a tiny HTTP API on the internal
// Docker network only. Every request must carry the shared secret (X-Sidecar-Secret); incoming
// WhatsApp messages are forwarded to Laravel's /webhooks/whatsapp/web with the same secret.
//
//   GET  /status   → { state: open|qr|connecting|closed, qr: data-URL|null, me }
//   POST /send     { to: "9198…", text, delay_ms?, typing? } → { id }
//                  delay_ms: wait (with "typing…" shown) before sending, like a person (bot replies use 5–8 s)
//   POST /logout   unlink the number (a new QR code appears)
//   POST /restart  reconnect
//
// Environment: SIDECAR_SECRET (required), WEBHOOK_URL (required), PORT (3000), AUTH_DIR (/data/auth),
//              WEBHOOK_CONCURRENCY (3: most chats waiting on the website at the same time).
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
const MAX_DELAY_MS = 30000;
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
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

// Health of the link to the website, shown in Admin › WhatsApp automation.
const webhook = { ok: null, status: null, at: null, error: null, received: 0, replied: 0, failed: 0 };
const FALLBACK = process.env.FALLBACK_MESSAGE || 'Namaste 🙏 Thank you for your message. Our team will reply to you shortly.';
const fallbackSentAt = new Map();

/** Posts to the website. Returns the JSON answer (for messages: the reply to send) or null on failure. */
async function notifyLaravel(payload, timeoutMs = 15000) {
  try {
    const res = await fetch(WEBHOOK_URL, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Sidecar-Secret': SECRET },
      body: JSON.stringify(payload),
      signal: AbortSignal.timeout(timeoutMs),
    });
    const text = await res.text();
    if (payload.event === 'message') Object.assign(webhook, { ok: res.ok, status: res.status, at: new Date().toISOString(), error: res.ok ? null : text.slice(0, 200) });
    if (!res.ok) { logger.warn({ status: res.status, body: text.slice(0, 200) }, 'webhook rejected'); return null; }
    try { return JSON.parse(text); } catch { return {}; }
  } catch (e) {
    if (payload.event === 'message') Object.assign(webhook, { ok: false, status: null, at: new Date().toISOString(), error: e.message });
    logger.warn({ err: e.message }, 'webhook failed');
    return null;
  }
}

// The website writes the AI reply inside the webhook request (up to ~110 s), which holds one PHP worker.
// Chats are answered one message at a time each, and at most this many chats wait on the website at
// once, so a burst of messages cannot take every PHP worker (the others keep serving the website).
const MAX_PARALLEL_REPLIES = Math.max(1, Number(process.env.WEBHOOK_CONCURRENCY || 3));
let activeReplies = 0;
const replyWaiters = [];
async function withReplySlot(fn) {
  if (activeReplies < MAX_PARALLEL_REPLIES) activeReplies++;
  else await new Promise((resolve) => replyWaiters.push(resolve)); // the slot is handed over by the finisher
  try {
    return await fn();
  } finally {
    const next = replyWaiters.shift();
    if (next) next(); else activeReplies--;
  }
}

/** One incoming message: ask the website for the reply and send it with "typing…". */
async function handleIncoming(jid, payload) {
  webhook.received++;
  const answer = await withReplySlot(() => notifyLaravel(payload, 110000));
  if (answer === null) {
    // The website did not answer: a polite holding reply (at most every 30 minutes per chat), so nobody is ignored.
    const last = fallbackSentAt.get(jid) || 0;
    if (Date.now() - last > 30 * 60000) {
      fallbackSentAt.set(jid, Date.now());
      await send(null, FALLBACK, 2000, true, jid).catch((e) => logger.warn({ err: e.message }, 'fallback failed'));
    }
    return;
  }
  if (!answer.reply) return;
  try {
    const id = await send(payload.from, answer.reply, answer.delay_ms, true, jid);
    webhook.replied++;
    await notifyLaravel({ event: 'delivered', out_id: answer.out_id, ok: true, id });
  } catch (e) {
    webhook.failed++;
    await notifyLaravel({ event: 'delivered', out_id: answer.out_id, ok: false, error: e.message });
  }
}

const inbound = new Map();
function enqueueIncoming(jid, payload) {
  const prev = inbound.get(jid) || Promise.resolve();
  const next = prev.then(() => handleIncoming(jid, payload)).catch((e) => logger.error({ err: e.message }, 'incoming failed'))
    .finally(() => { if (inbound.get(jid) === next) inbound.delete(jid); });
  inbound.set(jid, next);
}

/** Text of a message (plain, extended, captions, button replies). */
function textOf(m) {
  const msg = m.message || {};
  const inner = msg.ephemeralMessage?.message || msg.viewOnceMessage?.message || msg.viewOnceMessageV2?.message || msg;
  return inner.conversation
    || inner.extendedTextMessage?.text
    || inner.imageMessage?.caption && `[image: ${inner.imageMessage.caption}]`
    || inner.videoMessage?.caption && `[video: ${inner.videoMessage.caption}]`
    || inner.buttonsResponseMessage?.selectedDisplayText
    || inner.listResponseMessage?.title
    || inner.templateButtonReplyMessage?.selectedDisplayText
    || inner.documentMessage?.caption && `[document: ${inner.documentMessage.caption}]`
    || (inner.imageMessage && '[image]') || (inner.audioMessage && '[voice note]') || (inner.documentMessage && '[document]')
    || (inner.locationMessage && `[location ${inner.locationMessage.degreesLatitude},${inner.locationMessage.degreesLongitude}]`)
    || '';
}

/** Phone number of the sender, also for the newer "LID" addressing. Groups, channels and status are ignored. */
async function senderPhone(key) {
  const jid = key.remoteJid || '';
  if (jid.endsWith('@s.whatsapp.net')) return jid.split('@')[0].split(':')[0];
  if (jid.endsWith('@lid')) {
    // Newer WhatsApp hides the number behind a "LID"; the real number comes with the message or from the mapping.
    const alt = key.senderPn || key.remoteJidAlt || key.participantPn || key.participantAlt || '';
    if (alt.endsWith('@s.whatsapp.net')) return alt.split('@')[0].split(':')[0];
    try {
      const pn = await sock?.signalRepository?.lidMapping?.getPNForLID?.(jid);
      if (pn && String(pn).includes('@s.whatsapp.net')) return String(pn).split('@')[0].split(':')[0];
    } catch { /* mapping not known yet */ }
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
    auth, version, logger, browser: Browsers.ubuntu('Chrome'),
    printQRInTerminal: false, markOnlineOnConnect: false, syncFullHistory: false,
    generateHighQualityLinkPreview: false, connectTimeoutMs: 60000, keepAliveIntervalMs: 20000,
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
      const loggedOut = code === DisconnectReason.loggedOut || code === 401 || code === 403;
      if (loggedOut) {
        await fs.rm(AUTH_DIR, { recursive: true, force: true });   // a new QR code appears
      }
      reconnectTimer = setTimeout(() => start().catch((e) => logger.error(e)), loggedOut || code === DisconnectReason.restartRequired ? 1000 : 5000);
    }
  });
  sock.ev.on('messages.upsert', async ({ messages, type }) => {
    if (type !== 'notify') return;
    for (const m of messages) {
      const jid = m.key.remoteJid || '';
      // Only one-to-one chats: groups, channels, broadcasts and status updates are ignored.
      if (!m.message || m.key.fromMe || jid.endsWith('@g.us') || jid.endsWith('@newsletter') || jid.endsWith('@broadcast')) continue;
      const from = await senderPhone(m.key);
      const text = textOf(m).slice(0, 6000);
      if (!text) continue;
      sock.readMessages([m.key]).catch(() => {});   // blue ticks, like a person reading
      // jid: the exact chat to answer (also when the number is hidden behind a LID).
      enqueueIncoming(jid, { event: 'message', from: from || null, jid, name: (m.pushName || '').slice(0, 120), id: m.key.id, text });
    }
  });
}

// Messages to the same chat go out in order; different chats do not wait for each other's typing delay.
const chats = new Map();
let lastSendAt = 0;

function send(to, text, delayMs = 0, typing = true, chatJid = null) {
  const direct = typeof chatJid === 'string' && /^[0-9]{5,25}@(lid|s\.whatsapp\.net)$/.test(chatJid) ? chatJid : null;
  const digits = String(to || '').replace(/\D/g, '');
  const queueKey = direct || digits;
  const prev = chats.get(queueKey) || Promise.resolve();
  const run = prev.then(async () => {
    if (state !== 'open' || !sock) throw new Error('WhatsApp is not connected');
    let target = direct;
    if (!target) {
      if (!/^[1-9]\d{7,14}$/.test(digits)) throw new Error('Invalid number');
      const jid = `${digits}@s.whatsapp.net`;
      const [found] = await sock.onWhatsApp(jid);
      if (!found?.exists) throw new Error('This number is not on WhatsApp');
      target = found.jid || jid;
    }
    const wait = Math.max(0, Math.min(MAX_DELAY_MS, Number(delayMs) || 0));
    if (typing) await sock.sendPresenceUpdate('composing', target).catch(() => {});
    await sleep(wait || (typing ? 600 : 0));
    if (typing) await sock.sendPresenceUpdate('paused', target).catch(() => {});
    const gap = lastSendAt + SEND_GAP_MS - Date.now();
    if (gap > 0) await sleep(gap);
    const r = await sock.sendMessage(target, { text: String(text).slice(0, 4000) });
    lastSendAt = Date.now();
    return r?.key?.id || '';
  });
  const tail = run.catch(() => {}).finally(() => { if (chats.get(queueKey) === tail) chats.delete(queueKey); });
  chats.set(queueKey, tail);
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
    if (req.method === 'GET' && req.url === '/status') return json(res, 200, { state, qr: qrDataUrl, me, webhook });
    if (req.method === 'POST' && req.url === '/send') {
      const b = await readBody(req);
      if ((!b.to && !b.jid) || !b.text) return json(res, 422, { error: 'to (or jid) and text are required' });
      return json(res, 200, { id: await send(b.to, b.text, b.delay_ms, b.typing !== false, b.jid) });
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
process.on('unhandledRejection', (e) => logger.error({ err: e?.message || String(e) }, 'unhandledRejection'));
process.on('uncaughtException', (e) => logger.error({ err: e?.message || String(e) }, 'uncaughtException'));
