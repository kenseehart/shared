/**
 * A page in the reader's own language, the same way on every site of Ken's.
 * Grown from yknotlabs.com's y/i18n.js: the same languages, the same way of
 * choosing one, the same globe, the same {placeholders} and data-i18n marks.
 *
 * THE LANGUAGE is, in order: ?lang=xx in the address, the choice kept from the
 * globe, then the first of the browser's declared languages that has a table
 * (pt-BR -> pt), else the source language, English.
 *
 * TEXT is looked up by key in one flat JSON table per language. Two ways to key:
 *   keys "named"    'y.board' -> every language has a table, English too (y).
 *   keys "english"  the English text is the key, so English needs no table and
 *                   a changed sentence can never keep an old translation.
 * A text with no translation is never passed over in silence: with named keys
 * t() throws; with English keys the English is shown and a bar on the page names it.
 *
 * COUNTS: tn(one, many, n) picks the form for n. A table holds such a text (its
 * key is `many`) as { one, few, ... }, the forms Intl.PluralRules has for it.
 *
 * MARKUP: data-i18n sets the text, data-i18n-html the inner HTML, and
 * data-i18n-title / -aria-label / -placeholder / -content those attributes. The value is
 * the key; with English keys leave it empty, and the element's own English is the key.
 *
 * AS A CLASSIC SCRIPT IN <head> it starts by itself:
 *   <script src="i18n.js?v=3" data-tables="i18n/" data-store="y:lang" data-keys="named"></script>
 * and is then `siteI18n`; `await siteI18n.ready` before writing text. Tables are fetched
 * with the script's own ?v=, so give it a new one with every change to a table.
 * In node, SiteI18n.create({...}) and install(code, table).
 */
(function (global) {
  'use strict';

  /** Every language, as { code: its own name }, in the order the globe lists them. */
  const LANGUAGES = {
    en: 'English', es: 'Español', fr: 'Français', de: 'Deutsch', it: 'Italiano', pt: 'Português', nl: 'Nederlands',
    pl: 'Polski', ru: 'Русский', uk: 'Українська', tr: 'Türkçe', id: 'Bahasa Indonesia', ja: '日本語', ko: '한국어',
    'zh-Hans': '简体中文', ar: 'العربية', he: 'עברית',
  };
  const RTL = new Set(['ar', 'he']);
  const SOURCE = 'en';
  const own = (o, k) => Object.prototype.hasOwnProperty.call(o, k);

  /** One declared tag (BCP 47, "pt-BR") -> a language here, or null. */
  function matchTag(tag) {
    if (typeof tag !== 'string' || !tag) return null;
    const lower = tag.toLowerCase();
    for (const code of Object.keys(LANGUAGES)) if (code.toLowerCase() === lower) return code;
    // Chinese goes by its script: traditional-script regions are not served the simplified table.
    if (lower === 'zh' || /^zh-(cn|sg|hans)/.test(lower)) return 'zh-Hans';
    if (lower.startsWith('zh')) return null;
    if (lower === 'iw' || lower.startsWith('iw-')) return 'he'; // the old code for Hebrew
    const base = lower.split('-')[0];
    return own(LANGUAGES, base) ? base : null;
  }

  function detect(search, stored, declared) {
    const fromUrl = new URLSearchParams(search || '').get('lang');
    if (fromUrl) {
      const code = matchTag(fromUrl);
      if (!code) throw new Error(`?lang=${fromUrl}: no translation for that language`);
      return code;
    }
    for (const tag of [stored, ...(declared || [])]) { const code = matchTag(tag); if (code) return code; }
    return SOURCE;
  }

  const placeholders = (text) => [...text.matchAll(/\{(\w+)\}/g)].map((m) => m[1]).sort();
  const tags = (text) => [...text.matchAll(/<[^>]+>/g)].map((m) => m[0].replace(/\s+/g, ' ')).sort();
  /** The plural forms a language uses, e.g. ['few', 'many', 'one', 'other']. */
  const forms = (code) => [...new Intl.PluralRules(code).resolvedOptions().pluralCategories].sort();

  /** What is wrong with a table, one line each. source: { key: English }, or { key: { one, other } } for a count. */
  function problems(code, table, source) {
    const out = [];
    const same = (key, form, text, en, loose) => {
      if (typeof text !== 'string' || !text.trim()) { out.push(`${code}: ${key}${form}: empty`); return; }
      const want = placeholders(en).filter((p) => !loose || p !== 'n'), got = placeholders(text).filter((p) => !loose || p !== 'n');
      if (want.join() !== got.join()) out.push(`${code}: ${key}${form}: has {${got.join('} {')}} where the English has {${want.join('} {')}}`);
      if (tags(text).join('|') !== tags(en).join('|')) out.push(`${code}: ${key}${form}: its tags differ from the English`);
    };
    for (const [key, en] of Object.entries(source)) {
      if (!own(table, key)) { out.push(`${code}: missing ${key}`); continue; }
      const text = table[key];
      if (typeof en === 'string') { same(key, '', text, en, false); continue; }
      const has = typeof text === 'object' && text ? Object.keys(text).sort() : [];
      if (has.join() !== forms(code).join()) out.push(`${code}: ${key}: needs the forms ${forms(code).join(', ')}`);
      else for (const f of has) same(key, ` (${f})`, text[f], en.other, true); // a form may say its number in words
    }
    for (const key of Object.keys(table)) if (!own(source, key)) out.push(`${code}: ${key} is not in the English`);
    return out;
  }

  const STYLE = `
html.i18n-loading body { visibility: hidden; }
.lang-globe { position: fixed; top: calc(.4rem + env(safe-area-inset-top)); inset-inline-end: calc(.4rem + env(safe-area-inset-right)); z-index: 50; width: 1.9rem; height: 1.9rem; display: grid; place-items: center; opacity: .65; border-radius: 50%; transition: opacity .15s; }
[data-i18n-globe] { display: flex; justify-content: flex-end; }
[data-i18n-globe] .lang-globe { position: relative; top: auto; inset-inline-end: auto; }
.lang-globe:hover, .lang-globe:focus-within { opacity: 1; }
.lang-globe:focus-within { outline: 2px solid currentColor; }
.lang-globe svg { width: 1.25rem; height: 1.25rem; pointer-events: none; }
.lang-globe select { position: absolute; inset: 0; width: 100%; height: 100%; opacity: 0; cursor: pointer; font-size: 16px; }
.i18n-error { margin: 0; padding: .6rem 1rem; background: #7a1f1f; color: #fff; font-weight: 600; }`;
  const GLOBE = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">'
    + '<circle cx="12" cy="12" r="9.2"/><ellipse cx="12" cy="12" rx="4" ry="9.2"/><path d="M3.2 9h17.6M3.2 15h17.6"/></svg>';
  const ATTRS = [['data-i18n-title', 'title'], ['data-i18n-aria-label', 'aria-label'], ['data-i18n-placeholder', 'placeholder'], ['data-i18n-content', 'content']];
  const squeeze = (s) => s.replace(/\s+/g, ' ').trim();

  /** opts: { keys: 'named' | 'english', store: the name the choice is kept under, tables: folder address, version, globe: the word for "Language" as a key } */
  function create({ keys = 'named', store = 'lang', tables = null, version = '', globe = 'Language' } = {}) {
    const english = keys === 'english';
    let lang = SOURCE, table = null, ready = null;
    const untranslated = new Set();

    function bar(message) {
      const p = document.createElement('p');
      p.className = 'i18n-error';
      p.setAttribute('role', 'alert');
      p.textContent = message;
      document.body.prepend(p);
      return p;
    }
    let missingBar = null;
    function find(key, fallback) {
      if (english && lang === SOURCE) return fallback;
      if (table && own(table, key)) return table[key];
      if (!english || typeof document === 'undefined') throw new Error(table ? `i18n ${lang}: no string for '${key}'` : `i18n: '${key}' before the table loaded`);
      untranslated.add(key);
      missingBar ??= bar('');
      missingBar.textContent = `Not translated yet: ${[...untranslated].join(' | ')}`;
      return fallback;
    }

    /** Fill the {placeholders}. A value left out, or one the text never uses, is an error. n may go unused. */
    function parts(key, text, vars = {}, n) {
      const all = n === undefined ? vars : { n, ...vars }, used = new Set(), out = [];
      text.split(/\{(\w+)\}/).forEach((s, i) => {
        if (i % 2 === 0) { if (s) out.push(s); return; }
        if (!own(all, s)) throw new Error(`i18n ${lang}: '${key}': no value for {${s}}`);
        used.add(s);
        // Written right to left, a name or a number like -2 keeps its own direction (U+2068, U+2069 around it).
        out.push(RTL.has(lang) && !(typeof all[s] === 'object') ? `\u2068${all[s]}\u2069` : all[s]);
      });
      for (const name of Object.keys(vars)) if (!used.has(name)) throw new Error(`i18n ${lang}: '${key}': {${name}} is not in the text`);
      return out;
    }
    // "Back||the way" is the English "Back", told apart from another "Back".
    const plain = (key) => key.split('||')[0];
    const form = (key, forCount, n) => { const f = find(key, null); return f ? f[new Intl.PluralRules(lang).select(n)] ?? f.other : plain(forCount); };

    const t = (key, vars) => parts(key, find(key, plain(key)), vars).join('');
    const tn = (one, many, n, vars) => parts(many, form(many, n === 1 ? one : many, n), vars, n).join('');
    /** Like t, for a value that is an element: gives a list of strings and elements. */
    const tx = (key, vars) => parts(key, find(key, plain(key)), vars);
    const has = (key) => (english && lang === SOURCE) || (!!table && own(table, key));

    function apply(root = document) {
      const all = (sel) => [...(root.matches?.(sel) ? [root] : []), ...root.querySelectorAll(sel)];
      const key = (el, attr, now) => el.getAttribute(attr) || (english ? squeeze(now) : '');
      if (english && lang === SOURCE) return; // the page is written in it
      for (const el of all('[data-i18n]')) el.textContent = t(key(el, 'data-i18n', el.textContent));
      for (const el of all('[data-i18n-html]')) el.innerHTML = t(key(el, 'data-i18n-html', el.innerHTML));
      for (const [data, attr] of ATTRS) for (const el of all(`[${data}]`)) el.setAttribute(attr, t(key(el, data, el.getAttribute(attr) ?? '')));
    }

    /** The globe, in the page's [data-i18n-globe] or else its top corner, with the browser's own list over it. */
    function addGlobe() {
      const word = t(globe), wrap = document.createElement('label'), select = document.createElement('select');
      wrap.className = 'lang-globe';
      wrap.title = word;
      wrap.innerHTML = GLOBE;
      select.setAttribute('aria-label', word);
      for (const [code, name] of Object.entries(LANGUAGES)) {
        const o = document.createElement('option');
        o.value = code; o.lang = code; o.textContent = name;
        select.append(o);
      }
      select.value = lang;
      select.addEventListener('change', () => {
        const url = new URL(global.location.href);
        try { global.localStorage.setItem(store, select.value); url.searchParams.delete('lang'); } catch { url.searchParams.set('lang', select.value); } // no storage: the address carries it
        if (url.href === global.location.href) global.location.reload(); else global.location.href = url.href;
      });
      wrap.append(select);
      (document.querySelector('[data-i18n-globe]') ?? document.body).append(wrap);
    }

    const install = (code, json) => { lang = code; table = json; };
    const show = () => { document.documentElement.lang = lang; document.documentElement.dir = RTL.has(lang) ? 'rtl' : 'ltr'; };

    function start() {
      const style = document.createElement('style');
      style.textContent = STYLE;
      document.head.append(style);
      document.documentElement.classList.add('i18n-loading'); // nobody sees the English flash by first
      const dom = document.readyState === 'loading' ? new Promise((ok) => document.addEventListener('DOMContentLoaded', ok, { once: true })) : Promise.resolve();
      const load = async () => {
        let stored = null;
        try { stored = global.localStorage.getItem(store); } catch { /* storage refused: the browser's own list decides */ }
        const want = detect(global.location.search, stored, global.navigator.languages ?? [global.navigator.language]);
        if (english && want === SOURCE) return;
        const url = new URL(`${want}.json${version}`, tables).href, res = await fetch(url);
        if (!res.ok) throw new Error(`the ${LANGUAGES[want]} text did not load (${res.status})`);
        install(want, await res.json());
      };
      const loading = load().then(() => null, (e) => e).then((e) => { show(); return e; });
      ready = loading.then(async (e) => {
        await dom;
        document.documentElement.classList.remove('i18n-loading');
        if (e) { bar(`Translation failed: ${e.message}. ${english ? 'This page is in English until you reload it.' : ''}`); if (!english) throw e; }
        apply();
        addGlobe();
        return lang;
      });
      return ready;
    }

    return {
      t, tn, tx, has, apply, install, start,
      get lang() { return lang; }, get rtl() { return RTL.has(lang); }, get ready() { return ready; },
    };
  }

  global.SiteI18n = { LANGUAGES, RTL, SOURCE, matchTag, detect, forms, problems, create };

  const tag = typeof document === 'undefined' ? null : document.currentScript;
  if (tag?.dataset.tables) {
    const { tables, store, keys, globe } = tag.dataset;
    global.siteI18n = create({ keys, store, globe, tables: new URL(tables, tag.src).href, version: new URL(tag.src).search });
    global.siteI18n.start();
  }
})(globalThis);
