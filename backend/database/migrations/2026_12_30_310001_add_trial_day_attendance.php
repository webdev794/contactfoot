<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Trial days: attendance (decisions.md 2026-12-30). After a verified trial day has taken place, the organising club marks
// each registered player present or absent (TrialDayRegistration::markAttendance, from the day after the event for
// TrialDayRegistration::ATTENDANCE_DAYS days). For a player marked present, the club may check the career entries the
// player asked to be checked: each check makes the entry "Checked at a trial day" while it counts
// (TrialDayCareerCheck::counts). The team can undo a club's check on Administration › Career checks (undone_at: the club
// can't check that entry version again at that event).
// - trial_day_registrations.attendance: null (not marked) | present | absent; marked_by: the staff member (null when
//   erased; never shown to the player, who sees the club).
// - trial_day_career_checks: one row per registration and entry, on the exact version of the entry the club saw
//   (entry_version: CareerEntry::factsVersion); deleted when the player changes the entry, or with the entry, the
//   registration (the player's account), the event or the club.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trial_day_registrations', function (Blueprint $table) {
            $table->string('attendance', 10)->nullable()->after('status');
            $table->timestamp('attendance_marked_at')->nullable()->after('attendance');
            $table->foreignId('attendance_marked_by')->nullable()->after('attendance_marked_at')->constrained('users')->nullOnDelete();
        });

        Schema::create('trial_day_career_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trial_day_registration_id')->constrained()->cascadeOnDelete();
            $table->foreignId('career_entry_id')->constrained()->cascadeOnDelete();
            $table->string('entry_version', 40);
            $table->foreignId('checked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('checked_at');
            $table->timestamp('undone_at')->nullable();
            $table->foreignId('undone_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['trial_day_registration_id', 'career_entry_id'], 'trial_day_career_checks_reg_entry_unique');
            $table->index('career_entry_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trial_day_career_checks');
        Schema::table('trial_day_registrations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('attendance_marked_by');
            $table->dropColumn(['attendance', 'attendance_marked_at']);
        });
    }
};
