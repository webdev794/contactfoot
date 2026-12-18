// Rule-based scam-signal checker for offers received outside Contactfoot (message, social media).
// Shared by the website and the app. It is an automatic check of warning signs, not an AI and not a
// guarantee: the UI must say so. Signals come from the prototype's checker, plus mobile money and ID requests.
// Texts are translated in the apps: offer_checker.flags.<id>, offer_checker.level.<level>.
// Self-contained (no imports) so `node --test` can run offerChecker.test.ts directly.
// Server copy: backend/app/Services/ScamSignals.php (Community posts, sponsor profiles); both pass offerChecker.fixtures.json.
// The rules read the 8 site languages (fr, en, es, pt, de, ru, zh, ar). Every text is first normalised (B81, see
// normalizeText): other digit styles, look-alike letters and letters written one by one are read like plain text.
// The pattern strings are written the same way in the PHP copy (no lookbehind: older iPhone browsers lack it;
// no \b, \w or \d: they differ between JavaScript and PHP outside ASCII). Change both together.

export type OfferCheckFlag =
  | "asks_for_money"
  | "guaranteed_visa"
  | "guaranteed_contract"
  | "private_contact"
  | "urgency"
  | "identity_documents";

export type OfferCheckLevel = "low" | "medium" | "high";

export interface OfferCheckResult {
  /** 0–100, sum of the weights of the signals found. */
  score: number;
  level: OfferCheckLevel;
  /** Signals found, in rule order. */
  flags: OfferCheckFlag[];
}

// Start of a word ("(?:^|[^\p{L}\p{N}])") and end of a word ("not followed by a letter"), so "pay" does not match
// the French "pays" (country). Texts are lower-cased before the rules run.
const B = String.raw`(?:^|[^\p{L}\p{N}])`;
const END = String.raw`(?![\p{L}])`;

// An amount or a currency on its own is not a warning sign: a salary in an offer ("Salaire 300 000 F") or a
// photographer's price ("25 000 F") is normal. It counts only when the same text also asks to pay or send
// (MONEY_REQUEST); the MONEY words below (fee, pay, frais, mobile money…) count on their own, with or without an amount.
const MONEY_AMOUNT = [
  // "$500", "500 €", "50 000 F", "1 500 000 GNF", "200 naira", "1000 рублей", "500元", "150 000 FCFA"
  String.raw`(?:[$€£₦₵₽¥]|us\$|r\$) ?[0-9]`,
  String.raw`[0-9] ?(?:[$€£₦₵₽¥]|euros?|eur|usd|dollars?|d[óo]lar(?:es)?|francs?|xof|xaf|ghs|ngn|kes|ksh|shillings?|zar|rands?|mad|dzd|tnd|egp|gnf|cdf|gbp|dirhams?|dinars?|reais|kwanzas?|naira|cedis?|руб\p{L}*|долл\p{L}*|евро|франк\p{L}*|دولار|يورو|فرنك|درهم|دينار|جنيه|نايرا)${END}`,
  String.raw`[0-9] ?(?:元|美元|欧元|块钱)`,
  String.raw`${B}(?:[0-9]{1,3}(?:[ .,][0-9]{3})+|[0-9]{3,}) ?f(?![\p{L}\p{N}])`,
  String.raw`f ?cfa|${B}cfa${END}|${B}кфа${END}|${B}(?:naira|cedis?)${END}|فرنك افريقي|مبلغ|非洲法郎`,
];

// Words asking to pay or send, that count only together with an amount ("send", "envoyez", "cuota", "переведите"…).
const MONEY_REQUEST = [
  // French
  String.raw`${B}envo[yi]\p{L}*|transf[ée]r\p{L}*|${B}vers(?:er|ez|e|ement)${END}|${B}r[ée]gl(?:er|ez)${END}`,
  // English
  String.raw`${B}(?:send|transfer|wire|bring)${END}`,
  // Spanish and Portuguese
  String.raw`${B}(?:env[íi](?:a|e|en|em|ar|ad|as|ame|anos)|mand(?:a|e|en|em|ar|ad|ame)|transfier(?:a|e|en)|transfir(?:a|am)|transferir|deposit(?:a|e|en|em|ar))${END}`,
  String.raw`${B}(?:cuota|tarifa|comisi[óo]n|matr[íi]cula|taxa|comiss[ãa]o)${END}`,
  // German
  String.raw`${B}(?:send(?:en|e|et)|schick(?:en|e|t))${END}`,
  // Russian
  String.raw`(?:отправ|перевед|переве|перечисл|скин|вышл|пришл)\p{L}*|${B}(?:сбор|комисси)\p{L}*`,
  // Chinese
  String.raw`发给|转给|汇给|寄给|打给|转到|打到|费用`,
  // Arabic
  String.raw`ارسل|ابعث|ابعت|حولوا|عمول[ةه]`,
];

const MONEY = [
  // French
  String.raw`frais`,
  String.raw`pay(?:er|ez|é|ée|ement)${END}`,
  String.raw`paiement`,
  String.raw`d[ée]p[ôo]t`,
  String.raw`cotisation`,
  String.raw`caution`,
  String.raw`envoy(?:er|ez|e) (?:de l['’]argent|l['’]argent|[0-9])`,
  String.raw`virement`,
  String.raw`transf[ée]r(?:er|ez|e)? (?:de l['’]argent|d['’]argent|l['’]argent)`,
  String.raw`(?:en esp[èe]ces|argent liquide|transcash|coupons? pcs|neosurf|carte cadeau)`,
  // English
  String.raw`${B}fees?${END}`,
  String.raw`${B}pay(?:ing|ment)?${END}`,
  String.raw`deposit`,
  String.raw`send (?:(?:us|me|him|her|the) )?(?:money|cash|[0-9$€£])`,
  String.raw`(?:wire|bank|money) transfer|wire (?:the )?money|transfer (?:the )?(?:money|fee|funds)`,
  String.raw`${B}cash(?:app)?${END}|prize money|gift ?card|bitcoin|crypto|usdt|binance|paypal|skrill`,
  // Spanish
  String.raw`${B}pag(?:ar|ue|uen|a|as|an|o|ando|ad)${END}`,
  String.raw`(?:cuota|tarifa|gastos) de (?:inscripci[óo]n|registro|participaci[óo]n|prueba|tr[áa]mite|tramitaci[óo]n|gesti[óo]n|visado)`,
  String.raw`dep[óo]sito|fianza|transferencia bancaria`,
  String.raw`(?:env[íi]\p{L}*|mand\p{L}*|transfier\p{L}*) (?:\p{L}+ )?dinero`,
  // Portuguese
  String.raw`${B}pag(?:ar|ue|uem|a|as|am|o|amento|ando)${END}`,
  String.raw`taxa de (?:inscri[çc][ãa]o|candidatura|registo|registro|participa[çc][ãa]o|teste|processamento)`,
  String.raw`cau[çc][ãa]o|transfer[êe]ncia banc[áa]ria|mensalidade|multicaixa`,
  String.raw`(?:envi\p{L}*|mand\p{L}*|transfir\p{L}*) (?:\p{L}+ )?dinheiro`,
  // German
  String.raw`bezahl|zahlung|zahlen sie|geb[üu]hr|[üu]berweis|kaution|anzahlung|bargeld`,
  String.raw`geld (?:senden|schicken)|(?:senden|schicken) sie (?:\p{L}+ )?geld`,
  // Russian
  String.raw`оплат|заплат|плат[её]ж|взнос|залог|депозит|наличн`,
  String.raw`регистрационн\p{L}* сбор`,
  String.raw`(?:отправ|перевед|переве|скин|вышл|пришл)\p{L}* (?:\p{L}+ )?(?:деньг|денег|сумм)|денежн\p{L}* перевод|перевод\p{L}* денег`,
  // Arabic (alef forms are written "ا": see normalizeText)
  String.raw`ادفع|تدفع|يدفع|الدفع|دفع (?:رسوم|مبلغ|المال)|رسوم|حوال[ةه]|تحويل (?:مالي|الاموال|المال|الفلوس|مبلغ)`,
  String.raw`فلوس|اموال|عربون|كاش|ويسترن|موني ?جرام|اورنج موني|اورانج موني`,
  // Chinese
  String.raw`付款|支付|缴费|缴纳|交费|报名费|手续费|中介费|押金|保证金|定金|订金|转账|汇款|打款|打钱|西联|现金|奖金|速汇金`,
  // Transfer services and mobile money
  String.raw`western ?union|money ?gram|ria money|world ?remit|remitly|taptap ?send|lemfi|express union`,
  String.raw`mobile ?money|orange ?money|mtn ?momo|${B}momo${END}|m-?pesa|airtel money|moov money|free money|ecocash|flooz|${B}t-?money${END}|wizall`,
  String.raw`wave (?:money|mobile)|(?:par|via|by|sur|on|por|pelo|per|через|عبر) wave${END}`,
  // An amount together with a request to pay or send (MONEY_AMOUNT and MONEY_REQUEST above, anywhere in the text).
  String.raw`^(?=[\s\S]*(?:${MONEY_AMOUNT.join("|")}))(?=[\s\S]*(?:${MONEY_REQUEST.join("|")}))`,
];

const PRIVATE_CONTACT = [
  // WhatsApp, also misspelt ("whatsap", "watsapp", "wats app", "wasap"), and its local names
  String.raw`${B}w+h*a*t*['’]?s+ ?a+p+${END}|${B}wh?at+ap+${END}|${B}gu?asap|zapzap|(?:pelo|no|via|por) zap${END}`,
  String.raw`واتس|وتساب|واتزاب|ва[тц]+с?ап|вотс?ап`,
  // Telegram, Signal, imo, Viber, WeChat
  String.raw`t[eé]l[eé]?[gq]r[a]m|телеграм|телега|ت[ي]?ل[ي]?[غجك]رام|电报`,
  String.raw`signal ?(?:app|:|\+?[0-9])|${B}(?:on|sur|via|par|by|en|no|em|auf|per|por) (?:signal|imo)${END}|${B}imo ?(?:app|:|\+?[0-9])|ايمو`,
  String.raw`v[iy]ber|فايبر|вайбер|wechat|weixin|微信`,
  // Instagram, Snapchat, TikTok, Messenger
  String.raw`instagram|insta ?[:@]|${B}ig ?:|snapchat|snap ?[:@]|tik ?tok|${B}messenger${END}|抖音|انستغرام|انستقرام|انستجرام|انستا|سناب|تيك ?توك|инстаграм|инсту|${B}инста${END}|снапчат|тик-?ток`,
  // Free email addresses
  String.raw`${B}(?:gmail|yahoo|hotmail|ymail|proton ?mail)|@outlook\.|@icloud\.|@live\.`,
];

export const OFFER_CHECK_RULES: readonly {
  flag: OfferCheckFlag;
  weight: number;
  pattern: RegExp;
}[] = [
  {
    flag: "asks_for_money",
    weight: 35,
    pattern: new RegExp(MONEY.join("|"), "iu"),
  },
  {
    flag: "guaranteed_visa",
    weight: 25,
    pattern: new RegExp(
      [
        String.raw`visa (?:garanti|assuré)|guaranteed visa|visa guaranteed`,
        String.raw`visado (?:garantizado|asegurado)|visa garantizada|visto (?:garantido|assegurado)`,
        String.raw`visum garantiert|garantiert\p{L}* visum`,
        String.raw`гарантированн\p{L}* виз|виз\p{L}* гарантирован`,
        String.raw`保证签证|签证保证|包签证|包办签证|保签`,
        String.raw`تاشير[ةه] مضمون|ضمان التاشير|فيزا مضمون`,
      ].join("|"),
      "iu",
    ),
  },
  {
    flag: "guaranteed_contract",
    weight: 20,
    pattern: new RegExp(
      [
        String.raw`contrat (?:garanti|assuré)|signature (?:garantie|assurée)|guaranteed (?:contract|signing)|contract guaranteed|100 ?%`,
        String.raw`contrato (?:garantizado|asegurado|garantido)|fichaje garantizado|assinatura garantida`,
        String.raw`vertrag garantiert|garantiert\p{L}* vertrag|vertragsgarantie`,
        String.raw`гарантированн\p{L}* контракт|контракт гарантирован`,
        String.raw`保证合同|合同保证|保证签约|包签约`,
        String.raw`عقد (?:احترافي )?مضمون|توقيع مضمون`,
      ].join("|"),
      "iu",
    ),
  },
  {
    flag: "private_contact",
    weight: 10,
    pattern: new RegExp(PRIVATE_CONTACT.join("|"), "iu"),
  },
  {
    flag: "urgency",
    weight: 10,
    pattern: new RegExp(
      [
        String.raw`urgent|derni[eè]re chance|places limit[ée]es|avant (?:vendredi|lundi|mardi|mercredi|jeudi|samedi|dimanche|demain|ce soir)|aujourd['’]hui|imm[ée]diatement`,
        String.raw`last chance|limited (?:places|spots|seats)|by (?:monday|tuesday|wednesday|thursday|friday|saturday|sunday|tomorrow|tonight)|${B}today${END}|right now|act now|immediately`,
        String.raw`[úu]ltima oportunidad|plazas limitadas|antes del? (?:lunes|martes|mi[ée]rcoles|jueves|viernes|s[áa]bado|domingo|mañana)|hoy mismo|inmediatamente`,
        String.raw`[úu]ltima oportunidade|vagas limitadas|at[ée] (?:segunda|ter[çc]a|quarta|quinta|sexta|s[áa]bado|domingo|amanh[ãa])|hoje mesmo|imediatamente`,
        String.raw`dringend|letzte chance|begrenzte pl[äa]tze|bis (?:montag|dienstag|mittwoch|donnerstag|freitag|samstag|sonntag|morgen)|sofort|heute noch`,
        String.raw`срочно|последний шанс|мест мало|количество мест ограничено|до (?:понедельника|вторника|среды|четверга|пятницы|субботы|воскресенья|завтра)|немедленно|сегодня же`,
        String.raw`紧急|最后机会|名额有限|周[一二三四五六日]前|星期[一二三四五六日天]前|立即|马上|今天之内`,
        String.raw`عاجل|فرص[ةه] اخير[ةه]|اخر فرص[ةه]|الاماكن محدود[ةه]|اماكن محدود[ةه]|قبل (?:الاثنين|الثلاثاء|الاربعاء|الخميس|الجمع[ةه]|السبت|الاحد|الغد)|فورا|حالا`,
      ].join("|"),
      "iu",
    ),
  },
  {
    flag: "identity_documents",
    weight: 10,
    pattern: new RegExp(
      [
        String.raw`passeport|passport|carte d['’]identit[ée]|pi[eè]ce d['’]identit[ée]|${B}cni${END}|id card|identity card|copy of your id|national id`,
        String.raw`pasaporte|passaporte|documento de identi|bilhete de identidade|c[ée]dula`,
        String.raw`reisepass|personalausweis|ausweiskopie|kopie (?:ihres|deines) (?:ausweises|passes)`,
        String.raw`паспорт|удостоверени\p{L}* личности`,
        String.raw`护照|身份证`,
        String.raw`جواز (?:ال)?سفر|بطاق[ةه] (?:ال)?هوي[ةه]|الهوي[ةه] الوطني[ةه]`,
      ].join("|"),
      "iu",
    ),
  },
];

export const offerCheckLevel = (score: number): OfferCheckLevel =>
  score >= 50 ? "high" : score >= 20 ? "medium" : "low";

// ---- Normalisation (B81) -------------------------------------------------------------------------------------

// Invisible characters, emoji variation selectors and the keycap mark ("7️⃣" = "7" + U+FE0F + U+20E3).
const INVISIBLE =
  /[\u00AD\u034F\u061C\u0640\u064B-\u065F\u0670\u115F\u1160\u17B4\u17B5\u180B-\u180F\u200B-\u200F\u202A-\u202E\u2060-\u2064\u2066-\u206F\u20E3\u3164\uFE00-\uFE0F\uFEFF\uFFA0]/gu;
const DECIMAL_DIGIT = /^\p{Nd}$/u;
// Circled and other enclosed digits, superscripts and subscripts (NFKC maps only some of them).
const DIGIT_RANGES: readonly [number, number, number][] = [
  // [first code point, last code point, value of the first]
  [0x2460, 0x2468, 1],
  [0x24f5, 0x24fd, 1],
  [0x2776, 0x277e, 1],
  [0x2780, 0x2788, 1],
  [0x278a, 0x2792, 1],
  [0x2070, 0x2070, 0],
  [0x00b9, 0x00b9, 1],
  [0x00b2, 0x00b3, 2],
  [0x2074, 0x2079, 4],
  [0x2080, 0x2089, 0],
  [0x24ea, 0x24ea, 0],
  [0x24ff, 0x24ff, 0],
  [0x1f100, 0x1f100, 0],
];

/** Plain character for a non-ASCII one (digits of every script, full-width and maths letters), or null. */
function plainChar(ch: string): string | null {
  const cp = ch.codePointAt(0) ?? 0;
  if (DECIMAL_DIGIT.test(ch)) {
    // Unicode decimal digits come in runs of 10 starting at 0: the value is the distance to the run's start.
    let start = cp;
    while (start > 0 && DECIMAL_DIGIT.test(String.fromCodePoint(start - 1)))
      start--;
    return String((cp - start) % 10);
  }
  for (const [first, last, value] of DIGIT_RANGES) {
    if (cp >= first && cp <= last) return String(value + cp - first);
  }
  if (cp >= 0xff01 && cp <= 0xff5e) return String.fromCharCode(cp - 0xfee0); // full-width ASCII
  if (cp >= 0x1d400 && cp <= 0x1d6a3) {
    // Mathematical bold, italic, script… letters: 52 per style (A–Z, a–z).
    const i = (cp - 0x1d400) % 52;
    return String.fromCharCode(i < 26 ? 65 + i : 71 + i);
  }
  if (cp >= 0x24b6 && cp <= 0x24cf)
    return String.fromCharCode(cp - 0x24b6 + 97); // Ⓐ–Ⓩ
  if (cp >= 0x24d0 && cp <= 0x24e9)
    return String.fromCharCode(cp - 0x24d0 + 97); // ⓐ–ⓩ
  if (cp === 0x3002 || cp === 0xff61) return "."; // 。
  return null;
}

/**
 * The text as the rules read it: Unicode NFKC, digits of every script as 0-9 (Arabic-Indic, Persian, full-width,
 * maths, circled, keycap emoji), no invisible characters or Arabic short vowels, spaces as plain spaces,
 * Arabic alef forms as "ا" and "ى" as "ي", lower case.
 */
export function normalizeText(text: string): string {
  return text
    .normalize("NFKC")
    .replace(INVISIBLE, "")
    .replace(/[^\x00-\x7F]/gu, (ch) => plainChar(ch) ?? ch)
    .replace(/\p{Zs}/gu, " ")
    .replace(/[أإآٱ]/gu, "ا")
    .replace(/ى/gu, "ي")
    .toLowerCase();
}

// Cyrillic and Greek letters that look like Latin ones ("whаtsаpp" with Cyrillic "а").
const CONFUSABLES: Readonly<Record<string, string>> = {
  а: "a",
  е: "e",
  ё: "e",
  о: "o",
  р: "p",
  с: "c",
  у: "y",
  х: "x",
  к: "k",
  м: "m",
  т: "t",
  н: "h",
  і: "i",
  ї: "i",
  ј: "j",
  ѕ: "s",
  ԁ: "d",
  ԛ: "q",
  ԝ: "w",
  һ: "h",
  ӏ: "l",
  ь: "b",
  α: "a",
  β: "b",
  ε: "e",
  ι: "i",
  κ: "k",
  ν: "v",
  ο: "o",
  ρ: "p",
  τ: "t",
  υ: "u",
  χ: "x",
  ω: "w",
  η: "n",
  γ: "y",
  ı: "i",
  ɑ: "a",
  ɡ: "g",
  ɩ: "i",
  ℓ: "l",
};
const LEET: Readonly<Record<string, string>> = {
  "0": "o",
  "1": "i",
  "3": "e",
  "4": "a",
  "5": "s",
  "7": "t",
  "@": "a",
  $: "s",
};
// Common endings of web addresses (not words such as "club", "pro" or "live", often typed after a full stop).
const TLD = String.raw`com|net|org|info|biz|io|co|app|xyz|online|site|shop|store|ly|gl|tv|africa|sn|ci|cm|ng|gh|ma|fr|be|ch|de|uk|es|pt|ru|cn|ke|za|tn|dz|ml|bf|ne|tg|bj|ga|cd|cg|gn|mr|ug|tz|rw|et|eg|br|ao|mz|cv|us|ca|ae|qa|sa|lu|nl|eu`;
const SEPARATORS = String.raw`[ .\-_*·|\/\\]`;

/**
 * Second reading of a normalised text, for words written to escape the rules: digits inside words ("wh4tsapp");
 * "(at)", "[dot]", " dot com"; look-alike letters in words that mix them with Latin ones (or are made only of
 * them); letters written one by one ("w h a t s a p p", "w.h.a.t.s.a.p.p", "s a h e l . c o m" → "sahel.com").
 */
export function wordForm(normalized: string): string {
  return normalized
    .replace(
      /([a-z])([013457@$]+)(?=[a-z])/gu,
      (_, letter: string, chars: string) =>
        letter + [...chars].map((c) => LEET[c] ?? c).join(""),
    )
    .replace(/ *[[({<] *(?:at|arobase|@) *[\]})>] */gu, "@")
    .replace(/ *[[({<] *(?:dot|point|punto|ponto|punkt) *[\]})>] */gu, ".")
    .replace(
      / +(?:dot|point|punto|ponto|punkt) +(?=(?:com|net|org|info|biz)(?![\p{L}\p{N}]))/gu,
      ".",
    )
    .replace(
      new RegExp(
        String.raw` +(?:at|arobase) +(?=[\p{L}\p{N}-]+ ?\. ?(?:${TLD})(?![\p{L}\p{N}]))`,
        "gu",
      ),
      "@",
    )
    .replace(/[\p{L}\p{M}]+/gu, (word) => {
      const chars = [...word];
      if (!chars.some((c) => c in CONFUSABLES)) return word;
      if (!/[a-z]/u.test(word) && !chars.every((c) => c in CONFUSABLES))
        return word;
      return chars.map((c) => CONFUSABLES[c] ?? c).join("");
    })
    .replace(
      new RegExp(
        String.raw`(^|[^\p{L}\p{N}])(\p{L}(?:${SEPARATORS}+\p{L}){2,})(?![\p{L}\p{N}])`,
        "gu",
      ),
      (_, before: string, run: string) =>
        before +
        (/ /u.test(run)
          ? run.replace(/[ \-_*·|\/\\]/gu, "")
          : run.replace(/[ .\-_*·|\/\\]/gu, "")),
    );
}

// "Contactfoot passport" is the site's player profile, not an identity document.
// The page is called "My passport" in every language: its name is not a request for an identity document either.
const SITE_NAMES =
  /contactfoot[ -]?(?:passport|passeport|pasaporte|passaporte|pass)|(?:passport|passeport|pasaporte|passaporte|паспорт) contactfoot|(?:my|mon|mi|meu|mein|мой) (?:passport|passeport|pasaporte|passaporte|pass|паспорт)|我的护照|جوازي الرياضي/gu;

function rulesFound(normalized: string, words: string): OfferCheckResult {
  const flags: OfferCheckFlag[] = [];
  let score = 0;
  for (const rule of OFFER_CHECK_RULES) {
    if (rule.pattern.test(normalized) || rule.pattern.test(words)) {
      flags.push(rule.flag);
      score += rule.weight;
    }
  }
  score = Math.min(100, score);
  return { score, level: offerCheckLevel(score), flags };
}

/** Looks for scam warning signs in an offer text. */
export function checkOffer(text: string): OfferCheckResult {
  const normalized = normalizeText(text);
  return rulesFound(normalized, wordForm(normalized));
}

// ---- Contact details and links (My space › Messages, Contactfoot Protect) --------------------------------
// Rule-based, like the checker above: nothing is hidden, the reader is warned.

const LINK_OR_EMAIL = new RegExp(
  [
    // A link or an email address
    String.raw`(?:https?:\/\/|www\.)[^\s]+`,
    String.raw`[\p{L}\p{N}._+-]+ ?@ ?[\p{L}\p{N}-]+ ?\. ?[\p{L}]{2,}`,
    // A bare domain ("sahel.com", "x.co", "sahel . com"), wa.me / t.me links
    String.raw`[\p{L}\p{N}_-]\.(?:${TLD})(?![\p{L}\p{N}_-])`,
    String.raw`[\p{L}\p{N}_-] ?\. ?(?:com|org)(?![\p{L}\p{N}_-])`,
    String.raw`${B}(?:wa ?\. ?me|(?:t|m|ig|fb)\.me|wa\.link)(?![\p{L}\p{N}])`,
    // A social media handle: "@sahel", "insta: sahel", "Snap: sahel_tel"
    String.raw`(?:^|[^\p{L}\p{N}_.@-])@[\p{L}_][\p{L}\p{N}_.]{1,29}`,
    String.raw`${B}(?:insta(?:gram)?|ig|snap(?:chat)?|tik ?tok|fb|facebook|telegram|tg|twitter) ?[:=] ?@?[\p{L}\p{N}_][\p{L}\p{N}_.]{1,29}`,
  ].join("|"),
  "iu",
);
// A phone number: at least 8 digits, with spaces, dots, dashes or brackets between them.
const PHONE = /\+?[0-9][0-9 ().-]{6,}[0-9]/gu;
// A phone number written in words (en, fr, es, pt): eight number words in a row.
const NUMBER_WORD = String.raw`(?:zero|z[ée]ro|cero|one|un|une|uno|um|uma|two|deux|dos|dois|duas|three|trois|tres|tr[êe]s|four|quatre|cuatro|quatro|five|cinq|cinco|six|seis|seven|sept|siete|sete|eight|huit|ocho|oito|nine|neuf|nueve|nove)`;
const PHONE_IN_WORDS = new RegExp(
  String.raw`${B}${NUMBER_WORD}(?:[ ,.-]+${NUMBER_WORD}){7,}${END}`,
  "u",
);
// Dates (2027-01-15, 15.01.2027, 15/01/2027, 15 01 2027) and seasons (2024-2025, 2024/25) are not phone numbers.
const DATES =
  /(^|[^0-9.+-])(?:[0-9]{4}[-./][0-9]{1,2}[-./][0-9]{1,2}|[0-9]{1,2}[-./][0-9]{1,2}[-./][0-9]{4}|(?:19|20)[0-9]{2} ?[-/–] ?(?:(?:19|20)[0-9]{2}|[0-9]{2}))(?![0-9.-]?[0-9])/gu;
const SPACED_DATES =
  /(^|[^0-9.+ -]|[^0-9.+-] )(?:0?[1-9]|[12][0-9]|3[01]) (?:0?[1-9]|1[0-2]) (?:19|20)[0-9]{2}(?![ .-]?[0-9])/gu;
// Lists of years ("2003 2004 2005") and of scores ("2-1 3-0 1-1") are not phone numbers either.
const YEARS = /^(?:19|20)[0-9]{2}(?:[ .-]+(?:19|20)[0-9]{2})+$/u;
const SCORES = /^1?[0-9] ?- ?1?[0-9](?: +1?[0-9] ?- ?1?[0-9])+$/u;

// Amounts are not phone numbers either (B62): "12 000 000 FCFA", "€ 1.500.000", "Salary 15 000 000 per year".
// A run of digits is an amount when it is written in thousands (first group 1-3 digits not starting with 0, then
// groups of exactly three, optional cents) and either has a currency next to it or ends in "000". Phone numbers
// written in pairs (07 12 34 56 78), with "+" or with a leading 0 stay phone numbers.
const THOUSANDS = /^[1-9][0-9]{0,2}(?:[ .][0-9]{3})+(?:[.,][0-9]{1,2})?$/u;
const CURRENCY = String.raw`(?:f ?cfa|cfa|xof|xaf|francs?|fr|f|eur|euros?|€|usd|us\$|\$|dollars?|gbp|£|pounds?|livres?|mad|dirhams?|dh|ngn|naira|₦|ghs|cedis?|₵|kes|zar|rands?|dzd|tnd|egp|gnf|cdf)`;
const CURRENCY_AFTER = new RegExp(
  String.raw`^ ?${CURRENCY}(?![\p{L}\p{N}])`,
  "iu",
);
const CURRENCY_BEFORE = new RegExp(
  String.raw`(?:^|[^\p{L}\p{N}])${CURRENCY} ?$`,
  "iu",
);

function isAmount(run: string, before: string, after: string): boolean {
  if (!THOUSANDS.test(run) || /\+ ?$/u.test(before)) return false;
  return (
    CURRENCY_AFTER.test(after) ||
    CURRENCY_BEFORE.test(before) ||
    /[0-9][ .]000$/u.test(run)
  );
}

function contactFound(normalized: string, words: string): boolean {
  if (
    LINK_OR_EMAIL.test(normalized) ||
    LINK_OR_EMAIL.test(words) ||
    PHONE_IN_WORDS.test(normalized)
  )
    return true;
  const clean = normalized.replace(DATES, "$1 ").replace(SPACED_DATES, "$1 ");
  return [...clean.matchAll(PHONE)].some((m) => {
    const run = m[0];
    const start = m.index ?? 0;
    const end = start + run.length;
    return (
      run.replace(/[^0-9]/gu, "").length >= 8 &&
      !YEARS.test(run) &&
      !SCORES.test(run) &&
      !isAmount(
        run,
        clean.slice(Math.max(0, start - 12), start),
        clean.slice(end, end + 12),
      )
    );
  });
}

/** The text gives a phone number, an email address, a link or a social media handle (a way to leave Contactfoot). */
export function hasOutsideContact(text: string): boolean {
  const normalized = normalizeText(text);
  return contactFound(normalized, wordForm(normalized));
}

export interface MessageCheckResult extends OfferCheckResult {
  /** Phone number, email address, link or social media handle found. */
  outsideContact: boolean;
}

/** Offer checker signs plus contact details or links, for a message (or any text) received from someone. */
export function checkMessage(text: string): MessageCheckResult {
  const normalized = normalizeText(text).replace(SITE_NAMES, "");
  const words = wordForm(normalized);
  return {
    ...rulesFound(normalized, words),
    outsideContact: contactFound(normalized, words),
  };
}
