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
