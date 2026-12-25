# Languages

`i18n.js`: a page in the reader's own language, the same way on every site. Grown from yknotlabs.com's
`y/i18n.js`: the same 17 languages, the same order of choosing (`?lang=xx`, the choice kept from the globe,
the browser's languages, English), the same small globe. No build step and nothing to install; the head of the
file says how to use it.

- Tables are one flat JSON file per language, keyed by name (`y.board`) or by the English text itself.
- A text without a translation is never hidden: named keys throw, English keys show the English and a red bar
  that names it. Check the tables in the site's own tests too.
- Arabic and Hebrew turn the page (`dir="rtl"`). Write CSS with `inline-start`/`inline-end`.

Used by Open Overlord (kenseehart/agi.green, `site/open-overlord/js/i18n/core.js` is a copy: change it here, then
copy it there). `open-overlord/i18n.md` there says how its translations
are made and checked. The Game of Y still uses its own `y/i18n.js`.

Test: `node --test web/i18n/i18n.test.mjs`
