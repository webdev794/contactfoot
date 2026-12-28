<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Administration part 3c (decisions.md 2026-12-28): career entry checks.
// - career_confirmations: the decision of the verified club named on a club season or development year (confirmed |
//   rejected), on the exact version of the entry it saw (entry_version: CareerEntry::factsVersion). One row per entry;
//   deleted when the player changes the entry. Erased with the entry (the player's account) or the club; the staff member
//   who decided becomes null when erased.
// - career_entries.team_checked_at: the Contactfoot team checked the entry at a trial day (Administration › Career
//   checks); the reason is in admin_decisions. verification_level stays the level everyone reads (cached:
//   CareerEntry::refreshVerificationLevel).
// Existing levels: a "trial_day" keeps its check (team_checked_at = the day it was last saved); a "club_confirmed" with
// no club decision behind it (only the demo seeder set one) goes back to "declared", so "Confirmed by the club" is real.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('career_confirmations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('career_entry_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('club_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20);                   // confirmed | rejected
            $table->string('entry_version', 40);            // CareerEntry::factsVersion() of the entry decided on
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at');
            $table->timestamps();
            $table->index(['club_id', 'status']);
        });

        Schema::table('career_entries', function (Blueprint $table) {
            $table->timestamp('team_checked_at')->nullable()->after('verification_requested_at');
        });

        // Row by row (few rows): the levels written before this table existed.
        foreach (DB::table('career_entries')->whereIn('verification_level', ['trial_day', 'club_confirmed'])->get(['id', 'verification_level', 'updated_at']) as $entry) {
            DB::table('career_entries')->where('id', $entry->id)->update($entry->verification_level === 'trial_day'
                ? ['team_checked_at' => $entry->updated_at ?? now()]
                : ['verification_level' => 'declared']);
        }
    }

    public function down(): void
    {
        Schema::table('career_entries', function (Blueprint $table) {
            $table->dropColumn('team_checked_at');
        });
        Schema::dropIfExists('career_confirmations');
    }
};
