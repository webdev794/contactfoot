<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// My space › My career for coaches (decisions.md 2026-12-24): a coach's coaching career, entry by entry. Its own table
// (players' career_entries hold seasons with matches, goals and assists and feed My estimated value, Compare players,
// Free agents and FIFA training rewards; coach entries must never reach them). Codes come from packages/shared/src/codes
// (validated in the model): role = a coach speciality (positions.json, role "coach"), team_category =
// coach_team_categories, age_group = youth_age_groups (youth teams only), country = countries, level = offer_levels.
// A role still held is_current (no end year); no end year otherwise = a single year. Entries are declared by the coach:
// verification_level stays "declared" until Administration part 3 decides how coach entries are checked.
// Erased with the coach passport (and so with the account).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coach_career_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('coach_profile_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('start_year');
            $table->unsignedSmallInteger('end_year')->nullable();
            $table->boolean('is_current')->default(false);
            $table->string('club_name', 120);
            $table->string('role', 40);
            $table->string('team_category', 10);
            $table->string('age_group', 5)->nullable();
            $table->char('country', 2);
            $table->string('level', 20)->nullable();
            $table->string('achievements', 200)->nullable();
            $table->string('verification_level', 20)->default('declared');
            $table->timestamps();
            $table->index(['coach_profile_id', 'is_current']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('coach_career_entries');
    }
};
