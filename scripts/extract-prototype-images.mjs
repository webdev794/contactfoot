#!/usr/bin/env node
// Saves the prototype's embedded images (base64 data URIs) as files in backend/public/images/.
// Usage: node scripts/extract-prototype-images.mjs [--prototype <file.html>]
//   logo   : <a class="logo"><img src="data:...">       -> contactfoot-logo.<ext>
//   poster : const POSTER="data:..." (Home hero image)  -> home-poster.<ext>
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(here, '..');
const args = process.argv.slice(2);
const i = args.indexOf('--prototype');
const file = i >= 0 ? args[i + 1] : 'E:/Projects/claude/docs/prototype/contactfoot-prototype-2026-12-14.html';
const html = fs.readFileSync(file, 'utf8');
const outDir = path.join(root, 'backend/public/images');
fs.mkdirSync(outDir, { recursive: true });

const targets = [
    { name: 'contactfoot-logo', re: /<a class="logo"[^>]*>\s*<img src="data:image\/(\w+);base64,([^"]+)"/ },
    { name: 'home-poster', re: /const POSTER="data:image\/(\w+);base64,([^"]+)"/ },
];

for (const { name, re } of targets) {
    const m = html.match(re);
    if (!m) {
        console.error(`not found: ${name}`);
        process.exitCode = 1;
        continue;
    }
    const ext = m[1] === 'jpeg' ? 'jpg' : m[1];
    const out = path.join(outDir, `${name}.${ext}`);
    fs.writeFileSync(out, Buffer.from(m[2], 'base64'));
    console.log(`wrote ${path.relative(root, out)} (${fs.statSync(out).size} bytes)`);
}
