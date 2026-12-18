// Rule-based scam-signal checker for offers received outside Contactfoot (message, social media).
// Shared by the website and the app. It is an automatic check of warning signs, not an AI and not a
// guarantee: the UI must say so. Signals come from the prototype's checker, plus mobile money and ID requests.
// Texts are translated in the apps: offer_checker.flags.<id>, offer_checker.level.<level>.
// Self-contained (no imports) so `node --test` can run offerChecker.test.ts directly.
// Server copy: backend/app/Services/ScamSignals.php (flags Community posts); both pass offerChecker.fixtures.json.

export type OfferCheckFlag =
    | 'asks_for_money'
    | 'guaranteed_visa'
    | 'guaranteed_contract'
    | 'private_contact'
    | 'urgency'
    | 'identity_documents';

export type OfferCheckLevel = 'low' | 'medium' | 'high';

export interface OfferCheckResult {
    /** 0–100, sum of the weights of the signals found. */
    score: number;
    level: OfferCheckLevel;
    /** Signals found, in rule order. */
    flags: OfferCheckFlag[];
}

// "(?![\p{L}])" = not followed by a letter, so "pay" does not match the French "pays" (country).
const END = '(?![\\p{L}])';

export const OFFER_CHECK_RULES: readonly { flag: OfferCheckFlag; weight: number; pattern: RegExp }[] = [
    {
        flag: 'asks_for_money',
        weight: 35,
        pattern: new RegExp(
            [
                // French
                `frais`,
                `pay(?:er|ez|é|ée|ement)${END}`,
                `paiement`,
                `d[ée]p[ôo]t`,
                `cotisation`,
                `caution`,
                `f\\s?cfa`,
                `\\bcfa${END}`,
                `envoy(?:er|ez) (?:de l'argent|l'argent|\\d)`,
                // English
                `\\bfees?${END}`,
                `\\bpay(?:ing|ment)?${END}`,
                `deposit`,
                `send (?:money|\\d)`,
                // transfer services and mobile money
                `western\\s?union`,
                `money\\s?gram`,
                `ria money`,
                `mobile money`,
                `orange money`,
                `mtn\\s?momo`,
                `\\bmomo${END}`,
                `m-?pesa`,
                `airtel money`,
                `moov money`,
                `wave (?:money|mobile)`,
                `(?:par|via|by|sur) wave${END}`,
            ].join('|'),
            'iu',
        ),
    },
    { flag: 'guaranteed_visa', weight: 25, pattern: /visa (?:garanti|assuré)|guaranteed visa|visa guaranteed/iu },
    {
        flag: 'guaranteed_contract',
        weight: 20,
        pattern: /contrat (?:garanti|assuré)|signature (?:garantie|assurée)|guaranteed (?:contract|signing)|contract guaranteed|100 ?%/iu,
    },
    {
        flag: 'private_contact',
        weight: 10,
        pattern: /whats\s?app|telegram|signal app|@gmail\.|@yahoo\.|@hotmail\.|@outlook\.|\bgmail\b|\byahoo\b|\bhotmail\b/iu,
    },
    {
        flag: 'urgency',
        weight: 10,
        pattern:
            /urgent|derni[eè]re chance|places limit[ée]es|avant (?:vendredi|lundi|mardi|mercredi|jeudi|samedi|dimanche|demain|ce soir)|aujourd'hui|imm[ée]diatement|last chance|limited (?:places|spots|seats)|by (?:monday|tuesday|wednesday|thursday|friday|saturday|sunday|tomorrow|tonight)|\btoday\b|right now|act now|immediately/iu,
    },
    {
        flag: 'identity_documents',
        weight: 10,
        pattern: /passeport|passport|carte d'identit[ée]|pi[eè]ce d'identit[ée]|\bcni\b|id card|identity card|copy of your id|national id/iu,
    },
];

export const offerCheckLevel = (score: number): OfferCheckLevel => (score >= 50 ? 'high' : score >= 20 ? 'medium' : 'low');

/** Looks for scam warning signs in an offer text. */
export function checkOffer(text: string): OfferCheckResult {
    const flags: OfferCheckFlag[] = [];
    let score = 0;
    for (const rule of OFFER_CHECK_RULES) {
        if (rule.pattern.test(text)) {
            flags.push(rule.flag);
            score += rule.weight;
        }
    }
    score = Math.min(100, score);
    return { score, level: offerCheckLevel(score), flags };
}

// ---- Contact details and links (My space › Messages, Contactfoot Protect) --------------------------------
// Rule-based, like the checker above: nothing is hidden, the reader is warned.

// A link or an email address.
const LINK_OR_EMAIL = /(?:https?:\/\/|www\.)\S+|[\w.+-]+@[\w-]+\.[\w.-]+/iu;
// A phone number: at least 8 digits, with spaces, dots, dashes or brackets between them.
const PHONE = /\+?\d[\d\s().-]{6,}\d/gu;
// Dates (2027-01-15, 15.01.2027, 15/01/2027) and seasons (2024-2025, 2024/25) are not phone numbers.
// (No lookbehind: older iPhone browsers don't support it.)
const DATES =
    /(^|[^\d.+-])(?:\d{4}[-./]\d{1,2}[-./]\d{1,2}|\d{1,2}[-./]\d{1,2}[-./]\d{4}|(?:19|20)\d{2}\s?[-/–]\s?(?:(?:19|20)\d{2}|\d{2}))(?![\d.-]?\d)/gu;

// Amounts are not phone numbers either (B62): "12 000 000 FCFA", "€ 1.500.000", "Salary 15 000 000 per year".
// A run of digits is an amount when it is written in thousands (first group 1-3 digits not starting with 0, then
// groups of exactly three, optional cents) and either has a currency next to it or ends in "000". Phone numbers
// written in pairs (07 12 34 56 78), with "+" or with a leading 0 stay phone numbers.
const THOUSANDS = /^[1-9]\d{0,2}(?:[\s.]\d{3})+(?:[.,]\d{1,2})?$/u;
const CURRENCY = String.raw`(?:f\s?cfa|cfa|xof|xaf|francs?|fr|f|eur|euros?|€|usd|us\$|\$|dollars?|gbp|£|pounds?|livres?|mad|dirhams?|dh|ngn|naira|₦|ghs|cedis?|₵|kes|zar|rands?)`;
const CURRENCY_AFTER = new RegExp(String.raw`^\s?${CURRENCY}(?![\p{L}\p{N}])`, 'iu');
const CURRENCY_BEFORE = new RegExp(String.raw`(?:^|[^\p{L}\p{N}])${CURRENCY}\s?$`, 'iu');

function isAmount(run: string, before: string, after: string): boolean {
    if (!THOUSANDS.test(run) || /\+\s?$/u.test(before)) return false;
    return CURRENCY_AFTER.test(after) || CURRENCY_BEFORE.test(before) || /\d[\s.]000$/u.test(run);
}

/** The text gives a phone number, an email address or a link (a way to leave Contactfoot). */
export function hasOutsideContact(text: string): boolean {
    if (LINK_OR_EMAIL.test(text)) return true;
    const clean = text.replace(DATES, '$1 ');
    return [...clean.matchAll(PHONE)].some((m) => {
        const start = m.index ?? 0;
        const end = start + m[0].length;
        return m[0].replace(/\D/g, '').length >= 8 && !isAmount(m[0], clean.slice(Math.max(0, start - 12), start), clean.slice(end, end + 12));
    });
}

export interface MessageCheckResult extends OfferCheckResult {
    /** Phone number, email address or link found. */
    outsideContact: boolean;
}

/** Offer checker signs plus contact details or links, for a message (or any text) received from someone. */
export function checkMessage(text: string): MessageCheckResult {
    // "Contactfoot passport" is the site's player profile, not an identity document.
    const clean = text.replace(/(?:contactfoot\s+passport|passeport\s+contactfoot)/giu, '');
    return { ...checkOffer(clean), outsideContact: hasOutsideContact(clean) };
}
