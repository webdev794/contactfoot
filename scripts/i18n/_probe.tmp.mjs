import { readPrototype } from './prototype-dictionaries.mjs';
const p = readPrototype('E:/Projects/claude/docs/prototype/contactfoot-prototype-2026-12-14.html');
const q = process.argv.slice(2);
for (const en of q) {
  const fr = p.pairs.get(en); const langs = ['es','pt','de','ru','zh','ar'].filter(l=>p.tr[l][en]);
  console.log(JSON.stringify(en), fr ? 'FR' : '--', langs.join(','));
}
