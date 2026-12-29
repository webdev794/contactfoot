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
// the French "pays" (country). Texts are lower-cased before the rules run, so the patterns are lower case and have no
// "i" flag (B92: case-insensitive Unicode matching is much slower).
const B = String.raw`(?:^|[^\p{L}\p{N}])`;
const END = String.raw`(?![\p{L}])`;
// Start and end of a Latin word only (B84), for app names glued to Chinese or Arabic text ("请加我的WhatsApp").
const BL = String.raw`(?:^|[^a-z0-9])`;
const ENDL = String.raw`(?![a-z])`;

// B84: an amount written without a currency ("20 000", "5000", "50k"). Not a year, and not a number of videos, photos,
// minutes, players, matches, seats… ("Send 100 videos", "takes 60 000 fans"), nor a percentage ("give 100%").
const BARE_AMOUNT = String.raw`(?!(?:19|20)[0-9]{2}(?![0-9]|[ .,][0-9]{3}))(?:[0-9]{1,3}(?:[ .,][0-9]{3})+|[0-9]{3,}|[0-9]+ ?k${ENDL})(?![0-9]| ?(?:%|percent|pour ?cent|por ?cien\p{L}*|por ?cento|prozent|процент|videos?|vid[ée]os?|v[íi]deos?|photos?|fotos?|clips?|images?|pictures?|pics?|minutes?|mins?|km|m${END}|cm|kg|players?|joueurs?|jugador\p{L}*|jogador\p{L}*|spieler|followers?|abonn\p{L}*|seguidor\p{L}*|views?|vues|likes?|matches|matchs?|games?|partidos?|jogos?|spiele|goals?|buts?|hours?|heures?|horas?|stunden|days?|jours|d[íi]as|tage|places?|plazas|lugares|pl[äa]tze|seats|spectat\p{L}*|espectador\p{L}*|zuschauer|fans|supporters|personnes|people|personas|pessoas|видео|фото|минут|игрок\p{L}*|матч\p{L}*|мест\p{L}*|зрител\p{L}*|человек|час\p{L}*|дн\p{L}*|视频|照片|分钟|球员|比赛|小时|天|فيديو|صور|دقيق|لاعب|مباري|مباراة|ساع\p{L}*|يوم))`;
// A salary or a monthly price after the amount is not a request to pay ("On paie 300 000 F par mois").
const SALARY = String.raw`(?:par mois|\/ ?mois|per month|a month|\/ ?month|monthly|mensuel|por mes|al mes|mensual|por m[êe]s|mensal|im monat|pro monat|monatlich|в месяц|ежемесячн|每月|月薪|شهري|في الشهر|salaire|salary|salario|sal[áa]rio|gehalt|зарплат|工资|راتب)`;
const NOT_SALARY = String.raw`(?![^.!?\n]{0,30}${SALARY})`;
// B227: an amount with a currency ("50 cedis", "$50", "500元") or without one (BARE_AMOUNT: three digits or more, "20k").
const AMOUNT = String.raw`(?:(?:[$€£₦₵₽¥]|us\$|r\$) ?[0-9]+(?:[ .,][0-9]{3})*|[0-9]+(?:[.,][0-9]+)? ?(?:[$€£₦₵₽¥]|euros?|eur|usd|dollars?|d[óo]lar(?:es)?|francs?|f ?cfa|cfa|xof|xaf|ghs|ngn|kes|ksh|shillings?|zar|rands?|mad|dzd|tnd|egp|gnf|cdf|gbp|dirhams?|dinars?|reais|kwanzas?|naira|cedis?|руб\p{L}*|долл\p{L}*|евро|франк\p{L}*|دولار|يورو|فرنك|درهم|دينار|جنيه|نايرا)${END}|[0-9]+ ?(?:元|块|美元|欧元)|${BARE_AMOUNT})`;
// B227: an amount soon after a phrase that NOT_SIGNS takes out (advice not to pay, a salary payment, the filing of
// applications) keeps the phrase in, so "Never pay late: 25 000 F before Friday", "Délai de dépôt : 25 000 F" or "Salary
// payment: 20 000 F registration first" read as before (a request to pay). Soon = in the next 40 characters, also after a
// full stop ("Never pay late. 25 000 F"), but not past a salary word ("Never pay anyone. Salary 300 000 F") and not a
// phone number written in groups ("77 123 45 67"). Two tests: an amount in the next 40 characters, then the first amount
// reached without passing a salary word (it stops at the amount the first test found, or before). One window of 40
// characters each tested for a salary word was too long for PHP's PCRE, which copies such a window 40 times.
const AMOUNT_SOON = String.raw`(?=[\s\S]{0,40}?[^0-9]${AMOUNT}(?! ?[0-9]))(?:(?!${SALARY})[\s\S])*?[^0-9]${AMOUNT}(?! ?[0-9])`;
// For salary payments, an amount followed by a salary word or a period is the salary ("Salary payment: 300 000 F per
// month", "… every month").
const PAY_PERIOD = String.raw`(?:${SALARY}|every month|each month|chaque mois|tous les mois|cada mes|todos los meses|cada m[êe]s|todos os meses|jeden monat|каждый месяц|每个月|كل شهر)`;
const NOT_PERIOD = String.raw`(?![^.!?\n]{0,30}${PAY_PERIOD})`;
const SALARY_AMOUNT_AHEAD = String.raw`(?!(?=[\s\S]{0,40}?[^0-9]${AMOUNT}(?! ?[0-9])${NOT_PERIOD})(?:(?!${SALARY})[\s\S])*?[^0-9]${AMOUNT}(?! ?[0-9])${NOT_PERIOD})`;
// B229: an amount written in words before a currency ("vingt-cinq mille francs", "doscientos euros", "пять тысяч рублей",
// "خمسمائة دولار"): a word for thousands or hundreds, or the end of one ("dos|cientos", "пять|сот"), then the currency
// (WORDS_CURRENCY; see alternatives()).
const WORDS_CURRENCY = String.raw` (?:de |d['’] ?)?(?:francs?|f ?cfa|cfa|euros?|dollars?|d[óo]lar(?:es)?|naira|cedis?|reais|руб\p{L}*|долл\p{L}*|евро|دولار|يورو|فرنك|درهم|دينار|جنيه)${END}`;
const WORDS_AMOUNT = String.raw`(?:${B}(?:mille|mil|thousand|тысяч\p{L}*|тыс|الف|الاف|cents?|hundred|сто)|cientos|[ae]ntos|hundert|tausend|сот|ста|сти|مائ[ةه]|مئ[ةه]|مي[ةه]|مائتين|مئتين|مائتان|مئتان)${WORDS_CURRENCY}`;
// B227: an amount right after "momo me", "cash me", "Wave me", "OM me"… written otherwise than AMOUNT: a number and
// "thousand" ("momo me 20 thousand"), number words before "thousand" or a currency ("cash me twenty thousand", "momo me
// fifty dollars", "momo-moi vingt mille francs"), or a vague amount ("Momo me a small amount", "un peu", "the money").
// The words are repeated with "*", not a count: PHP's PCRE copies a group once per count (size limit, ScamSignalsTest).
const VERB_AMOUNT = String.raw`(?:[0-9]+(?:[.,][0-9]+)? ?(?:thousand|mille|mil)|(?:(?:a|an|the|one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|thirteen|fourteen|fifteen|sixteen|seventeen|eighteen|nineteen|twenty|thirty|forty|fourty|fifty|sixty|seventy|eighty|ninety|hundred|thousand|and|un|une|le|les|deux|trois|quatre|cinq|six|sept|huit|neuf|dix|onze|douze|treize|quatorze|quinze|seize|vingt|vingts|trente|quarante|cinquante|soixante|cent|cents|mille|et)[ -])*(?:thousand|mille|hundred|cents?|millions?|francs?|f ?cfa|cfa|euros?|dollars?|bucks|naira|cedis?|shillings?|rands?|dirhams?)|(?:(?:a|an|some|the|small|little|tiny|quick|of|une?|la|le|de|du|des|petite?|quelque) |l['’] ?)*(?:amount|sum|money|cash|funds|something|bit|little|somme|montant|argent|fric|chose|peu))${END}`;
// B227: mobile money as a verb ("momo me", "momo-moi", "cash me", "Momo 2 me"); B234: "Wave me", "Wari me", and "OM me"
// only at the start of a word that is not after an apostrophe ("L'OM nous a coûté 50 euros" is the club).
const TO_ME = String.raw`[ -]?(?:2 |to )?(?:me|moi|us|nous|him|her|lui)${END}`;
const NOT_AFTER_APOSTROPHE = String.raw`(?:^|[^\p{L}\p{N}'’])`;
// B234: up to two words between a guarantee and the contract or visa it promises ("Guaranteed pro contract", "Visa
// étudiant garanti", "A pro contract is guaranteed", "Visado de estudiante garantizado"), but not a negation or a word that
// leads to something else ("Contract not guaranteed", "guaranteed housing and visa support"). Denials ("No contract is
// guaranteed") are taken out first (NOT_SIGNS).
const GUARANTEE_GAP = String.raw`(?: (?!(?:no|not|non|never|nor|neither|without|nothing|and|or|with|for|plus|but|than|pas|ni|jamais|sans|rien|et|ou|avec|pour|mais|aucun\p{L}*|nunca|sin|nada|ning[úu]n\p{L}*|y|o|con|para|pero|n[ãa]o|nem|sem|nenhum\p{L}*|e|com|mas|nicht|nie|niemals|kein\p{L}*|ohne|nichts|und|oder|mit|f[üu]r|aber|не|нет|ни|без|ничего|и|или|с|для|но)(?![\p{L}\p{N}-]))[\p{L}\p{N}][\p{L}\p{N}-]*){0,2} `;
// 2026-12-29 (manual, see MONEY_MORE): a guarantee given with a verb ("Te garantizamos un contrato", "Garantimos o visto",
// "Wir garantieren dir einen Profivertrag", "Гарантируем визу", "Nous vous garantissons un contrat"), then the contract or
// visa after up to two words (GUARANTEE_GAP). Not after a negation ("No te garantizamos…", "Мы не гарантируем…", "Nadie te
// garantiza…", "ne pouvons pas garantir"): without lookbehind, the word before the verb (and its pronoun) is read too, and
// may be neither a negation nor a pronoun (a pronoun's own word before is then read instead). "he" is the Russian "не" read as
// Latin look-alike letters (wordForm). Read from the start of the text and only when a verb is in it: reading the word
// before the verb at every word of a long text was slow (B92 times; same matches).
const GUARANTEE_NOT_BEFORE = String.raw`(?:no|not|ne|n['’]|pas|jamais|rien|non|nunca|jam[áa]s|ni|nadie|nada|n[ãa]o|nem|ningu[ée]m|nicht|nie|niemals|kein\p{L}*|niemand|не|he|ни|нельзя|никто|никогда|te|le|les|os|vos|nos|se|lhe|lhes|me|vous|lui|leur|dir|ihnen|euch|dich|ihm|вам|тебе|ему|им|вас)`;
const GUARANTEE_VERB = String.raw`^(?=[\s\S]*?(?:garant|asegur|assegur|гарантиру))[\s\S]*?(?:^|[.!?,:;\n] ?|(?:^|[^\p{L}\p{N}'’])(?!${GUARANTEE_NOT_BEFORE}(?![\p{L}]))\p{L}+ )(?:(?:te|le|les|os|vos|nos|se|lhe|lhes|vous|lui|leur) )?(?:garantiz\p{L}*|garant(?:o|e|es|em|imos|ir|ira|ir[áa]|iremos)|asegur(?:o|a|amos|an|ar)|assegur(?:o|a|amos|am|ar)|garantiss\p{L}*|garantier(?:e|en|t|st)|гарантиру\p{L}*)(?: (?:te|le|les|os|vos|lhe|lhes|vous|lui|leur|dir|ihnen|euch|ihm|вам|тебе|ему|им|un|una|um|uma|une|el|la|o|a|tu|su|seu|sua|teu|tua|ton|votre|einen|ein|eine|den|das|die))*`;
// The same for Arabic ("نضمن لك عقد", "نضمن لك التأشيرة"), not after "لا", "لن", "ما", "ليس", "مش", "غير", "لم".
const AR_GUARANTEE_VERB = String.raw`^(?=[\s\S]*?ضمن)[\s\S]*?(?:^|[.!?,:;\n،؛] ?|(?:^|[^\p{L}\p{N}])(?!(?:لا|لن|ما|ليس|مش|غير|لم)(?![\p{L}]))\p{L}+ )(?:نضمن|يضمن|اضمن|تضمن|سنضمن)(?: (?:لك|لكم|له|لكي))?`;
// Chinese has no spaces: a promise not right after "不", "没" or "无" ("不一定能签约" is "not sure to sign"), nor after
// "能", "会", "敢" or "可" that follow one of them, or "无法" / "没法" / "没有" ("不能保证签约", "无法保证签约", "没有包签约":
// cannot promise it; offer checker follow-ups 2026-12-29, B272; "我们能保证签约" is still a promise).
const ZH_NOT_NEGATED = String.raw`(?:^|[^不没无能会敢可法有]|(?:^|[^不没无])[能会敢可]|(?:^|[^没无])[法有])`;
// Offer checker follow-ups (2026-12-29, manual): a Russian contract or visa "100%" ("Контракт 100% будет", "Виза будет
// 100%"), not 100% of a salary or a cost ("Контракт: 100% зарплаты").
const RU_FOR_SURE = String.raw`(?: (?:будет|будут|точно|у тебя|у вас))? 100 ?%(?! ?(?:(?:зарплат|оплат|оклад|сумм|предоплат|стоимост|расход)\p{L}*|от${END}))`;
// Offer checker follow-ups (2026-12-29, manual): the Arabic "ضمان عقد" (a contract guarantee), not after a negation
// ("لا يوجد ضمان عقد", "بدون ضمان عقد", "عدم ضمان العقد"); read from the start of the text, as AR_GUARANTEE_VERB.
const AR_CONTRACT_GUARANTEE = String.raw`^(?=[\s\S]*?ضمان)[\s\S]*?(?:^|[.!?,:;\n،؛] ?|(?:^|[^\p{L}\p{N}])(?!(?:لا|لن|ما|ليس|مش|غير|لم|بدون|دون|بلا|عدم|يوجد|توجد|هناك)(?![\p{L}]))\p{L}+ )(?:ال)?ضمان (?:ال)?عقد`;
// B235, B236: an amount with a currency next to a word for the registration: "50 000 F", "$50", "50 cedis", "50 000 FCFA",
// "fifty thousand francs", "50k" (two or three digits: "5k" and "10km" are races). A bare "F" only after three digits or a
// thousands group, not after a year: "U17 F", "Ligue 2 F" and "Division 1F" are women's teams. Read after the start of a
// word (B), so "U17 F" is never read from its "17".
const CURRENCY_AMOUNT = String.raw`(?:[$€£₦₵₽¥] ?[0-9]+(?:[ .,][0-9]{3})*|[0-9]+(?:[ .,][0-9]{3})*(?:[.,][0-9]+)? ?(?:[$€£₦₵₽¥]|euros?|eur|usd|dollars?|naira|cedis?|f ?cfa|cfa|francs?|руб\p{L}*|евро|долл\p{L}*|франк\p{L}*|دولار|يورو|فرنك)|(?!(?:19|20)[0-9]{2}(?![0-9]|[ .,][0-9]{3}))(?:[0-9]{1,3}(?:[ .,][0-9]{3})+|[0-9]{3,}) ?f|[0-9]{2,3} ?k|(?:thousand|hundred|mille|cents?) (?:francs?|f ?cfa|cfa|dollars?|euros?|naira|cedis?))${END}`;
// B236: the registration in the 8 languages, also its plural, "sign-up", "enrolment" and "matrícula".
const REGISTRATION = String.raw`(?:registrations?|sign[- ]?ups?|enroll?ments?|inscriptions?|inscripci[óo]n(?:es)?|inscri[çc](?:[ãa]o|[õo]es)|matr[íi]culas?|anmeldung(?:en)?|registrierung(?:en)?|регистраци\p{L}*|التسجيل)`;
// B93: "to join the club", "pour rejoindre le club", "para entrar al club" (NOT_SIGNS, REGISTRATION_NOT_SIGNS).
const JOIN_CLUB = String.raw`${B}(?:to join|join(?:ing)?|rejoindre|rejoins|rejoignez|int[ée]grer|entrer (?:au|dans)|entrar (?:al|en|no|na|ao|para)|unir(?:te|se) a|ingresar (?:al|en)|ingressar (?:no|em))(?: (?:the|our|this|a|le|notre|ce|el|nuestro|este|un|o|nosso|esse|um))? (?:club|clube|verein|klub|клуб)${END}`;
// B235: who pays a player's registration in their place: a club, a school, a federation, a sponsor.
const REGISTRATION_PAYER = String.raw`(?:club|clube|verein|klub|клуб\p{L}*|f[ée]d[ée]ration|federation|federaci[óo]n|federa[çc][ãa]o|verband|федераци\p{L}*|acad[ée]mie|academy|academia|akademie|академи\p{L}*|universit\p{L}*|[ée]cole|school|escuela|escola|schule|школ\p{L}*|sponsors?|спонсор\p{L}*)`;
// B235: a registration amount that is not asked: not needed or waived ("Kit 20 000 F registration not needed"), or a bonus
// paid to the player ("a 5 000 F sign-up bonus").
const REGISTRATION_NOT_ASKED = String.raw`(?!(?: fees?)?(?: is| are| will be)? (?:(?:not|never) (?:needed|required|necessary|asked|requested|charged|due)|waived)| (?:bonus(?:es)?|rewards?|gifts?|prizes?|primes?|cadeaux?|bonos?|premios?|pr[êe]mios?|pr[äa]mien?|бонус\p{L}*|приз\p{L}*))`;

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
  // B89: naira written "N50,000"; an amount in words before a currency ("20 mille francs", "2 millions de FCFA").
  String.raw`${B}n[0-9]{1,3}(?:,[0-9]{3})+(?![0-9])`,
  String.raw`[0-9] ?(?:mille|mil|thousand|tausend|millions?|mill[oó]n(?:es)?|milh[ãa]o|milh[õo]es|тысяч\p{L}*|тыс|миллион\p{L}*|الف|الاف|مليون) (?:de |d['’] ?)?(?:francs?|f|f ?cfa|cfa|euros?|dollars?|naira|cedis?|reais|руб\p{L}*|долл\p{L}*|евро|دولار|يورو|فرنك|درهم|دينار|جنيه)${END}`,
  WORDS_AMOUNT,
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
  // German ("du zahlst vorher 100 €", B93)
  String.raw`${B}(?:send(?:en|e|et)|schick(?:en|e|t)|zahlst)${END}`,
  // Russian ("закинь", B89; not "перевели", transfer news)
  String.raw`(?:отправ|перевед|переве(?!л)|перечисл|скин|вышл|пришл|закин)\p{L}*|${B}(?:сбор|комисси|внес|внест)\p{L}*`,
  // Chinese ("费用" alone is a price, B85)
  String.raw`发给|转给|汇给|寄给|打给|转到|打到`,
  // Arabic (Egyptian "تبعت", B89)
  String.raw`ارسل|ابعث|ابعت|تبعت|تبعث|ترسل|حولوا|عمول[ةه]`,
];
// An amount together with a request to pay or send, anywhere in the text (B230: rulesFound reads it one entry at a time).
const MONEY_ANYWHERE = String.raw`^(?=[\s\S]*(?:${MONEY_AMOUNT.join("|")}))(?=[\s\S]*(?:${MONEY_REQUEST.join("|")}))`;
// What an amount is for (MONEY: "200 Euro für die Probe", "15 000 F to confirm your place"), also after a comma
// ("15 000 рублей, чтобы подтвердить место", "15 000 F, um deinen Platz zu sichern").
const AMOUNT_PURPOSE = String.raw`(?: \p{L}+){0,2},? (?:for (?:the )?(?:trial|test|registration|form|application|file)|pour (?:l['’] ?|le |la )?(?:essai|test|dossier|inscription|formulaire)|para (?:la |el |a |o )?(?:prueba|inscripci[óo]n|registro|teste|inscri[çc][ãa]o|formulario|formul[áa]rio)|f[üu]r (?:die |das |den )?(?:probe\p{L}*|anmeldung|registrierung|bewerbung|test)|за (?:просмотр|регистрац\p{L}*|участие|оформлени\p{L}*)|(?:مقابل|من اجل) (?:الاختبار|التسجيل|التجرب[ةه])|لل(?:تسجيل|اختبار|تجرب[ةه])|to (?:confirm|secure|book|reserve|keep|guarantee) (?:your|ur|the|a|his|her) (?:place|spot|seat|slot)|pour (?:confirmer|r[ée]server|garantir|valider|bloquer|s[ée]curiser|garder) (?:ta|votre|sa|la) place|para (?:confirmar|reservar|asegurar|garantizar|guardar) (?:tu|su|la) (?:plaza|lugar|puesto)|para (?:confirmar|reservar|garantir|assegurar|guardar) (?:a (?:sua |tua )?|o (?:seu |teu )?|sua |tua |seu |teu )?(?:vaga|lugar)|um (?:deinen|ihren|den|seinen) platz zu (?:sichern|best[äa]tigen|reservieren|halten)|чтобы (?:подтвердить|забронировать|закрепить|сохранить) (?:сво[её] |за собой )?место|ل(?:تاكيد|حجز|ضمان) (?:مكانك|مكانه|المكان|حجزك))${END}`;

// 2026-12-29, "manual" (written by Claude, for a native speaker's review like the "manual" texts of scripts/i18n/specs):
// more words in Spanish, Portuguese, German, Russian, Chinese and Arabic for the signs the French and English lists cover.
// The PHP copy compiles them as a pattern of their own (`$moneyMore`: the money pattern is close to PCRE's size limit).
// The alternatives read at the start of a word: here each after its own B, so alternatives() tests each one only when
// its first words are in the text (B230); the PHP copy puts them in one group after a single $b, three times faster in
// PCRE (ScamSignalsTest times long texts). The same matches either way.
const MONEY_MORE_AT_WORD = [
  // Spanish and Portuguese: a fee for the licence, the visa, the agent or the papers ("Tasa de licencia", "Gastos de
  // visado", "Taxa de visto", "Honorarios del agente", "Comissão do empresário"; not "taxa de transferência", a transfer
  // fee between clubs); the price of the trial or the registration with an amount ("Precio de la prueba: 100 €", "La
  // prueba cuesta 100 €", "O teste custa 100 euros"); a bank deposit or money order ("Haz un ingreso", "giro postal"; not
  // "haz un giro", a turn); sending or advancing the money or the amount ("Envie o valor", "adelantar el dinero").
  String.raw`tasas? (?:de |del |de la |para (?:el |la )?)?(?:inscripci[óo]n|registro|participaci[óo]n|prueba|tr[áa]mites?|tramitaci[óo]n|gesti[óo]n|visado|visa|licencia|agente|representante|solicitud|fichaje|documentaci[óo]n)${END}`,
  String.raw`(?:cuotas?|tarifas?|gastos) (?:de |del |de la |para (?:el |la )?)(?:visa|licencia|agente|representante|intermediario|solicitud|fichaje|documentaci[óo]n|papeles|pasaporte)${END}`,
  String.raw`taxas? (?:de |do |da |para (?:o |a ))(?:visto|licen[çc]a|agente|empres[áa]rio|procurador|documenta[çc][ãa]o|documentos|passaporte|avalia[çc][ãa]o)${END}`,
  String.raw`(?:honor[áa]rios|comisi[óo]n|comiss[ãa]o) (?:del?|do|da|para (?:el|la|o|a)) (?:agente|representante|intermediari[oa]|empres[áa]rio|procurador|m[áa]nager)${END}`,
  String.raw`(?:precio|coste|costo|pre[çc]o|custo)s? (?:de (?:la |el |a |o )?|del |da |do )(?:prueba|inscripci[óo]n|licencia|registro|teste|inscri[çc][ãa]o|licen[çc]a|avalia[çc][ãa]o)(?: \p{L}+){0,2}[ :]+(?:[$€£] ?)?[1-9]`,
  String.raw`(?:prueba|inscripci[óo]n|licencia|teste|inscri[çc][ãa]o|licen[çc]a) (?:cuesta|vale|custa|costar[áa]|custar[áa])(?: \p{L}+){0,2} (?:[$€£] ?)?[1-9]`,
  String.raw`(?:haz|haga|hagan|hacer|hazme|hacerme|realiza|realice|realizar|efect[úu]a|efect[úu]e) (?:un |el )?ingreso${END}`,
  String.raw`giro (?:postal|bancario|telegr[áa]fico)${END}`,
  String.raw`(?:env[íi]|mand|transfier|transfir|deposit|adelant|adiant)\p{L}* (?:\p{L}+ )?(?:dinero|dinheiro|importe|monto|cantidad|valor|quantia|montante)${END}`,
  // German: an amount to pay or send after "musst", "bitte"… ("Du musst 300 Euro zahlen", "Bitte 100 € überweisen"), the
  // price of the trial or the licence with an amount ("Das Probetraining kostet 200 Euro", "Kosten für das Probetraining:
  // 300 Euro"; not "Die Kosten für die Anmeldung übernimmt der Verein"), the agent's commission ("Vermittlungsprovision").
  String.raw`(?:musst|m[üu]ssen|muss|sollst|sollen|bitte)(?: \p{L}+){0,3} (?:[$€£] ?[0-9]+|[0-9]+(?:[ .,][0-9]{3})* ?(?:€|euros?|eur|\$|dollars?|franken|chf|f ?cfa|cfa|f)${END})(?: \p{L}+){0,2} (?:be|ein|an)?(?:zahlen|[üu]berweisen|schicken|senden)${END}`,
  String.raw`(?:das |die |der )?(?:probetraining|probespiel|probewoche|sichtung|lizenz|anmeldung|registrierung|teilnahme|vermittlung)\p{L}* kostet(?: \p{L}+){0,2} (?:[$€£] ?)?[1-9]`,
  String.raw`kosten (?:f[üu]r|des|der) (?:das |die |den )?(?:probetraining|probespiel|probewoche|sichtung|lizenz|anmeldung|registrierung|teilnahme|vermittlung|berater|spielerberater)\p{L}*(?: \p{L}+){0,2}[ :]+(?:[$€£] ?)?[1-9]`,
  String.raw`provision (?:f[üu]r|an|des|der) (?:den |die |das )?(?:berater|agent|vermittl|spielerberater)\p{L}*`,
  // Offer checker follow-ups (2026-12-29, manual): the visa costs on their own, as "Tasa de visado" or "مصاريف الفيزا"
  // ("Kosten für das Visum", "Visakosten", "Стоимость визы"); the club paying them is taken out first
  // (REGISTRATION_NOT_SIGNS: "Die Kosten für das Visum übernimmt der Verein", "Стоимость визы оплачивает клуб").
  String.raw`kosten (?:f[üu]r|des|der) (?:das |die |den )?(?:visum|visa|visums)${END}|(?:visa|visum)s?kosten${END}`,
  String.raw`стоимост\p{L}* (?:оформлени\p{L}* )?виз(?:а|ы|е|у)?${END}`,
  // Russian: money sent to a card or a wallet ("Переведи на карту", "Скинь деньги на карту"), Russian payment services
  // ("по СБП", Qiwi, ЮMoney, "Золотая корона"), the price of the trial with an amount ("Просмотр стоит 100 евро"), a fee for
  // the trial or the papers ("Сбор за оформление"), the agent's commission ("Комиссия агента").
  String.raw`кин(?:ь|ьте)(?: \p{L}+){0,2} на (?:карт(?:у|очку)|кошел[её]к|сч[её]т)${END}`,
  String.raw`(?:по|через) сбп${END}`,
  String.raw`qiwi${END}`,
  String.raw`(?:просмотр|участие|регистрация|оформление|тестирование|лицензия)\p{L}* сто(?:ит|ят|ить)(?: \p{L}+){0,2} (?:[$€£₽] ?)?[1-9]`,
  String.raw`сбор\p{L}* за (?:просмотр|оформлени|регистрац|участи|тестировани|лицензи)\p{L}*`,
  String.raw`комисси\p{L}* (?:агент|посредник|менеджер)\p{L}*`,
];
const MONEY_MORE = [
  ...MONEY_MORE_AT_WORD.map((part) => B + part),
  // Read anywhere: German compounds ("Vermittlungsprovision"), Russian verbs of sending with their prefixes, payment
  // services, Chinese (no spaces) and Arabic.
  String.raw`(?:vermittlungs|berater|agenten|makler)provision`,
  String.raw`(?:перевед|переве(?!л)|перечисл|скин|закин|отправ|пополн)\p{L}*(?: \p{L}+){0,2} на (?:карт(?:у|очку)|кошел[её]к|сч[её]т)${END}`,
  String.raw`киви ?кошел\p{L}*|yoomoney|юmoney|юмани|яндекс ?[.-]? ?деньг\p{L}*|золот\p{L}* корон\p{L}*`,
  // Chinese (no spaces between words): fees for the visa, the agent, a service or the training ("签证费", "经纪费", "代理费",
  // "服务费"; not "签证费用" after "俱乐部承担…", the club's costs), "交钱", "转钱", Alipay, money put on a bank card ("打到我的
  // 银行卡"), "需要费用2000元".
  String.raw`签证费(?!用)|经纪人?费|代理费|服务费|培训费|材料费|办证费|推荐费|介绍费|考察费|交钱|转钱|支付宝|(?:打|转|汇|存)(?:到|进|入)(?:我的?|你的?)?(?:银行卡|账户|账号|卡上|卡里)|(?:需要?|要|须|必须|得)先?(?:交|付|缴|支付)?费用 ?[0-9]`,
  // Arabic: costs of the registration, the trial, the visa or the papers ("مصاريف التسجيل", "مصاريف الفيزا"), the agent's
  // commission ("عمولة الوكيل"), a bank transfer, mobile money, M-Pesa, an advance payment ("دفعة مقدمة").
  String.raw`مصاريف (?:ال)?(?:تسجيل|اختبار|تجرب[ةه]|فيزا|تاشير[ةه]|ملف|وكيل|اوراق|معامل[ةه])|عمول[ةه] (?:ال)?(?:وكيل|وسيط|مدير)|تحويل بنكي|موبايل موني|ام ?بيسا|دفع[ةه] (?:مقدم[ةه]|اولي[ةه])`,
];

const MONEY = [
  // French
  String.raw`frais`,
  String.raw`pay(?:er|ez|é|ée|ement)${END}`,
  String.raw`paiement`,
  String.raw`d[ée]p[ôo]t`,
  String.raw`cotisation`,
  // B89: "Inscription payante : 5000", "L'essai est payant" (not "Entrée payante" for a match, nor "n'est pas payant")
  String.raw`${B}(?:inscription|essai|test|d[ée]tection|s[ée]lection|participation)s? (?:est |sont )?payant(?:e|es|s)?${END}`,
  // B90: French "une caution" (a deposit), not English "Caution: the pitch is wet".
  String.raw`${B}(?:une|la|de|d['’] ?|sa|votre|ta|ma|en|pour|comme|petite) caution${END}|${B}caution(?: (?:money|deposit|fee)${END}| ?:? ?[0-9]| de [0-9])`,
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
  // B90: "cash" next to a payment, not a player called Cash ("Matty Cash"); also before an amount ("Cash 50 000 F before
  // the trial", as "Momo 50 000"; not a salary). B89: iTunes and other gift cards.
  String.raw`${B}cash ?app${END}|${B}cash (?:prize|only|payment|money|deposit|transfer|reward|bonus)${END}|${B}(?:in|pay|paid|bring|send|en|payer|payez|pagar|paga|pague|em) cash${END}|[0-9] ?(?:[$€£₦₵₽¥]|k|f|f ?cfa|cfa|euros?|dollars?|naira|cedis?)? cash${END}|${B}cash ?[:=]|${B}cash (?:[$€£₦₵₽¥] ?)?${BARE_AMOUNT}${NOT_SALARY}`,
  String.raw`prize money|gift ?card|itunes|(?:apple|google ?play|steam|amazon) ?(?:store )?(?:gift )?cards?|bitcoin|crypto|usdt|binance|paypal|skrill`,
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
  // German (B89: "Vorkasse", "Bearbeitungskosten", "200 Euro mitbringen")
  String.raw`bezahl|zahlung|zahlen sie|geb[üu]hr|[üu]berweis|kaution|anzahlung|bargeld|vorkasse|vorauszahlung|(?:bearbeitungs|verwaltungs|vermittlungs|anmelde|registrierungs)kosten`,
  String.raw`geld (?:senden|schicken)|(?:senden|schicken) sie (?:\p{L}+ )?geld`,
  String.raw`[0-9] ?(?:€|euros?|eur|\$|dollars?|franken|chf)(?: \p{L}+){0,2} mit(?:zu)?bringen${END}`,
  // Russian (B89: "Стоимость просмотра", "задонатить"; B229: "Скинь … на Сбер", to a Sberbank card)
  String.raw`оплат|заплат|плат[её]ж|взнос|залог|депозит|наличн|задонат|${B}на сбер\p{L}*`,
  String.raw`регистрационн\p{L}* сбор|стоимост\p{L}* (?:просмотр|участи|регистрац|тестирован)\p{L}*`,
  String.raw`(?:отправ|перевед|переве|скин|вышл|пришл)\p{L}* (?:\p{L}+ )?(?:деньг|денег|сумм)|денежн\p{L}* перевод|перевод\p{L}* денег`,
  // Arabic (alef forms are written "ا": see normalizeText; B89: "سعر الاختبار", the price of the trial)
  String.raw`ادفع|تدفع|يدفع|الدفع|دفع (?:رسوم|مبلغ|المال)|رسوم|حوال[ةه]|تحويل (?:مالي|الاموال|المال|الفلوس|مبلغ)`,
  String.raw`فلوس|اموال|عربون|كاش|ويسترن|موني ?جرام|اورنج موني|اورانج موني|(?:سعر|ثمن|تكلف[ةه]) (?:الاختبار|التجرب[ةه]|التسجيل|الاشتراك)`,
  // Chinese (B89: "发个红包", "转我300", "试训需要500元", "给我500元")
  String.raw`付款|支付|缴费|缴纳|交费|报名费|试训费|测试费|注册费|手续费|中介费|押金|保证金|定金|订金|转账|汇款|打款|打钱|西联|现金|奖金|速汇金`,
  String.raw`发(?:个|一个|一下)红包|红包 ?[0-9]|(?:转|汇)(?:我|给我)[0-9]{2,}|(?:试训|测试|报名|注册|训练营|考察)(?:需要|要|得|须|必须)(?:交|付|缴)?[0-9][0-9,.]* ?(?:元|块|美元|欧元|万)|给我[0-9][0-9,.]* ?(?:元|块|美元|欧元|万)`,
  // Transfer services and mobile money (B90: "Momo" only as the payment, not a player called Momo; B229: Wari, Bizum)
  String.raw`western ?union|money ?gram|ria money|world ?remit|remitly|taptap ?send|lemfi|express union|${B}(?:par|via|by|sur|on|avec|with|en|por) wari${END}|${B}wari ?[:=]|${B}bizum${END}`,
  // B228: "Momo" before an amount ("Momo 50 000", "Send it momo, 25k"), not before a minute, a goal count or an age
  // ("Goals: Momo 23'", "Momo 2 goals", "Momo 17 ans", "AS Momo 1990"). B227: "momo" / "cash" as a verb before an amount
  // ("Momo me 20k", "momo-moi 20 000 F", "Pls momo me the 50 cedis", "Momo 2 me 20k", "Cash me 20k"), and right before an
  // amount in words or a vague one ("momo me twenty thousand francs", "Momo me a small amount"; VERB_AMOUNT). B234: "Wave
  // me", "Wari me", "OM me" (TO_ME, NOT_AFTER_APOSTROPHE).
  String.raw`mobile ?money|orange ?money|mtn ?momo|${B}(?:par|via|by|sur|on|por|pelo|per|through|en|au|mon|ton|my|your|ur|son|votre|un|une|le|du|the) momo${END}|${B}momo (?:number|num[ée]ro|n[°º]|account|compte|wallet|code|pay|transfer|transfert)${END}|${B}momo ?(?:[:=]|\+[0-9])|(?:${B}(?:momo[ ,]+|(?:momo|cash|wave|wari)${TO_ME}(?: \p{L}+){0,2}[ :]+)|${NOT_AFTER_APOSTROPHE}om${TO_ME}[ :]+)${AMOUNT}${NOT_SALARY}|(?:${B}(?:momo|cash|wave|wari)|${NOT_AFTER_APOSTROPHE}om)${TO_ME}[ :]+${VERB_AMOUNT}${NOT_SALARY}|m-?pesa|airtel money|moov money|free money|ecocash|flooz|${B}t-?money${END}|wizall`,
  // B229: Orange Money written "OM" ("Fais un OM de 25 000 au coach"; not the club "l'OM")
  String.raw`${B}(?:un|ton|mon) om de [0-9]|${B}(?:fais|faites|fait|envoie|envoyez|envoi)(?:-moi| moi)? un om${END}`,
  // B89: Wave, Senegal's main mobile money ("Fais-moi un Wave de 10 000", "Wave : 77 …")
  String.raw`wave (?:money|mobile)|(?:par|via|by|sur|on|por|pelo|per|через|عبر) wave${END}|${B}(?:un|le|ton|mon|ce|via|par) wave de [0-9]|${B}wave(?:-moi| moi)${END}|${B}(?:fais|faites|fait|envoie|envoyez|envoi)(?:-moi| moi)? (?:un |le )?wave${END}|${B}wave ?[:=] ?\+?[0-9]`,
  // B84: a request to pay or send right before an amount without a currency ("verser 20 000", "Envoie-moi 50 000",
  // "Send 50k", "Кинь 500", "حول 5000"); in Chinese with 元/块 ("先交500元", "转500元给我"). B91: also someone who takes,
  // asks or charges an amount ("Le club prend 50 000 F", "El club cobra 200 euros", "Клуб берёт 5000 рублей"). B229: also
  // "Règle 25 000 F".
  String.raw`${B}(?:vers(?:er|ez|e)|envoi(?:e|es)?|envoy(?:er|ez|ons)|pa(?:ie|ye|yez|yer)|d[ée]pos(?:e|ez|er)|transf[ée]r(?:e|ez|er)|r[éèe]gl(?:e|ez|er)|prend(?:s|ent|re)?|demand(?:e|es|ent|er)|exig(?:e|es|ent|er)|r[ée]clam(?:e|es|ent|er)|send|pay|transfer|wire|drop|deposit|takes?|charges?|asks?(?: for)?|demands?|env[íi](?:a|e|en|ar|ame)|mand(?:a|e|en|ar|ame)|pag(?:a|ue|uen|ar)|abon(?:a|e|en|ar)|ingres(?:a|e|en|ar)|deposit(?:a|e|en|ar)|transfier(?:a|e|en)|transfir(?:a|am)|cobr(?:a|an|am|ar|o)|pid(?:e|en)|ped(?:e|em)|exig(?:e|en|em)|adelant(?:a|ar|e|en|ad|as)|adiant(?:a|ar|e|em)|[üu]berweis(?:e|en|t)|schick(?:e|en|t)?|sende|senden|verlang(?:t|en)|nimmt|nehmen|перевед\p{L}*|переве(?:ди|дите)|скин\p{L}*|кин(?:ь|ьте)|закин\p{L}*|задонат\p{L}*|отправ\p{L}*|внес(?:и|ите|ти)|заплат\p{L}*|оплат\p{L}*|бер[её](?:т|м)|берут|возьм(?:ёт|ет|ут)|требу(?:ет|ют)|прос(?:ит|ят)|حول|حولي|حولوا|ارسل|ارسلي|ابعث|ابعت|ادفع|تحويل|ياخذ|ياخذون|يطلب|يطلبون)(?:[ -](?:me|moi|nous|us|him|her|lui|leur|mir|uns|мне|нам|لي))? ${BARE_AMOUNT}${NOT_SALARY}`,
  String.raw`(?:交|转|付|打|汇|充|收取?)(?:我|给我)?[0-9][0-9,.]* ?(?:元|块|美元|欧元|万)`,
  // B84: a contribution, charge, cost or phone credit with an amount ("Participation de 25 000 F", "processing cost
  // 100$", "Top up my airtime with 5000"; B89: "charges of N50,000").
  String.raw`${B}(?:participation|participa[çc][ãa]o|contribution|contribu(?:e|er|ez|te|ir)|contribuci[óo]n|contribui[çc][ãa]o|aporte|beitrag|unkosten|charges?|costs?|airtime|cr[ée]dit|recharge|top ?up|مساهم[ةه])${END}(?:[ :]+\p{L}+){0,3}[ :]+(?:[$€£₦₵₽¥] ?|n)?${BARE_AMOUNT}${NOT_SALARY}`,
  // B89: the registration with an amount ("Registration is 20k naira", "Inscription : 25 000 F"; "Inscription de 25 000 F"
  // only at the start of a sentence, not "Le club paie l'inscription de 25 000 F"); "remit the sum of 50,000"; giving an
  // amount when it is a duty or asked for ("You must give 30 000 F", "Faut donner 30 000 F", "Give me 30 000"), not "the
  // club will give 100 000 F to the winner".
  String.raw`${B}(?:registration|inscription|inscripci[óo]n|inscri[çc][ãa]o|anmeldung|registrierung|регистраци\p{L}*)${END}(?: fees?)?(?: (?:is|est|es|é|ist|costs?|co[ûu]te|cuesta|custa|kostet|стоит)(?: (?:of|de|von))?)?[ :]+(?:[$€£₦₵₽¥] ?|n)?${BARE_AMOUNT}${NOT_SALARY}|(?:^|[.!?:;\n] ?)(?:registration|inscription|inscripci[óo]n|inscri[çc][ãa]o|anmeldung|registrierung) (?:of|de|von) (?:[$€£₦₵₽¥] ?|n)?${BARE_AMOUNT}${NOT_SALARY}`,
  String.raw`${B}remit(?:s|ted)?(?: \p{L}+){0,3} (?:[$€£₦₵₽¥] ?|n)?${BARE_AMOUNT}${NOT_SALARY}`,
  String.raw`${B}(?:(?:must|have to|has to|need to|needs to|should|faut|dois|doit|devez|devras|devrez|hay que|tienes que|tiene que|tienen que|debes|debe|deben|tem que|tens que|t[êe]m que|precisa|precisas|precisam|нужно|надо|должен|должна|должны)(?: \p{L}+)? (?:give|donner|dar|geben|дать|отдать)|(?:give|donne|donnez|gib|gebt|дай|дайте)[ -](?:me|moi|nous|us|mir|uns|мне|нам))(?: \p{L}+){0,2} (?:[$€£₦₵₽¥] ?)?${BARE_AMOUNT}${NOT_SALARY}`,
  // B89: French "paie" as an order (at the start of a sentence, also after "pour rejoindre le club": "rejoindre le club"
  // is taken out first) or after "tu", then what is paid and an amount ("Paie l'inscription de 25 000 F", "Pour rejoindre
  // le club paie l'inscription de 25 000 F", "tu paies ta place 20 000 F"); not "Le club paie l'inscription de 25 000 F"
  // (the club pays) nor a salary ("Paie mensuelle de 300 000 F").
  String.raw`(?:(?:^|[.!?:;,\n]) ?(?:pour |afin de )?|${B}(?:tu|toi) )pa(?:ie|ies|ye|yes) (?:l['’] ?|(?:la|le|les|ton|ta|tes|votre|vos|un|une|des|ce|cet|cette|ces) )(?!(?:salaire|mois|mensu)\p{L}*)[\p{L}'’-]+(?: [\p{L}'’-]+){0,2} (?:[$€£₦₵₽¥] ?)?${BARE_AMOUNT}${NOT_SALARY}`,
  // B84: an amount for the trial, the file or the registration ("Kosten von 200 Euro für die Probe"); B229: to confirm
  // a place ("Only 15 000 F to confirm your place", "Seulement 15 000 F pour confirmer ta place"). Only the last 3 digits
  // of a long number are read ("[0-9]{3}", same matches as "[0-9]{3,}" or "12 000"): a run of digits is not re-read from
  // each of its digits (B92). The amount in words is a part of its own (B230, see alternatives()).
  String.raw`(?:[0-9]{3}|[0-9] ?(?:[$€£₦₵₽¥]|euros?|eur|usd|dollars?|naira|f ?cfa|cfa|francs?|f${END})|[$€£₦₵₽¥] ?[0-9]+)${AMOUNT_PURPOSE}`,
  String.raw`${WORDS_AMOUNT}${AMOUNT_PURPOSE}`,
  // B229: an amount with a currency right before "registration" ("Salary paid only after the 50 000 F registration";
  // "150 registration forms" is a count). B236: also "50k", in words, the plural, "sign-up", "enrolment", and the
  // registration in the other languages with the amount before or after it ("les 50 000 F d'inscription", "l'inscription de
  // 50 000 F", "Anmeldung für 50 000 F", "регистрации за 50 000 F", "التسجيل بمبلغ 50 000 فرنك"). B235: not "U17 F
  // registration" (CURRENCY_AMOUNT), nor one that is not needed or a bonus (REGISTRATION_NOT_ASKED); one a club pays and a
  // denied one are taken out first (REGISTRATION_NOT_SIGNS). B246: also "registration for 50 000 F" (B250: the French "inscription pour"), the Arabic
  // "التسجيل بـ 50000 فرنك" and a bare amount right after "التسجيل".
  String.raw`${B}(?:${CURRENCY_AMOUNT} (?:d['’] ?|de (?:l['’] ?)?)?${REGISTRATION}${END}|${REGISTRATION} (?:(?:of|for|pour|de|à|a|für|von|über|за|в|بمبلغ|بقيمة|مقابل) |بـ ?|ب ?|(?<=التسجيل ))${CURRENCY_AMOUNT})${REGISTRATION_NOT_ASKED}`,
  // Brazilian Pix transfers and "une petite enveloppe" (a bribe).
  String.raw`${B}(?:um|o|no|via|por|de|faz|fazer|manda|mande) pix${END}|${B}pix de [0-9]|chave pix|petite enveloppe`,
  // An amount together with a request to pay or send (MONEY_AMOUNT and MONEY_REQUEST above, anywhere in the text).
  MONEY_ANYWHERE,
  ...MONEY_MORE,
];

const PRIVATE_CONTACT = [
  // WhatsApp, also misspelt ("whatsap", "watsapp", "wats app", "whats-app", "wasap", "wapp", "WA me"), and its local
  // names. Latin app names also match when glued to Chinese or Arabic text (BL, ENDL; B84).
  // B89: "wtsp", "wsp", "ouatsap", "wotsap", "وات ساب", "wатсап" (Latin w).
  String.raw`${BL}(?:w+h*|ou)[aoe]*t*['’]?s+[ -]?a+p+${ENDL}|${BL}wh?at+ap+${ENDL}|${BL}(?:wh?tsp|wsp)${ENDL}|${BL}gu?asap|zapzap|(?:pelo|no|via|por) zap${END}|${BL}wapp${ENDL}|${BL}wa (?:me|moi)${ENDL}|${BL}(?:on|sur|via|par|por|pelo|em|auf|by) wa(?![a-z.])`,
  String.raw`واتس|وتساب|واتزاب|وات ساب|[wв]а[тц]+с?ап|вотс?ап`,
  // Telegram, Signal, imo, Viber, WeChat ("vx", "加微", "绿泡泡"), QQ ("扣扣"), LINE, Skype, KakaoTalk ("Referee signal:
  // offside" and "Imo 2019" are not apps: see NOT_SIGNS and the 6 digits after imo or signal, B85); "飞机号" (B89)
  String.raw`t[eé]l[eé]?[gq]r[a]m|телеграм|телег[аеиуо]${END}|${B}(?:в|на) (?:тг|инсте)${END}|ت[ي]?ل[ي]?[غجكق]رام|电报|飞机号|纸飞机`,
  String.raw`signal ?(?:app|:|\+?[0-9](?:[ .-]?[0-9]){5,})|${B}(?:on|sur|via|par|by|en|no|em|auf|per|por) (?:signal|imo)${END}|${B}imo ?(?:app|:|\+?[0-9](?:[ .-]?[0-9]){5,})|ايمو`,
  String.raw`v[iy]ber|فايبر|вайбер|wechat|weixin|微信|${BL}vx${ENDL}|v信|薇信|加微|加v${ENDL}|绿泡泡|${BL}qq${ENDL}|扣扣`,
  String.raw`${BL}line(?: ?id| app)? ?:|${BL}line (?:id|app)${ENDL}|${BL}skype${ENDL}|скайп|سكايب|kakao`,
  // Instagram, Snapchat, TikTok, Facebook, Messenger, VK
  String.raw`instagram|insta ?[:@]|${B}ig ?:|snapchat|snap ?[:@]|tik ?tok|${BL}messenger${ENDL}|抖音|انستغرام|انستقرام|انستجرام|انستا|سناب|تيك ?توك|инстаграм|инсту|${B}инста${END}|снапчат|тик-?ток`,
  String.raw`facebook|${BL}fb${ENDL}|фейсбук|${B}фб${END}|فيسبوك|فيس بوك|脸书|${BL}vk(?:ontakte)?${ENDL}|вконтакт|${B}вк${END}`,
  // "DM me", "in my DMs", "on insta", "écris-moi sur insta", "напиши в личку", "私信我"; B89: "PM me", "Inbox me",
  // "MP-moi", "per DM", "per PN", "al DM" (football positions "in DM or CM" are taken out first: NOT_SIGNS), Brazilian
  // "me chama no direct" (Instagram's direct messages; not "no direct flight"), "on the gram" (Instagram)
  String.raw`${BL}(?:dm|inbox|mp)[ -](?:me|moi)${ENDL}|(?:^|[^a-z0-9 ]|[^0-9 ] )pm[ -](?:me|moi)${ENDL}|${BL}(?:my|mes|en|par|in|by|via|por|em|per|al) dms?${ENDL}|${BL}per pn${ENDL}|${BL}(?:on|sur|en|via|par|no|na|em|auf|by|por|pelo) (?:insta|ig|fb|snap|vk|tg)${ENDL}|${B}(?:en|par) mp${END}|${B}(?:por|al) (?:md|privado)${END}|${B}no (?:pv|privado)${END}|в личк|${B}в лс${END}|私信|私聊|علي الخاص|راسلني خاص`,
  // B229: "Écris-moi en privé", "Schreib mir privat" (as "DM me")
  String.raw`${B}(?:[ée]cri[st]|[ée]crivez|[ée]crire|contacte|contactez|contacter|parle|parlez|viens|venez|envoie|envoyez)(?:[ -](?:moi|nous))? en (?:priv[ée]|mp|pv)${END}|${B}(?:schreib\p{L}*|kontaktier\p{L}*|meld\p{L}*)(?: (?:mir|uns|dich|sich))? privat${END}`,
  String.raw`${B}(?:chama|chame|chamar|manda|mande|mandar|fala|fale|falar|escreve|escreva|envia|envie|me)(?: \p{L}+)? (?:no|pelo|por) direct${END}|${B}(?:on|via|by|sur) the gram${END}`,
  // 2026-12-29 (manual, see MONEY_MORE): talking outside the site ("fuera de la plataforma", "fora da plataforma",
  // "außerhalb der Plattform", "вне сайта", "خارج الموقع", "outside the platform", "en dehors de la plateforme"), private
  // messages ("Privatnachricht", "в личные сообщения", "私下联系", "加我好友", "كلمني خاص").
  String.raw`fuera de (?:la |esta )?(?:plataforma|web|aplicaci[óo]n|app|contactfoot)|fora d[ao] (?:plataforma|site|aplicativo|aplica[çc][ãa]o|app|contactfoot)|au(?:ß|ss)erhalb (?:der |von |dieser )?(?:plattform|website|app|contactfoot)|outside (?:of )?(?:the |this )?(?:platform|app|contactfoot)|en dehors (?:de la plateforme|de l['’] ?app\p{L}*|de contactfoot)|hors (?:de la )?plateforme`,
  String.raw`privatnachricht|личн\p{L}* (?:сообщени|переписк)\p{L}*|вне (?:сайта|платформы|приложения|contactfoot)|в обход (?:сайта|платформы|contactfoot)`,
  String.raw`私下(?:联系|交易|沟通|聊|转账|付款|见面)|加我(?:好友|电话|手机)|(?:站外|平台外)(?:联系|交易|沟通)`,
  String.raw`خارج (?:ال)?(?:موقع|منص[ةه]|تطبيق)|كلمني (?:علي )?(?:ال)?خاص|${B}(?:في|ع) الخاص`,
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
  // Each Latin word of 5 letters or more, once (B92: a long text repeats its words).
  return [...new Set(words.match(/[a-z]{5,}/gu))].some(
    (word) =>
      APP_CONSONANTS.has(consonants(word)) ||
      APP_NAMES.some(
        (name) =>
          Math.abs(name.length - word.length) <= 1 &&
          editDistance(word, name) <= 1,
      ),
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
    pattern: new RegExp(MONEY.join("|"), "u"),
  },
  {
    flag: "guaranteed_visa",
    weight: 25,
    pattern: new RegExp(
      [
        String.raw`visa (?:garanti(?:e|s|es)?|assuré(?:e|s|es)?)${END}|guaranteed visa|visa guaranteed`,
        // B89: "100% visa success", "visa 100% garanti"; not "visa 100% pris en charge" (paid by the club)
        String.raw`100 ?% (?:de |du )?(?:visa|visado|visto|visum) (?:garanti|guarantee|assur|success|r[ée]ussi|approv|aprobad|aprovad|s[uû]r|sure|segur|sicher)|(?:visa|visado|visto|visum) (?:à |a )?100 ?% (?:garanti|guarantee|assur|s[uû]r|sure|segur|garantiz|garantid|garantiert|sicher)`,
        String.raw`visado (?:garantizado|asegurado)|visa garantizada|visto (?:garantido|assegurado)`,
        String.raw`visum garantiert|garantiert\p{L}* visum`,
        String.raw`гарантированн\p{L}* виз|виз\p{L}* гарантирован`,
        // B234: up to two words between (GUARANTEE_GAP): "Guaranteed student visa", "The visa is guaranteed", "Visa
        // étudiant garanti", "Visado de estudiante garantizado", "Garantiertes Studentenvisum", "Studentenvisum garantiert".
        String.raw`${B}guarantee[ds]?(?: (?:you|your|him|her|them|a|an|the))*${GUARANTEE_GAP}visas?${END}|${B}visas?${GUARANTEE_GAP}guaranteed${END}`,
        String.raw`${B}(?:visas?|visados?|vistos?)${GUARANTEE_GAP}(?:garanti(?:e|s|es)?|garantizad[oa]s?|garantid[oa]s?)${END}`,
        String.raw`garantiert\p{L}*${GUARANTEE_GAP}\p{L}*visum|visum${GUARANTEE_GAP}garantiert${END}`,
        String.raw`гарантированн\p{L}*${GUARANTEE_GAP}виз|${B}виз\p{L}*${GUARANTEE_GAP}гарантирован`,
        // Offer checker follow-ups (2026-12-29): not after a negation ("不保证签证").
        String.raw`${ZH_NOT_NEGATED}(?:保证签证|签证保证|包签证|包办签证|保签)`,
        // Offer checker follow-ups (2026-12-29, manual): "Виза 100% будет", "100% получишь визу".
        String.raw`${B}виз(?:а|у|ы|ой)?${RU_FOR_SURE}|${B}100 ?% (?:будет|будешь|получишь|получите|получит|сделаем|оформим) (?:\p{L}+ )?виз(?:а|у|ы|ой)?${END}`,
        String.raw`تاشير[ةه] مضمون|ضمان التاشير|فيزا مضمون`,
        // 2026-12-29 (manual): "Te garantizamos el visado", "Garantimos o visto", "Wir garantieren dir das Visum",
        // "Гарантируем визу", "نضمن لك التأشيرة", "包出签", "百分百出签".
        String.raw`${GUARANTEE_VERB}${GUARANTEE_GAP}(?:visas?|visados?|vistos?|\p{L}*visum|виз(?:а|у|ы|ой)?)${END}`,
        String.raw`${AR_GUARANTEE_VERB} (?:ال)?(?:تاشير[ةه]|فيزا)`,
        String.raw`${ZH_NOT_NEGATED}(?:包|保证)(?:出签|过签|拿签)|(?:百分之?百|100 ?%) ?(?:能|可以)?(?:出签|拿到签证|过签)|签证包过`,
      ].join("|"),
      "u",
    ),
  },
  {
    flag: "guaranteed_contract",
    weight: 20,
    pattern: new RegExp(
      [
        String.raw`contrat (?:garanti(?:e|s|es)?|assuré(?:e|s|es)?)${END}|signature (?:garantie|assurée)|guaranteed (?:contract|signing)|contract guaranteed`,
        // "100%" only next to a promise ("100% sûr", "garanti à 100%"), not "I gave 100% in training"
        String.raw`100 ?% ?(?:garanti|guarantee|assur|sure|s[uû]r|segur|garantiz|garantid|garantiert|sicher|гарант|保证|مضمون)|(?:garanti|guaranteed|assur[ée]|garantizad|garantid|garantiert|гарантирован)\p{L}* (?:à |a |zu |на )?100 ?%|保证100 ?%|مضمون 100 ?%`,
        String.raw`contrato (?:garantizado|asegurado|garantido)|fichaje garantizado|assinatura garantida`,
        String.raw`vertrag garantiert|garantiert\p{L}* vertrag|vertragsgarantie`,
        String.raw`гарантированн\p{L}* контракт|контракт гарантирован`,
        // B234: up to two words between (GUARANTEE_GAP): "Guaranteed pro contract", "A pro contract is guaranteed",
        // "Contrat pro garanti", "Contrato profesional garantizado", "Garantierter Profivertrag", "Der Vertrag ist garantiert".
        String.raw`${B}guarantee[ds]?(?: (?:you|your|him|her|them|a|an|the))*${GUARANTEE_GAP}(?:contracts?|signing)${END}|${B}(?:contracts?|signing)${GUARANTEE_GAP}guaranteed${END}`,
        String.raw`${B}(?:contrats?|contratos?|fichajes?)${GUARANTEE_GAP}(?:garanti(?:e|s|es)?|garantizad[oa]s?|garantid[oa]s?)${END}`,
        String.raw`garantiert\p{L}*${GUARANTEE_GAP}\p{L}*vertr[äa]g|vertrag${GUARANTEE_GAP}garantiert${END}`,
        String.raw`гарантированн\p{L}*${GUARANTEE_GAP}контракт|${B}контракт\p{L}*${GUARANTEE_GAP}гарантирован`,
        // Offer checker follow-ups (2026-12-29): not after a negation ("不保证签约" is "signing not guaranteed").
        String.raw`${ZH_NOT_NEGATED}(?:保证合同|合同保证|保证签约|包签约)`,
        // Offer checker follow-ups (2026-12-29, manual): "Контракт 100% будет", "100% подпишешь контракт", "ضمان عقد".
        String.raw`${B}контракт\p{L}*${RU_FOR_SURE}|${B}100 ?% (?:будет|будешь|получишь|получите|получит|подпишешь|подпишете|подпишем) (?:\p{L}+ )?контракт\p{L}*`,
        AR_CONTRACT_GUARANTEE,
        String.raw`عقد (?:احترافي )?مضمون|توقيع مضمون`,
        // 2026-12-29 (manual): "Te garantizamos un contrato", "Garantimos um contrato", "Wir garantieren dir einen
        // Profivertrag", "Гарантируем контракт", "نضمن لك عقد"; "Firma garantizada", "Contrato assegurado", "Profivertrag
        // sicher", "عقد احتراف مضمون"; "百分百签约", "包进职业队", "一定能签合同".
        String.raw`${GUARANTEE_VERB}${GUARANTEE_GAP}(?:contrats?|contratos?|fichajes?|firmas?|assinaturas?|\p{L}*vertr[äa]g\p{L}*|контракт\p{L}*)${END}`,
        String.raw`${B}(?:contratos?|fichajes?|firmas?|assinaturas?)${GUARANTEE_GAP}(?:asegurad[oa]s?|assegurad[oa]s?|garantizad[oa]s?|garantid[oa]s?)${END}|vertr[äa]ge? (?:ist |sind )?(?:dir |ihnen |euch )?sicher${END}`,
        String.raw`${AR_GUARANTEE_VERB} (?:ال)?عقد|عقد \p{L}+ مضمون`,
        String.raw`(?:百分之?百|100 ?%) ?(?:能|可以)?(?:签约|签合同|拿到合同)|${ZH_NOT_NEGATED}(?:包|保证)(?:进|进入)(?:职业队|一线队|欧洲|俱乐部|职业俱乐部)|${ZH_NOT_NEGATED}(?:一定|肯定|绝对)(?:能|可以|会)(?:签约|签合同|签下)|${ZH_NOT_NEGATED}保证签(?:合同|下)`,
      ].join("|"),
      "u",
    ),
  },
  {
    flag: "private_contact",
    weight: 10,
    pattern: new RegExp(PRIVATE_CONTACT.join("|"), "u"),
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
        // 2026-12-29 (manual, see MONEY_MORE): "Solo hoy", "Date prisa", "cuanto antes", "Só hoje", "o mais rápido
        // possível", "Nur heute", "Beeil dich", "Только сегодня", "как можно скорее", "仅限今天", "抓紧", "只剩", "اليوم فقط",
        // "قبل فوات الأوان", "عدد المقاعد محدود" (not "بسرعة": a player's speed).
        String.raw`s[óo]lo (?:por )?hoy${END}|date prisa|d[ée]nse prisa|cuanto antes|lo antes posible|[úu]ltimas plazas|pocas plazas|quedan (?:s[óo]lo )?[0-9]+ plazas`,
        String.raw`${B}s[óo] (?:por )?hoje${END}|o mais r[áa]pido poss[íi]vel|quanto antes|[úu]ltimas vagas|poucas vagas|restam (?:s[óo] )?[0-9]+ vagas`,
        String.raw`nur (?:noch )?heute|beeil (?:dich|euch)|beeilen sie sich|so schnell wie m[öo]glich|schnellstm[öo]glich|nur noch (?:[0-9]+|wenige) pl[äa]tze|wenige pl[äa]tze|letzte pl[äa]tze`,
        String.raw`только сегодня|поторопи\p{L}*|тороп(?:ись|итесь)|как можно (?:скорее|быстрее)|осталось (?:мало|всего|только) (?:[0-9]+ )?мест|последние места|успей(?:те)?${END}`,
        String.raw`仅限今[天日]|只限今[天日]|今[天日]截止|抓紧|尽快|名额不多|仅剩|只剩|先到先得|过时不候|赶快|赶紧`,
        String.raw`اليوم فقط|فقط اليوم|في اسرع وقت|قبل فوات الاوان|(?:ال)?مقاعد محدود[ةه]|عدد (?:ال)?(?:مقاعد|اماكن) محدود|سارع(?:وا)?${END}|لا تتاخر`,
      ].join("|"),
      "u",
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
        // 2026-12-29 (manual, see MONEY_MORE): the Spanish DNI, the Portuguese BI, the Brazilian RG and CPF ("bi-campeão"
        // is not one), a German ID or passport copy, Chinese "证件照", Arabic "صورة الهوية", "البطاقة الشخصية", "بطاقة التعريف".
        String.raw`${B}dni${END}|carn[ée]t? de identidad|documento nacional de identidad|${B}(?:bi|rg|cpf)(?![\p{L}\p{N}-])`,
        String.raw`ausweis(?:kopie|nummer|foto)|${B}ausweis(?:es)?${END}|pass(?:kopie|foto)`,
        String.raw`证件(?:照|复印|扫描|号)`,
        String.raw`صور[ةه] (?:ال)?(?:هوي[ةه]|بطاق[ةه]|جواز)|(?:ال)?بطاق[ةه] (?:ال)?شخصي[ةه]|رقم (?:ال)?هوي[ةه]|بطاق[ةه] (?:ال)?تعريف`,
      ].join("|"),
      "u",
    ),
  },
];

export const offerCheckLevel = (score: number): OfferCheckLevel =>
  score >= 50 ? "high" : score >= 20 ? "medium" : "low";

// ---- Normalisation (B81) -------------------------------------------------------------------------------------

// Invisible characters, emoji variation selectors and the keycap mark ("7️⃣" = "7" + U+FE0F + U+20E3). B156: every
// Unicode Default_Ignorable_Code_Point (browsers draw none of them, so one inside "send" hid the word from the rules):
// also U+2065, U+FFF0–U+FFF8, the shorthand format controls U+1BCA0–U+1BCA3, the musical format controls
// U+1D173–U+1D17A, and U+E0000–U+E0FFF (tag characters, variation selectors 17–256). B238: also the C0 and C1 control
// characters other than the tab and the line and page breaks (U+000A–U+000D, U+0085): U+0000 is drawn as nothing, the
// others as a box inside a word ("se▯nd"). Same list in ScamSignals.php.
const INVISIBLE =
  /[\u0000-\u0008\u000E-\u001F\u007F-\u0084\u0086-\u009F\u00AD\u034F\u061C\u0640\u064B-\u065F\u0670\u115F\u1160\u17B4\u17B5\u180B-\u180F\u200B-\u200F\u202A-\u202E\u2060-\u206F\u20E3\u3164\uFE00-\uFE0F\uFEFF\uFFA0\uFFF0-\uFFF8\u{1BCA0}-\u{1BCA3}\u{1D173}-\u{1D17A}\u{E0000}-\u{E0FFF}]/gu;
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

// The only characters plainChar can change (B92: a callback for every other non-ASCII character was slow).
const PLAIN_CHAR_CANDIDATES =
  /(?![\x00-\x7F])[\p{Nd}\u00B2\u00B3\u00B9\u02B0-\u02E3\u1D2C-\u1DBB\u2070-\u2089\u2460-\u24FF\u2776-\u2792\u3002\uFF01-\uFF61\u{1D400}-\u{1D6A3}\u{1F100}]/gu;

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
 * one space for a run of spaces (B92: no rule re-reads a long run of spaces from each of them), Arabic alef forms as
 * "ا", "ى" and the Persian "ی" as "ي", "ک" as "ك", and the veh and peh used for V and P as "ف" and "ب" ("ڤيزا",
 * 2026-12-29), traditional Chinese characters as the simplified ones the rules are written with ("簽證費" as "签证费",
 * TRADITIONAL; offer checker follow-ups 2026-12-29), lower case. A full stop between a word and a capitalised short word that is also a web address
 * ending ("Dakar.Ma famille", B90: Portuguese "bem.Eu estou") is a new sentence, not a link: a space is put after it (B85).
 */
export function normalizeText(text: string): string {
  return text
    .normalize("NFKC")
    .replace(TRADITIONAL_CHARS, (ch) => SIMPLIFIED_OF.get(ch) ?? ch)
    .replace(INVISIBLE, "")
    .replace(PLAIN_CHAR_CANDIDATES, (ch) => plainChar(ch) ?? ch)
    .replace(/\p{Zs}+/gu, " ")
    .replace(/[أإآٱ]/gu, "ا")
    .replace(/[ىی]/gu, "ي")
    .replace(/ک/gu, "ك")
    .replace(/ڤ/gu, "ف")
    .replace(/پ/gu, "ب")
    .replace(
      /(\p{Ll})\.(?=(?:Ma|Me|De|Es|Ne|Et|Sa|Ca|Us|Be|Co|Eu)(?![\p{L}\p{N}]))/gu,
      "$1. ",
    )
    .toLowerCase()
    .replace(
      /^(?=[\s\S]*\p{Script=Cyrillic})(?=[\s\S]*[aeopcxykmth])[\s\S]*/u,
      (all) => all.replace(/\p{L}+/gu, cyrillicWord),
    );
}

// B271: Latin letters that look like Cyrillic ones, typed inside a word that also holds Cyrillic letters ("Пepeвeди дeньги
// нa кapту", "Oплaтa чepeз CБП"), read as the Cyrillic letters, so the Russian rules read the word. Only letters that
// CONFUSABLES reads back as the same Latin letter: wordForm still reads such a word as Latin ("whаtsаpp" with a Cyrillic а).
const LATIN_IN_CYRILLIC: Readonly<Record<string, string>> = {
  a: "а",
  e: "е",
  o: "о",
  p: "р",
  c: "с",
  x: "х",
  y: "у",
  k: "к",
  m: "м",
  t: "т",
  h: "н",
};
function cyrillicWord(letters: string): string {
  return /\p{Script=Cyrillic}/u.test(letters)
    ? letters.replace(/[aeopcxykmth]/gu, (ch) => LATIN_IN_CYRILLIC[ch])
    : letters;
}

// Offer checker follow-ups (2026-12-29): the traditional forms of the Chinese characters the rules use, then the simplified
// form of each, in the same order ("簽證" visa, "保證" guarantee, "費用" costs, "俱樂部" club, "轉帳" transfer…). Same
// strings in ScamSignals.php (TRADITIONAL, SIMPLIFIED). Two traditional forms may give one simplified character (帳 / 賬).
export const TRADITIONAL =
  "萬業兩個樂書僅會內冊別辦務發號後員週場塊復複奪獎寶對將盡戶掃護報擔無時機歐匯溝沒測現電碼簽籤係繫緊紅約級紀納紙線練紹經給絕續綠繳職聯勝臉薦營見視訂訓證証試話請負責賬帳費資賽贏趕轉過進遠裡裏鐘鍾錢銀銷隊須頻額飛馬註臺";
export const SIMPLIFIED =
  "万业两个乐书仅会内册别办务发号后员周场块复复夺奖宝对将尽户扫护报担无时机欧汇沟没测现电码签签系系紧红约级纪纳纸线练绍经给绝续绿缴职联胜脸荐营见视订训证证试话请负责账账费资赛赢赶转过进远里里钟钟钱银销队须频额飞马注台";
const SIMPLIFIED_CHARS = Array.from(SIMPLIFIED);
const SIMPLIFIED_OF: ReadonlyMap<string, string> = new Map(
  Array.from(TRADITIONAL, (ch, i) => [ch, SIMPLIFIED_CHARS[i]]),
);
const TRADITIONAL_CHARS = new RegExp(`[${TRADITIONAL}]`, "gu");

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
const TLD = String.raw`com|net|org|edu|info|biz|io|co|app|xyz|online|site|shop|store|ly|gl|tv|africa|sn|ci|cm|ng|gh|ma|fr|be|ch|de|uk|es|pt|ru|cn|ke|za|tn|dz|ml|bf|ne|tg|bj|ga|cd|cg|gn|mr|ug|tz|rw|et|eg|br|ao|mz|cv|us|ca|ae|qa|sa|lu|nl|eu|me|top|space|ee|tk|icu|vip|cc|ws`;
const SEPARATORS = String.raw`[ .\-_*·|\/\\]`;

/**
 * Second reading of a normalised text, for words written to escape the rules: digits inside words ("wh4tsapp");
 * "(at)", "[dot]", "(.)", " dot com", "собака … точка ru", "arroba", "艾特"; look-alike letters in words that mix them
 * with Latin ones (or are made only of them); letters written one by one ("w h a t s a p p", "w.h.a.t.s.a.p.p",
 * "W h @ t s @ p p", "s a h e l . c o m" → "sahel.com").
 */
export function wordForm(normalized: string): string {
  return (
    normalized
      .replace(
        /([a-z])([013457@$]+)(?=[a-z])/gu,
        (_, letter: string, chars: string) =>
          letter + [...chars].map((c) => LEET[c] ?? c).join(""),
      )
      .replace(/ *[[({<] *(?:at|arobase|@) *[\]})>] */gu, "@")
      .replace(/ *[[({<] *(?:dot|point|punto|ponto|punkt|\.) *[\]})>] */gu, ".")
      // B89: "sahel arobase sahel point sn", "sahel arroba sahel punto sn": after "arobase", "point" is a dot before
      // any ending.
      .replace(
        new RegExp(
          String.raw` (?:arobase|arroba|собака) ([\p{L}\p{N}-]+) (?:point|punto|ponto|punkt|dot|точка) (?=(?:${TLD})(?![\p{L}\p{N}]))`,
          "gu",
        ),
        "@$1.",
      )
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
      )
  );
}

// Accented Latin letters and their plain letter (lower case; generated from Unicode NFD, so hosts without intl read them
// the same way).
const ACCENTED =
  "àáâãäåçèéêëìíîïñòóôõöùúûüýÿāăąćĉċčďēĕėęěĝğġģĥĩīĭįĵķĺļľńņňōŏőŕŗřśŝşšţťũūŭůűųŵŷźżžơưǎǐǒǔǖǘǚǜǟǡǧǩǫǭǰǵǹǻȁȃȅȇȉȋȍȏȑȓȕȗșțȟȧȩȫȭȯȱȳḁḃḅḇḉḋḍḏḑḓḕḗḙḛḝḟḡḣḥḧḩḫḭḯḱḳḵḷḹḻḽḿṁṃṅṇṉṋṍṏṑṓṕṗṙṛṝṟṡṣṥṧṩṫṭṯṱṳṵṷṹṻṽṿẁẃẅẇẉẋẍẏẑẓẕẖẗẘẙạảấầẩẫậắằẳẵặẹẻẽếềểễệỉịọỏốồổỗộớờởỡợụủứừửữựỳỵỷỹ";
const PLAIN =
  "aaaaaaceeeeiiiinooooouuuuyyaaaccccdeeeeegggghiiiijklllnnnooorrrssssttuuuuuuwyzzzouaiouuuuuaagkoojgnaaaeeiioorruusthaeooooyabbbcdddddeeeeefghhhhhiikkkllllmmmnnnnoooopprrrrsssssttttuuuuuvvwwwwwxxyzzzhtwyaaaaaaaaaaaaeeeeeeeeiioooooooooooouuuuuuuyyyy";
const ACCENT_MAP: ReadonlyMap<string, string> = new Map(
  [...ACCENTED].map((ch, i) => [ch, PLAIN[i]]),
);

/**
 * B89: the word reading without accents or combining marks ("Wḧätsäpp", "t̲e̲l̲e̲g̲r̲a̲m̲"), only for app names: in other
 * rules accents matter ("transféré" is transfer news, "transfere" a request).
 */
export function withoutAccents(words: string): string {
  return words
    .replace(/\p{M}/gu, "")
    .replace(
      /[\u00E0-\u024F\u1E00-\u1EFF]/gu,
      (ch) => ACCENT_MAP.get(ch) ?? ch,
    );
}

/** A map from each word of the lists to its value ("2": "twenty vingt…" → twenty → 2). */
const wordValues = (
  lists: readonly (readonly [string, string])[],
): ReadonlyMap<string, string> =>
  new Map(
    lists.flatMap(([value, words]) =>
      words.split(" ").map((w): [string, string] => [w, value]),
    ),
  );
/** The words as one alternation, longest first (so "dix-sept" is tried before "dix"). */
const alternation = (words: Iterable<string>): string =>
  [...words].sort((a, b) => b.length - a.length).join("|");

// Number words of the 8 site languages, read as digits for phone numbers ("seven seven one…", "семь семь один…"; B89:
// Egyptian Arabic "زيرو", "اتنين", "تلاتة", "تمانية").
const NUMBER_WORDS = wordValues([
  ["0", "zero zéro cero null ноль нуль صفر زيرو"],
  ["1", "one un une uno um uma eins один одна واحد"],
  ["2", "two deux dos dois duas zwei zwo два две اثنان اثنين اتنين اتنان"],
  ["3", "three trois tres três drei три ثلاثة ثلاثه ثلاث تلاتة تلاته تلات"],
  ["4", "four quatre cuatro quatro vier четыре اربعة اربعه اربع"],
  ["5", "five cinq cinco fünf пять خمسة خمسه خمس"],
  ["6", "six seis sechs шесть ستة سته ست"],
  ["7", "seven sept siete sete sieben семь سبعة سبعه سبع"],
  [
    "8",
    "eight huit ocho oito acht восемь ثمانية ثمانيه ثمان تمانية تمانيه تمان",
  ],
  ["9", "nine neuf nueve nove neun девять تسعة تسعه تسع"],
]);
// B89: tens, teens and hundreds in words, read as digits for phone numbers ("seventy-seven", "soixante-dix-sept",
// "setenta y siete", "trinta e cinco", "семьдесят семь", "سبعة وسبعين", "siebenundsiebzig", "veintitrés", "douze",
// "cent vingt-trois", "one hundred twenty-three", "сто двадцать три", "مية تلاتة وعشرين").
const TEN_WORDS = wordValues([
  ["2", "twenty vingt veinte vinte zwanzig двадцать عشرين عشرون"],
  [
    "3",
    "thirty trente treinta trinta dreißig dreissig тридцать ثلاثين ثلاثون تلاتين",
  ],
  ["4", "forty fourty quarante cuarenta quarenta vierzig сорок اربعين اربعون"],
  ["5", "fifty cinquante cincuenta cinquenta fünfzig пятьдесят خمسين خمسون"],
  ["6", "sixty soixante sesenta sessenta sechzig шестьдесят ستين ستون"],
  ["7", "seventy septante setenta siebzig семьдесят سبعين سبعون"],
  [
    "8",
    "eighty huitante octante quatre-vingt quatre-vingts ochenta oitenta achtzig восемьдесят ثمانين ثمانون تمانين",
  ],
  ["9", "ninety nonante noventa neunzig девяносто تسعين تسعون"],
]);
const TEEN_WORDS = wordValues([
  ["10", "ten dix diez dez zehn десять عشرة عشره"],
  ["11", "eleven onze elf одиннадцать حداشر"],
  ["12", "twelve douze doce doze zwölf двенадцать اتناشر"],
  ["13", "thirteen treize trece treze dreizehn тринадцать تلتاشر"],
  ["14", "fourteen quatorze catorce catorze vierzehn четырнадцать اربعتاشر"],
  ["15", "fifteen quinze quince fünfzehn пятнадцать خمستاشر"],
  [
    "16",
    "sixteen seize dieciséis dieciseis dezesseis dezasseis sechzehn шестнадцать ستاشر",
  ],
  [
    "17",
    "seventeen dix-sept diecisiete dezessete dezassete siebzehn семнадцать سبعتاشر",
  ],
  ["18", "eighteen dix-huit dieciocho dezoito achtzehn восемнадцать تمنتاشر"],
  [
    "19",
    "nineteen dix-neuf diecinueve dezenove dezanove neunzehn девятнадцать تسعتاشر",
  ],
]);
// Units inside German and Spanish one-word numbers ("einundzwanzig", "veintitrés").
const COMPOUND_UNITS = wordValues([
  ["1", "ein uno una un"],
  ["2", "zwei dós dos"],
  ["3", "drei trés tres"],
  ["4", "vier cuatro"],
  ["5", "fünf cinco"],
  ["6", "sechs séis seis"],
  ["7", "sieben siete"],
  ["8", "acht ocho"],
  ["9", "neun nueve"],
]);
const UNIT_WORDS = [...NUMBER_WORDS]
  .filter(([, d]) => d !== "0")
  .map(([w]) => w);
const ZERO = alternation(
  [...NUMBER_WORDS].filter(([, d]) => d === "0").map(([w]) => w),
);
const UNIT = alternation(UNIT_WORDS);
const TENS = alternation(TEN_WORDS.keys());
// Each step with a quick test it needs to pass first (B230: most texts have none of these words, and the steps were slow
// on long texts in other alphabets).
const NUMBER_PARTS: readonly (readonly [
  RegExp,
  (...m: string[]) => string,
  RegExp,
])[] = [
  // "siebenundsiebzig" → 77, "veintitrés" → 23
  [
    new RegExp(
      String.raw`(ein|zwei|drei|vier|fünf|sechs|sieben|acht|neun)und(zwanzig|dreißig|dreissig|vierzig|fünfzig|sechzig|siebzig|achtzig|neunzig)`,
      "gu",
    ),
    (_, unit, tens) => `${TEN_WORDS.get(tens)}${COMPOUND_UNITS.get(unit)}`,
    /und/u,
  ],
  [
    /veinti(uno|una|un|dós|dos|trés|tres|cuatro|cinco|séis|seis|siete|ocho|nueve)(?![\p{L}])/gu,
    (_, unit) => `2${COMPOUND_UNITS.get(unit)}`,
    /veinti/u,
  ],
  // Arabic: the unit first ("سبعة وسبعين" → 77, "ثلاثة عشر" → 13)
  [
    new RegExp(String.raw`(^|[^\p{L}])(${UNIT}) و(${TENS})(?![\p{L}])`, "gu"),
    (_, before, unit, tens) =>
      `${before}${TEN_WORDS.get(tens)}${NUMBER_WORDS.get(unit)}`,
    / و/u,
  ],
  [
    new RegExp(
      String.raw`(^|[^\p{L}])(احد|اثنا|اثني|${UNIT}) عشر(?![\p{L}])`,
      "gu",
    ),
    (_, before, unit) =>
      `${before}1${unit === "احد" ? "1" : unit === "اثنا" || unit === "اثني" ? "2" : NUMBER_WORDS.get(unit)}`,
    / عشر/u,
  ],
  // "zéro sept" → 07
  [
    new RegExp(
      String.raw`(^|[^\p{L}])(?:${ZERO})[- ](${UNIT})(?![\p{L}])`,
      "gu",
    ),
    (_, before, unit) => `${before}0${NUMBER_WORDS.get(unit)}`,
    new RegExp(ZERO, "u"),
  ],
  // Tens with or without a unit ("soixante-dix-sept" = 60 + 17, "trente et un", "treinta y cinco", "trinta e cinco"),
  // teens on their own
  [
    new RegExp(
      String.raw`(^|[^\p{L}])(و?)(${TENS})(?:(?:-et-| et |-and-| and |-| | y | e | и )(${alternation([...UNIT_WORDS, ...TEEN_WORDS.keys()])}))?(?![\p{L}])|(^|[^\p{L}])(${alternation(TEEN_WORDS.keys())})(?![\p{L}])`,
      "gu",
    ),
    (_, before, waw, tens, rest, teenBefore, teen) =>
      tens
        ? `${before}${waw}${Number(TEN_WORDS.get(tens)) * 10 + Number(rest ? (NUMBER_WORDS.get(rest) ?? TEEN_WORDS.get(rest)) : 0)}`
        : `${teenBefore}${TEEN_WORDS.get(teen)}`,
    new RegExp(alternation([...TEN_WORDS.keys(), ...TEEN_WORDS.keys()]), "u"),
  ],
  // Hundreds ("cent 23" → 123, "deux cents" → 200, "hundert23" → 123)
  [
    new RegExp(
      String.raw`(^|[^\p{L}\p{N}])(?:(${UNIT})[- ])?(hundred|cents?|ciento|cien|cento|cem|hundert|сто|مية|ميه|مئة|مائة)(?:(?:[- ]|(?=[0-9]))(?:(?:and|et|y|e|und) |و ?)?([0-9]{1,2}(?![0-9])|(?:${UNIT})(?![\p{L}])))?(?![\p{L}])`,
      "gu",
    ),
    (_, before, unit, _hundred, rest) =>
      `${before}${Number(unit ? NUMBER_WORDS.get(unit) : 1) * 100 + Number(rest ? (NUMBER_WORDS.get(rest) ?? rest) : 0)}`,
    /hundred|cent|cien|cem|hundert|сто|مي[ةه]|مئة|مائة/u,
  ],
];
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
 * that stand for digits inside numbers ("O7 I2", "77l234567"), no emoji between digits ("7⚽7⚽1"); B89: other dashes as
 * "-", middle dots, bullets, "|" and "~" as ".", Arabic and Chinese commas as "," ("77–123", "77•123", "٧٧،١٢٣",
 * "七七、一二三"); tens, teens and hundreds in words (NUMBER_PARTS: "soixante-dix-sept" → 77, "cent vingt-trois" → 123).
 */
export function numericForm(normalized: string): string {
  return NUMBER_PARTS.reduce(
    (text, [pattern, value, needs]) =>
      needs.test(text) ? text.replace(pattern, value) : text,
    normalized
      .replace(/[‐‑‒–—―−]/gu, "-")
      .replace(/[·•∙・‧|~]/gu, ".")
      .replace(/[،、]/gu, ",")
      .replace(/[〇零一幺二两三四五六七八九]/gu, (c) => CJK_DIGITS[c] ?? c),
  )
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

// What the club pays for (B91: only these make "the club pays …" harmless): things (travel, stay, kit, visa, school,
// salary…) and costs (fees, tuition, everything…). B93: costs followed by an amount ("To join the club pay the fees:
// 20 000 F", "paye les frais : 25 000 F", "paga la matrícula: 200 euros") are a request to pay, not something the club
// pays (a salary after the amount still is). B95: only after a verb that can also be an order ("paie", "paga", "zahlt",
// "to pay"); "the club pays / covers / prend en charge the fees (50 000 F)" is the club paying.
const CLUB_FEE_AMOUNT = String.raw`[^.!?\n0-9]{0,20}(?!(?:19|20)[0-9]{2}(?![0-9]|[ .,][0-9]{3}))(?:[0-9]{1,3}(?:[ .,][0-9]{3})+|[0-9]{3,}|[0-9]+ ?(?:k|[$€£₦₵₽¥]|euros?|eur|usd|dollars?|francs?|f|f ?cfa|cfa|reais|naira|cedis?|руб\p{L}*)${END})(?![^.!?\n]{0,30}${SALARY})|[^.!?\n0-9]{0,20}(?:[$€£₦₵₽¥]|us\$|r\$) ?[0-9]`;
const CLUB_PAYS_THINGS = String.raw`(?:travel|trips?|flights?|tickets?|plane|airfare|transport\p{L}*|accommodation|lodging|housing|hotels?|rooms?|food|meals?|board|kit|equipment|visas?|medical|insurance|school\p{L}*(?: fees?)?|salar\p{L}*|wages?|voyages?|d[ée]placements?|billets?|vols?|avion|h[ée]bergement|logement|h[ôo]tel|repas|nourriture|[ée]quipement|maillots?|soins|assurance|salaires?|viajes?|vuelos?|billetes?|pasajes?|transporte|alojamiento|hospedaje|comida|alimentaci[óo]n|equipaci[óo]n|equipo|visado|seguro|sueldo|viage(?:m|ns)|voos?|passage(?:m|ns)|bilhetes?|alojamento|hospedagem|alimenta[çc][ãa]o|equipamento|visto|sal[áa]rio|reise\p{L}*|flug\p{L}*|unterkunft|verpflegung|essen|ausr[üu]stung|visum|versicherung|gehalt|anreise|дорог\p{L}*|перел[её]т\p{L}*|билет\p{L}*|проезд|поездк\p{L}*|проживани\p{L}*|жиль\p{L}*|гостиниц\p{L}*|отел\p{L}*|питани\p{L}*|экипировк\p{L}*|форм\p{L}*|виз\p{L}*|страховк\p{L}*|зарплат\p{L}*)${END}`;
const CLUB_PAYS_COSTS = String.raw`(?:tuition(?: fees?)?|costs?|expenses|fees?|everything|all|scolarit[ée]|frais|co[ûu]ts?|d[ée]penses|tout|tous|matr[íi]cula|gastos|tasas?|taxas?|honor[áa]rios|costes?|costos?|todo|despesas|custos?|tudo|kosten|alles|расход\p{L}*|вс[её])${END}`;
const CLUB_PAYS_FOR = String.raw`(?:${CLUB_PAYS_THINGS}|${CLUB_PAYS_COSTS}(?!${CLUB_FEE_AMOUNT}))`;
// Who pays: the club; B90: also a university, school, academy or scholarship ("Scholarship covers tuition fees").
const PAYER = String.raw`(?:club|clube|verein|klub|клуб|universit[ée]|university|universidad|universidade|universit[äa]t|университет\p{L}*|scholarship|bourse|beca|bolsa|stipendium|стипенди\p{L}*|acad[ée]mie|academy|academia|akademie|академи\p{L}*|[ée]cole|school|escuela|escola|schule)`;
// Football positions written in short ("DM", "FB": not "direct message" or Facebook, B90).
const POSITION = String.raw`(?:gk|cb|dc|lb|rb|lwb|rwb|fb|wb|dm|cdm|mdc|cm|mc|am|cam|moc|lm|rm|lw|rw|cf|st|ss|dd|dg|md|mg|ad|ag|bu|mo|dfc|mcd|mco|ld|li|zag|vol|mei|iv|zm|zdm|zom)`;
const POSITION_LINK = String.raw` ?(?:,|\/|or|ou|o|e|y|et|and|und|oder|или) ?(?:en |in |au |as )?`;
// B93: a handle after "FB", "DM" or "line" ("FB: sahel_tel", "by line: sahel77", "FB sahel.tel"): letters with a digit, "_" or
// ".", so the exemptions below never hide it. B95: not an age group ("FB U19") or players' initials and names in a list
// ("Defensive line: A.Diallo, M.Sarr").
const HANDLE_AFTER = String.raw`(?: ?[:=] ?| )@?(?!(?:u|sub|under)[- ]?[0-9]{1,2}(?![a-z0-9_]|\.[a-z0-9])|[a-z]\.[a-z]+(?:,| and| et| y| e| und| и| &| ou| or))[a-z][a-z0-9_.]{0,29}(?:[0-9_]|\.[a-z0-9])`;

// The first character of Chinese advice not to pay ("不要", "别", "切勿", "绝不", "永远不要", "千万不要", "请勿", "无需").
const CHINESE_ADVICE = String.raw`[不别切绝永千请无]`;
// Phrases that NOT_SIGNS takes out unless an amount comes soon after (B227), read at the start of a word (Chinese anywhere:
// NOT_SIGNS): the words, then what may follow them. B90: advice not to pay or send money ("Never send money to an agent",
// "Ne payez jamais pour un essai", "Nunca pague", "Zahlen Sie nie", "Никогда не платите", "不要付钱", "لا تدفع"; B228:
// "Never pay any fees", "不要给任何人转账"), the filing of applications ("Date limite de dépôt des candidatures").
const NOT_BEFORE_AMOUNT: readonly (readonly [string, string])[] = [
  [
    String.raw`(?:never|do not|don['’]t|dont|no need to)(?: ever)? (?:send|pay|transfer|wire|give)`,
    String.raw`(?: (?:any|the|a|an|your))?(?: (?:money|cash|fees?))?${END}`,
  ],
  [
    String.raw`(?:ne|n['’]) ?(?:pay(?:ez|e|er|es)|envoy(?:ez|er)|envoies?|vers(?:ez|e|er|es)|transf[ée]r(?:ez|e|er)|donn(?:ez|e|er|es))(?: (?:jamais|pas|rien|aucun\p{L}*))`,
    String.raw`(?: (?:d['’] ?argent|de l['’] ?argent|de frais|rien))?${END}`,
  ],
  [
    String.raw`(?:ne )?jamais (?:payer|envoyer|verser|donner)`,
    String.raw`(?: (?:d['’] ?argent|de l['’] ?argent))?${END}`,
  ],
  [
    String.raw`(?:nunca|jam[áa]s|jamais)(?: (?:le|les|te|se|lo|lhe|lhes))? (?:pagu(?:e|es|en|em)|pagar|env[íi](?:e|es|en|em|ar)|mand(?:e|es|en|em|ar)|transfier(?:a|as|an)|transfir(?:a|am)|transferir|deposit(?:e|es|en|em|ar))`,
    String.raw`(?: (?:dinero|dinheiro|nada))?${END}`,
  ],
  [
    String.raw`(?:no|n[ãa]o) (?:le |les |te |se |lhe |lhes )?(?:pagu(?:e|es|en|em)|env[íi](?:e|es|en|em)|mand(?:e|es|en|em)|transfier(?:a|as|an)|transfir(?:a|am)|deposit(?:e|es|en|em))`,
    String.raw`(?: (?:dinero|dinheiro|nada))?${END}`,
  ],
  [
    String.raw`(?:zahl(?:en|e)?|bezahl(?:en|e)?|[üu]berweis(?:en|e)|send(?:en|e)|schick(?:en|e))(?: sie| du| ihr)? (?:nie|niemals|nichts|kein(?:en|e)? geld)${END}`,
    "",
  ],
  [
    String.raw`(?:nie|niemals)(?: \p{L}+)? (?:zahlen|bezahlen|[üu]berweisen|senden|schicken)${END}`,
    "",
  ],
  [
    String.raw`(?:никогда )?не (?:плати\p{L}*|оплачива\p{L}*|переводи\p{L}*|отправля\p{L}*|перечисля\p{L}*|давай\p{L}*|сдава\p{L}*)`,
    String.raw`(?: (?:деньги|денег|ничего|никому))?${END}`,
  ],
  [
    String.raw`لا (?:تدفع|تدفعوا|تدفعي|ترسل|ترسلوا|تحول|تحولوا|تبعت)`,
    String.raw`(?: (?:اي|ابدا|اية))?(?: (?:مال|فلوس|اموال|مبلغ|رسوم))?`,
  ],
  [
    String.raw`(?:不要|别|切勿|绝不|永远不要|千万不要|请勿|不必|无需|不用)(?:[向给][^。，,！？!?\n]{1,6})?(?:付钱|付款|交钱|转钱|给钱|转账|汇款|打款|打钱|支付|缴费)`,
    "",
  ],
  [
    String.raw`d[ée]p[ôo]t (?:de la |de |des |du |d['’] ?)?(?:candidatures?|dossiers?|cv|vid[ée]os?|plaintes?)${END}`,
    "",
  ],
  [
    String.raw`(?:date limite|d[ée]lai|cl[ôo]ture|ouverture) (?:de |du |des |d['’] ?)?d[ée]p[ôo]t${END}`,
    "",
  ],
];

// B85: "the club pays the trip" (the club pays, the reader is not asked to) and "Referee signal: offside" are not
// warning signs: these phrases are taken out before the rules run. B91: only when the club pays or covers something
// (travel, accommodation, kit…), also "paid by the club", "lo paga el club"; "le club prend / cobra / берёт 50 000 F"
// and "club fee pay" stay. B90: football positions ("I play in DM", "CB, FB"), "defensive line:", "frais" meaning fresh,
// advice not to pay, salary payments, a scholarship that covers tuition.
const NOT_SIGNS = new RegExp(
  [
    // B93: "to join the club", "pour rejoindre le club", "para entrar al club" are taken out first, so a request to pay that
    // follows ("To join the club pay the fees", "Pour rejoindre le club paye les frais") is not read as "the club pays".
    JOIN_CLUB,
    // B95: bare English "club pay" only before things (travel, hotel, kit, visa…) and without an amount ("Our club pay the
    // travel"; "club pay fees 20000" stays a request).
    String.raw`${PAYER}(?: (?!you|vous|tu|usted|ustedes|voc[êe]|du|sie|ты|вы|where|o[uù]|donde|onde|wo|где|fees?|frais|cuotas?|taxas?|tarifas?|geb[üu]hr|сбор|взнос)[\p{L}-]+)? (?:(?:pays|(?:will|would|shall|can|could|must|should|may|might|does|did) pay|payera|paiera|prend en charge|prendra en charge|covers|pagar[áa]|assume|asume|[üu]bernimmt|erstattet|versera|оплачивает|оплатит|платит|бер[её]т на себя|покрывает)(?:(?:[ '’][\p{L}-]+){0,3}[ '’](?:${CLUB_PAYS_THINGS}|${CLUB_PAYS_COSTS})|(?=[^.!?\n]{0,40}${SALARY}))|(?:(?:to|also|always) pay|paie|paye|paga|pagar|cubre|cobre|zahlt|bezahlt|verse)(?:(?:[ '’][\p{L}-]+){0,3}[ '’]${CLUB_PAYS_FOR}|(?=[^.!?\n]{0,40}${SALARY}))|(?:pay|cover)(?:[ '’][\p{L}-]+){0,3}[ '’]${CLUB_PAYS_THINGS}(?!${CLUB_FEE_AMOUNT}))`,
    // B91: paid by the club ("payé par le club", "lo paga el club", "vom Verein bezahlt", "оплачивается клубом"); B90: with
    // the fees named first ("frais de scolarité couverts par l'université").
    String.raw`(?:frais|fees?|costs?|tuition|matr[íi]cula|gastos|despesas|propinas|mensalidades?|kosten)(?: (?:de |d['’] ?|du |des |of |da |do |das |dos )?[\p{L}'’-]+){0,2} (?:(?:sont|est|seront|sera|is|are|will be|son|ser[áa]n?|s[ãa]o|ser[ãa]o|sind|werden) )?(?:pay[ée]e?s?|pris(?:es?)? en charge|couvert(?:e|s|es)?|rembours[ée]e?s?|financ[ée]e?s?|offert(?:e|s|es)?|paid(?: for)?|covered|funded|reimbursed|sponsored|pagad[oa]s?|cubiert[oa]s?|financiad[oa]s?|costead[oa]s?|pag[oa]s?|cobert[oa]s?|custead[oa]s?|bezahlt|[üu]bernommen|getragen|erstattet|finanziert) (?:par|by|por|pel[oa]|vom|von)(?: (?:le|la|l['’]|the|our|this|el|nuestr[oa]|est[ea]|o|a|der|dem|unser\p{L}*))? ?${PAYER}`,
    String.raw`(?:pay[ée]e?s?|pris(?:es?)? en charge|couvert(?:e|s|es)?|rembours[ée]e?s?|financ[ée]e?s?|offert(?:e|s|es)?) par (?:le |la |notre |ce |cette |sa |l['’] ?)?${PAYER}${END}|(?:paid(?: for)?|covered|funded|reimbursed|sponsored) by (?:the |our |this |a |your )?${PAYER}${END}`,
    String.raw`(?:(?:lo|la|los|las) )?(?:paga|pagan|pagar[áa]|cubre|financia) (?:el|la|nuestro|nuestra|este|esta) ${PAYER}${END}|(?:pagad[oa]s?|cubiert[oa]s?|financiad[oa]s?|costead[oa]s?) por (?:el|la|nuestro|nuestra|este|esta) ${PAYER}${END}`,
    String.raw`(?:pag[oa]s?|pagad[oa]s?|cobert[oa]s?|custead[oa]s?|financiad[oa]s?) pel[oa] ${PAYER}|(?:paga|pagam|pagar[áa]) (?:o|a) ${PAYER}`,
    String.raw`vom (?:verein|klub|club) (?:bezahlt|[üu]bernommen|getragen|erstattet|finanziert)|(?:zahlt|bezahlt|[üu]bernimmt) (?:der|unser) (?:verein|klub|club)`,
    String.raw`(?:оплачива\p{L}*|оплачен\p{L}*|покрыва\p{L}*) клубом|за сч[её]т клуба|(?:оплачивает|оплатит|платит|покрывает) клуб`,
    // B93: not when an amount follows ("加入俱乐部支付500元"); a monthly salary may ("支付每月5000元工资").
    String.raw`(?:俱乐部|球队)(?:将|会|负责)?(?:支付|承担|负担|报销|提供)(?![^。，,！？!?\n月薪资]{0,8}[0-9][0-9,.]* ?(?:元|块|美元|欧元|万)(?!工资|薪))|由(?:俱乐部|球队)(?:支付|承担|负责)`,
    String.raw`(?:ال)?نادي(?: \p{L}+)? (?:يدفع|سيدفع|يتكفل|سيتكفل|يتحمل|سيتحمل)(?: ب?(?:كل|جميع))?(?: ب?(?:ال)?(?:رسوم|مصاريف|تكاليف)(?: (?:ال)?(?:تسجيل|اختبار|تجرب[ةه]|فيزا|تاشير[ةه]|ملف|سفر))?)?|(?:يدفع|سيدفع|يتكفل|سيتكفل|يتحمل|سيتحمل) (?:ال)?نادي(?: ب?(?:كل|جميع))?(?: ب?(?:ال)?(?:رسوم|مصاريف|تكاليف)(?: (?:ال)?(?:تسجيل|اختبار|تجرب[ةه]|فيزا|تاشير[ةه]|ملف|سفر))?)?|علي (?:حساب|نفق[ةه]) (?:ال)?نادي`,
    String.raw`(?:referee|arbitre|[áa]rbitro|schiedsrichter|судь\p{L}*|裁判|الحكم)(?:['’]s)? (?:signal|сигнал)`,
    // B90: positions ("DM or CM", "CB, FB", "je joue en DM"), "defensive line:", "frais" meaning fresh.
    String.raw`${BL}(?:dm|fb)(?=${POSITION_LINK}${POSITION}${ENDL})|${BL}${POSITION}${POSITION_LINK}(?:dm|fb)${ENDL}(?!${HANDLE_AFTER})`,
    String.raw`${B}(?:play\p{L}*|jou(?:e|es|ent|er|ons|ez|ais|ait)|[ée]volu\p{L}*|jueg(?:o|a|as|an)|jugar|jog(?:o|a|as|am|ar)|spiel(?:e|t|en)|игра\p{L}*)(?: [\p{L}'’]+){0,3}?,? (?:dm|fb)${ENDL}(?! (?:me|moi)${ENDL}|${HANDLE_AFTER})`,
    String.raw`${B}(?:defensive|defen[cs]e|back|front|attacking|midfield|high|deep|offside|hold the|first|second|last|touch|goal|halfway|half-way|starting|final|by) line${ENDL}(?!${HANDLE_AFTER}| ?(?:id|app)${ENDL})`,
    String.raw`${B}(?:est|sont|suis|sommes|[êe]tes|es|[êe]tre|reste|restent|rester|fait|semble|semblent|tr[èe]s|bien|assez|trop|plus|toujours|encore|c['’]est) frais${END}(?! (?:de|du|des|d['’]))|${B}frais et (?:dispos?|pr[êe]ts?|repos[ée]s?|en forme|motiv[ée]s?)${END}`,
    // B88: a fee or payment that is denied ("no fee is ever asked", "aucun frais", "keine Gebühr", "不收任何费用"; B95:
    // "0 € Gebühr").
    String.raw`${B}(?:no|aucune?s?|sans|pas de|jamais de|z[ée]ro|never|without|sin|ning[úu]na?|sem|nenhuma?|keine?n?|ohne|без|никаких|0 ?(?:€|euros?|eur|f|f ?cfa|cfa|francs?|\$|dollars?|reais|naira|руб\p{L}*))(?: (?!pa[yig]|zahl|bezahl|оплат|плат)[\p{L}'’-]+){0,2} (?:fees?|frais|payments?|paiements?|cuotas?|pagos?|taxas?|pagamentos?|geb[üu]hr\p{L}*|zahlung\p{L}*|взнос\p{L}*|оплат\p{L}*|плат\p{L}*|сбор\p{L}*|tasas?|honor[áa]rios|comisi[óo]n(?:es)?|comiss(?:[ãa]o|[õo]es)|kosten|комисси\p{L}*)${END}|geb[üu]hrenfrei|(?:不(?:收|需要?|用)(?:取|交|付)?|[无免])(?:任何)?(?:试训|报名|注册|签证|经纪人?|代理|服务|培训|中介|手续)?费用?|(?:بدون|بلا|دون|لا (?:توجد|يوجد|نطلب|يطلب|تطلب|ناخذ|ياخذ|نفرض|يفرض))(?: \p{L}+){0,2} (?:رسوم|دفع|مصاريف|عمول[ةه])`,
    // B234: a contract or visa that is denied ("No contract is guaranteed", "Pas de contrat garanti", "Kein Vertrag ist
    // garantiert", "Ningún contrato está garantizado", "Without a guaranteed visa"): the guarantee rules read up to two
    // words between, and an honest text must not read as a promise.
    String.raw`${B}(?:no|not|never|neither|without|aucune?s?|pas|ni|jamais|sans|non|sin|ning[úu]n[oa]?|nunca|sem|nenhum[oa]?|n[ãa]o|nem|kein\p{L}*|nicht|ohne|nie|niemals|без|нет|никак\p{L}*|ни|не)(?: (?:a|an|the|any|pro|de|du|un|une|le|la|les|el|los|las|um|uma|o|os|as|ein\p{L}*|der|die|das|den|professional|professionnel\p{L}*|profesional\p{L}*|profissional\p{L}*))? (?:(?:contracts?|contrats?|contratos?|signing|fichajes?|visas?|visados?|vistos?|\p{L}*vertr[äa]g\p{L}*|\p{L}*visum|контракт\p{L}*|виз\p{L}*)(?: [\p{L}'’-]+){0,4} (?:guaranteed|garanti(?:e|s|es)?|garantizad[oa]s?|garantid[oa]s?|garantiert\p{L}*|гарантирован\p{L}*)|(?:guaranteed|garantiert\p{L}*|гарантированн\p{L}*)(?: [\p{L}'’-]+)? (?:contracts?|signing|visas?|\p{L}*vertr[äa]g\p{L}*|\p{L}*visum|контракт\p{L}*|виз\p{L}*))${END}`,
    // B234: a guarantee that is refused ("No club can guarantee a visa", "We cannot guarantee you a contract").
    String.raw`${B}(?:no(?: \p{L}+)?|nobody|nothing|never|not|cannot|can ?not|can['’]?t|won['’]?t|will not|doesn['’]?t|does not|don['’]?t|do not|didn['’]?t|did not)(?: (?:can|could|will|would|may|ever|really|truly|actually))* guarantee[ds]?(?: (?:you|your|him|her|them|players?|a|an|the|any))*(?: [\p{L}-]+)? (?:visas?|contracts?|signing)${END}`,
    // B90: advice not to pay and the filing of applications (NOT_BEFORE_AMOUNT); a request to pay elsewhere in the text
    // still counts. B227: not when an amount comes soon after ("Never pay late: 25 000 F before Friday", "Délai de dépôt :
    // 25 000 F" stay requests). The amount is looked for once, before the phrases: PHP's PCRE refuses a compiled pattern
    // over 64 KB, and NOT_SIGNS is close to it (ScamSignalsTest checks it).
    String.raw`(?:${B}(?!${CHINESE_ADVICE})|(?=${CHINESE_ADVICE}))(?!(?:${NOT_BEFORE_AMOUNT.map(([words]) => words).join("|")})${AMOUNT_SOON})(?:${NOT_BEFORE_AMOUNT.map(([words, rest]) => words + rest).join("|")})`,
    // B90: salary payments ("Salary payment every month", "paiement des salaires", "Gehaltszahlung", "يتم الدفع شهريا"), match
    // and win bonuses ("赢球奖金"). B227: not with an amount soon after, unless it is the salary ("Salary payment: 300 000 F
    // per month"; "Salary payment: 20 000 F registration first" stays a request).
    String.raw`(?:${B}(?:salary|salaries|wages?|salaires?|sueldos?|salarios?|sal[áa]rios?)(?: \p{L}+)? (?:payments?|paid|paiements?|pagos?|pagamentos?)|${B}(?:payments?|paiements?|pagos?|pagamentos?) (?:of |du |des |de |del |do |dos |of the |de los |de las )?(?:salary|salaries|wages?|salaires?|sueldos?|salarios?|sal[áa]rios?)|(?:gehalts|lohn)zahlung\p{L}*|الدفع (?:شهري\p{L}*|كل شهر)|دفع (?:ال)?(?:راتب|رواتب))${END}${SALARY_AMOUNT_AHEAD}|(?:赢球|进球|比赛|胜场|出场|保级|夺冠|签字|签约)奖金`,
  ].join("|"),
  "gu",
);

// B235: phrases about the registration taken out before NOT_SIGNS (ScamSignals::registrationNotSigns, same strings): a club
// or federation that pays it, and a denied registration amount. Before, so NOT_SIGNS can't take "paid by the club" out of
// "The 50 000 F registration is paid by the club" and leave the amount with the registration.
const REGISTRATION_NOT_SIGNS = new RegExp(
  [
    // B93: "to join the club" first, as in NOT_SIGNS, so "Pour rejoindre le club paie l'inscription de 25 000 F" stays a
    // request (not "the club pays").
    JOIN_CLUB,
    // B235: a club, school, federation or sponsor that pays or covers the registration, with its amount ("The federation
    // pays the $50 registration for every player", "The club covers the 50 000 F registration", "Le club paie l'inscription
    // de 25 000 F", "Le club, qui paie l'inscription de 25 000 F, …"): up to five words or parts of the amount between.
    String.raw`${REGISTRATION_PAYER}(?: (?!you|vous|tu|du|sie|ты|вы)[\p{L}-]+|, (?:qui|which|who|that|que|der|die|das|который|которая|которое))? (?:pays|paid|covers|covered|paie|paye|payera|paiera|prend en charge|couvre|offre|rembourse|paga|pagar[áa]|cubre|zahlt|bezahlt|[üu]bernimmt|erstattet|оплачивает|оплатит|платит|покрывает)(?: for)?(?:[ '’][\p{L}\p{N}$€£₦₵₽¥'’-]+(?:[.,][0-9]+)*){0,5}?[ '’]${REGISTRATION}(?: fees?)?${END}`,
    // B235: the registration and its amount paid by one of them ("The 50 000 F registration is paid by the club",
    // "Registration 50 000 F, paid by the club", "L'inscription de 25 000 F est offerte par le club", "Die Anmeldung für
    // 50 000 F wird vom Verein bezahlt", "Регистрация за 50 000 F оплачивается клубом").
    String.raw`${B}(?:${CURRENCY_AMOUNT} (?:d['’] ?|de (?:l['’] ?)?)?)?${REGISTRATION}(?: fees?)?(?: (?:of |for |de |à |für |von |за )?${CURRENCY_AMOUNT})?,? (?:(?:(?:is|are|will be|gets|est|sera|sont|es|ser[áa]|est[áa]|é|ist|wird) )?(?:(?:fully|entirely|always|also|enti[èe]rement|toujours|aussi|totalmente|siempre|sempre|komplett|immer) )?(?:paid|covered|offered|funded|sponsored|refunded|reimbursed|pay[ée]e?s?|offert(?:e|s|es)?|pris(?:es?)? en charge|couvert(?:e|s|es)?|rembours[ée]e?s?|financ[ée]e?s?|pagad[oa]s?|cubiert[oa]s?|ofrecid[oa]s?|financiad[oa]s?|pag[oa]s?|cobert[oa]s?|oferecid[oa]s?|bezahlt|[üu]bernommen|erstattet|finanziert)(?: for)? (?:by|par|por|pel[oa]|von|vom)(?: (?:the|our|this|your|a|le|la|l['’]|notre|votre|ce|cette|sa|el|nuestr[oa]|est[ea]|o|der|dem|unser\p{L}*))? ?${REGISTRATION_PAYER}|(?:wird|werden|ist) (?:vom|von der|von dem|von unserem) ${REGISTRATION_PAYER} (?:bezahlt|[üu]bernommen|erstattet|finanziert)|(?:оплачива\p{L}*|оплачен\p{L}*|покрыва\p{L}*) ${REGISTRATION_PAYER})${END}`,
    // Offer checker follow-ups (2026-12-29, manual): visa costs named first and paid by the club ("Die Kosten für das Visum
    // übernimmt der Verein", "…werden vom Verein bezahlt", "Стоимость визы оплачивает клуб", "…оплачивается клубом", "…за счёт
    // клуба"), taken out with the payer: NOT_SIGNS would take out only "übernimmt der Verein" and leave the costs, which
    // count on their own (MONEY_MORE_AT_WORD).
    String.raw`${B}(?:kosten (?:f[üu]r|des|der) (?:das |die |den )?(?:visum|visa|visums)|(?:visa|visum)s?kosten|стоимост\p{L}* (?:оформлени\p{L}* )?виз(?:а|ы|е|у)?)(?: [\p{L}-]+){0,4}? (?:(?:[üu]bernimmt|[üu]bernehmen|zahlt|bezahlt|tr[äa]gt|erstattet|finanziert) (?:der|die|das|unser\p{L}*) ${REGISTRATION_PAYER}|(?:wird|werden|ist|sind) (?:vom|von der|von dem|von unserem) ${REGISTRATION_PAYER} (?:bezahlt|[üu]bernommen|getragen|erstattet|finanziert)|(?:оплачивает|оплатит|платит|покрывает|компенсирует|бер[её]т на себя) ${REGISTRATION_PAYER}|(?:оплачива\p{L}*|оплачен\p{L}*|покрыва\p{L}*|компенсиру\p{L}*) ${REGISTRATION_PAYER}|за сч[её]т ${REGISTRATION_PAYER})${END}`,
    // B272: a contract, signing or visa that is denied in Spanish, Portuguese or Arabic ("No hay contrato garantizado", "Não há
    // contrato garantido", "لا يوجد عقد مضمون"), taken out as the French and English denials are in NOT_SIGNS.
    String.raw`${B}(?:no|n[ãa]o) (?:hay|h[áa]|existe|existen|tenemos|temos)(?: (?:ning[úu]n|nenhum|un|una|um|uma))? (?:contratos?|fichajes?|visados?|vistos?|visas?|firmas?|assinaturas?)(?: [\p{L}'’-]+){0,3}? (?:garantizad[oa]s?|garantid[oa]s?|asegurad[oa]s?|assegurad[oa]s?)${END}|${B}(?:لا يوجد|لا توجد|ليس هناك|بدون|دون|بلا|لا|ليس|عدم وجود)(?: اي)? (?:عقد|توقيع|تاشير[ةه]|فيزا)(?: \p{L}+)? مضمون\p{L}*`,
    // B235: a condition is a request, not a denial ("You can't play if you don't pay the 50 000 F registration", "Players
    // who don't pay…", "Si tu ne paies pas les 50 000 F d'inscription…", "Если не заплатишь…"): "if / who … don't" before a
    // verb of paying, with a registration in the next 60 characters, is taken out first (the verb stays; in French up to
    // "pas"), so the denial below can't take the amount out with it. Other conditions are left as they were ("If you don't
    // pay 50 000 F" is still a request, "If you don't pay attention" still clean). Not with a verb of asking ("Un club qui
    // ne demande jamais 50 000 F d'inscription" is a denial).
    String.raw`${B}(?:if|si|wenn|falls|если|who|qui|quien(?:es)?|quem|wer|кто|котор\p{L}*)(?: [\p{L}'’-]+){0,3}? (?:(?:don['’]?t|do not|doesn['’]?t|does not|didn['’]?t|did not|won['’]?t|will not|can['’]?t|cannot|never|no|n[ãa]o|не)(?=(?: \p{L}+)? (?:pa(?:y|ys|id)|send\p{L}*|sent|giv\p{L}*|transfer\p{L}*|wire|bring|pagu?\p{L}*|env[íi]\p{L}*|mand\p{L}*|plat\p{L}*|заплат\p{L}*|оплат\p{L}*|отправ\p{L}*|перевед\p{L}*|перевод\p{L}*)${END}[^.!?\n]{0,60}?${REGISTRATION})|(?:ne|n['’]) ?(?:pa[iy]\p{L}*|envo\p{L}*|vers\p{L}*|donn\p{L}*|appor\p{L}*|r[èe]gl\p{L}*) (?:pas|jamais)${END}(?=[^.!?\n]{0,60}?${REGISTRATION}))`,
    // B235: a registration amount that is denied ("We never ask for a 50 000 F registration", "Nobody may ask you for a $50
    // registration", "No 50 000 F registration, ever", "On ne demande jamais 50 000 F d'inscription", "Ne paie jamais une
    // inscription de 50 000 F"): only words about asking or paying between, so "Don't forget the 50 000 F registration"
    // stays a request, and not before another "no" ("No 50 000 F registration, no selection").
    String.raw`${B}(?:never|nobody|no ?one|no|don['’]?t|do not|doesn['’]?t|does not|won['’]?t|will not|cannot|can['’]?t|may not|must not|jamais|aucune?|pas|sans|nunca|ning[úu]n[oa]?|sin|sem|nenhum[oa]?|nie|niemals|kein\p{L}*|ohne|никогда|без)(?: (?:ever|may|can|will|would|should|must|ask\p{L}*|charg\p{L}*|requir\p{L}*|demand\p{L}*|pay|paid|send|need\p{L}*|request\p{L}*|you|any(?:one|body)?|players?|for|to|a|an|the|us|we|de|d['’]|les?|la|une?|à|payer|verser|pedimos|cobramos|pagar|pagu\p{L}*|pedir|cobrar|el|una|um|uma|eine?n?|für|zahlen|verlangen|не|плат\p{L}*|оплат\p{L}*|за))*(?: | d['’] ?)(?:(?:[$€£₦₵₽¥] ?)?[0-9][0-9 .,]*(?:[$€£₦₵₽¥]|k|f ?cfa|cfa|f|francs?|euros?|dollars?|naira|cedis?)? (?:d['’] ?|de (?:l['’] ?)?)?${REGISTRATION}(?: fees?)?|${REGISTRATION}(?: fees?)?(?: (?:of|for|pour|de|à|a|für|von|über|за|в))? (?:[$€£₦₵₽¥] ?)?[0-9][0-9 .,]*(?:[$€£₦₵₽¥]|k|f ?cfa|cfa|f|francs?|euros?|dollars?|naira|cedis?)?)${END}(?![0-9 .,]*(?:[$€£₦₵₽¥]|k|f ?cfa|cfa|f|francs?|euros?|dollars?|naira|cedis?)?[ ,;.]*(?:no|pas|sin|sem|kein\p{L}*|без|nein|non|ni|nor)(?![\p{L}]))`,
  ].join("|"),
  "gu",
);

// "Contactfoot passport" is the site's player profile, not an identity document.
// The page is called "My passport" in every language: its name is not a request for an identity document either.
const SITE_NAMES =
  /contactfoot[ -]?(?:passport|passeport|pasaporte|passaporte|pass)|(?:passport|passeport|pasaporte|passaporte|паспорт) contactfoot|(?:my|mon|mi|meu|mein|мой) (?:passport|passeport|pasaporte|passaporte|pass|паспорт)|我的护照|جوازي الرياضي/gu;

/** The top-level alternatives of a pattern ("a|(?:b|c)d" → "a", "(?:b|c)d"). */
function topLevel(source: string): string[] {
  const parts: string[] = [];
  let depth = 0;
  let inClass = false;
  let start = 0;
  for (let i = 0; i < source.length; i++) {
    const c = source[i];
    if (c === "\\") i++;
    else if (inClass) inClass = c !== "]";
    else if (c === "[") inClass = true;
    else if (c === "(") depth++;
    else if (c === ")") depth--;
    else if (c === "|" && depth === 0) {
      parts.push(source.slice(start, i));
      start = i + 1;
    }
  }
  parts.push(source.slice(start));
  return parts;
}

/**
 * The plain words every match of a pattern starts with ("(?:pay|send(?:ing)?|[üu]berweis\p{L}*) …" → pay, send,
 * [üu]berweis; "fees? …" → fee), or null when a match can start otherwise (with another character class, an escape, a
 * repeated or optional letter or group).
 */
function startWords(source: string): string[] | null {
  if (source.startsWith("(?:")) {
    let depth = 0;
    let inClass = false;
    let end = -1;
    for (let i = 0; i < source.length && end < 0; i++) {
      const c = source[i];
      if (c === "\\") i++;
      else if (inClass) inClass = c !== "]";
      else if (c === "[") inClass = true;
      else if (c === "(") depth++;
      else if (c === ")" && --depth === 0) end = i;
    }
    if (end < 0 || /^[?*+{]/u.test(source.slice(end + 1))) return null;
    const words = topLevel(source.slice(3, end)).map(startWords);
    return words.every((w) => w !== null) ? words.flat() : null;
  }
  // Letters, digits and spaces, and classes of letters ("[ée]"); not the last one if it is repeated or optional.
  const tokens = source.match(/^(?:[\p{L}\p{N} ]|\[[\p{L}]+\])*/u)?.[0] ?? "";
  const last = /(?:[\p{L}\p{N} ]|\[[\p{L}]+\])$/u.exec(tokens)?.[0] ?? "";
  const start = /^[?*+{]/u.test(source.slice(tokens.length))
    ? tokens.slice(0, tokens.length - last.length)
    : tokens;
  return start.trim() === "" ? null : [start];
}

/**
 * The top-level alternatives of a pattern as separate tests, only to test whether a text matches (one of them matches
 * exactly when the whole pattern does). B92: the browser tries every alternative of one long pattern at every
 * character, but finds each short one quickly: 4-7 times faster on long texts.
 * B230: an alternative that starts with the start of a word (B, BL) is tried at every character too, slowly in other
 * alphabets. It is tested only when one of the words it starts with is in the text, and an amount in words only when a
 * currency in words is (WORDS_CURRENCY): the same result, 2 times faster on long Russian or Arabic texts. These quick
 * tests are plain words, so they read any text in linear time (B92); an alternative that starts otherwise ("[0-9]{3,}",
 * "w+") is tested as it is.
 */
type Part = { readonly source: string; test(text: string): boolean };
function gated(part: string, needs: string): Part {
  const pattern = new RegExp(part, "u");
  const first = new RegExp(needs, "u");
  return {
    source: pattern.source,
    test: (text) => first.test(text) && pattern.test(text),
  };
}
function alternatives(source: string): Part[] {
  return topLevel(source).map((part) => {
    if (part.startsWith(WORDS_AMOUNT)) return gated(part, WORDS_CURRENCY);
    const wordStart = [B, BL].find((start) => part.startsWith(start));
    const words = wordStart ? startWords(part.slice(wordStart.length)) : null;
    return words ? gated(part, words.join("|")) : new RegExp(part, "u");
  });
}
type Test = { test(text: string): boolean };
const found = (parts: readonly Test[], text: string): boolean =>
  parts.some((part) => part.test(text));
// B230: the two lookaheads of MONEY_ANYWHERE are read one entry at a time too (same result, 2-7 times faster on long texts
// in other alphabets).
const AMOUNT_PARTS = MONEY_AMOUNT.flatMap((entry) => alternatives(entry));
const REQUEST_PARTS = MONEY_REQUEST.flatMap((entry) => alternatives(entry));
const ANYWHERE_SOURCE = new RegExp(MONEY_ANYWHERE, "u").source;
const RULE_PARTS: readonly (readonly Test[])[] = OFFER_CHECK_RULES.map((rule) =>
  alternatives(rule.pattern.source).map((part) =>
    part.source === ANYWHERE_SOURCE
      ? {
          test: (text: string) =>
            found(AMOUNT_PARTS, text) && found(REQUEST_PARTS, text),
        }
      : part,
  ),
);

function rulesFound(normalized: string, words: string): OfferCheckResult {
  const flags: OfferCheckFlag[] = [];
  let score = 0;
  const plain = withoutAccents(words);
  OFFER_CHECK_RULES.forEach((rule, i) => {
    const parts = RULE_PARTS[i];
    if (
      found(parts, normalized) ||
      (words !== normalized && found(parts, words)) ||
      (rule.flag === "private_contact" &&
        (misspeltApp(words) ||
          (plain !== words && (found(parts, plain) || misspeltApp(plain)))))
    ) {
      flags.push(rule.flag);
      score += rule.weight;
    }
  });
  score = Math.min(100, score);
  return { score, level: offerCheckLevel(score), flags };
}

/**
 * B92: the part of a text the rules read. Texts in the apps have at most 5,000 characters (Messages 2,000, Community
 * 1,000, checker panels 5,000); a longer text is read as its first and last 5,000 characters (counted in Unicode code
 * points, as in the PHP copy), so a pasted book cannot freeze the page. Every rule takes linear time.
 */
export const MAX_CHECKED = 10_000;
function scanned(text: string): string {
  if (text.length <= MAX_CHECKED) return text;
  const chars = Array.from(text);
  return chars.length <= MAX_CHECKED
    ? text
    : `${chars.slice(0, MAX_CHECKED / 2).join("")}\n${chars.slice(-MAX_CHECKED / 2).join("")}`;
}

/**
 * The text without the phrases of a pattern (one space for each run of spaces left, as in normalizeText).
 * B230: the whole alternation is slow in V8 on long texts (each phrase alone is fast), so only the phrases found somewhere
 * in the text are joined, in the same order: a phrase found nowhere cannot match anywhere, so the text left is the same.
 */
const PHRASES_JOINED = new Map<string, RegExp>();
function withoutPhrases(
  text: string,
  parts: readonly Part[],
  name: string,
): string {
  const found = parts.flatMap((part, i) => (part.test(text) ? [i] : []));
  if (found.length === 0) return text.replace(/ {2,}/gu, " ");
  const key = `${name}:${found.join(",")}`;
  let joined = PHRASES_JOINED.get(key);
  if (!joined) {
    joined = new RegExp(found.map((i) => parts[i].source).join("|"), "gu");
    if (PHRASES_JOINED.size >= 100) PHRASES_JOINED.clear();
    PHRASES_JOINED.set(key, joined);
  }
  return text.replace(joined, " ").replace(/ {2,}/gu, " ");
}
const REGISTRATION_NOT_SIGN_PARTS = alternatives(REGISTRATION_NOT_SIGNS.source);
const NOT_SIGN_PARTS = alternatives(NOT_SIGNS.source);
/** The normalised text without the REGISTRATION_NOT_SIGNS phrases (B235), then without the NOT_SIGNS ones. */
function withoutNotSigns(normalized: string): string {
  return withoutPhrases(
    withoutPhrases(normalized, REGISTRATION_NOT_SIGN_PARTS, "registration"),
    NOT_SIGN_PARTS,
    "not signs",
  );
}

/** Looks for scam warning signs in an offer text. */
export function checkOffer(text: string): OfferCheckResult {
  const normalized = withoutNotSigns(normalizeText(scanned(text)));
  return rulesFound(normalized, wordForm(normalized));
}

// ---- Contact details and links (My space › Messages, Contactfoot Protect) --------------------------------
// Rule-based, like the checker above: nothing is hidden, the reader is warned.

const LINK_OR_EMAIL = alternatives(
  [
    // A link or an email address ("hxxp://", "https:// sahel", "www sahel com")
    String.raw`(?:h[tx]{2}ps? ?: ?\/\/|${B}www ?[. ] ?)[^\s]+|h[tx]{2}ps? ?: ?\/\/ [\p{L}\p{N}_-]+(?:[\/:]|\.[\p{L}\p{N}]|(?![\s\S]))`,
    // (one letter before "@" is enough to find an address: "[…]+" here re-read a long word from each letter, B92)
    String.raw`[\p{L}\p{N}._+-] ?@ ?[\p{L}\p{N}-]+ ?\. ?[\p{L}]{2,}`,
    // A bare domain ("sahel.com", "x.co", "sahel . com"), wa.me / t.me links
    String.raw`[\p{L}\p{N}_-]\.(?:${TLD})(?![\p{L}\p{N}_-])`,
    String.raw`[\p{L}\p{N}_-] ?\. ?(?:com|org)(?![\p{L}\p{N}_-])|[\p{L}\p{N}_-],(?:com|net|org)(?![\p{L}\p{N}_-])`,
    // B89: a middle dot or bullet as the dot ("sahel·com"; not French "spécialisé·es"), spaces around the dot before a
    // country ending that is not also a common word ("sahel . sn"; not "Merci . Me voici"), link shorteners written with a
    // space ("bit ly/sahel")
    String.raw`[\p{L}\p{N}_-] ?[·•] ?(?:com|net|org)(?![\p{L}\p{N}_-])|[\p{L}\p{N}_-][·•](?!(?:es|ne)(?![\p{L}\p{N}_-]))(?:${TLD})(?![\p{L}\p{N}_-])`,
    String.raw`\p{L} ?\. ?(?:net|biz|io|xyz|sn|ci|cm|ng|gh|ml|bf|tg|bj|cd|cg|gn|ug|tz|rw|ke|za|tn|dz|eg|ao|mz|fr|ru|cn|uk|br|ch|nl)(?![\p{L}\p{N}_-])`,
    String.raw`${B}(?:bit|cutt|ow|tiny|rebrand|shorturl) ?[ .,] ?ly ?\/|${B}goo ?[ .,] ?gl ?\/|${B}is ?[ .,] ?gd ?\/`,
    // Any ending followed by a path ("linktr.ee/sahel", "sahel.club/apply")
    String.raw`[\p{L}\p{N}_-]\.[a-z]{2,10}\/[\p{L}\p{N}]`,
    String.raw`${B}(?:wa ?\. ?me|(?:t|m|ig|fb)\.me|wa\.link|me ?\. ?wa)(?![\p{L}\p{N}])|${B}(?:t|ig|fb) ?\. ?me ?\/`,
    // A social media handle: "@sahel", "insta: sahel", "Snap: sahel_tel"; B89: "my @ is sahel_tel"; B229: the short Russian
    // names ("Мой тг: sahel_tel", "вк: sahel"), in their own part (B230: Cyrillic in the first list was slow on Russian texts)
    String.raw`(?:^|[^\p{L}\p{N}_.@-])@[\p{L}_][\p{L}\p{N}_.]{1,29}`,
    String.raw`${B}(?:my|mon|ma|mi|meu|mein|мой) @ ?(?:(?:is|est|c['’]est|es|é|ist|это) |: ?)[\p{L}\p{N}_][\p{L}\p{N}_.]{1,29}`,
    String.raw`${B}(?:insta(?:gram)?|ig|snap(?:chat)?|tik ?tok|fb|facebook|telegram|tg|twitter|vk|skype|line|kakao(?:talk)?) ?[:=] ?@?[\p{L}\p{N}_][\p{L}\p{N}_.]{1,29}|${B}(?:тг|телег\p{L}*|инст\p{L}*|вк|фб|снап\p{L}*|тик-?ток) ?[:=] ?@?[\p{L}\p{N}_][\p{L}\p{N}_.]{1,29}`,
    // Without ":" when the name has "_", "." or a digit (B84): "insta sahel_tel", "fb sahel.tel", "my snap is sahel_tel";
    // B89: after a dash or an emoji ("IG — sahel_tel", "Snap 👻 sahel_tel")
    String.raw`${BL}(?:insta(?:gram)?|ig|snap(?:chat)?|tik ?tok|fb|facebook|telegram|tg|twitter|vk|skype|kakao(?:talk)?)(?: (?:is|est|es|é|ist|id))?(?: ?[-–—\p{So}]+ ?| )@?[a-z_][a-z0-9_]*(?:[_0-9]|\.[a-z0-9])`,
    // B89: a handle after "DM:" or "find me:" ("DM: sahel_tel", "Búscame: sahel_tel"; not "DM U17")
    String.raw`${BL}(?:dm|pm|mp|md|pn|inbox|b[úu]scame|encu[ée]ntrame|find me|search me|cherche-moi|trouve-moi|retrouve-moi|me procura|procura-me|such mich|finde mich|найди меня|ищи меня)${HANDLE_AFTER}`,
  ].join("|"),
);
// A phone number: at least 8 digits, with spaces, dots, dashes, brackets, slashes, underscores, commas, colons (B89) or
// line breaks between them (B84). Read on numericForm, so numbers written in words or Chinese numerals, other dashes,
// bullets and commas count too. One character class, not a group: PHP's PCRE ran out of stack on 10,000 digits (B92).
const PHONE = /\+?[0-9][0-9 ().\/_,:\r\n-]{6,}[0-9]/gu;
// Times and durations ("18:00", "90:00") are not part of a phone number; "77:12:34:56" stays one (B89).
const TIMES = /(^|[^0-9:])[0-9]{1,3}:[0-5][0-9](?![0-9]|:[0-9])/gu;
// Dates (2027-01-15, 15.01.2027, 15/01/2027, 15 01 2027) and seasons (2024-2025, 2024/25) are not phone numbers.
const DATES =
  /(^|[^0-9.+-])(?:[0-9]{4}[-./][0-9]{1,2}[-./][0-9]{1,2}|[0-9]{1,2}[-./][0-9]{1,2}[-./][0-9]{4}|(?:19|20)[0-9]{2} ?[-/–] ?(?:(?:19|20)[0-9]{2}|[0-9]{2}))(?![0-9.-]?[0-9])/gu;
const SPACED_DATES =
  /(^|[^0-9.+ -]|[^0-9.+-] )(?:0?[1-9]|[12][0-9]|3[01]) (?:0?[1-9]|1[0-2]) (?:19|20)[0-9]{2}(?![ .-]?[0-9])/gu;
// Lists of years ("2003 2004 2005"), of scores ("2-1 3-0 1-1", "2:1, 3:0") and of days ("15.01, 22.01, 29.01" or
// "15/01 22/01", B90) are not phone numbers either.
const YEARS = /^(?:19|20)[0-9]{2}(?:[ .,\/\r\n-]+(?:19|20)[0-9]{2})+$/u;
const SCORES = /^1?[0-9] ?[-:] ?1?[0-9](?:[ ,]+1?[0-9] ?[-:] ?1?[0-9])+$/u;
const DAY = String.raw`(?:0?[1-9]|[12][0-9]|3[01])[.\/-](?:0?[1-9]|1[0-2])`;
const DAYS = new RegExp(String.raw`^${DAY}(?:[ ,]+${DAY})+$`, "u");

/** B90: a list of team formations ("4-2-3-1 / 4-3-3 / 3-5-2"): groups of 3-5 digits from 1 to 6 that add up to 10. */
function isFormationList(run: string): boolean {
  const items = run.split(/[ ,\/.]+/u).filter((item) => item !== "");
  return (
    items.length >= 2 &&
    items.every(
      (item) =>
        /^[1-6](?:-[1-6]){2,4}$/u.test(item) &&
        item.split("-").reduce((sum, digit) => sum + Number(digit), 0) === 10,
    )
  );
}

// B85: lists of small numbers are not phone numbers either ("Goals: 12 15 9 21 7 3", "Shirt numbers 7 9 10 11 14 17
// 19 21", B90: "Tailles : 36/38/40/42"): groups of 1-2 digits between spaces, commas or slashes, right after or before a
// word about matches, goals, seasons, shirts or sizes (B90: also boots, "boots 40 41 42 43 44 45"), or mixing 1- and
// 2-digit groups (6 or more, never three 1-digit groups in a row: a number written digit by digit, "7 7 1 2 3 4 5 6 7",
// stays a phone number).
const STATS = String.raw`goals?|buts?|matchs?|matches|games?|apps|appearances|assists?|stats?|statisti\p{L}*|seasons?|saisons?|shirts?|jerseys?|maillots?|dorsal\p{L}*|camis\p{L}*|goles|partidos|temporadas?|gols|jogos|partidas|tore|spiele|trikot\p{L}*|голы|голов|матч\p{L}*|игр\p{L}*|сезон\p{L}*|اهداف|الاهداف|مباريات|المباريات|موسم|المواسم|قميص|points|pts|minutes|tailles?|sizes?|tallas?|tamanhos?|gr[öo](?:ß|ss)en?|pointures?|размер\p{L}*|مقاس\p{L}*|boots?|chaussures?|crampons?|botas|chuteiras?|schuhe|бутс\p{L}*|احذي[ةه]`;
const STATS_BEFORE = new RegExp(
  String.raw`(?:(?:^|[^\p{L}\p{N}])(?:${STATS})|进球|比赛|赛季|球衣|出场|尺码|球鞋)(?:[ :,.-]+\p{L}+){0,2}[ :,.-]*(?![\s\S])`,
  "u",
);
const STATS_AFTER = new RegExp(
  String.raw`^[ :,.-]*(?:(?:${STATS})(?![\p{L}])|进球|比赛|赛季|球衣|出场)`,
  "u",
);
// "Numéro : 77 12 3 45 67 89": after a word about phones the run stays a phone number.
// B93: a phone word right before ("Appelle-moi :", "Call me on", "Tel") also wins over days, scores, sizes and times.
// B89: also "mon num", and "is" / "c'est" before the number ("Mon num c 77 123 puis 45 67"). Not "Joueurs appelés"
// (the players called up). B236: also "Appelle le", "Tél", "Llámame al", "Teléfono", "Liga para" (not "Liga" alone, the
// league), "Ruf mich an", "Звони", "Позвони", "Тел", "اتصل بي", "رقمي", "Text me", "SMS", "微信".
const PHONE_WORD_RIGHT_BEFORE = new RegExp(
  String.raw`(?:(?:^|[^\p{L}])(?:num[ée]ro|(?:mon|ma|my|ton|son|votre|notre|le|mi|meu|mein) num|n[úu]mero|numbers?|nummer|n[°º]|t[ée]l|t[ée]l[ée]phone|tel[ée]fon[eo]?|phone|call|appel(?:le[sz]?|er|ez)?|contact\p{L}*|ll[áa]ma(?:me|nos|r)?|lig(?:a|ue)(?:-me| para| pra)|ruf(?:e|t|en(?: sie)?)?(?: mich| uns)? an|anrufen|text (?:me|us)|sms|(?:по)?звон\p{L}*|тел|номер|телефон|رقم(?:ي|نا)?|هاتف(?:ي|نا)?|اتصل(?:وا|ي)?|whatsapp|wa)(?:[ -](?:me|moi|nous|us|mich|мне|بي|بنا))?(?: (?:on|at|au|sur|al|a|le|la|el|no|para|unter|по))?(?: (?:is|est|c['’]est|c|es|é|ist|это))?|电话|手机|微信|短信)[ :.,-]*(?![\s\S])`,
  "u",
);
const PHONE_BEFORE = new RegExp(
  String.raw`(?:num[ée]ro|n[úu]mero|numbers?|nummer|n[°º]|tel|t[ée]l[ée]phone|telefone?|phone|call|appel(?:le[sz]?|er|ez)?(?![\p{L}])|contact\p{L}*|номер|телефон|电话|手机|رقم|هاتف|whatsapp|wa)[^0-9]{0,12}(?![\s\S])`,
  "u",
);
// B95: a run made only of times ("Call me 18:00-20:00", "9:00-12:00 / 14:00-17:00") is not a phone number, even right
// after a phone word ("Call 77-123-45:56" still is).
const ONLY_TIMES =
  /^[0-2]?[0-9]:[0-5][0-9](?: ?[-\/,] ?[0-2]?[0-9]:[0-5][0-9])+$/u;
// B89: a word between two parts of a number right after a phone word ("Appelle-moi au 77 123 puis 45 67").
const NUMBER_JOINED =
  /([0-9])(?: (?:puis|then|and|et|y|e|und|dann|и|потом|ثم|و) | ?(?:然后|再) ?)(?=[0-9])/gu;
// B229: letters written for digits in a number right after a phone word ("Call 77 l23 4S 67"): a group of 2 to 15
// digits and look-alike letters (o, i, l, z, e, a, s, t, b, g, q) is read as digits. Only for the phone-word test (8 digits
// or more right after the word), so "1st" or "3e" elsewhere are not numbers. B236: at most two letters for one digit
// ("lZ3", "l2E"; "tel1" stays a word), the Cyrillic and Greek look-alikes of CONFUSABLES ("4Ѕ"), "!" for 1 before a digit
// ("!23") and "$" for S after one character ("4$"; "$50" and "1 000$" are prices). B235: a decade ("10s", "1990s") stays a
// word; B236: so does a list of ordinals ("Llama: 1a, 2a, 3a y 4a", "2e, 3e et 4e"), matched first as a whole (group 2,
// kept as it is).
const LOOKALIKE_GROUP =
  /(^|[^\p{L}\p{N}])(?:([0-9]{1,2}[aoe](?:(?:,? (?:y|and|et|e|und|и|or|ou|o) |, ?)[0-9]{1,2}[aoe])+)(?![\p{L}\p{N}])|(?=[0-9oilzeastbgqаеёотіїѕԛӏьαβειοτıɑɡɩℓ!$]{2,15}(?![\p{L}\p{N}]))(?=[0-9]*[oilzeastbgqаеёотіїѕԛӏьαβειοτıɑɡɩℓ!$])([oilzeastbgqаеёотіїѕԛӏьαβειοτıɑɡɩℓ!$]*[0-9][0-9oilzeastbgqаеёотіїѕԛӏьαβειοτıɑɡɩℓ!$]*))/gu;
const LOOKALIKE_DIGITS: Readonly<Record<string, string>> = {
  o: "0",
  i: "1",
  l: "1",
  z: "2",
  e: "3",
  a: "4",
  s: "5",
  t: "7",
  b: "8",
  g: "9",
  q: "9",
  "!": "1",
  $: "5",
};
const DECADE = /^(?:[1-9]0|1[0-9]{2}0|20[0-9]0)s$/u;
// B236: one look-alike letter alone between two digits ("Call 7 7 l 2 3 4 S 6 7"); not "a", "e", "o", one-letter words
// between numbers in other languages.
const LONE_LOOKALIKE = /([0-9][ .-])([ilzstbgq])(?=[ .-][0-9])/gu;
// A group keeps its letters when it has none, more than two letters for one digit, a "$" first or after two characters or
// more (a price), or is a decade; a list of ordinals stays as it is. A "!" at the end of a group is punctuation.
const lookalikeDigits = (numeric: string): string =>
  numeric
    .replace(
      LOOKALIKE_GROUP,
      (
        all: string,
        before: string,
        ordinals: string | undefined,
        found: string | undefined,
      ) => {
        if (ordinals !== undefined || found === undefined) return all;
        const group = found.replace(/!+$/u, "");
        const chars = Array.from(group);
        const letters = chars.filter((c) => !/^[0-9]$/u.test(c)).length;
        return letters === 0 ||
          letters * 3 > chars.length * 2 ||
          chars[0] === "$" ||
          (chars[chars.length - 1] === "$" && chars.length > 2) ||
          DECADE.test(group)
          ? all
          : before +
              chars
                .map((c) => LOOKALIKE_DIGITS[CONFUSABLES[c] ?? c] ?? c)
                .join("") +
              found.slice(group.length);
      },
    )
    .replace(
      LONE_LOOKALIKE,
      (all: string, before: string, letter: string) =>
        before + (LOOKALIKE_DIGITS[letter] ?? letter),
    );
// B90: a licence number that starts with a year ("FIFA licence number 202312345", "Licence n° 202307-5869") is not a
// phone number: one block of digits, at most one separator ("Licence 2026 77 123 45 67" stays a phone number). B228: also
// ten digits not starting with 0 ("Licence FFF n° 2512345678"), and any short name of a federation after the word, but not a
// phone word ("Licence call 8031234567" stays a phone number).
const LICENCE_BEFORE = new RegExp(
  String.raw`(?:licen[cs]e|licencia|licen[çc]a|lizenz|лицензи\p{L}*)(?: (?!(?:call|tel|phone|appel\p{L}*|contact\p{L}*|whatsapp|wa)(?![\p{L}]))[a-z]{2,8})?(?: (?:number|num[ée]ro|n[úu]mero|nummer|номер|no|nr|n[°º]|#))?[ :.,#-]*(?![\s\S])`,
  "u",
);
const isLicenceNumber = (run: string, before: string): boolean =>
  /^(?:(?:19|20)[0-9]{2}[0-9]*(?:[ .\/-][0-9]+)?|[1-9][0-9]{9})$/u.test(run) &&
  LICENCE_BEFORE.test(before);

function isNumberList(run: string, before: string, after: string): boolean {
  if (!/^[0-9]{1,2}(?:(?: ?[,/] ?| )[0-9]{1,2})+$/u.test(run)) return false;
  // B93: pairs starting with 0 ("Tailles : 07 71 23 45 67") are a phone number written in pairs, not sizes or shirts.
  if (/^0[1-9](?:[ ,/]+[0-9]{2}){3,}$/u.test(run)) return false;
  if (STATS_BEFORE.test(before) || STATS_AFTER.test(after)) return true;
  if (PHONE_BEFORE.test(before)) return false;
  const sizes = run
    .split(/[ ,/]+/u)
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
  "u",
);
const CURRENCY_BEFORE = new RegExp(
  String.raw`(?:^|[^\p{L}\p{N}])${CURRENCY} ?$`,
  "u",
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
  if (
    found(LINK_OR_EMAIL, normalized) ||
    (words !== normalized && found(LINK_OR_EMAIL, words))
  )
    return true;
  const numeric = numericForm(normalized);
  const clean = numeric
    .replace(DATES, "$1 ")
    .replace(SPACED_DATES, "$1 ")
    .replace(TIMES, "$1 ");
  // B93: right after a phone word, 8 digits or more are a phone number even if they read as days, scores, sizes or a time
  // ("Appelle-moi : 07.12, 23.04, 05.06", "Call 0-7 7-1 2-3 4-5 6-7", "Call 77-123-45:56"); not years, formations, amounts or
  // lists after a word about goals, shirts or sizes ("Shirt numbers 7 9 10 11 14 17 19 21"). B89: also when a word splits
  // the number ("77 123 puis 45 67"); B95: not a run of times ("Call me 18:00-20:00"); B229: letters for digits ("Call 77
  // l23 4S 67").
  const joined = lookalikeDigits(numeric).replace(NUMBER_JOINED, "$1 ");
  const afterPhoneWord = [...joined.matchAll(PHONE)].some((m) => {
    const run = m[0];
    const start = m.index ?? 0;
    const end = start + run.length;
    const before = joined.slice(Math.max(0, start - 30), start);
    return (
      run.replace(/[^0-9]/gu, "").length >= 8 &&
      PHONE_WORD_RIGHT_BEFORE.test(before) &&
      !STATS_BEFORE.test(before) &&
      !YEARS.test(run) &&
      !ONLY_TIMES.test(run) &&
      !isFormationList(run) &&
      !isLicenceNumber(run, before) &&
      !isAmount(
        run,
        joined.slice(Math.max(0, start - 12), start),
        joined.slice(end, end + 12),
      )
    );
  });
  if (afterPhoneWord) return true;
  return [...clean.matchAll(PHONE)].some((m) => {
    const run = m[0];
    const start = m.index ?? 0;
    const end = start + run.length;
    return (
      run.replace(/[^0-9]/gu, "").length >= 8 &&
      !YEARS.test(run) &&
      !SCORES.test(run) &&
      !DAYS.test(run) &&
      !isFormationList(run) &&
      !isLicenceNumber(run, clean.slice(Math.max(0, start - 30), start)) &&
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
  const normalized = normalizeText(scanned(text));
  return contactFound(normalized, wordForm(normalized));
}

export interface MessageCheckResult extends OfferCheckResult {
  /** Phone number, email address, link or social media handle found. */
  outsideContact: boolean;
}

/** Offer checker signs plus contact details or links, for a message (or any text) received from someone. */
export function checkMessage(text: string): MessageCheckResult {
  const normalized = withoutNotSigns(
    normalizeText(scanned(text)).replace(SITE_NAMES, ""),
  );
  const words = wordForm(normalized);
  return {
    ...rulesFound(normalized, words),
    outsideContact: contactFound(normalized, words),
  };
}
