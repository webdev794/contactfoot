export interface PlayerPassport {
    name: string;
    position: string | null;
    strong_foot: string | null;
    /** Y-m-d. Age is always computed from it. */
    date_of_birth: string | null;
    age: number | null;
    height_cm: number | null;
    origin_country: string | null;
    second_nationality: string | null;
    residence_country: string | null;
    current_club: string | null;
    bio: string | null;
    video_url: string | null;
    /** codes/player_sexes.json: men's (male) or women's (female) football. */
    sex: string | null;
    /** Found by verified clubs in Network › For clubs (the player's choice; never without a date of birth). */
    in_talent_search: boolean;
    is_minor: boolean;
    /** A guardian has given consent (Q18: an under-18 is in the talent search only then). */
    has_guardian: boolean;
}

export interface CoachPassport {
    name: string;
    speciality: string | null;
    declared_licence: string | null;
    /** Set only by the Contactfoot team on the Administration page (checked, or could not be confirmed). */
    licence_checked: boolean;
    licence_not_confirmed: boolean;
    languages: string[];
    availability: string | null;
    /** codes/coach_availability.json (available | employed), shown on Network › Coaches. */
    availability_status: string | null;
    /** Shown on Network › Coaches (never for under-18s). */
    listed: boolean;
    /** Football › Women's football: coaches in women's football (declared). */
    womens_football: boolean;
    date_of_birth: string | null;
    age: number | null;
    origin_country: string | null;
    residence_country: string | null;
    current_club: string | null;
    bio: string | null;
    is_minor: boolean;
}

export interface Completeness {
    score: number;
    items: { item: string; done: boolean; weight: number }[];
    next_missing: string | null;
}

export interface MediaItem {
    id: number;
    kind: 'video' | 'photo';
    title: string | null;
    category: string | null;
    visibility: string;
    seconds: number | null;
}

export interface PassportOptions {
    positions: string[];
    feet: string[];
    /** codes/player_sexes.json (players only). */
    sexes?: string[];
    languages: string[];
    /** Coach availability statuses (codes/coach_availability.json). */
    coachAvailability?: string[];
    countries: { code: string; continent: string }[];
    continents: string[];
    minAge: number;
    maxAge: number;
}

export type Mode = 'guest' | 'player' | 'coach' | 'other';
