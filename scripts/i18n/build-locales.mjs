#!/usr/bin/env node
// Builds packages/shared/src/i18n/locales/{fr,en,es,pt,de,ru,zh,ar}.json from the prototype's translations.
//
// Usage (from the repo root, Node 18+):
//   node scripts/i18n/build-locales.mjs [--prototype <file.html>] [--check]
//
// How it works
//   - Every *.json file in scripts/i18n/specs/ maps readable dot keys to an English source text.
//     The French text comes from the prototype's L("fr","en") pairs, the other six languages from its
//     TRK/TRD, TRK2/TRD2, TRK3/TRD3 and KX/TRX dictionaries (all keyed by English).
//   - Keys in the locale files that no spec defines are kept, so hand-written keys survive a rebuild.
//   - A key missing in a language is left out; the app falls back to English, then French.
//   - --check: build in memory and exit 1 if a spec text is not found in the prototype (nothing written).
//
// Spec entry forms (value of a key in a spec file):
//   "Plain English text"                        -> looked up in the prototype
//   { "en": "...", "fr": "..." }                -> fr given explicitly, others looked up by English
//   { "head": "offres", "part": "title" }       -> prototype page header (title | subtitle)
//   { "service": "offres", "part": "subtitle" } -> prototype "All services" card (title | subtitle)
//   { "same": "ContactFoot" }                   -> same text in every language
//   { "manual": { "fr": "...", "en": "...", ... } }  -> not in the prototype: written by hand (review!)
//   { "plural": { "en": { "one": "{count} profile", "other": "{count} profiles" }, "ru": { "one": …, "few": …,
//                 "many": …, "other": … }, ... } }  -> by hand, one key per plural form: <key>.one, <key>.few…
//                    (CLDR categories of each language; "other" required). Used as t('<key>', { count: n }).
//   Options on object entries:
//     "params": { "{0}": "{count}" }           -> rename the prototype's positional placeholders
//     "replace": [ { "param": "club", "text": "Kristall FK", "translate": false,
//                    "texts": { "ru": "..." } } ]  -> turn an example sentence into a template:
//                    the example value (English text, its translation when translate=true, or the
//                    per-language override in texts) is replaced by {param} in every language.
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { OTHER_LANGS, readPrototype } from './prototype-dictionaries.mjs';

const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(here, '../..');
const LANGS = ['fr', 'en', ...OTHER_LANGS];
const outDir = path.join(root, 'packages/shared/src/i18n/locales');
const specDir = path.join(here, 'specs');

const args = process.argv.slice(2);
const argVal = (name) => { const i = args.indexOf(name); return i >= 0 ? args[i + 1] : undefined; };
const prototypeFile = argVal('--prototype') ?? 'E:/Projects/claude/docs/prototype/contactfoot-prototype-2026-12-14.html';
const checkOnly = args.includes('--check');

const proto = readPrototype(prototypeFile);
const serviceById = Object.fromEntries(proto.services.map((s) => [s[0], s]));
const problems = [];
const missing = Object.fromEntries(LANGS.map((l) => [l, []]));

/** Returns { fr, en } source texts for a spec entry. */
function source(key, spec) {
    if (typeof spec === 'string') return { en: spec, fr: proto.pairs.get(spec) };
    if (spec.head) {
        const h = proto.heads[spec.head];
        if (!h) throw new Error(`${key}: unknown prototype head "${spec.head}"`);
        const i = spec.part === 'subtitle' ? 1 : 0;
        return { fr: h[0][i], en: h[1][i] };
    }
    if (spec.service) {
        const s = serviceById[spec.service];
        if (!s) throw new Error(`${key}: unknown prototype service "${spec.service}"`);
        return spec.part === 'subtitle' ? { fr: s[3], en: s[4] } : { fr: s[1], en: s[2] };
    }
    return { en: spec.en, fr: spec.fr ?? proto.pairs.get(spec.en) };
}

function translate(key, spec) {
    if (typeof spec === 'object' && spec.same !== undefined) return Object.fromEntries(LANGS.map((l) => [l, spec.same]));
    if (typeof spec === 'object' && spec.manual) {
        for (const l of LANGS) if (!spec.manual[l]) missing[l].push(key);
        return { ...spec.manual };
    }
    const { en, fr } = source(key, spec);
    const out = { en };
    if (fr === undefined) problems.push(`${key}: no French text in the prototype for "${en}"`);
    else out.fr = fr;
    for (const l of OTHER_LANGS) {
        const v = proto.tr[l]?.[en];
        if (v) out[l] = v;
        else missing[l].push(key);
    }
    if (typeof spec === 'object') {
        for (const r of spec.replace ?? []) {
            for (const l of Object.keys(out)) {
                const needle = r.texts?.[l] ?? (r.translate ? (l === 'en' ? r.text : l === 'fr' ? proto.pairs.get(r.text) : proto.tr[l]?.[r.text]) : r.text);
                if (!needle || !out[l].includes(needle)) {
                    problems.push(`${key} [${l}]: example value "${needle ?? r.text}" not found in "${out[l]}"`);
                    delete out[l];
                    continue;
                }
                out[l] = out[l].replace(needle, `{${r.param}}`);
            }
        }
        for (const [from, to] of Object.entries(spec.params ?? {})) {
            for (const l of Object.keys(out)) out[l] = out[l].split(from).join(to);
        }
    }
    return out;
}

// ---- build ----
const built = Object.fromEntries(LANGS.map((l) => [l, {}]));
const specFiles = fs.readdirSync(specDir).filter((f) => f.endsWith('.json')).sort();
for (const file of specFiles) {
    const spec = JSON.parse(fs.readFileSync(path.join(specDir, file), 'utf8'));
    for (const [key, entry] of Object.entries(spec)) {
        if (key.startsWith('//')) continue; // comment entries
        if (typeof entry === 'object' && entry.plural) {
            for (const l of LANGS) {
                const forms = entry.plural[l];
                if (!forms?.other) problems.push(`${key} [${l}]: plural without an "other" form`);
                for (const [category, text] of Object.entries(forms ?? {})) built[l][`${key}.${category}`] = text;
            }
            continue;
        }
        const t = translate(key, entry);
        for (const [l, v] of Object.entries(t)) built[l][key] = v;
    }
}

if (problems.length) {
    console.error(`Problems (${problems.length}):\n  ` + problems.join('\n  '));
}
for (const l of LANGS) {
    if (missing[l].length) console.warn(`[${l}] ${missing[l].length} key(s) without translation (English fallback): ${missing[l].join(', ')}`);
}
if (checkOnly) process.exit(problems.length ? 1 : 0);

fs.mkdirSync(outDir, { recursive: true });
for (const l of LANGS) {
    const file = path.join(outDir, `${l}.json`);
    const existing = fs.existsSync(file) ? JSON.parse(fs.readFileSync(file, 'utf8')) : {};
    const merged = { ...existing, ...built[l] };
    const sorted = Object.fromEntries(Object.keys(merged).sort().map((k) => [k, merged[k]]));
    fs.writeFileSync(file, JSON.stringify(sorted, null, 4) + '\n', 'utf8');
    console.log(`wrote ${path.relative(root, file)} (${Object.keys(sorted).length} keys)`);
}
