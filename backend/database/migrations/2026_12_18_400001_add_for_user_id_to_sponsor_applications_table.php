<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// B83 (Network › Sponsors): a parent who is also an adult player applies to the same sponsor for themselves and for
// each consented child: one application per person applied for (the applicant, or the child) per sponsor.
// sponsor_applications.for_user_id = who the application is for (user_id for themselves, the child's id for a child);
// never shown to the sponsor. Erasing the child removes the application (cascade).
// The new unique index is added before the old one is dropped: MySQL needs an index starting with
// sponsor_profile_id for its foreign key at all times.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sponsor_applications', function (Blueprint $table) {
            $table->foreignId('for_user_id')->nullable()->after('user_id')->constrained('users')->cascadeOnDelete();
        });

        // Existing rows: for themselves → the applicant; for a child → the parent's consented child (lowest id; the
        // only link that exists today is the demo guardian's). A child application without any consented child was
        // already hidden from the sponsor (consent withdrawn): it is removed.
        DB::table('sponsor_applications')->where('for_child', false)->update(['for_user_id' => DB::raw('user_id')]);
        foreach (DB::table('sponsor_applications')->where('for_child', true)->get(['id', 'user_id']) as $row) {
            $child = DB::table('guardians')->where('guardian_user_id', $row->user_id)->whereNotNull('consent_at')->min('minor_user_id');
            if ($child === null) {
                DB::table('sponsor_applications')->where('id', $row->id)->delete();
            } else {
                DB::table('sponsor_applications')->where('id', $row->id)->update(['for_user_id' => $child]);
            }
        }

        Schema::table('sponsor_applications', function (Blueprint $table) {
            $table->foreignId('for_user_id')->nullable(false)->change();
            $table->unique(['sponsor_profile_id', 'for_user_id']);
        });
        Schema::table('sponsor_applications', function (Blueprint $table) {
            $table->dropUnique(['sponsor_profile_id', 'user_id']);
        });
    }

    public function down(): void
    {
        // Back to one application per account and sponsor: keep each account's oldest one.
        $keep = DB::table('sponsor_applications')->selectRaw('min(id) as id')->groupBy('sponsor_profile_id', 'user_id')->pluck('id');
        DB::table('sponsor_applications')->whereNotIn('id', $keep)->delete();

        Schema::table('sponsor_applications', function (Blueprint $table) {
            $table->unique(['sponsor_profile_id', 'user_id']);
        });
        Schema::table('sponsor_applications', function (Blueprint $table) {
            $table->dropUnique(['sponsor_profile_id', 'for_user_id']);
            $table->dropConstrainedForeignId('for_user_id');
        });
    }
};
