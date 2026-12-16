'use strict';
const fs = require('fs');
const path = require('path');

/** Load persona, call flow, guardrails and every knowledge file into one system prompt. */
function loadBrain(dir) {
  const read = (p) => fs.readFileSync(p, 'utf8').trim();
  const parts = [];
  for (const f of ['persona.md', 'call-flow.md', 'guardrails.md']) {
    parts.push(read(path.join(dir, f)));
  }
  const kdir = path.join(dir, 'knowledge');
  if (fs.existsSync(kdir)) {
    const files = fs.readdirSync(kdir).filter((f) => f.endsWith('.md')).sort();
    parts.push('# KNOWLEDGE (the only facts you may state)\n\n' + files.map((f) => read(path.join(kdir, f))).join('\n\n---\n\n'));
  }
  return parts.join('\n\n---\n\n');
}

/** Remove markdown so text is safe to speak. */
function stripMarkdown(s) {
  return String(s || '')
    .replace(/```[\s\S]*?```/g, ' ')
    .replace(/!\[[^\]]*\]\([^)]*\)/g, ' ')
    .replace(/\[([^\]]+)\]\([^)]*\)/g, '$1')
    .replace(/[*_`#>~]+/g, '')
    .replace(/^\s*[-•]\s+/gm, '')
    .replace(/\s+/g, ' ')
    .trim();
}

/** Cut to at most max characters, preferring a sentence end. */
function clipForTts(s, max = 550) {
  const t = stripMarkdown(s);
  if (t.length <= max) return t;
  const cut = t.slice(0, max);
  const end = Math.max(cut.lastIndexOf('. '), cut.lastIndexOf('? '), cut.lastIndexOf('! '));
  return (end > 200 ? cut.slice(0, end + 1) : cut).trim();
}

/** Keep the system prompt plus the last n messages, never starting on a tool reply. */
function trimHistory(msgs, n = 16) {
  if (msgs.length <= n) return msgs;
  let tail = msgs.slice(-n);
  while (tail.length && tail[0].role !== 'user') tail = tail.slice(1);
  return tail;
}

const PHONE_RE = /^[+()\-.\s\d]{7,20}$/;
const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/;

/** Validate and clean lead data from the model. Returns {ok, lead|error}. */
function validateLead(a) {
  const clean = (v, max) => String(v == null ? '' : v).replace(/[\u0000-\u001f]/g, ' ').trim().slice(0, max);
  if (a.consent !== true) return { ok: false, error: 'Consent not given. Ask the visitor first.' };
  const lead = {
    name: clean(a.name, 80),
    phone: clean(a.phone, 20),
    email: clean(a.email, 120),
    interest: clean(a.interest, 200),
    notes: clean(a.notes, 400),
  };
  if (!lead.name) return { ok: false, error: 'Name is required.' };
  if (!PHONE_RE.test(lead.phone) || lead.phone.replace(/\D/g, '').length < 7) return { ok: false, error: 'A valid phone number is required.' };
  if (lead.email && !EMAIL_RE.test(lead.email)) return { ok: false, error: 'Email looks invalid; ask again or leave it blank.' };
  return { ok: true, lead };
}

/** Simple fixed-window rate limiter keyed by string. */
function makeLimiter(max, windowMs) {
  const hits = new Map();
  return (key, now = Date.now()) => {
    const h = hits.get(key);
    if (!h || now - h.start > windowMs) { hits.set(key, { start: now, n: 1 }); return true; }
    h.n += 1;
    return h.n <= max;
  };
}

/** Strip codec parameters: "audio/webm;codecs=opus" -> "audio/webm". */
function baseMime(m) {
  return String(m || 'audio/webm').split(';')[0].trim().toLowerCase();
}

module.exports = { loadBrain, stripMarkdown, clipForTts, trimHistory, validateLead, makeLimiter, baseMime };
