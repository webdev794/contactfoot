<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Coaches: checks, diplomas and the Coach CV (decisions.md 2026-12-30).
// - coach_career_entries: the coach's "Request a check" (verification_requested_at) and the Contactfoot team's check
//   (team_checked_at, Administration › Career checks): verification_level "team_checked" while it stands. Any change of
//   what the coach declared drops both ("declared" again, CoachCareerEntry).
// - coach_diplomas: diplomas and licences beyond the passport's main licence (title, issuer, year, an optional document
//   on the private disk under coach-diplomas/, never a public address), the coach's check request and the team's
//   decision (verified or refused with a reason). Erased with the coach passport (rows by foreign key; the files by
//   the User deleting hook).
// - coach_profiles: the public Coach CV link /cv/{cv_token} (sharing on while set; a new link replaces it).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('coach_career_entries', function (Blueprint $table) {
            $table->timestamp('verification_requested_at')->nullable();
            $table->timestamp('team_checked_at')->nullable();
        });

        Schema::create('coach_diplomas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('coach_profile_id')->constrained()->cascadeOnDelete();
            $table->string('title', 120);
            $table->string('issuer', 120);
            $table->unsignedSmallInteger('year');
            $table->string('file_path', 200)->nullable();
            $table->string('original_name', 200)->nullable();
            $table->timestamp('verification_requested_at')->nullable();
            $table->string('status', 20)->default('declared'); // declared | verified | refused
            $table->string('refusal_reason', 300)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['coach_profile_id', 'status']);
        });

        Schema::table('coach_profiles', function (Blueprint $table) {
            $table->string('cv_token', 64)->nullable()->unique();
            $table->timestamp('cv_shared_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('coach_profiles', function (Blueprint $table) {
            $table->dropUnique(['cv_token']);
            $table->dropColumn(['cv_token', 'cv_shared_at']);
        });
        Schema::dropIfExists('coach_diplomas');
        Schema::table('coach_career_entries', function (Blueprint $table) {
            $table->dropColumn(['verification_requested_at', 'team_checked_at']);
        });
    }
};
