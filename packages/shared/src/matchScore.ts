// Rule-based match score between a player/coach and an offer, 0–100.
// Pure function: same input -> same output. The PHP twin is backend/app/Services/MatchScore.php;
// both are checked against packages/shared/src/matchScore.fixtures.json. Change both together.
//
// Points:
//   role      user role must equal offer role, and coaching_job <-> coach, else 0 overall
//   position  max 50: same 50 · offer has no position 40 · related 35 · same line 30 ·
//             adjacent line 10 · user position unknown 20 · else 0
//   age       max 35: offer has no age range 35 · user age unknown 15 · inside range 35 ·
//             1 year outside 20 · 2 years outside 10 · else 0
//   type      max 15: trial / coaching_job 15 · pro_contract 15 if 18+ else 5 ·
//             academy_place 15 if 19 or under else 5 · unknown age 10
import positions from './codes/positions.json';

export interface MatchCandidate {
    role: string;
    position: string | null;
    age: number | null;
}

export interface MatchOffer {
    role: string;
    position: string | null;
    type: string;
    age_min: number | null;
    age_max: number | null;
}

const LINE_ORDER = ['goal', 'defence', 'midfield', 'attack'];

interface PositionInfo {
    code: string;
    role: string;
    line: string;
    related: string[];
}

const POSITIONS: Record<string, PositionInfo> = Object.fromEntries(
    (positions as PositionInfo[]).map((p) => [p.code, p]),
);

function positionPoints(userPos: string | null, offerPos: string | null): number {
    if (offerPos === null) return 40;
    if (userPos === null) return 20;
    if (userPos === offerPos) return 50;
    const a = POSITIONS[userPos];
    const b = POSITIONS[offerPos];
    if (!a || !b) return 0;
    if (a.related.includes(b.code) || b.related.includes(a.code)) return 35;
    if (a.line === b.line) return 30;
    const ia = LINE_ORDER.indexOf(a.line);
    const ib = LINE_ORDER.indexOf(b.line);
    if (ia >= 0 && ib >= 0 && Math.abs(ia - ib) === 1) return 10;
    return 0;
}

function agePoints(age: number | null, min: number | null, max: number | null): number {
    if (min === null && max === null) return 35;
    if (age === null) return 15;
    const lo = min ?? 0;
    const hi = max ?? 200;
    const distance = age < lo ? lo - age : age > hi ? age - hi : 0;
    if (distance === 0) return 35;
    if (distance === 1) return 20;
    if (distance === 2) return 10;
    return 0;
}

function typePoints(type: string, age: number | null): number {
    if (type === 'trial' || type === 'coaching_job') return 15;
    if (age === null) return 10;
    if (type === 'pro_contract') return age >= 18 ? 15 : 5;
    if (type === 'academy_place') return age <= 19 ? 15 : 5;
    return 0;
}

export function matchScore(user: MatchCandidate, offer: MatchOffer): number {
    if (user.role !== offer.role) return 0;
    if ((offer.type === 'coaching_job') !== (user.role === 'coach')) return 0;
    const total =
        positionPoints(user.position, offer.position) +
        agePoints(user.age, offer.age_min, offer.age_max) +
        typePoints(offer.type, user.age);
    return Math.max(0, Math.min(100, total));
}
