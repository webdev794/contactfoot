// Shared between the web app and the Expo app.
// Codes are stored in the database as-is; the apps translate them (spec: "fixed lists stored as codes").

export const ROLES = ['player', 'coach', 'club', 'admin'] as const;
export type Role = (typeof ROLES)[number];

export const OFFER_TYPES = ['trial', 'pro_contract', 'academy_place', 'coaching_job'] as const;
export type OfferType = (typeof OFFER_TYPES)[number];

export const APPLICATION_STATUSES = ['sent', 'seen', 'trial_offered', 'contract', 'declined'] as const;
export type ApplicationStatus = (typeof APPLICATION_STATUSES)[number];

export const LOCALES = ['fr', 'en'] as const;
export type Locale = (typeof LOCALES)[number];
