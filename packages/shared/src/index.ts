// Shared between the web app and the Expo app.
// Codes are stored in the database as-is; the apps translate them (spec: "fixed lists stored as codes").
// The JSON files in ./codes are the single source: Laravel reads the same files (backend/config/codes.php).
// The literal union types below are checked against the JSON by backend/tests/Unit/DataCodesTest.php.

import africanRegions from './codes/african_regions.json';
import applicationStatuses from './codes/application_statuses.json';
import careerEntryTypes from './codes/career_entry_types.json';
import clubDocumentDecisions from './codes/club_document_decisions.json';
import clubDocumentTypes from './codes/club_document_types.json';
import clubVerificationStatuses from './codes/club_verification_statuses.json';
import coachAvailability from './codes/coach_availability.json';
import coachTeamCategories from './codes/coach_team_categories.json';
import continents from './codes/continents.json';
import countries from './codes/countries.json';
import communityCategories from './codes/community_categories.json';
import communityPostStatuses from './codes/community_post_statuses.json';
import currencies from './codes/currencies.json';
import drills from './codes/drills.json';
import languages from './codes/languages.json';
import matchStatuses from './codes/match_statuses.json';
import mediaCategories from './codes/media_categories.json';
import mediaKinds from './codes/media_kinds.json';
import mediaVisibility from './codes/media_visibility.json';
import newsArticleStatuses from './codes/news_article_statuses.json';
import newsCategories from './codes/news_categories.json';
import offerLevels from './codes/offer_levels.json';
import offerStatuses from './codes/offer_statuses.json';
import offerTypes from './codes/offer_types.json';
import photoServices from './codes/photo_services.json';
import playerSexes from './codes/player_sexes.json';
import planPeriods from './codes/plan_periods.json';
import plans from './codes/plans.json';
import positions from './codes/positions.json';
import reportStatuses from './codes/report_statuses.json';
import reportTypes from './codes/report_types.json';
import roles from './codes/roles.json';
import scholarshipFunding from './codes/scholarship_funding.json';
import scholarshipLevels from './codes/scholarship_levels.json';
import scholarshipStatuses from './codes/scholarship_statuses.json';
import sponsorKinds from './codes/sponsor_kinds.json';
import sponsorPacks from './codes/sponsor_packs.json';
import strongFoot from './codes/strong_foot.json';
import trainingLessons from './codes/training_lessons.json';
import trialDayRegistrationStatuses from './codes/trial_day_registration_statuses.json';
import trialDayStatuses from './codes/trial_day_statuses.json';
import trialSubmissionStatuses from './codes/trial_submission_statuses.json';
import userStatuses from './codes/user_statuses.json';
import verificationLevels from './codes/verification_levels.json';
import virtualTrialStatuses from './codes/virtual_trial_statuses.json';
import youthAgeGroups from './codes/youth_age_groups.json';

// "I am" list of the prototype + admin (staff). academy behaves like club; agent, scout, photographer
// and sponsor cannot apply to offers.
export type Role =
    | 'player'
    | 'coach'
    | 'club'
    | 'academy'
    | 'agent'
    | 'scout'
    | 'photographer'
    | 'sponsor'
    | 'admin';
export const ROLES = roles as readonly Role[];

export type UserStatus = 'active' | 'suspended';
export const USER_STATUSES = userStatuses as readonly UserStatus[];

export type OfferType = 'trial' | 'pro_contract' | 'academy_place' | 'coaching_job';
export const OFFER_TYPES = offerTypes as readonly OfferType[];

export type OfferLevel = 'first_tier' | 'second_tier' | 'third_tier' | 'fourth_tier' | 'amateur' | 'academy';
export const OFFER_LEVELS = offerLevels as readonly OfferLevel[];

export type OfferStatus = 'draft' | 'published' | 'closed' | 'hidden' | 'removed';
export const OFFER_STATUSES = offerStatuses as readonly OfferStatus[];

export type ApplicationStatus = 'sent' | 'seen' | 'trial_offered' | 'contract' | 'declined';
export const APPLICATION_STATUSES = applicationStatuses as readonly ApplicationStatus[];

export type ReportType =
    | 'asks_for_money'
    | 'fake_club'
    | 'fake_profile'
    | 'inappropriate_content'
    | 'harassment'
    | 'minor_safety'
    | 'spam'
    | 'other';
export const REPORT_TYPES = reportTypes as readonly ReportType[];

export type ReportStatus = 'open' | 'reviewing' | 'resolved' | 'dismissed';
export const REPORT_STATUSES = reportStatuses as readonly ReportStatus[];

export type CareerEntryType = 'season' | 'academy' | 'national_call_up' | 'award';
export const CAREER_ENTRY_TYPES = careerEntryTypes as readonly CareerEntryType[];

/** Filmed drills a club can ask for in a virtual trial (My space › Virtual trials). */
export type Drill = 'sprint' | 'slalom' | 'wall_passes' | 'shots' | 'juggling' | 'diving_saves' | 'reflexes' | 'distribution';
export const DRILLS = drills as readonly Drill[];

export type VirtualTrialStatus = 'published' | 'closed' | 'hidden' | 'removed';
export const VIRTUAL_TRIAL_STATUSES = virtualTrialStatuses as readonly VirtualTrialStatus[];

/** draft = the player is still adding videos; the club sees it from "sent". */
export type TrialSubmissionStatus = 'draft' | 'sent' | 'seen' | 'shortlisted' | 'declined';
export const TRIAL_SUBMISSION_STATUSES = trialSubmissionStatuses as readonly TrialSubmissionStatus[];

/**
 * My space › Training: six short lessons (3 points and a 3-option quiz each, texts in i18n training.lessons.*).
 * training_lessons.json holds the codes only: the right answers stay on the server (backend/config/training.php,
 * B46), because everything imported here ends up in the website's JavaScript.
 */
export type TrainingLesson = 'football_cv' | 'scouting_video' | 'spot_a_scam' | 'succeed_at_trial' | 'understand_contract' | 'recover_like_a_pro';
export const TRAINING_LESSONS = trainingLessons as readonly TrainingLesson[];
/** Number of answer options of each training quiz (keys training.lessons.<code>.o1 … o3). */
export const TRAINING_QUIZ_OPTIONS = 3;

/** My space › Scholarships: university sports levels in the USA (NCAA, NAIA, NJCAA) and Canada (U Sports). */
export type ScholarshipLevel = 'ncaa_d1' | 'ncaa_d2' | 'naia' | 'njcaa' | 'u_sports';
export const SCHOLARSHIP_LEVELS = scholarshipLevels as readonly ScholarshipLevel[];

export type ScholarshipFunding = 'full' | 'partial';
export const SCHOLARSHIP_FUNDING = scholarshipFunding as readonly ScholarshipFunding[];

/** Status the player sets on a line of his own scholarship tracker. */
export type ScholarshipStatus = 'to_prepare' | 'sent' | 'interview' | 'accepted' | 'declined';
export const SCHOLARSHIP_STATUSES = scholarshipStatuses as readonly ScholarshipStatus[];

export type VerificationLevel = 'declared' | 'trial_day' | 'club_confirmed';
export const VERIFICATION_LEVELS = verificationLevels as readonly VerificationLevel[];

export type MediaVisibility = 'public' | 'verified_clubs';
export const MEDIA_VISIBILITY = mediaVisibility as readonly MediaVisibility[];

export type MediaKind = 'video' | 'photo';
export const MEDIA_KINDS = mediaKinds as readonly MediaKind[];

export type MediaCategory = 'highlights' | 'full_match' | 'training' | 'skills' | 'portrait' | 'action_photo';
export const MEDIA_CATEGORIES = mediaCategories as readonly MediaCategory[];

export type ClubVerificationStatus = 'pending' | 'verified' | 'rejected';
export const CLUB_VERIFICATION_STATUSES = clubVerificationStatuses as readonly ClubVerificationStatus[];

export type ClubDocumentType = 'federation_registration' | 'company_registration' | 'official_letter' | 'other';
export const CLUB_DOCUMENT_TYPES = clubDocumentTypes as readonly ClubDocumentType[];

export type ClubDocumentDecision = 'pending' | 'approved' | 'rejected';
export const CLUB_DOCUMENT_DECISIONS = clubDocumentDecisions as readonly ClubDocumentDecision[];

export type StrongFoot = 'left' | 'right' | 'both';
export const STRONG_FOOT = strongFoot as readonly StrongFoot[];

/** Coach passport: shown on Network › Coaches (the free-text availability stays as a detail). */
export type CoachAvailability = 'available' | 'employed';
export const COACH_AVAILABILITY = coachAvailability as readonly CoachAvailability[];

/** My career for coaches: the team a coach worked with (a youth team also has an age group). */
export type CoachTeamCategory = 'men' | 'women' | 'youth';
export const COACH_TEAM_CATEGORIES = coachTeamCategories as readonly CoachTeamCategory[];

/** My career for coaches: age group of a youth team, shown as written ("U17") in every language. */
export type YouthAgeGroup = 'U9' | 'U11' | 'U13' | 'U15' | 'U17' | 'U19' | 'U21' | 'U23';
export const YOUTH_AGE_GROUPS = youthAgeGroups as readonly YouthAgeGroup[];

/** Player passport: men's or women's football (filter of Network › For clubs). */
export type PlayerSex = 'male' | 'female';
export const PLAYER_SEXES = playerSexes as readonly PlayerSex[];

/** Network › Photographers: services a photographer offers (and a booking request asks for). */
export type PhotoService = 'full_match' | 'highlights' | 'photo_shoot' | 'drone';
export const PHOTO_SERVICES = photoServices as readonly PhotoService[];

/** Network › Sponsors: what kind of sponsor a programme comes from. */
export type SponsorKind = 'kit_supplier' | 'mobile_operator' | 'diaspora_fund' | 'brand' | 'foundation' | 'other';
export const SPONSOR_KINDS = sponsorKinds as readonly SponsorKind[];

/** Network › Sponsors "For brands and the diaspora": packs a sponsor account can ask for (a request only, no payment yet). */
export type SponsorPack = 'trial_day' | 'gifted_plans' | 'visibility';
export const SPONSOR_PACKS = sponsorPacks as readonly SponsorPack[];

/** Network › Community: category of a post (tabs of the feed). */
export type CommunityCategory = 'question' | 'tip' | 'result' | 'announcement';
export const COMMUNITY_CATEGORIES = communityCategories as readonly CommunityCategory[];

/** Network › Community: published, hidden pending review (report or moderator), removed by a moderator, deleted by its author. */
export type CommunityPostStatus = 'published' | 'hidden' | 'removed' | 'deleted';
export const COMMUNITY_POST_STATUSES = communityPostStatuses as readonly CommunityPostStatus[];

/** Football › News and scores: section of an article (tabs of the page). */
export type NewsCategory = 'africa' | 'transfers' | 'europe' | 'development' | 'womens';
export const NEWS_CATEGORIES = newsCategories as readonly NewsCategory[];

/** Football › News and scores: an article is a draft, published, or hidden by an admin. */
export type NewsArticleStatus = 'draft' | 'published' | 'hidden';
export const NEWS_ARTICLE_STATUSES = newsArticleStatuses as readonly NewsArticleStatus[];

/** Football › News and scores: state of a match on the Scores panel. */
export type MatchStatus = 'upcoming' | 'live' | 'finished' | 'postponed';
export const MATCH_STATUSES = matchStatuses as readonly MatchStatus[];

/** Football › Trial days: an event is published, cancelled by its club, hidden pending review or removed by an admin. */
export type TrialDayStatus = 'published' | 'cancelled' | 'hidden' | 'removed';
export const TRIAL_DAY_STATUSES = trialDayStatuses as readonly TrialDayStatus[];

/** Football › Trial days: a player's registration (one per event). */
export type TrialDayRegistrationStatus = 'registered' | 'withdrawn';
export const TRIAL_DAY_REGISTRATION_STATUSES = trialDayRegistrationStatuses as readonly TrialDayRegistrationStatus[];

/** Currencies of declared rates (ISO 4217; XOF/XAF = CFA francs). Shown with Intl.NumberFormat, no translation. */
export type Currency = 'XOF' | 'XAF' | 'GHS' | 'NGN' | 'MAD' | 'DZD' | 'TND' | 'EGP' | 'KES' | 'ZAR' | 'GNF' | 'CDF' | 'EUR' | 'USD' | 'GBP';
export const CURRENCIES = currencies as readonly Currency[];

/** Network › For clubs "Region" filter: the five regions of Africa and their countries (country of origin). */
export type AfricanRegion = 'west_africa' | 'north_africa' | 'east_africa' | 'central_africa' | 'southern_africa';
export const AFRICAN_REGIONS = africanRegions as readonly { code: AfricanRegion; countries: string[] }[];

/** Plans page: the five plans of the design (prices and features in ./plans.ts; no payment on Contactfoot for now). */
export type Plan = 'free' | 'player_pro' | 'coach_pro' | 'club_agent' | 'photographer_pro';
export const PLANS = plans as readonly Plan[];

/** Plans page: monthly, or yearly (the price of ten months). */
export type PlanPeriod = 'monthly' | 'yearly';
export const PLAN_PERIODS = planPeriods as readonly PlanPeriod[];

export type Continent = 'africa' | 'europe' | 'middle_east' | 'asia' | 'north_america' | 'south_america' | 'oceania';
export const CONTINENTS = continents as readonly Continent[];

/** ISO 3166-1 alpha-2 code, e.g. "CI". */
export type CountryCode = string;
export interface Country {
    code: CountryCode;
    continent: Continent;
}
export const COUNTRIES = countries as readonly Country[];

export type PositionLine = 'goal' | 'defence' | 'midfield' | 'attack' | 'staff';
export interface Position {
    code: string;
    /** "player" positions or "coach" specialities */
    role: 'player' | 'coach';
    line: PositionLine;
    related: string[];
}
export const POSITIONS = positions as readonly Position[];
export type PositionCode = string;

/** Languages the site is translated into (codes only; texts live in ./i18n). */
export type Language = 'fr' | 'en' | 'es' | 'pt' | 'de' | 'ru' | 'zh' | 'ar';
export const LANGUAGES = languages as readonly Language[];

// Kept for existing imports: all site languages (same list as ./i18n LOCALES).
export const LOCALES = LANGUAGES;
export type Locale = Language;

export { matchScore } from './matchScore';
export type { MatchCandidate, MatchOffer } from './matchScore';
