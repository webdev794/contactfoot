<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// My space › Contactfoot Protect: "Report a problem" names the person, club or offer in free text, so a report
// may have no target row. subject = what the reporter typed; reportable_* become nullable (offer and
// conversation reports still set them).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->string('subject', 200)->nullable()->after('reportable_id');
            $table->string('reportable_type')->nullable()->change();
            $table->unsignedBigInteger('reportable_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Reports without a target cannot go back to the old (not null) columns: they keep nullable columns.
        Schema::table('reports', function (Blueprint $table) {
            $table->dropColumn('subject');
        });
    }
};
