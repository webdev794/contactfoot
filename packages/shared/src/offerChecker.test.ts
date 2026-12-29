// Run: node --test packages/shared/src/offerChecker.test.ts   (Node 23.6+ runs TypeScript directly)
import assert from "node:assert/strict";
import { test } from "node:test";
import {
  checkMessage,
  checkOffer,
  hasOutsideContact,
  normalizeText,
  numericForm,
  wordForm,
} from "./offerChecker.ts";

test("prototype sample (English) is high risk with every signal but ID", () => {
  const r = checkOffer(
    "Hello, European club FC Atlantique invites you to a trial. Guaranteed contract and guaranteed visa. Send a 150,000 CFA application fee by Western Union by Friday, limited places. WhatsApp contact only.",
  );
  assert.equal(r.level, "high");
  assert.deepEqual(r.flags, [
    "asks_for_money",
    "guaranteed_visa",
    "guaranteed_contract",
    "private_contact",
    "urgency",
  ]);
  assert.equal(r.score, 100);
});

test("prototype sample (French) is high risk", () => {
  const r = checkOffer(
    "Bonjour, le club européen FC Atlantique vous invite à un essai. Contrat garanti et visa garanti. Envoyez 150 000 FCFA de frais de dossier par Western Union avant vendredi, places limitées. Contact WhatsApp uniquement.",
  );
  assert.equal(r.level, "high");
  assert.ok(r.flags.includes("asks_for_money"));
  assert.ok(r.flags.includes("guaranteed_visa"));
  assert.ok(r.flags.includes("urgency"));
});

test("mobile money and ID requests are flagged", () => {
  assert.deepEqual(checkOffer("Envoyez la caution par Orange Money").flags, [
    "asks_for_money",
  ]);
  assert.deepEqual(checkOffer("Pay via M-Pesa").flags, ["asks_for_money"]);
  assert.deepEqual(checkOffer("Send us a scan of your passport").flags, [
    "identity_documents",
  ]);
  assert.deepEqual(
    checkOffer("Envoyez une copie de votre pièce d'identité").flags,
    ["identity_documents"],
  );
});

test("a normal offer has no warning sign", () => {
  const r = checkOffer(
    "Le club FC Rivière-Nord organise un essai gratuit pour milieux offensifs nés entre 2003 et 2008, dans tout le pays. Candidature via la plateforme Contactfoot. Contact : recrutement@riviere-nord.be",
  );
  assert.deepEqual(r.flags, []);
  assert.equal(r.level, "low");
  assert.equal(r.score, 0);
});

test('"pays" (country) is not read as "pay"', () => {
  assert.deepEqual(checkOffer("Joueurs de tous les pays bienvenus").flags, []);
});

test("medium risk between 20 and 49", () => {
  const r = checkOffer("Guaranteed contract, contact us on WhatsApp");
  assert.equal(r.score, 30);
  assert.equal(r.level, "medium");
});

test("contact details and links are found, dates and seasons are not phone numbers", () => {
  assert.equal(hasOutsideContact("Call me on +225 07 12 34 56 78"), true);
  assert.equal(hasOutsideContact("Write to coach@club-example.com"), true);
  assert.equal(hasOutsideContact("See www.example.com/trial"), true);
  assert.equal(
    hasOutsideContact("Trial on 2027-01-15, season 2024-2025, 15/01/2027"),
    false,
  );
  assert.equal(hasOutsideContact("We scored 3 goals"), false);
});

test("amounts written in thousands are not phone numbers (B62), phone numbers still are", () => {
  // Amounts: currency after or before, or a round number.
  assert.equal(hasOutsideContact("Salary 12 000 000 FCFA per year"), false);
  assert.equal(hasOutsideContact("Amount: 12 345 678 francs"), false);
  assert.equal(hasOutsideContact("Salaire 12\u00a0500\u00a0000 F CFA"), false);
  assert.equal(
    hasOutsideContact("Budget € 1.500.000,00 for the season"),
    false,
  );
  assert.equal(hasOutsideContact("Bonus of $ 25 000 000"), false);
  assert.equal(hasOutsideContact("Salary 15 000 000 per year"), false);
  assert.equal(hasOutsideContact("12 345 678 XOF"), false);
  assert.equal(
    checkMessage("Salary 12 000 000 FCFA per year").outsideContact,
    false,
  );
  // Phone numbers: pairs, "+", leading 0, grouped in threes without currency, or next to a currency-like word.
  assert.equal(hasOutsideContact("Call me on +225 07 12 34 56 78"), true);
  assert.equal(
    hasOutsideContact("Call 07 12 34 56 78 for the 12 000 000 F offer"),
    true,
  );
  assert.equal(hasOutsideContact("My number: 612 345 678"), true);
  assert.equal(hasOutsideContact("WhatsApp +234 803 123 4567"), true);
  assert.equal(hasOutsideContact("+33 612 345 000"), true);
  assert.equal(hasOutsideContact("Call 0803 123 4567 for 1 000 000 F"), true);
  assert.equal(hasOutsideContact("Fax 612 345 678 France"), true);
});

test('checkMessage adds contact details and ignores "Contactfoot passport"', () => {
  const r = checkMessage(
    "Please update your Contactfoot passport, then call +225 07 12 34 56 78",
  );
  assert.deepEqual(r.flags, []);
  assert.equal(r.outsideContact, true);
  assert.equal(
    checkMessage("Send your passport and pay the fee").flags.join(","),
    "asks_for_money,identity_documents",
  );
});

// The server copy (backend/app/Services/ScamSignals.php, Network › Community moderation flag) is checked against the
// same fixture file: change both together.
test("matches the shared fixture also used by the PHP copy", async () => {
  const { readFileSync } = await import("node:fs");
  const cases = JSON.parse(
    readFileSync(
      new URL("./offerChecker.fixtures.json", import.meta.url),
      "utf8",
    ),
  ) as {
    text: string;
    flags: string[];
    score: number;
    level: string;
    outsideContact: boolean;
  }[];
  for (const c of cases) {
    const r = checkMessage(c.text);
    assert.deepEqual(
      {
        flags: r.flags,
        score: r.score,
        level: r.level,
        outsideContact: r.outsideContact,
      },
      {
        flags: c.flags,
        score: c.score,
        level: c.level,
        outsideContact: c.outsideContact,
      },
      c.text,
    );
  }
});

// B81: the rules read the 8 site languages; the checker's example (opportunities.checker.sample) shows every sign in each.
test("the example offer is high risk in every site language", async () => {
  const { readFileSync } = await import("node:fs");
  for (const locale of ["fr", "en", "es", "pt", "de", "ru", "zh", "ar"]) {
    const messages = JSON.parse(
      readFileSync(
        new URL(`./i18n/locales/${locale}.json`, import.meta.url),
        "utf8",
      ),
    ) as Record<string, string>;
    const r = checkOffer(messages["opportunities.checker.sample"]);
    assert.deepEqual(
      r.flags,
      [
        "asks_for_money",
        "guaranteed_visa",
        "guaranteed_contract",
        "private_contact",
        "urgency",
      ],
      locale,
    );
    assert.equal(r.level, "high", locale);
  }
});

test("normalisation reads other digit styles, look-alike letters and spaced letters", () => {
  assert.equal(normalizeText("٠٧ ۱۲ ７８ 𝟗 ⑤ 7️⃣"), "07 12 78 9 5 7");
  assert.equal(wordForm(normalizeText("W H A T S A P P")), "whatsapp");
  assert.equal(wordForm(normalizeText("whаtsаpp")), "whatsapp"); // Cyrillic "а"
  assert.equal(
    wordForm(normalizeText("coach (at) sahel [dot] com")),
    "coach@sahel.com",
  );
  // Russian words keep their letters; Latin look-alikes only change inside mixed words.
  assert.equal(wordForm(normalizeText("Отправьте деньги")), "отправьте деньги");
  // B84: "@" and "$" inside letters written one by one, "(.)" and "собака … точка".
  assert.equal(wordForm(normalizeText("W h @ t s @ p p")), "whatsapp");
  assert.equal(wordForm(normalizeText("sahel(.)com")), "sahel.com");
  assert.equal(
    wordForm(normalizeText("sahel собака mail точка ru")),
    "sahel@mail.ru",
  );
  // B85: "Dakar.Ma famille" is two sentences, "dakar.ma" stays a web address.
  assert.equal(normalizeText("Dakar.Ma famille"), "dakar. ma famille");
  assert.equal(normalizeText("dakar.ma"), "dakar.ma");
});

test("phone numbers are also read in words, Chinese numerals and with letters for digits (B84)", () => {
  assert.equal(
    numericForm(normalizeText("sieben sieben eins zwei")),
    "7 7 1 2",
  );
  assert.equal(numericForm(normalizeText("七七一二三")), "77123");
  assert.equal(numericForm(normalizeText("O7 I2 7⚽7")), "07 12 77");
  // Ordinary words are left alone (also object property names).
  assert.equal(
    numericForm("someone constructor toString"),
    "someone constructor toString",
  );
  assert.equal(hasOutsideContact("Goals: 12 15 9 21 7 3"), false);
  assert.equal(hasOutsideContact("Call 7 7 1 2 3 4 5 6 7"), true);
});

// B270: an ordinary text of 10,000 characters takes 25-32 ms here, the "pathological" B230 cases no more (the checker
// is linear), so a busy PC (parallel suites, other agents) put them over the 50 ms limit. A case over 50 ms fails only
// when it also takes 4 times an ordinary text of the same length timed just then (or that text itself takes 250 ms):
// a busy PC slows both alike, while a real blow-up (B92: 290 ms - 1.8 s for 5,000 characters) is still caught.
const ORDINARY_TEXT =
  "Le club organise un essai pour les U17 le samedi 14 mars au stade municipal. Our academy trains five days a week. Клуб приглашает молодых игроков на просмотр в субботу. 俱乐部周六举行青训选拔。 يقيم النادي اختبارات للاعبين الشباب يوم السبت. El club busca un mediocentro. ";

function checkTooSlow(ms: number, ordinaryMs: () => number): boolean {
  if (ms < 50) return false;
  const baseline = ordinaryMs();
  return ms >= 4 * baseline || baseline >= 250;
}

test("B270: a case over 50 ms fails only when an ordinary text is much quicker", () => {
  const never = (): number => {
    throw new Error("not timed under 50 ms");
  };
  assert.equal(checkTooSlow(30, never), false);
  assert.equal(
    checkTooSlow(52, () => 40),
    false,
  );
  assert.equal(
    checkTooSlow(140, () => 120),
    false,
  );
  assert.equal(
    checkTooSlow(290, () => 30),
    true,
  );
  assert.equal(
    checkTooSlow(1800, () => 120),
    true,
  );
  assert.equal(
    checkTooSlow(300, () => 260),
    true,
  );
});

// B92: every rule takes linear time. The tester's pathological texts (5,000 characters) take 1-16 ms per call; before B92
// some took 290 ms to 1.8 s. B94: each call is timed on its own, 2 warm-up runs, limit 50 ms, so a busy PC (e.g. `php
// artisan test` running at the same time) does not fail the test, while a real blow-up still does. B230: the best of 5
// runs, as ScamSignalsTest (B101): with `php artisan test --parallel` running, the median of 5 of the 10,000-character
// texts reached 53-66 ms (15 ms on an idle PC). A longer text is read as its first and last 5,000. B270: see
// checkTooSlow().
test("long pathological texts are checked quickly (B92)", () => {
  const zh =
    "我是一名来自塞内加尔的中场球员今年十九岁速度快传球准确曾在达喀尔青年队效力两个赛季希望获得试训机会";
  const fill = (unit: string, n = 5000) =>
    unit.repeat(Math.ceil(n / unit.length)).slice(0, n);
  const cases: [string, string][] = [
    ["digits", fill("7")],
    ["spaced digits", fill("7 ")],
    ["separators", fill("7.-/_, ")],
    ["dashes", fill("7–")],
    ["letters", fill("a")],
    ["spaced letters", fill("a ")],
    ["dotted letters", fill("a.")],
    ["a@a.", fill("a@a.")],
    ["handles", fill("@ab_")],
    ["amounts", fill("1 000 ")],
    ["Chinese numerals", fill("七一二")],
    ["Chinese numerals with commas", fill("七、")],
    ["Chinese without punctuation", fill(zh)],
    ["Arabic number words", fill("واحد ")],
    ["Arabic digits", fill("٧")],
    ["Russian look-alikes", fill("мне ")],
    ["emoji between digits", fill("7⚽")],
    ["arobase", fill("a arobase a point ")],
    ["spaces", `a${" ".repeat(4998)}b`],
    ["20,000 characters", fill("Normal football text about training. ", 20000)],
    // B230: a quick test made of the rest of a rule ("[0-9]{3,} ?f") re-read every run of digits from each digit
    ["10,000 digits", fill("7", 10000)],
    ["club pays fees (B93)", fill("the club pays the fees 20 000 F ")],
    ["handles after line (B93)", fill("by line: a1 ")],
    ["lists after a phone word (B93)", fill("call 07.12, 23.04 ")],
    // B230: number words in other alphabets, read as far as MAX_CHECKED (10,000 characters); B227: advice then an amount
    [
      "Russian number words (B230)",
      fill("семь один два три пять шесть ", 10000),
    ],
    ["Chinese numerals in groups (B230)", fill("七七一二三四五六七 ", 10000)],
    ["Arabic number words (B230)", fill("سبعة واحد اثنين ثلاثة خمسة ", 10000)],
    [
      "Russian list after a phone word (B230)",
      fill("Номер: 7, 9, 10, 11, 14, 17, ", 10000),
    ],
    [
      "Russian amounts in words (B230)",
      fill("пять тысяч рублей сто двести ", 10000),
    ],
    [
      "advice then an amount (B227)",
      fill("Never pay late: 25 000 F before Friday. ", 10000),
    ],
    [
      "Chinese advice then an amount (B227)",
      fill("不要给任何人转账，交500元 ", 10000),
    ],
    [
      "Momo before amounts (B227)",
      fill("Momo me 20k momo-moi 20 000 F ", 10000),
    ],
    [
      "Momo me, then number words (B227)",
      fill("momo me a the one two and twenty om me l'om nous ", 10000),
    ],
    [
      "words between a guarantee and a contract (B234)",
      fill("guaranteed pro new big contract and visa is not ", 10000),
    ],
    [
      "denied guarantees (B234)",
      fill(
        "no pro contract is really not guaranteed, we cannot guarantee you a ",
        10000,
      ),
    ],
    // B235, B236: registration amounts paid by a club, denied or asked for in a condition; phone words and look-alikes
    [
      "registration amounts (B235)",
      fill(
        "the club, which pays the 50 000 f registration fee of 20 000 f is paid by our club, never ask a 50 000 f registration, ",
        10000,
      ),
    ],
    [
      "conditions and denials (B235)",
      fill(
        "if you don't pay the 50 000 f registration, si tu ne paies pas les 50 000 f d'inscription, no 50 000 f registration, ",
        10000,
      ),
    ],
    [
      "phone words and look-alikes (B236)",
      fill(
        "appelle le 77 l23 4s 67 llama: 1a, 2a, 3a y 4a звони 7 7 l 2 3 4 s 6 7 1990s !23 4$ ",
        10000,
      ),
    ],
    // Offer checker follow-ups (2026-12-29): the new rules on long texts
    [
      "visa costs and the club paying (follow-ups)",
      fill(
        "Die Kosten für das Visum werden vom Verein bezahlt, стоимость визы оплачивается клубом, kosten für das ",
        10000,
      ),
    ],
    [
      "Arabic contract guarantees (follow-ups)",
      fill("لا يوجد ضمان عقد بدون ضمان ضمان ", 10000),
    ],
    [
      "traditional Chinese (follow-ups)",
      fill("不保證簽約無法保證簽證費用俱樂部承擔", 10000),
    ],
    [
      "Russian 100% (follow-ups)",
      fill("контракт будет 100% зарплаты виза у вас 100 % от ", 10000),
    ],
  ];
  const best = (check: (text: string) => unknown, text: string): number => {
    check(text);
    check(text);
    const times: number[] = [];
    for (let i = 0; i < 5; i++) {
      const start = performance.now();
      check(text);
      times.push(performance.now() - start);
    }
    return Math.min(...times);
  };
  const ordinary = fill(ORDINARY_TEXT, 10000);
  for (const [name, text] of cases) {
    for (const [fn, check] of [
      ["checkMessage", checkMessage],
      ["checkOffer", checkOffer],
    ] as const) {
      const ms = best(check, text);
      let baseline: number | undefined;
      const slow = checkTooSlow(ms, () => (baseline = best(check, ordinary)));
      assert.ok(
        !slow,
        `${name}, ${fn}: ${ms.toFixed(1)} ms (ordinary text of 10,000 characters: ${baseline?.toFixed(1) ?? "-"} ms)`,
      );
    }
  }
});

test("a text longer than MAX_CHECKED is read at both ends (B92)", () => {
  const filler = "Training report. ".repeat(1000);
  assert.equal(hasOutsideContact(`Call +225 07 12 34 56 78. ${filler}`), true);
  assert.equal(hasOutsideContact(`${filler} Call +225 07 12 34 56 78`), true);
  assert.equal(hasOutsideContact(filler), false);
});
