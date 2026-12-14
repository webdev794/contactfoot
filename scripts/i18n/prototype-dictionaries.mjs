// Reads the prototype HTML and returns its translation data:
//   pairs:  Map English text -> French text (from L("fr","en") calls, the EN map, menus, page heads...)
//   tr:     { es|pt|de|ru|zh|ar: { [English text]: translation } }  (TRK/TRD, TRK2/TRD2, TRK3/TRD3, KX/TRX)
// The prototype is design reference data only: nothing in it is executed except the plain
// array/object literals of the dictionaries, evaluated in an empty sandbox.
import fs from 'node:fs';
import vm from 'node:vm';

export const OTHER_LANGS = ['es', 'pt', 'de', 'ru', 'zh', 'ar'];

/** Returns the end index (exclusive) of the bracketed literal starting at src[start] ('[', '{' or '('). */
function literalEnd(src, start) {
    const open = src[start];
    const close = { '[': ']', '{': '}', '(': ')' }[open];
    let depth = 0;
    for (let i = start; i < src.length; i++) {
        const c = src[i];
        if (c === '"' || c === "'" || c === '`') {
            i++;
            while (i < src.length && src[i] !== c) {
                if (src[i] === '\\') i++;
                i++;
            }
            continue;
        }
        if (c === '[' || c === '{' || c === '(') depth++;
        else if (c === ']' || c === '}' || c === ')') {
            depth--;
            if (depth === 0) {
                if (c !== close) throw new Error(`Unbalanced literal at ${start}`);
                return i + 1;
            }
        }
    }
    throw new Error(`Unterminated literal at ${start}`);
}

/** Evaluates a pure literal (no identifiers) in an empty sandbox. */
function evalLiteral(text) {
    return vm.runInNewContext(`(${text})`, Object.create(null), { timeout: 1000 });
}

/** All literals that follow `marker` (e.g. 'const TRK=' or 'Object.assign(EN,'), in file order. */
function literalsAfter(src, marker) {
    const out = [];
    let i = -1;
    while ((i = src.indexOf(marker, i + 1)) >= 0) {
        let j = i + marker.length;
        while (/\s/.test(src[j])) j++;
        if (!'[{'.includes(src[j])) continue;
        const end = literalEnd(src, j);
        out.push({ at: i, value: evalLiteral(src.slice(j, end)) });
    }
    return out;
}

/** Array literals passed as arguments to a call such as `NAV.splice(expr,0,[...],[...])`. */
function spliceArrays(src, marker) {
    const out = [];
    let i = -1;
    while ((i = src.indexOf(marker, i + 1)) >= 0) {
        const open = i + marker.length - 1;
        const end = literalEnd(src, open);
        let depth = 0;
        for (let j = open + 1; j < end - 1; j++) {
            const c = src[j];
            if (c === '"' || c === "'") { j = literalEndString(src, j); continue; }
            if (c === '(') depth++;
            else if (c === ')') depth--;
            else if (c === '[' && depth === 0) {
                const e = literalEnd(src, j);
                try { out.push(evalLiteral(src.slice(j, e))); } catch { /* not a pure literal */ }
                j = e - 1;
            }
        }
    }
    return out;
}

function literalEndString(src, start) {
    const q = src[start];
    let i = start + 1;
    while (i < src.length && src[i] !== q) { if (src[i] === '\\') i++; i++; }
    return i;
}

const STR = String.raw`"(?:[^"\\\n]|\\.)*"`;

/** Pairs of string arguments: L("fr","en"), LF("fr","en",...), sectionNote("fr","en"), stat(x,"fr","en"). */
function callPairs(src) {
    const out = [];
    const re = new RegExp(String.raw`\b(?:L|LF|sectionNote)\(\s*(${STR})\s*,\s*(${STR})|\bstat\([^,()]*(?:\([^()]*\))?[^,()]*,\s*(${STR})\s*,\s*(${STR})`, 'g');
    let m;
    while ((m = re.exec(src))) {
        const fr = evalLiteral(m[1] ?? m[3]);
        const en = evalLiteral(m[2] ?? m[4]);
        out.push([fr, en]);
    }
    return out;
}

/** Two-string arrays ["fr","en"] anywhere in the script (lowest priority, may contain noise). */
function arrayPairs(src) {
    const out = [];
    const re = new RegExp(String.raw`\[\s*(${STR})\s*,\s*(${STR})\s*\]`, 'g');
    let m;
    while ((m = re.exec(src))) out.push([evalLiteral(m[1]), evalLiteral(m[2])]);
    return out;
}

export function readPrototype(file) {
    const html = fs.readFileSync(file, 'utf8');
    // Main app script: the one that declares `const EN={`.
    const enAt = html.indexOf('const EN={');
    if (enAt < 0) throw new Error('Could not find the prototype app script (const EN={).');
    const src = html.slice(html.lastIndexOf('<script>', enAt), html.indexOf('</script>', enAt));

    // ---- fr/en pairs, keyed by English ----
    const pairs = new Map();
    const add = (fr, en, force = false) => {
        if (typeof fr !== 'string' || typeof en !== 'string' || !en.trim()) return;
        if (force || !pairs.has(en)) pairs.set(en, fr);
    };
    // lowest priority first, later sources overwrite
    for (const [fr, en] of arrayPairs(src)) add(fr, en);
    const enMaps = [...literalsAfter(src, 'const EN='), ...literalsAfter(src, 'Object.assign(EN,')];
    for (const { value } of enMaps) for (const [fr, en] of Object.entries(value)) add(fr, en, true);
    for (const { value } of literalsAfter(src, 'const NAV=')) {
        const walk = (items) => items.forEach((n) => { add(n[1], n[2], true); if (Array.isArray(n[3])) walk(n[3]); });
        walk(value);
    }
    for (const group of spliceArrays(src, 'NAV.splice(')) {
        add(group[1], group[2], true);
        if (Array.isArray(group[3])) group[3].forEach((x) => add(x[1], x[2], true));
    }
    const services = [];
    for (const { value } of literalsAfter(src, 'const SERVICES=')) value.forEach((s) => services.push(s));
    for (const s of spliceArrays(src, 'SERVICES.splice(')) services.push(s);
    for (const s of services) { add(s[1], s[2], true); add(s[3], s[4], true); }
    const heads = {};
    for (const { value } of [...literalsAfter(src, 'const heads='), ...literalsAfter(src, 'Object.assign(heads,')]) Object.assign(heads, value);
    for (const v of Object.values(heads)) { add(v[0][0], v[1][0], true); add(v[0][1], v[1][1], true); }
    for (const { value } of literalsAfter(src, 'const notifs=')) value.forEach((n) => { add(n[0], n[1], true); add(n[2], n[3], true); });
    for (const [fr, en] of callPairs(src)) add(fr, en, true);

    // ---- other languages, keyed by English ----
    const tr = Object.fromEntries(OTHER_LANGS.map((l) => [l, {}]));
    const merge = (keys, dict, skipEmpty) => {
        for (const lang of Object.keys(dict)) {
            tr[lang] ??= {};
            dict[lang].forEach((v, i) => { if ((!skipEmpty || v) && keys[i]) tr[lang][keys[i]] = v; });
        }
    };
    // Same order as the prototype builds its TR table.
    const one = (name) => literalsAfter(src, `const ${name}=`)[0]?.value;
    merge(one('TRK'), one('TRD'), true);
    const kx = one('KX');
    const trx = one('TRX');
    if (kx && trx) merge(kx, trx, false);
    if (one('TRK2')) merge(one('TRK2'), one('TRD2'), true);
    if (one('TRK3')) merge(one('TRK3'), one('TRD3'), true);
    // One-off `Object.entries({...}).forEach(([l,v])=>TR[l]["English"]=v)` statements.
    const oneOff = /Object\.entries\((\{[^}]*\})\)\.forEach\(\(\[l,v\]\)=>TR\[l\]\[("(?:[^"\\]|\\.)*")\]=v\)/g;
    let m;
    while ((m = oneOff.exec(src))) {
        const dict = evalLiteral(m[1]);
        const en = evalLiteral(m[2]);
        for (const [l, v] of Object.entries(dict)) tr[l][en] = v;
    }

    return { pairs, tr, services, heads, src };
}
