<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// "Report this profile" (decisions.md 2026-12-31): Administration › Reports can hide a reported coach, agent, photographer,
// sponsor or player profile from the directories (Network pages, the clubs' talent search, the public player card and
// Coach CV links) with a reason the member reads in a bell, and show it again. Only when and why: never who decided (the
// admin_decisions row keeps that for the team) and never who reported. No profile is hidden now.
return new class extends Migration
{
    private const TABLES = ['coach_profiles', 'agent_profiles', 'photographer_profiles', 'sponsor_profiles', 'player_profiles'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->timestamp('team_hidden_at')->nullable();
                $table->string('team_hidden_reason', 300)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn(['team_hidden_at', 'team_hidden_reason']);
            });
        }
    }
};
