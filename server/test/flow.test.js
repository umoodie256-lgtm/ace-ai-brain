'use strict';
// End-to-end test of the server against a mock DashScope and a mock WordPress lead endpoint.
const test = require('node:test');
const assert = require('node:assert');
const http = require('http');

function listen(handler) {
  return new Promise((r) => { const s = http.createServer(handler); s.listen(0, '127.0.0.1', () => r(s)); });
}
const body = (req) => new Promise((r) => { let d = ''; req.on('data', (c) => (d += c)); req.on('end', () => r(d ? JSON.parse(d) : {})); });

test('turn -> tool call -> lead saved -> tts', async () => {
  const leads = [];
  let chatCalls = 0;
  const wp = await listen(async (req, res) => {
    const b = await body(req);
    if (req.headers['x-nia-token'] !== 'tok') { res.writeHead(403); return res.end('{}'); }
    leads.push(b); res.writeHead(200, { 'Content-Type': 'application/json' }); res.end('{"ok":true}');
  });
  const dash = await listen(async (req, res) => {
    const b = await body(req);
    const send = (o) => { res.writeHead(200, { 'Content-Type': 'application/json' }); res.end(JSON.stringify(o)); };
    if (req.url.includes('multimodal-generation') && b.input?.messages) { assert.ok(b.input.messages[0].content[0].audio.startsWith('data:audio/webm;base64,')); return send({ output: { choices: [{ message: { content: [{ text: 'yes please call me' }] } }] } }); }
    if (req.url.includes('multimodal-generation')) return send({ output: { audio: { url: `http://127.0.0.1:${dash.address().port}/a.wav` } } });
    if (req.url === '/a.wav') { res.writeHead(200, { 'Content-Type': 'audio/wav' }); return res.end(Buffer.from('RIFFfake')); }
    chatCalls += 1;
    if (chatCalls === 1) return send({ choices: [{ message: { content: '', tool_calls: [{ id: 't1', type: 'function', function: { name: 'save_lead', arguments: JSON.stringify({ name: 'Ann', phone: '416 555 0100', interest: 'Home Protection', consent: true }) } }] } }] });
    return send({ choices: [{ message: { content: '**Thanks Ann**, the team will be in touch.' } }] });
  });

  process.env.DASHSCOPE_API_KEY = 'k';
  process.env.TTS_PROVIDER = 'dashscope';
  process.env.DASHSCOPE_BASE = `http://127.0.0.1:${dash.address().port}`;
  process.env.WP_LEAD_URL = `http://127.0.0.1:${wp.address().port}/lead`;
  process.env.WP_LEAD_TOKEN = 'tok';
  process.env.ALLOWED_ORIGINS = 'https://acepromotionsgroup.com';
  const { server } = require('../src/index');
  await new Promise((r) => server.listen(0, '127.0.0.1', r));
  const base = `http://127.0.0.1:${server.address().port}`;
  const H = { 'Content-Type': 'application/json', Origin: 'https://acepromotionsgroup.com' };

  const st = await (await fetch(base + '/api/start', { method: 'POST', headers: H })).json();
  assert.ok(st.session && st.reply.includes('NIA'));

  const t = await (await fetch(base + '/api/turn', { method: 'POST', headers: H, body: JSON.stringify({ session: st.session, audio: 'AAAA', mime: 'audio/webm;codecs=opus' }) })).json();
  assert.strictEqual(t.transcript, 'yes please call me');
  assert.strictEqual(t.reply, 'Thanks Ann, the team will be in touch.');
  assert.strictEqual(t.leadSaved, true);
  assert.strictEqual(leads.length, 1);
  assert.strictEqual(leads[0].name, 'Ann');

  const a = await fetch(base + '/api/tts', { method: 'POST', headers: H, body: JSON.stringify({ text: t.reply }) });
  assert.strictEqual(a.status, 200);
  assert.strictEqual(Buffer.from(await a.arrayBuffer()).toString(), 'RIFFfake');

  const bad = await fetch(base + '/api/turn', { method: 'POST', headers: { ...H, Origin: 'https://evil.example' }, body: '{}' });
  assert.strictEqual(bad.status, 403);

  server.close(); wp.close(); dash.close();
});
