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

    /** Common endings of web addresses (not words such as "club", "pro" or "live", often typed after a full stop). */
    private const TLD = 'com|net|org|info|biz|io|co|app|xyz|online|site|shop|store|ly|gl|tv|africa|sn|ci|cm|ng|gh|ma|fr|be|ch|de|uk|es|pt|ru|cn|ke|za|tn|dz|ml|bf|ne|tg|bj|ga|cd|cg|gn|mr|ug|tz|rw|et|eg|br|ao|mz|cv|us|ca|ae|qa|sa|lu|nl|eu';

    private const SEPARATORS = '[ .\-_*·|\/\\\\]';

    private const NUMBER_WORD = '(?:zero|z[ée]ro|cero|one|un|une|uno|um|uma|two|deux|dos|dois|duas|three|trois|tres|tr[êe]s|four|quatre|cuatro|quatro|five|cinq|cinco|six|seis|seven|sept|siete|sete|eight|huit|ocho|oito|nine|neuf|nueve|nove)';

    private const CURRENCY = '(?:f ?cfa|cfa|xof|xaf|francs?|fr|f|eur|euros?|€|usd|us\$|\$|dollars?|gbp|£|pounds?|livres?|mad|dirhams?|dh|ngn|naira|₦|ghs|cedis?|₵|kes|zar|rands?|dzd|tnd|egp|gnf|cdf)';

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
            $b.'envo[yi]\p{L}*|transf[ée]r\p{L}*|'.$b.'vers(?:er|ez|e|ement)'.$end.'|'.$b.'r[ée]gl(?:er|ez)'.$end,
            // English
            $b.'(?:send|transfer|wire|bring)'.$end,
            // Spanish and Portuguese
            $b.'(?:env[íi](?:a|e|en|em|ar|ad|as|ame|anos)|mand(?:a|e|en|em|ar|ad|ame)|transfier(?:a|e|en)|transfir(?:a|am)|transferir|deposit(?:a|e|en|em|ar))'.$end,
            $b.'(?:cuota|tarifa|comisi[óo]n|matr[íi]cula|taxa|comiss[ãa]o)'.$end,
            // German
            $b.'(?:send(?:en|e|et)|schick(?:en|e|t))'.$end,
            // Russian
            '(?:отправ|перевед|переве|перечисл|скин|вышл|пришл)\p{L}*|'.$b.'(?:сбор|комисси)\p{L}*',
            // Chinese
            '发给|转给|汇给|寄给|打给|转到|打到|费用',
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
            'envoy(?:er|ez|e) (?:de l[\'’]argent|l[\'’]argent|[0-9])',
            'virement',
            'transf[ée]r(?:er|ez|e)? (?:de l[\'’]argent|d[\'’]argent|l[\'’]argent)',
            '(?:en esp[èe]ces|argent liquide|transcash|coupons? pcs|neosurf|carte cadeau)',
            // English
            $b.'fees?'.$end,
            $b.'pay(?:ing|ment)?'.$end,
            'deposit',
            'send (?:(?:us|me|him|her|the) )?(?:money|cash|[0-9$€£])',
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
            '付款|支付|缴费|缴纳|交费|报名费|手续费|中介费|押金|保证金|定金|订金|转账|汇款|打款|打钱|西联|现金|奖金|速汇金',
            // Transfer services and mobile money
            'western ?union|money ?gram|ria money|world ?remit|remitly|taptap ?send|lemfi|express union',
            'mobile ?money|orange ?money|mtn ?momo|'.$b.'momo'.$end.'|m-?pesa|airtel money|moov money|free money|ecocash|flooz|'.$b.'t-?money'.$end.'|wizall',
            'wave (?:money|mobile)|(?:par|via|by|sur|on|por|pelo|per|через|عبر) wave'.$end,
            // An amount together with a request to pay or send ($amount and $request above, anywhere in the text).
            '^(?=[\s\S]*(?:'.implode('|', $amount).'))(?=[\s\S]*(?:'.implode('|', $request).'))',
        ];
        $privateContact = [
            // WhatsApp, also misspelt ("whatsap", "watsapp", "wats app", "wasap"), and its local names
            $b.'w+h*a*t*[\'’]?s+ ?a+p+'.$end.'|'.$b.'wh?at+ap+'.$end.'|'.$b.'gu?asap|zapzap|(?:pelo|no|via|por) zap'.$end,
            'واتس|وتساب|واتزاب|ва[тц]+с?ап|вотс?ап',
            // Telegram, Signal, imo, Viber, WeChat
            't[eé]l[eé]?[gq]r[a]m|телеграм|телега|ت[ي]?ل[ي]?[غجك]رام|电报',
            'signal ?(?:app|:|\+?[0-9])|'.$b.'(?:on|sur|via|par|by|en|no|em|auf|per|por) (?:signal|imo)'.$end.'|'.$b.'imo ?(?:app|:|\+?[0-9])|ايمو',
            'v[iy]ber|فايبر|вайбер|wechat|weixin|微信',
            // Instagram, Snapchat, TikTok, Messenger
            'instagram|insta ?[:@]|'.$b.'ig ?:|snapchat|snap ?[:@]|tik ?tok|'.$b.'messenger'.$end.'|抖音|انستغرام|انستقرام|انستجرام|انستا|سناب|تيك ?توك|инстаграм|инсту|'.$b.'инста'.$end.'|снапчат|тик-?ток',
            // Free email addresses
            $b.'(?:gmail|yahoo|hotmail|ymail|proton ?mail)|@outlook\.|@icloud\.|@live\.',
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
            'contrat (?:garanti|assuré)|signature (?:garantie|assurée)|guaranteed (?:contract|signing)|contract guaranteed|100 ?%',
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
        $pattern = fn (array $parts) => '~'.implode('|', $parts).'~iu';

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
            self::normalizeText($text),
        );
        $words = self::wordForm($normalized);
        $flags = [];
        $score = 0;
        foreach (self::rules() as $flag => $pattern) {
            if (preg_match($pattern, $normalized) || preg_match($pattern, $words)) {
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
        $normalized = self::normalizeText($text);

        return self::contactFound($normalized, self::wordForm($normalized));
    }

    // ---- Normalisation (B81, offerChecker.ts normalizeText / wordForm) ---------------------------------------

    /**
     * The text as the rules read it: Unicode NFKC (when the intl extension is there; the character map below covers
     * digits, full-width and maths letters without it), digits of every script as 0-9, no invisible characters or
     * Arabic short vowels, spaces as plain spaces, Arabic alef forms as "ا" and "ى" as "ي", lower case.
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
        $text = (string) preg_replace_callback('/[^\x00-\x7F]/u', fn ($m) => self::plainChar($m[0]) ?? $m[0], $text);
        $text = (string) preg_replace('/\p{Zs}/u', ' ', $text);
        $text = (string) preg_replace('/[أإآٱ]/u', 'ا', $text);

        return mb_strtolower(str_replace('ى', 'ي', $text), 'UTF-8');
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
            default => null,
        };
    }

    /**
     * Second reading of a normalised text, for words written to escape the rules: digits inside words ("wh4tsapp");
     * "(at)", "[dot]", " dot com"; look-alike letters in words that mix them with Latin ones (or are made only
     * of them); letters written one by one ("w h a t s a p p", "s a h e l . c o m" → "sahel.com").
     */
    public static function wordForm(string $normalized): string
    {
        $tld = self::TLD;
        $text = (string) preg_replace_callback('~([a-z])([013457@$]+)(?=[a-z])~u', fn ($m) => $m[1].strtr($m[2], self::LEET), $normalized);
        $text = (string) preg_replace('~ *[\[({<] *(?:at|arobase|@) *[\]})>] *~u', '@', $text);
        $text = (string) preg_replace('~ *[\[({<] *(?:dot|point|punto|ponto|punkt) *[\]})>] *~u', '.', $text);
        $text = (string) preg_replace('~ +(?:dot|point|punto|ponto|punkt) +(?=(?:com|net|org|info|biz)(?![\p{L}\p{N}]))~u', '.', $text);
        $text = (string) preg_replace('~ +(?:at|arobase) +(?=[\p{L}\p{N}-]+ ?\. ?(?:'.$tld.')(?![\p{L}\p{N}]))~u', '@', $text);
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
            '~(^|[^\p{L}\p{N}])(\p{L}(?:'.self::SEPARATORS.'+\p{L}){2,})(?![\p{L}\p{N}])~u',
            fn ($m) => $m[1].preg_replace(str_contains($m[2], ' ') ? '~[ \-_*·|\/\\\\]~u' : '~[ .\-_*·|\/\\\\]~u', '', $m[2]),
            $text,
        );
    }

    // ---- Contact details and links ---------------------------------------------------------------------------

    private static function contactFound(string $normalized, string $words): bool
    {
        $b = self::B;
        $tld = self::TLD;
        $link = '~'.implode('|', [
            // A link or an email address
            '(?:https?:\/\/|www\.)[^\s]+',
            '[\p{L}\p{N}._+-]+ ?@ ?[\p{L}\p{N}-]+ ?\. ?[\p{L}]{2,}',
            // A bare domain ("sahel.com", "x.co", "sahel . com"), wa.me / t.me links
            '[\p{L}\p{N}_-]\.(?:'.$tld.')(?![\p{L}\p{N}_-])',
            '[\p{L}\p{N}_-] ?\. ?(?:com|org)(?![\p{L}\p{N}_-])',
            $b.'(?:wa ?\. ?me|(?:t|m|ig|fb)\.me|wa\.link)(?![\p{L}\p{N}])',
            // A social media handle: "@sahel", "insta: sahel", "Snap: sahel_tel"
            '(?:^|[^\p{L}\p{N}_.@-])@[\p{L}_][\p{L}\p{N}_.]{1,29}',
            $b.'(?:insta(?:gram)?|ig|snap(?:chat)?|tik ?tok|fb|facebook|telegram|tg|twitter) ?[:=] ?@?[\p{L}\p{N}_][\p{L}\p{N}_.]{1,29}',
        ]).'~iu';
        // A phone number written in words (en, fr, es, pt): eight number words in a row.
        $inWords = '~'.$b.self::NUMBER_WORD.'(?:[ ,.-]+'.self::NUMBER_WORD.'){7,}'.self::END.'~u';
        if (preg_match($link, $normalized) || preg_match($link, $words) || preg_match($inWords, $normalized)) {
            return true;
        }
        // Dates (2027-01-15, 15.01.2027, 15/01/2027, 15 01 2027) and seasons (2024-2025, 2024/25) are not phone numbers.
        $dates = '~(^|[^0-9.+-])(?:[0-9]{4}[-./][0-9]{1,2}[-./][0-9]{1,2}|[0-9]{1,2}[-./][0-9]{1,2}[-./][0-9]{4}|(?:19|20)[0-9]{2} ?[-/–] ?(?:(?:19|20)[0-9]{2}|[0-9]{2}))(?![0-9.-]?[0-9])~u';
        $spacedDates = '~(^|[^0-9.+ -]|[^0-9.+-] )(?:0?[1-9]|[12][0-9]|3[01]) (?:0?[1-9]|1[0-2]) (?:19|20)[0-9]{2}(?![ .-]?[0-9])~u';
        $clean = (string) preg_replace($spacedDates, '$1 ', (string) preg_replace($dates, '$1 ', $normalized));
        // A phone number: at least 8 digits, with spaces, dots, dashes or brackets between them.
        preg_match_all('~\+?[0-9][0-9 ().-]{6,}[0-9]~u', $clean, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$run, $byteOffset]) {
            if (strlen((string) preg_replace('~[^0-9]~', '', $run)) < 8) {
                continue;
            }
            // Lists of years ("2003 2004 2005") and of scores ("2-1 3-0 1-1") are not phone numbers either.
            if (preg_match('~^(?:19|20)[0-9]{2}(?:[ .-]+(?:19|20)[0-9]{2})+$~u', $run)
                || preg_match('~^1?[0-9] ?- ?1?[0-9](?: +1?[0-9] ?- ?1?[0-9])+$~u', $run)) {
                continue;
            }
            $start = mb_strlen(substr($clean, 0, $byteOffset));
            $end = $start + mb_strlen($run);
            $before = mb_substr($clean, max(0, $start - 12), $start - max(0, $start - 12));
            $after = mb_substr($clean, $end, 12);
            if (! self::isAmount($run, $before, $after)) {
                return true;
            }
        }

        return false;
    }

    /** Amounts written in thousands with a currency next to them, or ending in "000", are not phone numbers (B62). */
    private static function isAmount(string $run, string $before, string $after): bool
    {
        if (! preg_match('~^[1-9][0-9]{0,2}(?:[ .][0-9]{3})+(?:[.,][0-9]{1,2})?$~u', $run) || preg_match('~\+ ?$~u', $before)) {
            return false;
        }
        $currency = self::CURRENCY;

        return (bool) (preg_match('~^ ?'.$currency.'(?![\p{L}\p{N}])~iu', $after)
            || preg_match('~(?:^|[^\p{L}\p{N}])'.$currency.' ?$~iu', $before)
            || preg_match('~[0-9][ .]000$~u', $run));
    }
}
