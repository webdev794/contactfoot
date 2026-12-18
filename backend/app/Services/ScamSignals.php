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
    private const TLD = 'com|net|org|info|biz|io|co|app|xyz|online|site|shop|store|ly|gl|tv|africa|sn|ci|cm|ng|gh|ma|fr|be|ch|de|uk|es|pt|ru|cn|ke|za|tn|dz|ml|bf|ne|tg|bj|ga|cd|cg|gn|mr|ug|tz|rw|et|eg|br|ao|mz|cv|us|ca|ae|qa|sa|lu|nl|eu|me|top|space|ee|tk|icu|vip|cc|ws';

    private const SEPARATORS = '[ .\-_*·|\/\\\\]';

    /** Number words of the 8 site languages, read as digits for phone numbers (offerChecker.ts NUMBER_WORDS). */
    private const NUMBER_WORDS = [
        '0' => 'zero zéro cero null ноль нуль صفر',
        '1' => 'one un une uno um uma eins один одна واحد',
        '2' => 'two deux dos dois duas zwei zwo два две اثنان اثنين',
        '3' => 'three trois tres três drei три ثلاثة ثلاثه ثلاث',
        '4' => 'four quatre cuatro quatro vier четыре اربعة اربعه اربع',
        '5' => 'five cinq cinco fünf пять خمسة خمسه خمس',
        '6' => 'six seis sechs шесть ستة سته ست',
        '7' => 'seven sept siete sete sieben семь سبعة سبعه سبع',
        '8' => 'eight huit ocho oito acht восемь ثمانية ثمانيه ثمان',
        '9' => 'nine neuf nueve nove neun девять تسعة تسعه تسع',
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
     * What the club pays for (B91: only these make "the club pays …" harmless; offerChecker.ts CLUB_PAYS_FOR). B93: costs,
     * fees or "everything" followed by an amount ("To join the club pay the fees: 20 000 F") is a request to pay, not
     * something the club pays (a salary after the amount still is).
     */
    private const CLUB_PAYS_FOR = '(?:(?:travel|trips?|flights?|tickets?|plane|airfare|transport\p{L}*|accommodation|lodging|housing|hotels?|rooms?|food|meals?|board|kit|equipment|visas?|medical|insurance|school\p{L}*|salar\p{L}*|wages?|voyages?|d[ée]placements?|billets?|vols?|avion|h[ée]bergement|logement|h[ôo]tel|repas|nourriture|[ée]quipement|maillots?|soins|assurance|salaires?|viajes?|vuelos?|billetes?|pasajes?|transporte|alojamiento|hospedaje|comida|alimentaci[óo]n|equipaci[óo]n|equipo|visado|seguro|sueldo|viage(?:m|ns)|voos?|passage(?:m|ns)|bilhetes?|alojamento|hospedagem|alimenta[çc][ãa]o|equipamento|visto|sal[áa]rio|reise\p{L}*|flug\p{L}*|unterkunft|verpflegung|essen|ausr[üu]stung|visum|versicherung|gehalt|anreise|дорог\p{L}*|перел[её]т\p{L}*|билет\p{L}*|проезд|поездк\p{L}*|проживани\p{L}*|жиль\p{L}*|гостиниц\p{L}*|отел\p{L}*|питани\p{L}*|экипировк\p{L}*|форм\p{L}*|виз\p{L}*|страховк\p{L}*|зарплат\p{L}*)'.self::END.'|(?:tuition|costs?|expenses|fees?|everything|all|scolarit[ée]|frais|co[ûu]ts?|d[ée]penses|tout|tous|matr[íi]cula|gastos|costes?|costos?|todo|despesas|custos?|tudo|kosten|alles|расход\p{L}*|вс[её])'.self::END.'(?!'.self::CLUB_FEE_AMOUNT.'))';

    private const CLUB_FEE_AMOUNT = '[^.!?\n0-9]{0,20}(?!(?:19|20)[0-9]{2}(?![0-9]|[ .,][0-9]{3}))(?:[0-9]{1,3}(?:[ .,][0-9]{3})+|[0-9]{3,}|[0-9]+ ?(?:k|[$€£₦₵₽¥]|euros?|eur|usd|dollars?|francs?|f|f ?cfa|cfa|reais|naira|cedis?|руб\p{L}*)'.self::END.')(?![^.!?\n]{0,30}'.self::SALARY.')|[^.!?\n0-9]{0,20}(?:[$€£₦₵₽¥]|us\$|r\$) ?[0-9]';

    /** Football positions written in short ("DM", "FB": not "direct message" or Facebook, B90). */
    private const POSITION = '(?:gk|cb|dc|lb|rb|lwb|rwb|fb|wb|dm|cdm|mdc|cm|mc|am|cam|moc|lm|rm|lw|rw|cf|st|ss|dd|dg|md|mg|ad|ag|bu|mo|dfc|mcd|mco|ld|li|zag|vol|mei|iv|zm|zdm|zom)';

    private const POSITION_LINK = ' ?(?:,|\/|or|ou|o|e|y|et|and|und|oder|или) ?(?:en |in |au |as )?';

    /** B93: a handle after "FB", "DM" or "line" ("FB: sahel_tel", "by line: sahel77"): the exemptions never hide it. */
    private const HANDLE_AFTER = '(?: ?[:=] ?| )@?[a-z][a-z0-9_.]{0,29}(?:[0-9_]|\.[a-z0-9])';

    /** A salary or a monthly price ("par mois", "salary", "月薪"…): an amount before it is not a request to pay. */
    private const SALARY = '(?:par mois|\/ ?mois|per month|a month|\/ ?month|monthly|mensuel|por mes|al mes|mensual|por m[êe]s|mensal|im monat|pro monat|monatlich|в месяц|ежемесячн|每月|月薪|شهري|في الشهر|salaire|salary|salario|sal[áa]rio|gehalt|зарплат|工资|راتب)';

    /** Words about goals, matches, seasons, shirts or sizes before or after a list of small numbers (offerChecker.ts STATS). */
    private const STATS = 'goals?|buts?|matchs?|matches|games?|apps|appearances|assists?|stats?|statisti\p{L}*|seasons?|saisons?|shirts?|jerseys?|maillots?|dorsal\p{L}*|camis\p{L}*|goles|partidos|temporadas?|gols|jogos|partidas|tore|spiele|trikot\p{L}*|голы|голов|матч\p{L}*|игр\p{L}*|сезон\p{L}*|اهداف|الاهداف|مباريات|المباريات|موسم|المواسم|قميص|points|pts|minutes|tailles?|sizes?|tallas?|tamanhos?|gr[öo](?:ß|ss)en?|pointures?|размер\p{L}*|مقاس\p{L}*';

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

    /** Tests switch NFKC off to check that hosts without the intl extension give the same results. */
    public static bool $useNfkc = true;

    /** @var array<string, string>|null flag => PCRE pattern */
    private static ?array $rules = null;

    /** @return array<string, string> flag => PCRE pattern (offerChecker.ts OFFER_CHECK_RULES, same strings) */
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
        $bare = '(?!(?:19|20)[0-9]{2}(?![0-9]|[ .,][0-9]{3}))(?:[0-9]{1,3}(?:[ .,][0-9]{3})+|[0-9]{3,}|[0-9]+ ?k'.$endl.')(?![0-9]| ?(?:%|percent|pour ?cent|por ?cien\p{L}*|por ?cento|prozent|процент|videos?|vid[ée]os?|v[íi]deos?|photos?|fotos?|clips?|images?|pictures?|pics?|minutes?|mins?|km|m'.$end.'|cm|kg|players?|joueurs?|jugador\p{L}*|jogador\p{L}*|spieler|followers?|abonn\p{L}*|seguidor\p{L}*|views?|vues|likes?|matches|matchs?|games?|partidos?|jogos?|spiele|goals?|buts?|hours?|heures?|horas?|stunden|days?|jours|d[íi]as|tage|places?|plazas|lugares|pl[äa]tze|seats|spectat\p{L}*|espectador\p{L}*|zuschauer|fans|supporters|personnes|people|personas|pessoas|видео|фото|минут|игрок\p{L}*|матч\p{L}*|мест\p{L}*|зрител\p{L}*|человек|час\p{L}*|дн\p{L}*|视频|照片|分钟|球员|比赛|小时|天|فيديو|صور|دقيق|لاعب|مباري|مباراة|ساع\p{L}*|يوم))';
        // A salary or a monthly price after the amount is not a request to pay ("On paie 300 000 F par mois").
        $notSalary = '(?![^.!?\n]{0,30}'.self::SALARY.')';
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
            // Russian
            '(?:отправ|перевед|переве|перечисл|скин|вышл|пришл)\p{L}*|'.$b.'(?:сбор|комисси|внес|внест)\p{L}*',
            // Chinese ("费用" alone is a price, B85)
            '发给|转给|汇给|寄给|打给|转到|打到',
            // Arabic
            'ارسل|ابعث|ابعت|حولوا|عمول[ةه]',
        ];
        $money = [
            // French
            'frais',
            'pay(?:er|ez|é|ée|ement)'.$end,
            'paiement',
            'd[ée]p[ôo]t',
            'cotisation',
            'caution',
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
            $b.'cash(?:app)?'.$end.'|prize money|gift ?card|bitcoin|crypto|usdt|binance|paypal|skrill',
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
            // German
            'bezahl|zahlung|zahlen sie|geb[üu]hr|[üu]berweis|kaution|anzahlung|bargeld',
            'geld (?:senden|schicken)|(?:senden|schicken) sie (?:\p{L}+ )?geld',
            // Russian
            'оплат|заплат|плат[её]ж|взнос|залог|депозит|наличн',
            'регистрационн\p{L}* сбор',
            '(?:отправ|перевед|переве|скин|вышл|пришл)\p{L}* (?:\p{L}+ )?(?:деньг|денег|сумм)|денежн\p{L}* перевод|перевод\p{L}* денег',
            // Arabic (alef forms are written "ا": see normalizeText)
            'ادفع|تدفع|يدفع|الدفع|دفع (?:رسوم|مبلغ|المال)|رسوم|حوال[ةه]|تحويل (?:مالي|الاموال|المال|الفلوس|مبلغ)',
            'فلوس|اموال|عربون|كاش|ويسترن|موني ?جرام|اورنج موني|اورانج موني',
            // Chinese
            '付款|支付|缴费|缴纳|交费|报名费|试训费|测试费|注册费|手续费|中介费|押金|保证金|定金|订金|转账|汇款|打款|打钱|西联|现金|奖金|速汇金',
            // Transfer services and mobile money
            'western ?union|money ?gram|ria money|world ?remit|remitly|taptap ?send|lemfi|express union',
            'mobile ?money|orange ?money|mtn ?momo|'.$b.'momo'.$end.'|m-?pesa|airtel money|moov money|free money|ecocash|flooz|'.$b.'t-?money'.$end.'|wizall',
            'wave (?:money|mobile)|(?:par|via|by|sur|on|por|pelo|per|через|عبر) wave'.$end,
            // B84: a request to pay or send right before an amount without a currency ("verser 20 000", "Envoie-moi
            // 50 000", "Send 50k", "Кинь 500", "حول 5000"); in Chinese with 元/块 ("先交500元", "转500元给我"). B91: also
            // someone who takes, asks or charges an amount ("Le club prend 50 000 F", "El club cobra 200 euros").
            $b.'(?:vers(?:er|ez|e)|envoi(?:e|es)?|envoy(?:er|ez|ons)|pa(?:ie|ye|yez|yer)|d[ée]pos(?:e|ez|er)|transf[ée]r(?:e|ez|er)|r[ée]gl(?:e|ez|er)|prend(?:s|ent|re)?|demand(?:e|es|ent|er)|exig(?:e|es|ent|er)|r[ée]clam(?:e|es|ent|er)|send|pay|transfer|wire|drop|deposit|takes?|charges?|asks?(?: for)?|demands?|env[íi](?:a|e|en|ar|ame)|mand(?:a|e|en|ar|ame)|pag(?:a|ue|uen|ar)|abon(?:a|e|en|ar)|ingres(?:a|e|en|ar)|deposit(?:a|e|en|ar)|transfier(?:a|e|en)|transfir(?:a|am)|cobr(?:a|an|am|ar|o)|pid(?:e|en)|ped(?:e|em)|exig(?:e|en|em)|[üu]berweis(?:e|en|t)|schick(?:e|en|t)?|sende|senden|verlang(?:t|en)|nimmt|nehmen|перевед\p{L}*|переве(?:ди|дите)|скин\p{L}*|кин(?:ь|ьте)|отправ\p{L}*|внес(?:и|ите|ти)|заплат\p{L}*|оплат\p{L}*|бер[её](?:т|м)|берут|возьм(?:ёт|ет|ут)|требу(?:ет|ют)|прос(?:ит|ят)|حول|حولي|حولوا|ارسل|ارسلي|ابعث|ابعت|ادفع|تحويل|ياخذ|ياخذون|يطلب|يطلبون)(?:[ -](?:me|moi|nous|us|him|her|lui|leur|mir|uns|мне|нам|لي))? '.$bare.$notSalary,
            '(?:交|转|付|打|汇|充|收取?)(?:我|给我)?[0-9][0-9,.]* ?(?:元|块|美元|欧元|万)',
            // B84: a contribution, charge, cost or phone credit with an amount ("Participation de 25 000 F", "processing
            // cost 100$", "Top up my airtime with 5000").
            $b.'(?:participation|participa[çc][ãa]o|contribution|contribu(?:e|er|ez|te|ir)|contribuci[óo]n|contribui[çc][ãa]o|aporte|beitrag|unkosten|charges?|costs?|airtime|cr[ée]dit|recharge|top ?up|مساهم[ةه])'.$end.'(?:[ :]+\p{L}+){0,3}[ :]+(?:[$€£₦₵₽¥] ?)?'.$bare.$notSalary,
            // B84: an amount for the trial, the file or the registration ("Kosten von 200 Euro für die Probe"). Only the
            // last 3 digits of a long number are read (same matches as "[0-9]{3,}" or "12 000"; B92).
            '(?:[0-9]{3}|[0-9] ?(?:[$€£₦₵₽¥]|euros?|eur|usd|dollars?|naira|f ?cfa|cfa|francs?|f'.$end.')|[$€£₦₵₽¥] ?[0-9]+)(?: \p{L}+){0,2} (?:for (?:the )?(?:trial|test|registration|form|application|file)|pour (?:l[\'’] ?|le |la )?(?:essai|test|dossier|inscription|formulaire)|para (?:la |el |a |o )?(?:prueba|inscripci[óo]n|registro|teste|inscri[çc][ãa]o|formulario|formul[áa]rio)|f[üu]r (?:die |das |den )?(?:probe\p{L}*|anmeldung|registrierung|bewerbung|test)|за (?:просмотр|регистрац\p{L}*|участие|оформлени\p{L}*)|(?:مقابل|من اجل) (?:الاختبار|التسجيل|التجرب[ةه]))'.$end,
            // Brazilian Pix transfers and "une petite enveloppe" (a bribe).
            $b.'(?:um|o|no|via|por|de|faz|fazer|manda|mande) pix'.$end.'|'.$b.'pix de [0-9]|chave pix|petite enveloppe',
            // An amount together with a request to pay or send ($amount and $request above, anywhere in the text).
            '^(?=[\s\S]*(?:'.implode('|', $amount).'))(?=[\s\S]*(?:'.implode('|', $request).'))',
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
            // "MP-moi", "per DM", "per PN", "al DM" (football positions "in DM or CM" are taken out first: notSigns())
            $bl.'(?:dm|inbox|mp)[ -](?:me|moi)'.$endl.'|(?:^|[^a-z0-9 ]|[^0-9 ] )pm[ -](?:me|moi)'.$endl.'|'.$bl.'(?:my|mes|en|par|in|by|via|por|em|per|al) dms?'.$endl.'|'.$bl.'per pn'.$endl.'|'.$bl.'(?:on|sur|en|via|par|no|na|em|auf|by|por|pelo) (?:insta|ig|fb|snap|vk|tg)'.$endl.'|'.$b.'(?:en|par) mp'.$end.'|'.$b.'(?:por|al) (?:md|privado)'.$end.'|'.$b.'no (?:pv|privado)'.$end.'|в личк|'.$b.'в лс'.$end.'|私信|私聊|على الخاص|راسلني خاص',
            // Free email addresses
            $b.'(?:gmail|yahoo|hotmail|ymail|proton ?mail)|@outlook\.|@icloud\.|@live\.|جيميل|جي ميل|هوتميل|ياهو',
        ];
        $visa = [
            'visa (?:garanti|assuré)|guaranteed visa|visa guaranteed',
            'visado (?:garantizado|asegurado)|visa garantizada|visto (?:garantido|assegurado)',
            'visum garantiert|garantiert\p{L}* visum',
            'гарантированн\p{L}* виз|виз\p{L}* гарантирован',
            '保证签证|签证保证|包签证|包办签证|保签',
            'تاشير[ةه] مضمون|ضمان التاشير|فيزا مضمون',
        ];
        $contract = [
            'contrat (?:garanti|assuré)|signature (?:garantie|assurée)|guaranteed (?:contract|signing)|contract guaranteed',
            // "100%" only next to a promise ("100% sûr", "garanti à 100%"), not "I gave 100% in training"
            '100 ?% ?(?:garanti|guarantee|assur|sure|s[uû]r|segur|garantiz|garantid|garantiert|sicher|гарант|保证|مضمون)|(?:garanti|guaranteed|assur[ée]|garantizad|garantid|garantiert|гарантирован)\p{L}* (?:à |a |zu |на )?100 ?%|保证100 ?%|مضمون 100 ?%',
            'contrato (?:garantizado|asegurado|garantido)|fichaje garantizado|assinatura garantida',
            'vertrag garantiert|garantiert\p{L}* vertrag|vertragsgarantie',
            'гарантированн\p{L}* контракт|контракт гарантирован',
            '保证合同|合同保证|保证签约|包签约',
            'عقد (?:احترافي )?مضمون|توقيع مضمون',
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
        ];
        $identity = [
            'passeport|passport|carte d[\'’]identit[ée]|pi[eè]ce d[\'’]identit[ée]|'.$b.'cni'.$end.'|id card|identity card|copy of your id|national id',
            'pasaporte|passaporte|documento de identi|bilhete de identidade|c[ée]dula',
            'reisepass|personalausweis|ausweiskopie|kopie (?:ihres|deines) (?:ausweises|passes)',
            'паспорт|удостоверени\p{L}* личности',
            '护照|身份证',
            'جواز (?:ال)?سفر|بطاق[ةه] (?:ال)?هوي[ةه]|الهوي[ةه] الوطني[ةه]',
        ];
        $pattern = fn (array $parts) => '~'.implode('|', $parts).'~u';

        return self::$rules = [
            'asks_for_money' => $pattern($money),
            'guaranteed_visa' => $pattern($visa),
            'guaranteed_contract' => $pattern($contract),
            'private_contact' => $pattern($privateContact),
            'urgency' => $pattern($urgency),
            'identity_documents' => $pattern($identity),
        ];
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
        // The NOT_SIGNS phrases taken out, one space for each run of spaces left (as in normalizeText).
        $normalized = (string) preg_replace('~ {2,}~', ' ', (string) preg_replace(self::notSigns(), ' ', $normalized));
        $words = self::wordForm($normalized);
        $plain = self::withoutAccents($words);
        $flags = [];
        $score = 0;
        foreach (self::rules() as $flag => $pattern) {
            if (preg_match($pattern, $normalized) || ($words !== $normalized && preg_match($pattern, $words))
                || ($flag === 'private_contact' && (self::misspeltApp($words)
                    || ($plain !== $words && (preg_match($pattern, $plain) || self::misspeltApp($plain)))))) {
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
     * "CB, FB"), "defensive line:", "frais" meaning fresh.
     */
    private static function notSigns(): string
    {
        $end = self::END;

        return '~'.implode('|', [
            // B93: "to join the club", "pour rejoindre le club", "para entrar al club" are taken out first, so a request to pay
            // that follows ("To join the club pay the fees") is not read as "the club pays".
            self::B.'(?:to join|join(?:ing)?|rejoindre|rejoins|rejoignez|int[ée]grer|entrer (?:au|dans)|entrar (?:al|en|no|na|ao|para)|unir(?:te|se) a|ingresar (?:al|en)|ingressar (?:no|em))(?: (?:the|our|this|a|le|notre|ce|el|nuestro|este|un|o|nosso|esse|um))? (?:club|clube|verein|klub|клуб)'.$end,
            '(?:club|clube|verein|klub|клуб)(?: (?!you|vous|tu|usted|ustedes|voc[êe]|du|sie|ты|вы|where|o[uù]|donde|onde|wo|где|fees?|frais|cuotas?|taxas?|tarifas?|geb[üu]hr|сбор|взнос)[\p{L}-]+)? (?:pays|(?:will|would|shall|can|could|must|should|may|might|to|does|did|also|always) pay|paie|paye|payera|paiera|prend en charge|prendra en charge|covers?|paga|pagar[áa]?|cubre|cobre|assume|asume|zahlt|bezahlt|[üu]bernimmt|erstattet|verse|versera|оплачивает|оплатит|платит|бер[её]т на себя|покрывает)(?:(?:[ \'’][\p{L}-]+){0,3}[ \'’]'.self::CLUB_PAYS_FOR.'|(?=[^.!?\n]{0,40}'.self::SALARY.'))',
            // B91: paid by the club ("payé par le club", "lo paga el club", "vom Verein bezahlt", "оплачивается клубом").
            '(?:pay[ée]e?s?|pris(?:es?)? en charge|couvert(?:e|s|es)?|rembours[ée]e?s?|financ[ée]e?s?|offert(?:e|s|es)?) par (?:le |notre |ce |l[\'’] ?)?club'.$end.'|(?:paid(?: for)?|covered|funded|reimbursed|sponsored) by (?:the |our |this )?club'.$end,
            '(?:(?:lo|la|los|las) )?(?:paga|pagan|pagar[áa]|cubre|financia) (?:el|nuestro|este) club'.$end.'|(?:pagad[oa]s?|cubiert[oa]s?|financiad[oa]s?|costead[oa]s?) por (?:el|nuestro|este) club'.$end,
            '(?:pag[oa]s?|pagad[oa]s?|cobert[oa]s?|custead[oa]s?|financiad[oa]s?) pel[oa] clube|(?:paga|pagam|pagar[áa]) o clube',
            'vom (?:verein|klub|club) (?:bezahlt|[üu]bernommen|getragen|erstattet|finanziert)|(?:zahlt|bezahlt|[üu]bernimmt) (?:der|unser) (?:verein|klub|club)',
            '(?:оплачива\p{L}*|оплачен\p{L}*|покрыва\p{L}*) клубом|за сч[её]т клуба|(?:оплачивает|оплатит|платит|покрывает) клуб',
            // B93: not when an amount follows ("加入俱乐部支付500元"); a monthly salary may ("支付每月5000元工资").
            '(?:俱乐部|球队)(?:将|会|负责)?(?:支付|承担|负担|报销|提供)(?![^。，,！？!?\n月薪资]{0,8}[0-9][0-9,.]* ?(?:元|块|美元|欧元|万)(?!工资|薪))|由(?:俱乐部|球队)(?:支付|承担|负责)',
            '(?:ال)?نادي(?: \p{L}+)? (?:يدفع|سيدفع|يتكفل|سيتكفل|يتحمل|سيتحمل)|(?:يدفع|سيدفع|يتكفل|سيتكفل|يتحمل|سيتحمل) (?:ال)?نادي|على (?:حساب|نفق[ةه]) (?:ال)?نادي',
            '(?:referee|arbitre|[áa]rbitro|schiedsrichter|судь\p{L}*|裁判|الحكم)(?:[\'’]s)? (?:signal|сигнал)',
            // B90: positions ("DM or CM", "CB, FB", "je joue en DM"), "defensive line:", "frais" meaning fresh.
            self::BL.'(?:dm|fb)(?='.self::POSITION_LINK.self::POSITION.self::ENDL.')|'.self::BL.self::POSITION.self::POSITION_LINK.'(?:dm|fb)'.self::ENDL.'(?!'.self::HANDLE_AFTER.')',
            self::B.'(?:play\p{L}*|jou(?:e|es|ent|er|ons|ez|ais|ait)|[ée]volu\p{L}*|jueg(?:o|a|as|an)|jugar|jog(?:o|a|as|am|ar)|spiel(?:e|t|en)|игра\p{L}*)(?: [\p{L}\'’]+){0,3}? (?:dm|fb)'.self::ENDL.'(?! (?:me|moi)'.self::ENDL.'|'.self::HANDLE_AFTER.')',
            self::B.'(?:defensive|defen[cs]e|back|front|attacking|midfield|high|deep|offside|hold the|first|second|last|touch|goal|halfway|half-way|starting|final|by) line'.self::ENDL.'(?!'.self::HANDLE_AFTER.'| ?(?:id|app)'.self::ENDL.')',
            self::B.'(?:est|sont|suis|sommes|[êe]tes|es|[êe]tre|reste|restent|rester|fait|semble|semblent|tr[èe]s|bien|assez|trop|plus|toujours|encore|c[\'’]est) frais'.$end.'(?! (?:de|du|des|d[\'’]))|'.self::B.'frais et (?:dispos?|pr[êe]ts?|repos[ée]s?|en forme|motiv[ée]s?)'.$end,
            // B88: a fee or payment that is denied ("no fee is ever asked", "aucun frais", "keine Gebühr", "不收任何费用").
            self::B.'(?:no|aucune?s?|sans|pas de|jamais de|z[ée]ro|never|without|sin|ning[úu]na?|sem|nenhuma?|keine?n?|ohne|без|никаких)(?: (?!pa[yig]|zahl|bezahl|оплат|плат)[\p{L}\'’-]+){0,2} (?:fees?|frais|payments?|paiements?|cuotas?|pagos?|taxas?|pagamentos?|geb[üu]hr\p{L}*|zahlung\p{L}*|взнос\p{L}*|оплат\p{L}*|плат\p{L}*|сбор\p{L}*)'.$end.'|geb[üu]hrenfrei|不(?:收|需要?|用)(?:取|交|付)?(?:任何)?(?:试训|报名|注册)?费用?|(?:بدون|بلا|دون)(?: \p{L}+){0,2} (?:رسوم|دفع|مصاريف)',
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
     * digits, full-width and maths letters without it), digits of every script as 0-9, no invisible characters or
     * Arabic short vowels, spaces as plain spaces and one space for a run of spaces (B92), Arabic alef forms as "ا" and
     * "ى" as "ي", lower case.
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
        $text = (string) preg_replace('/[\x{00AD}\x{034F}\x{061C}\x{0640}\x{064B}-\x{065F}\x{0670}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{206F}\x{20E3}\x{3164}\x{FE00}-\x{FE0F}\x{FEFF}\x{FFA0}]/u', '', $text);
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
        $text = str_replace('ى', 'ي', $text);
        // B85: a full stop between a word and a capitalised short word that is also a web address ending ("Dakar.Ma
        // famille") is a new sentence, not a link.
        $text = (string) preg_replace('/(\p{Ll})\.(?=(?:Ma|Me|De|Es|Ne|Et|Sa|Ca|Us|Be|Co)(?![\p{L}\p{N}]))/u', '$1. ', $text);

        return mb_strtolower($text, 'UTF-8');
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
     * as ",".
     */
    public static function numericForm(string $normalized): string
    {
        static $words = null;
        $words ??= array_merge(...array_map(
            fn ($digit, $list) => array_fill_keys(explode(' ', $list), (string) $digit),
            array_keys(self::NUMBER_WORDS),
            self::NUMBER_WORDS,
        ));
        $text = (string) preg_replace('~[‐‑‒–—―−]~u', '-', $normalized);
        $text = (string) preg_replace('~[·•∙・‧|\~]~u', '.', $text);
        $text = (string) preg_replace('~[،、]~u', ',', $text);
        $text = strtr($text, self::CJK_DIGITS);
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
            // Any ending followed by a path ("linktr.ee/sahel", "sahel.club/apply")
            '[\p{L}\p{N}_-]\.[a-z]{2,10}\/[\p{L}\p{N}]',
            $b.'(?:wa ?\. ?me|(?:t|m|ig|fb)\.me|wa\.link|me ?\. ?wa)(?![\p{L}\p{N}])|'.$b.'(?:t|ig|fb) ?\. ?me ?\/',
            // A social media handle: "@sahel", "insta: sahel", "Snap: sahel_tel"
            '(?:^|[^\p{L}\p{N}_.@-])@[\p{L}_][\p{L}\p{N}_.]{1,29}',
            $b.'(?:insta(?:gram)?|ig|snap(?:chat)?|tik ?tok|fb|facebook|telegram|tg|twitter|vk|skype|line|kakao(?:talk)?) ?[:=] ?@?[\p{L}\p{N}_][\p{L}\p{N}_.]{1,29}',
            // Without ":" when the name has "_", "." or a digit (B84): "insta sahel_tel", "fb sahel.tel", "my snap is sahel_tel"
            $bl.'(?:insta(?:gram)?|ig|snap(?:chat)?|tik ?tok|fb|facebook|telegram|tg|twitter|vk|skype|kakao(?:talk)?)(?: (?:is|est|es|é|ist|id))? @?[a-z_][a-z0-9_]*(?:[_0-9]|\.[a-z0-9])',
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
            if (! self::isNumberList($run, $listBefore, mb_substr($clean, $end, 15)) && ! self::isAmount($run, $before, $after)) {
                return true;
            }
        }

        return false;
    }

    private static function phoneAfterPhoneWord(string $numeric): bool
    {
        preg_match_all('~\+?[0-9][0-9 ().\/_,:\r\n-]{6,}[0-9]~u', $numeric, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$run, $byteOffset]) {
            if (strlen((string) preg_replace('~[^0-9]~', '', $run)) < 8) {
                continue;
            }
            $start = mb_strlen(substr($numeric, 0, $byteOffset));
            $end = $start + mb_strlen($run);
            $before = mb_substr($numeric, max(0, $start - 30), $start - max(0, $start - 30));
            if (preg_match('~(?:(?:^|[^\p{L}])(?:num[ée]ro|n[úu]mero|numbers?|nummer|n[°º]|tel|t[ée]l[ée]phone|telefone?|phone|call|appel\p{L}*|contact\p{L}*|номер|телефон|رقم|هاتف|whatsapp|wa)(?:[ -](?:me|moi|nous|us|mich|мне))?(?: (?:on|at|au|sur|al|no|unter|по))?|电话|手机)[ :.,-]*(?![\s\S])~u', $before)
                && ! preg_match('~(?:(?:^|[^\p{L}\p{N}])(?:'.self::STATS.')|进球|比赛|赛季|球衣|出场|尺码)(?:[ :,.-]+\p{L}+){0,2}[ :,.-]*(?![\s\S])~u', $before)
                && ! preg_match('~^(?:19|20)[0-9]{2}(?:[ .,\/\r\n-]+(?:19|20)[0-9]{2})+$~u', $run)
                && ! self::isFormationList($run)
                && ! self::isAmount($run, mb_substr($numeric, max(0, $start - 12), $start - max(0, $start - 12)), mb_substr($numeric, $end, 12))) {
                return true;
            }
        }

        return false;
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
        if (preg_match('~(?:(?:^|[^\p{L}\p{N}])(?:'.$stats.')|进球|比赛|赛季|球衣|出场|尺码)(?:[ :,.-]+\p{L}+){0,2}[ :,.-]*(?![\s\S])~u', $before)
            || preg_match('~^[ :,.-]*(?:(?:'.$stats.')(?![\p{L}])|进球|比赛|赛季|球衣|出场)~u', $after)) {
            return true;
        }
        if (preg_match('~(?:num[ée]ro|n[úu]mero|numbers?|nummer|n[°º]|tel|t[ée]l[ée]phone|telefone?|phone|call|appel\p{L}*|contact\p{L}*|номер|телефон|电话|手机|رقم|هاتف|whatsapp|wa)[^0-9]{0,12}(?![\s\S])~u', $before)) {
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
