// Props of the Opportunities page (OpportunitiesController + App\Services\OfferBoard).

export interface OfferCard {
    id: number;
    role: 'player' | 'coach';
    position: string | null;
    type: string;
    country: string;
    continent: string | null;
    city: string | null;
    level: string | null;
    league: string | null;
    age_min: number | null;
    age_max: number | null;
    requirement: string | null;
    /** Written by the club (My posted offers); shown as it is. */
    description: string | null;
    deadline: string | null;
    is_new: boolean;
    is_womens: boolean;
    club: { name: string | null; crest: [string, string]; verified: boolean };
    /**
     * "Found on the web" (decisions.md 2026-12-31): an offer the Contactfoot team copied from another site. No club: who
     * posted it, the site (host) and the https link of the original (players apply there). Null for a club's offer.
     */
    web: { organisation: string; host: string | null; url: string | null; example: boolean } | null;
    /** Match score 0-100 for players and coaches; null when not scored. */
    match: number | null;
    saved: boolean;
    applied: boolean;
    /** Why the viewer can't apply (CannotApply reason code: web_offer for a web offer), null when they can. */
    apply_block: string | null;
}

export interface Filters {
    role?: 'player' | 'coach';
    position?: string;
    type?: string;
    continent?: string;
    country?: string;
    q?: string;
    saved?: boolean;
    /** Offers marked women's football by their club (?womens=1). */
    womens?: boolean;
}

export interface FilterOptions {
    positions: { code: string; role: 'player' | 'coach' }[];
    types: string[];
    continents: string[];
    countries: { code: string; continent: string | null }[];
    /** Listed offers marked women's football: the filter shows when there is one (or when it is on). */
    womens: number;
}

export interface Viewer {
    role: string;
    candidate: boolean;
    guardian_required: boolean;
}

export interface MyApplication {
    id: number;
    offer_id: number;
    position: string | null;
    role: string | null;
    club: string | null;
    status: string;
    /** Furthest tracker step reached: 0 sent, 1 seen, 2 trial offered, 3 contract. */
    reached: number;
    declined: boolean;
    sent_at: string | null;
}

export interface Passport {
    role: 'player' | 'coach';
    name: string;
    position: string | null;
    age: number | null;
    country: string | null;
    foot: string | null;
    current_club: string | null;
    licence: string | null;
    video: { title: string | null; seconds: number | null } | null;
    plan: string | null;
    completeness: number | null;
    next_missing: string | null;
    /** next_missing is filled in the passport's Edit popup: link with ?edit=1. */
    next_in_form: boolean;
    is_minor: boolean;
}

export interface Video {
    id: number;
    title: string | null;
    seconds: number | null;
}

export interface Activity {
    kind: 'added' | 'removed';
    club: string | null;
    position: string | null;
    type: string | null;
    reason: 'reported' | 'moderated' | null;
    at: string | null;
}
