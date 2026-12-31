<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Administration › Requests: sponsors' pack requests (decisions.md 2026-12-31). The Contactfoot team marks a sponsor's
// pack request (sponsor_profiles.pack / pack_requested_at) "contacted" or "closed" (null = waiting), as plan requests.
// No payment, nothing changes on the profile; the sponsor sees the status on Sponsors. The team's note stays in
// admin_decisions (team only). Another pack, or a pack removed and asked again, waits again (model hook).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sponsor_profiles', function (Blueprint $table) {
            $table->string('pack_review_status', 10)->nullable();   // null (waiting) | contacted | closed
            $table->timestamp('pack_reviewed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sponsor_profiles', function (Blueprint $table) {
            $table->dropColumn(['pack_review_status', 'pack_reviewed_at']);
        });
    }
};
