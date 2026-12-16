'use strict';
const http = require('http');
const crypto = require('crypto');
const path = require('path');
const { loadBrain, stripMarkdown, clipForTts, trimHistory, validateLead, makeLimiter, baseMime } = require('./lib');

const env = process.env;
const PORT = Number(env.PORT || 8787);
// US (Virginia) region. A workspace host such as https://<WorkspaceId>.us-east-1.maas.aliyuncs.com also works.
const DASH_BASE = (env.DASHSCOPE_BASE || 'https://dashscope-us.aliyuncs.com').replace(/\/$/, '');
const API_KEY = env.DASHSCOPE_API_KEY || '';
const CHAT_MODEL = env.CHAT_MODEL || 'qwen-plus';
const ASR_MODEL = env.ASR_MODEL || 'qwen3-asr-flash';
// TTS_PROVIDER: dashscope (Qwen TTS, not documented for the US region), deepgram (Aura), or none (browser voice).
const TTS_PROVIDER = (env.TTS_PROVIDER || 'none').toLowerCase();
const TTS_MODEL = env.TTS_MODEL || 'qwen3-tts-flash';
const TTS_VOICE = env.TTS_VOICE || 'Cherry';
const DEEPGRAM_KEY = env.DEEPGRAM_API_KEY || '';
const DEEPGRAM_MODEL = env.DEEPGRAM_TTS_MODEL || 'aura-2-thalia-en';
const ALLOWED = (env.ALLOWED_ORIGINS || 'https://acepromotionsgroup.com,https://www.acepromotionsgroup.com').split(',').map((s) => s.trim()).filter(Boolean);
const LEAD_URL = env.WP_LEAD_URL || 'https://acepromotionsgroup.com/wp-json/nia/v1/lead';
const LEAD_TOKEN = env.WP_LEAD_TOKEN || '';
const BRAIN_DIR = env.BRAIN_DIR || path.join(__dirname, '..', '..', 'brain');
const MAX_BODY = 6 * 1024 * 1024; // ~ 60s of compressed audio
const SESSION_TTL = 30 * 60 * 1000;

const SYSTEM = loadBrain(BRAIN_DIR);
const sessions = new Map(); // id -> {msgs, last, leadSaved}
const limitTurn = makeLimiter(Number(env.RATE_TURNS_PER_MIN || 20), 60 * 1000);
const limitTts = makeLimiter(Number(env.RATE_TTS_PER_MIN || 30), 60 * 1000);

const TOOLS = [{
  type: 'function',
  function: {
    name: 'save_lead',
    description: 'Save the visitor\'s contact details so the Ace team can follow up. Call only after the visitor has clearly said yes to sharing their details.',
    parameters: {
      type: 'object',
      properties: {
        name: { type: 'string' },
        phone: { type: 'string', description: 'Best phone number' },
        email: { type: 'string', description: 'Optional' },
        interest: { type: 'string', description: 'What they are interested in' },
        notes: { type: 'string', description: 'Short note, optional' },
        consent: { type: 'boolean', description: 'true only if the visitor agreed to be contacted' },
      },
      required: ['name', 'phone', 'interest', 'consent'],
    },
  },
}];

function log(...a) { console.log(new Date().toISOString(), ...a); }

function corsHeaders(req) {
  const o = req.headers.origin;
  const h = { 'Vary': 'Origin' };
  if (o && (ALLOWED.includes('*') || ALLOWED.includes(o))) {
    h['Access-Control-Allow-Origin'] = o;
    h['Access-Control-Allow-Methods'] = 'POST, GET, OPTIONS';
    h['Access-Control-Allow-Headers'] = 'Content-Type';
    h['Access-Control-Max-Age'] = '600';
  }
  return h;
}

function send(req, res, code, body, extra = {}) {
  const isBuf = Buffer.isBuffer(body);
  res.writeHead(code, { 'Content-Type': isBuf ? 'application/octet-stream' : 'application/json', 'Cache-Control': 'no-store', ...corsHeaders(req), ...extra });
  res.end(isBuf ? body : JSON.stringify(body));
}

function readJson(req) {
  return new Promise((resolve, reject) => {
    let size = 0; const chunks = [];
    req.on('data', (c) => { size += c.length; if (size > MAX_BODY) { reject(Object.assign(new Error('Too large'), { code: 413 })); req.destroy(); } else chunks.push(c); });
    req.on('end', () => { try { resolve(JSON.parse(Buffer.concat(chunks).toString('utf8') || '{}')); } catch { reject(Object.assign(new Error('Bad JSON'), { code: 400 })); } });
    req.on('error', reject);
  });
}

async function dash(pathname, body) {
  const r = await fetch(DASH_BASE + pathname, {
    method: 'POST',
    headers: { 'Authorization': `Bearer ${API_KEY}`, 'Content-Type': 'application/json' },
    body: JSON.stringify(body),
    signal: AbortSignal.timeout(30000),
  });
  const text = await r.text();
  let j; try { j = JSON.parse(text); } catch { j = { raw: text }; }
  if (!r.ok) throw new Error(`DashScope ${r.status}: ${(j.message || j.error?.message || text).toString().slice(0, 200)}`);
  return j;
}

// The US region has no OpenAI-compatible mode for ASR, so use the native DashScope API.
async function transcribe(b64, mime) {
  const j = await dash('/api/v1/services/aigc/multimodal-generation/generation', {
    model: ASR_MODEL,
    input: { messages: [{ role: 'user', content: [{ audio: `data:${baseMime(mime)};base64,${b64}` }] }] },
    parameters: { asr_options: { enable_itn: false } },
  });
  const c = j.output?.choices?.[0]?.message?.content;
  const text = Array.isArray(c) ? c.map((p) => p.text || '').join(' ') : String(c || '');
  return text.trim();
}

async function synthesize(text) {
  if (TTS_PROVIDER === 'dashscope') {
    const j = await dash('/api/v1/services/aigc/multimodal-generation/generation', { model: TTS_MODEL, input: { text, voice: TTS_VOICE, language_type: 'English' } });
    const audioUrl = j.output?.audio?.url;
    if (!audioUrl) throw new Error('No audio returned');
    const a = await fetch(audioUrl, { signal: AbortSignal.timeout(20000) });
    if (!a.ok) throw new Error('Audio fetch failed');
    return { buf: Buffer.from(await a.arrayBuffer()), type: a.headers.get('content-type') || 'audio/wav' };
  }
  if (TTS_PROVIDER === 'deepgram') {
    if (!DEEPGRAM_KEY) throw new Error('Deepgram key missing');
    const a = await fetch(`https://api.deepgram.com/v1/speak?model=${encodeURIComponent(DEEPGRAM_MODEL)}&encoding=mp3`, {
      method: 'POST', headers: { Authorization: `Token ${DEEPGRAM_KEY}`, 'Content-Type': 'application/json' }, body: JSON.stringify({ text }), signal: AbortSignal.timeout(20000),
    });
    if (!a.ok) throw new Error(`Deepgram ${a.status}`);
    return { buf: Buffer.from(await a.arrayBuffer()), type: 'audio/mpeg' };
  }
  return null;
}

async function saveLead(raw, session) {
  const v = validateLead(raw);
  if (!v.ok) return { ok: false, error: v.error };
  if (session.leadSaved >= 2) return { ok: false, error: 'Details already saved.' };
  if (!LEAD_TOKEN) return { ok: false, error: 'Lead saving is not configured.' };
  try {
    const r = await fetch(LEAD_URL, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-NIA-Token': LEAD_TOKEN },
      body: JSON.stringify({ ...v.lead, session: session.id }),
      signal: AbortSignal.timeout(15000),
    });
    if (!r.ok) { log('lead post failed', r.status); return { ok: false, error: 'Could not save right now.' }; }
    session.leadSaved += 1;
    return { ok: true };
  } catch (e) { log('lead post error', e.message); return { ok: false, error: 'Could not save right now.' }; }
}

async function reply(session, userText) {
  session.msgs.push({ role: 'user', content: userText });
  session.msgs = trimHistory(session.msgs);
  let leadSaved = false;
  for (let i = 0; i < 4; i++) {
    const j = await dash('/compatible-mode/v1/chat/completions', {
      model: CHAT_MODEL,
      messages: [{ role: 'system', content: SYSTEM }, ...session.msgs],
      tools: TOOLS,
      temperature: 0.4,
      max_tokens: 260,
    });
    const m = j.choices?.[0]?.message;
    if (!m) throw new Error('Empty model reply');
    session.msgs.push({ role: 'assistant', content: m.content || '', ...(m.tool_calls ? { tool_calls: m.tool_calls } : {}) });
    if (!m.tool_calls || !m.tool_calls.length) return { text: stripMarkdown(m.content), leadSaved };
    for (const tc of m.tool_calls) {
      let out = { ok: false, error: 'Unknown tool' };
      if (tc.function?.name === 'save_lead') {
        let args = {}; try { args = JSON.parse(tc.function.arguments || '{}'); } catch { /* ignore */ }
        out = await saveLead(args, session);
        if (out.ok) leadSaved = true;
      }
      session.msgs.push({ role: 'tool', tool_call_id: tc.id, content: JSON.stringify(out) });
    }
  }
  return { text: 'Sorry, I had trouble with that. Could you say it again?', leadSaved };
}

function getSession(id) {
  const now = Date.now();
  for (const [k, s] of sessions) if (now - s.last > SESSION_TTL) sessions.delete(k);
  let s = id && sessions.get(id);
  if (!s) { s = { id: crypto.randomUUID(), msgs: [], last: now, leadSaved: 0 }; sessions.set(s.id, s); }
  s.last = now;
  return s;
}

const GREETING = "Hi, I'm NIA, Ace Promotions' AI assistant. How can I help you today?";

const server = http.createServer(async (req, res) => {
  const url = new URL(req.url, 'http://x');
  const ip = (req.headers['x-forwarded-for'] || req.socket.remoteAddress || '').toString().split(',')[0].trim();
  try {
    if (req.method === 'OPTIONS') return send(req, res, 204, {});
    if (req.method === 'GET' && url.pathname === '/health') return send(req, res, 200, { ok: true, region: DASH_BASE, tts: TTS_PROVIDER, brainChars: SYSTEM.length, keySet: !!API_KEY, leadsConfigured: !!LEAD_TOKEN });
    if (req.headers.origin && !ALLOWED.includes('*') && !ALLOWED.includes(req.headers.origin)) return send(req, res, 403, { error: 'Origin not allowed' });

    if (req.method === 'POST' && url.pathname === '/api/start') {
      const s = getSession();
      s.msgs.push({ role: 'assistant', content: GREETING });
      return send(req, res, 200, { session: s.id, reply: GREETING });
    }

    if (req.method === 'POST' && url.pathname === '/api/turn') {
      if (!limitTurn(ip)) return send(req, res, 429, { error: 'Too many requests. Please wait a moment.' });
      if (!API_KEY) return send(req, res, 503, { error: 'Voice service not configured.' });
      const body = await readJson(req);
      const s = getSession(String(body.session || ''));
      let text = String(body.text || '').slice(0, 800).trim();
      let transcript = null;
      if (!text && body.audio) {
        transcript = (await transcribe(String(body.audio), body.mime)).slice(0, 800);
        text = transcript;
      }
      if (!text) return send(req, res, 200, { session: s.id, transcript: '', reply: "Sorry, I didn't catch that. Could you say it again?", leadSaved: false });
      const r = await reply(s, text);
      return send(req, res, 200, { session: s.id, transcript, reply: r.text, leadSaved: r.leadSaved });
    }

    if (req.method === 'POST' && url.pathname === '/api/tts') {
      if (!limitTts(ip)) return send(req, res, 429, { error: 'Too many requests.' });
      const body = await readJson(req);
      const text = clipForTts(body.text);
      if (!text) return send(req, res, 400, { error: 'No text' });
      const out = await synthesize(text);
      if (!out) return send(req, res, 501, { error: 'Server voice not configured; use browser voice.' });
      res.writeHead(200, { 'Content-Type': out.type, 'Cache-Control': 'no-store', ...corsHeaders(req) });
      return res.end(out.buf);
    }

    return send(req, res, 404, { error: 'Not found' });
  } catch (e) {
    log('error', req.method, url.pathname, e.message);
    const code = e.code === 413 || e.code === 400 ? e.code : 502;
    return send(req, res, code, { error: code === 502 ? 'The assistant is unavailable right now.' : e.message });
  }
});

if (require.main === module) {
  server.listen(PORT, () => log(`NIA voice server on :${PORT} (brain ${SYSTEM.length} chars, key ${API_KEY ? 'set' : 'MISSING'}, leads ${LEAD_TOKEN ? 'on' : 'off'})`));
}
module.exports = { server };
