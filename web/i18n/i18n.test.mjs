// node --test web/i18n/i18n.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import './i18n.js';
const I = globalThis.SiteI18n;

test('what a browser declares picks the language', () => {
  const want = { 'pt-BR': 'pt', 'de-AT': 'de', 'zh-CN': 'zh-Hans', 'zh-Hans-CN': 'zh-Hans', 'zh-TW': null, 'en-GB': 'en', 'sv-SE': null, 'he-IL': 'he', iw: 'he', 'ar-EG': 'ar' };
  for (const [tag, code] of Object.entries(want)) assert.equal(I.matchTag(tag), code, tag);
  assert.equal(I.detect('', null, ['sv-SE', 'de-DE', 'en']), 'de');
  assert.equal(I.detect('', null, ['sv-SE']), 'en');
  assert.equal(I.detect('', 'ja', ['de-DE']), 'ja');
  assert.equal(I.detect('?lang=ko', 'ja', ['de-DE']), 'ko');
  assert.throws(() => I.detect('?lang=xx', null, []), /no translation/);
});

test('named keys: every language has a table, and a missing key throws', () => {
  const i = I.create();
  i.install('en', { 'status.to_play': '{name} to play' });
  assert.equal(i.t('status.to_play', { name: 'Black' }), 'Black to play');
  assert.throws(() => i.t('status.to_play'), /no value for \{name\}/);
  assert.throws(() => i.t('status.to_play', { name: 'x', extra: 1 }), /not in the text/);
  assert.throws(() => i.t('no.such.key'), /no string/);
});

test('English keys: English needs no table, others do', () => {
  const i = I.create({ keys: 'english' });
  assert.equal(i.t('Hello {name}', { name: 'Ann' }), 'Hello Ann');
  assert.equal(i.t('Back||the way'), 'Back');
  assert.equal(i.tn('{n} week', '{n} weeks', 1), '1 week');
  assert.equal(i.tn('{who} has {n} week', '{who} has {n} weeks', 3, { who: 'Ann' }), 'Ann has 3 weeks');
  const thing = {};
  assert.deepEqual(i.tx('Has {gold} now', { gold: thing }), ['Has ', thing, ' now']);
  i.install('pl', { '{n} weeks': { one: 'tydzień', few: '{n} tygodnie', many: '{n} tygodni', other: '{n} tygodnia' } });
  assert.deepEqual([1, 3, 5].map((n) => i.tn('{n} week', '{n} weeks', n)), ['tydzień', '3 tygodnie', '5 tygodni']);
  assert.throws(() => i.t('Hello {name}', { name: 'Ann' }), /no string/);
});

test('a table is checked against the English', () => {
  const en = { 'Hi {name}': 'Hi {name}', '<b>A</b>': '<b>A</b>', '{n} weeks': { one: '{n} week', other: '{n} weeks' } };
  assert.deepEqual(I.problems('de', { 'Hi {name}': 'Hallo {name}', '<b>A</b>': '<b>B</b>', '{n} weeks': { one: 'eine Woche', other: '{n} Wochen' } }, en), []);
  const bad = I.problems('de', { 'Hi {name}': 'Hallo', '<b>A</b>': '<i>B</i>', '{n} weeks': { other: '{n} Wochen' }, old: 'alt' }, en);
  assert.equal(bad.length, 4);
  assert.deepEqual(I.problems('ja', {}, { a: 'a' }), ['ja: missing a']);
});

test('right to left, a value keeps its own direction', () => {
  const i = I.create({ keys: 'english' });
  i.install('he', { 'AC {ac}': 'AC {ac}' });
  assert.equal(i.t('AC {ac}', { ac: -2 }), 'AC \u2068-2\u2069');
});
