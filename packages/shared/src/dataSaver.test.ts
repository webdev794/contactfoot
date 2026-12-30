// Run: node --test packages/shared/src/dataSaver.test.ts   (Node 23.6+ runs TypeScript directly)
import assert from "node:assert/strict";
import { test } from "node:test";
import { DATA_SAVER_CHOICES, dataSaverOn, sizeInMb, videoPlan } from "./dataSaver.ts";

test("choices match the server's list (User::DATA_SAVER_CHOICES)", () => {
  assert.deepEqual([...DATA_SAVER_CHOICES], ["auto", "on", "off"]);
});

test("on and off win over the connection", () => {
  assert.equal(dataSaverOn("on", null), true);
  assert.equal(dataSaverOn("on", { type: "wifi", effectiveType: "4g" }), true);
  assert.equal(dataSaverOn("off", { saveData: true, type: "cellular", effectiveType: "2g" }), false);
});

test("auto (and guests) follow the connection", () => {
  for (const choice of ["auto", null, undefined, "bogus"]) {
    assert.equal(dataSaverOn(choice, { saveData: true }), true, `${choice} saveData`);
    assert.equal(dataSaverOn(choice, { type: "cellular", effectiveType: "4g" }), true, `${choice} cellular`);
    assert.equal(dataSaverOn(choice, { effectiveType: "3g" }), true, `${choice} 3g`);
    assert.equal(dataSaverOn(choice, { effectiveType: "2g" }), true);
    assert.equal(dataSaverOn(choice, { effectiveType: "slow-2g" }), true);
    assert.equal(dataSaverOn(choice, { type: "wifi", effectiveType: "4g", saveData: false }), false, `${choice} wifi`);
    assert.equal(dataSaverOn(choice, {}), false);
    assert.equal(dataSaverOn(choice, null), false, `${choice} no hint`);
  }
});

test("data saver on: nothing mounted before the tap, then the low quality plays at once", () => {
  assert.deepEqual(videoPlan({ saver: true, tapped: false, url: "/v", lowUrl: "/low" }), {
    mount: false,
    src: "/low",
    preload: "none",
    autoPlay: false,
  });
  assert.deepEqual(videoPlan({ saver: true, tapped: true, url: "/v", lowUrl: "/low" }), {
    mount: true,
    src: "/low",
    preload: "none",
    autoPlay: true,
  });
  // One quality only (videos on our server): the normal link, still only after the tap.
  assert.deepEqual(videoPlan({ saver: true, tapped: false, url: "/v", lowUrl: null }), {
    mount: false,
    src: "/v",
    preload: "none",
    autoPlay: false,
  });
});

test("data saver off: as before (metadata, the normal link, autoplay only when asked)", () => {
  assert.deepEqual(videoPlan({ saver: false, tapped: false, url: "/v", lowUrl: "/low" }), {
    mount: true,
    src: "/v",
    preload: "metadata",
    autoPlay: false,
  });
  assert.equal(videoPlan({ saver: false, tapped: false, url: "/v", autoPlay: true }).autoPlay, true);
});

test("no link: nothing to play", () => {
  for (const saver of [true, false]) {
    assert.equal(videoPlan({ saver, tapped: true, url: null }).mount, false);
    assert.equal(videoPlan({ saver, tapped: true, url: "" }).src, null);
  }
});

test("sizes for the Play button", () => {
  assert.equal(sizeInMb(null), null);
  assert.equal(sizeInMb(undefined), null);
  assert.equal(sizeInMb(0), null);
  assert.equal(sizeInMb(-5), null);
  assert.equal(sizeInMb(Number.NaN), null);
  assert.equal(sizeInMb(1), 0.1);
  assert.equal(sizeInMb(1048576), 1);
  assert.equal(sizeInMb(1.26 * 1048576), 1.3);
  assert.equal(sizeInMb(9.94 * 1048576), 9.9);
  assert.equal(sizeInMb(12.4 * 1048576), 12);
  assert.equal(sizeInMb(500 * 1048576), 500);
});
