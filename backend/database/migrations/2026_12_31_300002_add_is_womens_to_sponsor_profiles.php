<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Women's football: sponsors mark their programme (decisions.md 2026-12-31 "Women's football: sponsors mark their
// programme"). The sponsor ticks "Women's football programme" in "My sponsor profile"; the mark is a choice, not a typed
// text, so it is shown as saved (no review by the team) and lists the programme on Football › Women's football and
// tags its card on Network › Sponsors. Existing programmes are not marked.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sponsor_profiles', function (Blueprint $table) {
            $table->boolean('is_womens')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('sponsor_profiles', function (Blueprint $table) {
            $table->dropColumn('is_womens');
        });
    }
};
