<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Data › "Compare players": the player's explicit choice to show the months left on their contract to verified clubs
// (in their talent search comparison). Off by default: the value settings stay private unless the player ticks it, and
// it is never shown for an under-18 or a player without a date of birth (ComparePlayersController). Nothing else of the
// value settings (league level, playing time, the estimate) is ever shown to clubs.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('value_settings', function (Blueprint $table) {
            $table->boolean('contract_visible_to_clubs')->default(false)->after('contract_set_on');
        });
    }

    public function down(): void
    {
        Schema::table('value_settings', function (Blueprint $table) {
            $table->dropColumn('contract_visible_to_clubs');
        });
    }
};
