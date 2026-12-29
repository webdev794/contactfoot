<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Free agents follow-ups (decisions.md 2026-12-29): the declaration the player's current club was last told about by the
// bell "a contract status waits for your confirmation" ("{club id}|{months}|{day declared}"), so one bell goes per
// declaration and club, whatever saves the player's passport, career or settings afterwards (App\Services\ContractBells).
// Goes with the player's account (value_settings row).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('value_settings', function (Blueprint $table) {
            $table->string('contract_bell_sent_for', 40)->nullable()->after('contract_visible_to_clubs');
        });
    }

    public function down(): void
    {
        Schema::table('value_settings', function (Blueprint $table) {
            $table->dropColumn('contract_bell_sent_for');
        });
    }
};
