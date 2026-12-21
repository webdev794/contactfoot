<?php

use App\Services\Codes;
use Tests\TestCase;

uses(TestCase::class);

it('loads every shared code list', function () {
    foreach (['countries', 'continents', 'positions', 'strong_foot', 'offer_types', 'offer_levels', 'offer_statuses',
        'application_statuses', 'report_types', 'report_statuses', 'career_entry_types', 'verification_levels',
        'media_visibility', 'media_kinds', 'media_categories', 'roles', 'user_statuses', 'languages', 'plans',
        'club_verification_statuses', 'club_document_types', 'club_document_decisions', 'drills', 'virtual_trial_statuses',
        'trial_submission_statuses', 'training_lessons', 'scholarship_levels', 'scholarship_funding', 'scholarship_statuses', 'coach_availability', 'player_sexes', 'african_regions', 'photo_services', 'currencies', 'community_categories', 'community_post_statuses', 'sponsor_kinds', 'sponsor_packs', 'news_categories', 'news_article_statuses', 'match_statuses', 'trial_day_statuses', 'trial_day_registration_statuses'] as $list) {
        expect(Codes::list($list))->not->toBeEmpty();
        expect(Codes::list($list))->toBe(array_values(array_unique(Codes::list($list))));
    }
});

it('has all 54 African countries and every demo country, each with a known continent', function () {
    $countries = collect(Codes::entries('countries'));
    expect($countries->where('continent', 'africa'))->toHaveCount(54);
    foreach (['CI', 'SN', 'GH', 'NG', 'CM', 'MA', 'TN', 'ML', 'GA', 'CV', 'CD', 'ZA', 'KE', 'ZW', 'TZ', 'GN',
        'BE', 'PT', 'NO', 'BR', 'FR', 'QA', 'US', 'AU', 'ES', 'LV', 'CA', 'GB', 'VN'] as $code) {
        expect(Codes::has('countries', $code))->toBeTrue("missing $code");
    }
    $countries->each(fn ($c) => expect(Codes::has('continents', $c['continent']))->toBeTrue());
    expect(Codes::continentOf('MA'))->toBe('africa')->and(Codes::continentOf('QA'))->toBe('middle_east');
});

it('puts each of the 54 African countries in exactly one region (Network › For clubs filter)', function () {
    $inRegions = collect(Codes::entries('african_regions'))->flatMap(fn ($r) => $r['countries']);
    $african = collect(Codes::entries('countries'))->where('continent', 'africa')->pluck('code');
    expect($inRegions->count())->toBe(54)
        ->and($inRegions->unique()->count())->toBe(54)
        ->and($inRegions->sort()->values()->all())->toBe($african->sort()->values()->all());
});

it('gives every position a role, a line and related positions that exist', function () {
    foreach (Codes::entries('positions') as $p) {
        expect($p['role'])->toBeIn(['player', 'coach']);
        foreach ($p['related'] as $r) {
            expect(Codes::has('positions', $r))->toBeTrue();
        }
    }
    expect(Codes::positionsFor('coach'))->toContain('assistant_coach', 'goalkeeping_coach', 'fitness_coach');
});

it('keeps the TypeScript union types in packages/shared/src/index.ts in step with the JSON', function () {
    $ts = file_get_contents(base_path('../packages/shared/src/index.ts'));
    $map = [
        'Role' => 'roles', 'UserStatus' => 'user_statuses', 'OfferType' => 'offer_types', 'OfferLevel' => 'offer_levels',
        'OfferStatus' => 'offer_statuses', 'ApplicationStatus' => 'application_statuses', 'ReportType' => 'report_types',
        'ReportStatus' => 'report_statuses', 'CareerEntryType' => 'career_entry_types',
        'VerificationLevel' => 'verification_levels', 'MediaVisibility' => 'media_visibility', 'MediaKind' => 'media_kinds',
        'MediaCategory' => 'media_categories', 'ClubVerificationStatus' => 'club_verification_statuses',
        'ClubDocumentType' => 'club_document_types', 'ClubDocumentDecision' => 'club_document_decisions',
        'StrongFoot' => 'strong_foot', 'CoachAvailability' => 'coach_availability', 'PlayerSex' => 'player_sexes', 'PhotoService' => 'photo_services', 'Currency' => 'currencies', 'CommunityCategory' => 'community_categories', 'CommunityPostStatus' => 'community_post_statuses', 'SponsorKind' => 'sponsor_kinds', 'SponsorPack' => 'sponsor_packs', 'NewsCategory' => 'news_categories', 'NewsArticleStatus' => 'news_article_statuses', 'MatchStatus' => 'match_statuses', 'TrialDayStatus' => 'trial_day_statuses', 'TrialDayRegistrationStatus' => 'trial_day_registration_statuses', 'AfricanRegion' => 'african_regions', 'Drill' => 'drills', 'VirtualTrialStatus' => 'virtual_trial_statuses',
        'TrialSubmissionStatus' => 'trial_submission_statuses', 'TrainingLesson' => 'training_lessons', 'ScholarshipLevel' => 'scholarship_levels',
        'ScholarshipFunding' => 'scholarship_funding', 'ScholarshipStatus' => 'scholarship_statuses', 'Plan' => 'plans', 'Continent' => 'continents', 'Language' => 'languages',
    ];
    foreach ($map as $type => $list) {
        expect(preg_match('/export type '.$type.' =([^;]+);/', $ts, $m))->toBe(1, "type $type not found");
        preg_match_all("/'([A-Za-z0-9_]+)'/", $m[1], $values);
        expect($values[1])->toEqualCanonicalizing(Codes::list($list), "type $type differs from $list.json");
    }
});
