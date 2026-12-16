'use strict';
const test = require('node:test');
const assert = require('node:assert');
const path = require('path');
const { loadBrain, stripMarkdown, clipForTts, trimHistory, validateLead, makeLimiter, baseMime } = require('../src/lib');

test('brain loads persona, flow, guardrails and knowledge', () => {
  const b = loadBrain(path.join(__dirname, '..', '..', 'brain'));
  for (const s of ['NIA', 'Call flow', 'Guardrails', 'KNOWLEDGE', 'Home Protection', 'Careers']) assert.ok(b.includes(s), s);
});

test('stripMarkdown removes formatting', () => {
  assert.strictEqual(stripMarkdown('**Hi** [there](http://x.com)\n- one\n- two'), 'Hi there one two');
});

test('clipForTts stays within limit and ends on a sentence', () => {
  const s = 'This is a sentence. '.repeat(60);
  const c = clipForTts(s, 550);
  assert.ok(c.length <= 550);
  assert.ok(c.endsWith('.'));
});

test('trimHistory never starts on a tool message', () => {
  const m = [];
  for (let i = 0; i < 10; i++) m.push({ role: 'user' }, { role: 'assistant' }, { role: 'tool' });
  const t = trimHistory(m, 16);
  assert.strictEqual(t[0].role, 'user');
});

test('validateLead requires consent, name and phone', () => {
  assert.strictEqual(validateLead({ name: 'A', phone: '416 555 0100' }).ok, false);
  assert.strictEqual(validateLead({ consent: true, name: '', phone: '416 555 0100' }).ok, false);
  assert.strictEqual(validateLead({ consent: true, name: 'A', phone: 'abc' }).ok, false);
  assert.strictEqual(validateLead({ consent: true, name: 'A', phone: '416 555 0100', email: 'bad' }).ok, false);
  const ok = validateLead({ consent: true, name: ' Ann ', phone: '+1 (416) 555-0100', email: 'a@b.co', interest: 'Home Protection' });
  assert.strictEqual(ok.ok, true);
  assert.strictEqual(ok.lead.name, 'Ann');
});

test('limiter blocks after max within window', () => {
  const l = makeLimiter(2, 1000);
  assert.ok(l('a', 0)); assert.ok(l('a', 1)); assert.ok(!l('a', 2)); assert.ok(l('a', 2000));
});

test('baseMime strips codecs', () => {
  assert.strictEqual(baseMime('audio/webm;codecs=opus'), 'audio/webm');
});
