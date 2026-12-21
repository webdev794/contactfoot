<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Football › Women's football: a coach says they coach in women's football (My passport; shown on Network › Coaches and
// the women's football page), and a club marks a trial day as a women's football trial day (Football › Trial days).
// Offers (offers.is_womens) and players (player_profiles.sex) already carry it.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('coach_profiles', function (Blueprint $table) {
            $table->boolean('womens_football')->default(false);
        });
        Schema::table('trial_days', function (Blueprint $table) {
            $table->boolean('is_womens')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('trial_days', function (Blueprint $table) {
            $table->dropColumn('is_womens');
        });
        Schema::table('coach_profiles', function (Blueprint $table) {
            $table->dropColumn('womens_football');
        });
    }
};
