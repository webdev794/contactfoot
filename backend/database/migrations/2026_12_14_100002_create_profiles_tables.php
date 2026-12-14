<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Code columns hold codes from packages/shared/src/codes/*.json (validated in the models).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('player_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('position', 40)->nullable();
            $table->string('strong_foot', 10)->nullable();
            $table->date('date_of_birth')->nullable();      // age is always computed from this
            $table->unsignedSmallInteger('height_cm')->nullable();
            $table->char('origin_country', 2)->nullable();
            $table->char('second_nationality', 2)->nullable();
            $table->char('residence_country', 2)->nullable();
            $table->text('bio')->nullable();
            $table->unsignedTinyInteger('completeness')->default(0); // 0-100
            $table->string('current_club')->nullable();
            $table->string('plan', 20)->default('free');
            $table->timestamps();
        });

        Schema::create('coach_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('declared_licence')->nullable();   // e.g. "CAF B", as declared
            $table->timestamp('licence_checked_at')->nullable();
            $table->foreignId('licence_checked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('speciality', 40)->nullable();     // positions code with role "coach"
            $table->json('languages')->nullable();            // ["fr","en"]
            $table->string('availability')->nullable();       // free text, e.g. "From January 2027"
            $table->date('date_of_birth')->nullable();
            $table->char('origin_country', 2)->nullable();
            $table->char('residence_country', 2)->nullable();
            $table->text('bio')->nullable();
            $table->string('current_club')->nullable();
            $table->string('plan', 20)->default('free');
            $table->timestamps();
        });

        Schema::create('career_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('player_profile_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');            // first calendar year of the season
            $table->string('season', 9)->nullable();         // "2025/26" when it spans two years
            $table->string('type', 30)->default('season');
            $table->string('club_name');
            $table->string('title')->nullable();             // award or call-up name
            $table->unsignedSmallInteger('matches')->nullable();
            $table->unsignedSmallInteger('goals')->nullable();
            $table->unsignedSmallInteger('assists')->nullable();
            $table->string('verification_level', 20)->default('declared');
            $table->timestamp('verification_requested_at')->nullable();
            $table->timestamps();
        });

        Schema::create('guardians', function (Blueprint $table) {
            $table->id();
            $table->foreignId('guardian_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('minor_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('relationship', 30)->nullable();  // parent, legal_guardian...
            $table->timestamp('consent_at')->nullable();     // link counts only once consent is given
            $table->timestamps();
            $table->unique(['guardian_user_id', 'minor_user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guardians');
        Schema::dropIfExists('career_entries');
        Schema::dropIfExists('coach_profiles');
        Schema::dropIfExists('player_profiles');
    }
};
