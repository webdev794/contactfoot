<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Network › Coaches: a coach chooses to appear in the directory (listed, off by default so nobody is shown without
 * asking) and says whether they are available (codes/coach_availability.json: available | employed). The free-text
 * `availability` ("From January 2027") stays as a detail.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('coach_profiles', function (Blueprint $table) {
            $table->boolean('listed')->default(false);
            $table->string('availability_status', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('coach_profiles', function (Blueprint $table) {
            $table->dropColumn(['listed', 'availability_status']);
        });
    }
};
