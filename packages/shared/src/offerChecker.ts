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
// Start and end of a Latin word only (B84), for app names glued to Chinese or Arabic text ("请加我的WhatsApp").
const BL = String.raw`(?:^|[^a-z0-9])`;
const ENDL = String.raw`(?![a-z])`;

// B84: an amount written without a currency ("20 000", "5000", "50k"). Not a year, and not a number of videos, photos,
// minutes, players, matches… ("Send 100 videos"), nor a percentage ("give 100%").
const BARE_AMOUNT = String.raw`(?!(?:19|20)[0-9]{2}(?![0-9]|[ .,][0-9]{3}))(?:[0-9]{1,3}(?:[ .,][0-9]{3})+|[0-9]{3,}|[0-9]+ ?k${ENDL})(?![0-9]| ?(?:%|percent|pour ?cent|por ?cien\p{L}*|por ?cento|prozent|процент|videos?|vid[ée]os?|v[íi]deos?|photos?|fotos?|clips?|images?|pictures?|pics?|minutes?|mins?|km|m${END}|cm|kg|players?|joueurs?|jugador\p{L}*|jogador\p{L}*|spieler|followers?|abonn\p{L}*|seguidor\p{L}*|views?|vues|likes?|matches|matchs?|games?|partidos?|jogos?|spiele|goals?|buts?|видео|фото|минут|игрок\p{L}*|матч\p{L}*|视频|照片|分钟|球员|比赛|فيديو|صور|دقيق|لاعب|مباري|مباراة))`;
// A salary or a monthly price after the amount is not a request to pay ("On paie 300 000 F par mois").
const NOT_SALARY = String.raw`(?![^.!?\n]{0,30}(?:par mois|\/ ?mois|per month|a month|\/ ?month|monthly|mensuel|por mes|al mes|mensual|por m[êe]s|mensal|im monat|pro monat|monatlich|в месяц|ежемесячн|每月|月薪|شهري|في الشهر|salaire|salary|salario|sal[áa]rio|gehalt|зарплат|工资|راتب))`;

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
  String.raw`${B}envo[yi]\p{L}*|${B}transf[ée]r(?:er|ez|e)${END}|${B}vers(?:er|ez|e|ement)${END}|${B}r[ée]gl(?:er|ez)${END}`,
  // English
  String.raw`${B}(?:send|transfer|wire|bring)${END}`,
  // Spanish and Portuguese ("transferido": transfer news, not a request; "tarifa": a photographer's price, B85)
  String.raw`${B}(?:env[íi](?:a|e|en|em|ar|ad|as|ame|anos)|mand(?:a|e|en|em|ar|ad|ame)|transfier(?:a|e|en)|transfir(?:a|am)|transferir|deposit(?:a|e|en|em|ar))${END}`,
  String.raw`${B}(?:cuota|comisi[óo]n|matr[íi]cula|taxa|comiss[ãa]o)${END}`,
  // German
  String.raw`${B}(?:send(?:en|e|et)|schick(?:en|e|t))${END}`,
  // Russian
  String.raw`(?:отправ|перевед|переве|перечисл|скин|вышл|пришл)\p{L}*|${B}(?:сбор|комисси|внес|внест)\p{L}*`,
  // Chinese ("费用" alone is a price, B85)
  String.raw`发给|转给|汇给|寄给|打给|转到|打到`,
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
  String.raw`envoy(?:er|ez|e) (?:de l['’]argent|l['’]argent)`,
  String.raw`virement`,
  String.raw`transf[ée]r(?:er|ez|e)? (?:de l['’]argent|d['’]argent|l['’]argent)`,
  String.raw`(?:en esp[èe]ces|argent liquide|transcash|coupons? pcs|neosurf|carte cadeau)`,
  // English
  String.raw`${B}fees?${END}`,
  String.raw`${B}pay(?:ing|ment)?${END}`,
  String.raw`deposit`,
  String.raw`send (?:(?:us|me|him|her|the) )?(?:money|cash|[$€£])`,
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
  String.raw`付款|支付|缴费|缴纳|交费|报名费|试训费|测试费|注册费|手续费|中介费|押金|保证金|定金|订金|转账|汇款|打款|打钱|西联|现金|奖金|速汇金`,
  // Transfer services and mobile money
  String.raw`western ?union|money ?gram|ria money|world ?remit|remitly|taptap ?send|lemfi|express union`,
  String.raw`mobile ?money|orange ?money|mtn ?momo|${B}momo${END}|m-?pesa|airtel money|moov money|free money|ecocash|flooz|${B}t-?money${END}|wizall`,
  String.raw`wave (?:money|mobile)|(?:par|via|by|sur|on|por|pelo|per|через|عبر) wave${END}`,
  // B84: a request to pay or send right before an amount without a currency ("verser 20 000", "Envoie-moi 50 000",
  // "Send 50k", "Кинь 500", "حول 5000"); in Chinese with 元/块 ("先交500元", "转500元给我").
  String.raw`${B}(?:vers(?:er|ez|e)|envoi(?:e|es)?|envoy(?:er|ez|ons)|pa(?:ie|ye|yez|yer)|d[ée]pos(?:e|ez|er)|transf[ée]r(?:e|ez|er)|r[ée]gl(?:e|ez|er)|send|pay|transfer|wire|drop|deposit|env[íi](?:a|e|en|ar|ame)|mand(?:a|e|en|ar|ame)|pag(?:a|ue|uen|ar)|abon(?:a|e|en|ar)|ingres(?:a|e|en|ar)|deposit(?:a|e|en|ar)|transfier(?:a|e|en)|transfir(?:a|am)|[üu]berweis(?:e|en|t)|schick(?:e|en|t)?|sende|senden|перевед\p{L}*|переве(?:ди|дите)|скин\p{L}*|кин(?:ь|ьте)|отправ\p{L}*|внес(?:и|ите|ти)|заплат\p{L}*|оплат\p{L}*|حول|حولي|حولوا|ارسل|ارسلي|ابعث|ابعت|ادفع|تحويل)(?:[ -](?:me|moi|nous|us|him|her|lui|leur|mir|uns|мне|нам|لي))? ${BARE_AMOUNT}${NOT_SALARY}`,
  String.raw`(?:交|转|付|打|汇|充)(?:我|给我)?[0-9][0-9,.]* ?(?:元|块|美元|欧元|万)`,
  // B84: a contribution, charge, cost or phone credit with an amount ("Participation de 25 000 F", "processing cost
  // 100$", "Top up my airtime with 5000").
  String.raw`${B}(?:participation|participa[çc][ãa]o|contribution|contribu(?:e|er|ez|te|ir)|contribuci[óo]n|contribui[çc][ãa]o|aporte|beitrag|unkosten|charges?|costs?|airtime|cr[ée]dit|recharge|top ?up|مساهم[ةه])${END}(?:[ :]+\p{L}+){0,3}[ :]+(?:[$€£₦₵₽¥] ?)?${BARE_AMOUNT}${NOT_SALARY}`,
  // B84: an amount for the trial, the file or the registration ("Kosten von 200 Euro für die Probe").
  String.raw`(?:[0-9]{1,3}(?:[ .,][0-9]{3})+|[0-9]{3,}|[0-9]+ ?(?:[$€£₦₵₽¥]|euros?|eur|usd|dollars?|naira|f ?cfa|cfa|francs?|f${END})|[$€£₦₵₽¥] ?[0-9]+)(?: \p{L}+){0,2} (?:for (?:the )?(?:trial|test|registration|form|application|file)|pour (?:l['’] ?|le |la )?(?:essai|test|dossier|inscription|formulaire)|para (?:la |el |a |o )?(?:prueba|inscripci[óo]n|registro|teste|inscri[çc][ãa]o|formulario|formul[áa]rio)|f[üu]r (?:die |das |den )?(?:probe\p{L}*|anmeldung|registrierung|bewerbung|test)|за (?:просмотр|регистрац\p{L}*|участие|оформлени\p{L}*)|(?:مقابل|من اجل) (?:الاختبار|التسجيل|التجرب[ةه]))${END}`,
  // Brazilian Pix transfers and "une petite enveloppe" (a bribe).
  String.raw`${B}(?:um|o|no|via|por|de|faz|fazer|manda|mande) pix${END}|${B}pix de [0-9]|chave pix|petite enveloppe`,
  // An amount together with a request to pay or send (MONEY_AMOUNT and MONEY_REQUEST above, anywhere in the text).
  String.raw`^(?=[\s\S]*(?:${MONEY_AMOUNT.join("|")}))(?=[\s\S]*(?:${MONEY_REQUEST.join("|")}))`,
];

const PRIVATE_CONTACT = [
  // WhatsApp, also misspelt ("whatsap", "watsapp", "wats app", "whats-app", "wasap", "wapp", "WA me"), and its local
  // names. Latin app names also match when glued to Chinese or Arabic text (BL, ENDL; B84).
  String.raw`${BL}w+h*a*t*['’]?s+[ -]?a+p+${ENDL}|${BL}wh?at+ap+${ENDL}|${BL}gu?asap|zapzap|(?:pelo|no|via|por) zap${END}|${BL}wapp${ENDL}|${BL}wa (?:me|moi)${ENDL}|${BL}(?:on|sur|via|par|por|pelo|em|auf|by) wa(?![a-z.])`,
  String.raw`واتس|وتساب|واتزاب|ва[тц]+с?ап|вотс?ап`,
  // Telegram, Signal, imo, Viber, WeChat ("vx"), QQ, LINE, Skype, KakaoTalk ("Referee signal: offside" and "Imo
  // 2019" are not apps: see NOT_SIGNS and the 6 digits after imo or signal, B85)
  String.raw`t[eé]l[eé]?[gq]r[a]m|телеграм|телег[аеиуо]${END}|ت[ي]?ل[ي]?[غجك]رام|电报`,
  String.raw`signal ?(?:app|:|\+?[0-9](?:[ .-]?[0-9]){5,})|${B}(?:on|sur|via|par|by|en|no|em|auf|per|por) (?:signal|imo)${END}|${B}imo ?(?:app|:|\+?[0-9](?:[ .-]?[0-9]){5,})|ايمو`,
  String.raw`v[iy]ber|فايبر|вайбер|wechat|weixin|微信|${BL}vx${ENDL}|v信|薇信|${BL}qq${ENDL}`,
  String.raw`${BL}line(?: ?id| app)? ?:|${BL}line (?:id|app)${ENDL}|${BL}skype${ENDL}|скайп|سكايب|kakao`,
  // Instagram, Snapchat, TikTok, Facebook, Messenger, VK
  String.raw`instagram|insta ?[:@]|${B}ig ?:|snapchat|snap ?[:@]|tik ?tok|${BL}messenger${ENDL}|抖音|انستغرام|انستقرام|انستجرام|انستا|سناب|تيك ?توك|инстаграм|инсту|${B}инста${END}|снапчат|тик-?ток`,
  String.raw`facebook|${BL}fb${ENDL}|фейсбук|${B}фб${END}|فيسبوك|فيس بوك|脸书|${BL}vk(?:ontakte)?${ENDL}|вконтакт|${B}вк${END}`,
  // "DM me", "in my DMs", "on insta", "écris-moi sur insta", "напиши в личку", "私信我"
  String.raw`${BL}dm (?:me|moi)${ENDL}|${BL}(?:my|mes|en|par|in|by|via|por|em) dms?${ENDL}|${BL}(?:on|sur|en|via|par|no|na|em|auf|by|por|pelo) (?:insta|ig|fb|snap|vk|tg)${ENDL}|${B}(?:en|par) mp${END}|${B}(?:por|al) (?:md|privado)${END}|${B}no (?:pv|privado)${END}|в личк|${B}в лс${END}|私信|私聊|على الخاص|راسلني خاص`,
  // Free email addresses
  String.raw`${B}(?:gmail|yahoo|hotmail|ymail|proton ?mail)|@outlook\.|@icloud\.|@live\.|جيميل|جي ميل|هوتميل|ياهو`,
];

// B84: app names written with one wrong, missing or extra letter ("telegrm", "whtsapp", "instgram") or without
// vowels ("tlgrm", "whtspp"). Compared word by word on the Latin words of the text (wordForm).
const APP_NAMES = [
  "whatsapp",
  "telegram",
  "instagram",
  "snapchat",
  "facebook",
  "wechat",
  "tiktok",
  "kakaotalk",
];
const consonants = (word: string): string =>
  word.replace(/[aeiouy]/gu, "").replace(/(.)\1+/gu, "$1");
const APP_CONSONANTS = new Set(APP_NAMES.map(consonants));

/** Levenshtein distance between two short ASCII words. */
function editDistance(a: string, b: string): number {
  let row = Array.from({ length: b.length + 1 }, (_, j) => j);
  for (let i = 1; i <= a.length; i++) {
    const next = [i];
    for (let j = 1; j <= b.length; j++)
      next[j] = Math.min(
        row[j] + 1,
        next[j - 1] + 1,
        row[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1),
      );
    row = next;
  }
  return row[b.length];
}

function misspeltApp(words: string): boolean {
  return (words.match(/[a-z]+/gu) ?? []).some(
    (word) =>
      word.length >= 5 &&
      (APP_CONSONANTS.has(consonants(word)) ||
        APP_NAMES.some(
          (name) =>
            Math.abs(name.length - word.length) <= 1 &&
            editDistance(word, name) <= 1,
        )),
  );
}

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
        String.raw`contrat (?:garanti|assuré)|signature (?:garantie|assurée)|guaranteed (?:contract|signing)|contract guaranteed`,
        // "100%" only next to a promise ("100% sûr", "garanti à 100%"), not "I gave 100% in training"
        String.raw`100 ?% ?(?:garanti|guarantee|assur|sure|s[uû]r|segur|garantiz|garantid|garantiert|sicher|гарант|保证|مضمون)|(?:garanti|guaranteed|assur[ée]|garantizad|garantid|garantiert|гарантирован)\p{L}* (?:à |a |zu |на )?100 ?%|保证100 ?%|مضمون 100 ?%`,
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

// Superscript (modifier) letters, "ʷʰᵃᵗˢᵃᵖᵖ": NFKC reads them; the map is for the PHP copy on hosts without intl (B84).
const MODIFIER_LETTERS: Readonly<Record<number, string>> = {
  0x02b0: "h",
  0x02b2: "j",
  0x02b3: "r",
  0x02b7: "w",
  0x02b8: "y",
  0x02e1: "l",
  0x02e2: "s",
  0x02e3: "x",
  0x1d2c: "a",
  0x1d2e: "b",
  0x1d30: "d",
  0x1d31: "e",
  0x1d33: "g",
  0x1d34: "h",
  0x1d35: "i",
  0x1d36: "j",
  0x1d37: "k",
  0x1d38: "l",
  0x1d39: "m",
  0x1d3a: "n",
  0x1d3c: "o",
  0x1d3e: "p",
  0x1d3f: "r",
  0x1d40: "t",
  0x1d41: "u",
  0x1d42: "w",
  0x1d43: "a",
  0x1d47: "b",
  0x1d48: "d",
  0x1d49: "e",
  0x1d4d: "g",
  0x1d4f: "k",
  0x1d50: "m",
  0x1d52: "o",
  0x1d56: "p",
  0x1d57: "t",
  0x1d58: "u",
  0x1d5b: "v",
  0x1d9c: "c",
  0x1da0: "f",
  0x1dbb: "z",
  0x2071: "i",
  0x207f: "n",
};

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
  return MODIFIER_LETTERS[cp] ?? null;
}

/**
 * The text as the rules read it: Unicode NFKC, digits of every script as 0-9 (Arabic-Indic, Persian, full-width,
 * maths, circled, keycap emoji), no invisible characters or Arabic short vowels, spaces as plain spaces,
 * Arabic alef forms as "ا" and "ى" as "ي", lower case. A full stop between a word and a capitalised short word that is
 * also a web address ending ("Dakar.Ma famille") is a new sentence, not a link: a space is put after it (B85).
 */
export function normalizeText(text: string): string {
  return text
    .normalize("NFKC")
    .replace(INVISIBLE, "")
    .replace(/[^\x00-\x7F]/gu, (ch) => plainChar(ch) ?? ch)
    .replace(/\p{Zs}/gu, " ")
    .replace(/[أإآٱ]/gu, "ا")
    .replace(/ى/gu, "ي")
    .replace(
      /(\p{Ll})\.(?=(?:Ma|Me|De|Es|Ne|Et|Sa|Ca|Us|Be|Co)(?![\p{L}\p{N}]))/gu,
      "$1. ",
    )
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
// Common endings of web addresses (not words such as "club", "pro" or "live", often typed after a full stop: those
// count only with a path, "sahel.club/apply").
const TLD = String.raw`com|net|org|info|biz|io|co|app|xyz|online|site|shop|store|ly|gl|tv|africa|sn|ci|cm|ng|gh|ma|fr|be|ch|de|uk|es|pt|ru|cn|ke|za|tn|dz|ml|bf|ne|tg|bj|ga|cd|cg|gn|mr|ug|tz|rw|et|eg|br|ao|mz|cv|us|ca|ae|qa|sa|lu|nl|eu|me|top|space|ee|tk|icu|vip|cc|ws`;
const SEPARATORS = String.raw`[ .\-_*·|\/\\]`;

/**
 * Second reading of a normalised text, for words written to escape the rules: digits inside words ("wh4tsapp");
 * "(at)", "[dot]", "(.)", " dot com", "собака … точка ru", "arroba", "艾特"; look-alike letters in words that mix them
 * with Latin ones (or are made only of them); letters written one by one ("w h a t s a p p", "w.h.a.t.s.a.p.p",
 * "W h @ t s @ p p", "s a h e l . c o m" → "sahel.com").
 */
export function wordForm(normalized: string): string {
  return normalized
    .replace(
      /([a-z])([013457@$]+)(?=[a-z])/gu,
      (_, letter: string, chars: string) =>
        letter + [...chars].map((c) => LEET[c] ?? c).join(""),
    )
    .replace(/ *[[({<] *(?:at|arobase|@) *[\]})>] */gu, "@")
    .replace(/ *[[({<] *(?:dot|point|punto|ponto|punkt|\.) *[\]})>] */gu, ".")
    .replace(
      / +(?:dot|point|punto|ponto|punkt|точка|نقط[ةه]|دوت) +(?=(?:com|net|org|info|biz)(?![\p{L}\p{N}]))/gu,
      ".",
    )
    .replace(
      new RegExp(
        String.raw` +(?:dot|точка|نقط[ةه]|دوت) +(?=(?:${TLD})(?![\p{L}\p{N}]))`,
        "gu",
      ),
      ".",
    )
    .replace(/ *(?:دوت|نقط[ةه]) *كوم(?![\p{L}])/gu, ".com")
    .replace(
      new RegExp(
        String.raw`(?: +(?:at|arobase|arroba|собака|ات) +| *艾特 *)(?=[\p{L}\p{N}-]+ ?\. ?(?:${TLD})(?![\p{L}\p{N}]))`,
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
        String.raw`(^|[^\p{L}\p{N}])(\p{L}(?:${SEPARATORS}+[\p{L}@$]){2,})(?![\p{L}\p{N}])`,
        "gu",
      ),
      (_, before: string, run: string) =>
        before +
        (/ /u.test(run)
          ? run.replace(/[ \-_*·|\/\\]/gu, "")
          : run.replace(/[ .\-_*·|\/\\]/gu, "")
        )
          .replace(/@/gu, "a")
          .replace(/\$/gu, "s"),
    );
}

// Number words of the 8 site languages, read as digits for phone numbers ("seven seven one…", "семь семь один…").
const NUMBER_WORDS: ReadonlyMap<string, string> = new Map(
  (
    [
      ["0", "zero zéro cero null ноль нуль صفر"],
      ["1", "one un une uno um uma eins один одна واحد"],
      ["2", "two deux dos dois duas zwei zwo два две اثنان اثنين"],
      ["3", "three trois tres três drei три ثلاثة ثلاثه ثلاث"],
      ["4", "four quatre cuatro quatro vier четыре اربعة اربعه اربع"],
      ["5", "five cinq cinco fünf пять خمسة خمسه خمس"],
      ["6", "six seis sechs шесть ستة سته ست"],
      ["7", "seven sept siete sete sieben семь سبعة سبعه سبع"],
      ["8", "eight huit ocho oito acht восемь ثمانية ثمانيه ثمان"],
      ["9", "nine neuf nueve nove neun девять تسعة تسعه تسع"],
    ] as const
  ).flatMap(([digit, words]) =>
    words.split(" ").map((w): [string, string] => [w, digit]),
  ),
);
const CJK_DIGITS: Readonly<Record<string, string>> = {
  〇: "0",
  零: "0",
  一: "1",
  幺: "1",
  二: "2",
  两: "2",
  三: "3",
  四: "4",
  五: "5",
  六: "6",
  七: "7",
  八: "8",
  九: "9",
};

/**
 * Third reading, for phone numbers only (B84): number words in the 8 languages and Chinese numerals as digits, letters
 * that stand for digits inside numbers ("O7 I2", "77l234567"), no emoji between digits ("7⚽7⚽1").
 */
export function numericForm(normalized: string): string {
  return normalized
    .replace(/[〇零一幺二两三四五六七八九]/gu, (c) => CJK_DIGITS[c] ?? c)
    .replace(/[\p{L}\p{N}]+/gu, (word) => {
      const digit = NUMBER_WORDS.get(word);
      if (digit !== undefined) return digit;
      return /^[0-9oil]+$/u.test(word) &&
        /[0-9]/u.test(word) &&
        /[oil]/u.test(word)
        ? word.replace(/o/gu, "0").replace(/[il]/gu, "1")
        : word;
    })
    .replace(/([0-9]) ?\p{So}+ ?(?=[0-9])/gu, "$1");
}

// B85: "the club pays the trip" (the club pays, the reader is not asked to) and "Referee signal: offside" are not
// warning signs: these phrases are taken out before the rules run.
const NOT_SIGNS = new RegExp(
  [
    String.raw`(?:club|clube|verein|klub|клуб)(?: (?!you|vous|tu|usted|ustedes|voc[êe]|du|sie|ты|вы|where|o[uù]|donde|onde|wo|где)[\p{L}-]+)? (?:pays|pay|paie|paye|payera|paiera|prend|covers?|paga|pagar[áa]?|cubre|cobre|assume|asume|zahlt|bezahlt|[üu]bernimmt|erstattet|verse|versera|оплачивает|оплатит|платит|берет|берёт|покрывает)${END}`,
    String.raw`(?:俱乐部|球队)(?:将|会|负责)?(?:支付|承担|负担|报销|提供)|由(?:俱乐部|球队)(?:支付|承担|负责)`,
    String.raw`(?:ال)?نادي(?: \p{L}+)? (?:يدفع|سيدفع|يتكفل|سيتكفل|يتحمل|سيتحمل)|(?:يدفع|سيدفع|يتكفل|سيتكفل|يتحمل|سيتحمل) (?:ال)?نادي`,
    String.raw`(?:referee|arbitre|[áa]rbitro|schiedsrichter|судь\p{L}*|裁判|الحكم)(?:['’]s)? (?:signal|сигнал)`,
    // B88: a fee or payment that is denied ("no fee is ever asked", "aucun frais", "keine Gebühr", "不收任何费用").
    String.raw`${B}(?:no|aucune?s?|sans|pas de|jamais de|z[ée]ro|never|without|sin|ning[úu]na?|sem|nenhuma?|keine?n?|ohne|без|никаких)(?: (?!pa[yig]|zahl|bezahl|оплат|плат)[\p{L}'’-]+){0,2} (?:fees?|frais|payments?|paiements?|cuotas?|pagos?|taxas?|pagamentos?|geb[üu]hr\p{L}*|zahlung\p{L}*|взнос\p{L}*|оплат\p{L}*|плат\p{L}*|сбор\p{L}*)${END}|geb[üu]hrenfrei|不(?:收|需要?|用)(?:取|交|付)?(?:任何)?(?:试训|报名|注册)?费用?|(?:بدون|بلا|دون)(?: \p{L}+){0,2} (?:رسوم|دفع|مصاريف)`,
  ].join("|"),
  "gu",
);

// "Contactfoot passport" is the site's player profile, not an identity document.
// The page is called "My passport" in every language: its name is not a request for an identity document either.
const SITE_NAMES =
  /contactfoot[ -]?(?:passport|passeport|pasaporte|passaporte|pass)|(?:passport|passeport|pasaporte|passaporte|паспорт) contactfoot|(?:my|mon|mi|meu|mein|мой) (?:passport|passeport|pasaporte|passaporte|pass|паспорт)|我的护照|جوازي الرياضي/gu;

function rulesFound(normalized: string, words: string): OfferCheckResult {
  const flags: OfferCheckFlag[] = [];
  let score = 0;
  for (const rule of OFFER_CHECK_RULES) {
    if (
      rule.pattern.test(normalized) ||
      rule.pattern.test(words) ||
      (rule.flag === "private_contact" && misspeltApp(words))
    ) {
      flags.push(rule.flag);
      score += rule.weight;
    }
  }
  score = Math.min(100, score);
  return { score, level: offerCheckLevel(score), flags };
}

/** Looks for scam warning signs in an offer text. */
export function checkOffer(text: string): OfferCheckResult {
  const normalized = normalizeText(text).replace(NOT_SIGNS, " ");
  return rulesFound(normalized, wordForm(normalized));
}

// ---- Contact details and links (My space › Messages, Contactfoot Protect) --------------------------------
// Rule-based, like the checker above: nothing is hidden, the reader is warned.

const LINK_OR_EMAIL = new RegExp(
  [
    // A link or an email address ("hxxp://", "https:// sahel", "www sahel com")
    String.raw`(?:h[tx]{2}ps? ?: ?\/\/|${B}www ?[. ] ?)[^\s]+|h[tx]{2}ps? ?: ?\/\/ [\p{L}\p{N}_-]+(?:[\/:]|\.[\p{L}\p{N}]|(?![\s\S]))`,
    String.raw`[\p{L}\p{N}._+-]+ ?@ ?[\p{L}\p{N}-]+ ?\. ?[\p{L}]{2,}`,
    // A bare domain ("sahel.com", "x.co", "sahel . com"), wa.me / t.me links
    String.raw`[\p{L}\p{N}_-]\.(?:${TLD})(?![\p{L}\p{N}_-])`,
    String.raw`[\p{L}\p{N}_-] ?\. ?(?:com|org)(?![\p{L}\p{N}_-])|[\p{L}\p{N}_-],(?:com|net|org)(?![\p{L}\p{N}_-])`,
    // Any ending followed by a path ("linktr.ee/sahel", "sahel.club/apply")
    String.raw`[\p{L}\p{N}_-]\.[a-z]{2,10}\/[\p{L}\p{N}]`,
    String.raw`${B}(?:wa ?\. ?me|(?:t|m|ig|fb)\.me|wa\.link|me ?\. ?wa)(?![\p{L}\p{N}])|${B}(?:t|ig|fb) ?\. ?me ?\/`,
    // A social media handle: "@sahel", "insta: sahel", "Snap: sahel_tel"
    String.raw`(?:^|[^\p{L}\p{N}_.@-])@[\p{L}_][\p{L}\p{N}_.]{1,29}`,
    String.raw`${B}(?:insta(?:gram)?|ig|snap(?:chat)?|tik ?tok|fb|facebook|telegram|tg|twitter|vk|skype|line|kakao(?:talk)?) ?[:=] ?@?[\p{L}\p{N}_][\p{L}\p{N}_.]{1,29}`,
    // Without ":" when the name has "_", "." or a digit (B84): "insta sahel_tel", "fb sahel.tel", "my snap is sahel_tel"
    String.raw`${BL}(?:insta(?:gram)?|ig|snap(?:chat)?|tik ?tok|fb|facebook|telegram|tg|twitter|vk|skype|kakao(?:talk)?)(?: (?:is|est|es|é|ist|id))? @?[a-z_][a-z0-9_]*(?:[_0-9]|\.[a-z0-9])`,
  ].join("|"),
  "iu",
);
// A phone number: at least 8 digits, with spaces, dots, dashes, brackets, slashes, underscores, commas or line breaks
// between them (B84). Read on numericForm, so numbers written in words or Chinese numerals count too.
const PHONE = /\+?[0-9](?:[0-9 ().\/_,-]|\r?\n){6,}[0-9]/gu;
// Dates (2027-01-15, 15.01.2027, 15/01/2027, 15 01 2027) and seasons (2024-2025, 2024/25) are not phone numbers.
const DATES =
  /(^|[^0-9.+-])(?:[0-9]{4}[-./][0-9]{1,2}[-./][0-9]{1,2}|[0-9]{1,2}[-./][0-9]{1,2}[-./][0-9]{4}|(?:19|20)[0-9]{2} ?[-/–] ?(?:(?:19|20)[0-9]{2}|[0-9]{2}))(?![0-9.-]?[0-9])/gu;
const SPACED_DATES =
  /(^|[^0-9.+ -]|[^0-9.+-] )(?:0?[1-9]|[12][0-9]|3[01]) (?:0?[1-9]|1[0-2]) (?:19|20)[0-9]{2}(?![ .-]?[0-9])/gu;
// Lists of years ("2003 2004 2005") and of scores ("2-1 3-0 1-1") are not phone numbers either.
const YEARS = /^(?:19|20)[0-9]{2}(?:[ .,\/\r\n-]+(?:19|20)[0-9]{2})+$/u;
const SCORES = /^1?[0-9] ?- ?1?[0-9](?:[ ,]+1?[0-9] ?- ?1?[0-9])+$/u;

// B85: lists of small numbers are not phone numbers either ("Goals: 12 15 9 21 7 3", "Shirt numbers 7 9 10 11 14 17
// 19 21"): groups of 1-2 digits between spaces or commas, right after or before a word about matches, goals, seasons
// or shirts, or mixing 1- and 2-digit groups (6 or more, never three 1-digit groups in a row: a number written digit
// by digit, "7 7 1 2 3 4 5 6 7", stays a phone number).
const STATS = String.raw`goals?|buts?|matchs?|matches|games?|apps|appearances|assists?|stats?|statisti\p{L}*|seasons?|saisons?|shirts?|jerseys?|maillots?|dorsal\p{L}*|camis\p{L}*|goles|partidos|temporadas?|gols|jogos|partidas|tore|spiele|trikot\p{L}*|голы|голов|матч\p{L}*|игр\p{L}*|сезон\p{L}*|اهداف|الاهداف|مباريات|المباريات|موسم|المواسم|قميص|points|pts|minutes`;
const STATS_BEFORE = new RegExp(
  String.raw`(?:(?:^|[^\p{L}\p{N}])(?:${STATS})|进球|比赛|赛季|球衣|出场)(?:[ :,.-]+\p{L}+){0,2}[ :,.-]*(?![\s\S])`,
  "u",
);
const STATS_AFTER = new RegExp(
  String.raw`^[ :,.-]*(?:(?:${STATS})(?![\p{L}])|进球|比赛|赛季|球衣|出场)`,
  "u",
);
// "Numéro : 77 12 3 45 67 89": after a word about phones the run stays a phone number.
const PHONE_BEFORE = new RegExp(
  String.raw`(?:num[ée]ro|n[úu]mero|numbers?|nummer|n[°º]|tel|t[ée]l[ée]phone|telefone?|phone|call|appel\p{L}*|contact\p{L}*|номер|телефон|电话|手机|رقم|هاتف|whatsapp|wa)[^0-9]{0,12}(?![\s\S])`,
  "u",
);

function isNumberList(run: string, before: string, after: string): boolean {
  if (!/^[0-9]{1,2}(?:(?: ?, ?| )[0-9]{1,2})+$/u.test(run)) return false;
  if (STATS_BEFORE.test(before) || STATS_AFTER.test(after)) return true;
  if (PHONE_BEFORE.test(before)) return false;
  const sizes = run
    .split(/[ ,]+/u)
    .map((group) => group.length)
    .join("");
  return (
    sizes.length >= 6 &&
    sizes.includes("1") &&
    sizes.includes("2") &&
    !sizes.includes("111")
  );
}

// Amounts are not phone numbers either (B62): "12 000 000 FCFA", "€ 1.500.000", "Salary 15 000 000 per year".
// A run of digits is an amount when it is written in thousands (first group 1-3 digits not starting with 0, then
// groups of exactly three, optional cents) and either has a currency next to it or ends in "000". Phone numbers
// written in pairs (07 12 34 56 78), with "+" or with a leading 0 stay phone numbers.
const THOUSANDS = /^[1-9][0-9]{0,2}(?:[ .,][0-9]{3})+(?:[.,][0-9]{1,2})?$/u;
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
    /[0-9][ .,]000$/u.test(run)
  );
}

function contactFound(normalized: string, words: string): boolean {
  if (LINK_OR_EMAIL.test(normalized) || LINK_OR_EMAIL.test(words)) return true;
  const clean = numericForm(normalized)
    .replace(DATES, "$1 ")
    .replace(SPACED_DATES, "$1 ");
  return [...clean.matchAll(PHONE)].some((m) => {
    const run = m[0];
    const start = m.index ?? 0;
    const end = start + run.length;
    return (
      run.replace(/[^0-9]/gu, "").length >= 8 &&
      !YEARS.test(run) &&
      !SCORES.test(run) &&
      !isNumberList(
        run,
        clean.slice(Math.max(0, start - 30), start),
        clean.slice(end, end + 15),
      ) &&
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
  const normalized = normalizeText(text)
    .replace(SITE_NAMES, "")
    .replace(NOT_SIGNS, " ");
  const words = wordForm(normalized);
  return {
    ...rulesFound(normalized, words),
    outsideContact: contactFound(normalized, words),
  };
}
