// Rule-based scam-signal checker for offers received outside Contactfoot (message, social media).
// Shared by the website and the app. It is an automatic check of warning signs, not an AI and not a
// guarantee: the UI must say so. Signals come from the prototype's checker, plus mobile money and ID requests.
// Texts are translated in the apps: offer_checker.flags.<id>, offer_checker.level.<level>.
// Self-contained (no imports) so `node --test` can run offerChecker.test.ts directly.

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
