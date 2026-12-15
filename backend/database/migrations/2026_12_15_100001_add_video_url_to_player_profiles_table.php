<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// My passport (Edit popup): "Link to a video (YouTube, Drive…)". Not an uploaded video (media table):
// it does not count for completeness and is shown only where the passport itself may be shown.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('player_profiles', function (Blueprint $table) {
            $table->string('video_url', 500)->nullable()->after('bio');
        });
    }

    public function down(): void
    {
        Schema::table('player_profiles', function (Blueprint $table) {
            $table->dropColumn('video_url');
        });
    }
};
