// Run: node --test packages/shared/src/qr.test.ts   (Node 23.6+ runs TypeScript directly)
// The player card's QR code (decisions.md 2026-12-30): our own encoder, no outside QR service.
import assert from "node:assert/strict";
import { test } from "node:test";
import { encodeQr, qrPath, qrSvg } from "./qr.ts";

const rows = (modules: boolean[][]) =>
  modules.map((r) => r.map((m) => (m ? "#" : ".")).join(""));

test('encodes "hello world" exactly as an independent encoder does (version 1-L, mask 0)', () => {
  // Checked module by module against the MIT "toqr" encoder (the Expo tools' copy), for 12 texts of versions 1–29.
  const qr = encodeQr("hello world", "L", { boost: false, mask: 0 });
  assert.equal(qr.version, 1);
  assert.equal(qr.size, 21);
  assert.deepEqual(rows(qr.modules), [
    "#######..#.##.#######",
    "#.....#..###..#.....#",
    "#.###.#.##.##.#.###.#",
    "#.###.#..#.#..#.###.#",
    "#.###.#...#.#.#.###.#",
    "#.....#.....#.#.....#",
    "#######.#.#.#.#######",
    "........##.##........",
    "###.########.##...#..",
    "...#.#.####...###..##",
    "###.####.#..##.######",
    ".#..#..#.##.....#..#.",
    "###.#.##..#.##.##....",
    "........#..#.#..#.###",
    "#######.#..#...##.###",
    "#.....#.#####..#....#",
    "#.###.#.#.##....#....",
    "#.###.#..###..###.##.",
    "#.###.#.##..#.#.#.#.#",
    "#.....#.#.##....#..#.",
    "#######.##.##..#...##",
  ]);
});

test("a card link fits a small code, with at least level M and the three finder patterns", () => {
  const url =
    "https://contactfoot.example/ContactFoot/card/" + "aB3".repeat(10) + "xY";
  const qr = encodeQr(url);
  assert.ok(qr.version <= 6, `version ${qr.version}`);
  assert.ok(["M", "Q", "H"].includes(qr.level));
  assert.equal(qr.size, qr.version * 4 + 17);
  const finder = [
    "#######",
    "#.....#",
    "#.###.#",
    "#.###.#",
    "#.###.#",
    "#.....#",
    "#######",
  ];
  const r = rows(qr.modules);
  const n = qr.size;
  assert.deepEqual(
    r.slice(0, 7).map((s) => s.slice(0, 7)),
    finder,
  );
  assert.deepEqual(
    r.slice(0, 7).map((s) => s.slice(n - 7)),
    finder,
  );
  assert.deepEqual(
    r.slice(n - 7).map((s) => s.slice(0, 7)),
    finder,
  );
  // The dark module next to the lower-left finder.
  assert.equal(qr.modules[n - 8][8], true);
});

test("raises the level when the same size allows it, and changes with the link", () => {
  assert.equal(encodeQr("hi").level, "H");
  assert.equal(encodeQr("hi", "M", { boost: false }).level, "M");
  const a = encodeQr("https://x.example/card/AAAA");
  const b = encodeQr("https://x.example/card/AAAB");
  assert.notDeepEqual(a.modules, b.modules);
});

test("larger versions carry the version information (version 7 and up)", () => {
  const qr = encodeQr("v".repeat(150), "L", { boost: false });
  assert.equal(qr.version, 7);
  // Version 7 = 000111 110010 010100: the lower-left 6×3 block, read column by column from its first bit.
  const n = qr.size;
  const bits: number[] = [];
  for (let i = 0; i < 18; i++)
    bits.push(qr.modules[n - 11 + (i % 3)][Math.floor(i / 3)] ? 1 : 0);
  assert.equal(parseInt(bits.reverse().join(""), 2), 0x07c94);
});

test("refuses a text too long for any QR code", () => {
  assert.throws(() => encodeQr("x".repeat(3000), "H"), RangeError);
});

test("makes a self-contained black-on-white SVG with a quiet zone", () => {
  const qr = encodeQr("https://x.example/card/AAAA");
  const svg = qrSvg(qr);
  const side = qr.size + 8;
  assert.match(svg, new RegExp(`viewBox="0 0 ${side} ${side}"`));
  assert.match(svg, /fill="#ffffff"/);
  assert.ok(
    !/href|<script|https?:\/\/(?!www\.w3\.org)/.test(svg),
    "no link or script inside",
  );
  // The top-left finder starts at the quiet zone's edge.
  assert.ok(qrPath(qr).startsWith("M4 4h1v1h-1z"));
});
