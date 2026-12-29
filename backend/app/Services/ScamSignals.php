<?php

namespace App\Services;

/**
 * Server copy of the rule-based scam-signal checker in packages/shared/src/offerChecker.ts (checkMessage): the same
 * signals, for texts the server must check (Network › Community posts flagged for moderators, Network › Sponsors
 * profile texts). Not AI, not a guarantee. The rules read the 8 site languages, after the same normalisation (B81:
 * other digit styles, look-alike letters, letters written one by one, "(at)" / "[dot]").
 * The pattern strings are the same as in offerChecker.ts (no lookbehind, no \b, \w or \d) and both are checked against
 * packages/shared/src/offerChecker.fixtures.json: change both together.
 */
class ScamSignals
{
    /** Weights of the signals, in rule order (offerChecker.ts OFFER_CHECK_RULES). */
    public const WEIGHTS = [
        'asks_for_money' => 35,
        'guaranteed_visa' => 25,
        'guaranteed_contract' => 20,
        'private_contact' => 10,
        'urgency' => 10,
        'identity_documents' => 10,
    ];

    /** Start of a word. */
    private const B = '(?:^|[^\p{L}\p{N}])';

    /** "Not followed by a letter", so "pay" does not match the French "pays" (country). */
    private const END = '(?![\p{L}])';

    /** Start and end of a Latin word only (B84), for app names glued to Chinese or Arabic text ("请加我的WhatsApp"). */
    private const BL = '(?:^|[^a-z0-9])';

    private const ENDL = '(?![a-z])';

    /**
     * Common endings of web addresses (not words such as "club", "pro" or "live", often typed after a full stop: those
     * count only with a path, "sahel.club/apply").
     */
    private const TLD = 'com|net|org|edu|info|biz|io|co|app|xyz|online|site|shop|store|ly|gl|tv|africa|sn|ci|cm|ng|gh|ma|fr|be|ch|de|uk|es|pt|ru|cn|ke|za|tn|dz|ml|bf|ne|tg|bj|ga|cd|cg|gn|mr|ug|tz|rw|et|eg|br|ao|mz|cv|us|ca|ae|qa|sa|lu|nl|eu|me|top|space|ee|tk|icu|vip|cc|ws';

    private const SEPARATORS = '[ .\-_*·|\/\\\\]';

    /**
     * Number words of the 8 site languages, read as digits for phone numbers (offerChecker.ts NUMBER_WORDS; B89: Egyptian
     * Arabic "زيرو", "اتنين", "تلاتة", "تمانية").
     */
    private const NUMBER_WORDS = [
        '0' => 'zero zéro cero null ноль нуль صفر زيرو',
        '1' => 'one un une uno um uma eins один одна واحد',
        '2' => 'two deux dos dois duas zwei zwo два две اثنان اثنين اتنين اتنان',
        '3' => 'three trois tres três drei три ثلاثة ثلاثه ثلاث تلاتة تلاته تلات',
        '4' => 'four quatre cuatro quatro vier четыре اربعة اربعه اربع',
        '5' => 'five cinq cinco fünf пять خمسة خمسه خمس',
        '6' => 'six seis sechs шесть ستة سته ست',
        '7' => 'seven sept siete sete sieben семь سبعة سبعه سبع',
        '8' => 'eight huit ocho oito acht восемь ثمانية ثمانيه ثمان تمانية تمانيه تمان',
        '9' => 'nine neuf nueve nove neun девять تسعة تسعه تسع',
    ];

    /**
     * B89: tens, teens and hundreds in words, read as digits for phone numbers ("seventy-seven", "soixante-dix-sept",
     * "setenta y siete", "trinta e cinco", "семьдесят семь", "سبعة وسبعين", "siebenundsiebzig", "veintitrés", "douze",
     * "cent vingt-trois", "one hundred twenty-three", "сто двадцать три", "مية تلاتة وعشرين"; offerChecker.ts TEN_WORDS,
     * TEEN_WORDS, NUMBER_PARTS).
     */
    private const TEN_WORDS = [
        '2' => 'twenty vingt veinte vinte zwanzig двадцать عشرين عشرون',
        '3' => 'thirty trente treinta trinta dreißig dreissig тридцать ثلاثين ثلاثون تلاتين',
        '4' => 'forty fourty quarante cuarenta quarenta vierzig сорок اربعين اربعون',
        '5' => 'fifty cinquante cincuenta cinquenta fünfzig пятьдесят خمسين خمسون',
        '6' => 'sixty soixante sesenta sessenta sechzig шестьдесят ستين ستون',
        '7' => 'seventy septante setenta siebzig семьдесят سبعين سبعون',
        '8' => 'eighty huitante octante quatre-vingt quatre-vingts ochenta oitenta achtzig восемьдесят ثمانين ثمانون تمانين',
        '9' => 'ninety nonante noventa neunzig девяносто تسعين تسعون',
    ];

    private const TEEN_WORDS = [
        '10' => 'ten dix diez dez zehn десять عشرة عشره',
        '11' => 'eleven onze elf одиннадцать حداشر',
        '12' => 'twelve douze doce doze zwölf двенадцать اتناشر',
        '13' => 'thirteen treize trece treze dreizehn тринадцать تلتاشر',
        '14' => 'fourteen quatorze catorce catorze vierzehn четырнадцать اربعتاشر',
        '15' => 'fifteen quinze quince fünfzehn пятнадцать خمستاشر',
        '16' => 'sixteen seize dieciséis dieciseis dezesseis dezasseis sechzehn шестнадцать ستاشر',
        '17' => 'seventeen dix-sept diecisiete dezessete dezassete siebzehn семнадцать سبعتاشر',
        '18' => 'eighteen dix-huit dieciocho dezoito achtzehn восемнадцать تمنتاشر',
        '19' => 'nineteen dix-neuf diecinueve dezenove dezanove neunzehn девятнадцать تسعتاشر',
    ];

    /** Units inside German and Spanish one-word numbers ("einundzwanzig", "veintitrés"). */
    private const COMPOUND_UNITS = [
        '1' => 'ein uno una un',
        '2' => 'zwei dós dos',
        '3' => 'drei trés tres',
        '4' => 'vier cuatro',
        '5' => 'fünf cinco',
        '6' => 'sechs séis seis',
        '7' => 'sieben siete',
        '8' => 'acht ocho',
        '9' => 'neun nueve',
    ];

    private const CJK_DIGITS = ['〇' => '0', '零' => '0', '一' => '1', '幺' => '1', '二' => '2', '两' => '2', '三' => '3', '四' => '4', '五' => '5', '六' => '6', '七' => '7', '八' => '8', '九' => '9'];

    /** Superscript (modifier) letters, "ʷʰᵃᵗˢᵃᵖᵖ", for hosts without intl (NFKC reads them; B84). */
    private const MODIFIER_LETTERS = [
        0x02B0 => 'h', 0x02B2 => 'j', 0x02B3 => 'r', 0x02B7 => 'w', 0x02B8 => 'y', 0x02E1 => 'l', 0x02E2 => 's', 0x02E3 => 'x',
        0x1D2C => 'a', 0x1D2E => 'b', 0x1D30 => 'd', 0x1D31 => 'e', 0x1D33 => 'g', 0x1D34 => 'h', 0x1D35 => 'i', 0x1D36 => 'j',
        0x1D37 => 'k', 0x1D38 => 'l', 0x1D39 => 'm', 0x1D3A => 'n', 0x1D3C => 'o', 0x1D3E => 'p', 0x1D3F => 'r', 0x1D40 => 't',
        0x1D41 => 'u', 0x1D42 => 'w', 0x1D43 => 'a', 0x1D47 => 'b', 0x1D48 => 'd', 0x1D49 => 'e', 0x1D4D => 'g', 0x1D4F => 'k',
        0x1D50 => 'm', 0x1D52 => 'o', 0x1D56 => 'p', 0x1D57 => 't', 0x1D58 => 'u', 0x1D5B => 'v', 0x1D9C => 'c', 0x1DA0 => 'f',
        0x1DBB => 'z', 0x2071 => 'i', 0x207F => 'n',
    ];

    /** App names matched also with one letter wrong, missing or extra, or without vowels (offerChecker.ts APP_NAMES). */
    private const APP_NAMES = ['whatsapp', 'telegram', 'instagram', 'snapchat', 'facebook', 'wechat', 'tiktok', 'kakaotalk'];

    /**
     * What the club pays for (B91: only these make "the club pays …" harmless; offerChecker.ts CLUB_PAYS_THINGS,
     * CLUB_PAYS_COSTS, CLUB_PAYS_FOR): things (travel, stay, kit, visa, school, salary…) and costs (fees, tuition,
     * everything…). B93: costs followed by an amount ("To join the club pay the fees: 20 000 F") are a request to pay,
     * not something the club pays (a salary after the amount still is). B95: only after a verb that can also be an order
     * ("paie", "paga", "zahlt", "to pay"); "the club pays / covers / prend en charge the fees (50 000 F)" is the club paying.
     */
    private const CLUB_PAYS_THINGS = '(?:travel|trips?|flights?|tickets?|plane|airfare|transport\p{L}*|accommodation|lodging|housing|hotels?|rooms?|food|meals?|board|kit|equipment|visas?|medical|insurance|school\p{L}*(?: fees?)?|salar\p{L}*|wages?|voyages?|d[ée]placements?|billets?|vols?|avion|h[ée]bergement|logement|h[ôo]tel|repas|nourriture|[ée]quipement|maillots?|soins|assurance|salaires?|viajes?|vuelos?|billetes?|pasajes?|transporte|alojamiento|hospedaje|comida|alimentaci[óo]n|equipaci[óo]n|equipo|visado|seguro|sueldo|viage(?:m|ns)|voos?|passage(?:m|ns)|bilhetes?|alojamento|hospedagem|alimenta[çc][ãa]o|equipamento|visto|sal[áa]rio|reise\p{L}*|flug\p{L}*|unterkunft|verpflegung|essen|ausr[üu]stung|visum|versicherung|gehalt|anreise|дорог\p{L}*|перел[её]т\p{L}*|билет\p{L}*|проезд|поездк\p{L}*|проживани\p{L}*|жиль\p{L}*|гостиниц\p{L}*|отел\p{L}*|питани\p{L}*|экипировк\p{L}*|форм\p{L}*|виз\p{L}*|страховк\p{L}*|зарплат\p{L}*)'.self::END;

    private const CLUB_PAYS_COSTS = '(?:tuition(?: fees?)?|costs?|expenses|fees?|everything|all|scolarit[ée]|frais|co[ûu]ts?|d[ée]penses|tout|tous|matr[íi]cula|gastos|tasas?|taxas?|honor[áa]rios|costes?|costos?|todo|despesas|custos?|tudo|kosten|alles|расход\p{L}*|вс[её])'.self::END;

    private const CLUB_PAYS_FOR = '(?:'.self::CLUB_PAYS_THINGS.'|'.self::CLUB_PAYS_COSTS.'(?!'.self::CLUB_FEE_AMOUNT.'))';

    /** Who pays: the club; B90: also a university, school, academy or scholarship ("Scholarship covers tuition fees"). */
    private const PAYER = '(?:club|clube|verein|klub|клуб|universit[ée]|university|universidad|universidade|universit[äa]t|университет\p{L}*|scholarship|bourse|beca|bolsa|stipendium|стипенди\p{L}*|acad[ée]mie|academy|academia|akademie|академи\p{L}*|[ée]cole|school|escuela|escola|schule)';

    private const CLUB_FEE_AMOUNT = '[^.!?\n0-9]{0,20}(?!(?:19|20)[0-9]{2}(?![0-9]|[ .,][0-9]{3}))(?:[0-9]{1,3}(?:[ .,][0-9]{3})+|[0-9]{3,}|[0-9]+ ?(?:k|[$€£₦₵₽¥]|euros?|eur|usd|dollars?|francs?|f|f ?cfa|cfa|reais|naira|cedis?|руб\p{L}*)'.self::END.')(?![^.!?\n]{0,30}'.self::SALARY.')|[^.!?\n0-9]{0,20}(?:[$€£₦₵₽¥]|us\$|r\$) ?[0-9]';

    /** Football positions written in short ("DM", "FB": not "direct message" or Facebook, B90). */
    private const POSITION = '(?:gk|cb|dc|lb|rb|lwb|rwb|fb|wb|dm|cdm|mdc|cm|mc|am|cam|moc|lm|rm|lw|rw|cf|st|ss|dd|dg|md|mg|ad|ag|bu|mo|dfc|mcd|mco|ld|li|zag|vol|mei|iv|zm|zdm|zom)';

    private const POSITION_LINK = ' ?(?:,|\/|or|ou|o|e|y|et|and|und|oder|или) ?(?:en |in |au |as )?';

    /**
     * B93: a handle after "FB", "DM" or "line" ("FB: sahel_tel", "by line: sahel77"): the exemptions never hide it. B95:
     * not an age group ("FB U19") or players' initials and names in a list ("Defensive line: A.Diallo, M.Sarr").
     */
    private const HANDLE_AFTER = '(?: ?[:=] ?| )@?(?!(?:u|sub|under)[- ]?[0-9]{1,2}(?![a-z0-9_]|\.[a-z0-9])|[a-z]\.[a-z]+(?:,| and| et| y| e| und| и| &| ou| or))[a-z][a-z0-9_.]{0,29}(?:[0-9_]|\.[a-z0-9])';

    /** A salary or a monthly price ("par mois", "salary", "月薪"…): an amount before it is not a request to pay. */
    private const SALARY = '(?:par mois|\/ ?mois|per month|a month|\/ ?month|monthly|mensuel|por mes|al mes|mensual|por m[êe]s|mensal|im monat|pro monat|monatlich|в месяц|ежемесячн|每月|月薪|شهري|في الشهر|salaire|salary|salario|sal[áa]rio|gehalt|зарплат|工资|راتب)';

    /**
     * B84: an amount written without a currency ("20 000", "5000", "50k"). Not a year, and not a number of videos, photos,
     * minutes, players, matches, seats… ("Send 100 videos", "takes 60 000 fans"), nor a percentage ("give 100%").
     */
    private const BARE_AMOUNT = '(?!(?:19|20)[0-9]{2}(?![0-9]|[ .,][0-9]{3}))(?:[0-9]{1,3}(?:[ .,][0-9]{3})+|[0-9]{3,}|[0-9]+ ?k'.self::ENDL.')(?![0-9]| ?(?:%|percent|pour ?cent|por ?cien\p{L}*|por ?cento|prozent|процент|videos?|vid[ée]os?|v[íi]deos?|photos?|fotos?|clips?|images?|pictures?|pics?|minutes?|mins?|km|m'.self::END.'|cm|kg|players?|joueurs?|jugador\p{L}*|jogador\p{L}*|spieler|followers?|abonn\p{L}*|seguidor\p{L}*|views?|vues|likes?|matches|matchs?|games?|partidos?|jogos?|spiele|goals?|buts?|hours?|heures?|horas?|stunden|days?|jours|d[íi]as|tage|places?|plazas|lugares|pl[äa]tze|seats|spectat\p{L}*|espectador\p{L}*|zuschauer|fans|supporters|personnes|people|personas|pessoas|видео|фото|минут|игрок\p{L}*|матч\p{L}*|мест\p{L}*|зрител\p{L}*|человек|час\p{L}*|дн\p{L}*|视频|照片|分钟|球员|比赛|小时|天|فيديو|صور|دقيق|لاعب|مباري|مباراة|ساع\p{L}*|يوم))';

    /** B227: an amount with a currency ("50 cedis", "$50", "500元") or without one (offerChecker.ts AMOUNT). */
    private const AMOUNT = '(?:(?:[$€£₦₵₽¥]|us\$|r\$) ?[0-9]+(?:[ .,][0-9]{3})*|[0-9]+(?:[.,][0-9]+)? ?(?:[$€£₦₵₽¥]|euros?|eur|usd|dollars?|d[óo]lar(?:es)?|francs?|f ?cfa|cfa|xof|xaf|ghs|ngn|kes|ksh|shillings?|zar|rands?|mad|dzd|tnd|egp|gnf|cdf|gbp|dirhams?|dinars?|reais|kwanzas?|naira|cedis?|руб\p{L}*|долл\p{L}*|евро|франк\p{L}*|دولار|يورو|فرنك|درهم|دينار|جنيه|نايرا)'.self::END.'|[0-9]+ ?(?:元|块|美元|欧元)|'.self::BARE_AMOUNT.')';

    /**
     * B227: an amount soon after a phrase that notSigns() takes out (advice not to pay, a salary payment, the filing of
     * applications) keeps the phrase in: "Never pay late: 25 000 F before Friday", "Délai de dépôt : 25 000 F" stay
     * requests to pay. Soon = in the next 40 characters, not past a salary word, not a phone number in groups: two tests
     * (one window of 40 characters each tested for a salary word was too long for PCRE, which copies it 40 times). For
     * salary payments, an amount followed by a salary word or a period is the salary ("Salary payment: 300 000 F per
     * month"). offerChecker.ts AMOUNT_SOON, PAY_PERIOD, NOT_PERIOD, SALARY_AMOUNT_AHEAD.
     */
    private const AMOUNT_SOON = '(?=[\s\S]{0,40}?[^0-9]'.self::AMOUNT.'(?! ?[0-9]))(?:(?!'.self::SALARY.')[\s\S])*?[^0-9]'.self::AMOUNT.'(?! ?[0-9])';

    private const PAY_PERIOD = '(?:'.self::SALARY.'|every month|each month|chaque mois|tous les mois|cada mes|todos los meses|cada m[êe]s|todos os meses|jeden monat|каждый месяц|每个月|كل شهر)';

    private const NOT_PERIOD = '(?![^.!?\n]{0,30}'.self::PAY_PERIOD.')';

    private const SALARY_AMOUNT_AHEAD = '(?!(?=[\s\S]{0,40}?[^0-9]'.self::AMOUNT.'(?! ?[0-9])'.self::NOT_PERIOD.')(?:(?!'.self::SALARY.')[\s\S])*?[^0-9]'.self::AMOUNT.'(?! ?[0-9])'.self::NOT_PERIOD.')';

    /**
     * B229: an amount written in words before a currency ("vingt-cinq mille francs", "doscientos euros", "пять тысяч
     * рублей", "خمسمائة دولار"; offerChecker.ts WORDS_AMOUNT).
     */
    private const WORDS_AMOUNT = '(?:'.self::B.'(?:mille|mil|thousand|тысяч\p{L}*|тыс|الف|الاف|cents?|hundred|сто)|cientos|[ae]ntos|hundert|tausend|сот|ста|сти|مائ[ةه]|مئ[ةه]|مي[ةه]|مائتين|مئتين|مائتان|مئتان) (?:de |d[\'’] ?)?(?:francs?|f ?cfa|cfa|euros?|dollars?|d[óo]lar(?:es)?|naira|cedis?|reais|руб\p{L}*|долл\p{L}*|евро|دولار|يورو|فرنك|درهم|دينار|جنيه)'.self::END;

    /**
     * B227: an amount right after "momo me", "cash me", "Wave me", "OM me"… written otherwise than AMOUNT: a number and
     * "thousand" ("momo me 20 thousand"), number words before "thousand" or a currency ("cash me twenty thousand", "momo
     * me fifty dollars", "momo-moi vingt mille francs"), or a vague amount ("Momo me a small amount", "un peu", "the
     * money"). The words are repeated with "*", not a count: PCRE copies a group once per count (size limit,
     * ScamSignalsTest). offerChecker.ts VERB_AMOUNT.
     */
    private const VERB_AMOUNT = '(?:[0-9]+(?:[.,][0-9]+)? ?(?:thousand|mille|mil)|(?:(?:a|an|the|one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|thirteen|fourteen|fifteen|sixteen|seventeen|eighteen|nineteen|twenty|thirty|forty|fourty|fifty|sixty|seventy|eighty|ninety|hundred|thousand|and|un|une|le|les|deux|trois|quatre|cinq|six|sept|huit|neuf|dix|onze|douze|treize|quatorze|quinze|seize|vingt|vingts|trente|quarante|cinquante|soixante|cent|cents|mille|et)[ -])*(?:thousand|mille|hundred|cents?|millions?|francs?|f ?cfa|cfa|euros?|dollars?|bucks|naira|cedis?|shillings?|rands?|dirhams?)|(?:(?:a|an|some|the|small|little|tiny|quick|of|une?|la|le|de|du|des|petite?|quelque) |l[\'’] ?)*(?:amount|sum|money|cash|funds|something|bit|little|somme|montant|argent|fric|chose|peu))'.self::END;

    /**
     * B234: up to two words between a guarantee and the contract or visa it promises ("Guaranteed pro contract", "Visa
     * étudiant garanti", "A pro contract is guaranteed", "Visado de estudiante garantizado"), but not a negation or a word
     * that leads to something else ("Contract not guaranteed", "guaranteed housing and visa support"). Denials ("No
     * contract is guaranteed") are taken out first (notSigns()). offerChecker.ts GUARANTEE_GAP.
     */
    private const GUARANTEE_GAP = '(?: (?!(?:no|not|non|never|nor|neither|without|nothing|and|or|with|for|plus|but|than|pas|ni|jamais|sans|rien|et|ou|avec|pour|mais|aucun\p{L}*|nunca|sin|nada|ning[úu]n\p{L}*|y|o|con|para|pero|n[ãa]o|nem|sem|nenhum\p{L}*|e|com|mas|nicht|nie|niemals|kein\p{L}*|ohne|nichts|und|oder|mit|f[üu]r|aber|не|нет|ни|без|ничего|и|или|с|для|но)(?![\p{L}\p{N}-]))[\p{L}\p{N}][\p{L}\p{N}-]*){0,2} ';

    /**
     * B235, B236: an amount with a currency next to a word for the registration (offerChecker.ts CURRENCY_AMOUNT): "50 000
     * F", "$50", "50 cedis", "50 000 FCFA", "fifty thousand francs", "50k" (two or three digits: "5k" and "10km" are
     * races). A bare "F" only after three digits or a thousands group, not after a year: "U17 F", "Ligue 2 F" and
     * "Division 1F" are women's teams. Read after the start of a word (B), so "U17 F" is never read from its "17".
     */
    private const CURRENCY_AMOUNT = '(?:[$€£₦₵₽¥] ?[0-9]+(?:[ .,][0-9]{3})*|[0-9]+(?:[ .,][0-9]{3})*(?:[.,][0-9]+)? ?(?:[$€£₦₵₽¥]|euros?|eur|usd|dollars?|naira|cedis?|f ?cfa|cfa|francs?|руб\p{L}*|евро|долл\p{L}*|франк\p{L}*|دولار|يورو|فرنك)|(?!(?:19|20)[0-9]{2}(?![0-9]|[ .,][0-9]{3}))(?:[0-9]{1,3}(?:[ .,][0-9]{3})+|[0-9]{3,}) ?f|[0-9]{2,3} ?k|(?:thousand|hundred|mille|cents?) (?:francs?|f ?cfa|cfa|dollars?|euros?|naira|cedis?))'.self::END;

    /** B236: the registration in the 8 languages, also its plural, "sign-up", "enrolment" and "matrícula" (offerChecker.ts REGISTRATION). */
    private const REGISTRATION = '(?:registrations?|sign[- ]?ups?|enroll?ments?|inscriptions?|inscripci[óo]n(?:es)?|inscri[çc](?:[ãa]o|[õo]es)|matr[íi]culas?|anmeldung(?:en)?|registrierung(?:en)?|регистраци\p{L}*|التسجيل)';

    /**
     * B93: "to join the club", "pour rejoindre le club", "para entrar al club" (notSigns(), registrationNotSigns();
     * offerChecker.ts JOIN_CLUB).
     */
    private const JOIN_CLUB = self::B.'(?:to join|join(?:ing)?|rejoindre|rejoins|rejoignez|int[ée]grer|entrer (?:au|dans)|entrar (?:al|en|no|na|ao|para)|unir(?:te|se) a|ingresar (?:al|en)|ingressar (?:no|em))(?: (?:the|our|this|a|le|notre|ce|el|nuestro|este|un|o|nosso|esse|um))? (?:club|clube|verein|klub|клуб)'.self::END;

    /** B235: who pays a player's registration in their place: a club, a school, a federation, a sponsor (offerChecker.ts REGISTRATION_PAYER). */
    private const REGISTRATION_PAYER = '(?:club|clube|verein|klub|клуб\p{L}*|f[ée]d[ée]ration|federation|federaci[óo]n|federa[çc][ãa]o|verband|федераци\p{L}*|acad[ée]mie|academy|academia|akademie|академи\p{L}*|universit\p{L}*|[ée]cole|school|escuela|escola|schule|школ\p{L}*|sponsors?|спонсор\p{L}*)';

    /**
     * B235: a registration amount that is not asked: not needed or waived ("Kit 20 000 F registration not needed"), or a
     * bonus paid to the player ("a 5 000 F sign-up bonus"); offerChecker.ts REGISTRATION_NOT_ASKED.
     */
    private const REGISTRATION_NOT_ASKED = '(?!(?: fees?)?(?: is| are| will be)? (?:(?:not|never) (?:needed|required|necessary|asked|requested|charged|due)|waived)| (?:bonus(?:es)?|rewards?|gifts?|prizes?|primes?|cadeaux?|bonos?|premios?|pr[êe]mios?|pr[äa]mien?|бонус\p{L}*|приз\p{L}*))';

    /** The first character of Chinese advice not to pay ("不要", "别", "切勿", "绝不", "永远不要", "千万不要", "请勿", "无需"). */
    private const CHINESE_ADVICE = '[不别切绝永千请无]';

    /**
     * Phrases that notSigns() takes out unless an amount comes soon after (B227), read at the start of a word (Chinese
     * anywhere): the words, then what may follow them (offerChecker.ts NOT_BEFORE_AMOUNT). B90: advice not to pay or send
     * money ("Never send money to an agent", "Ne payez jamais pour un essai", "Nunca pague", "Zahlen Sie nie", "Никогда
     * не платите", "不要付钱", "لا تدفع"; B228: "Never pay any fees", "不要给任何人转账"), the filing of applications ("Date
     * limite de dépôt des candidatures").
     */
    private const NOT_BEFORE_AMOUNT = [
        ['(?:never|do not|don[\'’]t|dont|no need to)(?: ever)? (?:send|pay|transfer|wire|give)', '(?: (?:any|the|a|an|your))?(?: (?:money|cash|fees?))?'.self::END],
        ['(?:ne|n[\'’]) ?(?:pay(?:ez|e|er|es)|envoy(?:ez|er)|envoies?|vers(?:ez|e|er|es)|transf[ée]r(?:ez|e|er)|donn(?:ez|e|er|es))(?: (?:jamais|pas|rien|aucun\p{L}*))', '(?: (?:d[\'’] ?argent|de l[\'’] ?argent|de frais|rien))?'.self::END],
        ['(?:ne )?jamais (?:payer|envoyer|verser|donner)', '(?: (?:d[\'’] ?argent|de l[\'’] ?argent))?'.self::END],
        ['(?:nunca|jam[áa]s|jamais)(?: (?:le|les|te|se|lo|lhe|lhes))? (?:pagu(?:e|es|en|em)|pagar|env[íi](?:e|es|en|em|ar)|mand(?:e|es|en|em|ar)|transfier(?:a|as|an)|transfir(?:a|am)|transferir|deposit(?:e|es|en|em|ar))', '(?: (?:dinero|dinheiro|nada))?'.self::END],
        ['(?:no|n[ãa]o) (?:le |les |te |se |lhe |lhes )?(?:pagu(?:e|es|en|em)|env[íi](?:e|es|en|em)|mand(?:e|es|en|em)|transfier(?:a|as|an)|transfir(?:a|am)|deposit(?:e|es|en|em))', '(?: (?:dinero|dinheiro|nada))?'.self::END],
        ['(?:zahl(?:en|e)?|bezahl(?:en|e)?|[üu]berweis(?:en|e)|send(?:en|e)|schick(?:en|e))(?: sie| du| ihr)? (?:nie|niemals|nichts|kein(?:en|e)? geld)'.self::END, ''],
        ['(?:nie|niemals)(?: \p{L}+)? (?:zahlen|bezahlen|[üu]berweisen|senden|schicken)'.self::END, ''],
        ['(?:никогда )?не (?:плати\p{L}*|оплачива\p{L}*|переводи\p{L}*|отправля\p{L}*|перечисля\p{L}*|давай\p{L}*|сдава\p{L}*)', '(?: (?:деньги|денег|ничего|никому))?'.self::END],
        ['لا (?:تدفع|تدفعوا|تدفعي|ترسل|ترسلوا|تحول|تحولوا|تبعت)', '(?: (?:اي|ابدا|اية))?(?: (?:مال|فلوس|اموال|مبلغ|رسوم))?'],
        ['(?:不要|别|切勿|绝不|永远不要|千万不要|请勿|不必|无需|不用)(?:[向给][^。，,！？!?\n]{1,6})?(?:付钱|付款|交钱|转钱|给钱|转账|汇款|打款|打钱|支付|缴费)', ''],
        ['d[ée]p[ôo]t (?:de la |de |des |du |d[\'’] ?)?(?:candidatures?|dossiers?|cv|vid[ée]os?|plaintes?)'.self::END, ''],
        ['(?:date limite|d[ée]lai|cl[ôo]ture|ouverture) (?:de |du |des |d[\'’] ?)?d[ée]p[ôo]t'.self::END, ''],
    ];

    /**
     * Words about goals, matches, seasons, shirts or sizes before or after a list of small numbers (offerChecker.ts STATS;
     * B90: also boots, "boots 40 41 42 43 44 45").
     */
    private const STATS = 'goals?|buts?|matchs?|matches|games?|apps|appearances|assists?|stats?|statisti\p{L}*|seasons?|saisons?|shirts?|jerseys?|maillots?|dorsal\p{L}*|camis\p{L}*|goles|partidos|temporadas?|gols|jogos|partidas|tore|spiele|trikot\p{L}*|голы|голов|матч\p{L}*|игр\p{L}*|сезон\p{L}*|اهداف|الاهداف|مباريات|المباريات|موسم|المواسم|قميص|points|pts|minutes|tailles?|sizes?|tallas?|tamanhos?|gr[öo](?:ß|ss)en?|pointures?|размер\p{L}*|مقاس\p{L}*|boots?|chaussures?|crampons?|botas|chuteiras?|schuhe|бутс\p{L}*|احذي[ةه]';

    /** The STATS words right before a run, also in Chinese (offerChecker.ts STATS_BEFORE; B90: "球鞋", boots). */
    private const STATS_BEFORE = '~(?:(?:^|[^\p{L}\p{N}])(?:'.self::STATS.')|进球|比赛|赛季|球衣|出场|尺码|球鞋)(?:[ :,.-]+\p{L}+){0,2}[ :,.-]*(?![\s\S])~u';

    /**
     * A word about phones right before a run ("Appelle-moi :", "Call me on", "Tel"; offerChecker.ts
     * PHONE_WORD_RIGHT_BEFORE). B89: also "mon num", and "is" / "c'est" before the number ("Mon num c 77 123 puis 45 67").
     * Not "Joueurs appelés" (the players called up). B236: also "Appelle le", "Tél", "Llámame al", "Teléfono", "Liga para"
     * (not "Liga" alone, the league), "Ruf mich an", "Звони", "Позвони", "Тел", "اتصل بي", "رقمي", "Text me", "SMS", "微信".
     */
    private const PHONE_WORD_RIGHT_BEFORE = '~(?:(?:^|[^\p{L}])(?:num[ée]ro|(?:mon|ma|my|ton|son|votre|notre|le|mi|meu|mein) num|n[úu]mero|numbers?|nummer|n[°º]|t[ée]l|t[ée]l[ée]phone|tel[ée]fon[eo]?|phone|call|appel(?:le[sz]?|er|ez)?|contact\p{L}*|ll[áa]ma(?:me|nos|r)?|lig(?:a|ue)(?:-me| para| pra)|ruf(?:e|t|en(?: sie)?)?(?: mich| uns)? an|anrufen|text (?:me|us)|sms|(?:по)?звон\p{L}*|тел|номер|телефон|رقم(?:ي|نا)?|هاتف(?:ي|نا)?|اتصل(?:وا|ي)?|whatsapp|wa)(?:[ -](?:me|moi|nous|us|mich|мне|بي|بنا))?(?: (?:on|at|au|sur|al|a|le|la|el|no|para|unter|по))?(?: (?:is|est|c[\'’]est|c|es|é|ist|это))?|电话|手机|微信|短信)[ :.,-]*(?![\s\S])~u';

    /**
     * B95: a run made only of times ("Call me 18:00-20:00", "9:00-12:00 / 14:00-17:00") is not a phone number, even right
     * after a phone word ("Call 77-123-45:56" still is).
     */
    private const ONLY_TIMES = '~^[0-2]?[0-9]:[0-5][0-9](?: ?[-\/,] ?[0-2]?[0-9]:[0-5][0-9])+$~u';

    /** B89: a word between two parts of a number right after a phone word ("Appelle-moi au 77 123 puis 45 67"). */
    private const NUMBER_JOINED = '~([0-9])(?: (?:puis|then|and|et|y|e|und|dann|и|потом|ثم|و) | ?(?:然后|再) ?)(?=[0-9])~u';

    /**
     * B229: letters written for digits in a number right after a phone word ("Call 77 l23 4S 67"): a group of 2 to 15
     * digits and look-alike letters is read as digits; only for the phone-word test (offerChecker.ts LOOKALIKE_GROUP,
     * LOOKALIKE_DIGITS, lookalikeDigits()). B236: at most two letters for one digit ("lZ3", "l2E"; "tel1" stays a word), the
     * Cyrillic and Greek look-alikes of CONFUSABLES ("4Ѕ"), "!" for 1 before a digit ("!23") and "$" for S after one
     * character ("4$"; "$50" and "1 000$" are prices). B235: a decade ("10s", "1990s") stays a word; B236: so does a list
     * of ordinals ("Llama: 1a, 2a, 3a y 4a", "2e, 3e et 4e"), matched first as a whole (group 2, kept as it is).
     */
    private const LOOKALIKE_GROUP = '~(^|[^\p{L}\p{N}])(?:([0-9]{1,2}[aoe](?:(?:,? (?:y|and|et|e|und|и|or|ou|o) |, ?)[0-9]{1,2}[aoe])+)(?![\p{L}\p{N}])|(?=[0-9oilzeastbgqаеёотіїѕԛӏьαβειοτıɑɡɩℓ!$]{2,15}(?![\p{L}\p{N}]))(?=[0-9]*[oilzeastbgqаеёотіїѕԛӏьαβειοτıɑɡɩℓ!$])([oilzeastbgqаеёотіїѕԛӏьαβειοτıɑɡɩℓ!$]*[0-9][0-9oilzeastbgqаеёотіїѕԛӏьαβειοτıɑɡɩℓ!$]*))~u';

    private const LOOKALIKE_DIGITS = ['o' => '0', 'i' => '1', 'l' => '1', 'z' => '2', 'e' => '3', 'a' => '4', 's' => '5', 't' => '7', 'b' => '8', 'g' => '9', 'q' => '9', '!' => '1', '$' => '5'];

    private const DECADE = '~^(?:[1-9]0|1[0-9]{2}0|20[0-9]0)s$~u';

    /**
     * B236: one look-alike letter alone between two digits ("Call 7 7 l 2 3 4 S 6 7"); not "a", "e", "o", one-letter words
     * between numbers in other languages (offerChecker.ts LONE_LOOKALIKE).
     */
    private const LONE_LOOKALIKE = '~([0-9][ .-])([ilzstbgq])(?=[ .-][0-9])~u';

    /**
     * B90: a licence number that starts with a year ("FIFA licence number 202312345", "Licence n° 202307-5869") is not a
     * phone number (offerChecker.ts LICENCE_BEFORE). B228: also after a federation's short name ("Licence FFF n°"), not
     * after a phone word ("Licence call 8031234567" stays a phone number).
     */
    private const LICENCE_BEFORE = '~(?:licen[cs]e|licencia|licen[çc]a|lizenz|лицензи\p{L}*)(?: (?!(?:call|tel|phone|appel\p{L}*|contact\p{L}*|whatsapp|wa)(?![\p{L}]))[a-z]{2,8})?(?: (?:number|num[ée]ro|n[úu]mero|nummer|номер|no|nr|n[°º]|#))?[ :.,#-]*(?![\s\S])~u';

    private const CURRENCY = '(?:f ?cfa|cfa|xof|xaf|francs?|fr|f|eur|euros?|€|usd|us\$|\$|dollars?|gbp|£|pounds?|livres?|mad|dirhams?|dh|ngn|naira|₦|ghs|cedis?|₵|kes|zar|rands?|dzd|tnd|egp|gnf|cdf)';

    /** Accented Latin letters and their plain letter (lower case; offerChecker.ts ACCENTED / PLAIN, from Unicode NFD). */
    private const ACCENTED = 'àáâãäåçèéêëìíîïñòóôõöùúûüýÿāăąćĉċčďēĕėęěĝğġģĥĩīĭįĵķĺļľńņňōŏőŕŗřśŝşšţťũūŭůűųŵŷźżžơưǎǐǒǔǖǘǚǜǟǡǧǩǫǭǰǵǹǻȁȃȅȇȉȋȍȏȑȓȕȗșțȟȧȩȫȭȯȱȳḁḃḅḇḉḋḍḏḑḓḕḗḙḛḝḟḡḣḥḧḩḫḭḯḱḳḵḷḹḻḽḿṁṃṅṇṉṋṍṏṑṓṕṗṙṛṝṟṡṣṥṧṩṫṭṯṱṳṵṷṹṻṽṿẁẃẅẇẉẋẍẏẑẓẕẖẗẘẙạảấầẩẫậắằẳẵặẹẻẽếềểễệỉịọỏốồổỗộớờởỡợụủứừửữựỳỵỷỹ';

    private const PLAIN = 'aaaaaaceeeeiiiinooooouuuuyyaaaccccdeeeeegggghiiiijklllnnnooorrrssssttuuuuuuwyzzzouaiouuuuuaagkoojgnaaaeeiioorruusthaeooooyabbbcdddddeeeeefghhhhhiikkkllllmmmnnnnoooopprrrrsssssttttuuuuuvvwwwwwxxyzzzhtwyaaaaaaaaaaaaeeeeeeeeiioooooooooooouuuuuuuyyyy';

    /** Cyrillic and Greek letters that look like Latin ones ("whаtsаpp" with Cyrillic "а"). */
    private const CONFUSABLES = [
        'а' => 'a', 'е' => 'e', 'ё' => 'e', 'о' => 'o', 'р' => 'p', 'с' => 'c', 'у' => 'y', 'х' => 'x', 'к' => 'k',
        'м' => 'm', 'т' => 't', 'н' => 'h', 'і' => 'i', 'ї' => 'i', 'ј' => 'j', 'ѕ' => 's', 'ԁ' => 'd', 'ԛ' => 'q',
        'ԝ' => 'w', 'һ' => 'h', 'ӏ' => 'l', 'ь' => 'b',
        'α' => 'a', 'β' => 'b', 'ε' => 'e', 'ι' => 'i', 'κ' => 'k', 'ν' => 'v', 'ο' => 'o', 'ρ' => 'p', 'τ' => 't',
        'υ' => 'u', 'χ' => 'x', 'ω' => 'w', 'η' => 'n', 'γ' => 'y',
        'ı' => 'i', 'ɑ' => 'a', 'ɡ' => 'g', 'ɩ' => 'i', 'ℓ' => 'l',
    ];

    private const LEET = ['0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't', '@' => 'a', '$' => 's'];

    /** Circled and other enclosed digits, superscripts and subscripts: [first code point, last, value of the first]. */
    private const DIGIT_RANGES = [
        [0x2460, 0x2468, 1], [0x24F5, 0x24FD, 1], [0x2776, 0x277E, 1], [0x2780, 0x2788, 1], [0x278A, 0x2792, 1],
        [0x2070, 0x2070, 0], [0x00B9, 0x00B9, 1], [0x00B2, 0x00B3, 2], [0x2074, 0x2079, 4], [0x2080, 0x2089, 0],
        [0x24EA, 0x24EA, 0], [0x24FF, 0x24FF, 0], [0x1F100, 0x1F100, 0],
    ];

    /** Longest text read whole (offerChecker.ts MAX_CHECKED; see scanned()). */
    public const MAX_CHECKED = 10000;

    /** B271: Latin letters read as the Cyrillic look-alikes in a word that holds Cyrillic letters (offerChecker.ts LATIN_IN_CYRILLIC). */
    private const LATIN_IN_CYRILLIC = ['a' => 'а', 'e' => 'е', 'o' => 'о', 'p' => 'р', 'c' => 'с', 'x' => 'х', 'y' => 'у', 'k' => 'к', 'm' => 'м', 't' => 'т', 'h' => 'н'];

    /**
     * Offer checker follow-ups (2026-12-29): the traditional forms of the Chinese characters the rules use, and the
     * simplified form of each in the same order (offerChecker.ts TRADITIONAL, SIMPLIFIED: same strings).
     */
    public const TRADITIONAL = '萬業兩個樂書僅會內冊別辦務發號後員週場塊復複奪獎寶對將盡戶掃護報擔無時機歐匯溝沒測現電碼簽籤係繫緊紅約級紀納紙線練紹經給絕續綠繳職聯勝臉薦營見視訂訓證証試話請負責賬帳費資賽贏趕轉過進遠裡裏鐘鍾錢銀銷隊須頻額飛馬註臺';

    public const SIMPLIFIED = '万业两个乐书仅会内册别办务发号后员周场块复复夺奖宝对将尽户扫护报担无时机欧汇沟没测现电码签签系系紧红约级纪纳纸线练绍经给绝续绿缴职联胜脸荐营见视订训证证试话请负责账账费资赛赢赶转过进远里里钟钟钱银销队须频额飞马注台';

    /** Tests switch NFKC off to check that hosts without the intl extension give the same results. */
    public static bool $useNfkc = true;

    /** @var array<string, string>|null flag => PCRE pattern */
    private static ?array $rules = null;

    /** @return array<string, list<string>> flag => PCRE patterns (offerChecker.ts OFFER_CHECK_RULES, same strings) */
    private static function rules(): array
    {
        if (self::$rules !== null) {
            return self::$rules;
        }
        $b = self::B;
        $end = self::END;
        $bl = self::BL;
        $endl = self::ENDL;
        // B84: an amount written without a currency ("20 000", "5000", "50k"). Not a year, and not a number of videos,
        // photos, minutes, players, matches, seats… ("Send 100 videos", "takes 60 000 fans"), nor a percentage ("give 100%").
        $bare = self::BARE_AMOUNT;
        // A salary or a monthly price after the amount is not a request to pay ("On paie 300 000 F par mois").
        $notSalary = '(?![^.!?\n]{0,30}'.self::SALARY.')';
        // B227: mobile money as a verb, "momo me", "momo-moi", "cash me", "Momo 2 me"; B234: "OM me" only at the start of a
        // word that is not after an apostrophe ("L'OM nous a coûté 50 euros" is the club).
        $toMe = '[ -]?(?:2 |to )?(?:me|moi|us|nous|him|her|lui)'.$end;
        $notAfterApostrophe = '(?:^|[^\p{L}\p{N}\'’])';
        // B234: up to two words between a guarantee and the contract or visa (GUARANTEE_GAP).
        $gap = self::GUARANTEE_GAP;
        // 2026-12-29 (manual: written by Claude, for a native speaker's review): a guarantee given with a verb ("Te
        // garantizamos un contrato", "Гарантируем визу", "نضمن لك عقد"), not after a negation; Chinese not right after
        // 不 / 没 / 无 (offerChecker.ts GUARANTEE_VERB, AR_GUARANTEE_VERB, ZH_NOT_NEGATED). "he" is the Russian "не" read
        // as Latin look-alike letters (wordForm). Read from the start of the text and only when a verb is in it (B92 times).
        $guaranteeNotBefore = '(?:no|not|ne|n[\'’]|pas|jamais|rien|non|nunca|jam[áa]s|ni|nadie|nada|n[ãa]o|nem|ningu[ée]m|nicht|nie|niemals|kein\p{L}*|niemand|не|he|ни|нельзя|никто|никогда|te|le|les|os|vos|nos|se|lhe|lhes|me|vous|lui|leur|dir|ihnen|euch|dich|ihm|вам|тебе|ему|им|вас)';
        $guaranteeVerb = '^(?=[\s\S]*?(?:garant|asegur|assegur|гарантиру))[\s\S]*?(?:^|[.!?,:;\n] ?|(?:^|[^\p{L}\p{N}\'’])(?!'.$guaranteeNotBefore.'(?![\p{L}]))\p{L}+ )(?:(?:te|le|les|os|vos|nos|se|lhe|lhes|vous|lui|leur) )?(?:garantiz\p{L}*|garant(?:o|e|es|em|imos|ir|ira|ir[áa]|iremos)|asegur(?:o|a|amos|an|ar)|assegur(?:o|a|amos|am|ar)|garantiss\p{L}*|garantier(?:e|en|t|st)|гарантиру\p{L}*)(?: (?:te|le|les|os|vos|lhe|lhes|vous|lui|leur|dir|ihnen|euch|ihm|вам|тебе|ему|им|un|una|um|uma|une|el|la|o|a|tu|su|seu|sua|teu|tua|ton|votre|einen|ein|eine|den|das|die))*';
        $arGuaranteeVerb = '^(?=[\s\S]*?ضمن)[\s\S]*?(?:^|[.!?,:;\n،؛] ?|(?:^|[^\p{L}\p{N}])(?!(?:لا|لن|ما|ليس|مش|غير|لم)(?![\p{L}]))\p{L}+ )(?:نضمن|يضمن|اضمن|تضمن|سنضمن)(?: (?:لك|لكم|له|لكي))?';
        // Offer checker follow-ups (2026-12-29): also not after "能", "会", "敢" or "可" that follow one of them, nor after
        // "无法" / "没法" / "没有" ("不能保证签约", "没有包签约", B272; offerChecker.ts ZH_NOT_NEGATED).
        $zhNotNegated = '(?:^|[^不没无能会敢可法有]|(?:^|[^不没无])[能会敢可]|(?:^|[^没无])[法有])';
        // Offer checker follow-ups (2026-12-29, manual): a Russian contract or visa "100%", not 100% of a salary or a cost;
        // the Arabic "ضمان عقد", not after a negation (offerChecker.ts RU_FOR_SURE, AR_CONTRACT_GUARANTEE).
        $ruForSure = '(?: (?:будет|будут|точно|у тебя|у вас))? 100 ?%(?! ?(?:(?:зарплат|оплат|оклад|сумм|предоплат|стоимост|расход)\p{L}*|от'.$end.'))';
        $arContractGuarantee = '^(?=[\s\S]*?ضمان)[\s\S]*?(?:^|[.!?,:;\n،؛] ?|(?:^|[^\p{L}\p{N}])(?!(?:لا|لن|ما|ليس|مش|غير|لم|بدون|دون|بلا|عدم|يوجد|توجد|هناك)(?![\p{L}]))\p{L}+ )(?:ال)?ضمان (?:ال)?عقد';
        // What an amount is for ($money: "200 Euro für die Probe", "15 000 F to confirm your place"), also after a comma
        // ("15 000 рублей, чтобы подтвердить место"; offerChecker.ts AMOUNT_PURPOSE).
        $purpose = '(?: \p{L}+){0,2},? (?:for (?:the )?(?:trial|test|registration|form|application|file)|pour (?:l[\'’] ?|le |la )?(?:essai|test|dossier|inscription|formulaire)|para (?:la |el |a |o )?(?:prueba|inscripci[óo]n|registro|teste|inscri[çc][ãa]o|formulario|formul[áa]rio)|f[üu]r (?:die |das |den )?(?:probe\p{L}*|anmeldung|registrierung|bewerbung|test)|за (?:просмотр|регистрац\p{L}*|участие|оформлени\p{L}*)|(?:مقابل|من اجل) (?:الاختبار|التسجيل|التجرب[ةه])|لل(?:تسجيل|اختبار|تجرب[ةه])|to (?:confirm|secure|book|reserve|keep|guarantee) (?:your|ur|the|a|his|her) (?:place|spot|seat|slot)|pour (?:confirmer|r[ée]server|garantir|valider|bloquer|s[ée]curiser|garder) (?:ta|votre|sa|la) place|para (?:confirmar|reservar|asegurar|garantizar|guardar) (?:tu|su|la) (?:plaza|lugar|puesto)|para (?:confirmar|reservar|garantir|assegurar|guardar) (?:a (?:sua |tua )?|o (?:seu |teu )?|sua |tua |seu |teu )?(?:vaga|lugar)|um (?:deinen|ihren|den|seinen) platz zu (?:sichern|best[äa]tigen|reservieren|halten)|чтобы (?:подтвердить|забронировать|закрепить|сохранить) (?:сво[её] |за собой )?место|ل(?:تاكيد|حجز|ضمان) (?:مكانك|مكانه|المكان|حجزك))'.$end;
        // An amount or a currency on its own is not a warning sign: a salary in an offer ("Salaire 300 000 F") or a
        // photographer's price ("25 000 F") is normal. It counts only when the same text also asks to pay or send
        // ($request); the $money words (fee, pay, frais, mobile money…) count on their own, with or without an amount.
        $amount = [
            // "$500", "500 €", "50 000 F", "1 500 000 GNF", "200 naira", "1000 рублей", "500元", "150 000 FCFA"
            '(?:[$€£₦₵₽¥]|us\$|r\$) ?[0-9]',
            '[0-9] ?(?:[$€£₦₵₽¥]|euros?|eur|usd|dollars?|d[óo]lar(?:es)?|francs?|xof|xaf|ghs|ngn|kes|ksh|shillings?|zar|rands?|mad|dzd|tnd|egp|gnf|cdf|gbp|dirhams?|dinars?|reais|kwanzas?|naira|cedis?|руб\p{L}*|долл\p{L}*|евро|франк\p{L}*|دولار|يورو|فرنك|درهم|دينار|جنيه|نايرا)'.$end,
            '[0-9] ?(?:元|美元|欧元|块钱)',
            $b.'(?:[0-9]{1,3}(?:[ .,][0-9]{3})+|[0-9]{3,}) ?f(?![\p{L}\p{N}])',
            'f ?cfa|'.$b.'cfa'.$end.'|'.$b.'кфа'.$end.'|'.$b.'(?:naira|cedis?)'.$end.'|فرنك افريقي|مبلغ|非洲法郎',
            // B89: naira written "N50,000"; an amount in words before a currency ("20 mille francs", "2 millions de FCFA").
            $b.'n[0-9]{1,3}(?:,[0-9]{3})+(?![0-9])',
            '[0-9] ?(?:mille|mil|thousand|tausend|millions?|mill[oó]n(?:es)?|milh[ãa]o|milh[õo]es|тысяч\p{L}*|тыс|миллион\p{L}*|الف|الاف|مليون) (?:de |d[\'’] ?)?(?:francs?|f|f ?cfa|cfa|euros?|dollars?|naira|cedis?|reais|руб\p{L}*|долл\p{L}*|евро|دولار|يورو|فرنك|درهم|دينار|جنيه)'.$end,
            self::WORDS_AMOUNT,
        ];
        // Words asking to pay or send, that count only together with an amount ("send", "envoyez", "cuota", "переведите"…).
        $request = [
            // French
            $b.'envo[yi]\p{L}*|'.$b.'transf[ée]r(?:er|ez|e)'.$end.'|'.$b.'vers(?:er|ez|e|ement)'.$end.'|'.$b.'r[ée]gl(?:er|ez)'.$end,
            // English
            $b.'(?:send|transfer|wire|bring)'.$end,
            // Spanish and Portuguese ("transferido": transfer news, not a request; "tarifa": a photographer's price, B85)
            $b.'(?:env[íi](?:a|e|en|em|ar|ad|as|ame|anos)|mand(?:a|e|en|em|ar|ad|ame)|transfier(?:a|e|en)|transfir(?:a|am)|transferir|deposit(?:a|e|en|em|ar))'.$end,
            $b.'(?:cuota|comisi[óo]n|matr[íi]cula|taxa|comiss[ãa]o)'.$end,
            // German ("du zahlst vorher 100 €", B93)
            $b.'(?:send(?:en|e|et)|schick(?:en|e|t)|zahlst)'.$end,
            // Russian ("закинь", B89; not "перевели", transfer news)
            '(?:отправ|перевед|переве(?!л)|перечисл|скин|вышл|пришл|закин)\p{L}*|'.$b.'(?:сбор|комисси|внес|внест)\p{L}*',
            // Chinese ("费用" alone is a price, B85)
            '发给|转给|汇给|寄给|打给|转到|打到',
            // Arabic (Egyptian "تبعت", B89)
            'ارسل|ابعث|ابعت|تبعت|تبعث|ترسل|حولوا|عمول[ةه]',
        ];
        $money = [
            // French
            'frais',
            'pay(?:er|ez|é|ée|ement)'.$end,
            'paiement',
            'd[ée]p[ôo]t',
            'cotisation',
            // B89: "Inscription payante : 5000", "L'essai est payant" (not "Entrée payante" for a match, nor "n'est pas payant")
            $b.'(?:inscription|essai|test|d[ée]tection|s[ée]lection|participation)s? (?:est |sont )?payant(?:e|es|s)?'.$end,
            // B90: French "une caution" (a deposit), not English "Caution: the pitch is wet".
            $b.'(?:une|la|de|d[\'’] ?|sa|votre|ta|ma|en|pour|comme|petite) caution'.$end.'|'.$b.'caution(?: (?:money|deposit|fee)'.$end.'| ?:? ?[0-9]| de [0-9])',
            'envoy(?:er|ez|e) (?:de l[\'’]argent|l[\'’]argent)',
            'virement',
            'transf[ée]r(?:er|ez|e)? (?:de l[\'’]argent|d[\'’]argent|l[\'’]argent)',
            '(?:en esp[èe]ces|argent liquide|transcash|coupons? pcs|neosurf|carte cadeau)',
            // English
            $b.'fees?'.$end,
            $b.'pay(?:ing|ment)?'.$end,
            'deposit',
            'send (?:(?:us|me|him|her|the) )?(?:money|cash|[$€£])',
            '(?:wire|bank|money) transfer|wire (?:the )?money|transfer (?:the )?(?:money|fee|funds)',
            // B90: "cash" next to a payment, not a player called Cash ("Matty Cash"); also before an amount ("Cash 50 000 F
            // before the trial", as "Momo 50 000"; not a salary). B89: iTunes and other gift cards.
            $b.'cash ?app'.$end.'|'.$b.'cash (?:prize|only|payment|money|deposit|transfer|reward|bonus)'.$end.'|'.$b.'(?:in|pay|paid|bring|send|en|payer|payez|pagar|paga|pague|em) cash'.$end.'|[0-9] ?(?:[$€£₦₵₽¥]|k|f|f ?cfa|cfa|euros?|dollars?|naira|cedis?)? cash'.$end.'|'.$b.'cash ?[:=]|'.$b.'cash (?:[$€£₦₵₽¥] ?)?'.$bare.$notSalary,
            'prize money|gift ?card|itunes|(?:apple|google ?play|steam|amazon) ?(?:store )?(?:gift )?cards?|bitcoin|crypto|usdt|binance|paypal|skrill',
            // Spanish
            $b.'pag(?:ar|ue|uen|a|as|an|o|ando|ad)'.$end,
            '(?:cuota|tarifa|gastos) de (?:inscripci[óo]n|registro|participaci[óo]n|prueba|tr[áa]mite|tramitaci[óo]n|gesti[óo]n|visado)',
            'dep[óo]sito|fianza|transferencia bancaria',
            '(?:env[íi]\p{L}*|mand\p{L}*|transfier\p{L}*) (?:\p{L}+ )?dinero',
            // Portuguese
            $b.'pag(?:ar|ue|uem|a|as|am|o|amento|ando)'.$end,
            'taxa de (?:inscri[çc][ãa]o|candidatura|registo|registro|participa[çc][ãa]o|teste|processamento)',
            'cau[çc][ãa]o|transfer[êe]ncia banc[áa]ria|mensalidade|multicaixa',
            '(?:envi\p{L}*|mand\p{L}*|transfir\p{L}*) (?:\p{L}+ )?dinheiro',
            // German (B89: "Vorkasse", "Bearbeitungskosten", "200 Euro mitbringen")
            'bezahl|zahlung|zahlen sie|geb[üu]hr|[üu]berweis|kaution|anzahlung|bargeld|vorkasse|vorauszahlung|(?:bearbeitungs|verwaltungs|vermittlungs|anmelde|registrierungs)kosten',
            'geld (?:senden|schicken)|(?:senden|schicken) sie (?:\p{L}+ )?geld',
            '[0-9] ?(?:€|euros?|eur|\$|dollars?|franken|chf)(?: \p{L}+){0,2} mit(?:zu)?bringen'.$end,
            // Russian (B89: "Стоимость просмотра", "задонатить"; B229: "Скинь … на Сбер", to a Sberbank card)
            'оплат|заплат|плат[её]ж|взнос|залог|депозит|наличн|задонат|'.$b.'на сбер\p{L}*',
            'регистрационн\p{L}* сбор|стоимост\p{L}* (?:просмотр|участи|регистрац|тестирован)\p{L}*',
            '(?:отправ|перевед|переве|скин|вышл|пришл)\p{L}* (?:\p{L}+ )?(?:деньг|денег|сумм)|денежн\p{L}* перевод|перевод\p{L}* денег',
            // Arabic (alef forms are written "ا": see normalizeText; B89: "سعر الاختبار", the price of the trial)
            'ادفع|تدفع|يدفع|الدفع|دفع (?:رسوم|مبلغ|المال)|رسوم|حوال[ةه]|تحويل (?:مالي|الاموال|المال|الفلوس|مبلغ)',
            'فلوس|اموال|عربون|كاش|ويسترن|موني ?جرام|اورنج موني|اورانج موني|(?:سعر|ثمن|تكلف[ةه]) (?:الاختبار|التجرب[ةه]|التسجيل|الاشتراك)',
            // Chinese (B89: "发个红包", "转我300", "试训需要500元", "给我500元")
            '付款|支付|缴费|缴纳|交费|报名费|试训费|测试费|注册费|手续费|中介费|押金|保证金|定金|订金|转账|汇款|打款|打钱|西联|现金|奖金|速汇金',
            '发(?:个|一个|一下)红包|红包 ?[0-9]|(?:转|汇)(?:我|给我)[0-9]{2,}|(?:试训|测试|报名|注册|训练营|考察)(?:需要|要|得|须|必须)(?:交|付|缴)?[0-9][0-9,.]* ?(?:元|块|美元|欧元|万)|给我[0-9][0-9,.]* ?(?:元|块|美元|欧元|万)',
            // Transfer services and mobile money (B90: "Momo" only as the payment, not a player called Momo; B229: Wari, Bizum)
            'western ?union|money ?gram|ria money|world ?remit|remitly|taptap ?send|lemfi|express union|'.$b.'(?:par|via|by|sur|on|avec|with|en|por) wari'.$end.'|'.$b.'wari ?[:=]|'.$b.'bizum'.$end,
            // B228: "Momo" before an amount ("Momo 50 000", "Send it momo, 25k"), not before a minute, a goal count or an
            // age ("Goals: Momo 23'", "Momo 2 goals", "Momo 17 ans", "AS Momo 1990"). B227: "momo" / "cash" as a verb before
            // an amount ("Momo me 20k", "momo-moi 20 000 F", "Pls momo me the 50 cedis", "Momo 2 me 20k", "Cash me 20k"), and
            // right before an amount in words or a vague one ("momo me twenty thousand francs", "Momo me a small amount";
            // VERB_AMOUNT). B234: "Wave me", "Wari me", "OM me" ($toMe, $notAfterApostrophe).
            'mobile ?money|orange ?money|mtn ?momo|'.$b.'(?:par|via|by|sur|on|por|pelo|per|through|en|au|mon|ton|my|your|ur|son|votre|un|une|le|du|the) momo'.$end.'|'.$b.'momo (?:number|num[ée]ro|n[°º]|account|compte|wallet|code|pay|transfer|transfert)'.$end.'|'.$b.'momo ?(?:[:=]|\+[0-9])|(?:'.$b.'(?:momo[ ,]+|(?:momo|cash|wave|wari)'.$toMe.'(?: \p{L}+){0,2}[ :]+)|'.$notAfterApostrophe.'om'.$toMe.'[ :]+)'.self::AMOUNT.$notSalary.'|(?:'.$b.'(?:momo|cash|wave|wari)|'.$notAfterApostrophe.'om)'.$toMe.'[ :]+'.self::VERB_AMOUNT.$notSalary.'|m-?pesa|airtel money|moov money|free money|ecocash|flooz|'.$b.'t-?money'.$end.'|wizall',
            // B229: Orange Money written "OM" ("Fais un OM de 25 000 au coach"; not the club "l'OM")
            $b.'(?:un|ton|mon) om de [0-9]|'.$b.'(?:fais|faites|fait|envoie|envoyez|envoi)(?:-moi| moi)? un om'.$end,
            // B89: Wave, Senegal's main mobile money ("Fais-moi un Wave de 10 000", "Wave : 77 …")
            'wave (?:money|mobile)|(?:par|via|by|sur|on|por|pelo|per|через|عبر) wave'.$end.'|'.$b.'(?:un|le|ton|mon|ce|via|par) wave de [0-9]|'.$b.'wave(?:-moi| moi)'.$end.'|'.$b.'(?:fais|faites|fait|envoie|envoyez|envoi)(?:-moi| moi)? (?:un |le )?wave'.$end.'|'.$b.'wave ?[:=] ?\+?[0-9]',
            // B84: a request to pay or send right before an amount without a currency ("verser 20 000", "Envoie-moi
            // 50 000", "Send 50k", "Кинь 500", "حول 5000"); in Chinese with 元/块 ("先交500元", "转500元给我"). B91: also
            // someone who takes, asks or charges an amount ("Le club prend 50 000 F", "El club cobra 200 euros"). B229: also
            // "Règle 25 000 F".
            $b.'(?:vers(?:er|ez|e)|envoi(?:e|es)?|envoy(?:er|ez|ons)|pa(?:ie|ye|yez|yer)|d[ée]pos(?:e|ez|er)|transf[ée]r(?:e|ez|er)|r[éèe]gl(?:e|ez|er)|prend(?:s|ent|re)?|demand(?:e|es|ent|er)|exig(?:e|es|ent|er)|r[ée]clam(?:e|es|ent|er)|send|pay|transfer|wire|drop|deposit|takes?|charges?|asks?(?: for)?|demands?|env[íi](?:a|e|en|ar|ame)|mand(?:a|e|en|ar|ame)|pag(?:a|ue|uen|ar)|abon(?:a|e|en|ar)|ingres(?:a|e|en|ar)|deposit(?:a|e|en|ar)|transfier(?:a|e|en)|transfir(?:a|am)|cobr(?:a|an|am|ar|o)|pid(?:e|en)|ped(?:e|em)|exig(?:e|en|em)|adelant(?:a|ar|e|en|ad|as)|adiant(?:a|ar|e|em)|[üu]berweis(?:e|en|t)|schick(?:e|en|t)?|sende|senden|verlang(?:t|en)|nimmt|nehmen|перевед\p{L}*|переве(?:ди|дите)|скин\p{L}*|кин(?:ь|ьте)|закин\p{L}*|задонат\p{L}*|отправ\p{L}*|внес(?:и|ите|ти)|заплат\p{L}*|оплат\p{L}*|бер[её](?:т|м)|берут|возьм(?:ёт|ет|ут)|требу(?:ет|ют)|прос(?:ит|ят)|حول|حولي|حولوا|ارسل|ارسلي|ابعث|ابعت|ادفع|تحويل|ياخذ|ياخذون|يطلب|يطلبون)(?:[ -](?:me|moi|nous|us|him|her|lui|leur|mir|uns|мне|нам|لي))? '.$bare.$notSalary,
            '(?:交|转|付|打|汇|充|收取?)(?:我|给我)?[0-9][0-9,.]* ?(?:元|块|美元|欧元|万)',
            // B84: a contribution, charge, cost or phone credit with an amount ("Participation de 25 000 F", "processing
            // cost 100$", "Top up my airtime with 5000"; B89: "charges of N50,000").
            $b.'(?:participation|participa[çc][ãa]o|contribution|contribu(?:e|er|ez|te|ir)|contribuci[óo]n|contribui[çc][ãa]o|aporte|beitrag|unkosten|charges?|costs?|airtime|cr[ée]dit|recharge|top ?up|مساهم[ةه])'.$end.'(?:[ :]+\p{L}+){0,3}[ :]+(?:[$€£₦₵₽¥] ?|n)?'.$bare.$notSalary,
            // B89: the registration with an amount ("Registration is 20k naira", "Inscription : 25 000 F"; "Inscription de
            // 25 000 F" only at the start of a sentence, not "Le club paie l'inscription de 25 000 F"); "remit the sum of
            // 50,000"; giving an amount when it is a duty or asked for ("You must give 30 000 F", "Faut donner 30 000 F",
            // "Give me 30 000"), not "the club will give 100 000 F to the winner".
            $b.'(?:registration|inscription|inscripci[óo]n|inscri[çc][ãa]o|anmeldung|registrierung|регистраци\p{L}*)'.$end.'(?: fees?)?(?: (?:is|est|es|é|ist|costs?|co[ûu]te|cuesta|custa|kostet|стоит)(?: (?:of|de|von))?)?[ :]+(?:[$€£₦₵₽¥] ?|n)?'.$bare.$notSalary.'|(?:^|[.!?:;\n] ?)(?:registration|inscription|inscripci[óo]n|inscri[çc][ãa]o|anmeldung|registrierung) (?:of|de|von) (?:[$€£₦₵₽¥] ?|n)?'.$bare.$notSalary,
            $b.'remit(?:s|ted)?(?: \p{L}+){0,3} (?:[$€£₦₵₽¥] ?|n)?'.$bare.$notSalary,
            $b.'(?:(?:must|have to|has to|need to|needs to|should|faut|dois|doit|devez|devras|devrez|hay que|tienes que|tiene que|tienen que|debes|debe|deben|tem que|tens que|t[êe]m que|precisa|precisas|precisam|нужно|надо|должен|должна|должны)(?: \p{L}+)? (?:give|donner|dar|geben|дать|отдать)|(?:give|donne|donnez|gib|gebt|дай|дайте)[ -](?:me|moi|nous|us|mir|uns|мне|нам))(?: \p{L}+){0,2} (?:[$€£₦₵₽¥] ?)?'.$bare.$notSalary,
            // B89: French "paie" as an order (at the start of a sentence, also after "pour rejoindre le club": "rejoindre le
            // club" is taken out first) or after "tu", then what is paid and an amount ("Paie l'inscription de 25 000 F",
            // "Pour rejoindre le club paie l'inscription de 25 000 F", "tu paies ta place 20 000 F"); not "Le club paie
            // l'inscription de 25 000 F" (the club pays) nor a salary ("Paie mensuelle de 300 000 F").
            '(?:(?:^|[.!?:;,\n]) ?(?:pour |afin de )?|'.$b.'(?:tu|toi) )pa(?:ie|ies|ye|yes) (?:l[\'’] ?|(?:la|le|les|ton|ta|tes|votre|vos|un|une|des|ce|cet|cette|ces) )(?!(?:salaire|mois|mensu)\p{L}*)[\p{L}\'’-]+(?: [\p{L}\'’-]+){0,2} (?:[$€£₦₵₽¥] ?)?'.$bare.$notSalary,
            // B84: an amount for the trial, the file or the registration ("Kosten von 200 Euro für die Probe"); B229: to
            // confirm a place ("Only 15 000 F to confirm your place"). Only the last 3 digits of a long number are read (same
            // matches as "[0-9]{3,}" or "12 000"; B92). The amount in words is an entry of its own (as in offerChecker.ts,
            // where it is read only when a currency in words is in the text; B230).
            '(?:[0-9]{3}|[0-9] ?(?:[$€£₦₵₽¥]|euros?|eur|usd|dollars?|naira|f ?cfa|cfa|francs?|f'.$end.')|[$€£₦₵₽¥] ?[0-9]+)'.$purpose,
            self::WORDS_AMOUNT.$purpose,
            // B229: an amount with a currency right before "registration" ("Salary paid only after the 50 000 F
            // registration"; "150 registration forms" is a count). B236: also "50k", in words, the plural, "sign-up",
            // "enrolment", and the registration in the other languages with the amount before or after it ("les 50 000 F
            // d'inscription", "l'inscription de 50 000 F", "Anmeldung für 50 000 F", "регистрации за 50 000 F", "التسجيل
            // بمبلغ 50 000 فرنك"). B235: not "U17 F registration" (CURRENCY_AMOUNT), nor one that is not needed or a bonus
            // (REGISTRATION_NOT_ASKED); one a club pays and a denied one are taken out first (registrationNotSigns()). B246:
            // also "registration for 50 000 F" (B250: "inscription pour"), the Arabic "التسجيل بـ 50000 فرنك" and a bare amount right after "التسجيل".
            $b.'(?:'.self::CURRENCY_AMOUNT.' (?:d[\'’] ?|de (?:l[\'’] ?)?)?'.self::REGISTRATION.$end.'|'.self::REGISTRATION.' (?:(?:of|for|pour|de|à|a|für|von|über|за|в|بمبلغ|بقيمة|مقابل) |بـ ?|ب ?|(?<=التسجيل ))'.self::CURRENCY_AMOUNT.')'.self::REGISTRATION_NOT_ASKED,
            // Brazilian Pix transfers and "une petite enveloppe" (a bribe).
            $b.'(?:um|o|no|via|por|de|faz|fazer|manda|mande) pix'.$end.'|'.$b.'pix de [0-9]|chave pix|petite enveloppe',
            // An amount together with a request to pay or send ($amount and $request above, anywhere in the text).
            '^(?=[\s\S]*(?:'.implode('|', $amount).'))(?=[\s\S]*(?:'.implode('|', $request).'))',
        ];
        // 2026-12-29 (manual): more words in Spanish, Portuguese, German, Russian, Chinese and Arabic for the same signs
        // (offerChecker.ts MONEY_MORE_AT_WORD and MONEY_MORE, same strings). A pattern of its own: $money is close to the
        // PCRE size limit. The alternatives read at the start of a word are one group after a single $b (three times faster).
        $moneyMoreAtWord = [
            // Spanish and Portuguese: fees for the licence, the visa, the agent or the papers (not "taxa de transferência");
            // the price of the trial or the registration with an amount; a bank deposit or money order (not "haz un giro");
            // sending or advancing the money or the amount.
            'tasas? (?:de |del |de la |para (?:el |la )?)?(?:inscripci[óo]n|registro|participaci[óo]n|prueba|tr[áa]mites?|tramitaci[óo]n|gesti[óo]n|visado|visa|licencia|agente|representante|solicitud|fichaje|documentaci[óo]n)'.$end,
            '(?:cuotas?|tarifas?|gastos) (?:de |del |de la |para (?:el |la )?)(?:visa|licencia|agente|representante|intermediario|solicitud|fichaje|documentaci[óo]n|papeles|pasaporte)'.$end,
            'taxas? (?:de |do |da |para (?:o |a ))(?:visto|licen[çc]a|agente|empres[áa]rio|procurador|documenta[çc][ãa]o|documentos|passaporte|avalia[çc][ãa]o)'.$end,
            '(?:honor[áa]rios|comisi[óo]n|comiss[ãa]o) (?:del?|do|da|para (?:el|la|o|a)) (?:agente|representante|intermediari[oa]|empres[áa]rio|procurador|m[áa]nager)'.$end,
            '(?:precio|coste|costo|pre[çc]o|custo)s? (?:de (?:la |el |a |o )?|del |da |do )(?:prueba|inscripci[óo]n|licencia|registro|teste|inscri[çc][ãa]o|licen[çc]a|avalia[çc][ãa]o)(?: \p{L}+){0,2}[ :]+(?:[$€£] ?)?[1-9]',
            '(?:prueba|inscripci[óo]n|licencia|teste|inscri[çc][ãa]o|licen[çc]a) (?:cuesta|vale|custa|costar[áa]|custar[áa])(?: \p{L}+){0,2} (?:[$€£] ?)?[1-9]',
            '(?:haz|haga|hagan|hacer|hazme|hacerme|realiza|realice|realizar|efect[úu]a|efect[úu]e) (?:un |el )?ingreso'.$end,
            'giro (?:postal|bancario|telegr[áa]fico)'.$end,
            '(?:env[íi]|mand|transfier|transfir|deposit|adelant|adiant)\p{L}* (?:\p{L}+ )?(?:dinero|dinheiro|importe|monto|cantidad|valor|quantia|montante)'.$end,
            // German: an amount to pay or send after "musst", "bitte"…; the price of the trial or the licence with an amount;
            // the agent's commission.
            '(?:musst|m[üu]ssen|muss|sollst|sollen|bitte)(?: \p{L}+){0,3} (?:[$€£] ?[0-9]+|[0-9]+(?:[ .,][0-9]{3})* ?(?:€|euros?|eur|\$|dollars?|franken|chf|f ?cfa|cfa|f)'.$end.')(?: \p{L}+){0,2} (?:be|ein|an)?(?:zahlen|[üu]berweisen|schicken|senden)'.$end,
            '(?:das |die |der )?(?:probetraining|probespiel|probewoche|sichtung|lizenz|anmeldung|registrierung|teilnahme|vermittlung)\p{L}* kostet(?: \p{L}+){0,2} (?:[$€£] ?)?[1-9]',
            'kosten (?:f[üu]r|des|der) (?:das |die |den )?(?:probetraining|probespiel|probewoche|sichtung|lizenz|anmeldung|registrierung|teilnahme|vermittlung|berater|spielerberater)\p{L}*(?: \p{L}+){0,2}[ :]+(?:[$€£] ?)?[1-9]',
            'provision (?:f[üu]r|an|des|der) (?:den |die |das )?(?:berater|agent|vermittl|spielerberater)\p{L}*',
            // Offer checker follow-ups (2026-12-29, manual): the visa costs on their own ("Kosten für das Visum", "Стоимость
            // визы"); the club paying them is taken out first (registrationNotSigns()).
            'kosten (?:f[üu]r|des|der) (?:das |die |den )?(?:visum|visa|visums)'.$end.'|(?:visa|visum)s?kosten'.$end,
            'стоимост\p{L}* (?:оформлени\p{L}* )?виз(?:а|ы|е|у)?'.$end,
            // Russian: money sent to a card or a wallet, payment services, the price of the trial with an amount, a fee for the
            // trial or the papers, the agent's commission.
            'кин(?:ь|ьте)(?: \p{L}+){0,2} на (?:карт(?:у|очку)|кошел[её]к|сч[её]т)'.$end,
            '(?:по|через) сбп'.$end,
            'qiwi'.$end,
            '(?:просмотр|участие|регистрация|оформление|тестирование|лицензия)\p{L}* сто(?:ит|ят|ить)(?: \p{L}+){0,2} (?:[$€£₽] ?)?[1-9]',
            'сбор\p{L}* за (?:просмотр|оформлени|регистрац|участи|тестировани|лицензи)\p{L}*',
            'комисси\p{L}* (?:агент|посредник|менеджер)\p{L}*',
        ];
        $moneyMore = [
            $b.'(?:'.implode('|', $moneyMoreAtWord).')',
            // Read anywhere: German compounds, Russian verbs of sending with their prefixes, payment services.
            '(?:vermittlungs|berater|agenten|makler)provision',
            '(?:перевед|переве(?!л)|перечисл|скин|закин|отправ|пополн)\p{L}*(?: \p{L}+){0,2} на (?:карт(?:у|очку)|кошел[её]к|сч[её]т)'.$end,
            'киви ?кошел\p{L}*|yoomoney|юmoney|юмани|яндекс ?[.-]? ?деньг\p{L}*|золот\p{L}* корон\p{L}*',
            // Chinese (no spaces): fees for the visa, the agent, a service or the training (not "签证费用", the club's costs),
            // "交钱", "转钱", Alipay, money put on a bank card, "需要费用2000元".
            '签证费(?!用)|经纪人?费|代理费|服务费|培训费|材料费|办证费|推荐费|介绍费|考察费|交钱|转钱|支付宝|(?:打|转|汇|存)(?:到|进|入)(?:我的?|你的?)?(?:银行卡|账户|账号|卡上|卡里)|(?:需要?|要|须|必须|得)先?(?:交|付|缴|支付)?费用 ?[0-9]',
            // Arabic: costs of the registration, the trial, the visa or the papers, the agent's commission, a bank transfer,
            // mobile money, M-Pesa, an advance payment.
            'مصاريف (?:ال)?(?:تسجيل|اختبار|تجرب[ةه]|فيزا|تاشير[ةه]|ملف|وكيل|اوراق|معامل[ةه])|عمول[ةه] (?:ال)?(?:وكيل|وسيط|مدير)|تحويل بنكي|موبايل موني|ام ?بيسا|دفع[ةه] (?:مقدم[ةه]|اولي[ةه])',
        ];
        $privateContact = [
            // WhatsApp, also misspelt ("whatsap", "watsapp", "wats app", "whats-app", "wasap", "wapp", "WA me"), and its
            // local names. Latin app names also match when glued to Chinese or Arabic text ($bl, $endl; B84). B89: "wtsp",
            // "wsp", "ouatsap", "wotsap", "وات ساب", "wатсап" (Latin w).
            $bl.'(?:w+h*|ou)[aoe]*t*[\'’]?s+[ -]?a+p+'.$endl.'|'.$bl.'wh?at+ap+'.$endl.'|'.$bl.'(?:wh?tsp|wsp)'.$endl.'|'.$bl.'gu?asap|zapzap|(?:pelo|no|via|por) zap'.$end.'|'.$bl.'wapp'.$endl.'|'.$bl.'wa (?:me|moi)'.$endl.'|'.$bl.'(?:on|sur|via|par|por|pelo|em|auf|by) wa(?![a-z.])',
            'واتس|وتساب|واتزاب|وات ساب|[wв]а[тц]+с?ап|вотс?ап',
            // Telegram, Signal, imo, Viber, WeChat ("vx", "加微", "绿泡泡"), QQ ("扣扣"), LINE, Skype, KakaoTalk ("Referee
            // signal: offside" and "Imo 2019" are not apps: see notSigns() and the 6 digits after imo or signal, B85);
            // "飞机号" (B89)
            't[eé]l[eé]?[gq]r[a]m|телеграм|телег[аеиуо]'.$end.'|'.$b.'(?:в|на) (?:тг|инсте)'.$end.'|ت[ي]?ل[ي]?[غجكق]رام|电报|飞机号|纸飞机',
            'signal ?(?:app|:|\+?[0-9](?:[ .-]?[0-9]){5,})|'.$b.'(?:on|sur|via|par|by|en|no|em|auf|per|por) (?:signal|imo)'.$end.'|'.$b.'imo ?(?:app|:|\+?[0-9](?:[ .-]?[0-9]){5,})|ايمو',
            'v[iy]ber|فايبر|вайбер|wechat|weixin|微信|'.$bl.'vx'.$endl.'|v信|薇信|加微|加v'.$endl.'|绿泡泡|'.$bl.'qq'.$endl.'|扣扣',
            $bl.'line(?: ?id| app)? ?:|'.$bl.'line (?:id|app)'.$endl.'|'.$bl.'skype'.$endl.'|скайп|سكايب|kakao',
            // Instagram, Snapchat, TikTok, Facebook, Messenger, VK
            'instagram|insta ?[:@]|'.$b.'ig ?:|snapchat|snap ?[:@]|tik ?tok|'.$bl.'messenger'.$endl.'|抖音|انستغرام|انستقرام|انستجرام|انستا|سناب|تيك ?توك|инстаграм|инсту|'.$b.'инста'.$end.'|снапчат|тик-?ток',
            'facebook|'.$bl.'fb'.$endl.'|фейсбук|'.$b.'фб'.$end.'|فيسبوك|فيس بوك|脸书|'.$bl.'vk(?:ontakte)?'.$endl.'|вконтакт|'.$b.'вк'.$end,
            // "DM me", "in my DMs", "on insta", "écris-moi sur insta", "напиши в личку", "私信我"; B89: "PM me", "Inbox me",
            // "MP-moi", "per DM", "per PN", "al DM" (football positions "in DM or CM" are taken out first: notSigns()),
            // Brazilian "me chama no direct" (Instagram's direct messages; not "no direct flight"), "on the gram" (Instagram)
            $bl.'(?:dm|inbox|mp)[ -](?:me|moi)'.$endl.'|(?:^|[^a-z0-9 ]|[^0-9 ] )pm[ -](?:me|moi)'.$endl.'|'.$bl.'(?:my|mes|en|par|in|by|via|por|em|per|al) dms?'.$endl.'|'.$bl.'per pn'.$endl.'|'.$bl.'(?:on|sur|en|via|par|no|na|em|auf|by|por|pelo) (?:insta|ig|fb|snap|vk|tg)'.$endl.'|'.$b.'(?:en|par) mp'.$end.'|'.$b.'(?:por|al) (?:md|privado)'.$end.'|'.$b.'no (?:pv|privado)'.$end.'|в личк|'.$b.'в лс'.$end.'|私信|私聊|علي الخاص|راسلني خاص',
            // B229: "Écris-moi en privé", "Schreib mir privat" (as "DM me")
            $b.'(?:[ée]cri[st]|[ée]crivez|[ée]crire|contacte|contactez|contacter|parle|parlez|viens|venez|envoie|envoyez)(?:[ -](?:moi|nous))? en (?:priv[ée]|mp|pv)'.$end.'|'.$b.'(?:schreib\p{L}*|kontaktier\p{L}*|meld\p{L}*)(?: (?:mir|uns|dich|sich))? privat'.$end,
            $b.'(?:chama|chame|chamar|manda|mande|mandar|fala|fale|falar|escreve|escreva|envia|envie|me)(?: \p{L}+)? (?:no|pelo|por) direct'.$end.'|'.$b.'(?:on|via|by|sur) the gram'.$end,
            // 2026-12-29 (manual): talking outside the site, private messages (offerChecker.ts, same strings).
            'fuera de (?:la |esta )?(?:plataforma|web|aplicaci[óo]n|app|contactfoot)|fora d[ao] (?:plataforma|site|aplicativo|aplica[çc][ãa]o|app|contactfoot)|au(?:ß|ss)erhalb (?:der |von |dieser )?(?:plattform|website|app|contactfoot)|outside (?:of )?(?:the |this )?(?:platform|app|contactfoot)|en dehors (?:de la plateforme|de l[\'’] ?app\p{L}*|de contactfoot)|hors (?:de la )?plateforme',
            'privatnachricht|личн\p{L}* (?:сообщени|переписк)\p{L}*|вне (?:сайта|платформы|приложения|contactfoot)|в обход (?:сайта|платформы|contactfoot)',
            '私下(?:联系|交易|沟通|聊|转账|付款|见面)|加我(?:好友|电话|手机)|(?:站外|平台外)(?:联系|交易|沟通)',
            'خارج (?:ال)?(?:موقع|منص[ةه]|تطبيق)|كلمني (?:علي )?(?:ال)?خاص|'.$b.'(?:في|ع) الخاص',
            // Free email addresses
            $b.'(?:gmail|yahoo|hotmail|ymail|proton ?mail)|@outlook\.|@icloud\.|@live\.|جيميل|جي ميل|هوتميل|ياهو',
        ];
        $visa = [
            'visa (?:garanti(?:e|s|es)?|assuré(?:e|s|es)?)'.$end.'|guaranteed visa|visa guaranteed',
            // B89: "100% visa success", "visa 100% garanti"; not "visa 100% pris en charge" (paid by the club)
            '100 ?% (?:de |du )?(?:visa|visado|visto|visum) (?:garanti|guarantee|assur|success|r[ée]ussi|approv|aprobad|aprovad|s[uû]r|sure|segur|sicher)|(?:visa|visado|visto|visum) (?:à |a )?100 ?% (?:garanti|guarantee|assur|s[uû]r|sure|segur|garantiz|garantid|garantiert|sicher)',
            'visado (?:garantizado|asegurado)|visa garantizada|visto (?:garantido|assegurado)',
            'visum garantiert|garantiert\p{L}* visum',
            'гарантированн\p{L}* виз|виз\p{L}* гарантирован',
            // B234: up to two words between ($gap): "Guaranteed student visa", "The visa is guaranteed", "Visa étudiant
            // garanti", "Visado de estudiante garantizado", "Garantiertes Studentenvisum", "Studentenvisum garantiert".
            $b.'guarantee[ds]?(?: (?:you|your|him|her|them|a|an|the))*'.$gap.'visas?'.$end.'|'.$b.'visas?'.$gap.'guaranteed'.$end,
            $b.'(?:visas?|visados?|vistos?)'.$gap.'(?:garanti(?:e|s|es)?|garantizad[oa]s?|garantid[oa]s?)'.$end,
            'garantiert\p{L}*'.$gap.'\p{L}*visum|visum'.$gap.'garantiert'.$end,
            'гарантированн\p{L}*'.$gap.'виз|'.$b.'виз\p{L}*'.$gap.'гарантирован',
            // Offer checker follow-ups (2026-12-29): not after a negation ("不保证签证"); "Виза 100% будет".
            $zhNotNegated.'(?:保证签证|签证保证|包签证|包办签证|保签)',
            $b.'виз(?:а|у|ы|ой)?'.$ruForSure.'|'.$b.'100 ?% (?:будет|будешь|получишь|получите|получит|сделаем|оформим) (?:\p{L}+ )?виз(?:а|у|ы|ой)?'.$end,
            'تاشير[ةه] مضمون|ضمان التاشير|فيزا مضمون',
            // 2026-12-29 (manual): "Te garantizamos el visado", "Гарантируем визу", "نضمن لك التأشيرة", "包出签", "百分百出签".
            $guaranteeVerb.$gap.'(?:visas?|visados?|vistos?|\p{L}*visum|виз(?:а|у|ы|ой)?)'.$end,
            $arGuaranteeVerb.' (?:ال)?(?:تاشير[ةه]|فيزا)',
            $zhNotNegated.'(?:包|保证)(?:出签|过签|拿签)|(?:百分之?百|100 ?%) ?(?:能|可以)?(?:出签|拿到签证|过签)|签证包过',
        ];
        $contract = [
            'contrat (?:garanti(?:e|s|es)?|assuré(?:e|s|es)?)'.$end.'|signature (?:garantie|assurée)|guaranteed (?:contract|signing)|contract guaranteed',
            // "100%" only next to a promise ("100% sûr", "garanti à 100%"), not "I gave 100% in training"
            '100 ?% ?(?:garanti|guarantee|assur|sure|s[uû]r|segur|garantiz|garantid|garantiert|sicher|гарант|保证|مضمون)|(?:garanti|guaranteed|assur[ée]|garantizad|garantid|garantiert|гарантирован)\p{L}* (?:à |a |zu |на )?100 ?%|保证100 ?%|مضمون 100 ?%',
            'contrato (?:garantizado|asegurado|garantido)|fichaje garantizado|assinatura garantida',
            'vertrag garantiert|garantiert\p{L}* vertrag|vertragsgarantie',
            'гарантированн\p{L}* контракт|контракт гарантирован',
            // B234: up to two words between ($gap): "Guaranteed pro contract", "A pro contract is guaranteed", "Contrat pro
            // garanti", "Contrato profesional garantizado", "Garantierter Profivertrag", "Der Vertrag ist garantiert".
            $b.'guarantee[ds]?(?: (?:you|your|him|her|them|a|an|the))*'.$gap.'(?:contracts?|signing)'.$end.'|'.$b.'(?:contracts?|signing)'.$gap.'guaranteed'.$end,
            $b.'(?:contrats?|contratos?|fichajes?)'.$gap.'(?:garanti(?:e|s|es)?|garantizad[oa]s?|garantid[oa]s?)'.$end,
            'garantiert\p{L}*'.$gap.'\p{L}*vertr[äa]g|vertrag'.$gap.'garantiert'.$end,
            'гарантированн\p{L}*'.$gap.'контракт|'.$b.'контракт\p{L}*'.$gap.'гарантирован',
            // Offer checker follow-ups (2026-12-29): not after a negation ("不保证签约"); "Контракт 100% будет", "ضمان عقد".
            $zhNotNegated.'(?:保证合同|合同保证|保证签约|包签约)',
            $b.'контракт\p{L}*'.$ruForSure.'|'.$b.'100 ?% (?:будет|будешь|получишь|получите|получит|подпишешь|подпишете|подпишем) (?:\p{L}+ )?контракт\p{L}*',
            $arContractGuarantee,
            'عقد (?:احترافي )?مضمون|توقيع مضمون',
            // 2026-12-29 (manual): "Te garantizamos un contrato", "Wir garantieren dir einen Profivertrag", "نضمن لك عقد";
            // "Firma garantizada", "Contrato assegurado", "Profivertrag sicher", "عقد احتراف مضمون"; "百分百签约", "包进职业队".
            $guaranteeVerb.$gap.'(?:contrats?|contratos?|fichajes?|firmas?|assinaturas?|\p{L}*vertr[äa]g\p{L}*|контракт\p{L}*)'.$end,
            $b.'(?:contratos?|fichajes?|firmas?|assinaturas?)'.$gap.'(?:asegurad[oa]s?|assegurad[oa]s?|garantizad[oa]s?|garantid[oa]s?)'.$end.'|vertr[äa]ge? (?:ist |sind )?(?:dir |ihnen |euch )?sicher'.$end,
            $arGuaranteeVerb.' (?:ال)?عقد|عقد \p{L}+ مضمون',
            '(?:百分之?百|100 ?%) ?(?:能|可以)?(?:签约|签合同|拿到合同)|'.$zhNotNegated.'(?:包|保证)(?:进|进入)(?:职业队|一线队|欧洲|俱乐部|职业俱乐部)|'.$zhNotNegated.'(?:一定|肯定|绝对)(?:能|可以|会)(?:签约|签合同|签下)|'.$zhNotNegated.'保证签(?:合同|下)',
        ];
        $urgency = [
            'urgent|derni[eè]re chance|places limit[ée]es|avant (?:vendredi|lundi|mardi|mercredi|jeudi|samedi|dimanche|demain|ce soir)|aujourd[\'’]hui|imm[ée]diatement',
            'last chance|limited (?:places|spots|seats)|by (?:monday|tuesday|wednesday|thursday|friday|saturday|sunday|tomorrow|tonight)|'.$b.'today'.$end.'|right now|act now|immediately',
            '[úu]ltima oportunidad|plazas limitadas|antes del? (?:lunes|martes|mi[ée]rcoles|jueves|viernes|s[áa]bado|domingo|mañana)|hoy mismo|inmediatamente',
            '[úu]ltima oportunidade|vagas limitadas|at[ée] (?:segunda|ter[çc]a|quarta|quinta|sexta|s[áa]bado|domingo|amanh[ãa])|hoje mesmo|imediatamente',
            'dringend|letzte chance|begrenzte pl[äa]tze|bis (?:montag|dienstag|mittwoch|donnerstag|freitag|samstag|sonntag|morgen)|sofort|heute noch',
            'срочно|последний шанс|мест мало|количество мест ограничено|до (?:понедельника|вторника|среды|четверга|пятницы|субботы|воскресенья|завтра)|немедленно|сегодня же',
            '紧急|最后机会|名额有限|周[一二三四五六日]前|星期[一二三四五六日天]前|立即|马上|今天之内',
            'عاجل|فرص[ةه] اخير[ةه]|اخر فرص[ةه]|الاماكن محدود[ةه]|اماكن محدود[ةه]|قبل (?:الاثنين|الثلاثاء|الاربعاء|الخميس|الجمع[ةه]|السبت|الاحد|الغد)|فورا|حالا',
            // 2026-12-29 (manual): "Solo hoy", "Só hoje", "Nur heute", "Только сегодня", "仅限今天", "اليوم فقط"… (not "بسرعة").
            's[óo]lo (?:por )?hoy'.$end.'|date prisa|d[ée]nse prisa|cuanto antes|lo antes posible|[úu]ltimas plazas|pocas plazas|quedan (?:s[óo]lo )?[0-9]+ plazas',
            $b.'s[óo] (?:por )?hoje'.$end.'|o mais r[áa]pido poss[íi]vel|quanto antes|[úu]ltimas vagas|poucas vagas|restam (?:s[óo] )?[0-9]+ vagas',
            'nur (?:noch )?heute|beeil (?:dich|euch)|beeilen sie sich|so schnell wie m[öo]glich|schnellstm[öo]glich|nur noch (?:[0-9]+|wenige) pl[äa]tze|wenige pl[äa]tze|letzte pl[äa]tze',
            'только сегодня|поторопи\p{L}*|тороп(?:ись|итесь)|как можно (?:скорее|быстрее)|осталось (?:мало|всего|только) (?:[0-9]+ )?мест|последние места|успей(?:те)?'.$end,
            '仅限今[天日]|只限今[天日]|今[天日]截止|抓紧|尽快|名额不多|仅剩|只剩|先到先得|过时不候|赶快|赶紧',
            'اليوم فقط|فقط اليوم|في اسرع وقت|قبل فوات الاوان|(?:ال)?مقاعد محدود[ةه]|عدد (?:ال)?(?:مقاعد|اماكن) محدود|سارع(?:وا)?'.$end.'|لا تتاخر',
        ];
        $identity = [
            'passeport|passport|carte d[\'’]identit[ée]|pi[eè]ce d[\'’]identit[ée]|'.$b.'cni'.$end.'|id card|identity card|copy of your id|national id',
            'pasaporte|passaporte|documento de identi|bilhete de identidade|c[ée]dula',
            'reisepass|personalausweis|ausweiskopie|kopie (?:ihres|deines) (?:ausweises|passes)',
            'паспорт|удостоверени\p{L}* личности',
            '护照|身份证',
            'جواز (?:ال)?سفر|بطاق[ةه] (?:ال)?هوي[ةه]|الهوي[ةه] الوطني[ةه]',
            // 2026-12-29 (manual): DNI, BI, RG, CPF (not "bi-campeão"), a German ID or passport copy, "证件照", "صورة الهوية".
            $b.'dni'.$end.'|carn[ée]t? de identidad|documento nacional de identidad|'.$b.'(?:bi|rg|cpf)(?![\p{L}\p{N}-])',
            'ausweis(?:kopie|nummer|foto)|'.$b.'ausweis(?:es)?'.$end.'|pass(?:kopie|foto)',
            '证件(?:照|复印|扫描|号)',
            'صور[ةه] (?:ال)?(?:هوي[ةه]|بطاق[ةه]|جواز)|(?:ال)?بطاق[ةه] (?:ال)?شخصي[ةه]|رقم (?:ال)?هوي[ةه]|بطاق[ةه] (?:ال)?تعريف',
        ];
        // 2026-12-29: the parts written only in Chinese or Arabic letters are read only when the text holds such a letter
        // (one quick scan instead of a try at every place of a long Latin or Russian text: B92 times, same matches).
        // PHP only: the TS copy already tests its parts one by one behind their first words (alternatives()).
        $pattern = function (array $parts): string {
            $other = $hanOrArabic = [];
            foreach ($parts as $part) {
                foreach (self::topLevelParts($part) as $alternative) {
                    if (self::onlyHanOrArabic($alternative)) {
                        $hanOrArabic[] = $alternative;
                    } else {
                        $other[] = $alternative;
                    }
                }
            }
            if ($hanOrArabic !== []) {
                $other[] = '^(?=[\s\S]*?[\p{Han}\p{Arabic}])[\s\S]*?(?:'.implode('|', $hanOrArabic).')';
            }

            return '~'.implode('|', $other).'~u';
        };

        // One or more patterns per flag: a flag is found when one of them matches.
        return self::$rules = [
            'asks_for_money' => [$pattern($money), $pattern($moneyMore)],
            'guaranteed_visa' => [$pattern($visa)],
            'guaranteed_contract' => [$pattern($contract)],
            'private_contact' => [$pattern($privateContact)],
            'urgency' => [$pattern($urgency)],
            'identity_documents' => [$pattern($identity)],
        ];
    }

    /**
     * The top-level alternatives of a pattern part ("a|(?:b|c)" gives "a" and "(?:b|c)").
     *
     * @return list<string>
     */
    private static function topLevelParts(string $part): array
    {
        $parts = [];
        $current = '';
        $depth = 0;
        $inClass = false;
        for ($i = 0, $length = strlen($part); $i < $length; $i++) {
            $char = $part[$i];
            if ($char === '\\') {
                $current .= $char.($part[++$i] ?? '');

                continue;
            }
            if ($inClass) {
                $inClass = $char !== ']';
            } elseif ($char === '[') {
                $inClass = true;
            } elseif ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth--;
            } elseif ($char === '|' && $depth === 0) {
                $parts[] = $current;
                $current = '';

                continue;
            }
            $current .= $char;
        }
        $parts[] = $current;

        return $parts;
    }

    /**
     * Whether a pattern part is written only in Chinese or Arabic letters: outside escapes and [...] classes it has such
     * letters and no other letter or digit, so it matches only a text that holds one of them.
     */
    private static function onlyHanOrArabic(string $part): bool
    {
        $literals = (string) preg_replace('~\\\\[pPx]\{[^}]*\}|\\\\.|\[(?:\\\\.|[^\]\\\\])*\]~u', '', $part);

        return preg_match('~[\p{Han}\p{Arabic}]~u', $literals) === 1
            && preg_match('~[^\p{Han}\p{Arabic}\P{L}]|\p{N}~u', $literals) === 0;
    }

    /**
     * Warning signs in a text (checkMessage): flags in rule order, score 0-100, level, and whether it gives a phone
     * number, an email address, a link or a social media handle.
     *
     * @return array{flags: list<string>, score: int, level: string, outsideContact: bool}
     */
    public static function check(string $text): array
    {
        // "Contactfoot passport" is the site's player profile, and "My passport" its page: not identity documents.
        $normalized = (string) preg_replace(
            '~contactfoot[ -]?(?:passport|passeport|pasaporte|passaporte|pass)|(?:passport|passeport|pasaporte|passaporte|паспорт) contactfoot|(?:my|mon|mi|meu|mein|мой) (?:passport|passeport|pasaporte|passaporte|pass|паспорт)|我的护照|جوازي الرياضي~u',
            '',
            self::normalizeText(self::scanned($text)),
        );
        // The registration phrases taken out (B235), then the NOT_SIGNS ones, each time one space for each run of spaces
        // left (as in normalizeText).
        foreach ([self::registrationNotSigns(), self::notSigns()] as $phrases) {
            $normalized = (string) preg_replace('~ {2,}~', ' ', (string) preg_replace($phrases, ' ', $normalized));
        }
        $words = self::wordForm($normalized);
        $plain = self::withoutAccents($words);
        $flags = [];
        $score = 0;
        foreach (self::rules() as $flag => $patterns) {
            $found = function (string $text) use ($patterns): bool {
                foreach ($patterns as $pattern) {
                    if (preg_match($pattern, $text)) {
                        return true;
                    }
                }

                return false;
            };
            if ($found($normalized) || ($words !== $normalized && $found($words))
                || ($flag === 'private_contact' && (self::misspeltApp($words)
                    || ($plain !== $words && ($found($plain) || self::misspeltApp($plain)))))) {
                $flags[] = $flag;
                $score += self::WEIGHTS[$flag];
            }
        }
        $score = min(100, $score);

        return [
            'flags' => $flags,
            'score' => $score,
            'level' => $score >= 50 ? 'high' : ($score >= 20 ? 'medium' : 'low'),
            'outsideContact' => self::contactFound($normalized, $words),
        ];
    }

    /** The text gives a phone number, an email address, a link or a social media handle (offerChecker.ts hasOutsideContact). */
    public static function hasOutsideContact(string $text): bool
    {
        $normalized = self::normalizeText(self::scanned($text));

        return self::contactFound($normalized, self::wordForm($normalized));
    }

    /**
     * B92: the part of a text the rules read (offerChecker.ts scanned): texts in the apps have at most 5,000 characters;
     * a longer one is read as its first and last 5,000 characters, so a huge text cannot keep the server busy.
     */
    private static function scanned(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        if (mb_strlen($text, 'UTF-8') <= self::MAX_CHECKED) {
            return $text;
        }
        $half = intdiv(self::MAX_CHECKED, 2);

        return mb_substr($text, 0, $half, 'UTF-8')."\n".mb_substr($text, -$half, null, 'UTF-8');
    }

    /**
     * B85: "the club pays the trip" (the club pays, the reader is not asked to) and "Referee signal: offside" are not
     * warning signs: these phrases are taken out before the rules run (offerChecker.ts NOT_SIGNS, same strings). B91:
     * only when the club pays or covers something (travel, accommodation, kit…), also "paid by the club", "lo paga el
     * club"; "le club prend / cobra / берёт 50 000 F" and "club fee pay" stay. B90: football positions ("I play in DM",
     * "CB, FB"), "defensive line:", "frais" meaning fresh, advice not to pay, salary payments, a scholarship that covers
     * tuition.
     */
    private static function notSigns(): string
    {
        $end = self::END;

        return '~'.implode('|', [
            // B93: "to join the club", "pour rejoindre le club", "para entrar al club" are taken out first, so a request to pay
            // that follows ("To join the club pay the fees") is not read as "the club pays".
            self::JOIN_CLUB,
            // B95: bare English "club pay" only before things (travel, hotel, kit, visa…) and without an amount ("Our club pay
            // the travel"; "club pay fees 20000" stays a request).
            self::PAYER.'(?: (?!you|vous|tu|usted|ustedes|voc[êe]|du|sie|ты|вы|where|o[uù]|donde|onde|wo|где|fees?|frais|cuotas?|taxas?|tarifas?|geb[üu]hr|сбор|взнос)[\p{L}-]+)? (?:(?:pays|(?:will|would|shall|can|could|must|should|may|might|does|did) pay|payera|paiera|prend en charge|prendra en charge|covers|pagar[áa]|assume|asume|[üu]bernimmt|erstattet|versera|оплачивает|оплатит|платит|бер[её]т на себя|покрывает)(?:(?:[ \'’][\p{L}-]+){0,3}[ \'’](?:'.self::CLUB_PAYS_THINGS.'|'.self::CLUB_PAYS_COSTS.')|(?=[^.!?\n]{0,40}'.self::SALARY.'))|(?:(?:to|also|always) pay|paie|paye|paga|pagar|cubre|cobre|zahlt|bezahlt|verse)(?:(?:[ \'’][\p{L}-]+){0,3}[ \'’]'.self::CLUB_PAYS_FOR.'|(?=[^.!?\n]{0,40}'.self::SALARY.'))|(?:pay|cover)(?:[ \'’][\p{L}-]+){0,3}[ \'’]'.self::CLUB_PAYS_THINGS.'(?!'.self::CLUB_FEE_AMOUNT.'))',
            // B91: paid by the club ("payé par le club", "lo paga el club", "vom Verein bezahlt", "оплачивается клубом"); B90:
            // with the fees named first ("frais de scolarité couverts par l'université").
            '(?:frais|fees?|costs?|tuition|matr[íi]cula|gastos|despesas|propinas|mensalidades?|kosten)(?: (?:de |d[\'’] ?|du |des |of |da |do |das |dos )?[\p{L}\'’-]+){0,2} (?:(?:sont|est|seront|sera|is|are|will be|son|ser[áa]n?|s[ãa]o|ser[ãa]o|sind|werden) )?(?:pay[ée]e?s?|pris(?:es?)? en charge|couvert(?:e|s|es)?|rembours[ée]e?s?|financ[ée]e?s?|offert(?:e|s|es)?|paid(?: for)?|covered|funded|reimbursed|sponsored|pagad[oa]s?|cubiert[oa]s?|financiad[oa]s?|costead[oa]s?|pag[oa]s?|cobert[oa]s?|custead[oa]s?|bezahlt|[üu]bernommen|getragen|erstattet|finanziert) (?:par|by|por|pel[oa]|vom|von)(?: (?:le|la|l[\'’]|the|our|this|el|nuestr[oa]|est[ea]|o|a|der|dem|unser\p{L}*))? ?'.self::PAYER,
            '(?:pay[ée]e?s?|pris(?:es?)? en charge|couvert(?:e|s|es)?|rembours[ée]e?s?|financ[ée]e?s?|offert(?:e|s|es)?) par (?:le |la |notre |ce |cette |sa |l[\'’] ?)?'.self::PAYER.$end.'|(?:paid(?: for)?|covered|funded|reimbursed|sponsored) by (?:the |our |this |a |your )?'.self::PAYER.$end,
            '(?:(?:lo|la|los|las) )?(?:paga|pagan|pagar[áa]|cubre|financia) (?:el|la|nuestro|nuestra|este|esta) '.self::PAYER.$end.'|(?:pagad[oa]s?|cubiert[oa]s?|financiad[oa]s?|costead[oa]s?) por (?:el|la|nuestro|nuestra|este|esta) '.self::PAYER.$end,
            '(?:pag[oa]s?|pagad[oa]s?|cobert[oa]s?|custead[oa]s?|financiad[oa]s?) pel[oa] '.self::PAYER.'|(?:paga|pagam|pagar[áa]) (?:o|a) '.self::PAYER,
            'vom (?:verein|klub|club) (?:bezahlt|[üu]bernommen|getragen|erstattet|finanziert)|(?:zahlt|bezahlt|[üu]bernimmt) (?:der|unser) (?:verein|klub|club)',
            '(?:оплачива\p{L}*|оплачен\p{L}*|покрыва\p{L}*) клубом|за сч[её]т клуба|(?:оплачивает|оплатит|платит|покрывает) клуб',
            // B93: not when an amount follows ("加入俱乐部支付500元"); a monthly salary may ("支付每月5000元工资").
            '(?:俱乐部|球队)(?:将|会|负责)?(?:支付|承担|负担|报销|提供)(?![^。，,！？!?\n月薪资]{0,8}[0-9][0-9,.]* ?(?:元|块|美元|欧元|万)(?!工资|薪))|由(?:俱乐部|球队)(?:支付|承担|负责)',
            '(?:ال)?نادي(?: \p{L}+)? (?:يدفع|سيدفع|يتكفل|سيتكفل|يتحمل|سيتحمل)(?: ب?(?:كل|جميع))?(?: ب?(?:ال)?(?:رسوم|مصاريف|تكاليف)(?: (?:ال)?(?:تسجيل|اختبار|تجرب[ةه]|فيزا|تاشير[ةه]|ملف|سفر))?)?|(?:يدفع|سيدفع|يتكفل|سيتكفل|يتحمل|سيتحمل) (?:ال)?نادي(?: ب?(?:كل|جميع))?(?: ب?(?:ال)?(?:رسوم|مصاريف|تكاليف)(?: (?:ال)?(?:تسجيل|اختبار|تجرب[ةه]|فيزا|تاشير[ةه]|ملف|سفر))?)?|علي (?:حساب|نفق[ةه]) (?:ال)?نادي',
            '(?:referee|arbitre|[áa]rbitro|schiedsrichter|судь\p{L}*|裁判|الحكم)(?:[\'’]s)? (?:signal|сигнал)',
            // B90: positions ("DM or CM", "CB, FB", "je joue en DM"), "defensive line:", "frais" meaning fresh.
            self::BL.'(?:dm|fb)(?='.self::POSITION_LINK.self::POSITION.self::ENDL.')|'.self::BL.self::POSITION.self::POSITION_LINK.'(?:dm|fb)'.self::ENDL.'(?!'.self::HANDLE_AFTER.')',
            self::B.'(?:play\p{L}*|jou(?:e|es|ent|er|ons|ez|ais|ait)|[ée]volu\p{L}*|jueg(?:o|a|as|an)|jugar|jog(?:o|a|as|am|ar)|spiel(?:e|t|en)|игра\p{L}*)(?: [\p{L}\'’]+){0,3}?,? (?:dm|fb)'.self::ENDL.'(?! (?:me|moi)'.self::ENDL.'|'.self::HANDLE_AFTER.')',
            self::B.'(?:defensive|defen[cs]e|back|front|attacking|midfield|high|deep|offside|hold the|first|second|last|touch|goal|halfway|half-way|starting|final|by) line'.self::ENDL.'(?!'.self::HANDLE_AFTER.'| ?(?:id|app)'.self::ENDL.')',
            self::B.'(?:est|sont|suis|sommes|[êe]tes|es|[êe]tre|reste|restent|rester|fait|semble|semblent|tr[èe]s|bien|assez|trop|plus|toujours|encore|c[\'’]est) frais'.$end.'(?! (?:de|du|des|d[\'’]))|'.self::B.'frais et (?:dispos?|pr[êe]ts?|repos[ée]s?|en forme|motiv[ée]s?)'.$end,
            // B88: a fee or payment that is denied ("no fee is ever asked", "aucun frais", "keine Gebühr", "不收任何费用"; B95:
            // "0 € Gebühr").
            self::B.'(?:no|aucune?s?|sans|pas de|jamais de|z[ée]ro|never|without|sin|ning[úu]na?|sem|nenhuma?|keine?n?|ohne|без|никаких|0 ?(?:€|euros?|eur|f|f ?cfa|cfa|francs?|\$|dollars?|reais|naira|руб\p{L}*))(?: (?!pa[yig]|zahl|bezahl|оплат|плат)[\p{L}\'’-]+){0,2} (?:fees?|frais|payments?|paiements?|cuotas?|pagos?|taxas?|pagamentos?|geb[üu]hr\p{L}*|zahlung\p{L}*|взнос\p{L}*|оплат\p{L}*|плат\p{L}*|сбор\p{L}*|tasas?|honor[áa]rios|comisi[óo]n(?:es)?|comiss(?:[ãa]o|[õo]es)|kosten|комисси\p{L}*)'.$end.'|geb[üu]hrenfrei|(?:不(?:收|需要?|用)(?:取|交|付)?|[无免])(?:任何)?(?:试训|报名|注册|签证|经纪人?|代理|服务|培训|中介|手续)?费用?|(?:بدون|بلا|دون|لا (?:توجد|يوجد|نطلب|يطلب|تطلب|ناخذ|ياخذ|نفرض|يفرض))(?: \p{L}+){0,2} (?:رسوم|دفع|مصاريف|عمول[ةه])',
            // B234: a contract or visa that is denied ("No contract is guaranteed", "Pas de contrat garanti", "Kein Vertrag ist
            // garantiert", "Ningún contrato está garantizado", "Without a guaranteed visa"): the guarantee rules read up to
            // two words between, and an honest text must not read as a promise.
            self::B.'(?:no|not|never|neither|without|aucune?s?|pas|ni|jamais|sans|non|sin|ning[úu]n[oa]?|nunca|sem|nenhum[oa]?|n[ãa]o|nem|kein\p{L}*|nicht|ohne|nie|niemals|без|нет|никак\p{L}*|ни|не)(?: (?:a|an|the|any|pro|de|du|un|une|le|la|les|el|los|las|um|uma|o|os|as|ein\p{L}*|der|die|das|den|professional|professionnel\p{L}*|profesional\p{L}*|profissional\p{L}*))? (?:(?:contracts?|contrats?|contratos?|signing|fichajes?|visas?|visados?|vistos?|\p{L}*vertr[äa]g\p{L}*|\p{L}*visum|контракт\p{L}*|виз\p{L}*)(?: [\p{L}\'’-]+){0,4} (?:guaranteed|garanti(?:e|s|es)?|garantizad[oa]s?|garantid[oa]s?|garantiert\p{L}*|гарантирован\p{L}*)|(?:guaranteed|garantiert\p{L}*|гарантированн\p{L}*)(?: [\p{L}\'’-]+)? (?:contracts?|signing|visas?|\p{L}*vertr[äa]g\p{L}*|\p{L}*visum|контракт\p{L}*|виз\p{L}*))'.$end,
            // B234: a guarantee that is refused ("No club can guarantee a visa", "We cannot guarantee you a contract").
            self::B.'(?:no(?: \p{L}+)?|nobody|nothing|never|not|cannot|can ?not|can[\'’]?t|won[\'’]?t|will not|doesn[\'’]?t|does not|don[\'’]?t|do not|didn[\'’]?t|did not)(?: (?:can|could|will|would|may|ever|really|truly|actually))* guarantee[ds]?(?: (?:you|your|him|her|them|players?|a|an|the|any))*(?: [\p{L}-]+)? (?:visas?|contracts?|signing)'.$end,
            // B90: advice not to pay and the filing of applications (NOT_BEFORE_AMOUNT); a request to pay elsewhere in the text
            // still counts. B227: not when an amount comes soon after ("Never pay late: 25 000 F before Friday", "Délai de dépôt :
            // 25 000 F" stay requests). The amount is looked for once, before the phrases: PCRE refuses a compiled pattern
            // over 64 KB, and NOT_SIGNS is close to it (ScamSignalsTest checks it).
            '(?:'.self::B.'(?!'.self::CHINESE_ADVICE.')|(?='.self::CHINESE_ADVICE.'))(?!(?:'.implode('|', array_column(self::NOT_BEFORE_AMOUNT, 0)).')'.self::AMOUNT_SOON.')(?:'.implode('|', array_map(fn (array $phrase) => $phrase[0].$phrase[1], self::NOT_BEFORE_AMOUNT)).')',
            // B90: salary payments ("Salary payment every month", "paiement des salaires", "Gehaltszahlung", "يتم الدفع شهريا"), match
            // and win bonuses ("赢球奖金"). B227: not with an amount soon after, unless it is the salary ("Salary payment: 300 000 F
            // per month"; "Salary payment: 20 000 F registration first" stays a request).
            '(?:'.self::B.'(?:salary|salaries|wages?|salaires?|sueldos?|salarios?|sal[áa]rios?)(?: \p{L}+)? (?:payments?|paid|paiements?|pagos?|pagamentos?)|'.self::B.'(?:payments?|paiements?|pagos?|pagamentos?) (?:of |du |des |de |del |do |dos |of the |de los |de las )?(?:salary|salaries|wages?|salaires?|sueldos?|salarios?|sal[áa]rios?)|(?:gehalts|lohn)zahlung\p{L}*|الدفع (?:شهري\p{L}*|كل شهر)|دفع (?:ال)?(?:راتب|رواتب))'.$end.self::SALARY_AMOUNT_AHEAD.'|(?:赢球|进球|比赛|胜场|出场|保级|夺冠|签字|签约)奖金',
        ]).'~u';
    }

    /**
     * B235: phrases about the registration taken out before notSigns() (offerChecker.ts REGISTRATION_NOT_SIGNS, same
     * strings, also before NOT_SIGNS): a club or federation that pays it, and a denied registration amount. Before, so
     * notSigns() can't take "paid by the club" out of "The 50 000 F registration is paid by the club" and leave the
     * amount with the registration. A pattern of its own: NOT_SIGNS is close to the PCRE size limit (ScamSignalsTest).
     */
    private static function registrationNotSigns(): string
    {
        $end = self::END;

        return '~'.implode('|', [
            // B93: "to join the club" first, as in notSigns(), so "Pour rejoindre le club paie l'inscription de 25 000 F"
            // stays a request (not "the club pays").
            self::JOIN_CLUB,
            // B235: a club, school, federation or sponsor that pays or covers the registration, with its amount ("The federation
            // pays the $50 registration for every player", "The club covers the 50 000 F registration", "Le club paie
            // l'inscription de 25 000 F", "Le club, qui paie l'inscription de 25 000 F, …"): up to five words or parts of the
            // amount between.
            self::REGISTRATION_PAYER.'(?: (?!you|vous|tu|du|sie|ты|вы)[\p{L}-]+|, (?:qui|which|who|that|que|der|die|das|который|которая|которое))? (?:pays|paid|covers|covered|paie|paye|payera|paiera|prend en charge|couvre|offre|rembourse|paga|pagar[áa]|cubre|zahlt|bezahlt|[üu]bernimmt|erstattet|оплачивает|оплатит|платит|покрывает)(?: for)?(?:[ \'’][\p{L}\p{N}$€£₦₵₽¥\'’-]+(?:[.,][0-9]+)*){0,5}?[ \'’]'.self::REGISTRATION.'(?: fees?)?'.$end,
            // B235: the registration and its amount paid by one of them ("The 50 000 F registration is paid by the club",
            // "Registration 50 000 F, paid by the club", "L'inscription de 25 000 F est offerte par le club", "Die Anmeldung
            // für 50 000 F wird vom Verein bezahlt", "Регистрация за 50 000 F оплачивается клубом").
            self::B.'(?:'.self::CURRENCY_AMOUNT.' (?:d[\'’] ?|de (?:l[\'’] ?)?)?)?'.self::REGISTRATION.'(?: fees?)?(?: (?:of |for |de |à |für |von |за )?'.self::CURRENCY_AMOUNT.')?,? (?:(?:(?:is|are|will be|gets|est|sera|sont|es|ser[áa]|est[áa]|é|ist|wird) )?(?:(?:fully|entirely|always|also|enti[èe]rement|toujours|aussi|totalmente|siempre|sempre|komplett|immer) )?(?:paid|covered|offered|funded|sponsored|refunded|reimbursed|pay[ée]e?s?|offert(?:e|s|es)?|pris(?:es?)? en charge|couvert(?:e|s|es)?|rembours[ée]e?s?|financ[ée]e?s?|pagad[oa]s?|cubiert[oa]s?|ofrecid[oa]s?|financiad[oa]s?|pag[oa]s?|cobert[oa]s?|oferecid[oa]s?|bezahlt|[üu]bernommen|erstattet|finanziert)(?: for)? (?:by|par|por|pel[oa]|von|vom)(?: (?:the|our|this|your|a|le|la|l[\'’]|notre|votre|ce|cette|sa|el|nuestr[oa]|est[ea]|o|der|dem|unser\p{L}*))? ?'.self::REGISTRATION_PAYER.'|(?:wird|werden|ist) (?:vom|von der|von dem|von unserem) '.self::REGISTRATION_PAYER.' (?:bezahlt|[üu]bernommen|erstattet|finanziert)|(?:оплачива\p{L}*|оплачен\p{L}*|покрыва\p{L}*) '.self::REGISTRATION_PAYER.')'.$end,
            // B272: a contract, signing or visa that is denied in Spanish, Portuguese or Arabic ("No hay contrato garantizado",
            // "Não há contrato garantido", "لا يوجد عقد مضمون").
            self::B.'(?:no|n[ãa]o) (?:hay|h[áa]|existe|existen|tenemos|temos)(?: (?:ning[úu]n|nenhum|un|una|um|uma))? (?:contratos?|fichajes?|visados?|vistos?|visas?|firmas?|assinaturas?)(?: [\p{L}\'’-]+){0,3}? (?:garantizad[oa]s?|garantid[oa]s?|asegurad[oa]s?|assegurad[oa]s?)'.$end.'|'.self::B.'(?:لا يوجد|لا توجد|ليس هناك|بدون|دون|بلا|لا|ليس|عدم وجود)(?: اي)? (?:عقد|توقيع|تاشير[ةه]|فيزا)(?: \p{L}+)? مضمون\p{L}*',
            // Offer checker follow-ups (2026-12-29, manual): visa costs named first and paid by the club ("Die Kosten für das
            // Visum übernimmt der Verein", "Стоимость визы оплачивается клубом"), taken out with the payer.
            self::B.'(?:kosten (?:f[üu]r|des|der) (?:das |die |den )?(?:visum|visa|visums)|(?:visa|visum)s?kosten|стоимост\p{L}* (?:оформлени\p{L}* )?виз(?:а|ы|е|у)?)(?: [\p{L}-]+){0,4}? (?:(?:[üu]bernimmt|[üu]bernehmen|zahlt|bezahlt|tr[äa]gt|erstattet|finanziert) (?:der|die|das|unser\p{L}*) '.self::REGISTRATION_PAYER.'|(?:wird|werden|ist|sind) (?:vom|von der|von dem|von unserem) '.self::REGISTRATION_PAYER.' (?:bezahlt|[üu]bernommen|getragen|erstattet|finanziert)|(?:оплачивает|оплатит|платит|покрывает|компенсирует|бер[её]т на себя) '.self::REGISTRATION_PAYER.'|(?:оплачива\p{L}*|оплачен\p{L}*|покрыва\p{L}*|компенсиру\p{L}*) '.self::REGISTRATION_PAYER.'|за сч[её]т '.self::REGISTRATION_PAYER.')'.$end,
            // B235: a condition is a request, not a denial ("You can't play if you don't pay the 50 000 F registration", "Players
            // who don't pay…", "Si tu ne paies pas les 50 000 F d'inscription…", "Если не заплатишь…"): "if / who … don't"
            // before a verb of paying, with a registration in the next 60 characters, is taken out first (the verb stays; in
            // French up to "pas"), so the denial below can't take the amount out with it. Other conditions are left as they
            // were ("If you don't pay 50 000 F" is still a request, "If you don't pay attention" still clean). Not with a verb
            // of asking ("Un club qui ne demande jamais 50 000 F d'inscription" is a denial).
            self::B.'(?:if|si|wenn|falls|если|who|qui|quien(?:es)?|quem|wer|кто|котор\p{L}*)(?: [\p{L}\'’-]+){0,3}? (?:(?:don[\'’]?t|do not|doesn[\'’]?t|does not|didn[\'’]?t|did not|won[\'’]?t|will not|can[\'’]?t|cannot|never|no|n[ãa]o|не)(?=(?: \p{L}+)? (?:pa(?:y|ys|id)|send\p{L}*|sent|giv\p{L}*|transfer\p{L}*|wire|bring|pagu?\p{L}*|env[íi]\p{L}*|mand\p{L}*|plat\p{L}*|заплат\p{L}*|оплат\p{L}*|отправ\p{L}*|перевед\p{L}*|перевод\p{L}*)'.$end.'[^.!?\n]{0,60}?'.self::REGISTRATION.')|(?:ne|n[\'’]) ?(?:pa[iy]\p{L}*|envo\p{L}*|vers\p{L}*|donn\p{L}*|appor\p{L}*|r[èe]gl\p{L}*) (?:pas|jamais)'.$end.'(?=[^.!?\n]{0,60}?'.self::REGISTRATION.'))',
            // B235: a registration amount that is denied ("We never ask for a 50 000 F registration", "Nobody may ask you for a
            // $50 registration", "No 50 000 F registration, ever", "On ne demande jamais 50 000 F d'inscription", "Ne paie
            // jamais une inscription de 50 000 F"): only words about asking or paying between, so "Don't forget the 50 000 F
            // registration" stays a request, and not before another "no" ("No 50 000 F registration, no selection").
            self::B.'(?:never|nobody|no ?one|no|don[\'’]?t|do not|doesn[\'’]?t|does not|won[\'’]?t|will not|cannot|can[\'’]?t|may not|must not|jamais|aucune?|pas|sans|nunca|ning[úu]n[oa]?|sin|sem|nenhum[oa]?|nie|niemals|kein\p{L}*|ohne|никогда|без)(?: (?:ever|may|can|will|would|should|must|ask\p{L}*|charg\p{L}*|requir\p{L}*|demand\p{L}*|pay|paid|send|need\p{L}*|request\p{L}*|you|any(?:one|body)?|players?|for|to|a|an|the|us|we|de|d[\'’]|les?|la|une?|à|payer|verser|pedimos|cobramos|pagar|pagu\p{L}*|pedir|cobrar|el|una|um|uma|eine?n?|für|zahlen|verlangen|не|плат\p{L}*|оплат\p{L}*|за))*(?: | d[\'’] ?)(?:(?:[$€£₦₵₽¥] ?)?[0-9][0-9 .,]*(?:[$€£₦₵₽¥]|k|f ?cfa|cfa|f|francs?|euros?|dollars?|naira|cedis?)? (?:d[\'’] ?|de (?:l[\'’] ?)?)?'.self::REGISTRATION.'(?: fees?)?|'.self::REGISTRATION.'(?: fees?)?(?: (?:of|for|pour|de|à|a|für|von|über|за|в))? (?:[$€£₦₵₽¥] ?)?[0-9][0-9 .,]*(?:[$€£₦₵₽¥]|k|f ?cfa|cfa|f|francs?|euros?|dollars?|naira|cedis?)?)'.$end.'(?![0-9 .,]*(?:[$€£₦₵₽¥]|k|f ?cfa|cfa|f|francs?|euros?|dollars?|naira|cedis?)?[ ,;.]*(?:no|pas|sin|sem|kein\p{L}*|без|nein|non|ni|nor)(?![\p{L}]))',
        ]).'~u';
    }

    /**
     * B84: an app name written with one wrong, missing or extra letter ("telegrm", "whtsapp") or without vowels
     * ("tlgrm"), word by word on the Latin words of the text (offerChecker.ts misspeltApp).
     */
    private static function misspeltApp(string $words): bool
    {
        $consonants = fn (string $w) => (string) preg_replace('~(.)\1+~u', '$1', (string) preg_replace('~[aeiouy]~u', '', $w));
        $known = array_map($consonants, self::APP_NAMES);
        // Each Latin word of 5 letters or more, once (B92: a long text repeats its words).
        preg_match_all('~[a-z]{5,}~', $words, $m);
        foreach (array_unique($m[0]) as $word) {
            if (in_array($consonants($word), $known, true)) {
                return true;
            }
            foreach (self::APP_NAMES as $name) {
                if (abs(strlen($name) - strlen($word)) <= 1 && levenshtein($word, $name) <= 1) {
                    return true;
                }
            }
        }

        return false;
    }

    // ---- Normalisation (B81, offerChecker.ts normalizeText / wordForm) ---------------------------------------

    /**
     * The text as the rules read it: Unicode NFKC (when the intl extension is there; the character map below covers
     * digits, full-width and maths letters without it), digits of every script as 0-9, no invisible characters (every
     * default-ignorable one, B156) or
     * Arabic short vowels, spaces as plain spaces and one space for a run of spaces (B92), Arabic alef forms as "ا" and
     * "ى" as "ي", traditional Chinese characters as simplified ones (TRADITIONAL), lower case.
     */
    public static function normalizeText(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        if (self::$useNfkc && class_exists(\Normalizer::class)) {
            $nfkc = \Normalizer::normalize($text, \Normalizer::FORM_KC);
            if (is_string($nfkc)) {
                $text = $nfkc;
            }
        }
        // Offer checker follow-ups (2026-12-29): traditional Chinese characters as the simplified ones the rules use.
        static $simplified = null;
        $simplified ??= array_combine(mb_str_split(self::TRADITIONAL), mb_str_split(self::SIMPLIFIED));
        $text = strtr($text, $simplified);
        // B156: every Unicode Default_Ignorable_Code_Point (also U+2065, U+FFF0–U+FFF8, U+1BCA0–U+1BCA3, U+1D173–U+1D17A
        // and U+E0000–U+E0FFF: tag characters, variation selectors 17–256), plus Arabic tatweel and short vowels and the
        // keycap mark; B238: the C0 and C1 control characters other than the tab and the line and page breaks (U+000A–U+000D,
        // U+0085): U+0000 is drawn as nothing, the others as a box inside a word ("se▯nd"); the same list as offerChecker.ts
        // INVISIBLE.
        $text = (string) preg_replace('/[\x{0000}-\x{0008}\x{000E}-\x{001F}\x{007F}-\x{0084}\x{0086}-\x{009F}\x{00AD}\x{034F}\x{061C}\x{0640}\x{064B}-\x{065F}\x{0670}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{20E3}\x{3164}\x{FE00}-\x{FE0F}\x{FEFF}\x{FFA0}\x{FFF0}-\x{FFF8}\x{1BCA0}-\x{1BCA3}\x{1D173}-\x{1D17A}\x{E0000}-\x{E0FFF}]/u', '', $text);
        // Only the characters plainChar() can change (B92: a callback for every other non-ASCII character was slow).
        $text = (string) preg_replace_callback(
            '/(?![\x00-\x7F])[\p{Nd}\x{00B2}\x{00B3}\x{00B9}\x{02B0}-\x{02E3}\x{1D2C}-\x{1DBB}\x{2070}-\x{2089}\x{2460}-\x{24FF}\x{2776}-\x{2792}\x{3002}\x{FF01}-\x{FF61}\x{1D400}-\x{1D6A3}\x{1F100}]/u',
            function ($m) {
                static $seen = [];

                return $seen[$m[0]] ??= self::plainChar($m[0]) ?? $m[0];
            },
            $text,
        );
        $text = (string) preg_replace('/\p{Zs}+/u', ' ', $text);
        $text = (string) preg_replace('/[أإآٱ]/u', 'ا', $text);
        // 2026-12-29: Persian yeh and keheh, and the veh and peh used for V and P ("ڤيزا", a visa), as the Arabic letters.
        $text = str_replace(['ى', 'ی', 'ک', 'ڤ', 'پ'], ['ي', 'ي', 'ك', 'ف', 'ب'], $text);
        // B85: a full stop between a word and a capitalised short word that is also a web address ending ("Dakar.Ma
        // famille", B90: Portuguese "bem.Eu estou") is a new sentence, not a link.
        $text = (string) preg_replace('/(\p{Ll})\.(?=(?:Ma|Me|De|Es|Ne|Et|Sa|Ca|Us|Be|Co|Eu)(?![\p{L}\p{N}]))/u', '$1. ', $text);

        $text = mb_strtolower($text, 'UTF-8');

        // B271: Latin look-alike letters inside a word that also holds Cyrillic letters read as the Cyrillic ones
        // (offerChecker.ts cyrillicWord; wordForm() still reads such a word as Latin).
        return preg_match('~\p{Cyrillic}~u', $text) && preg_match('~[aeopcxykmth]~', $text)
            ? (string) preg_replace_callback('~\p{L}+~u', fn ($m) => preg_match('~\p{Cyrillic}~u', $m[0]) ? strtr($m[0], self::LATIN_IN_CYRILLIC) : $m[0], $text)
            : $text;
    }

    /** Plain character for a non-ASCII one (digits of every script, full-width and maths letters), or null. */
    private static function plainChar(string $ch): ?string
    {
        $cp = mb_ord($ch, 'UTF-8');
        if (preg_match('/^\p{Nd}$/u', $ch)) {
            // Unicode decimal digits come in runs of 10 starting at 0: the value is the distance to the run's start.
            $start = $cp;
            while ($start > 0 && preg_match('/^\p{Nd}$/u', (string) mb_chr($start - 1, 'UTF-8'))) {
                $start--;
            }

            return (string) (($cp - $start) % 10);
        }
        foreach (self::DIGIT_RANGES as [$first, $last, $value]) {
            if ($cp >= $first && $cp <= $last) {
                return (string) ($value + $cp - $first);
            }
        }

        return match (true) {
            $cp >= 0xFF01 && $cp <= 0xFF5E => chr($cp - 0xFEE0), // full-width ASCII
            // Mathematical bold, italic, script... letters: 52 per style (A-Z, a-z).
            $cp >= 0x1D400 && $cp <= 0x1D6A3 => chr(($cp - 0x1D400) % 52 < 26 ? 65 + ($cp - 0x1D400) % 52 : 71 + ($cp - 0x1D400) % 52),
            $cp >= 0x24B6 && $cp <= 0x24CF => chr($cp - 0x24B6 + 97), // Ⓐ-Ⓩ
            $cp >= 0x24D0 && $cp <= 0x24E9 => chr($cp - 0x24D0 + 97), // ⓐ-ⓩ
            $cp === 0x3002 || $cp === 0xFF61 => '.', // 。
            default => self::MODIFIER_LETTERS[$cp] ?? null,
        };
    }

    /**
     * Second reading of a normalised text, for words written to escape the rules: digits inside words ("wh4tsapp");
     * "(at)", "[dot]", "(.)", " dot com", "собака … точка ru", "arroba", "艾特"; look-alike letters in words that mix
     * them with Latin ones (or are made only of them); letters written one by one ("w h a t s a p p",
     * "W h @ t s @ p p", "s a h e l . c o m" → "sahel.com").
     */
    public static function wordForm(string $normalized): string
    {
        $tld = self::TLD;
        $text = (string) preg_replace_callback('~([a-z])([013457@$]+)(?=[a-z])~u', fn ($m) => $m[1].strtr($m[2], self::LEET), $normalized);
        $text = (string) preg_replace('~ *[\[({<] *(?:at|arobase|@) *[\]})>] *~u', '@', $text);
        $text = (string) preg_replace('~ *[\[({<] *(?:dot|point|punto|ponto|punkt|\.) *[\]})>] *~u', '.', $text);
        // B89: "sahel arobase sahel point sn": after "arobase", "point" is a dot before any ending.
        $text = (string) preg_replace('~ (?:arobase|arroba|собака) ([\p{L}\p{N}-]+) (?:point|punto|ponto|punkt|dot|точка) (?=(?:'.$tld.')(?![\p{L}\p{N}]))~u', '@$1.', $text);
        $text = (string) preg_replace('~ +(?:dot|point|punto|ponto|punkt|точка|نقط[ةه]|دوت) +(?=(?:com|net|org|info|biz)(?![\p{L}\p{N}]))~u', '.', $text);
        $text = (string) preg_replace('~ +(?:dot|точка|نقط[ةه]|دوت) +(?=(?:'.$tld.')(?![\p{L}\p{N}]))~u', '.', $text);
        $text = (string) preg_replace('~ *(?:دوت|نقط[ةه]) *كوم(?![\p{L}])~u', '.com', $text);
        $text = (string) preg_replace('~(?: +(?:at|arobase|arroba|собака|ات) +| *艾特 *)(?=[\p{L}\p{N}-]+ ?\. ?(?:'.$tld.')(?![\p{L}\p{N}]))~u', '@', $text);
        $text = (string) preg_replace_callback('~[\p{L}\p{M}]+~u', function ($m) {
            $chars = mb_str_split($m[0], 1, 'UTF-8');
            $known = array_filter($chars, fn ($c) => isset(self::CONFUSABLES[$c]));
            if ($known === []) {
                return $m[0];
            }
            if (! preg_match('~[a-z]~u', $m[0]) && count($known) !== count($chars)) {
                return $m[0];
            }

            return implode('', array_map(fn ($c) => self::CONFUSABLES[$c] ?? $c, $chars));
        }, $text);

        return (string) preg_replace_callback(
            '~(^|[^\p{L}\p{N}])(\p{L}(?:'.self::SEPARATORS.'+[\p{L}@$]){2,})(?![\p{L}\p{N}])~u',
            fn ($m) => $m[1].strtr((string) preg_replace(str_contains($m[2], ' ') ? '~[ \-_*·|\/\\\\]~u' : '~[ .\-_*·|\/\\\\]~u', '', $m[2]), ['@' => 'a', '$' => 's']),
            $text,
        );
    }

    /**
     * B89: the word reading without accents or combining marks ("Wḧätsäpp", "t̲e̲l̲e̲g̲r̲a̲m̲"), only for app names
     * (offerChecker.ts withoutAccents): in other rules accents matter ("transféré" is transfer news).
     */
    public static function withoutAccents(string $words): string
    {
        static $map = null;
        $map ??= array_combine(mb_str_split(self::ACCENTED, 1, 'UTF-8'), mb_str_split(self::PLAIN, 1, 'UTF-8'));

        return strtr((string) preg_replace('~\p{M}~u', '', $words), $map);
    }

    /**
     * Third reading, for phone numbers only (B84, offerChecker.ts numericForm): number words in the 8 languages and
     * Chinese numerals as digits, letters that stand for digits inside numbers ("O7 I2", "77l234567"), no emoji between
     * digits ("7⚽7⚽1"); B89: other dashes as "-", middle dots, bullets, "|" and "~" as ".", Arabic and Chinese commas
     * as ","; tens, teens and hundreds in words (numberParts(): "soixante-dix-sept" → 77, "cent vingt-trois" → 123).
     */
    public static function numericForm(string $normalized): string
    {
        static $words = null;
        static $parts = null;
        $words ??= self::wordValues(self::NUMBER_WORDS);
        $parts ??= self::numberParts($words);
        $text = (string) preg_replace('~[‐‑‒–—―−]~u', '-', $normalized);
        $text = (string) preg_replace('~[·•∙・‧|\~]~u', '.', $text);
        $text = (string) preg_replace('~[،、]~u', ',', $text);
        $text = strtr($text, self::CJK_DIGITS);
        foreach ($parts as [$pattern, $value]) {
            $text = (string) preg_replace_callback($pattern, $value, $text);
        }
        $text = (string) preg_replace_callback('~[\p{L}\p{N}]+~u', function ($m) use ($words) {
            $word = $m[0];
            if (isset($words[$word])) {
                return $words[$word];
            }

            return preg_match('~^[0-9oil]+$~', $word) && preg_match('~[0-9]~', $word) && preg_match('~[oil]~', $word)
                ? strtr($word, ['o' => '0', 'i' => '1', 'l' => '1'])
                : $word;
        }, $text);

        return (string) preg_replace('~([0-9]) ?\p{So}+ ?(?=[0-9])~u', '$1', $text);
    }

    /**
     * A map from each word of the lists to its value ("2" => "twenty vingt…" gives twenty => 2; offerChecker.ts wordValues).
     *
     * @param  array<int|string, string>  $lists
     * @return array<string, string>
     */
    private static function wordValues(array $lists): array
    {
        $values = [];
        foreach ($lists as $value => $list) {
            foreach (explode(' ', $list) as $word) {
                $values[$word] = (string) $value;
            }
        }

        return $values;
    }

    /**
     * The words as one alternation, longest first, so "dix-sept" is tried before "dix" (offerChecker.ts alternation).
     *
     * @param  list<string>  $words
     */
    private static function alternation(array $words): string
    {
        usort($words, fn (string $a, string $b) => mb_strlen($b, 'UTF-8') <=> mb_strlen($a, 'UTF-8'));

        return implode('|', $words);
    }

    /**
     * B89: tens, teens and hundreds in words as digits, in this order (offerChecker.ts NUMBER_PARTS).
     *
     * @param  array<string, string>  $numbers  number word => digit
     * @return list<array{0: string, 1: callable(array<int, string>): string}>
     */
    private static function numberParts(array $numbers): array
    {
        $tenWords = self::wordValues(self::TEN_WORDS);
        $teenWords = self::wordValues(self::TEEN_WORDS);
        $compound = self::wordValues(self::COMPOUND_UNITS);
        $unitWords = array_keys(array_filter($numbers, fn (string $digit) => $digit !== '0'));
        $zero = self::alternation(array_keys(array_filter($numbers, fn (string $digit) => $digit === '0')));
        $unit = self::alternation($unitWords);
        $tens = self::alternation(array_keys($tenWords));

        return [
            // "siebenundsiebzig" → 77, "veintitrés" → 23
            [
                '~(ein|zwei|drei|vier|fünf|sechs|sieben|acht|neun)und(zwanzig|dreißig|dreissig|vierzig|fünfzig|sechzig|siebzig|achtzig|neunzig)~u',
                fn (array $m) => $tenWords[$m[2]].$compound[$m[1]],
            ],
            [
                '~veinti(uno|una|un|dós|dos|trés|tres|cuatro|cinco|séis|seis|siete|ocho|nueve)(?![\p{L}])~u',
                fn (array $m) => '2'.$compound[$m[1]],
            ],
            // Arabic: the unit first ("سبعة وسبعين" → 77, "ثلاثة عشر" → 13)
            [
                '~(^|[^\p{L}])('.$unit.') و('.$tens.')(?![\p{L}])~u',
                fn (array $m) => $m[1].$tenWords[$m[3]].$numbers[$m[2]],
            ],
            [
                '~(^|[^\p{L}])(احد|اثنا|اثني|'.$unit.') عشر(?![\p{L}])~u',
                fn (array $m) => $m[1].'1'.match ($m[2]) {
                    'احد' => '1',
                    'اثنا', 'اثني' => '2',
                    default => $numbers[$m[2]],
                },
            ],
            // "zéro sept" → 07
            [
                '~(^|[^\p{L}])(?:'.$zero.')[- ]('.$unit.')(?![\p{L}])~u',
                fn (array $m) => $m[1].'0'.$numbers[$m[2]],
            ],
            // Tens with or without a unit ("soixante-dix-sept" = 60 + 17, "trente et un", "treinta y cinco", "trinta e
            // cinco"), teens on their own
            [
                '~(^|[^\p{L}])(و?)('.$tens.')(?:(?:-et-| et |-and-| and |-| | y | e | и )('.self::alternation([...$unitWords, ...array_keys($teenWords)]).'))?(?![\p{L}])|(^|[^\p{L}])('.self::alternation(array_keys($teenWords)).')(?![\p{L}])~u',
                fn (array $m) => ($m[3] ?? '') !== ''
                    ? $m[1].$m[2].((int) $tenWords[$m[3]] * 10 + (int) (($m[4] ?? '') !== '' ? ($numbers[$m[4]] ?? $teenWords[$m[4]]) : 0))
                    : $m[5].$teenWords[$m[6]],
            ],
            // Hundreds ("cent 23" → 123, "deux cents" → 200, "hundert23" → 123)
            [
                '~(^|[^\p{L}\p{N}])(?:('.$unit.')[- ])?(hundred|cents?|ciento|cien|cento|cem|hundert|сто|مية|ميه|مئة|مائة)(?:(?:[- ]|(?=[0-9]))(?:(?:and|et|y|e|und) |و ?)?([0-9]{1,2}(?![0-9])|(?:'.$unit.')(?![\p{L}])))?(?![\p{L}])~u',
                fn (array $m) => $m[1].((int) (($m[2] ?? '') !== '' ? $numbers[$m[2]] : 1) * 100 + (int) (($m[4] ?? '') !== '' ? ($numbers[$m[4]] ?? $m[4]) : 0)),
            ],
        ];
    }

    // ---- Contact details and links ---------------------------------------------------------------------------

    private static function contactFound(string $normalized, string $words): bool
    {
        $b = self::B;
        $bl = self::BL;
        $tld = self::TLD;
        $link = '~'.implode('|', [
            // A link or an email address ("hxxp://", "https:// sahel", "www sahel com")
            '(?:h[tx]{2}ps? ?: ?\/\/|'.$b.'www ?[. ] ?)[^\s]+|h[tx]{2}ps? ?: ?\/\/ [\p{L}\p{N}_-]+(?:[\/:]|\.[\p{L}\p{N}]|(?![\s\S]))',
            // (one letter before "@" is enough to find an address: "[…]+" here re-read a long word from each letter, B92)
            '[\p{L}\p{N}._+-] ?@ ?[\p{L}\p{N}-]+ ?\. ?[\p{L}]{2,}',
            // A bare domain ("sahel.com", "x.co", "sahel . com"), wa.me / t.me links
            '[\p{L}\p{N}_-]\.(?:'.$tld.')(?![\p{L}\p{N}_-])',
            '[\p{L}\p{N}_-] ?\. ?(?:com|org)(?![\p{L}\p{N}_-])|[\p{L}\p{N}_-],(?:com|net|org)(?![\p{L}\p{N}_-])',
            // B89: a middle dot or bullet as the dot ("sahel·com"; not French "spécialisé·es"), spaces around the dot before
            // a country ending that is not also a common word ("sahel . sn"; not "Merci . Me voici"), link shorteners
            // written with a space ("bit ly/sahel")
            '[\p{L}\p{N}_-] ?[·•] ?(?:com|net|org)(?![\p{L}\p{N}_-])|[\p{L}\p{N}_-][·•](?!(?:es|ne)(?![\p{L}\p{N}_-]))(?:'.$tld.')(?![\p{L}\p{N}_-])',
            '\p{L} ?\. ?(?:net|biz|io|xyz|sn|ci|cm|ng|gh|ml|bf|tg|bj|cd|cg|gn|ug|tz|rw|ke|za|tn|dz|eg|ao|mz|fr|ru|cn|uk|br|ch|nl)(?![\p{L}\p{N}_-])',
            $b.'(?:bit|cutt|ow|tiny|rebrand|shorturl) ?[ .,] ?ly ?\/|'.$b.'goo ?[ .,] ?gl ?\/|'.$b.'is ?[ .,] ?gd ?\/',
            // Any ending followed by a path ("linktr.ee/sahel", "sahel.club/apply")
            '[\p{L}\p{N}_-]\.[a-z]{2,10}\/[\p{L}\p{N}]',
            $b.'(?:wa ?\. ?me|(?:t|m|ig|fb)\.me|wa\.link|me ?\. ?wa)(?![\p{L}\p{N}])|'.$b.'(?:t|ig|fb) ?\. ?me ?\/',
            // A social media handle: "@sahel", "insta: sahel", "Snap: sahel_tel"; B89: "my @ is sahel_tel"; B229: the short
            // Russian names ("Мой тг: sahel_tel", "вк: sahel")
            '(?:^|[^\p{L}\p{N}_.@-])@[\p{L}_][\p{L}\p{N}_.]{1,29}',
            $b.'(?:my|mon|ma|mi|meu|mein|мой) @ ?(?:(?:is|est|c[\'’]est|es|é|ist|это) |: ?)[\p{L}\p{N}_][\p{L}\p{N}_.]{1,29}',
            $b.'(?:insta(?:gram)?|ig|snap(?:chat)?|tik ?tok|fb|facebook|telegram|tg|twitter|vk|skype|line|kakao(?:talk)?) ?[:=] ?@?[\p{L}\p{N}_][\p{L}\p{N}_.]{1,29}|'.$b.'(?:тг|телег\p{L}*|инст\p{L}*|вк|фб|снап\p{L}*|тик-?ток) ?[:=] ?@?[\p{L}\p{N}_][\p{L}\p{N}_.]{1,29}',
            // Without ":" when the name has "_", "." or a digit (B84): "insta sahel_tel", "fb sahel.tel", "my snap is
            // sahel_tel"; B89: after a dash or an emoji ("IG — sahel_tel", "Snap 👻 sahel_tel")
            $bl.'(?:insta(?:gram)?|ig|snap(?:chat)?|tik ?tok|fb|facebook|telegram|tg|twitter|vk|skype|kakao(?:talk)?)(?: (?:is|est|es|é|ist|id))?(?: ?[-–—\p{So}]+ ?| )@?[a-z_][a-z0-9_]*(?:[_0-9]|\.[a-z0-9])',
            // B89: a handle after "DM:" or "find me:" ("DM: sahel_tel", "Búscame: sahel_tel"; not "DM U17")
            $bl.'(?:dm|pm|mp|md|pn|inbox|b[úu]scame|encu[ée]ntrame|find me|search me|cherche-moi|trouve-moi|retrouve-moi|me procura|procura-me|such mich|finde mich|найди меня|ищи меня)'.self::HANDLE_AFTER,
        ]).'~u';
        if (preg_match($link, $normalized) || ($words !== $normalized && preg_match($link, $words))) {
            return true;
        }
        // Dates (2027-01-15, 15.01.2027, 15/01/2027, 15 01 2027) and seasons (2024-2025, 2024/25) are not phone numbers.
        $dates = '~(^|[^0-9.+-])(?:[0-9]{4}[-./][0-9]{1,2}[-./][0-9]{1,2}|[0-9]{1,2}[-./][0-9]{1,2}[-./][0-9]{4}|(?:19|20)[0-9]{2} ?[-/–] ?(?:(?:19|20)[0-9]{2}|[0-9]{2}))(?![0-9.-]?[0-9])~u';
        $spacedDates = '~(^|[^0-9.+ -]|[^0-9.+-] )(?:0?[1-9]|[12][0-9]|3[01]) (?:0?[1-9]|1[0-2]) (?:19|20)[0-9]{2}(?![ .-]?[0-9])~u';
        $numeric = self::numericForm($normalized);
        // B93: right after a phone word ("Appelle-moi :", "Call me on", "Tel"), 8 digits or more are a phone number even if
        // they read as days, scores, sizes or a time ("Appelle-moi : 07.12, 23.04, 05.06", "Call 77-123-45:56"); not years,
        // formations, amounts or lists after a word about goals, shirts or sizes (offerChecker.ts contactFound).
        if (self::phoneAfterPhoneWord($numeric)) {
            return true;
        }
        $clean = (string) preg_replace($spacedDates, '$1 ', (string) preg_replace($dates, '$1 ', $numeric));
        // Times and durations ("18:00", "90:00") are not part of a phone number; "77:12:34:56" stays one (B89).
        $clean = (string) preg_replace('~(^|[^0-9:])[0-9]{1,3}:[0-5][0-9](?![0-9]|:[0-9])~u', '$1 ', $clean);
        // A phone number: at least 8 digits, with spaces, dots, dashes, brackets, slashes, underscores, commas, colons
        // (B89) or line breaks between them (B84). Read on numericForm, so numbers written in words or Chinese numerals,
        // other dashes, bullets and commas count too. One character class, not a group: a group ran out of PCRE stack
        // on 10,000 digits (B92).
        preg_match_all('~\+?[0-9][0-9 ().\/_,:\r\n-]{6,}[0-9]~u', $clean, $matches, PREG_OFFSET_CAPTURE);
        $day = '(?:0?[1-9]|[12][0-9]|3[01])[.\/-](?:0?[1-9]|1[0-2])';
        foreach ($matches[0] as [$run, $byteOffset]) {
            if (strlen((string) preg_replace('~[^0-9]~', '', $run)) < 8) {
                continue;
            }
            // Lists of years ("2003 2004 2005"), of scores ("2-1 3-0 1-1", "2:1, 3:0"), of days ("15.01, 22.01") and of
            // team formations ("4-2-3-1 / 4-3-3") are not phone numbers either (B90).
            if (preg_match('~^(?:19|20)[0-9]{2}(?:[ .,\/\r\n-]+(?:19|20)[0-9]{2})+$~u', $run)
                || preg_match('~^1?[0-9] ?[-:] ?1?[0-9](?:[ ,]+1?[0-9] ?[-:] ?1?[0-9])+$~u', $run)
                || preg_match('~^'.$day.'(?:[ ,]+'.$day.')+$~u', $run)
                || self::isFormationList($run)) {
                continue;
            }
            $start = mb_strlen(substr($clean, 0, $byteOffset));
            $end = $start + mb_strlen($run);
            $before = mb_substr($clean, max(0, $start - 12), $start - max(0, $start - 12));
            $after = mb_substr($clean, $end, 12);
            $listBefore = mb_substr($clean, max(0, $start - 30), $start - max(0, $start - 30));
            if (! self::isLicenceNumber($run, $listBefore) && ! self::isNumberList($run, $listBefore, mb_substr($clean, $end, 15))
                && ! self::isAmount($run, $before, $after)) {
                return true;
            }
        }

        return false;
    }

    /**
     * B93: right after a phone word, 8 digits or more are a phone number even if they read as days, scores, sizes or a
     * time. B89: also when a word splits the number ("77 123 puis 45 67"); B95: not a run of times ("Call me
     * 18:00-20:00"); B90: not a licence number that starts with a year; B229: letters for digits ("Call 77 l23 4S 67").
     */
    private static function phoneAfterPhoneWord(string $numeric): bool
    {
        $joined = (string) preg_replace(self::NUMBER_JOINED, '$1 ', self::lookalikeDigits($numeric));
        preg_match_all('~\+?[0-9][0-9 ().\/_,:\r\n-]{6,}[0-9]~u', $joined, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$run, $byteOffset]) {
            if (strlen((string) preg_replace('~[^0-9]~', '', $run)) < 8) {
                continue;
            }
            $start = mb_strlen(substr($joined, 0, $byteOffset));
            $end = $start + mb_strlen($run);
            $before = mb_substr($joined, max(0, $start - 30), $start - max(0, $start - 30));
            if (preg_match(self::PHONE_WORD_RIGHT_BEFORE, $before)
                && ! preg_match(self::STATS_BEFORE, $before)
                && ! preg_match('~^(?:19|20)[0-9]{2}(?:[ .,\/\r\n-]+(?:19|20)[0-9]{2})+$~u', $run)
                && ! preg_match(self::ONLY_TIMES, $run)
                && ! self::isFormationList($run)
                && ! self::isLicenceNumber($run, $before)
                && ! self::isAmount($run, mb_substr($joined, max(0, $start - 12), $start - max(0, $start - 12)), mb_substr($joined, $end, 12))) {
                return true;
            }
        }

        return false;
    }

    /**
     * B229, B236: digits written with look-alike letters or signs read as digits (LOOKALIKE_GROUP, LONE_LOOKALIKE; offerChecker.ts
     * lookalikeDigits): a group keeps its letters when it has none, more than two letters for one digit, a "$" first or
     * after two characters or more (a price), or is a decade; a list of ordinals stays as it is. A "!" at the end of a
     * group is punctuation.
     */
    private static function lookalikeDigits(string $numeric): string
    {
        $text = (string) preg_replace_callback(self::LOOKALIKE_GROUP, function (array $m): string {
            if (($m[2] ?? '') !== '') {
                return $m[0];
            }
            $group = rtrim($m[3], '!');
            $chars = mb_str_split($group, 1, 'UTF-8');
            $letters = count(array_filter($chars, fn (string $c) => ! ctype_digit($c)));

            return $letters === 0 || $letters * 3 > count($chars) * 2 || $chars[0] === '$' || (end($chars) === '$' && count($chars) > 2)
                || preg_match(self::DECADE, $group)
                ? $m[0]
                : $m[1].strtr(strtr($group, self::CONFUSABLES), self::LOOKALIKE_DIGITS).substr($m[3], strlen($group));
        }, $numeric);

        return (string) preg_replace_callback(self::LONE_LOOKALIKE, fn (array $m) => $m[1].self::LOOKALIKE_DIGITS[$m[2]], $text);
    }

    /**
     * B90: a licence number that starts with a year ("FIFA licence number 202312345") is not a phone number: one block of
     * digits, at most one separator ("Licence 2026 77 123 45 67" stays a phone number). B228: also ten digits not starting
     * with 0 ("Licence FFF n° 2512345678").
     */
    private static function isLicenceNumber(string $run, string $before): bool
    {
        return preg_match('~^(?:(?:19|20)[0-9]{2}[0-9]*(?:[ .\/-][0-9]+)?|[1-9][0-9]{9})$~u', $run) === 1 && preg_match(self::LICENCE_BEFORE, $before) === 1;
    }

    /** B90: a list of team formations ("4-2-3-1 / 4-3-3 / 3-5-2"): groups of 3-5 digits from 1 to 6 that add up to 10. */
    private static function isFormationList(string $run): bool
    {
        $items = (array) preg_split('~[ ,/.]+~', $run, -1, PREG_SPLIT_NO_EMPTY);

        if (count($items) < 2) {
            return false;
        }
        foreach ($items as $item) {
            if (! preg_match('~^[1-6](?:-[1-6]){2,4}$~', (string) $item) || array_sum(explode('-', (string) $item)) !== 10) {
                return false;
            }
        }

        return true;
    }

    /**
     * B85: lists of small numbers are not phone numbers ("Goals: 12 15 9 21 7 3", "Shirt numbers 7 9 10 11 14 17 19
     * 21", B90: "Tailles : 36/38/40/42"): groups of 1-2 digits between spaces, commas or slashes, right after or before
     * a word about matches, goals, seasons, shirts or sizes, or mixing 1- and 2-digit groups (6 or more, never three 1-digit groups in a row), unless a word about
     * phones comes right before (offerChecker.ts isNumberList).
     */
    private static function isNumberList(string $run, string $before, string $after): bool
    {
        if (! preg_match('~^[0-9]{1,2}(?:(?: ?[,/] ?| )[0-9]{1,2})+$~u', $run)) {
            return false;
        }
        // B93: pairs starting with 0 ("Tailles : 07 71 23 45 67") are a phone number written in pairs, not sizes or shirts.
        if (preg_match('~^0[1-9](?:[ ,/]+[0-9]{2}){3,}$~u', $run)) {
            return false;
        }
        $stats = self::STATS;
        if (preg_match(self::STATS_BEFORE, $before)
            || preg_match('~^[ :,.-]*(?:(?:'.$stats.')(?![\p{L}])|进球|比赛|赛季|球衣|出场)~u', $after)) {
            return true;
        }
        // Not "Joueurs appelés : 7, 9, 10, 11, 14, 17" (the players called up, B90).
        if (preg_match('~(?:num[ée]ro|n[úu]mero|numbers?|nummer|n[°º]|tel|t[ée]l[ée]phone|telefone?|phone|call|appel(?:le[sz]?|er|ez)?(?![\p{L}])|contact\p{L}*|номер|телефон|电话|手机|رقم|هاتف|whatsapp|wa)[^0-9]{0,12}(?![\s\S])~u', $before)) {
            return false;
        }
        $sizes = implode('', array_map('strlen', (array) preg_split('~[ ,/]+~', $run)));

        return strlen($sizes) >= 6 && str_contains($sizes, '1') && str_contains($sizes, '2') && ! str_contains($sizes, '111');
    }

    /** Amounts written in thousands with a currency next to them, or ending in "000", are not phone numbers (B62). */
    private static function isAmount(string $run, string $before, string $after): bool
    {
        if (! preg_match('~^[1-9][0-9]{0,2}(?:[ .,][0-9]{3})+(?:[.,][0-9]{1,2})?$~u', $run) || preg_match('~\+ ?$~u', $before)) {
            return false;
        }
        $currency = self::CURRENCY;

        return (bool) (preg_match('~^ ?'.$currency.'(?![\p{L}\p{N}])~u', $after)
            || preg_match('~(?:^|[^\p{L}\p{N}])'.$currency.' ?$~u', $before)
            || preg_match('~[0-9][ .,]000$~u', $run));
    }
}
