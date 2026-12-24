<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Administration part 3b › Contract status (decisions.md 2026-12-24): when the club named on the player's latest season
// is not a verified Contactfoot club (or two verified clubs share its name), the Contactfoot team confirms or rejects the
// declared contract status instead. Such a row has no club_id, by_team = true, the club name as the player typed it when
// the team decided (a new club name waits again) and the admin_decisions row it comes from (Undo).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contract_confirmations', function (Blueprint $table) {
            $table->foreignId('club_id')->nullable()->change();
            $table->boolean('by_team')->default(false);
            $table->string('club_name', 255)->nullable();
            $table->unsignedBigInteger('team_decision_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('contract_confirmations', function (Blueprint $table) {
            $table->dropColumn(['by_team', 'club_name', 'team_decision_id']);
        });
    }
};
