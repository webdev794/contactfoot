<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Data › "My estimated value": the player's own settings for the estimate (league level, playing time last season,
// months left on contract). One row per account, private to the player (never shown to clubs or others); erased with
// the account (foreign key) and part of "copy my data". The estimate itself is computed when the page is opened.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('value_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            // Code list value_league_levels; null = not chosen yet (no figure without it).
            $table->string('league_level', 40)->nullable();
            // 0–100, steps of 5; null = not given (neutral factor).
            $table->unsignedTinyInteger('playing_time_pct')->nullable();
            // Months left on the contract on contract_set_on; counted down each month (ValueSetting::monthsLeft).
            $table->unsignedSmallInteger('contract_months')->nullable();
            $table->date('contract_set_on')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('value_settings');
    }
};
